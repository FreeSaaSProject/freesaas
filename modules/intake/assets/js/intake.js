(function () {
  'use strict';
  document.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('[data-intake-copy]') : null;
    if (!btn) {
      return;
    }
    var text = btn.getAttribute('data-intake-copy') || '';
    var done = function () {
      var prev = btn.textContent;
      btn.textContent = btn.getAttribute('data-intake-copied') || prev;
      setTimeout(function () { btn.textContent = prev; }, 1500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done);
      return;
    }
    var ta = document.createElement('textarea');
    ta.value = text;
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ }
    document.body.removeChild(ta);
  });
})();
