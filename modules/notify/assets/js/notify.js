/* Notify screens: the rule form redraws itself for each choice (server renders it), long lists get a filter. */
(function () {
  'use strict';

  function filters(root) {
    root.querySelectorAll('[data-nf-filter]').forEach(function (box) {
      if (box.getAttribute('data-nf-ready') || box.children.length < 13) return;
      box.setAttribute('data-nf-ready', '1');
      var input = document.createElement('input');
      input.type = 'search';
      input.className = 'nf-filter';
      input.placeholder = box.getAttribute('data-nf-filter');
      input.setAttribute('aria-label', input.placeholder);
      input.addEventListener('input', function (e) {
        e.stopPropagation();
        var q = input.value.trim().toLowerCase();
        Array.prototype.forEach.call(box.children, function (el) {
          el.style.display = q === '' || el.textContent.toLowerCase().indexOf(q) >= 0 ? '' : 'none';
        });
      });
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
      });
      box.parentNode.insertBefore(input, box);
    });
  }

  function ruleForm(form) {
    var seq = 0;
    var timer = 0;

    function load(step, whole) {
      var mine = ++seq;
      var data = new FormData(form);
      data.set('refresh', step);
      if (whole) form.classList.add('is-busy');
      return fetch(window.location.href, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'text/html' } })
        .then(function (r) {
          if (!r.ok) throw new Error(String(r.status));
          return r.text();
        })
        .then(function (html) {
          if (mine !== seq) return;
          var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('notify-rule-form');
          if (!fresh) throw new Error('no form');
          if (whole) swap(fresh); else summary(fresh);
        })
        .catch(function () {
          if (mine !== seq || !whole) return;
          // Session expired or the network failed: let the browser show the real answer.
          var hidden = document.createElement('input');
          hidden.type = 'hidden';
          hidden.name = 'refresh';
          hidden.value = step;
          form.appendChild(hidden);
          HTMLFormElement.prototype.submit.call(form);
        });
    }

    function summary(fresh) {
      var from = fresh.querySelectorAll('[data-nf-summary]');
      form.querySelectorAll('[data-nf-summary]').forEach(function (el, i) {
        if (from[i]) el.innerHTML = from[i].innerHTML;
      });
      var name = form.querySelector('[name="name"]');
      var freshName = fresh.querySelector('[name="name"]');
      if (name && freshName) name.placeholder = freshName.placeholder;
    }

    function swap(fresh) {
      var active = document.activeElement;
      var name = active && form.contains(active) ? active.getAttribute('name') : '';
      var value = active && active.type === 'radio' ? active.value : null;
      form.querySelectorAll('[data-nf-details]').forEach(function (d) {
        var twin = fresh.querySelector('[data-nf-details="' + d.getAttribute('data-nf-details') + '"]');
        if (twin && d.open) twin.open = true;
      });
      form.innerHTML = fresh.innerHTML;
      form.classList.remove('is-busy');
      filters(form);
      if (name && name !== 'refresh') {
        Array.prototype.some.call(form.elements, function (el) {
          if (el.name !== name || (value !== null && el.value !== value)) return false;
          el.focus({ preventScroll: true });
          return true;
        });
      }
    }

    form.addEventListener('submit', function (e) {
      var b = e.submitter;
      if (!b || b.name !== 'refresh') return;
      e.preventDefault();
      clearTimeout(timer);
      load(b.value, true);
    });
    form.addEventListener('change', function (e) {
      clearTimeout(timer);
      if (e.target.hasAttribute('data-nf-refresh')) load('1', true);
      else timer = setTimeout(function () { load('1', false); }, 150);
    });
    form.addEventListener('input', function (e) {
      if (e.target.matches('textarea, input[type="text"], input[type="number"], input[type="time"]')) {
        clearTimeout(timer);
        timer = setTimeout(function () { load('1', false); }, 500);
      }
    });
    form.addEventListener('click', function (e) {
      var chip = e.target.closest('[data-nf-var]');
      var text = form.querySelector('[data-nf-text]');
      if (!chip || !text) return;
      text.setRangeText(chip.getAttribute('data-nf-var'), text.selectionStart, text.selectionEnd, 'end');
      text.focus();
      text.dispatchEvent(new Event('input', { bubbles: true }));
    });
  }

  function boot() {
    filters(document);
    var form = document.querySelector('[data-nf-form]');
    if (form && window.fetch && window.DOMParser) ruleForm(form);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
