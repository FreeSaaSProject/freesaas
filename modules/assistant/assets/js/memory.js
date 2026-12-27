/* /assistant/memory: overviews with the facts behind them. Facts, quotes, versions and chats are loaded when they are opened, never with the page. */
(function () {
  'use strict';
  var root = document.getElementById('amem');
  if (!root) return;
  var URL_ = '/assistant/memory';
  var T = JSON.parse(root.dataset.i18n);
  var $ = function (id) { return document.getElementById(id); };
  var all = function (sel, el) { return Array.prototype.slice.call((el || root).querySelectorAll(sel)); };
  var reload = function () { location.reload(); };
  var fail = function (e) { alert(e.message || T.failed); };

  function answer(r) {
    return r.json().catch(function () { return {}; }).then(function (d) {
      if (!d.ok) throw new Error(d.error || T.failed);
      return d;
    });
  }
  function post(data) {
    var f = new FormData();
    Object.keys(data).forEach(function (k) { f.set(k, data[k]); });
    return fetch(URL_, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': root.dataset.csrf }, body: f }).then(answer);
  }
  function get(data) { return fetch(URL_ + '?' + new URLSearchParams(data), { headers: { Accept: 'application/json' } }).then(answer); }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text) n.textContent = text;
    return n;
  }

  // ——— Facts ———
  function button(act, text) {
    var b = el('button', 'btn-secondary', text);
    b.type = 'button';
    b.dataset.mem = act;
    return b;
  }
  function factRow(f) {
    var li = el('div', 'amem-fact');
    li.fact = f;
    var body = el('div');
    var p = el('p', '', f.text + ' ');
    p.append(el('small', '', [f.date, f.place, f.own ? T.own : '', T['st_' + f.status] || ''].filter(Boolean).join(' · ')));
    var why = el('details', 'amem-why');
    why.append(el('summary', '', T.why), el('div'));
    body.append(p, why);
    var acts = el('span', 'amem-acts');
    acts.append(button('edit', T.edit));
    if (f.status === 'proposed' || f.status === 'active') acts.append(button('exclude', T.exclude));
    else acts.append(button('restore', T.restore), button('delete', T.remove));
    li.append(body, acts);
    return li;
  }
  function show(box, d, more) {
    if (!more) box.replaceChildren();
    d.facts.forEach(function (f) { box.append(factRow(f)); });
    if (!box.children.length) box.append(el('p', 'muted', T.nothing));
  }

  var dialog = $('amem-dialog');
  function edit(f) {
    var form = dialog.querySelector('form');
    form.statement.value = f ? f.text : '';
    form.topic.value = f ? f.topic : 'person';
    form.project.value = f ? f.project : root.dataset.project;
    dialog.returnValue = '';
    dialog.onclose = function () {
      if (dialog.returnValue === 'ok') {
        post({ action: 'save', id: f ? f.id : 0, statement: form.statement.value, topic: form.topic.value, project: form.project.value }).then(reload, fail);
      }
    };
    dialog.showModal();
  }

  // ——— All facts: a page at a time, the search runs on the server ———
  var allBox = $('amem-all');
  var find = allBox.querySelector('form');
  var moreBtn = allBox.querySelector('[data-mem="more"]');
  var asked = 0;
  function list(more) {
    var no = ++asked;
    var box = allBox.querySelector('.amem-facts');
    get({ part: 'facts', q: find.q.value, project: find.project.value, old: find.old.checked ? 1 : '', offset: more ? box.children.length : 0 }).then(function (d) {
      if (no !== asked) return;
      show(box, d, more);
      moreBtn.hidden = !d.more;
    }, fail);
  }
  var typing = 0;
  find.addEventListener('input', function () { clearTimeout(typing); typing = setTimeout(list, 350); });
  find.addEventListener('submit', function (ev) { ev.preventDefault(); list(); });

  // ——— Opened parts ———
  var once = function (d, load) {
    if (!d.open || d.dataset.loaded) return;
    d.dataset.loaded = 1;
    load().catch(function (e) { delete d.dataset.loaded; d.open = false; fail(e); });
  };
  root.addEventListener('toggle', function (ev) {
    var d = ev.target;
    if (d.matches('.amem-line')) {
      once(d, function () { return get({ part: 'facts', ids: d.dataset.ids }).then(function (r) { show(d.querySelector('.amem-facts'), r); }); });
    } else if (d.matches('.amem-why')) {
      once(d, function () {
        return get({ part: 'quotes', id: d.closest('.amem-fact').fact.id }).then(function (r) {
          r.quotes.forEach(function (q) {
            var b = el('blockquote', '', q.text);
            var a = el('a', '', q.title + (q.date ? ' · ' + q.date : ''));
            a.href = q.href;
            b.append(el('br'), a);
            d.lastChild.append(b);
          });
          if (!r.quotes.length) d.lastChild.append(el('p', 'muted', T.no_quotes));
        });
      });
    } else if (d.matches('.amem-version')) {
      once(d, function () {
        return get({ part: 'version', id: d.dataset.version }).then(function (r) {
          var section = '';
          r.lines.forEach(function (l) {
            if (l.section !== section) d.lastElementChild.append(el('h4', '', section = l.section));
            d.lastElementChild.append(el('p', '', l.text));
          });
        });
      });
    } else if (d === allBox) {
      once(d, function () { list(); return Promise.resolve(); });
    } else if (d.id === 'amem-chats') {
      once(d, function () { return get({ part: 'chats' }).then(drawChats); });
    }
  }, true);

  // ——— Chats to read once more ———
  function drawChats(r) {
    var box = $('amem-chats').querySelector('[data-list]');
    r.groups.forEach(function (g) {
      var d = el('details', 'amem-project');
      var s = el('summary');
      var head = el('input');
      head.type = 'checkbox';
      head.dataset.project = '';
      head.setAttribute('aria-label', g.name);
      var unread = g.chats.filter(function (c) { return c.unread; }).length;
      s.append(head, ' ' + g.name + ' ', el('small', '', T.chats_n.replace('{n}', unread).replace('{total}', g.chats.length)));
      d.append(s);
      g.chats.forEach(function (c) {
        var l = el('label');
        var i = el('input');
        i.type = 'checkbox';
        i.value = c.id;
        i.dataset.chat = c.unread ? 'unread' : 'read';
        l.append(i, el('span', '', c.title), el('small', '', c.date + (c.unread ? '' : ' · ' + T.was_read)));
        d.append(l);
      });
      box.append(d);
    });
  }
  var chosen = function () { return all('[data-chat]').filter(function (c) { return c.checked; }).map(function (c) { return c.value; }); };
  var timer = 0;
  var no = 0;
  function estimate() {
    clearTimeout(timer);
    var ids = chosen();
    var go = root.querySelector('[data-mem="read"]');
    go.disabled = true;
    $('amem-estimate').textContent = ids.length ? '…' : T.none;
    var my = ++no;
    if (!ids.length) return;
    timer = setTimeout(function () {
      post({ action: 'estimate', chats: ids.join(','), profile: $('amem-model').value }).then(function (d) {
        if (my !== no) return;
        var s = d.estimate;
        var money = function (v) { return '$' + v.toFixed(v < 0.1 ? 3 : 2); };
        $('amem-estimate').textContent = T.estimate.replace('{n}', s.chats).replace('{tokens}', Math.round(s.tokens / 1000)) + ' '
          + (s.min ? money(s.min) + (s.max > s.min ? '–' + money(s.max) : '') : T.free);
        go.disabled = false;
      }, fail);
    }, 400);
  }
  function syncProject(box) {
    var list = all('[data-chat]', box);
    var on = list.filter(function (c) { return c.checked; }).length;
    var head = box.querySelector('[data-project]');
    head.checked = on > 0;
    head.indeterminate = on > 0 && on < list.length;
  }

  var panel = null;
  function refresh(extra) {
    panel = panel || window.LongJobPanel.mount({
      root: $('amem-overlay'), startUrl: URL_, tickUrl: URL_, cancelUrl: URL_, showBytes: false, csrf: root.dataset.csrf, i18n: T, onDone: reload
    });
    var fd = new FormData();
    fd.set('profile', $('amem-model').value);
    Object.keys(extra || {}).forEach(function (k) { fd.set(k, extra[k]); });
    panel.runFormData(fd, {});
  }

  root.addEventListener('change', function (ev) {
    var b = ev.target;
    var undo = function (e) { b.checked = !b.checked; fail(e); };
    if (b.id === 'amem-egress') {
      post({ action: 'egress', allowed: b.checked ? 1 : '' }).catch(undo);
    } else if (b.id === 'amem-night') {
      post({ action: 'night', on: b.checked ? 1 : '', profile: $('amem-model').value }).catch(undo);
    } else if (b.id === 'amem-model') {
      estimate();
      if ($('amem-night').checked) post({ action: 'night', on: 1, profile: b.value }).catch(fail);
    } else if (b.matches('[data-project]')) {
      // Chats that have been read stay out unless they are ticked by hand.
      all('[data-chat]', b.closest('.amem-project')).forEach(function (c) { c.checked = b.checked && c.dataset.chat === 'unread'; });
      syncProject(b.closest('.amem-project'));
      estimate();
    } else if (b.matches('[data-chat]')) {
      syncProject(b.closest('.amem-project'));
      estimate();
    }
  });

  root.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-mem]');
    if (!b) return;
    var act = b.dataset.mem;
    var li = b.closest('.amem-fact');
    if (act === 'new') edit(null);
    else if (act === 'edit') edit(li.fact);
    else if (act === 'more') list(true);
    else if (act === 'refresh') refresh();
    else if (act === 'read') { if (confirm(T.confirm.replace('{sum}', $('amem-estimate').textContent))) refresh({ chats: chosen().join(',') }); }
    else if (act !== 'delete' || confirm(T.del)) {
      b.disabled = true;
      post({ action: act, ids: li.fact.id }).then(li.closest('.amem-line') ? reload : function () { li.remove(); }, function (e) { b.disabled = false; fail(e); });
    }
  });

  $('amem-paste').addEventListener('submit', function (ev) {
    ev.preventDefault();
    post({ action: 'paste', text: this.text.value, date: this.date.value }).then(function () { refresh(); }, fail);
  });
})();
