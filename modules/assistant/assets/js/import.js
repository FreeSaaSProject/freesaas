/* /assistant/import: sends the archive in parts, starts and continues the import. */
(function () {
  'use strict';
  var root = document.getElementById('aimport');
  if (!root) return;
  var URL_ = '/assistant/import';
  var T = JSON.parse(root.dataset.i18n);
  var $ = function (id) { return document.getElementById(id); };

  function post(url, body) {
    return fetch(url, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': root.dataset.csrf }, body: body }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (d.ok) return d;
        var e = new Error(d.error || T.failed);
        e.final = r.status === 400; // the server has explained why; repeating will not help
        throw e;
      });
    });
  }
  function form(data) {
    var f = new FormData();
    Object.keys(data).forEach(function (k) { f.set(k, data[k]); });
    return f;
  }

  // ——— Upload: a broken connection is retried, a closed page continues from the received part ———
  var file = $('aimport-file');
  if (file) {
    var bar = $('aimport-progress');
    var stop = false;
    var fail = function (e) {
      $('aimport-error').textContent = e.message;
      $('aimport-error').hidden = false;
      bar.hidden = true;
      $('aimport-drop').hidden = false;
    };
    var send = function (f) {
      stop = false;
      $('aimport-error').hidden = true;
      $('aimport-drop').hidden = true;
      bar.hidden = false;
      var show = function (n) {
        var p = Math.floor(n / f.size * 100);
        bar.querySelector('progress').value = p;
        bar.querySelector('span').textContent = T.uploading.replace('{n}', Math.round(n / 1048576)).replace('{total}', Math.round(f.size / 1048576));
      };
      show(0);
      post(URL_, form({ action: 'upload', name: f.name, size: f.size, modified: f.lastModified })).then(function (u) {
        var next = function (at, tries) {
          show(at);
          if (stop) { location.reload(); return null; }
          var q = '?action=part&import_id=' + u.id + '&offset=' + at;
          var part = new Blob([f.slice(at, at + u.part)], { type: 'application/octet-stream' });
          return post(URL_ + q, part).then(function (r) {
            if (r.done) { location.reload(); return null; }
            return next(r.offset, 0);
          }, function (e) {
            if (e.final || tries >= 5) throw e;
            return new Promise(function (ok) { setTimeout(ok, 1000 * (tries + 1)); }).then(function () { return next(at, tries + 1); });
          });
        };
        if (u.offset >= f.size) { location.reload(); return null; }
        return next(u.offset, 0);
      }).catch(fail);
    };
    file.addEventListener('change', function () { if (file.files[0]) send(file.files[0]); });
    var drop = $('aimport-drop');
    ['dragover', 'dragleave', 'drop'].forEach(function (n) {
      drop.addEventListener(n, function (ev) {
        ev.preventDefault();
        drop.classList.toggle('is-over', n === 'dragover');
        if (n === 'drop' && ev.dataTransfer.files[0]) send(ev.dataTransfer.files[0]);
      });
    });
  }

  // ——— Overview and import ———
  var panel = null;
  function run(fd) {
    panel = panel || window.LongJobPanel.mount({
      root: $('aimport-overlay'), startUrl: URL_, tickUrl: URL_, cancelUrl: URL_, showBytes: false, csrf: root.dataset.csrf, i18n: T,
      onDone: function () { location.reload(); }
    });
    fd.set('import_id', root.dataset.id);
    panel.runFormData(fd, {});
  }
  if ($('aimport-form')) {
    $('aimport-form').addEventListener('submit', function (ev) { ev.preventDefault(); run(new FormData(this)); });
  }
  if ($('aimport-later')) {
    $('aimport-later').addEventListener('submit', function (ev) {
      ev.preventDefault();
      var f = new FormData(this);
      f.set('action', 'save');
      f.set('import_id', this.dataset.id);
      post(URL_, f).then(function () { location.reload(); }, function (e) { alert(e.message); });
    });
  }
  root.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-aimport]');
    if (!b) return;
    if (b.dataset.aimport === 'run') run(new FormData());
    if (b.dataset.aimport === 'pause') stop = true;
    if (b.dataset.aimport === 'discard' && confirm(T.discard)) {
      post(URL_, form({ action: 'discard', import_id: root.dataset.id })).then(function () { location.reload(); }, function (e) { alert(e.message); });
    }
  });
  window.addEventListener('load', function () {
    if (root.querySelector('[data-auto]')) run(new FormData());
  });

  // ——— Permission for external models ———
  root.querySelectorAll('[data-egress]').forEach(function (c) {
    c.indeterminate = c.dataset.part === '1';
    c.addEventListener('change', function () {
      root.querySelectorAll('[data-egress]').forEach(function (x) { x.disabled = true; });
      post(URL_, form({ action: 'egress', project_id: c.dataset.egress, allowed: c.checked ? 1 : '' })).then(function () { location.reload(); }, function (e) { alert(e.message); location.reload(); });
    });
  });
})();
