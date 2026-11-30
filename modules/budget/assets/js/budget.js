(function () {
  'use strict';

  function num(v) {
    var n = parseFloat(String(v || '').replace(/\s+/g, '').replace(',', '.'));
    return isFinite(n) ? n : 0;
  }

  function fmtAmount(n) {
    var v = Math.round(Number(n) || 0);
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  }

  function fmtPct(n) {
    return String(Math.round((Number(n) || 0) * 100) / 100) + '%';
  }

  function lineInput(row, kind) {
    return row.querySelector(kind === 'amount' ? '.bud-amount-input' : '.bud-pct-input');
  }

  function lineMode(row) {
    var m = row.getAttribute('data-mode');
    return m === 'amount' ? 'amount' : 'pct';
  }

  function targetValue(form) {
    var t = form.querySelector('[data-bud-target]');
    return t ? num(t.value) : 0;
  }

  /** Effective percent and amount of every line under the current target; live sums. */
  function recalc(form) {
    var target = targetValue(form);
    var sumPct = 0;
    var sumAmount = 0;
    form.querySelectorAll('[data-bud-line]').forEach(function (row) {
      var mode = lineMode(row);
      var input = lineInput(row, mode);
      var v = input ? num(input.value) : 0;
      var pct = mode === 'amount' ? (target > 0 ? 100 * v / target : 0) : v;
      var amount = mode === 'amount' ? v : target * v / 100;
      sumPct += pct;
      sumAmount += amount;
      var alt = row.querySelector('[data-bud-alt]');
      if (alt) {
        alt.textContent = mode === 'amount' ? fmtPct(pct) : fmtAmount(amount);
      }
    });
    var outPct = form.querySelector('[data-bud-pct-sum]');
    if (outPct) {
      outPct.textContent = fmtPct(sumPct);
    }
    var outAmount = form.querySelector('[data-bud-amount-sum]');
    if (outAmount) {
      outAmount.textContent = fmtAmount(sumAmount);
    }
  }

  /** Switching a line between % and amount carries the value over under the current target. */
  function switchMode(form, row, next) {
    var prev = lineMode(row);
    if (prev === next) {
      return;
    }
    var target = targetValue(form);
    var from = lineInput(row, prev);
    var to = lineInput(row, next);
    if (from && to) {
      var v = num(from.value);
      to.value = next === 'amount'
        ? String(Math.round(target * v / 100))
        : String(target > 0 ? Math.round(10000 * v / target) / 100 : 0);
    }
    row.setAttribute('data-mode', next);
  }

  /** Plan form: live sums, per-line mode, «take into plan» fills the inputs, window change keeps the draft. */
  function initPlan(form) {
    form.addEventListener('input', function (e) {
      var t = e.target;
      if (t && t.classList && (t.classList.contains('bud-pct-input') || t.classList.contains('bud-amount-input') || t.hasAttribute('data-bud-target'))) {
        recalc(form);
      }
    });
    form.querySelectorAll('[data-bud-mode]').forEach(function (sel) {
      sel.addEventListener('change', function () {
        var row = sel.closest('[data-bud-line]');
        if (row) {
          switchMode(form, row, sel.value === 'amount' ? 'amount' : 'pct');
          recalc(form);
        }
      });
    });
    document.querySelectorAll('[data-bud-fill]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        var data;
        try {
          data = JSON.parse(btn.getAttribute('data-bud-fill') || '{}');
        } catch (err) {
          return;
        }
        e.preventDefault();
        var pct = data.pct || {};
        var amount = data.amount || {};
        form.querySelectorAll('.bud-pct-input').forEach(function (inp) {
          var m = /^pct\[(\d+)\]$/.exec(inp.name || '');
          if (m) {
            inp.value = String(Math.round(num(pct[m[1]]) * 100) / 100);
          }
        });
        form.querySelectorAll('.bud-amount-input').forEach(function (inp) {
          var m = /^amount\[(\d+)\]$/.exec(inp.name || '');
          if (m) {
            inp.value = String(Math.round(num(amount[m[1]])));
          }
        });
        var target = form.querySelector('[data-bud-target]');
        if (target && data.target) {
          target.value = String(Math.round(Number(data.target)));
        }
        var variant = form.querySelector('[data-bud-variant-field]');
        if (variant) {
          variant.value = data.variant || '';
        }
        recalc(form);
        form.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });
    var win = document.querySelector('[data-bud-window]');
    if (win) {
      win.addEventListener('change', function () {
        var q = new URLSearchParams();
        q.set('ym', (form.querySelector('input[name="ym"]') || {}).value || '');
        q.set('window', win.value);
        var branch = form.querySelector('input[name="branch"]');
        if (branch) {
          q.set('branch', branch.value);
        }
        var target = form.querySelector('[data-bud-target]');
        if (target) {
          q.set('target', target.value);
        }
        var variant = form.querySelector('[data-bud-variant-field]');
        if (variant && variant.value) {
          q.set('variant', variant.value);
        }
        form.querySelectorAll('.bud-pct-input, .bud-amount-input, [data-bud-mode]').forEach(function (inp) {
          q.set(inp.name, inp.value);
        });
        window.location.assign('/budget/plan/edit?' + q.toString() + '#reference');
      });
    }
  }

  /** Income plan: a click on a plan number opens its input; Enter / leaving the field saves the cell, Escape cancels. */
  function closeCell(cell, restore) {
    var input = cell.querySelector('.bud-plan-input');
    var display = cell.querySelector('.bud-plan-display');
    if (!input || !display) {
      return;
    }
    if (restore) {
      input.value = cell.getAttribute('data-value') || '0';
    }
    display.textContent = fmtAmount(input.value);
    cell.classList.remove('is-editing');
  }

  function openCell(cell) {
    document.querySelectorAll('.bud-plan-cell.is-editing').forEach(function (other) {
      if (other !== cell) {
        closeCell(other, true);
      }
    });
    var input = cell.querySelector('.bud-plan-input');
    if (!input) {
      return;
    }
    cell.classList.add('is-editing');
    input.focus();
    input.select();
  }

  function saveCell(box, cell) {
    var input = cell.querySelector('.bud-plan-input');
    if (!input || cell.classList.contains('is-saving')) {
      return;
    }
    var next = String(num(input.value));
    var prev = cell.getAttribute('data-value') || '0';
    if (num(next) === num(prev)) {
      closeCell(cell, false);
      return;
    }
    var body = new FormData();
    body.append('action', 'save_cell');
    body.append('format', 'json');
    ['ym', 'mode', 'branch'].forEach(function (name) {
      var f = box.querySelector('input[type="hidden"][name="' + name + '"]');
      if (f) {
        body.append(name, f.value);
      }
    });
    body.append('metric_id', cell.getAttribute('data-metric-id') || '');
    body.append('field', cell.getAttribute('data-field') || 'amount');
    body.append('value', next);
    var week = cell.getAttribute('data-week-start');
    if (week) {
      body.append('week', week);
    }
    cell.classList.add('is-saving');
    input.disabled = true;
    fetch(box.getAttribute('data-bud-endpoint') || '/budget/income', {
      method: 'POST',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: body,
      credentials: 'same-origin'
    })
      .then(function (res) {
        return res.json().then(function (data) {
          return { ok: res.ok && data && data.ok !== false, data: data, status: res.status };
        });
      })
      .then(function (r) {
        if (!r.ok) {
          throw new Error((r.data && r.data.error) || ('HTTP ' + r.status));
        }
        window.location.reload();
      })
      .catch(function (err) {
        input.disabled = false;
        cell.classList.remove('is-saving');
        closeCell(cell, true);
        window.alert((err && err.message) || box.getAttribute('data-bud-error') || 'Error');
      });
  }

  function initIncome(box) {
    box.querySelectorAll('.bud-plan-cell').forEach(function (cell) {
      var display = cell.querySelector('.bud-plan-display');
      var input = cell.querySelector('.bud-plan-input');
      if (!display || !input) {
        return;
      }
      display.addEventListener('click', function (e) {
        e.preventDefault();
        openCell(cell);
      });
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          saveCell(box, cell);
        } else if (e.key === 'Escape') {
          e.preventDefault();
          closeCell(cell, true);
        }
      });
      input.addEventListener('blur', function () {
        setTimeout(function () {
          if (cell.classList.contains('is-editing') && !cell.classList.contains('is-saving')) {
            saveCell(box, cell);
          }
        }, 0);
      });
    });
  }

  function onReady() {
    document.querySelectorAll('[data-bud-plan]').forEach(initPlan);
    document.querySelectorAll('[data-bud-income]').forEach(initIncome);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', onReady);
  } else {
    onReady();
  }
})();
