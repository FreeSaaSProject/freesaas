(function () {
  'use strict';

  function boot() {
    // "I am sure" gate: the hide button stays disabled until the box is ticked.
    document.querySelectorAll('.advisor-hide-form').forEach(function (form) {
      var box = form.querySelector('[data-advisor-sure]');
      var btn = form.querySelector('[data-advisor-hide-submit]');
      if (!box || !btn) return;
      box.addEventListener('change', function () { btn.disabled = !box.checked; });
    });

    // Owner action forms may carry a confirm text.
    document.querySelectorAll('form[data-advisor-confirm]').forEach(function (form) {
      form.addEventListener('submit', function (ev) {
        if (!window.confirm(form.getAttribute('data-advisor-confirm') || '')) {
          ev.preventDefault();
        }
      });
    });

    // "All checks" list: text + state filter.
    var checks = document.querySelector('[data-advisor-checks]');
    if (checks) {
      var q = checks.querySelector('[data-advisor-checks-q]');
      var st = checks.querySelector('[data-advisor-checks-status]');
      var rows = checks.querySelectorAll('.advisor-check');
      var apply = function () {
        var needle = (q.value || '').trim().toLowerCase();
        var want = st.value || '';
        rows.forEach(function (li) {
          var okText = needle === '' || (li.getAttribute('data-text') || '').indexOf(needle) !== -1;
          var okState = want === '' || li.getAttribute('data-status') === want;
          li.hidden = !(okText && okState);
        });
      };
      q.addEventListener('input', apply);
      st.addEventListener('change', apply);
    }

    var recalc = document.querySelector('[data-advisor-recalc]');
    var overlay = document.getElementById('advisor-job-overlay');
    if (!recalc || !overlay) return;

    function mountPanel() {
      if (!window.LongJobPanel) {
        setTimeout(mountPanel, 30);
        return null;
      }
      return window.LongJobPanel.mount({
        root: overlay,
        startUrl: '/advisor/longjob',
        tickUrl: '/advisor/longjob',
        cancelUrl: '/advisor/longjob',
        dualBars: false,
        showBytes: false,
        csrf: window.ADVISOR_CSRF || '',
        i18n: window.ADVISOR_I18N || {}
      });
    }

    var panel = null;
    recalc.addEventListener('click', function () {
      if (!panel) panel = mountPanel();
      if (!panel) return;
      var fd = new FormData();
      panel.runFormData(fd, {});
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
