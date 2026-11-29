(function () {
  var TAG_RE = /\s*\[депо:[^\]]+\]\s*/g;

  function stripTag(value) {
    return String(value || '').replace(TAG_RE, ' ').replace(/\s+/g, ' ').trim();
  }

  function cleanNum(value) {
    return String(value || '').replace(/\s+/g, '').replace(/,/g, '.').replace(/%/g, '');
  }

  function fieldEl(box, key) {
    return box.querySelector('[data-la-depo-field="' + key + '"]');
  }

  function setTag(descr, tag) {
    var base = stripTag(descr.value);
    descr.value = tag ? (base ? base + ' ' : '') + tag : base;
    descr.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function buildTag(box) {
    var v = function (key) {
      var el = fieldEl(box, key);
      return el ? String(el.value || '').trim() : '';
    };
    var summ = cleanNum(v('open_summ')) || '0';
    var income = cleanNum(v('income')) || '0';
    var rate = cleanNum(v('rate')) || '0';
    return '[депо:' + summ + '|' + income + '|' + rate + '%|' + v('open') + '|' + v('close') + ']';
  }

  // Mirrors DepoTagParser::parse (new 5-part and legacy sum|rate%|close formats).
  function fillFromTag(box, raw) {
    var m = /\[депо:([^\]]+)\]/.exec(String(raw || ''));
    if (!m) return;
    var p = m[1].split('|');
    var isNew = (p[2] !== undefined && p[2].indexOf('%') !== -1)
      || (p.length >= 5 && p[1] !== undefined && p[1].indexOf('%') === -1);
    var vals = isNew
      ? { open_summ: p[0], income: p[1], rate: p[2], open: p[3], close: p[4] }
      : { open_summ: p[0], income: '', rate: p[1], open: '', close: p[2] };
    Object.keys(vals).forEach(function (key) {
      var el = fieldEl(box, key);
      if (el) {
        el.value = String(vals[key] || '').replace(/%/g, '').trim();
      }
    });
  }

  function syncAccount(form, box) {
    var sel = form.querySelector('[name="account_id"]');
    var accId = sel ? String(sel.value || '') : '';
    var ids = String(box.getAttribute('data-la-depo-accounts') || '').split(',');
    var on = accId !== '' && ids.indexOf(accId) !== -1;
    if (on) {
      box.removeAttribute('hidden');
    } else {
      box.setAttribute('hidden', 'hidden');
    }
    var prevs = box.querySelectorAll('[data-la-depo-prev-account]');
    for (var i = 0; i < prevs.length; i++) {
      if (prevs[i].getAttribute('data-la-depo-prev-account') === accId) {
        prevs[i].removeAttribute('hidden');
      } else {
        prevs[i].setAttribute('hidden', 'hidden');
      }
    }
  }

  function bind(box) {
    if (box.getAttribute('data-la-depo-bound') === '1') return;
    box.setAttribute('data-la-depo-bound', '1');
    var form = box.closest('form');
    if (!form) return;
    var descr = form.querySelector('[name="descr"]');

    box.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('button') : null;
      if (!btn || !box.contains(btn) || !descr) return;
      if (btn.hasAttribute('data-la-depo-insert')) {
        e.preventDefault();
        setTag(descr, buildTag(box));
      } else if (btn.hasAttribute('data-la-depo-clear')) {
        e.preventDefault();
        setTag(descr, '');
      } else if (btn.hasAttribute('data-la-depo-tag')) {
        e.preventDefault();
        var raw = btn.getAttribute('data-la-depo-tag') || '';
        setTag(descr, raw);
        fillFromTag(box, raw);
      }
    });

    var sel = form.querySelector('[name="account_id"]');
    if (sel) {
      sel.addEventListener('change', function () {
        syncAccount(form, box);
      });
    }
  }

  function init() {
    var boxes = document.querySelectorAll('[data-la-depo]');
    for (var i = 0; i < boxes.length; i++) {
      bind(boxes[i]);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
