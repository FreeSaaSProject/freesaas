(function () {
  'use strict';

  // Length slider: snap to the nearest allowed value (the server rule skips lengths that
  // would leave a remainder below the minimum), update the label live.
  function initSlider() {
    var range = document.querySelector('input[data-vac-len]');
    if (!range) {
      return;
    }
    var out = document.querySelector('[data-vac-len-out]');
    var unit = range.getAttribute('data-unit') || '{n}';
    var allowed = (range.getAttribute('data-allowed') || '').split(',').map(Number).filter(Boolean);

    function snap() {
      var v = Number(range.value);
      if (allowed.length && allowed.indexOf(v) === -1) {
        var best = allowed[0];
        allowed.forEach(function (n) {
          if (Math.abs(n - v) < Math.abs(best - v)) {
            best = n;
          }
        });
        range.value = String(best);
      }
      if (out) {
        out.textContent = unit.replace('{n}', range.value);
      }
    }

    range.addEventListener('input', snap);
    range.addEventListener('change', snap);
  }

  function init() {
    initSlider();
    var form = document.getElementById('vacBookForm');
    var dlg = document.getElementById('vacConfirm');
    if (!form || !dlg) {
      return;
    }
    var select = document.getElementById('vacBookSelect');
    var dates = document.getElementById('vacConfirmDates');
    var ask = form.querySelector('[data-vac-ask]');
    var yes = dlg.querySelector('[data-vac-yes]');
    var no = dlg.querySelector('[data-vac-no]');

    function open() {
      if (!select || !select.value) {
        select && select.focus();
        return;
      }
      dates.textContent = select.options[select.selectedIndex].text.trim();
      if (typeof dlg.showModal === 'function') {
        dlg.showModal();
      } else {
        dlg.setAttribute('open', 'open');
      }
    }

    function close() {
      if (typeof dlg.close === 'function') {
        dlg.close();
      } else {
        dlg.removeAttribute('open');
      }
    }

    ask && ask.addEventListener('click', open);
    no && no.addEventListener('click', close);
    yes && yes.addEventListener('click', function () {
      close();
      form.submit();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
