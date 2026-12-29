(function () {
  // Bank balance: strip spaces/nbsp; comma→dot also handled by core.js data-money-input twin.
  function normalizeBank(value) {
    return String(value || '')
      .replace(/[\u200B-\u200D\u2060\uFEFF]/g, '')
      .replace(/\s+/g, '')
      .replace(/,/g, '.');
  }

  document.addEventListener('input', function (e) {
    var el = e.target;
    if (!el || !el.getAttribute || el.getAttribute('data-ledger-bank-normalize') === null) {
      return;
    }
    var next = normalizeBank(el.value);
    if (next !== el.value) {
      el.value = next;
    }
  });

  function readTypeMeta(form) {
    var node = form.querySelector('#ledger-type-meta');
    if (!node) {
      return {};
    }
    try {
      return JSON.parse(node.textContent || '{}') || {};
    } catch (err) {
      return {};
    }
  }

  function setHidden(el, hidden) {
    if (!el) {
      return;
    }
    if (hidden) {
      el.setAttribute('hidden', 'hidden');
    } else {
      el.removeAttribute('hidden');
    }
  }

  function applyTypeFields(form, typeId, opts) {
    opts = opts || {};
    var metaMap = readTypeMeta(form);
    var meta = typeId && metaMap[typeId] ? metaMap[typeId] : null;
    var hasType = !!meta;

    setHidden(form.querySelector('[data-ledger-field="direction"]'), !hasType);
    setHidden(form.querySelector('[data-ledger-field="account"]'), !hasType);
    setHidden(form.querySelector('[data-ledger-field="payment"]'), !(hasType && Number(meta.payment_enabled) > 0));
    setHidden(form.querySelector('[data-ledger-field="user_payment"]'), !(hasType && Number(meta.user_payment_enabled) > 0));
    var supplierOn = hasType && Number(meta.supplier_enabled) > 0;
    setHidden(form.querySelector('[data-ledger-field="supplier"]'), !supplierOn);
    setHidden(form.querySelector('[data-ledger-field="act"]'), !(hasType && Number(meta.act_in_enabled) > 0));
    setHidden(form.querySelector('[data-ledger-field="act_not_req"]'), !(hasType && Number(meta.act_in_enabled) > 0));
    var metaGated = form.querySelectorAll('[data-ledger-requires-meta]');
    for (var mi = 0; mi < metaGated.length; mi++) {
      var gateEl = metaGated[mi];
      var metaKey = gateEl.getAttribute('data-ledger-requires-meta') || '';
      var metaOn = hasType && metaKey !== '' && Number(meta[metaKey]) > 0;
      if (metaKey === 'fund_link') {
        var hasFundOpts = gateEl.getAttribute('data-ledger-fund-has-options') === '1';
        var fundSel = gateEl.querySelector('select[name="fund_movement_id"]');
        var hasFundVal = !!(fundSel && Number(fundSel.value) > 0);
        metaOn = metaOn && (hasFundOpts || hasFundVal);
      }
      setHidden(gateEl, !metaOn);
      var gatedInputs = gateEl.querySelectorAll('input, select, textarea');
      for (var gi = 0; gi < gatedInputs.length; gi++) {
        gatedInputs[gi].disabled = !metaOn;
      }
    }
    setHidden(form.querySelector('[data-ledger-field="unconfirmed"]'), !hasType);
    setHidden(form.querySelector('[data-ledger-field="promised"]'), !hasType);
    setHidden(form.querySelector('[data-ledger-splits]'), !hasType);
    setHidden(form.querySelector('[data-ledger-accrual]'), !hasType);
    setHidden(form.querySelector('[data-ledger-refund]'), !hasType);
    setHidden(form.querySelector('[data-ledger-save]'), !hasType);
    setHidden(form.querySelector('[data-ledger-type-hint]'), hasType);
    syncPromiseExecuted(form);
    syncPromiseSummary(form);

    var dirRadios = form.querySelectorAll('input[name="direction"]');
    for (var di = 0; di < dirRadios.length; di++) {
      dirRadios[di].required = hasType;
    }

    var accountSel = form.querySelector('#ledger-move-account, [name="account_id"]');
    if (accountSel) {
      accountSel.required = hasType;
      if (hasType && opts.applyDefaultAccount) {
        var defAcc = String(meta.account_id || '0');
        if ((!accountSel.value || accountSel.value === '0') && defAcc !== '0') {
          accountSel.value = defAcc;
        }
      }
    }

    var supplierSel = form.querySelector('#ledger-move-supplier, [data-ledger-supplier-select]');
    if (supplierSel) {
      supplierSel.required = supplierOn;
      if (!supplierOn) {
        supplierSel.value = '';
      }
    }
  }

  function syncPromiseExecuted(form) {
    var dateEl = form.querySelector('[data-ledger-promised-date]');
    var execWrap = form.querySelector('[data-ledger-promised-executed]');
    if (!dateEl || !execWrap) {
      return;
    }
    var raw = String(dateEl.value || '').trim();
    var show = false;
    if (raw) {
      var ts = Date.parse(raw + 'T00:00:00');
      show = !isNaN(ts) && ts <= Date.now();
    }
    setHidden(execWrap, !show);
    if (!show) {
      var cb = execWrap.querySelector('input[name="promise_executed"]');
      if (cb) {
        cb.checked = false;
      }
    }
  }

  function syncPromiseSummary(form) {
    var details = form.querySelector('details[data-ledger-field="promised"]');
    var dateEl = form.querySelector('[data-ledger-promised-date]');
    if (!details || !dateEl) {
      return;
    }
    var summary = details.querySelector('summary');
    if (!summary) {
      return;
    }
    var raw = String(dateEl.value || '').trim();
    // Only the date chip — never touch the legend text node / [data-ledger-promised-label].
    var muted = summary.querySelector('[data-ledger-promised-date-label]');
    if (raw) {
      if (!muted) {
        muted = document.createElement('span');
        muted.className = 'muted';
        muted.setAttribute('data-ledger-promised-date-label', '1');
        summary.appendChild(document.createTextNode(' '));
        summary.appendChild(muted);
      }
      muted.textContent = raw;
    } else if (muted) {
      var prev = muted.previousSibling;
      // Drop only the spacer before the chip, not the legend text.
      if (prev && prev.nodeType === 3 && /^\s*$/.test(prev.textContent || '')) {
        summary.removeChild(prev);
      }
      summary.removeChild(muted);
    }
  }

  function clearPromise(form) {
    var dateEl = form.querySelector('[data-ledger-promised-date]');
    var execWrap = form.querySelector('[data-ledger-promised-executed]');
    var details = form.querySelector('details[data-ledger-field="promised"]');
    if (dateEl) {
      dateEl.value = '';
      if (typeof dateEl.setCustomValidity === 'function') {
        dateEl.setCustomValidity('');
      }
    }
    if (execWrap) {
      var cb = execWrap.querySelector('input[name="promise_executed"]');
      if (cb) {
        cb.checked = false;
      }
      setHidden(execWrap, true);
    }
    if (details) {
      details.removeAttribute('open');
    }
    syncPromiseSummary(form);
  }

  function prevFill(form, field, val) {
    if (field === 'direction') {
      var radios = form.querySelectorAll('input[name="direction"]');
      for (var i = 0; i < radios.length; i++) {
        radios[i].checked = String(radios[i].value) === String(val);
      }
      return;
    }
    var el = form.querySelector('[name="' + field + '"]');
    if (el) {
      el.value = String(val);
    }
  }

  function reloadNewWithType(form, typeId) {
    var params = new URLSearchParams();
    if (typeId) {
      params.set('type_id', typeId);
    }
    var descr = form.querySelector('[name="descr"]');
    var summ = form.querySelector('[name="summ"]');
    var dt = form.querySelector('[name="dt"]');
    var account = form.querySelector('[name="account_id"]');
    var supplier = form.querySelector('[name="supplier_id"]');
    var dir = form.querySelector('input[name="direction"]:checked');
    if (descr && descr.value) params.set('descr', descr.value);
    if (summ && summ.value) params.set('summ', summ.value);
    if (dt && dt.value) params.set('dt', dt.value);
    if (account && account.value) params.set('account_id', account.value);
    if (supplier && supplier.value) params.set('supplier_id', supplier.value);
    if (dir) params.set('direction', dir.value);
    // Keep list return URL across type-reload (filters + page).
    var cur = new URLSearchParams(window.location.search);
    var ret = cur.get('ret');
    if (ret) {
      params.set('ret', ret);
    } else {
      var retInput = form.querySelector('input[name="ret"]');
      if (retInput && retInput.value) {
        params.set('ret', retInput.value);
      }
    }
    var qs = params.toString();
    // Full navigation — core.js click handler does not run; keep ret manually.
    window.location.href = '/ledger/moves/new' + (qs ? '?' + qs : '');
  }

  // Live hints under the sum field: subscribers of ledger.moves.preview (e.g. fund overdraft) render HTML.
  function bindPreview(form) {
    var box = form.querySelector('[data-ledger-preview]');
    if (!box) {
      return;
    }
    var timer = null;
    var seq = 0;
    function val(name) {
      var el = form.querySelector('[name="' + name + '"]');
      return el ? String(el.value || '') : '';
    }
    function dir() {
      var checked = form.querySelector('input[name="direction"]:checked');
      return checked ? String(checked.value) : '';
    }
    function run() {
      var mine = ++seq;
      var q = new URLSearchParams({
        id: box.getAttribute('data-move-id') || '0',
        type_id: val('type_id'),
        account_id: val('account_id'),
        direction: dir(),
        summ: val('summ'),
        dt: val('dt')
      });
      fetch((box.getAttribute('data-url') || '/ledger/moves/preview') + '?' + q.toString(), {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' }
      }).then(function (r) {
        return r.json();
      }).then(function (data) {
        if (mine !== seq || !data) {
          return;
        }
        var html = String(data.html || '');
        box.innerHTML = html;
        if (html === '') {
          box.setAttribute('hidden', 'hidden');
        } else {
          box.removeAttribute('hidden');
        }
      }).catch(function () {});
    }
    function schedule() {
      if (timer) {
        window.clearTimeout(timer);
      }
      timer = window.setTimeout(run, 250);
    }
    form.addEventListener('input', function (e) {
      var n = e.target && e.target.name;
      if (n === 'summ' || n === 'dt' || n === 'account_id' || n === 'type_id') {
        schedule();
      }
    });
    form.addEventListener('change', function (e) {
      var n = e.target && e.target.name;
      if (n === 'direction' || n === 'type_id' || n === 'account_id' || n === 'summ' || n === 'dt') {
        schedule();
      }
    });
    schedule();
  }

  function bindMoveForm(form) {
    if (!form || form.getAttribute('data-ledger-bound') === '1') {
      return;
    }
    form.setAttribute('data-ledger-bound', '1');
    bindPreview(form);
    var typeSel = form.querySelector('[data-ledger-type-select]');
    if (!typeSel) {
      return;
    }
    applyTypeFields(form, String(typeSel.value || ''), { applyDefaultAccount: false });
    typeSel.addEventListener('change', function () {
      var typeId = String(typeSel.value || '');
      // Boolean data-* attrs are "" in getAttribute — use hasAttribute.
      if (typeSel.hasAttribute('data-ledger-type-reload') && form.hasAttribute('data-ledger-move-new')) {
        reloadNewWithType(form, typeId);
        return;
      }
      applyTypeFields(form, typeId, { applyDefaultAccount: true });
    });

    form.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-ledger-prev-fill]') : null;
      if (!btn || !form.contains(btn)) {
        return;
      }
      e.preventDefault();
      prevFill(form, btn.getAttribute('data-ledger-prev-fill'), btn.getAttribute('data-val'));
    });

    var promisedDate = form.querySelector('[data-ledger-promised-date]');
    if (promisedDate) {
      promisedDate.addEventListener('change', function () {
        syncPromiseExecuted(form);
        syncPromiseSummary(form);
      });
      promisedDate.addEventListener('input', function () {
        syncPromiseExecuted(form);
        syncPromiseSummary(form);
      });
    }
    var clearBtn = form.querySelector('[data-ledger-promised-clear]');
    if (clearBtn) {
      clearBtn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        clearPromise(form);
      });
    }
  }

  function initMoveForms() {
    var forms = document.querySelectorAll('form[data-ledger-move-form]');
    for (var i = 0; i < forms.length; i++) {
      bindMoveForm(forms[i]);
    }
  }

  function initConvertReveal() {
    var openBtn = document.querySelector('[data-ledger-convert-open]');
    var panel = document.querySelector('[data-ledger-convert-panel]');
    if (!openBtn || !panel) {
      return;
    }
    openBtn.addEventListener('click', function () {
      openBtn.setAttribute('hidden', 'hidden');
      panel.removeAttribute('hidden');
      var first = panel.querySelector('select, input, button');
      if (first && typeof first.focus === 'function') {
        first.focus();
      }
    });
  }

  function parseMoney(v) {
    var s = String(v || '').replace(/\s+/g, '').replace(',', '.');
    var n = parseFloat(s);
    return isFinite(n) ? n : 0;
  }

  function initSplitsAndRefund(form) {
    var splitsBox = form.querySelector('[data-ledger-splits]');
    var rowsHost = form.querySelector('[data-ledger-splits-rows]');
    var tpl = form.querySelector('[data-ledger-split-tpl]');
    var sumHint = form.querySelector('[data-ledger-splits-sum]');
    var parentSum = form.querySelector('[data-ledger-move-sum]');
    var addBtn = form.querySelector('[data-ledger-split-add]');
    var refundCb = form.querySelector('[data-ledger-is-refund]');
    var refundPair = form.querySelector('[data-ledger-refund-pair]');
    var refundSuggest = form.querySelector('[data-ledger-refund-suggest]');

    function reindex() {
      if (!rowsHost) return;
      var rows = rowsHost.querySelectorAll('[data-ledger-split-row]');
      rows.forEach(function (row, i) {
        row.querySelectorAll('select, input').forEach(function (el) {
          var name = el.getAttribute('name') || '';
          el.setAttribute('name', name.replace(/splits\[\d+]/, 'splits[' + i + ']').replace(/splits\[__i__\]/, 'splits[' + i + ']'));
        });
      });
    }

    function refreshSum() {
      if (!sumHint || !rowsHost) return;
      var total = 0;
      rowsHost.querySelectorAll('[data-ledger-split-row] input[name*="[summ]"]').forEach(function (inp) {
        total += parseMoney(inp.value);
      });
      var parent = parentSum ? parseMoney(parentSum.value) : 0;
      var ok = Math.abs(total - parent) < 0.01 || total === 0;
      sumHint.textContent = total > 0
        ? (ok ? 'Σ ' + total.toFixed(2) : 'Σ ' + total.toFixed(2) + ' ≠ ' + parent.toFixed(2))
        : '';
      sumHint.classList.toggle('flash-warn', total > 0 && !ok);
    }

    if (addBtn && tpl && rowsHost) {
      addBtn.addEventListener('click', function () {
        var html = tpl.innerHTML.replace(/__i__/g, String(rowsHost.querySelectorAll('[data-ledger-split-row]').length));
        var wrap = document.createElement('div');
        wrap.innerHTML = html.trim();
        var row = wrap.firstElementChild;
        if (row) {
          rowsHost.appendChild(row);
          reindex();
          if (splitsBox) splitsBox.open = true;
          refreshSum();
        }
      });
    }
    if (rowsHost) {
      rowsHost.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('[data-ledger-split-remove]') : null;
        if (!btn) return;
        var row = btn.closest('[data-ledger-split-row]');
        if (row) {
          row.parentNode.removeChild(row);
          reindex();
          refreshSum();
        }
      });
      rowsHost.addEventListener('input', function (e) {
        if (e.target && (e.target.name || '').indexOf('[summ]') !== -1) {
          refreshSum();
        }
      });
    }
    if (parentSum) {
      parentSum.addEventListener('input', refreshSum);
    }
    refreshSum();

    function hasSplitRows() {
      return !!(rowsHost && rowsHost.querySelector('[data-ledger-split-row]'));
    }

    function clearSplitRows() {
      if (!rowsHost) return;
      rowsHost.querySelectorAll('[data-ledger-split-row]').forEach(function (row) {
        row.parentNode.removeChild(row);
      });
      refreshSum();
    }

    function syncRefundSplitMutex() {
      var refundOn = !!(refundCb && refundCb.checked);
      setHidden(refundPair, !refundOn);
      // Split XOR refund in the UI: refund hides the split block.
      if (splitsBox) {
        setHidden(splitsBox, refundOn);
        if (refundOn) {
          splitsBox.open = false;
        }
      }
    }

    if (refundCb) {
      refundCb.addEventListener('change', function () {
        if (refundCb.checked && hasSplitRows()) {
          clearSplitRows();
        }
        syncRefundSplitMutex();
      });
    }
    if (addBtn) {
      addBtn.addEventListener('click', function () {
        if (refundCb && refundCb.checked) {
          refundCb.checked = false;
          var pairInp = form.querySelector('[data-ledger-refund-of]');
          if (pairInp) pairInp.value = '';
        }
        syncRefundSplitMutex();
      });
    }
    if (rowsHost) {
      rowsHost.addEventListener('click', function (e) {
        if (e.target && e.target.closest && e.target.closest('[data-ledger-split-remove]')) {
          // after remove handler runs in bubble — defer mutex
          setTimeout(syncRefundSplitMutex, 0);
        }
      });
    }
    form.querySelectorAll('[data-ledger-refund-pick]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-ledger-refund-pick') || '';
        var inp = form.querySelector('[data-ledger-refund-of]');
        if (inp) inp.value = id;
        if (refundCb) {
          refundCb.checked = true;
          clearSplitRows();
          syncRefundSplitMutex();
        }
      });
    });
    syncRefundSplitMutex();
  }

  function initSupplierDialog() {
    var dialog = document.querySelector('dialog[data-ledger-supplier-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') {
      return;
    }
    var form = dialog.querySelector('form');
    var errorBox = form.querySelector('[data-ledger-supplier-error]');
    var source = form.querySelector('[data-ledger-supplier-source]');
    var submit = form.querySelector('button[type="submit"]');
    var field = function (n) { return form.querySelector('[name="' + n + '"]'); };
    var attach = field('attach').value === '1';
    var opener = null;

    function showError(text) {
      errorBox.textContent = text;
      setHidden(errorBox, text === '');
      submit.disabled = false;
    }

    document.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-ledger-supplier-new]') : null;
      if (!btn) {
        return;
      }
      e.preventDefault();
      opener = btn;
      field('move_id').value = btn.getAttribute('data-move-id') || '0';
      field('name').value = btn.getAttribute('data-name') || '';
      field('inn').value = btn.getAttribute('data-inn') || '';
      var full = btn.getAttribute('data-source') || '';
      source.textContent = full;
      setHidden(source, full === '' || full === field('name').value);
      showError('');
      dialog.showModal();
      field('name').focus();
    });

    form.querySelector('[data-ledger-supplier-cancel]').addEventListener('click', function () {
      dialog.close();
    });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (submit.disabled) {
        return;
      }
      showError('');
      submit.disabled = true;
      fetch('/ledger/moves/supplier', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        body: new FormData(form)
      }).then(function (r) {
        return r.json();
      }).then(function (data) {
        if (!data || !data.ok) {
          showError((data && data.error) || dialog.getAttribute('data-error'));
          return;
        }
        if (attach) {
          if (window.FreesaasNav) { window.FreesaasNav.start(); }
          window.location.reload();
          return;
        }
        var sel = document.querySelector('[data-ledger-supplier-select]');
        var id = String(data.supplier_id);
        if (sel) {
          var opt = Array.prototype.find.call(sel.options, function (o) { return o.value === id; });
          if (!opt) {
            opt = new Option(String(data.name), id);
            sel.add(opt);
          }
          sel.value = id;
          sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
        var note = document.querySelector('[data-ledger-supplier-note]');
        if (note) {
          note.textContent = String(data.message || '');
          setHidden(note, false);
        }
        if (opener && opener.getAttribute('data-name')) {
          setHidden(opener, true);
        }
        submit.disabled = false;
        dialog.close();
      }).catch(function () {
        showError(dialog.getAttribute('data-error'));
      });
    });
  }

  function init() {
    initSupplierDialog();
    initMoveForms();
    initConvertReveal();
    document.querySelectorAll('form[data-ledger-move-form]').forEach(initSplitsAndRefund);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

// DPS type multi-select in the list filters: summary label follows the ticks, the list reloads once the panel closes.
(function () {
  document.querySelectorAll('details[data-ledger-multi]').forEach(function (box) {
    var form = box.closest('form');
    var label = box.querySelector('.ledger-multi-label');
    var boxes = function () {
      return Array.prototype.slice.call(box.querySelectorAll('input[type="checkbox"]'));
    };
    var dirty = false;

    function refresh() {
      var on = boxes().filter(function (c) { return c.checked; });
      var text;
      if (on.length === 0) {
        text = box.getAttribute('data-label-all') || '';
      } else if (on.length <= 2) {
        text = on.map(function (c) { return c.getAttribute('data-name') || ''; }).join(', ');
      } else {
        text = (box.getAttribute('data-label-n') || '{n}').replace('{n}', String(on.length));
      }
      if (label) { label.textContent = text; }
    }

    function submit() {
      if (!form || !dirty) { return; }
      dirty = false;
      if (window.FreesaasNav) { window.FreesaasNav.start(); }
      requestAnimationFrame(function () { form.submit(); });
    }

    box.addEventListener('change', function (e) {
      if (e.target && e.target.type === 'checkbox') {
        dirty = true;
        refresh();
      }
    });
    var clear = box.querySelector('[data-multi-clear]');
    if (clear) {
      clear.addEventListener('click', function () {
        boxes().forEach(function (c) { c.checked = false; });
        dirty = true;
        refresh();
      });
    }
    box.addEventListener('toggle', function () {
      if (!box.open) { submit(); }
    });
    document.addEventListener('click', function (e) {
      if (box.open && !box.contains(e.target)) { box.open = false; }
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && box.open) { box.open = false; }
    });
    // Enter inside the form or leaving the page with ticks applied must not lose them.
    if (form) {
      form.addEventListener('submit', function () { dirty = false; });
    }
  });
})();
