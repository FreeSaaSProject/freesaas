(function () {
  'use strict';

  var THEME_KEY = 'freesaas.theme';
  var cfg = window.FREESAAS_APPEARANCE || null;
  if (!cfg || !Array.isArray(cfg.packs)) {
    return;
  }

  var i18n = (window.FREESAAS_I18N && typeof window.FREESAAS_I18N === 'object')
    ? window.FREESAAS_I18N
    : {};
  var ignoreDocCloseUntil = 0;
  var mqMobile = null;
  try {
    mqMobile = window.matchMedia('(max-width: 900px)');
  } catch (e) {
    mqMobile = null;
  }

  function t(key, fallback) {
    var v = i18n[key];
    return (typeof v === 'string' && v !== '') ? v : (fallback || key);
  }

  function isMobile() {
    return !!(mqMobile && mqMobile.matches);
  }

  function getThemeMode() {
    try {
      return localStorage.getItem(THEME_KEY) || 'system';
    } catch (e) {
      return 'system';
    }
  }

  function resolveTheme(mode) {
    if (mode === 'light' || mode === 'dark') {
      return mode;
    }
    try {
      return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    } catch (e) {
      return 'light';
    }
  }

  function applyTheme(mode) {
    var m = mode || getThemeMode();
    if (m !== 'light' && m !== 'dark' && m !== 'system') {
      m = 'system';
    }
    var resolved = resolveTheme(m);
    document.documentElement.setAttribute('data-theme', resolved);
    document.documentElement.setAttribute('data-theme-mode', m);
    try {
      localStorage.setItem(THEME_KEY, m);
    } catch (e) {}
    document.querySelectorAll('[data-appearance-theme]').forEach(function (btn) {
      var on = btn.getAttribute('data-appearance-theme') === m
        && btn.getAttribute('data-appearance-pack') === String(cfg.pack || '');
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }

  function csrfToken() {
    if (typeof window.freesaasCsrfToken === 'function') {
      return window.freesaasCsrfToken() || '';
    }
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? (m.getAttribute('content') || '') : '';
  }

  function setPack(packId) {
    var id = packId == null ? '' : String(packId);
    var body = new URLSearchParams();
    body.set('action', 'set_pack');
    body.set('pack_id', id === '' ? 'stock' : id);
    body.set('ret', location.pathname + location.search);
    return fetch(cfg.setPackUrl || '/appearance/preview', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-Token': csrfToken(),
        'Content-Type': 'application/x-www-form-urlencoded',
      },
      body: body.toString(),
    }).then(function (res) {
      if (!res.ok) {
        throw new Error('pack set failed');
      }
      return res.json().catch(function () {
        return { ok: true };
      });
    });
  }

  function dockPanel(root) {
    var panel = root._appearancePanel;
    if (!panel || !root._panelHome) {
      return;
    }
    if (panel.parentNode !== root._panelHome) {
      root._panelHome.appendChild(panel);
    }
    panel.classList.remove('is-ported');
    panel.style.left = '';
    panel.style.top = '';
    panel.style.right = '';
    panel.style.bottom = '';
    panel.style.width = '';
    panel.style.transform = '';
  }

  function placePanelMobile(root) {
    var panel = root._appearancePanel;
    if (!panel) {
      return;
    }
    // Leave the transformed/overflow rail so the sheet is not clipped.
    if (panel.parentNode !== document.body) {
      document.body.appendChild(panel);
    }
    panel.classList.add('is-ported');
    panel.style.left = '50%';
    panel.style.right = 'auto';
    panel.style.top = 'auto';
    panel.style.bottom = 'max(0.85rem, env(safe-area-inset-bottom, 0px))';
    panel.style.width = 'min(22rem, calc(100vw - 1.25rem))';
    panel.style.transform = 'translateX(-50%)';
  }

  function closeAll(except) {
    document.querySelectorAll('[data-appearance-picker].is-open').forEach(function (el) {
      if (except && el === except) {
        return;
      }
      el.classList.remove('is-open');
      var btn = el.querySelector('[data-appearance-toggle]');
      if (btn) {
        btn.setAttribute('aria-expanded', 'false');
      }
      dockPanel(el);
    });
    document.documentElement.classList.remove('appearance-picker-open');
  }

  function setOpen(root, open) {
    closeAll(open ? root : null);
    root.classList.toggle('is-open', open);
    var toggle = root.querySelector('[data-appearance-toggle]');
    if (toggle) {
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    document.documentElement.classList.toggle('appearance-picker-open', open);
    if (open) {
      ignoreDocCloseUntil = Date.now() + 400;
      if (isMobile() && root.classList.contains('appearance-picker-rail')) {
        placePanelMobile(root);
      } else {
        dockPanel(root);
      }
    } else {
      dockPanel(root);
    }
  }

  function buildPicker(isRail) {
    var root = document.createElement('div');
    root.className = 'appearance-picker' + (isRail ? ' appearance-picker-rail' : '');
    root.setAttribute('data-appearance-picker', '1');

    var toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'appearance-picker-toggle';
    toggle.setAttribute('data-appearance-toggle', '1');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-haspopup', 'dialog');
    toggle.setAttribute('aria-label', t('appearance.picker_aria', 'Appearance'));
    toggle.title = t('appearance.picker_aria', 'Appearance');
    toggle.innerHTML = '<span class="appearance-picker-icon" aria-hidden="true"></span>';

    var panel = document.createElement('div');
    panel.className = 'appearance-picker-panel';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', t('appearance.picker_aria', 'Appearance'));
    panel.setAttribute('data-appearance-panel', '1');

    var table = document.createElement('div');
    table.className = 'appearance-picker-table';
    table.setAttribute('role', 'table');

    var mode = getThemeMode();
    var activePack = String(cfg.pack || '');

    cfg.packs.forEach(function (pack) {
      var packId = pack && pack.id != null ? String(pack.id) : '';
      var row = document.createElement('div');
      row.className = 'appearance-picker-row' + (pack.active ? ' is-active-pack' : '');
      row.setAttribute('role', 'row');

      var name = document.createElement('div');
      name.className = 'appearance-picker-name';
      name.setAttribute('role', 'cell');
      name.textContent = pack.name || packId || t('appearance.pack.stock', 'Stock');

      var themes = document.createElement('div');
      themes.className = 'appearance-picker-themes';
      themes.setAttribute('role', 'cell');

      [
        { id: 'light', label: t('appearance.theme_light', 'Light'), glyph: '☀' },
        { id: 'dark', label: t('appearance.theme_dark', 'Dark'), glyph: '☾' },
        { id: 'system', label: t('appearance.theme_system', 'System'), glyph: '◐' },
      ].forEach(function (th) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'appearance-picker-theme';
        btn.setAttribute('data-appearance-theme', th.id);
        btn.setAttribute('data-appearance-pack', packId);
        btn.title = th.label;
        btn.setAttribute('aria-label', (pack.name || packId) + ' — ' + th.label);
        btn.textContent = th.glyph;
        var on = th.id === mode && packId === activePack;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.addEventListener('click', function (ev) {
          ev.preventDefault();
          ev.stopPropagation();
          var nextMode = th.id;
          var nextPack = packId;
          var samePack = nextPack === String(cfg.pack || '');
          applyTheme(nextMode);
          if (samePack) {
            closeAll();
            return;
          }
          root.classList.add('is-busy');
          setPack(nextPack).then(function () {
            location.reload();
          }).catch(function () {
            root.classList.remove('is-busy');
          });
        });
        themes.appendChild(btn);
      });

      row.appendChild(name);
      row.appendChild(themes);
      table.appendChild(row);
    });

    var foot = document.createElement('div');
    foot.className = 'appearance-picker-foot';
    var link = document.createElement('a');
    link.href = cfg.dashboard || '/dashboard';
    link.className = 'appearance-picker-link';
    link.textContent = t('appearance.link_dashboard', 'Menu settings');
    foot.appendChild(link);

    panel.appendChild(table);
    panel.appendChild(foot);
    root.appendChild(toggle);
    root.appendChild(panel);
    root._appearancePanel = panel;
    root._panelHome = root;

    function onToggle(ev) {
      ev.preventDefault();
      ev.stopPropagation();
      setOpen(root, !root.classList.contains('is-open'));
    }
    toggle.addEventListener('click', onToggle);
    toggle.addEventListener('pointerdown', function (ev) {
      if (ev.pointerType === 'touch' || ev.pointerType === 'pen') {
        ev.stopPropagation();
      }
    });

    return root;
  }

  function mount() {
    var switches = document.querySelectorAll('[data-theme-switch]');
    if (!switches.length) {
      return;
    }
    switches.forEach(function (el) {
      var isRail = el.classList.contains('theme-switch-rail');
      el.replaceWith(buildPicker(isRail));
    });
    applyTheme(getThemeMode());
  }

  document.addEventListener('click', function (ev) {
    if (Date.now() < ignoreDocCloseUntil) {
      return;
    }
    var target = ev.target;
    if (!(target instanceof Element)) {
      return;
    }
    if (target.closest('[data-appearance-picker], [data-appearance-panel]')) {
      return;
    }
    closeAll();
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') {
      closeAll();
    }
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
  } else {
    mount();
  }
})();
