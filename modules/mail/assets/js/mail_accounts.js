(function () {
  'use strict';

  function qs(sel, root) {
    return (root || document).querySelector(sel);
  }
  function qsa(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  function applyProvider(form, provider) {
    if (!form || !provider) return;
    var map = {
      imap_host: provider.imap_host,
      imap_port: provider.imap_port,
      imap_encryption: provider.imap_encryption,
      smtp_host: provider.smtp_host,
      smtp_port: provider.smtp_port,
      smtp_encryption: provider.smtp_encryption
    };
    Object.keys(map).forEach(function (name) {
      var el = form.querySelector('[name="' + name + '"]');
      if (!el || map[name] === '' || map[name] === undefined) return;
      el.value = String(map[name]);
    });
    var prov = form.querySelector('[name="provider"]');
    if (prov) prov.value = provider.id || 'other';
    var nameEl = form.querySelector('[name="name"]');
    if (nameEl && !nameEl.value && provider.label) {
      nameEl.value = provider.label;
    }
  }

  function fillForm(form, data) {
    if (!form || !data) return;
    qsa('input, select, textarea', form).forEach(function (el) {
      var n = el.getAttribute('name');
      if (!n || n === 'action' || n === 'tab' || n === 'csrf' || n === '_csrf') return;
      if (el.type === 'checkbox') {
        el.checked = !!data[n] && data[n] !== '0' && data[n] !== 0;
        return;
      }
      if (data[n] !== undefined && data[n] !== null) {
        el.value = String(data[n]);
      }
    });
  }

  function openDialog(dlg) {
    if (!dlg) return;
    if (typeof dlg.showModal === 'function') {
      dlg.showModal();
    } else {
      dlg.setAttribute('open', 'open');
    }
  }

  function closeDialog(dlg) {
    if (!dlg) return;
    if (typeof dlg.close === 'function') {
      dlg.close();
    } else {
      dlg.removeAttribute('open');
    }
  }

  function bind() {
    var root = qs('[data-mail-accounts]');
    if (!root) return;
    var dlg = qs('[data-mail-account-dialog]', root);
    var form = qs('[data-mail-account-form]', root);
    var title = qs('[data-mail-account-title]', root);
    var providers = [];
    try {
      providers = JSON.parse(root.getAttribute('data-providers') || '[]');
    } catch (e) {
      providers = [];
    }

    qsa('[data-mail-provider]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-mail-provider') || 'other';
        var p = null;
        for (var i = 0; i < providers.length; i++) {
          if (providers[i].id === id) {
            p = providers[i];
            break;
          }
        }
        if (!form) return;
        form.reset();
        var idEl = form.querySelector('[name="account_id"]');
        if (idEl) idEl.value = '0';
        var en = form.querySelector('[name="enabled"]');
        if (en) en.checked = true;
        var folder = form.querySelector('[name="imap_folder"]');
        if (folder && !folder.value) folder.value = 'INBOX';
        applyProvider(form, p || { id: 'other', label: '' });
        if (title) title.textContent = root.getAttribute('data-title-add') || '';
        openDialog(dlg);
      });
    });

    qsa('[data-mail-account-edit]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var raw = btn.getAttribute('data-mail-account-edit') || '{}';
        var data = {};
        try {
          data = JSON.parse(raw);
        } catch (e) {
          data = {};
        }
        if (!form) return;
        form.reset();
        fillForm(form, {
          account_id: data.id || 0,
          name: data.name || '',
          employee_id: data.employee_id || 0,
          from_email: data.from_email || '',
          from_name: data.from_name || '',
          imap_host: data.imap_host || '',
          imap_port: data.imap_port || 993,
          imap_encryption: data.imap_encryption || 'ssl',
          imap_user: data.imap_user || '',
          imap_pass: data.imap_pass_masked || '',
          imap_folder: data.imap_folder || 'INBOX',
          smtp_host: data.smtp_host || '',
          smtp_port: data.smtp_port || 587,
          smtp_encryption: data.smtp_encryption || 'tls',
          smtp_user: data.smtp_user || '',
          smtp_pass: data.smtp_pass_masked || '',
          enabled: data.enabled ? 1 : 0,
          provider: 'other'
        });
        if (title) title.textContent = root.getAttribute('data-title-edit') || '';
        openDialog(dlg);
      });
    });

    qsa('[data-mail-dialog-close]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        closeDialog(dlg);
      });
    });

    if (dlg) {
      dlg.addEventListener('click', function (ev) {
        if (ev.target === dlg) closeDialog(dlg);
      });
    }

    var testDlg = qs('[data-mail-test-dialog]', root);
    var testForm = qs('[data-mail-test-form]', root);
    qsa('[data-mail-account-test]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var aid = btn.getAttribute('data-mail-account-test') || '0';
        if (!testForm) return;
        var idEl = qs('[data-mail-test-account-id]', testForm);
        if (idEl) idEl.value = String(aid);
        openDialog(testDlg);
      });
    });
    qsa('[data-mail-test-close]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        closeDialog(testDlg);
      });
    });
    if (testDlg) {
      testDlg.addEventListener('click', function (ev) {
        if (ev.target === testDlg) closeDialog(testDlg);
      });
    }

    var openAdd = root.getAttribute('data-open-add');
    if (openAdd === '1') {
      var want = root.getAttribute('data-open-provider') || '';
      var match = want ? qs('[data-mail-provider="' + want + '"]', root) : null;
      var target = match || qs('[data-mail-provider]', root);
      if (target) target.click();
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
})();
