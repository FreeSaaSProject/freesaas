/* /assistant/memory: decisions about facts, choice of chats to read, estimate and the reading itself. */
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

  function post(data) {
    var f = new FormData();
    Object.keys(data).forEach(function (k) { f.set(k, data[k]); });
    return fetch(URL_, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': root.dataset.csrf }, body: f }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!d.ok) throw new Error(d.error || T.failed);
        return d;
      });
    });
  }

  // ——— Facts ———
  var boxes = function () { return all('.amem-fact > input'); };
  function picked() { return boxes().filter(function (b) { return b.checked; }).map(function (b) { return b.value; }); }
  function countPicked() {
    var n = picked().length;
    if ($('amem-picked')) $('amem-picked').textContent = n ? T.picked.replace('{n}', n) : '';
    all('[data-bulk]').forEach(function (b) { b.disabled = !n; });
  }
  function decide(ids, status) { return post({ action: 'decide', ids: ids.join(','), status: status }); }

  var dialog = $('amem-dialog');
  function edit(li) {
    var form = dialog.querySelector('form');
    form.statement.value = li ? li.querySelector('.amem-text').textContent : '';
    form.topic.value = li ? li.dataset.topic : 'person';
    dialog.returnValue = '';
    dialog.onclose = function () {
      if (dialog.returnValue === 'ok') {
        post({ action: 'save', id: li ? li.dataset.fact : 0, statement: form.statement.value, topic: form.topic.value }).then(reload, fail);
      }
    };
    dialog.showModal();
  }

  // ——— Chats to read ———
  var chats = all('[data-chat]');
  var chosen = function () { return chats.filter(function (c) { return c.checked; }).map(function (c) { return c.value; }); };
  var timer = 0;
  var asked = 0;
  function estimate() {
    clearTimeout(timer);
    var ids = chosen();
    all('[data-read="trial"],[data-read="all"]').forEach(function (b) { b.disabled = true; });
    $('amem-estimate').textContent = ids.length ? '…' : T.none;
    var no = ++asked;
    if (!ids.length) return;
    timer = setTimeout(function () {
      post({ action: 'estimate', chats: ids.join(','), profile: $('amem-model').value }).then(function (d) {
        if (no !== asked) return;
        var s = d.estimate;
        var money = function (v) { return '$' + v.toFixed(v < 0.1 ? 3 : 2); };
        $('amem-estimate').textContent = T.estimate.replace('{n}', s.chats).replace('{tokens}', Math.round(s.tokens / 1000)) + ' '
          + (s.min ? money(s.min) + (s.max > s.min ? '–' + money(s.max) : '') : T.free);
        all('[data-read="trial"],[data-read="all"]').forEach(function (b) { b.disabled = false; });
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
  function read(extra) {
    panel = panel || window.LongJobPanel.mount({
      root: $('amem-overlay'), startUrl: URL_, tickUrl: URL_, cancelUrl: URL_, showBytes: false, csrf: root.dataset.csrf, i18n: T, onDone: reload
    });
    var fd = new FormData();
    Object.keys(extra).forEach(function (k) { fd.set(k, extra[k]); });
    panel.runFormData(fd, {});
  }

  root.addEventListener('change', function (ev) {
    var b = ev.target;
    if (b.id === 'amem-egress') {
      post({ action: 'egress', allowed: b.checked ? 1 : '' }).catch(function (e) { b.checked = !b.checked; fail(e); });
    } else if (b.id === 'amem-model') {
      estimate();
    } else if (b.matches('[data-all]')) {
      all('.amem-fact > input, [data-all="group"]', b.dataset.all === 'all' ? root : b.closest('.amem-group')).forEach(function (x) { x.checked = b.checked; });
      countPicked();
    } else if (b.matches('.amem-fact > input')) {
      countPicked();
    } else if (b.matches('[data-project]')) {
      // Chats that have been read stay out unless they are ticked by hand.
      all('[data-chat]', b.closest('.amem-project')).forEach(function (c) { c.checked = b.checked && !c.hasAttribute('data-read-before'); });
      syncProject(b.closest('.amem-project'));
      estimate();
    } else if (b.matches('[data-chat]')) {
      syncProject(b.closest('.amem-project'));
      estimate();
    }
  });

  root.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-mem],[data-bulk],[data-read]');
    if (!b) return;
    var li = b.closest('.amem-fact');
    if (b.dataset.mem === 'new') edit(null);
    else if (b.dataset.mem === 'edit') edit(li);
    else if (b.dataset.mem === 'both') post({ action: 'both', id: li.dataset.fact }).then(reload, fail);
    else if (b.dataset.mem) {
      b.disabled = true;
      decide([li.dataset.fact], b.dataset.mem).then(function () {
        if (li.querySelector('.amem-note')) { reload(); return; } // the other side of a contradiction has changed too
        li.remove();
        countPicked();
      }, function (e) { b.disabled = false; fail(e); });
    } else if (b.dataset.bulk === 'delete') {
      if (confirm(T.del)) post({ action: 'delete', ids: picked().join(',') }).then(reload, fail);
    } else if (b.dataset.bulk) {
      decide(picked(), b.dataset.bulk).then(reload, fail);
    } else if (b.dataset.read === 'notes') {
      read({ notes: 1, profile: $('amem-notes-model').value });
    } else if (b.dataset.read && confirm(T.confirm.replace('{sum}', $('amem-estimate').textContent))) {
      read({ chats: chosen().join(','), profile: $('amem-model').value, trial: b.dataset.read === 'trial' ? 1 : '' });
    }
  });

  $('amem-paste').addEventListener('submit', function (ev) {
    ev.preventDefault();
    post({ action: 'paste', text: this.text.value, date: this.date.value }).then(reload, fail);
  });
  countPicked();
})();
