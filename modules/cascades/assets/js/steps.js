/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function () {
  'use strict';
  function initModes() {
    document.querySelectorAll('form').forEach(function (form) {
      var radios = form.querySelectorAll('[data-cascades-mode]');
      if (!radios.length) { return; }
      function apply() {
        var val = '';
        radios.forEach(function (r) { if (r.checked) { val = r.value; } });
        form.querySelectorAll('[data-cascades-mode-box]').forEach(function (box) {
          var on = box.getAttribute('data-cascades-mode-box') === val;
          box.hidden = !on;
          box.querySelectorAll('input, select, textarea, button').forEach(function (el) { el.disabled = !on; });
        });
      }
      radios.forEach(function (r) { r.addEventListener('change', apply); });
      apply();
    });
  }

  // ——— Редактор шагов каскада ———
  function initSteps() {
    var box = document.querySelector('[data-cascades-steps]');
    var tpl = document.querySelector('[data-cascades-step-tpl]');
    var add = document.querySelector('[data-cascades-step-add]');
    if (!box || !tpl || !add) { return; }
    function renumber() {
      var steps = box.querySelectorAll('[data-cascades-step]');
      steps.forEach(function (st, i) {
        var n = st.querySelector('[data-cascades-step-n]');
        if (n) { n.textContent = String(i + 1); }
        // SMS — без ожидания (последний шаг).
        var ch = st.querySelector('[data-cascades-step-ch]');
        var wait = st.querySelector('[data-cascades-step-wait]');
        if (ch && wait) { wait.style.visibility = ch.value === 'sms' ? 'hidden' : ''; }
      });
      add.disabled = steps.length >= 8;
    }
    function bind(st) {
      var ch = st.querySelector('[data-cascades-step-ch]');
      if (ch) { ch.addEventListener('change', renumber); }
      var del = st.querySelector('[data-cascades-step-del]');
      if (del) {
        del.addEventListener('click', function () {
          if (box.querySelectorAll('[data-cascades-step]').length > 1) { st.remove(); renumber(); }
        });
      }
      var up = st.querySelector('[data-cascades-step-up]');
      if (up) {
        up.addEventListener('click', function () {
          var prev = st.previousElementSibling;
          if (prev) { box.insertBefore(st, prev); renumber(); }
        });
      }
    }
    box.querySelectorAll('[data-cascades-step]').forEach(bind);
    add.addEventListener('click', function () {
      var node = tpl.content.firstElementChild.cloneNode(true);
      box.appendChild(node);
      bind(node);
      renumber();
    });
    renumber();
  }

  initModes();
  initSteps();
})();
