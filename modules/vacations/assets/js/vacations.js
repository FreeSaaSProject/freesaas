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

    var uStart = document.getElementById('vacUnpaidStart');
    var uDays = document.getElementById('vacUnpaidDays');
    var uEnd = document.getElementById('vacUnpaidEnd');

    function pad(n) {
      return (n < 10 ? '0' : '') + n;
    }

    // Unpaid request: end date = start + days - 1 (any length up to the configured max).
    function unpaidRange() {
      if (!uStart || !uDays || !/^\d{4}-\d{2}-\d{2}$/.test(uStart.value)) {
        return null;
      }
      var days = parseInt(uDays.value, 10);
      var max = parseInt(uDays.getAttribute('max') || '0', 10);
      if (!(days >= 1) || (max > 0 && days > max)) {
        return null;
      }
      var p = uStart.value.split('-');
      var from = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2]));
      var to = new Date(from.getTime() + (days - 1) * 86400000);
      function fmt(d) {
        return pad(d.getUTCDate()) + '.' + pad(d.getUTCMonth() + 1) + '.' + d.getUTCFullYear();
      }
      return { from: fmt(from), to: fmt(to), days: days };
    }

    function syncUnpaid() {
      if (!uEnd) {
        return;
      }
      var r = unpaidRange();
      uEnd.textContent = r ? (uEnd.getAttribute('data-unit') || '{date}').replace('{date}', r.to) : '';
    }

    if (uStart && uDays) {
      uStart.addEventListener('input', syncUnpaid);
      uDays.addEventListener('input', syncUnpaid);
      syncUnpaid();
    }

    function open() {
      if (uStart && uDays) {
        var r = unpaidRange();
        if (!r) {
          (uDays.reportValidity ? uDays.reportValidity() : uDays.focus());
          return;
        }
        dates.textContent = r.from + ' – ' + r.to + ' (' + r.days + ')';
      } else {
        if (!select || !select.value) {
          select && select.focus();
          return;
        }
        dates.textContent = select.options[select.selectedIndex].text.trim();
      }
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
