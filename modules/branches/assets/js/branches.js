(function () {
  'use strict';

  /** /branches/readiness: preview / apply attach via LongJobPanel (chunked ticks). */
  function initReadiness() {
    var form = document.querySelector('form[data-branches-readiness]');
    var boot = document.getElementById('branches-readiness-boot');
    var overlay = document.getElementById('branches-readiness-overlay');
    if (!form || !boot || !overlay) return;

    var tries = 0;
    function start() {
      if (!window.LongJobPanel) {
        if (++tries < 80) setTimeout(start, 50);
        return;
      }
      var i18n = {};
      try { i18n = JSON.parse(boot.getAttribute('data-i18n') || '{}'); } catch (e) { i18n = {}; }
      var csrf = boot.getAttribute('data-csrf') || (window.freesaasCsrfToken ? window.freesaasCsrfToken() : '');
      var busy = false;
      var panel = LongJobPanel.mount({
        root: overlay,
        startUrl: form.getAttribute('action'),
        tickUrl: form.getAttribute('action'),
        cancelUrl: form.getAttribute('action'),
        dualBars: false,
        showBytes: false,
        csrf: csrf,
        i18n: i18n,
        // Clean URL: never re-trigger ?autostart=1 on reload.
        onOk: function () { window.location.href = form.getAttribute('action'); }
      });
      if (!panel) return;

      function run(dry) {
        if (busy) return;
        var fd = new FormData(form);
        fd.delete('action');
        if (!fd.getAll('scopes[]').length) {
          window.alert(i18n.empty || 'Nothing selected');
          return;
        }
        fd.set('dry_run', dry ? '1' : '0');
        busy = true;
        panel.runFormData(fd, { title: dry ? (i18n.titlePreview || i18n.title) : i18n.title })
          .then(function () { busy = false; }, function () { busy = false; });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        e.stopImmediatePropagation();
        var btn = e.submitter || document.activeElement;
        var dry = !btn || btn.getAttribute('data-dry-run') !== '0';
        if (!dry) {
          var msg = form.getAttribute('data-confirm') || '';
          if (msg && !window.confirm(msg)) return;
        }
        run(dry);
      }, true);

      if (form.getAttribute('data-autostart') === '1') {
        run(false);
      }
    }
    start();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initReadiness);
  } else {
    initReadiness();
  }
})();
