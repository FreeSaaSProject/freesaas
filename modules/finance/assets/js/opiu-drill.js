(function () {
  'use strict';

  function closest(el, sel) {
    while (el && el.nodeType === 1) {
      if (el.matches(sel)) return el;
      el = el.parentElement;
    }
    return null;
  }

  function fmtMoney(n) {
    var x = Number(n) || 0;
    return window.nfmt ? window.nfmt(x, 2) : x.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  }

  function ensurePanel() {
    var p = document.getElementById('finance-opiu-drill');
    if (p) return p;
    p = document.createElement('div');
    p.id = 'finance-opiu-drill';
    p.className = 'finance-opiu-drill';
    p.hidden = true;
    p.innerHTML =
      '<div class="finance-opiu-drill-head">' +
      '<strong data-drill-title></strong>' +
      '<button type="button" class="btn-secondary" data-drill-close>×</button>' +
      '</div>' +
      '<p class="muted" data-drill-sum></p>' +
      '<div class="finance-opiu-drill-body" data-drill-body></div>';
    document.body.appendChild(p);
    p.querySelector('[data-drill-close]').addEventListener('click', function () {
      p.hidden = true;
    });
    return p;
  }

  document.addEventListener('click', function (ev) {
    var tog = closest(ev.target, '[data-finance-dir-toggle]');
    if (tog) {
      ev.preventDefault();
      var id = tog.getAttribute('aria-controls');
      var detail = id ? document.getElementById(id) : null;
      if (!detail) return;
      var open = detail.hasAttribute('hidden');
      if (open) {
        detail.removeAttribute('hidden');
        tog.setAttribute('aria-expanded', 'true');
        tog.textContent = '▾';
      } else {
        detail.setAttribute('hidden', 'hidden');
        tog.setAttribute('aria-expanded', 'false');
        tog.textContent = '▸';
      }
      return;
    }

    var a = closest(ev.target, 'a[data-opiu-drill]');
    if (!a) return;
    ev.preventDefault();
    var url = a.getAttribute('href');
    if (!url) return;
    var panel = ensurePanel();
    panel.hidden = false;
    panel.querySelector('[data-drill-title]').textContent = a.getAttribute('data-opiu-drill-label') || a.textContent || '';
    panel.querySelector('[data-drill-sum]').textContent = '…';
    panel.querySelector('[data-drill-body]').innerHTML = '';
    fetch(url, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        if (!data || !data.ok) {
          panel.querySelector('[data-drill-sum]').textContent = 'Error';
          return;
        }
        panel.querySelector('[data-drill-sum]').textContent =
          (data.count || 0) + ' · Σ ' + fmtMoney(data.sum);
        var body = panel.querySelector('[data-drill-body]');
        var html = '<table class="finance-opiu-drill-table"><tbody>';
        (data.items || []).forEach(function (it) {
          var d = it.dt ? new Date(it.dt * 1000) : null;
          var ds = d
            ? ('0' + d.getDate()).slice(-2) +
              '.' +
              ('0' + (d.getMonth() + 1)).slice(-2) +
              '.' +
              d.getFullYear()
            : '';
          var label = (it.label || '#' + it.id).replace(/</g, '&lt;');
          var href = it.href || '#';
          html +=
            '<tr><td>' +
            ds +
            '</td><td class="num">' +
            fmtMoney(it.summ) +
            '</td><td><a href="' +
            href +
            '">' +
            label +
            '</a></td></tr>';
        });
        html += '</tbody></table>';
        body.innerHTML = html;
      })
      .catch(function () {
        panel.querySelector('[data-drill-sum]').textContent = 'Error';
      });
  });
})();
