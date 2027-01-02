(function () {
  var THEME_KEY = 'freesaas.theme';
  var RAIL_KEY = 'freesaas.rail.collapsed';
  var mq = window.matchMedia('(prefers-color-scheme: dark)');

  /** Locale-aware UI number (matches I18n::number). */
  window.nfmt = function (n, decimals) {
    var loc = String(document.documentElement.lang || 'ru').slice(0, 2);
    var dec = decimals == null ? 0 : decimals;
    var tag = loc === 'en' ? 'en-US' : (loc === 'zh' ? 'zh-CN' : 'ru-RU');
    try {
      return Number(n).toLocaleString(tag, { minimumFractionDigits: dec, maximumFractionDigits: dec });
    } catch (e) {
      return String(n);
    }
  };

  window.t = function (key, replace) {
    var dict = window.FREESAAS_I18N || {};
    var text = dict[key] || key;
    if (replace && typeof replace === 'object') {
      Object.keys(replace).forEach(function (k) {
        text = text.split('{' + k + '}').join(String(replace[k]));
      });
    }
    return text;
  };

  /** CSRF token from <meta name="csrf-token"> or any injected form field. */
  window.freesaasCsrfToken = function () {
    var m = document.querySelector('meta[name="csrf-token"]');
    var t = m ? (m.getAttribute('content') || '') : '';
    if (t) return t;
    var inp = document.querySelector('input[name="csrf"]');
    return inp ? String(inp.value || '') : '';
  };

  /**
   * Shared hosts may block ALL multipart/form-data at nginx (403 HTML) as a temporary
   * shield for PHP multipart/OOM RCEs (e.g. CVE-2026-109618 / CVE-2026-109619).
   * Browser fetch(FormData) defaults to multipart — convert non-file bodies to
   * application/x-www-form-urlencoded so AJAX (DB jobs, nazop, …) keeps working.
   * Real file uploads must stay multipart until the host lifts the block / patches PHP.
   */
  function freesaasFormDataHasFiles(fd) {
    if (!fd || typeof fd.forEach !== 'function') return false;
    var found = false;
    fd.forEach(function (value) {
      if (typeof Blob !== 'undefined' && value instanceof Blob) {
        found = true;
      }
    });
    return found;
  }

  function freesaasFormDataToParams(fd) {
    var params = new URLSearchParams();
    fd.forEach(function (value, key) {
      if (typeof Blob !== 'undefined' && value instanceof Blob) {
        return;
      }
      params.append(key, value == null ? '' : String(value));
    });
    return params;
  }

  // Attach CSRF on same-origin mutating fetch (header + FormData/URLSearchParams body).
  if (typeof window.fetch === 'function') {
    var _fetch = window.fetch.bind(window);
    window.fetch = function (input, init) {
      init = init ? Object.assign({}, init) : {};
      var method = String(init.method || (input && input.method) || 'GET').toUpperCase();
      var url = typeof input === 'string' ? input : (input && input.url) || '';
      var mutating = method !== 'GET' && method !== 'HEAD' && method !== 'OPTIONS';
      var sameOrigin = !url || url.charAt(0) === '/' || url.indexOf(window.location.origin) === 0;
      if (mutating && sameOrigin) {
        var token = window.freesaasCsrfToken();
        if (token) {
          var headers = init.headers;
          if (!headers || typeof headers === 'undefined') {
            init.headers = { 'X-CSRF-Token': token };
          } else if (typeof Headers !== 'undefined' && headers instanceof Headers) {
            if (!headers.has('X-CSRF-Token') && !headers.has('x-csrf-token')) {
              headers.set('X-CSRF-Token', token);
            }
          } else if (Array.isArray(headers)) {
            init.headers = headers.concat([['X-CSRF-Token', token]]);
          } else {
            var h = Object.assign({}, headers);
            if (!h['X-CSRF-Token'] && !h['x-csrf-token']) {
              h['X-CSRF-Token'] = token;
            }
            init.headers = h;
          }
          // Body field survives proxies that strip custom headers.
          try {
            if (typeof FormData !== 'undefined' && init.body instanceof FormData) {
              if (!init.body.has('csrf')) {
                init.body.append('csrf', token);
              }
            } else if (typeof URLSearchParams !== 'undefined' && init.body instanceof URLSearchParams) {
              if (!init.body.has('csrf')) {
                init.body.append('csrf', token);
              }
            } else if (typeof init.body === 'string') {
              var ct = '';
              var hdrs = init.headers;
              if (hdrs && typeof Headers !== 'undefined' && hdrs instanceof Headers) {
                ct = String(hdrs.get('Content-Type') || hdrs.get('content-type') || '');
              } else if (hdrs && !Array.isArray(hdrs) && typeof hdrs === 'object') {
                ct = String(hdrs['Content-Type'] || hdrs['content-type'] || '');
              } else if (Array.isArray(hdrs)) {
                for (var i = 0; i < hdrs.length; i++) {
                  if (String(hdrs[i][0] || '').toLowerCase() === 'content-type') {
                    ct = String(hdrs[i][1] || '');
                    break;
                  }
                }
              }
              ct = ct.toLowerCase();
              if (ct.indexOf('application/json') !== -1) {
                try {
                  var obj = init.body === '' ? {} : JSON.parse(init.body);
                  if (obj && typeof obj === 'object' && !Array.isArray(obj) && obj.csrf == null) {
                    obj.csrf = token;
                    init.body = JSON.stringify(obj);
                  }
                } catch (jsonIgnore) { /* leave body */ }
              } else if (
                ct.indexOf('application/x-www-form-urlencoded') !== -1 ||
                (ct === '' && init.body.indexOf('=') !== -1)
              ) {
                if (!/(^|&)csrf=/.test(init.body)) {
                  init.body += (init.body.length ? '&' : '') + 'csrf=' + encodeURIComponent(token);
                }
              }
            }
          } catch (ignore) { /* ignore */ }
        }
        // Prefer urlencoded over multipart when no files (host WAF often blocks multipart).
        try {
          if (
            typeof FormData !== 'undefined' &&
            typeof URLSearchParams !== 'undefined' &&
            init.body instanceof FormData &&
            !freesaasFormDataHasFiles(init.body)
          ) {
            init.body = freesaasFormDataToParams(init.body);
          }
        } catch (encIgnore) { /* leave multipart */ }
      }
      return _fetch(input, init);
    };
  }

  // MPA navigation progress bar
  // Must paint synchronously in the click/submit handler — browsers freeze
  // timers/paints on the old document once navigation starts, so a delayed
  // setTimeout(show) never becomes visible.
  var NAV_SAFETY_MS = 15000;
  var navEl = null;
  var navBar = null;
  var navSafetyTimer = null;
  var navTrickleTimer = null;
  var navActive = false;
  var navPct = 0;

  function ensureNavProgress() {
    if (navEl) return navEl;
    navEl = document.createElement('div');
    navEl.id = 'nav-progress';
    navEl.className = 'nav-progress';
    navEl.setAttribute('role', 'progressbar');
    navEl.setAttribute('aria-hidden', 'true');
    navEl.setAttribute('aria-valuemin', '0');
    navEl.setAttribute('aria-valuemax', '100');
    navBar = document.createElement('div');
    navBar.className = 'nav-progress-bar';
    navEl.appendChild(navBar);
    (document.body || document.documentElement).appendChild(navEl);
    return navEl;
  }

  function navClearTimers() {
    if (navSafetyTimer) { clearTimeout(navSafetyTimer); navSafetyTimer = null; }
    if (navTrickleTimer) { clearInterval(navTrickleTimer); navTrickleTimer = null; }
  }

  function navSetWidth(pct) {
    navPct = pct;
    if (!navBar) return;
    navBar.style.width = pct + '%';
    if (navEl) navEl.setAttribute('aria-valuenow', String(Math.round(pct)));
  }

  function navStart() {
    ensureNavProgress();
    navClearTimers();
    navActive = true;
    navEl.classList.remove('is-done');
    navEl.setAttribute('aria-label', window.t('core.layout.nav_loading'));
    navEl.setAttribute('aria-hidden', 'false');
    navEl.setAttribute('aria-busy', 'true');
    navEl.classList.add('is-active');
    navSetWidth(0);
    // Force layout so the first paint includes the bar before navigation freezes the page
    void navEl.offsetWidth;
    navSetWidth(18);
    void navEl.offsetWidth;

    navTrickleTimer = setInterval(function () {
      if (navPct >= 90) return;
      var next = navPct + Math.max(0.5, (90 - navPct) * 0.08);
      if (next > 90) next = 90;
      navSetWidth(next);
    }, 200);

    navSafetyTimer = setTimeout(function () {
      navDone();
    }, NAV_SAFETY_MS);
  }

  function navDone() {
    navClearTimers();
    var wasActive = navActive;
    navActive = false;
    if (!navEl) return;
    if (!wasActive || !navEl.classList.contains('is-active')) {
      navEl.classList.remove('is-done', 'is-active');
      navEl.setAttribute('aria-hidden', 'true');
      navEl.removeAttribute('aria-busy');
      navSetWidth(0);
      return;
    }
    navEl.classList.add('is-done');
    navSetWidth(100);
    setTimeout(function () {
      if (!navEl || navActive) return;
      navEl.classList.remove('is-active', 'is-done');
      navEl.setAttribute('aria-hidden', 'true');
      navEl.removeAttribute('aria-busy');
      navSetWidth(0);
    }, 220);
  }

  window.FreesaasNav = { start: navStart, done: navDone };

  function navSameOriginUrl(href) {
    if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return null;
    try {
      var url = new URL(href, window.location.href);
      if (url.origin !== window.location.origin) return null;
      if (url.pathname === window.location.pathname
          && url.search === window.location.search
          && url.hash) {
        return null;
      }
      return url;
    } catch (err) {
      return null;
    }
  }

  function navNormPath(pathname) {
    if (!pathname || pathname === '/') return '/';
    return pathname.replace(/\/+$/, '') || '/';
  }

  /** Mirror PHP NavContext::rewriteHref for dynamic / missed anchors. */
  function navApplyRet(url, anchor) {
    if (!url || (anchor && anchor.hasAttribute('data-nav-no-ret'))) return url;
    var cur = new URL(window.location.href);
    cur.hash = '';
    cur.searchParams.delete('ret');
    var current = cur.pathname + cur.search;
    var ret = new URLSearchParams(window.location.search).get('ret') || '';
    var path = navNormPath(url.pathname);
    var retPath = '';
    if (ret && ret.charAt(0) === '/') {
      try {
        retPath = navNormPath(new URL(ret, window.location.origin).pathname);
      } catch (err) {
        retPath = '';
      }
    }
    // Cancel/up: bare link to ret path → full filtered return URL.
    if (ret && retPath && path === retPath) {
      var bare = true;
      url.searchParams.forEach(function (_v, k) {
        if (k !== 'ret') bare = false;
      });
      if (bare) {
        try {
          return new URL(ret, window.location.origin);
        } catch (err2) {
          return url;
        }
      }
      return url;
    }
    // Outbound to another path: attach current screen as ret.
    if (!current || current === '/') return url;
    if (path === navNormPath(cur.pathname)) return url;
    if (url.searchParams.has('ret')) return url;
    url.searchParams.set('ret', current);
    return url;
  }

  function navEnsureFormRet(form) {
    if (!form || form.hasAttribute('data-nav-no-ret')) return;
    var ret = new URLSearchParams(window.location.search).get('ret') || '';
    if (!ret) return;
    var existing = form.querySelector('input[name="ret"]');
    if (existing) {
      existing.value = ret;
      return;
    }
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'ret';
    input.value = ret;
    form.insertBefore(input, form.firstChild);
  }

  function navGo(href) {
    navStart();
    // Yield one frame so the bar paints, then navigate
    requestAnimationFrame(function () {
      window.location.href = href;
    });
  }

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented) return;
    if (e.button !== 0) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    if (a.hasAttribute('download')) return;
    var target = (a.getAttribute('target') || '').toLowerCase();
    if (target && target !== '_self') return;
    var url = navSameOriginUrl(a.getAttribute('href'));
    if (!url) return;
    url = navApplyRet(url, a);
    e.preventDefault();
    navGo(url.href);
  });

  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented) return;
    var form = e.target;
    if (!form || !form.tagName || form.tagName.toLowerCase() !== 'form') return;
    var fTarget = (form.getAttribute('target') || '').toLowerCase();
    if (fTarget && fTarget !== '_self') return;
    navEnsureFormRet(form);
    navStart();
  });

  window.addEventListener('pageshow', function () {
    navDone();
  });

  function resolveTheme(mode) {
    if (mode === 'light' || mode === 'dark') return mode;
    return mq.matches ? 'dark' : 'light';
  }

  function getThemeMode() {
    try {
      return localStorage.getItem(THEME_KEY) || 'system';
    } catch (e) {
      return 'system';
    }
  }

  function applyTheme(mode) {
    var m = mode || getThemeMode();
    if (m !== 'light' && m !== 'dark' && m !== 'system') m = 'system';
    var resolved = resolveTheme(m);
    document.documentElement.setAttribute('data-theme', resolved);
    document.documentElement.setAttribute('data-theme-mode', m);
    try { localStorage.setItem(THEME_KEY, m); } catch (e) {}
    document.querySelectorAll('[data-theme-switch]').forEach(function (group) {
      group.querySelectorAll('[data-theme-set]').forEach(function (btn) {
        var on = btn.getAttribute('data-theme-set') === m;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    });
  }

  function bindThemeControls() {
    document.querySelectorAll('[data-theme-set]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        applyTheme(btn.getAttribute('data-theme-set'));
      });
    });
    if (typeof mq.addEventListener === 'function') {
      mq.addEventListener('change', function () {
        if (getThemeMode() === 'system') applyTheme('system');
      });
    } else if (typeof mq.addListener === 'function') {
      mq.addListener(function () {
        if (getThemeMode() === 'system') applyTheme('system');
      });
    }
    applyTheme(getThemeMode());
  }

  // Command palette
  var input = document.getElementById('cmd');
  var list = document.getElementById('cmd-list');
  if (input && list) {
    var commands = [];
    try { commands = JSON.parse(input.getAttribute('data-commands') || '[]'); } catch (e) { commands = []; }

    function render(q) {
      var query = (q || '').toLowerCase().trim();
      list.innerHTML = '';
      var matches = commands.filter(function (c) {
        if (!query) return true;
        return String(c.title || '').toLowerCase().indexOf(query) >= 0
          || String(c.path || '').toLowerCase().indexOf(query) >= 0
          || String(c.group || '').toLowerCase().indexOf(query) >= 0;
      }).slice(0, 8);

      if (!matches.length) {
        list.hidden = true;
        return;
      }
      matches.forEach(function (c) {
        var li = document.createElement('li');
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = (c.group ? c.group + ' · ' : '') + c.title + '  ' + c.path;
        btn.addEventListener('click', function () {
          if (window.FreesaasNav) {
            window.FreesaasNav.start();
            requestAnimationFrame(function () {
              window.location.href = c.path;
            });
          } else {
            window.location.href = c.path;
          }
        });
        li.appendChild(btn);
        list.appendChild(li);
      });
      list.hidden = false;
    }

    input.addEventListener('input', function () { render(input.value); });
    input.addEventListener('focus', function () { render(input.value); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { list.hidden = true; }
      if (e.key === 'Enter') {
        var first = list.querySelector('button');
        if (first) { e.preventDefault(); first.click(); }
      }
    });
    document.addEventListener('click', function (e) {
      if (!input.contains(e.target) && !list.contains(e.target)) list.hidden = true;
    });
  }

  // Auto-submit filters
  // Search debounce default is intentionally generous: these forms do a full GET
  // navigation (not AJAX). 400ms forced users to type without pauses; 800ms +
  // focus restore after reload is comfortable for material/PIN queries.
  var FILTER_SEARCH_DEBOUNCE_MS = 800;
  var FILTER_FOCUS_KEY = 'freesaas.filterFocus';
  document.querySelectorAll('form[data-auto-filter]').forEach(function (form) {
    function submitFilter(fromEl) {
      if (fromEl && fromEl.name) {
        try {
          sessionStorage.setItem(
            FILTER_FOCUS_KEY,
            (location.pathname || '') + '|' + fromEl.name + '|' + String(fromEl.selectionStart || 0)
          );
        } catch (err) { /* private mode */ }
      }
      if (window.FreesaasNav) window.FreesaasNav.start();
      // Native submit() skips the submit event; yield a frame so the bar paints
      requestAnimationFrame(function () {
        form.submit();
      });
    }
    form.querySelectorAll('select').forEach(function (sel) {
      if (sel.hasAttribute('data-auto-submit-ignore')) return;
      sel.addEventListener('change', function () {
        submitFilter();
      });
    });
    // Number/checkbox/etc. marked for immediate apply (attribute was unused until now)
    form.querySelectorAll('input[data-filter-change], textarea[data-filter-change]').forEach(function (el) {
      el.addEventListener('change', function () {
        submitFilter();
      });
    });
    // Date / datetime filters (incl. data-auto-submit on procedures etc.)
    form.querySelectorAll('input[type="date"], input[type="datetime-local"]').forEach(function (el) {
      if (el.hasAttribute('data-filter-change')) return; // already bound above
      el.addEventListener('change', function () {
        submitFilter();
      });
    });
    // Datalist / catalog pickers: submit only on option match (or clear).
    // Match is case-insensitive (Cyrillic via toLocaleLowerCase); value is
    // normalized to the canonical option text before submit.
    form.querySelectorAll('input[data-filter-pick]').forEach(function (pick) {
      var last = pick.value;
      var listId = pick.getAttribute('list') || '';
      var list = listId ? document.getElementById(listId) : null;
      function fold(s) {
        return String(s).trim().toLocaleLowerCase();
      }
      function findOption(val) {
        if (!list || !list.options) return null;
        var needle = fold(val);
        if (needle === '') return null;
        for (var i = 0; i < list.options.length; i++) {
          if (fold(list.options[i].value) === needle) return list.options[i];
        }
        return null;
      }
      function maybeSubmit() {
        var raw = pick.value;
        var trimmed = String(raw).trim();
        if (trimmed === '') {
          if (raw === last) return;
          last = raw;
          submitFilter(pick);
          return;
        }
        var opt = findOption(raw);
        if (!opt) return;
        if (pick.value !== opt.value) pick.value = opt.value;
        if (pick.value === last) return;
        last = pick.value;
        submitFilter(pick);
      }
      pick.addEventListener('input', maybeSubmit);
      pick.addEventListener('change', maybeSubmit);
      pick.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          maybeSubmit();
        }
      });
    });
    // Bind every debounced / search field (forms often have 2+: PIN + product name).
    // Optional per-field override: data-filter-debounce="1200" (ms).
    // Text search: wait until ≥2 chars (empty still submits to clear). Number ids stay 1+.
    // Skip data-filter-pick — those wait for an exact datalist selection.
    var FILTER_SEARCH_MIN_CHARS = 2;
    form.querySelectorAll('input[data-filter-debounce], input[type="search"]').forEach(function (search) {
      if (search.hasAttribute('data-filter-pick')) return;
      var t = null;
      var last = search.value;
      var rawDelay = search.getAttribute('data-filter-debounce');
      var delay = FILTER_SEARCH_DEBOUNCE_MS;
      if (rawDelay !== null && rawDelay !== '' && /^\d+$/.test(rawDelay)) {
        delay = Math.max(200, parseInt(rawDelay, 10));
      }
      var isTextSearch = search.type === 'search' || search.type === 'text' || search.type === '';
      function readyToSearch(val) {
        if (!isTextSearch) return true;
        var len = String(val).trim().length;
        return len === 0 || len >= FILTER_SEARCH_MIN_CHARS;
      }
      search.addEventListener('input', function () {
        clearTimeout(t);
        t = setTimeout(function () {
          var val = search.value;
          if (val === last) return;
          if (!readyToSearch(val)) return;
          last = val;
          submitFilter(search);
        }, delay);
      });
      search.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          clearTimeout(t);
          var val = search.value;
          if (!readyToSearch(val)) return;
          if (val !== last) last = val;
          submitFilter(search);
        }
      });
    });
  });
  // After a debounced filter GET, put caret back so typing can continue.
  (function restoreFilterFocus() {
    var raw;
    try {
      raw = sessionStorage.getItem(FILTER_FOCUS_KEY);
      if (raw) sessionStorage.removeItem(FILTER_FOCUS_KEY);
    } catch (err) {
      return;
    }
    if (!raw) return;
    var parts = raw.split('|');
    if (parts.length < 2 || parts[0] !== (location.pathname || '')) return;
    var formEl = document.querySelector('form[data-auto-filter]');
    var el = formEl && formEl.elements ? formEl.elements.namedItem(parts[1]) : null;
    if (el && el.length !== undefined && el.tagName === undefined) el = el[0] || null;
    if (!el || typeof el.focus !== 'function') return;
    el.focus();
    if (typeof el.setSelectionRange === 'function' && el.type !== 'number') {
      var pos = parseInt(parts[2] || String(el.value.length), 10);
      if (isNaN(pos) || pos < 0) pos = el.value.length;
      try { el.setSelectionRange(pos, pos); } catch (err2) { /* not text-like */ }
    }
  })();

  // Pager: keyboard ←/→ (no swipe — conflicts with horizontal table scroll on mobile)
  (function () {
    function activePager() {
      return document.querySelector('.pager[data-pager-prev], .pager[data-pager-next]');
    }
    function go(dir) {
      var pager = activePager();
      if (!pager) return;
      var href = pager.getAttribute(dir === 'prev' ? 'data-pager-prev' : 'data-pager-next');
      if (href) {
        if (window.FreesaasNav) {
          window.FreesaasNav.start();
          requestAnimationFrame(function () {
            location.href = href;
          });
        } else {
          location.href = href;
        }
      }
    }
    function typingTarget(el) {
      if (!el || !el.tagName) return false;
      var tag = el.tagName.toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select') return true;
      if (el.isContentEditable) return true;
      return !!(el.closest && el.closest('[contenteditable="true"]'));
    }
    document.addEventListener('keydown', function (e) {
      if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey) return;
      if (typingTarget(e.target)) return;
      if (e.key === 'ArrowLeft') {
        e.preventDefault();
        go('prev');
      } else if (e.key === 'ArrowRight') {
        e.preventDefault();
        go('next');
      }
    });
  })();

  document.querySelectorAll('select[data-auto-submit]').forEach(function (sel) {
    if (sel.closest('form[data-auto-filter]')) return;
    sel.addEventListener('change', function () {
      if (!sel.form) return;
      if (window.FreesaasNav) window.FreesaasNav.start();
      requestAnimationFrame(function () {
        sel.form.submit();
      });
    });
  });

  // Desktop collapsible rail
  var body = document.body;
  var toggle = document.getElementById('rail-toggle');
  var expand = document.getElementById('rail-expand');
  var expandAllBtn = document.getElementById('rail-expand-all');
  var RAIL_GROUP_KEY = 'freesaas.rail.group';
  var railNav = document.getElementById('rail-nav');

  function isMobileNav() {
    return window.matchMedia('(max-width: 900px)').matches;
  }

  function setCollapsed(on) {
    if (isMobileNav() || body.classList.contains('rail-mega')) return;
    body.classList.toggle('rail-collapsed', !!on);
    if (expand) expand.hidden = !on;
    try { localStorage.setItem(RAIL_KEY, on ? '1' : '0'); } catch (e) {}
    try {
      document.dispatchEvent(new CustomEvent('freesaas:rail-toggle', { detail: { collapsed: !!on } }));
    } catch (e2) {}
  }

  function railPeekEnabled() {
    return body.getAttribute('data-rail-peek') === '1';
  }

  function applyRailGroupOpen(isOpenFn, persistEl) {
    if (!railNav) return;
    var groups = railNav.querySelectorAll('.rail-group');
    groups.forEach(function (g) {
      var open = !!isOpenFn(g);
      g.classList.toggle('is-open', open);
      var btn = g.querySelector('.rail-group-toggle');
      if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    if (persistEl) {
      var key = persistEl.getAttribute('data-group-key') || '';
      if (key) {
        try { localStorage.setItem(RAIL_GROUP_KEY, key); } catch (e) {}
      }
    }
  }

  var pinnedGroup = null;
  var showOnlyPinned = function () {};
  var clearPeekTimer = function () {};

  function setRailMega(on) {
    on = !!on;
    var closeBtn = document.getElementById('nav-close');
    var i18n = window.FREESAAS_I18N || {};
    if (on) {
      body.classList.remove('rail-collapsed');
      if (expand) expand.hidden = true;
      clearPeekTimer();
      applyRailGroupOpen(function () { return true; }, null);
      body.classList.add('rail-mega');
      if (expandAllBtn) expandAllBtn.setAttribute('aria-expanded', 'true');
      if (closeBtn) {
        var closeLabel = i18n['core.layout.menu_expand_close'] || closeBtn.getAttribute('aria-label') || '';
        if (closeLabel) {
          closeBtn.setAttribute('aria-label', closeLabel);
          closeBtn.setAttribute('title', closeLabel);
        }
        closeBtn.focus();
      }
    } else {
      body.classList.remove('rail-mega');
      if (expandAllBtn) expandAllBtn.setAttribute('aria-expanded', 'false');
      if (closeBtn) {
        var navClose = i18n['core.layout.close_menu'] || '';
        if (navClose) {
          closeBtn.setAttribute('aria-label', navClose);
          closeBtn.setAttribute('title', navClose);
        }
      }
      showOnlyPinned(false);
      try {
        if (!isMobileNav() && localStorage.getItem(RAIL_KEY) === '1') setCollapsed(true);
      } catch (e) {}
    }
  }

  function isRailMega() {
    return body.classList.contains('rail-mega');
  }

  if (railNav) {
    function findPinnedRailGroup() {
      var activeLink = railNav.querySelector('a.is-active');
      if (activeLink) return activeLink.closest('.rail-group');
      var open = railNav.querySelector('.rail-group.is-open');
      if (open) return open;
      var saved = null;
      try { saved = localStorage.getItem(RAIL_GROUP_KEY); } catch (e) {}
      var groups = railNav.querySelectorAll('.rail-group');
      if (saved) {
        for (var i = 0; i < groups.length; i++) {
          if (groups[i].getAttribute('data-group-key') === saved) return groups[i];
        }
      }
      return groups[0] || null;
    }

    pinnedGroup = findPinnedRailGroup();

    showOnlyPinned = function (persist) {
      if (isRailMega()) return;
      if (!pinnedGroup) {
        applyRailGroupOpen(function () { return false; }, null);
        return;
      }
      applyRailGroupOpen(function (g) { return g === pinnedGroup; }, persist ? pinnedGroup : null);
    };

    function peekRailGroup(groupEl) {
      if (!groupEl || isRailMega()) return;
      applyRailGroupOpen(function (g) {
        return g === groupEl || g === pinnedGroup;
      }, null);
    }

    if (pinnedGroup) showOnlyPinned(!railNav.querySelector('a.is-active'));

    function canHoverRail() {
      return !isRailMega()
        && railPeekEnabled()
        && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    }

    var peekTimer = null;
    var peekPending = null;
    var PEEK_DELAY_MS = 500;

    clearPeekTimer = function () {
      if (peekTimer) {
        clearTimeout(peekTimer);
        peekTimer = null;
      }
      peekPending = null;
    };

    function schedulePeek(group) {
      if (!canHoverRail()) return;
      if (group === peekPending) return;

      if (group === pinnedGroup) {
        clearPeekTimer();
        showOnlyPinned(false);
        return;
      }

      if (group.classList.contains('is-open')) return;

      clearPeekTimer();
      peekPending = group;
      peekTimer = setTimeout(function () {
        peekTimer = null;
        peekPending = null;
        peekRailGroup(group);
      }, PEEK_DELAY_MS);
    }

    railNav.addEventListener('mouseover', function (ev) {
      if (!canHoverRail()) return;
      var group = ev.target.closest('.rail-group');
      if (!group || !railNav.contains(group)) return;
      schedulePeek(group);
    });

    railNav.addEventListener('mouseleave', function () {
      if (!canHoverRail()) return;
      clearPeekTimer();
      showOnlyPinned(false);
    });

    railNav.addEventListener('click', function (ev) {
      if (isRailMega()) return;
      var btn = ev.target.closest('.rail-group-toggle');
      if (!btn || !railNav.contains(btn)) return;
      var group = btn.closest('.rail-group');
      if (!group) return;
      clearPeekTimer();
      if (group === pinnedGroup && group.classList.contains('is-open')) {
        pinnedGroup = null;
        try { localStorage.removeItem(RAIL_GROUP_KEY); } catch (e) {}
        applyRailGroupOpen(function () { return false; }, null);
        return;
      }
      pinnedGroup = group;
      showOnlyPinned(true);
    });
  }

  if (expandAllBtn) {
    expandAllBtn.setAttribute('aria-expanded', 'false');
    expandAllBtn.addEventListener('click', function () {
      setRailMega(true);
    });
  }

  try {
    if (!isMobileNav() && localStorage.getItem(RAIL_KEY) === '1') setCollapsed(true);
  } catch (e) {}

  if (toggle) {
    toggle.addEventListener('click', function () { setCollapsed(true); });
  }
  if (expand) {
    expand.addEventListener('click', function () { setCollapsed(false); });
  }

  // Home news mobile tabs
  var homeCols = document.getElementById('home-news-cols');
  var homeTabs = document.querySelectorAll('.home-news-tab');
  if (homeCols && homeTabs.length) {
    var cards = homeCols.querySelectorAll('.home-news-card');
    function goSlide(i) {
      if (!cards[i]) return;
      cards[i].scrollIntoView({ behavior: 'smooth', inline: 'start', block: 'nearest' });
      homeTabs.forEach(function (t, j) { t.classList.toggle('is-active', j === i); });
    }
    homeTabs.forEach(function (tab, i) {
      tab.addEventListener('click', function () { goSlide(i); });
    });
    homeCols.addEventListener('scroll', function () {
      var center = homeCols.scrollLeft + homeCols.clientWidth / 2;
      var idx = 0;
      cards.forEach(function (card, j) {
        if (center >= card.offsetLeft) idx = j;
      });
      homeTabs.forEach(function (t, j) { t.classList.toggle('is-active', j === idx); });
    });
  }

  // Mobile drawer
  var navOpenBtn = document.getElementById('nav-open');
  var navCloseBtn = document.getElementById('nav-close');
  var backdrop = document.getElementById('nav-backdrop');
  var rail = document.getElementById('rail');

  function setNavOpen(on) {
    body.classList.toggle('nav-open', !!on);
    if (navOpenBtn) navOpenBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
    if (backdrop) backdrop.hidden = !on;
    if (on && rail) {
      var focusable = rail.querySelector('a, button');
      if (focusable) focusable.focus();
    }
  }

  function closeNav() { setNavOpen(false); }

  function closeRailOverlay() {
    if (isRailMega()) {
      setRailMega(false);
      return;
    }
    closeNav();
  }

  if (navOpenBtn) {
    navOpenBtn.addEventListener('click', function () { setNavOpen(true); });
  }
  if (navCloseBtn) {
    navCloseBtn.addEventListener('click', closeRailOverlay);
  }
  if (backdrop) {
    backdrop.addEventListener('click', closeNav);
  }
  if (rail) {
    rail.querySelectorAll('a').forEach(function (link) {
      link.addEventListener('click', function () {
        if (isRailMega()) setRailMega(false);
        if (isMobileNav()) closeNav();
      });
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if (isRailMega()) {
      setRailMega(false);
      return;
    }
    if (body.classList.contains('nav-open')) {
      closeNav();
    }
  });
  window.addEventListener('resize', function () {
    if (isRailMega()) setRailMega(false);
    if (!isMobileNav()) {
      closeNav();
      try {
        if (localStorage.getItem(RAIL_KEY) === '1') setCollapsed(true);
        else setCollapsed(false);
      } catch (e) {}
    } else {
      body.classList.remove('rail-collapsed');
      if (expand) expand.hidden = true;
    }
  });

  bindThemeControls();


  // Bulk selection / group actions on list tables
  document.querySelectorAll('[data-bulk-form]').forEach(function (form) {
    var selectAll = form.querySelector('[data-bulk-select-all]');
    var actionSel = form.querySelector('[data-bulk-action]');
    var submitBtn = form.querySelector('[data-bulk-submit]');
    var fields = form.querySelectorAll('[data-bulk-field-for]');
    var lastCheck = null;

    function rowChecks() {
      return Array.prototype.slice.call(form.querySelectorAll('[data-bulk-id]'));
    }

    function syncRowClasses() {
      rowChecks().forEach(function (c) {
        var tr = c.closest('tr');
        if (tr) tr.classList.toggle('is-bulk-selected', !!c.checked);
      });
    }

    function syncSelectAll() {
      if (!selectAll) return;
      var all = rowChecks();
      selectAll.checked = all.length > 0 && all.every(function (c) { return c.checked; });
      selectAll.indeterminate = !selectAll.checked && all.some(function (c) { return c.checked; });
    }

    function syncFields() {
      var action = actionSel ? String(actionSel.value || '0') : '0';
      fields.forEach(function (el) {
        var forAction = el.getAttribute('data-bulk-field-for') || '';
        var show = forAction !== '' && forAction === action;
        el.hidden = !show;
        el.querySelectorAll('select, input').forEach(function (inp) {
          inp.disabled = !show;
        });
      });
    }

    function syncActionLimits() {
      if (!actionSel) return;
      var n = rowChecks().filter(function (c) { return c.checked; }).length;
      Array.prototype.forEach.call(actionSel.options, function (opt) {
        var maxAttr = opt.getAttribute('data-bulk-max-selection');
        if (maxAttr === null || maxAttr === '') {
          opt.disabled = false;
          return;
        }
        var maxN = parseInt(maxAttr, 10);
        if (!(maxN > 0)) {
          opt.disabled = false;
          return;
        }
        opt.disabled = n > maxN;
      });
      var selected = actionSel.options[actionSel.selectedIndex];
      if (selected && selected.disabled) {
        actionSel.value = '0';
        syncFields();
      }
    }

    function syncSubmit() {
      if (!submitBtn) return;
      var any = rowChecks().some(function (c) { return c.checked; });
      var action = actionSel ? String(actionSel.value || '0') : '0';
      var selected = actionSel && actionSel.options[actionSel.selectedIndex];
      var actionOk = action !== '0' && !(selected && selected.disabled);
      var allowEmpty = !!(selected && selected.getAttribute && selected.getAttribute('data-bulk-allow-empty') === '1');
      submitBtn.disabled = !((any || allowEmpty) && actionOk);
    }

    function syncAll() {
      syncRowClasses();
      syncSelectAll();
      syncActionLimits();
      syncSubmit();
    }

    if (selectAll) {
      selectAll.addEventListener('change', function () {
        var on = selectAll.checked;
        rowChecks().forEach(function (c) { c.checked = on; });
        lastCheck = null;
        syncAll();
      });
    }

    // Expand hit-area to the whole checkbox cell (tall rows), but do not
    // re-toggle when the click already hit the input/label — that would
    // cancel the native checkbox flip (double switch).
    form.addEventListener('click', function (e) {
      var col = e.target && e.target.closest ? e.target.closest('.bulk-check-col') : null;
      if (!col || !form.contains(col)) return;

      var rowInput = col.querySelector('[data-bulk-id]');
      if (!rowInput) return; // header select-all: native + change handler

      var t = e.target;
      var onControl = t === rowInput
        || (t.closest && !!t.closest('label.bulk-check-hit') && col.contains(t));

      var boxes = rowChecks();
      if (e.shiftKey && lastCheck) {
        e.preventDefault();
        e.stopPropagation();
        var a = boxes.indexOf(lastCheck);
        var b = boxes.indexOf(rowInput);
        if (a >= 0 && b >= 0) {
          var from = Math.min(a, b);
          var to = Math.max(a, b);
          // Capture runs before native flip; current checked is pre-click.
          var on = !rowInput.checked;
          for (var i = from; i <= to; i++) {
            boxes[i].checked = on;
          }
          lastCheck = rowInput;
          syncAll();
        }
        return;
      }

      if (onControl) {
        // Native (or label) toggles; change handler will syncAll.
        lastCheck = rowInput;
        return;
      }

      e.preventDefault();
      e.stopPropagation();
      rowInput.checked = !rowInput.checked;
      lastCheck = rowInput;
      syncAll();
    }, true);

    form.addEventListener('change', function (e) {
      var t = e.target;
      if (t && t.getAttribute && t.getAttribute('data-bulk-id') !== null) {
        syncAll();
      }
      if (t === actionSel) {
        syncFields();
        syncSubmit();
      }
    });
    form.addEventListener('submit', function (e) {
      if (!actionSel || String(actionSel.value || '0') === '0') {
        e.preventDefault();
        return;
      }
      var opt = actionSel.options[actionSel.selectedIndex];
      // Int lists: numeric values. String-key lists (filenames): keep full value
      // — parseInt("2026-10-12_….sql.gz") would truncate to 2026.
      var stringKeys = form.getAttribute('data-bulk-keys') === '1';
      var idList = rowChecks().filter(function (c) { return c.checked; }).map(function (c) {
        var v = String(c.value || '');
        if (stringKeys) {
          return v;
        }
        if (/^\d+$/.test(v)) {
          return parseInt(v, 10) || 0;
        }
        return v;
      }).filter(function (id) {
        if (typeof id === 'number') return id > 0;
        return id !== '';
      });
      var allowEmpty = !!(opt && opt.getAttribute && opt.getAttribute('data-bulk-allow-empty') === '1');
      if (idList.length === 0 && !allowEmpty) {
        e.preventDefault();
        return;
      }
      var msg = '';
      if (opt && opt.getAttribute) {
        if (idList.length === 0) {
          msg = opt.getAttribute('data-confirm-empty') || opt.getAttribute('data-confirm') || '';
        } else {
          msg = opt.getAttribute('data-confirm') || '';
        }
      }
      if (msg && !window.confirm(msg)) {
        e.preventDefault();
        return;
      }
      // Pack checked ids into one field so large selections (300–1000+) do not
      // hit PHP max_input_vars and drop csrf / trailing ids → Forbidden (csrf).
      var packed = form.querySelector('[data-bulk-ids-json]');
      if (!packed) {
        packed = document.createElement('input');
        packed.type = 'hidden';
        packed.name = 'ids_json';
        packed.setAttribute('data-bulk-ids-json', '1');
        form.appendChild(packed);
      }
      packed.value = JSON.stringify(idList);
      rowChecks().forEach(function (c) {
        c.disabled = true; // exclude ids[] from POST
      });
    });
    syncFields();
    syncAll();
  });

  // Lightweight visual / source editor
  document.querySelectorAll('[data-rte]').forEach(function (root) {
    var visual = root.querySelector('.rte-visual');
    var source = root.querySelector('.rte-source');
    var modes = root.querySelectorAll('[data-rte-mode]');
    if (!visual || !source) return;

    var mode = 'visual';
    visual.innerHTML = source.value || '';

    function setMode(next) {
      if (next === mode) return;
      if (next === 'source') {
        source.value = visual.innerHTML;
        root.classList.add('is-source');
        source.hidden = false;
        mode = 'source';
        source.focus();
      } else {
        visual.innerHTML = source.value;
        root.classList.remove('is-source');
        source.hidden = true;
        mode = 'visual';
        visual.focus();
      }
      modes.forEach(function (btn) {
        btn.classList.toggle('is-active', btn.getAttribute('data-rte-mode') === mode);
      });
    }

    modes.forEach(function (btn) {
      btn.addEventListener('click', function () {
        setMode(btn.getAttribute('data-rte-mode') || 'visual');
      });
    });

    root.querySelectorAll('[data-cmd]').forEach(function (btn) {
      btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
      btn.addEventListener('click', function () {
        if (mode !== 'visual') return;
        var cmd = btn.getAttribute('data-cmd');
        var val = btn.getAttribute('data-value') || undefined;
        visual.focus();
        if (cmd === 'createLink') {
          var url = window.prompt(window.t ? window.t('crm.link_prompt') : 'Link URL', 'https://');
          if (!url) return;
          document.execCommand('createLink', false, url);
          return;
        }
        if (cmd === 'formatBlock' && val) {
          document.execCommand('formatBlock', false, val);
          return;
        }
        document.execCommand(cmd, false, val);
      });
    });

    visual.addEventListener('input', function () {
      if (mode === 'visual') source.value = visual.innerHTML;
    });

    var form = root.closest('form');
    if (form) {
      form.addEventListener('submit', function () {
        if (mode === 'visual') source.value = visual.innerHTML;
      });
    }
  });
})();

// Dashboard sortable lists (widgets + menu)
(function () {
  function bindSortable(list) {
    var dragEl = null;

    function items() {
      return Array.prototype.slice.call(list.children).filter(function (el) {
        return el.classList.contains('dashboard-layout-item');
      });
    }

    list.addEventListener('dragstart', function (e) {
      var handle = e.target.closest('.dashboard-drag-handle');
      if (!handle || !list.contains(handle)) return;
      var li = handle.closest('.dashboard-layout-item');
      if (!li || !list.contains(li)) return;
      dragEl = li;
      li.classList.add('is-dragging');
      try {
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', '1');
      } catch (err) {}
    });

    list.addEventListener('dragend', function () {
      if (dragEl) dragEl.classList.remove('is-dragging');
      items().forEach(function (el) { el.classList.remove('is-drag-over'); });
      dragEl = null;
    });

    list.addEventListener('dragover', function (e) {
      if (!dragEl) return;
      e.preventDefault();
      var over = e.target.closest('.dashboard-layout-item');
      if (!over || over === dragEl || !list.contains(over)) return;
      items().forEach(function (el) { el.classList.toggle('is-drag-over', el === over); });
      var rect = over.getBoundingClientRect();
      var before = (e.clientY - rect.top) < rect.height / 2;
      if (before) {
        list.insertBefore(dragEl, over);
      } else {
        list.insertBefore(dragEl, over.nextSibling);
      }
    });

    list.addEventListener('drop', function (e) {
      e.preventDefault();
      items().forEach(function (el) { el.classList.remove('is-drag-over'); });
    });
  }

  document.querySelectorAll('[data-sortable]').forEach(bindSortable);

  document.querySelectorAll('[data-password-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var wrap = btn.closest('.auth-pass');
      var input = wrap && wrap.querySelector('input');
      if (!input) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      var label = show
        ? (btn.getAttribute('data-label-hide') || '')
        : (btn.getAttribute('data-label-show') || '');
      if (label) btn.setAttribute('aria-label', label);
    });
  });

  // Date / datetime quick tools: − УД + (and УТ for datetime-local)
  (function () {
    function pad2(n) {
      return n < 10 ? '0' + n : String(n);
    }
    function todayYmd(d) {
      d = d || new Date();
      return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
    }
    function nowHm(d) {
      d = d || new Date();
      return pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }
    function parseDatePart(val) {
      if (!val) return null;
      var m = String(val).match(/^(\d{4})-(\d{2})-(\d{2})/);
      if (!m) return null;
      var dt = new Date(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10));
      if (isNaN(dt.getTime())) return null;
      return dt;
    }
    function timePart(val) {
      var m = String(val || '').match(/T(\d{2}:\d{2})/);
      return m ? m[1] : null;
    }
    function shiftYmd(ymd, delta) {
      var dt = parseDatePart(ymd) || new Date();
      dt.setDate(dt.getDate() + delta);
      return todayYmd(dt);
    }
    function notify(input) {
      try {
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
      } catch (e) { /* IE-less */ }
    }
    function setValue(input, next) {
      if (input.value === next) {
        notify(input);
        return;
      }
      input.value = next;
      notify(input);
    }
    function makeBtn(label, title, onClick) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'date-tools-btn';
      btn.textContent = label;
      if (title) {
        btn.title = title;
        btn.setAttribute('aria-label', title);
      }
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        onClick();
      });
      return btn;
    }
    function enhance(input) {
      if (!input || input.closest('.date-tools')) return;
      if (input.hasAttribute('data-no-date-tools')) return;
      if (input.disabled || input.readOnly) return;

      var isDt = input.type === 'datetime-local';
      var wrap = document.createElement('span');
      wrap.className = 'date-tools';
      input.parentNode.insertBefore(wrap, input);
      wrap.appendChild(input);

      var btns = document.createElement('span');
      btns.className = 'date-tools-btns';
      btns.setAttribute('role', 'group');

      btns.appendChild(makeBtn(
        window.t('core.date.btn_prev'),
        window.t('core.date.day_prev'),
        function () {
          if (isDt) {
            var t = timePart(input.value) || '00:00';
            setValue(input, shiftYmd(input.value, -1) + 'T' + t);
          } else {
            setValue(input, shiftYmd(input.value, -1));
          }
        }
      ));
      btns.appendChild(makeBtn(
        window.t('core.date.btn_today'),
        window.t('core.date.set_today'),
        function () {
          var ymd = todayYmd();
          if (isDt) {
            var t = timePart(input.value) || '00:00';
            setValue(input, ymd + 'T' + t);
          } else {
            setValue(input, ymd);
          }
        }
      ));
      btns.appendChild(makeBtn(
        window.t('core.date.btn_next'),
        window.t('core.date.day_next'),
        function () {
          if (isDt) {
            var t = timePart(input.value) || '00:00';
            setValue(input, shiftYmd(input.value, 1) + 'T' + t);
          } else {
            setValue(input, shiftYmd(input.value, 1));
          }
        }
      ));
      if (isDt) {
        btns.appendChild(makeBtn(
          window.t('core.date.btn_now'),
          window.t('core.date.set_now'),
          function () {
            var base = parseDatePart(input.value);
            var ymd = base ? todayYmd(base) : todayYmd();
            setValue(input, ymd + 'T' + nowHm());
          }
        ));
      }

      wrap.appendChild(btns);
    }

    document.querySelectorAll('input[type="date"], input[type="datetime-local"]').forEach(enhance);
  })();

  /** Company title before «by FreeSaaS»: shrink font, then drop whole words (no …). */
  (function () {
    var MIN_PX = 11;
    var DEFAULT_REM = { 'rail-brand': 1.15, 'topbar-brand': 0.95 };

    function remPx(rem) {
      var root = parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16;
      return rem * root;
    }

    function overflows(el) {
      return el.scrollWidth > el.clientWidth + 0.5;
    }

    function fitOne(el) {
      var full = (el.getAttribute('data-brand-full') || el.textContent || '').replace(/\s+/g, ' ').trim();
      if (!full) return;
      el.setAttribute('data-brand-full', full);
      el.textContent = full;
      el.style.removeProperty('font-size');

      var brand = el.closest('.rail-brand, .topbar-brand');
      var baseRem = DEFAULT_REM['rail-brand'];
      if (brand && brand.classList.contains('topbar-brand')) {
        baseRem = DEFAULT_REM['topbar-brand'];
      }
      var size = remPx(baseRem);
      el.style.fontSize = size + 'px';
      el.style.textOverflow = 'clip';

      while (overflows(el) && size > MIN_PX) {
        size -= 0.5;
        el.style.fontSize = size + 'px';
      }

      if (!overflows(el)) return;

      var words = full.split(' ');
      while (words.length > 1 && overflows(el)) {
        words.pop();
        el.textContent = words.join(' ');
      }
      // Single overlong word: clip without ellipsis (CSS text-overflow: clip).
    }

    function fitAll() {
      document.querySelectorAll('.brand-company[data-brand-full], .brand-company').forEach(fitOne);
    }

    fitAll();
    window.addEventListener('resize', function () {
      window.clearTimeout(fitAll._t);
      fitAll._t = window.setTimeout(fitAll, 80);
    });
    document.addEventListener('freesaas:rail-toggle', fitAll);
  })();

  // Home: mark unviewed likes as viewed (oper-style dismiss).
  document.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('.likes-mark-viewed') : null;
    if (!btn) return;
    var root = btn.closest('[data-likes-root]');
    if (!root || root.getAttribute('data-busy') === '1') return;
    ev.preventDefault();
    root.setAttribute('data-busy', '1');
    btn.disabled = true;
    var before = parseInt(root.getAttribute('data-before') || '0', 10) || (Math.floor(Date.now() / 1000) + 1);
    var status = root.querySelector('.widget-likes-status');
    fetch('/likes/mark-viewed', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ before: before }),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; });
    }).then(function (data) {
      var msg = (data && data.message) || (window.t ? window.t('core.widget.likes.marked') : '');
      if (status) {
        status.hidden = false;
        status.textContent = msg;
        status.classList.add('flash', 'flash-ok');
      }
      root.classList.add('is-done');
      window.setTimeout(function () {
        var article = root.closest('article.widget');
        if (article) {
          article.style.transition = 'opacity 0.45s ease, max-height 0.45s ease, margin 0.45s ease, padding 0.45s ease';
          article.style.opacity = '0';
          article.style.maxHeight = '0';
          article.style.overflow = 'hidden';
          article.style.marginTop = '0';
          article.style.marginBottom = '0';
          article.style.paddingTop = '0';
          article.style.paddingBottom = '0';
          window.setTimeout(function () {
            if (article.parentNode) article.parentNode.removeChild(article);
          }, 500);
        } else {
          root.style.display = 'none';
        }
      }, 2000);
    }).catch(function () {
      root.removeAttribute('data-busy');
      btn.disabled = false;
      if (status) {
        status.hidden = false;
        status.textContent = window.t ? window.t('core.widget.likes.mark_error') : 'Error';
      }
    });
  });
})();

// EntityDelete: pull [data-entity-delete] into the preceding edit form's action row
// (.page-actions — Save/Cancel left, Delete right). Own POST form.
(function () {
  function previousElement(el) {
    var n = el ? el.previousElementSibling : null;
    while (n && n.classList && (
      n.classList.contains('flash') || n.classList.contains('entity-delete-flash')
    )) {
      n = n.previousElementSibling;
    }
    return n;
  }

  function ensureFormId(form) {
    if (form.id) return form.id;
    var id = 'edit-form-' + Math.random().toString(36).slice(2, 10);
    form.id = id;
    return id;
  }

  function bindSubmitToForm(node, formId) {
    if (!node || node.nodeType !== 1) return;
    if (node.tagName === 'BUTTON' || node.tagName === 'INPUT') {
      var type = (node.getAttribute('type') || (node.tagName === 'BUTTON' ? 'submit' : '')).toLowerCase();
      if ((type === 'submit' || type === 'image') && !node.getAttribute('form')) {
        node.setAttribute('form', formId);
      }
    }
    var kids = node.children;
    if (!kids) return;
    for (var i = 0; i < kids.length; i++) {
      bindSubmitToForm(kids[i], formId);
    }
  }

  function findActionRow(editForm) {
    var list = editForm.querySelectorAll('.page-actions');
    return list.length ? list[list.length - 1] : null;
  }

  function placeEntityDelete(zone) {
    if (!zone || zone.getAttribute('data-entity-delete-placed') === '1') return;
    var editForm = previousElement(zone);
    if (!editForm || editForm.tagName !== 'FORM') return;
    var actions = findActionRow(editForm);
    if (!actions) return;
    var formId = ensureFormId(editForm);
    var bar = document.createElement('div');
    // Keep sticky/modifiers from the source row; ensure canonical page-actions.
    // Outside the form sticky selectors need .page-actions-sticky (or form+ sibling CSS).
    var cls = (actions.className || 'page-actions').trim();
    if (!/\bpage-actions\b/.test(cls)) {
      cls += ' page-actions';
    }
    if (!/\bpage-actions-sticky\b/.test(cls)) {
      cls += ' page-actions-sticky';
    }
    bar.className = cls.replace(/\s+/g, ' ').trim();
    while (actions.firstChild) {
      var child = actions.firstChild;
      bindSubmitToForm(child, formId);
      bar.appendChild(child);
    }
    // Capture reason before moving the button node (it is a sibling after the zone).
    var reason = zone.nextElementSibling;
    if (!(reason && reason.getAttribute && reason.getAttribute('data-entity-delete-reason') === '1')) {
      reason = null;
    }
    actions.parentNode.removeChild(actions);
    bar.appendChild(zone);
    zone.setAttribute('data-entity-delete-placed', '1');
    var parent = editForm.parentNode;
    if (!parent) return;
    // Order: edit form → actions bar (Save/Cancel + Delete) → optional block reason.
    if (reason) {
      parent.insertBefore(bar, reason);
    } else {
      parent.insertBefore(bar, editForm.nextSibling);
    }
  }

  function run() {
    document.querySelectorAll('[data-entity-delete="1"]').forEach(placeEntityDelete);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
})();

// Timed-task hour select: fill empty minutes (00) and default duration (10).
(function () {
  function bindTaskTimeDefaults(root) {
    var hour = root.querySelector('[data-task-time-hour]');
    var minute = root.querySelector('[data-task-time-minute]');
    var duration = root.querySelector('[data-task-time-duration]');
    var defaultDur = parseInt(root.getAttribute('data-default-duration') || '10', 10) || 10;
    if (!hour || hour.getAttribute('data-task-time-bound') === '1') return;
    hour.setAttribute('data-task-time-bound', '1');
    hour.addEventListener('change', function () {
      if (hour.value === '') return;
      if (minute && minute.value === '') {
        minute.value = '0';
      }
      if (duration && (duration.value === '' || duration.value === '0')) {
        if (duration.querySelector('option[value="' + defaultDur + '"]')) {
          duration.value = String(defaultDur);
        }
      }
    });
  }
  function run() {
    document.querySelectorAll('[data-task-time-fields]').forEach(bindTaskTimeDefaults);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
})();

// Money fields: type=text + inputmode=decimal so mobile keyboards can type ","
// (type=number often rejects locale commas). Replace "," → "." as the user types.
(function () {
  function normalizeMoneyValue(value) {
    return String(value || '').replace(/,/g, '.');
  }

  function isMoneyInput(el) {
    return !!(el && el.getAttribute && (
      el.getAttribute('data-money-input') !== null ||
      el.getAttribute('data-ledger-bank-normalize') !== null
    ));
  }

  document.addEventListener('input', function (e) {
    var el = e.target;
    if (!isMoneyInput(el)) return;
    var next = normalizeMoneyValue(el.value);
    if (next !== el.value) {
      var start = el.selectionStart;
      var end = el.selectionEnd;
      el.value = next;
      if (typeof start === 'number' && typeof end === 'number' && el.setSelectionRange) {
        try { el.setSelectionRange(start, end); } catch (err) {}
      }
    }
  });
})();
