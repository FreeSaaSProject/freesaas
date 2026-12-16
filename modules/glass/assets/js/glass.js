/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/* Liquid Glass: эмодзи-значки интерфейса → единый набор линейных иконок Lucide (ISC License).
   Меняются только служебные значки (меню, кнопки чата и звонка); эмодзи в тексте и реакции не трогаются. */
(function () {
  'use strict';
  var ICONS = window.GLASS_ICONS || {};
  // Картинки модуля лежат рядом: /modules/glass/assets/img/…
  var ME = document.currentScript && document.currentScript.src || '';
  var IMG_BASE = ME ? ME.replace(/\/js\/glass\.js.*$/, '/img/') : '/modules/glass/assets/img/';
  var LOGOS = { groups: {}, links: {} };
  var ROLES = {};
  var MAP = {
    // Меню
    '🏠': 'house', '📰': 'newspaper', '🏷': 'tag', '🔓': 'lock-open', '👥': 'users', '👤': 'user',
    '🪪': 'id-card', '⚙': 'settings', '🧩': 'puzzle', '🗄': 'database', '⏱': 'timer', '🖥': 'monitor',
    '💵': 'banknote', '💰': 'wallet', '📦': 'package', '📚': 'library', '🤝': 'handshake', '🏢': 'building-2',
    '🔀': 'workflow', '🧾': 'receipt', '🔑': 'key-round', '🔗': 'link', '✨': 'sparkles', '✉': 'mail',
    '🗳': 'vote', '⬆': 'circle-arrow-up', '🏖': 'tree-palm', '💬': 'message-circle', '🧪': 'flask-conical',
    '🌐': 'globe', '📡': 'radio-tower', '⬇': 'download', '🤖': 'bot', '📝': 'file-pen-line', '🎨': 'palette', '🔌': 'plug',
    // Шапка и меню
    '☀': 'sun', '☾': 'moon', '◐': 'sun-moon', '‹': 'chevron-left', '›': 'chevron-right', '×': 'x',
    // Чат
    '✕': 'x', '📎': 'paperclip', '✓': 'check', '✏': 'square-pen', '⋯': 'ellipsis', '🔕': 'bell-off',
    '🔔': 'bell', '📢': 'megaphone', '📌': 'pin', '📄': 'file-text', '↩': 'reply', '↓': 'arrow-down',
    '🚫': 'ban', '🗑': 'trash-2', '🔍': 'search', '📹': 'video', '📞': 'phone', '📋': 'clipboard',
    '↪': 'forward', '→': 'arrow-right', '←': 'arrow-left', '➤': 'send-horizontal', '⏳': 'hourglass',
    // Звонок
    '🔇': 'mic-off', '🎤': 'mic', '📷': 'video', '🔊': 'volume-2', '👋': 'hand', '✅': 'circle-check',
    '⏺': 'circle-dot', '⏹': 'square',
    // Голосовые и кружки
    '▶': 'play', '⏸': 'pause', '⭕': 'camera', '⌄': 'chevron-down'
  };
  // В окне звонка «экран» — это показ экрана, а не монитор.
  // Группа меню «База знаний»: заголовок и пункты с 📚 — книга, как BY_HREF['/kb'].
  var CONTEXT = { '.cw-btn': { '🖥': 'screen-share' }, '.rail-group[data-group-key="kb.menu.group"]': { '📚': 'book-open' } };
  // Особые значки меню выбираются по адресу, цвет плиток интеграций задаётся в glass.css.
  var BY_HREF = {
    '/accounts': 'credit-card',
    '/account-move-types': 'list-filter',
    '/banks': 'landmark',
    '/ledger/moves': 'arrow-right-left',
    '/finance/balance': 'scale',
    '/receipts': 'receipt',
    '/wahelp': 'message-circle-more',
    '/smsgateway24': 'message-square',
    '/yandex-direct': 'target',
    // «База знаний» (модуль kb): тот же 📚, что у «Файлов» чат-ботов, — своя книга на синей плитке (04.12.2026)
    '/kb': 'book-open'
  };
  var SEL = [
    '.rail-icon', '.theme-switch button', '.rail-toggle', '.rail-expand', '.rail-close',
    '.chat-icon-btn', '.chat-menu-icon', '.chat-empty-icon', '.chat-call-icon', '.chat-call-icon-big',
    '.chat-file-icon', '.chat-send', '.cw-btn-icon', '.cw-card-icon', '.chat-voice-btn', '.chat-vnote-play', '.chat-menu-more',
    '.chat-item-pin'
  ].join(',');
  var NS = 'http://www.w3.org/2000/svg';

  function norm(s) { return String(s || '').replace(/[︎️]/g, '').trim(); }

  function makeSvg(name) {
    var body = ICONS[name];
    if (!body) return null;
    var s = document.createElementNS(NS, 'svg');
    s.setAttribute('viewBox', '0 0 24 24');
    s.setAttribute('fill', 'none');
    s.setAttribute('stroke', 'currentColor');
    s.setAttribute('stroke-width', '1.8');
    s.setAttribute('stroke-linecap', 'round');
    s.setAttribute('stroke-linejoin', 'round');
    s.setAttribute('aria-hidden', 'true');
    s.setAttribute('focusable', 'false');
    s.setAttribute('class', 'lg-icon lg-icon-' + name);
    s.innerHTML = body;
    return s;
  }

  function apply(el) {
    if (!el || el.nodeType !== 1) return;
    // Только «чистые» значки: внутри один текст без других элементов.
    for (var i = 0; i < el.childNodes.length; i++) {
      if (el.childNodes[i].nodeType !== 3) return;
    }
    var t = norm(el.textContent);
    if (!t) return;
    var name = MAP[t];
    for (var ctx in CONTEXT) {
      if (CONTEXT[ctx][t] && el.closest(ctx)) name = CONTEXT[ctx][t];
    }
    var link = el.classList.contains('rail-icon') ? el.closest('a[href]') : null;
    if (link && BY_HREF[link.getAttribute('href')]) name = BY_HREF[link.getAttribute('href')];
    if (!name) return;
    var s = makeSvg(name);
    if (!s) return;
    el.textContent = '';
    el.appendChild(s);
    el.setAttribute('data-lg-icon', name);
  }

  function scan(root) {
    if (!root || root.nodeType !== 1) return;
    if (root.matches && root.matches(SEL)) apply(root);
    var list = root.querySelectorAll ? root.querySelectorAll(SEL) : [];
    for (var i = 0; i < list.length; i++) apply(list[i]);
  }

  // Реестр ИИ-агентов модуля agents_hub (span[data-agents], JSON): адрес страницы, аватар, роль.
  // Из него — значки и роли агентов в меню, так новый агент получает их без правки glass (с 05.12.2026).
  // Без agents_hub — запасные таблицы LOGOS.links и ROLES выше.
  function agentsFromRegistry() {
    var el = document.querySelector('[data-agents]');
    if (!el) return;
    var list;
    try { list = JSON.parse(el.getAttribute('data-agents') || '[]'); } catch (e) { return; }
    if (!Array.isArray(list)) return;
    var copies = new Map();
    list.forEach(function (a) {
      if (!a || typeof a.page !== 'string' || a.page.charAt(0) !== '/') return;
      if (typeof a.avatar === 'string' && a.avatar) {
        var local = LOGOS.links[a.page];
        // Подменять можно только тот же штатный портрет и ту же версию.
        if (local && a.avatar === '/modules/agents_hub/assets/img/agents/' + local) {
          copies.set(new URL(a.avatar, document.baseURI).href, IMG_BASE + local);
        }
        LOGOS.links[a.page] = a.avatar;
      }
      if (typeof a.role === 'string' && a.role) ROLES[a.page] = a.role;
    });
    if (copies.size) {
      function recover(img) {
        if (!(img instanceof HTMLImageElement)) return;
        var copy = copies.get(img.src);
        if (!copy) return;
        img.src = copy;
        // Ответы агента берут портрет из CSS-переменной всей страницы.
        var page = img.closest('.agent-head__ava') && img.closest('.agent-page');
        if (page) page.style.setProperty('--agent-ava', 'url("' + img.src + '")');
      }
      // Ошибка загрузки не всплывает. Перехватываем её и для аватаров, созданных после открытия страницы.
      document.addEventListener('error', function (event) { recover(event.target); }, true);
      document.querySelectorAll('.agent-ava img, .lg-logo img').forEach(function (img) {
        if (img.complete && !img.naturalWidth) recover(img);
      });
    }
  }

  function logoTile(file) {
    var s = document.createElement('span');
    s.className = 'rail-icon lg-logo';
    s.setAttribute('aria-hidden', 'true');
    var img = document.createElement('img');
    // Адрес из реестра — от корня сайта; из запасной таблицы — имя файла в img/ модуля
    img.src = /^(\/|https?:)/.test(file) ? file : IMG_BASE + file;
    img.alt = '';
    img.width = 22;
    img.height = 22;
    img.decoding = 'async';
    s.appendChild(img);
    return s;
  }

  function placeLogos() {
    agentsFromRegistry();
    Object.keys(LOGOS.groups).forEach(function (key) {
      var groups = document.querySelectorAll('.rail-group[data-group-key="' + key + '"] .rail-group-title');
      for (var i = 0; i < groups.length; i++) {
        var t = groups[i];
        if (t.querySelector('.lg-logo')) continue;
        var old = t.querySelector('.rail-icon');
        if (old) old.remove();
        t.insertBefore(logoTile(LOGOS.groups[key]), t.firstChild);
      }
    });
    Object.keys(LOGOS.links).forEach(function (href) {
      var links = document.querySelectorAll('.rail-nav a[href="' + href + '"] .rail-link-text');
      for (var i = 0; i < links.length; i++) {
        var t = links[i];
        if (t.querySelector('.lg-logo')) continue;
        var old = t.querySelector('.rail-icon');
        if (old) old.remove();
        t.insertBefore(logoTile(LOGOS.links[href]), t.firstChild);
      }
    });
    Object.keys(ROLES).forEach(function (href) {
      var links = document.querySelectorAll('.rail-nav a[href="' + href + '"]');
      for (var i = 0; i < links.length; i++) {
        var a = links[i];
        var t = a.querySelector('.rail-link-text');
        if (!t || t.querySelector('.lg-rail-role')) continue;
        var name = (t.textContent || '').trim();
        var r = document.createElement('span');
        r.className = 'lg-rail-role';
        r.textContent = ROLES[href];
        t.appendChild(r);
        if (name) a.title = name + ' — ' + ROLES[href];
      }
    });
  }

  // Ядро подгоняет размер названия компании под ширину меню при загрузке — ещё до шрифта Inter,
  // который шире. Когда шрифт загрузился, просим ядро пересчитать (штатное событие core.js).
  function refitBrand() {
    document.dispatchEvent(new Event('freesaas:rail-toggle'));
  }

  // ---- «Ночная» OLED-тема вместо «Системной» ----
  // Это тёмная тема ядра (freesaas.theme = dark) + файл glass-night.css.
  // Выбор хранится в cookie fs_glass_night, чтобы сервер подключал файл сразу, без мелькания.
  var NIGHT_COOKIE = 'fs_glass_night';
  var NIGHT_CSS = ME ? ME.replace(/\/js\/glass\.js.*$/, '/css/glass-night.css') : '/modules/glass/assets/css/glass-night.css';

  function nightOn() { return /(?:^|;\s*)fs_glass_night=1(?:;|$)/.test(document.cookie); }

  function setNightCookie(on) {
    var secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = NIGHT_COOKIE + '=' + (on ? '1; Max-Age=31536000' : '; Max-Age=0') + '; Path=/; SameSite=Lax' + secure;
  }

  function nightLinks() {
    return document.querySelectorAll('link[rel="stylesheet"][href*="glass-night.css"]');
  }

  function applyNightCss(on) {
    var links = nightLinks();
    for (var i = 0; i < links.length; i++) links[i].disabled = !on;
    if (on && !links.length) {
      var l = document.createElement('link');
      l.rel = 'stylesheet';
      l.href = NIGHT_CSS + '?v=' + Date.now();
      document.head.appendChild(l);
    }
  }

  function themeMode() {
    try { return localStorage.getItem('freesaas.theme') || 'system'; } catch (e) { return 'system'; }
  }

  function syncThemeButtons() {
    var night = nightOn() && themeMode() === 'dark';
    var groups = document.querySelectorAll('[data-theme-switch]');
    for (var i = 0; i < groups.length; i++) {
      var btns = groups[i].querySelectorAll('[data-theme-set]');
      for (var j = 0; j < btns.length; j++) {
        var b = btns[j];
        var isNightBtn = b.hasAttribute('data-lg-night');
        var mode = b.getAttribute('data-theme-set');
        var on = isNightBtn ? night : (mode === themeMode() && !night);
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      }
    }
  }

  function setupNightButton() {
    var btns = document.querySelectorAll('[data-theme-switch] [data-theme-set="system"]');
    for (var i = 0; i < btns.length; i++) {
      var b = btns[i];
      // Ядро по нажатию включит тёмную тему; ночной слой добавляем сами.
      b.setAttribute('data-theme-set', 'dark');
      b.setAttribute('data-lg-night', '1');
      b.title = 'Ночная (OLED)';
      b.setAttribute('aria-label', 'Ночная тема: чёрный фон для OLED-экранов');
      var s = makeSvg('moon-star');
      if (s) { b.textContent = ''; b.appendChild(s); b.setAttribute('data-lg-icon', 'moon-star'); }
    }
    var all = document.querySelectorAll('[data-theme-switch] [data-theme-set]');
    for (var k = 0; k < all.length; k++) {
      all[k].addEventListener('click', function (ev) {
        var night = ev.currentTarget.hasAttribute('data-lg-night');
        setNightCookie(night);
        applyNightCss(night);
        syncThemeButtons();
      });
    }
    // «Системная» больше не предлагается: если она была выбрана раньше — оставляем как есть,
    // но если ночной слой включён, а тема не тёмная (выбрали в другой вкладке) — выключаем слой.
    if (nightOn() && themeMode() !== 'dark') {
      setNightCookie(false);
      applyNightCss(false);
    }
    syncThemeButtons();
  }

  // ---- Ширина бокового меню: тянуть за правый край (как в Telegram). Совсем узко — только значки. ----
  var RAIL_KEY = 'glass.railW';
  var RAIL_MIN = 200, RAIL_MAX = 380, RAIL_COMPACT = 72;
  function setRailW(w, save) {
    var compact = false;
    if (!w) {
      document.documentElement.style.removeProperty('--rail-w');
    } else {
      if (w < 150) { w = RAIL_COMPACT; compact = true; } else { w = Math.max(RAIL_MIN, Math.min(RAIL_MAX, Math.round(w))); }
      document.documentElement.style.setProperty('--rail-w', (w + 12) + 'px'); // 12 px — отступ панели от края окна
    }
    document.body.classList.toggle('lg-rail-compact', compact);
    if (save) { try { localStorage.setItem(RAIL_KEY, String(w || 0)); } catch (e) { /* хранилище недоступно */ } }
    document.dispatchEvent(new Event('freesaas:rail-toggle')); // ядро пересчитает размер названия компании
  }
  function setupRailResize() {
    var rail = document.querySelector('.rail');
    if (!rail) return;
    try { var saved = parseInt(localStorage.getItem(RAIL_KEY) || '0', 10) || 0; if (saved) setRailW(saved, false); } catch (e) { /* нет */ }
    var grip = document.createElement('div');
    grip.className = 'lg-rail-resizer';
    grip.setAttribute('role', 'separator');
    grip.setAttribute('aria-orientation', 'vertical');
    grip.setAttribute('tabindex', '0');
    grip.title = 'Потяните, чтобы изменить ширину меню. Совсем узко — только значки. Двойной щелчок — обычная ширина.';
    grip.setAttribute('aria-label', grip.title);
    rail.appendChild(grip);
    grip.addEventListener('pointerdown', function (e) {
      e.preventDefault();
      var x0 = e.clientX;
      var w0 = rail.getBoundingClientRect().width;
      try { grip.setPointerCapture(e.pointerId); } catch (err) { /* слушаем всю страницу */ }
      document.body.classList.add('lg-rail-resizing');
      function move(ev) { setRailW(w0 + (ev.clientX - x0), true); }
      function up() {
        document.removeEventListener('pointermove', move);
        document.removeEventListener('pointerup', up);
        document.removeEventListener('pointercancel', up);
        document.body.classList.remove('lg-rail-resizing');
      }
      document.addEventListener('pointermove', move);
      document.addEventListener('pointerup', up);
      document.addEventListener('pointercancel', up);
    });
    grip.addEventListener('dblclick', function () { setRailW(0, true); });
    grip.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      e.preventDefault();
      setRailW(rail.getBoundingClientRect().width + (e.key === 'ArrowRight' ? 24 : -24), true);
    });
  }

  // Ссылка «[Возврат]» в строке навигации — круглая кнопка со стрелкой «назад», подпись во всплывающей подсказке.
  function decorateReturn() {
    var links = document.querySelectorAll('a.bc-return');
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      if (a.querySelector('svg')) continue;
      var label = (a.textContent || '').replace(/[\[\]]/g, '').trim() || 'Назад';
      var s = makeSvg('arrow-left');
      if (!s) continue;
      a.title = label;
      a.setAttribute('aria-label', label);
      a.textContent = '';
      a.appendChild(s);
      a.classList.add('lg-return');
    }
    // У страницы свой заголовок h1 (модули wahelp, smsgateway24, salescontrol…): кнопка «назад» — в строке заголовка,
    // иначе крошки с последним пунктом выглядят вторым таким же заголовком. Двухуровневые крошки после этого скрывает glass.css.
    var main = document.querySelector('.main');
    var h1 = main && main.querySelector('h1');
    var back = main && main.querySelector('.breadcrumbs-row > a.lg-return');
    if (h1 && back && !h1.querySelector('a.lg-return')) {
      h1.insertBefore(back, h1.firstChild);
      h1.classList.add('lg-has-return');
    }
  }

  // Плашка «Почта: N» над страницей → один счётчик у раздела «Почта» в меню (как у «Общения» от чата).
  // Сама плашка скрыта в glass.css; полоса уведомлений прячется, если в ней больше ничего нет.
  // Раздел ищем по ссылке /mail, а не по ключу группы: ключ менялся (mail.menu.group → mailbox.menu.group).
  // Счётчик — только в названии раздела; если раздела нет — у самого пункта. Не на ссылке-заголовке и названии сразу
  // (название лежит внутри ссылки — получалось два числа подряд) и не на подпункте «Почта» (третье число).
  function mailBadge() {
    var chip = document.querySelector('.notices-bar a.notice-chip[href="/mail"]');
    var m = chip ? (chip.textContent || '').replace(/\s/g, '').match(/(\d+)/) : null;
    var n = m ? parseInt(m[1], 10) : 0;
    var old = document.querySelectorAll('.lg-mail-badge');
    for (var i = 0; i < old.length; i++) old[i].parentNode.removeChild(old[i]);
    var link = document.querySelector('.rail-nav a[href="/mail"]');
    if (!n || !link) return;
    var group = link.closest('.rail-group');
    var target = (group && group.querySelector('.rail-group-bar .rail-group-title')) || link;
    var b = document.createElement('span');
    b.className = 'chat-rail-badge lg-mail-badge';
    b.textContent = n > 99999 ? '99999+' : String(n);
    b.title = chip.title || '';
    target.appendChild(b);
  }

  // Обновления — счётчик непосредственно у пункта внутри «Настроек».
  function updatesBadge() {
    var chip = document.querySelector('.notices-bar a.notice-chip[href="/updates"]');
    var match = chip && (chip.textContent || '').match(/\d+/);
    var count = match ? parseInt(match[0], 10) : 0;
    document.querySelectorAll('.lg-updates-badge').forEach(function (b) { b.remove(); });
    if (!count) return;
    document.querySelectorAll('.rail-nav a[href="/updates"]').forEach(function (link) {
      var badge = document.createElement('span');
      badge.className = 'chat-rail-badge lg-updates-badge';
      badge.textContent = count > 99999 ? '99999+' : String(count);
      badge.title = chip.title || '';
      var target = link.querySelector(':scope > :is(.rail-link-text, .rail-group-title)') || link;
      target.appendChild(badge);
    });
  }

  function start() {
    document.documentElement.classList.add('lg');
    setupRailResize();
    decorateReturn();
    mailBadge();
    updatesBadge();
    setupNightButton();
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(refitBrand);
      document.fonts.addEventListener && document.fonts.addEventListener('loadingdone', refitBrand);
    }
    placeLogos();
    scan(document.body);
    new MutationObserver(function (muts) {
      for (var i = 0; i < muts.length; i++) {
        var m = muts[i];
        var n = m.type === 'characterData' ? m.target.parentElement : m.target;
        if (n && n.nodeType === 1 && n.closest) {
          var hit = n.closest(SEL);
          if (hit) apply(hit);
        }
        if (m.addedNodes) {
          for (var j = 0; j < m.addedNodes.length; j++) scan(m.addedNodes[j]);
        }
      }
    }).observe(document.body, { childList: true, subtree: true, characterData: true });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
