/*
 * Browser runner of the planner. The model itself (formulas, relations, limits) comes from the server as the
 * compiled PlannerFormulas definition; this file runs it the same way PlannerModel does. tests/parity.js compares both.
 */
(function (root) {
  'use strict';

  function num(v) { v = Number(v); return isFinite(v) ? v : 0; }
  function round2(n) { return Math.round((n + Number.EPSILON) * 100) / 100; }
  function copy(o) { var r = {}; Object.keys(o || {}).forEach(function (k) { r[k] = o[k]; }); return r; }
  function fill(text, vars) {
    return String(text || '').replace(/\{(\w+)\}/g, function (m, k) { return vars[k] == null ? m : vars[k]; });
  }

  function run(rpn, env) {
    var stack = [];
    for (var i = 0; i < rpn.length; i++) {
      var kind = rpn[i][0], v = rpn[i][1];
      if (kind === 'n') { stack.push(Number(v)); continue; }
      if (kind === 'v') { stack.push(num(env[v])); continue; }
      var b = stack.pop(), a = stack.pop();
      if (a === undefined || b === undefined || (v === '/' && b === 0)) return null;
      stack.push(v === '+' ? a + b : v === '-' ? a - b : v === '*' ? a * b : a / b);
    }
    return stack.length === 1 ? stack[0] : null;
  }

  /**
   * @param def  compiled PlannerFormulas
   * @param base baseline numbers
   * @param text notes and row names: { notes: {...}, rows: {...} }
   */
  function engine(def, base, text) {
    var causes = Object.keys(def.causes);
    var notes = (text && text.notes) || {};
    var rowName = function (id) { return (text && text.rows && text.rows[id]) || id; };
    var articles = base.articles || [];
    var cap = num(base.load_cap_pct == null ? 90 : base.load_cap_pct);
    var limit = num(base.limit_pct == null ? 30 : base.limit_pct) / 100;

    function compute(drivers) {
      var env = copy(base);
      causes.forEach(function (c) { env[c] = Math.max(0, num(drivers[c] != null ? drivers[c] : base[c])); });
      Object.keys(def.calc).forEach(function (id) {
        var node = def.calc[id];
        if ((node.requires || []).some(function (need) { return num(env[need]) <= 0; })) { env[id] = null; return; }
        var v = run(node.rpn, env);
        env[id] = v == null ? 0 : v;
      });
      return env;
    }
    function follows(article, hold, env, amounts) {
      if (hold !== 'payroll') return num(env[hold]);
      return (article.payroll_of || []).reduce(function (sum, id) { return sum + num(amounts[id]); }, 0);
    }
    function funds(scenario, env) {
      var amounts = {}, holds = {};
      [false, true].forEach(function (second) {
        articles.forEach(function (a) {
          var f = scenario.funds[a.id] || a;
          var hold = a.ads ? 'ads' : f.hold;
          if ((hold === 'payroll') !== second) return;
          holds[a.id] = hold;
          if (hold === 'ads') amounts[a.id] = num(env.ads) * num(a.ads_share);
          else if (hold === 'amount') amounts[a.id] = num(f.amount);
          else amounts[a.id] = num(f.rate) * follows(a, hold, env, amounts);
        });
      });
      var cost = 0, owner = 0;
      var rows = articles.map(function (a) {
        var amount = round2(amounts[a.id]);
        cost += amount;
        if (a.owner) owner += amount;
        return {
          id: Number(a.id), name: a.name, ads: !!a.ads, owner: !!a.owner, hold: holds[a.id], amount: amount,
          pct: env.cash > 0 ? round2(100 * amount / env.cash) : 0, base_amount: num(a.amount)
        };
      });
      return { rows: rows, owner: owner, profit: env.cash - cost };
    }
    function evaluate(scenario) {
      var env = compute(scenario.drivers || {});
      var calc = funds(scenario, env);
      var values = {};
      causes.concat(Object.keys(def.calc)).forEach(function (id) { values[id] = env[id]; });
      values.owner = calc.owner;
      values.profit = calc.profit;
      return {
        values: values,
        funds: calc.rows,
        directions: (base.directions || []).map(function (d) {
          return { id: d.id, name: d.name, amount: env.services * num(d.share), base_amount: num(d.amount) };
        }),
        over_load: env.load_pct != null && env.load_pct > cap + 0.05
      };
    }
    function push(drivers, locks, row, value) {
      var env = compute(drivers);
      var next = copy(drivers);
      var moved = {}, used = {}, queue = [row];
      env[row] = value;
      if (def.causes[row]) next[row] = value;
      moved[row] = true;
      while (queue.length) {
        var from = queue.shift();
        var names = Object.keys(def.relations);
        for (var i = 0; i < names.length; i++) {
          var rel = def.relations[names[i]];
          var order = rel['yield'][from];
          if (used[names[i]] || !order) continue;
          used[names[i]] = true;
          var gave = false;
          for (var j = 0; j < order.length; j++) {
            var g = order[j];
            if (locks[g] || moved[g]) continue;
            var v = run(rel.rpn[g], env);
            if (v == null || (def.causes[g] && def.causes[g].max != null && v > def.causes[g].max + 1e-9)) continue;
            env[g] = v;
            moved[g] = true;
            if (def.causes[g]) next[g] = v;
            queue.push(g);
            gave = true;
            break;
          }
          if (!gave) return { drivers: drivers, blocked: order };
        }
      }
      return { drivers: next, blocked: null };
    }
    function inRelation(row) {
      return Object.keys(def.relations).some(function (n) { return !!def.relations[n]['yield'][row]; });
    }
    function clamp(row, value) {
      value = Math.max(0, value);
      var max = def.causes[row] && def.causes[row].max;
      return max != null ? Math.min(max, value) : value;
    }
    function answer(scenario, note, ok) {
      var result = evaluate(scenario);
      if (!note && result.over_load) {
        note = fill(notes.load_cap, { pct: Math.round(result.values.load_pct), cap: Math.round(cap) });
        ok = false;
      }
      return { scenario: scenario, result: result, note: note, ok: ok };
    }
    function withDrivers(scenario, drivers) {
      var next = copy(scenario);
      next.drivers = drivers;
      return next;
    }
    function withFund(scenario, id, patch) {
      var next = copy(scenario);
      next.funds = copy(scenario.funds);
      next.funds[id] = copy(scenario.funds[id]);
      Object.keys(patch).forEach(function (k) { next.funds[id][k] = patch[k]; });
      return next;
    }

    function solve(scenario, row, target) {
      var metric = function (drivers) {
        var env = compute(drivers);
        if (row === 'profit') return funds(scenario, env).profit;
        return env[row] == null ? null : env[row];
      };
      var origin = scenario.drivers, locks = scenario.locks;
      var start = def.calc[row] || row === 'profit' ? metric(origin) : null;
      if (start == null) return answer(scenario, notes.unknown, false);

      var free = {}, open = 0, loss = null;
      causes.forEach(function (c) {
        var w = num(scenario.weights[c]), now = num(origin[c]), sign = Number(def.causes[c].sign);
        if (locks[c] || w <= 0 || now <= 0) return;
        var probe = push(origin, locks, c, now * (1 + sign * 0.001));
        if (probe.blocked) return;
        open++;
        var gain = num(metric(probe.drivers)) - start;
        if (gain > 1e-7) free[c] = w * sign;
        else if (c === 'leads' && gain < 0) loss = gain / (now * 0.001);
      });
      var names = Object.keys(free);
      if (!names.length) {
        if (loss != null) {
          return answer(scenario, fill(notes.lead_loss, { price: Math.round(origin.cpl), margin: Math.round(num(origin.cpl) + loss) }), false);
        }
        return answer(scenario, open ? notes.no_lever : notes.all_locked, false);
      }
      var apply = function (t) {
        var next = origin;
        names.forEach(function (c) {
          var now = num(next[c]);
          next = push(next, locks, c, clamp(c, now * (1 + t * free[c]))).drivers;
        });
        return next;
      };
      var reach = limit * 2 / Math.min.apply(null, names.map(function (c) { return Math.abs(free[c]); })) + 0.1;
      var dir = target >= start ? 1 : -1;
      var end = num(metric(apply(dir * reach)));
      for (var k = 0; k < 16 && (target - end) * dir > 0; k++) {
        reach *= 2;
        var grown = num(metric(apply(dir * reach)));
        if (Math.abs(grown - end) < 1e-6) { end = grown; break; }
        end = grown;
      }
      var find = function (value, goal) {
        if ((goal - num(value(apply(dir * reach)))) * dir >= 0) return dir * reach;
        var lo = 0, hi = reach;
        for (var i = 0; i < 50; i++) {
          var mid = (lo + hi) / 2;
          if ((goal - num(value(apply(dir * mid)))) * dir > 0) lo = mid; else hi = mid;
        }
        return dir * (lo + hi) / 2;
      };
      var load = function (drivers) { return compute(drivers).load_pct; };
      var t = find(metric, target);
      var note = '';
      if (dir > 0 && num(load(apply(t))) > cap + 0.05) {
        note = fill(notes.load_cap, { pct: Math.round(num(load(apply(t)))), cap: Math.round(cap) });
        t = num(load(origin)) >= cap ? 0 : find(load, cap);
      }
      var next = withDrivers(scenario, apply(t));
      var got = num(metric(next.drivers));
      var ok = Math.abs(got - target) <= Math.max(0.01, Math.abs(target) * 0.0005);
      if (!ok && !note) {
        note = fill(notes.unreachable, { row: rowName(row), value: fmt(got), limit: names.map(rowName).join(', ') });
      }
      return answer(next, note, ok);
    }
    function dragOwner(scenario, total, onlyId) {
      var before = evaluate(scenario);
      var rows = before.funds.filter(function (f) { return f.owner; });
      if (!rows.length) return answer(scenario, notes.unknown, false);
      var sum = before.values.owner;
      total = Math.max(0, total);
      rows.forEach(function (f) {
        var amount;
        if (onlyId) amount = f.id === onlyId ? total - (sum - f.amount) : f.amount;
        else amount = sum > 0 ? total * f.amount / sum : total / rows.length;
        scenario = withFund(scenario, f.id, { hold: 'amount', amount: Math.max(0, amount) });
      });
      if (!scenario.locks.profit) return answer(scenario, '', true);
      return solve(scenario, 'profit', before.values.profit);
    }
    function fundBase(scenario, article, hold) {
      var amounts = {};
      evaluate(scenario).funds.forEach(function (f) { amounts[f.id] = f.amount; });
      return follows(article, hold, compute(scenario.drivers), amounts);
    }
    function dragFund(scenario, id, value) {
      var a = articles.filter(function (x) { return Number(x.id) === id; })[0];
      if (!a) return answer(scenario, notes.unknown, false);
      value = Math.max(0, value);
      if (a.ads) return drag(scenario, 'ads', num(a.ads_share) > 0 ? value / a.ads_share : 0);
      if (a.owner) {
        var before = evaluate(scenario);
        var now = before.funds.filter(function (f) { return f.id === id; })[0].amount;
        return dragOwner(scenario, before.values.owner - now + value, id);
      }
      var patch = { amount: value };
      var hold = scenario.funds[id].hold;
      if (hold !== 'amount') {
        var from = fundBase(scenario, a, hold);
        if (from > 0) patch.rate = value / from;
      }
      return answer(withFund(scenario, id, patch), '', true);
    }
    /** Change what an article follows; its sum stays the same at this moment. */
    function relink(scenario, id, hold) {
      var a = articles.filter(function (x) { return Number(x.id) === id; })[0];
      var now = evaluate(scenario).funds.filter(function (f) { return f.id === id; })[0].amount;
      var from = hold === 'amount' ? 0 : fundBase(scenario, a, hold);
      return withFund(scenario, id, { hold: hold, amount: now, rate: from > 0 ? now / from : 0 });
    }
    function drag(scenario, row, value) {
      if (row === 'owner') return dragOwner(scenario, value, 0);
      if (String(row).indexOf('fund:') === 0) return dragFund(scenario, Number(String(row).slice(5)), value);
      if (!def.causes[row] && !inRelation(row)) return solve(scenario, row, value);
      var pushed = push(scenario.drivers, scenario.locks, row, clamp(row, value));
      if (pushed.blocked) {
        return answer(scenario, fill(notes.blocked, { row: rowName(row), locks: pushed.blocked.map(rowName).join(', ') }), false);
      }
      return answer(withDrivers(scenario, pushed.drivers), '', true);
    }
    return { evaluate: evaluate, drag: drag, relink: relink };
  }

  /** Whole numbers only: the model keeps full precision, the screen does not. */
  function fmt(n) {
    if (n == null || !isFinite(n)) return '—';
    var r = Math.round(n);
    return String(Math.abs(r)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ').replace(/^/, r < 0 ? '−' : '');
  }

  root.PlannerEngine = { create: engine, run: run, fmt: fmt };

  if (typeof document === 'undefined') return;
  var node = document.getElementById('planner-data');
  if (!node) return;
  var payload = JSON.parse(node.textContent || '{}');
  var base = payload.base;
  var state = payload.state;
  var active = payload.active || state.active || 'base';
  var model = engine(payload.formulas, base, payload.i18n);
  var SHARE = { conversion: 1, rebook_share: 1 };

  function scenario() { return state.scenarios[active]; }
  function setText(el, text) { if (el && el.textContent !== text) el.textContent = text; }

  /** Growth or fall against the baseline; colour says whether it is good for the business. */
  function paintDelta(el, now, origin) {
    if (!el) return;
    var pct = origin == null || now == null || Math.abs(origin) < 1e-7 ? null : Math.round(100 * (now - origin) / Math.abs(origin));
    setText(el, pct == null ? '—' : (pct > 0 ? '+' : pct < 0 ? '−' : '') + Math.abs(pct) + '%');
    var good = el.getAttribute('data-good') === 'down' ? -1 : 1;
    el.classList.toggle('is-good', !!pct && pct * good > 0);
    el.classList.toggle('is-bad', !!pct && pct * good < 0);
  }
  function paintInputs(row, now) {
    var slider = row.querySelector('[data-slider]');
    var exact = row.querySelector('[data-exact]');
    if (now == null) return;
    if (slider) {
      // The corridor starts at ± the slider limit and only grows, so a typed value stays reachable by the thumb.
      var lo = Math.min(Number(slider.min), Number(slider.getAttribute('data-lo')), now);
      var hi = Math.max(Number(slider.max), Number(slider.getAttribute('data-hi')), now);
      slider.min = String(lo);
      slider.max = String(hi);
      slider.value = String(now);
    }
    if (exact && document.activeElement !== exact) exact.value = String(Math.round(now));
  }
  function paintCompare(name, values) {
    document.querySelectorAll('[data-compare^="' + name + ':"]').forEach(function (cell) {
      var id = cell.getAttribute('data-compare').split(':')[1];
      setText(cell, fmt(values[id]) + (id === 'load_pct' && values[id] != null ? '%' : ''));
    });
  }
  function paint(result, note) {
    var values = result.values;
    var locks = scenario().locks;
    document.querySelectorAll('.planner-row[data-row]').forEach(function (row) {
      var id = row.getAttribute('data-row');
      var now = values[id];
      if (SHARE[id] && now != null) now *= 100;
      setText(row.querySelector('[data-now]'), fmt(now));
      paintInputs(row, now);
      var delta = row.querySelector('[data-delta]');
      if (delta) paintDelta(delta, now, delta.getAttribute('data-origin') === '' ? null : Number(delta.getAttribute('data-origin')));
    });
    document.querySelectorAll('[data-lock-row]').forEach(function (el) { el.checked = !!locks[el.getAttribute('data-lock-row')]; });
    result.funds.forEach(function (fund) {
      var row = document.querySelector('[data-fund="' + fund.id + '"]');
      if (!row) return;
      var hold = row.querySelector('[data-hold]');
      if (hold) hold.value = fund.hold;
      paintInputs(row, fund.amount);
      setText(row.querySelector('[data-pct]'), fmt(fund.pct) + '%');
      paintDelta(row.querySelector('[data-delta]'), fund.amount, fund.base_amount);
    });
    ['cash', 'profit', 'owner'].forEach(function (k) { setText(document.querySelector('[data-sum="' + k + '"]'), fmt(values[k])); });
    setText(document.querySelector('[data-sum="load"]'), values.load_pct == null ? '—' : fmt(values.load_pct) + '%');
    var extra = values.owner - payload.origin.owner;
    setText(document.querySelector('[data-need]'), Math.round(extra) > 0
      ? fill(payload.i18n.need, { delta: '+' + fmt(extra), leads: fmt(values.leads), ads: fmt(values.ads) }) : '');
    setText(document.querySelector('[data-note]'), note || '');
    result.directions.forEach(function (d) { setText(document.querySelector('[data-dir="' + d.id + '"]'), fmt(d.amount)); });
    paintCompare(active, values);
    state.active = active;
    document.querySelectorAll('[data-state]').forEach(function (input) { input.value = JSON.stringify(state); });
  }
  function refresh(note) { paint(model.evaluate(scenario()), note || ''); }
  function move(row, value) {
    var moved = model.drag(scenario(), row, value);
    state.scenarios[active] = moved.scenario;
    paint(moved.result, moved.note);
  }

  document.querySelectorAll('.planner-row').forEach(function (row) {
    var slider = row.querySelector('[data-slider]');
    var exact = row.querySelector('[data-exact]');
    var fund = row.getAttribute('data-fund');
    var id = row.getAttribute('data-row');
    var apply = function (raw) {
      var value = Number(String(raw).replace(/\s/g, '').replace(',', '.'));
      if (raw === '' || !isFinite(value)) { refresh(); return; }
      if (fund) move('fund:' + fund, value);
      else move(id, SHARE[id] ? value / 100 : value);
    };
    if (slider) {
      slider.addEventListener('input', function () { apply(slider.value); });
      slider.addEventListener('keydown', function (ev) {
        var dir = ev.key === 'ArrowRight' || ev.key === 'ArrowUp' ? 1 : ev.key === 'ArrowLeft' || ev.key === 'ArrowDown' ? -1 : 0;
        if (!dir || slider.disabled) return;
        ev.preventDefault();
        // One step is one percent of the baseline, but never less than one unit.
        var step = Math.max(1, Math.round(Number(slider.max) / 130));
        apply(String(Math.max(Number(slider.min), Math.min(Number(slider.max), Number(slider.value) + dir * step))));
      });
    }
    if (exact) exact.addEventListener('change', function () { apply(exact.value); });
    var lock = row.querySelector('[data-lock-row]');
    if (lock) lock.addEventListener('change', function () {
      scenario().locks[lock.getAttribute('data-lock-row')] = lock.checked;
      refresh();
    });
    var hold = row.querySelector('[data-hold]');
    if (hold) hold.addEventListener('change', function () {
      state.scenarios[active] = model.relink(scenario(), Number(fund), hold.value);
      refresh();
    });
  });
  document.querySelectorAll('[data-scenario]').forEach(function (tab) {
    tab.addEventListener('click', function (ev) {
      ev.preventDefault();
      active = tab.getAttribute('data-scenario');
      document.querySelectorAll('[data-scenario]').forEach(function (el) { el.classList.toggle('is-active', el === tab); });
      refresh(state.notes && state.notes[active]);
    });
  });
  function setLocks(locks) {
    Object.keys(locks).forEach(function (k) { scenario().locks[k] = !!locks[k]; });
    refresh();
  }
  function allLocks(on) {
    var locks = {};
    Object.keys(scenario().locks).forEach(function (k) { locks[k] = on; });
    return locks;
  }
  var lockAll = document.querySelector('[data-lock="all"]');
  var unlockAll = document.querySelector('[data-lock="none"]');
  if (lockAll) lockAll.addEventListener('click', function () { setLocks(allLocks(true)); });
  if (unlockAll) unlockAll.addEventListener('click', function () { setLocks(allLocks(false)); });
  document.querySelectorAll('[data-preset]').forEach(function (btn) {
    btn.addEventListener('click', function () { setLocks(payload.presets[btn.getAttribute('data-preset')].locks); });
  });
  refresh((document.querySelector('[data-note]') || {}).textContent);
})(typeof window !== 'undefined' ? window : global);
