(function () {
  var thread = document.querySelector('.messages-thread');
  var olderView = /[?&]older=1(?:&|$)/.test(window.location.search || '');
  if (thread && olderView) {
    var first = thread.firstElementChild;
    if (first) first.scrollIntoView({block: 'start'});
  } else if (thread && !/[?&]before_at=/.test(window.location.search || '')) {
    var last = thread.lastElementChild;
    if (last) last.scrollIntoView({block: 'end'});
  }
  var KEY = 'messages.search.once';

  function storeGet() {
    try { return sessionStorage.getItem(KEY) || ''; } catch (err) { return ''; }
  }
  function storeSet(value) {
    try {
      if (value) sessionStorage.setItem(KEY, value);
      else sessionStorage.removeItem(KEY);
    } catch (err) {}
  }
  function pathOf(url) {
    var path = url.pathname || '/';
    if (path !== '/' && path.charAt(path.length - 1) === '/') path = path.slice(0, -1);
    return path || '/';
  }
  function listParam(url, name) {
    var values = url.searchParams.getAll(name);
    if (!values.length) values = url.searchParams.getAll(name + '[]');
    return values.map(function (value) { return String(value || '').trim(); }).filter(Boolean).sort().join(',');
  }
  function searchKey(url) {
    var path = pathOf(url);
    var q = (url.searchParams.get('q') || '').trim();
    var find = url.searchParams.get('find') || '';
    var go = url.searchParams.get('go') || '';
    var contact = path.indexOf('/messages/contact/') === 0 ? path : '';
    if (go !== '1') return '';
    if (path === '/messages/find') return q ? path + '\n' + q + '\n' + listParam(url, 'queries') + '\n' + listParam(url, 'accounts') : '';
    if (!q && find !== '1') return '';
    if (path !== '/messages' && !contact) return '';
    return path + '\n' + q + '\n' + (find === '1' ? '1' : '') + '\n' + contact + '\n' + listParam(url, 'queries') + '\n' + listParam(url, 'accounts');
  }
  function cleanSearchUrl(url) {
    var next = new URL(url.href);
    next.searchParams.delete('q');
    next.searchParams.delete('find');
    next.searchParams.delete('go');
    next.searchParams.delete('queries');
    next.searchParams.delete('queries[]');
    next.searchParams.delete('accounts');
    next.searchParams.delete('accounts[]');
    if (!(next.searchParams.get('kind') || '').trim()) next.searchParams.delete('kind');
    if ((next.searchParams.get('account_id') || '0') === '0') next.searchParams.delete('account_id');
    var query = next.searchParams.toString();
    return next.pathname + (query ? '?' + query : '') + next.hash;
  }
  function keepsSearch(url) {
    var path = pathOf(url);
    if (path === pathOf(new URL(window.location.href))) return true;
    if (path.indexOf('/messages/chat/') === 0) return true;
    if (path.indexOf('/messages/contact/') === 0) return true;
    return false;
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.classList || (!form.classList.contains('messages-filters') && !form.classList.contains('messages-plan'))) return;
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
    var action = form.getAttribute('action') || window.location.pathname;
    var url;
    try { url = new URL(action, window.location.href); } catch (err) { return; }
    var data = new FormData(form);
    var seen = {};
    data.forEach(function (value, name) {
      if (typeof value !== 'string') return;
      if (!seen[name]) {
        url.searchParams.delete(name);
        seen[name] = true;
      }
      url.searchParams.append(name, value);
    });
    var key = searchKey(url);
    if (key) storeSet(key);
  }, true);

  document.addEventListener('click', function (event) {
    if (event.defaultPrevented || event.button !== 0) return;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var a = event.target.closest ? event.target.closest('a[href]') : null;
    if (!a || a.hasAttribute('download')) return;
    var url;
    try { url = new URL(a.getAttribute('href'), window.location.href); } catch (err) { return; }
    if (url.origin !== window.location.origin) return;
    var nextKey = searchKey(url);
    var ret = new URLSearchParams(window.location.search).get('ret') || '';
    var returning = false;
    if (ret && ret.charAt(0) === '/') {
      try {
        var retUrl = new URL(ret, window.location.origin);
        returning = pathOf(url) === pathOf(retUrl) && (url.searchParams.get('q') || '') === (retUrl.searchParams.get('q') || '')
          && (url.searchParams.get('find') || '') === (retUrl.searchParams.get('find') || '')
          && (url.searchParams.get('go') || '') === (retUrl.searchParams.get('go') || '');
      } catch (err) {
        returning = false;
      }
    }
    if (nextKey && !returning) {
      storeSet(nextKey);
      return;
    }
    if (searchKey(new URL(window.location.href)) && !keepsSearch(url)) storeSet('');
  }, true);

  var here = new URL(window.location.href);
  var currentKey = searchKey(here);
  if (!currentKey) return;
  var nav = window.performance && performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
  var navType = nav && nav.type ? nav.type : 'navigate';
  var once = storeGet();
  var fresh = navType === 'reload' || once === currentKey || !document.referrer;
  if (fresh) {
    storeSet(currentKey);
    return;
  }
  storeSet('');
  window.MESSAGES_SEARCH_SKIP = true;
  window.location.replace(cleanSearchUrl(here));
})();

(function () {
  var spec = window.MESSAGES_PHOTOS || null;
  var overlay = document.getElementById('messages-photos-overlay');
  var status = document.getElementById('messages-photos-status');
  if (!spec || !spec.chat_id || !overlay) return;
  function start() {
    if (!window.LongJobPanel) {
      window.setTimeout(start, 40);
      return;
    }
    var panel = window.LongJobPanel.mount({
      root: overlay,
      startUrl: '/messages/longjob',
      tickUrl: '/messages/longjob',
      cancelUrl: '/messages/longjob',
      dualBars: false,
      showBytes: false,
      reloadOnOk: false,
      csrf: window.MESSAGES_CSRF || '',
      title: '',
      i18n: window.MESSAGES_I18N || {},
      onFinish: function (jobStatus, message) {
        if (jobStatus === 'done') {
          window.location.reload();
          return;
        }
        if (status) status.textContent = message || spec.failed || '';
      }
    });
    if (!panel) return;
    var fd = new FormData();
    fd.set('job', 'photos');
    fd.set('chat_id', String(spec.chat_id));
    panel.runFormData(fd, {});
  }
  start();
})();

(function () {
  var form = document.querySelector('form.messages-older[data-history-job]');
  var overlay = document.getElementById('messages-history-overlay');
  if (form && overlay) {
    form.addEventListener('submit', function (event) {
      if (!window.LongJobPanel) return;
      event.preventDefault();
      var panel = window.LongJobPanel.mount({
        root: overlay,
        startUrl: '/messages/longjob',
        tickUrl: '/messages/longjob',
        cancelUrl: '/messages/longjob',
        dualBars: false,
        showBytes: false,
        reloadOnOk: true,
        csrf: window.MESSAGES_CSRF || '',
        title: window.MESSAGES_HISTORY_TITLE || '',
        i18n: window.MESSAGES_I18N || {},
        onOk: function (job) {
          var added = job && job.result ? parseInt(job.result.added, 10) || 0 : 0;
          var url = new URL(window.location.href);
          if (added > 0) url.searchParams.set('older', '1');
          else url.searchParams.delete('older');
          window.location.href = url.pathname + url.search;
        }
      });
      if (!panel) return;
      var fd = new FormData(form);
      panel.runFormData(fd, {});
    });
  }
})();

(function () {
  var app = document.querySelector('[data-messages-search]');
  var overlay = document.getElementById('messages-search-overlay');
  var spec = window.MESSAGES_SEARCH || {};
  if (!app || !overlay || !window.LongJobPanel || !spec.run || (!spec.q && !spec.contact_id)) return;
  if (window.MESSAGES_SEARCH_SKIP) return;

  var foundBox = document.getElementById('messages-found');
  var emptyEl = document.getElementById('messages-search-empty');
  var hasRows = app.getAttribute('data-has-rows') === '1';
  var searchJobId = '';
  var connectOverlay = document.getElementById('messages-connect-overlay');

  function csrfToken() {
    return window.MESSAGES_CSRF || '';
  }

  function bindConnect() {
    var form = foundBox ? foundBox.querySelector('[data-messages-connect]') : null;
    if (!form || !connectOverlay || !window.LongJobPanel) return;
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var items = [];
      form.querySelectorAll('[data-connect-pick]:checked').forEach(function (box) {
        var person = box.getAttribute('data-person') || '';
        var select = form.querySelector('[data-contact-for="' + person + '"]');
        items.push({
          account_id: parseInt(box.getAttribute('data-account-id') || '0', 10) || 0,
          peer_ext: box.getAttribute('data-peer-ext') || '',
          chat_ext: box.getAttribute('data-chat-ext') || '',
          kind: box.getAttribute('data-kind') || 'direct',
          name: box.getAttribute('data-name') || '',
          phone: box.getAttribute('data-phone') || '',
          contact_id: select ? (parseInt(select.value, 10) || 0) : 0
        });
      });
      if (!items.length) {
        window.alert(spec.connect_empty || '');
        return;
      }
      var panel = window.LongJobPanel.mount({
        root: connectOverlay,
        startUrl: '/messages/longjob',
        tickUrl: '/messages/longjob',
        cancelUrl: '/messages/longjob',
        dualBars: false,
        showBytes: false,
        reloadOnOk: false,
        csrf: csrfToken(),
        title: spec.connect_title || '',
        i18n: window.MESSAGES_I18N || {},
        onDone: function () {
          showFound({ id: searchJobId }).catch(function () {});
        }
      });
      if (!panel) return;
      var fd = new FormData();
      fd.set('job', 'connect');
      fd.set('q', spec.q || '');
      fd.set('items', JSON.stringify(items));
      panel.runFormData(fd, {});
    });
  }

  function showFound(job) {
    var fd = new FormData();
    fd.set('action', 'job_found');
    fd.set('job_id', job && job.id ? job.id : searchJobId);
    fd.set('format', 'json');
    if (csrfToken()) fd.set('csrf', csrfToken());
    return fetch('/messages/longjob', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (r) {
      return r.json();
    }).then(function (res) {
      if (!res || res.ok === false) {
        throw new Error((res && (res.error || res.message)) || 'Search failed');
      }
      if (job && job.id) searchJobId = job.id;
      if (foundBox) foundBox.innerHTML = res.html || '';
      bindConnect();
      var count = parseInt(res.count, 10) || 0;
      if (emptyEl) emptyEl.hidden = hasRows || count > 0;
    });
  }

  var panel = window.LongJobPanel.mount({
    root: overlay,
    startUrl: '/messages/longjob',
    tickUrl: '/messages/longjob',
    cancelUrl: '/messages/longjob',
    dualBars: false,
    showBytes: false,
    reloadOnOk: false,
    csrf: csrfToken(),
    title: spec.title || '',
    i18n: window.MESSAGES_I18N || {},
    onDone: function (job) {
      showFound(job).catch(function () {
        if (emptyEl && !hasRows) emptyEl.hidden = false;
      });
    }
  });
  if (!panel) return;
  var fd = new FormData();
  fd.set('job', 'find');
  fd.set('q', spec.q || '');
  fd.set('queries', JSON.stringify(spec.queries || []));
  fd.set('account_id', String(spec.account_id || 0));
  fd.set('account_ids', JSON.stringify(spec.account_ids || []));
  fd.set('contact_id', String(spec.contact_id || 0));
  fd.set('scoped', '1');
  panel.runFormData(fd, {});
})();
