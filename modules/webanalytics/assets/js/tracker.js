(function () {
  var s = document.currentScript;
  var key = s && s.getAttribute('data-key');
  var endpoint = s && s.getAttribute('data-endpoint');
  if (!key || !endpoint) {
    return;
  }
  var q = [];
  var lastPath = '';

  function utm() {
    var p = new URLSearchParams(location.search || '');
    return {
      us: p.get('utm_source') || '',
      um: p.get('utm_medium') || '',
      uc: p.get('utm_campaign') || '',
      uo: p.get('utm_content') || '',
      ut: p.get('utm_term') || ''
    };
  }

  function push(ev) {
    q.push(ev);
    if (q.length >= 8) {
      flush();
    }
  }

  function page() {
    var path = location.pathname || '/';
    if (path === lastPath) {
      return;
    }
    lastPath = path;
    var ev = {
      t: 'page',
      p: path,
      q: location.search || '',
      r: document.referrer || ''
    };
    var u = utm();
    ev.us = u.us;
    ev.um = u.um;
    ev.uc = u.uc;
    ev.uo = u.uo;
    ev.ut = u.ut;
    push(ev);
  }

  function flush() {
    if (!q.length) {
      return;
    }
    var body = JSON.stringify({ k: key, e: q.splice(0, q.length) });
    try {
      if (navigator.sendBeacon) {
        var blob = new Blob([body], { type: 'text/plain' });
        if (navigator.sendBeacon(endpoint, blob)) {
          return;
        }
      }
    } catch (e) {}
    try {
      fetch(endpoint, {
        method: 'POST',
        body: body,
        headers: { 'Content-Type': 'text/plain' },
        keepalive: true,
        credentials: 'omit',
        mode: 'cors'
      });
    } catch (e2) {}
  }

  window.webanalytics = {
    event: function (name) {
      if (!name) {
        return;
      }
      push({ t: 'event', n: String(name), p: location.pathname || '/' });
      flush();
    }
  };

  document.addEventListener('click', function (ev) {
    var node = ev.target;
    if (!node || !node.closest) {
      return;
    }
    var link = node.closest('[data-wa-goal]');
    if (!link) {
      return;
    }
    var name = link.getAttribute('data-wa-goal');
    if (name) {
      window.webanalytics.event(name);
    }
  }, true);

  var wrap = function (fn) {
    return function () {
      var ret = fn.apply(this, arguments);
      page();
      return ret;
    };
  };
  if (window.history && history.pushState) {
    history.pushState = wrap(history.pushState.bind(history));
    history.replaceState = wrap(history.replaceState.bind(history));
    window.addEventListener('popstate', page);
  }

  page();
  flush();
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') {
      flush();
    }
  });
  window.addEventListener('pagehide', flush);
})();
