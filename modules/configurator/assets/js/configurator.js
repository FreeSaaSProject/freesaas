/* FreeSaaS needs configurator widget. No build step; one file for site, client link and manager. */
(function () {
  'use strict';
  if (window.__cfgrLoaded) { return; }
  window.__cfgrLoaded = true;

  var DRAFT_KEY = 'cfgr.draft.v1';
  var RANK = { now: 1, next: 2, later: 3 };
  var QUEUE_OF = { 1: 'now', 2: 'next', 3: 'later' };
  var STEPS = ['industry', 'features', 'options', 'integrations', 'result'];

  function h(tag, attrs, children) {
    var el = document.createElement(tag);
    var k;
    for (k in (attrs || {})) {
      if (!Object.prototype.hasOwnProperty.call(attrs, k) || attrs[k] === null || attrs[k] === undefined || attrs[k] === false) { continue; }
      if (k === 'class') { el.className = attrs[k]; }
      else if (k === 'text') { el.textContent = attrs[k]; }
      else if (k.slice(0, 2) === 'on') { el.addEventListener(k.slice(2), attrs[k]); }
      else { el.setAttribute(k, attrs[k] === true ? '' : attrs[k]); }
    }
    (children || []).forEach(function (c) {
      if (c === null || c === undefined || c === false) { return; }
      el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
    });
    return el;
  }

  function findMount() {
    var slot = document.querySelector('.cfgr-slot');
    if (slot) { return slot; }
    var a = document.querySelector('a[href="#configurator"]');
    if (!a) { return null; }
    var host = a.parentNode && a.parentNode.tagName === 'P' && a.parentNode.children.length === 1 ? a.parentNode : a;
    var div = document.createElement('div');
    div.className = 'cfgr-slot';
    host.parentNode.replaceChild(div, host);
    return div;
  }

  function readConfig(mount) {
    var src = mount.getAttribute('data-catalog') ? mount : document.getElementById('cfgr-script');
    if (!src) { return null; }
    return {
      mode: src.getAttribute('data-mode') || 'site',
      catalog: src.getAttribute('data-catalog') || '',
      save: src.getAttribute('data-save') || '',
      err: src.getAttribute('data-err') || ''
    };
  }

  function Widget(mount, cfg) {
    this.mount = mount;
    this.cfg = cfg;
    this.data = null;
    this.byId = {};
    this.state = { industry: '', items: {}, other: '', step: 'industry', touched: false };
    this.form = { name: '', phone: '', email: '', comment: '', consent: false, marketing: false, website: '' };
    this.busy = false;
    this.error = '';
    this.done = '';
    this.from = '';
    this.dropped = 0;
  }

  Widget.prototype.t = function (key, vars) {
    var s = (this.data && this.data.i18n && this.data.i18n[key]) || key;
    for (var k in (vars || {})) {
      if (Object.prototype.hasOwnProperty.call(vars, k)) { s = s.split('{' + k + '}').join(String(vars[k])); }
    }
    return s;
  };

  Widget.prototype.load = function () {
    var self = this;
    fetch(this.cfg.catalog, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok || !data.items) { throw new Error('bad'); }
        self.data = data;
        data.items.forEach(function (it) { self.byId[it.id] = it; });
        var ready = Promise.resolve(false);
        if (data.state) {
          self.state.industry = data.state.industry || '';
          self.state.items = self.clean(data.state.items || {});
          self.state.other = data.state.other || '';
          self.state.touched = true;
          if (Object.keys(self.state.items).length) { self.state.step = 'features'; }
        } else if (self.cfg.mode === 'site') {
          ready = self.scopeFromHash().then(function (applied) {
            if (!applied) {
              self.restoreDraft();
              self.industryFromUrl();
            }
            return applied;
          });
        }
        return ready.then(function () {
          self.render();
          self.watchHash();
        });
      })
      .catch(function () {
        self.mount.textContent = '';
        self.mount.appendChild(h('p', { class: 'cfgr-error', text: self.cfg.err }));
      });
  };

  /* Same page already open: a handoff link that only changes the fragment still applies. */
  Widget.prototype.watchHash = function () {
    var self = this;
    if (this.cfg.mode !== 'site' || this.hashWatched) { return; }
    this.hashWatched = true;
    window.addEventListener('hashchange', function () {
      self.scopeFromHash().then(function (applied) {
        if (applied) { self.render(); }
      });
    });
  };

  Widget.prototype.clean = function (items) {
    var out = {};
    for (var id in items) {
      if (Object.prototype.hasOwnProperty.call(items, id) && this.byId[id] && (RANK[items[id]] || items[id] === 'no')) { out[id] = items[id]; }
    }
    return out;
  };

  Widget.prototype.restoreDraft = function () {
    try {
      var raw = window.localStorage.getItem(DRAFT_KEY);
      var d = raw ? JSON.parse(raw) : null;
      if (!d || typeof d !== 'object') { return; }
      this.state.industry = typeof d.industry === 'string' ? d.industry : '';
      this.state.items = this.clean(d.items || {});
      this.state.other = typeof d.other === 'string' ? d.other : '';
      this.state.touched = !!d.touched;
      if (STEPS.indexOf(d.step) >= 0) { this.state.step = d.step; }
    } catch (e) { /* private mode: no draft */ }
  };

  function b64url(bytes) {
    var s = '';
    for (var i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
  }

  function unb64url(text) {
    var s = String(text || '').replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) { s += '='; }
    var bin = atob(s);
    var out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) { out[i] = bin.charCodeAt(i); }
    return out;
  }

  function packScope(scope) {
    var json = JSON.stringify(scope);
    var bytes = new TextEncoder().encode(json);
    if (typeof CompressionStream !== 'function') {
      return Promise.resolve('j' + b64url(bytes));
    }
    var stream = new Blob([bytes]).stream().pipeThrough(new CompressionStream('deflate-raw'));
    return new Response(stream).arrayBuffer().then(function (buf) {
      var packed = new Uint8Array(buf);
      return packed.length < bytes.length ? 'z' + b64url(packed) : 'j' + b64url(bytes);
    });
  }

  function unpackScope(token) {
    token = String(token || '');
    if (!token || token.length > 16000) { return Promise.resolve(null); }
    var kind = token.charAt(0);
    var bytes;
    try { bytes = unb64url(token.slice(1)); } catch (e) { return Promise.resolve(null); }
    var jsonBytes;
    if (kind === 'j') {
      jsonBytes = Promise.resolve(bytes);
    } else if (kind === 'z' && typeof DecompressionStream === 'function') {
      var stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
      jsonBytes = new Response(stream).arrayBuffer().then(function (buf) { return new Uint8Array(buf); });
    } else {
      return Promise.resolve(null);
    }
    return jsonBytes.then(function (raw) {
      try { return JSON.parse(new TextDecoder().decode(raw)); } catch (e) { return null; }
    }).catch(function () { return null; });
  }

  /* A handoff link carries the scope in the fragment. It wins over a local draft. */
  Widget.prototype.scopeFromHash = function () {
    var self = this;
    var hash = window.location.hash || '';
    if (hash.indexOf('#scope=') !== 0) { return Promise.resolve(false); }
    return unpackScope(hash.slice(7)).then(function (data) {
      if (!data || typeof data !== 'object') { return false; }
      var incoming = data.items && typeof data.items === 'object' ? data.items : {};
      var dropped = 0;
      Object.keys(incoming).forEach(function (id) { if (!self.byId[id]) { dropped++; } });
      var industry = typeof data.industry === 'string' ? data.industry : '';
      self.state.industry = self.data.industries.some(function (i) { return i.id === industry; }) ? industry : '';
      self.state.items = self.clean(incoming);
      self.state.other = typeof data.other === 'string' ? data.other.slice(0, 2000) : '';
      self.state.touched = true;
      self.state.step = 'result';
      self.from = typeof data.from === 'string' ? data.from : '';
      self.dropped = dropped;
      self.saveDraft();
      if (window.history && window.history.replaceState) {
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
      }
      return true;
    });
  };

  /* ?industry=clinic opens the preset of that industry; a draft with picks is kept as it is. */
  Widget.prototype.industryFromUrl = function () {
    var id = new URLSearchParams(window.location.search).get('industry') || '';
    var known = this.data.industries.some(function (i) { return i.id === id; });
    if (!known || Object.keys(this.state.items).length) { return; }
    this.pickIndustry(id);
  };

  Widget.prototype.saveDraft = function () {
    if (this.cfg.mode !== 'site') { return; }
    try {
      window.localStorage.setItem(DRAFT_KEY, JSON.stringify({
        industry: this.state.industry, items: this.state.items, other: this.state.other,
        step: this.state.step, touched: this.state.touched
      }));
    } catch (e) { /* ignore */ }
  };

  /* Mirror of ConfiguratorEngine::resolve for what a customer sees. */
  Widget.prototype.resolve = function () {
    var self = this, rank = {}, by = {}, chosen = {}, pending = {};
    function apply(id, queue) {
      var r = RANK[queue];
      rank[id] = Math.min(rank[id] || 9, r);
      (self.byId[id].needs || []).forEach(function (dep) {
        if (!rank[dep] || rank[dep] > r) { rank[dep] = r; }
        (by[dep] = by[dep] || []).push(id);
      });
    }
    Object.keys(this.state.items).forEach(function (id) {
      var q = self.state.items[id];
      if (q === 'no') { return; }
      if (self.byId[id].role === 'option') { pending[id] = q; } else { chosen[id] = q; apply(id, q); }
    });
    var moved = true;
    while (moved) {
      moved = false;
      Object.keys(pending).forEach(function (id) {
        if (rank[self.byId[id].of]) { chosen[id] = pending[id]; apply(id, pending[id]); delete pending[id]; moved = true; }
      });
    }
    return { rank: rank, by: by, chosen: chosen };
  };

  Widget.prototype.shown = function (it) {
    return !it.only || !it.only.length || !this.state.industry || it.only.indexOf(this.state.industry) >= 0;
  };

  Widget.prototype.optionParents = function (res) {
    var self = this, out = [];
    this.data.items.forEach(function (p) {
      if (!res.rank[p.id]) { return; }
      var opts = self.data.items.filter(function (o) {
        return o.role === 'option' && o.of === p.id && (self.shown(o) || self.state.items[o.id]);
      });
      if (opts.length) { out.push({ parent: p, options: opts }); }
    });
    return out;
  };

  Widget.prototype.integrationGroups = function (res) {
    var self = this, out = [];
    this.data.groups.forEach(function (g) {
      var list = self.data.items.filter(function (it) {
        if (it.role !== 'integration' || it.group !== g.id) { return false; }
        if (self.state.items[it.id] || res.rank[it.id]) { return true; }
        if (!self.shown(it)) { return false; }
        return (it.needs || []).every(function (d) { return self.byId[d].role !== 'feature' || !!res.rank[d]; });
      });
      if (list.length) { out.push({ group: g, items: list }); }
    });
    return out;
  };

  Widget.prototype.setQueue = function (id, queue) {
    if (this.state.items[id] === queue) { delete this.state.items[id]; } else { this.state.items[id] = queue; }
    this.state.touched = true;
    this.changed();
  };

  Widget.prototype.pickIndustry = function (id) {
    var self = this, preset = {};
    var hasPicks = Object.keys(this.state.items).length > 0;
    var replace = !hasPicks || !this.state.touched || window.confirm(this.t('reset_confirm'));
    if (replace) {
      this.state.industry = id;
      if (id) {
        this.data.items.forEach(function (it) {
          var q = it.preset && it.preset[id];
          if (it.role === 'feature' && (q === 1 || q === 2)) { preset[it.id] = QUEUE_OF[q]; }
        });
        this.state.items = preset;
        var res = this.resolve();
        this.data.items.forEach(function (it) {
          if (it.role !== 'feature' || preset[it.id] || res.rank[it.id] || !self.shown(it)) { return; }
          preset[it.id] = 'no';
        });
      }
      this.state.items = preset;
      this.state.touched = false;
    } else {
      this.state.industry = id;
    }
    this.state.step = 'features';
    this.changed();
  };

  Widget.prototype.go = function (step) {
    this.state.step = step;
    this.error = '';
    this.changed();
    var top = this.mount.getBoundingClientRect().top;
    if (top < 0) { window.scrollBy(0, top - 12); }
  };

  Widget.prototype.changed = function () {
    this.saveDraft();
    this.render();
  };

  Widget.prototype.queueButtons = function (id, res) {
    var self = this, cur = this.state.items[id] || '';
    return h('div', { class: 'cfgr-queues', role: 'group' }, this.data.queues.map(function (q) {
      return h('button', {
        type: 'button',
        class: 'cfgr-queue cfgr-q-' + q.id + (cur === q.id ? ' is-on' : ''),
        title: q.label,
        'aria-pressed': cur === q.id ? 'true' : 'false',
        onclick: function (ev) { ev.stopPropagation(); self.setQueue(id, q.id); },
        text: q.short
      });
    }));
  };

  Widget.prototype.card = function (it, res) {
    var self = this, own = this.state.items[it.id] || '', rank = res.rank[it.id];
    var auto = !!rank && !res.chosen[it.id];
    var cls = 'cfgr-card';
    if (own && own !== 'no' && res.chosen[it.id]) { cls += ' is-on cfgr-q-' + QUEUE_OF[rank]; }
    else if (auto) { cls += ' is-auto cfgr-q-' + QUEUE_OF[rank]; }
    else if (own === 'no') { cls += ' is-no'; }
    var note = null;
    if (auto || (rank && own && RANK[own] && RANK[own] > rank)) {
      var names = (res.by[it.id] || []).map(function (d) { return self.byId[d].title; })
        .filter(function (v, i, a) { return a.indexOf(v) === i; }).slice(0, 3).join(', ');
      note = h('div', { class: 'cfgr-note', text: this.t('included_by', { names: names }) });
    }
    var icon = it.icon || {};
    var mark = icon.url
      ? h('img', { class: 'cfgr-card-icon', src: icon.url, alt: '', width: '32', height: '32' })
      : h('span', { class: 'cfgr-card-icon cfgr-card-icon-fallback', text: icon.fallback || (it.title || '?').slice(0, 1) });
    return h('div', {
      class: cls,
      onclick: function () {
        // An option follows the stage of its tile unless the customer says otherwise.
        var start = it.role === 'option' && res.rank[it.of] ? QUEUE_OF[res.rank[it.of]] : 'now';
        self.setQueue(it.id, own && own !== 'no' ? own : start);
      }
    }, [
      mark,
      h('div', { class: 'cfgr-card-title', text: it.title }),
      it.pitch ? h('div', { class: 'cfgr-card-pitch', text: it.pitch }) : null,
      it.maturity !== 'release' && this.cfg.mode === 'manager' ? h('span', { class: 'cfgr-maturity', text: it.maturity }) : null,
      note,
      this.queueButtons(it.id, res)
    ]);
  };

  Widget.prototype.stepIndustry = function () {
    var self = this;
    var cards = this.data.industries.map(function (ind) {
      return h('button', {
        type: 'button', class: 'cfgr-industry' + (self.state.industry === ind.id ? ' is-on' : ''),
        onclick: function () { self.pickIndustry(ind.id); }, text: ind.label
      });
    });
    cards.push(h('button', {
      type: 'button', class: 'cfgr-industry cfgr-industry-free',
      onclick: function () { self.pickIndustry(''); }, text: this.t('industry_free')
    }));
    return [h('p', { class: 'cfgr-lede', text: this.t('industry_lede') }), h('div', { class: 'cfgr-industries' }, cards)];
  };

  Widget.prototype.stepFeatures = function (res) {
    var self = this, out = [h('p', { class: 'cfgr-lede', text: this.t('features_lede') })];
    this.data.areas.forEach(function (area) {
      var list = self.data.items.filter(function (it) {
        return it.role === 'feature' && it.area === area.id && (self.shown(it) || self.state.items[it.id] || res.rank[it.id]);
      });
      if (!list.length) { return; }
      out.push(h('h3', { class: 'cfgr-area', text: area.label }));
      out.push(h('div', { class: 'cfgr-grid' }, list.map(function (it) { return self.card(it, res); })));
    });
    return out;
  };

  Widget.prototype.stepOptions = function (res) {
    var self = this, blocks = this.optionParents(res);
    if (!blocks.length) { return [h('p', { class: 'cfgr-lede', text: this.t('options_empty') })]; }
    var out = [h('p', { class: 'cfgr-lede', text: this.t('options_lede') })];
    blocks.forEach(function (b) {
      out.push(h('h3', { class: 'cfgr-area', text: self.t('for_parent', { name: b.parent.title }) }));
      out.push(h('div', { class: 'cfgr-grid' }, b.options.map(function (it) { return self.card(it, res); })));
    });
    return out;
  };

  Widget.prototype.stepIntegrations = function (res) {
    var self = this, groups = this.integrationGroups(res);
    if (!groups.length) { return [h('p', { class: 'cfgr-lede', text: this.t('integrations_empty') })]; }
    var out = [h('p', { class: 'cfgr-lede', text: this.t('integrations_lede') })];
    groups.forEach(function (g) {
      out.push(h('h3', { class: 'cfgr-area', text: g.group.label }));
      out.push(h('div', { class: 'cfgr-grid' }, g.items.map(function (it) { return self.card(it, res); })));
    });
    return out;
  };

  Widget.prototype.matrix = function (res) {
    var self = this, rows = [];
    this.data.queues.forEach(function (q) {
      // The customer summary shows what will be built. Declined tiles stay gray on the earlier steps.
      if (q.id === 'no' && self.cfg.mode !== 'manager') { return; }
      var list = self.data.items.filter(function (it) {
        return q.id === 'no' ? (self.state.items[it.id] === 'no' && !res.rank[it.id]) : QUEUE_OF[res.rank[it.id]] === q.id;
      });
      if (!list.length) { return; }
      rows.push(h('div', { class: 'cfgr-matrix-row cfgr-q-' + q.id }, [
        h('div', { class: 'cfgr-matrix-head' }, [q.label + ' ', h('span', { class: 'cfgr-muted', text: String(list.length) })]),
        h('div', { class: 'cfgr-matrix-items' }, list.map(function (it) {
          var auto = !res.chosen[it.id] && q.id !== 'no';
          return h('span', { class: 'cfgr-pill' + (auto ? ' is-auto' : ''), title: auto ? self.t('auto') : null, text: it.title });
        }))
      ]));
    });
    return rows.length ? h('div', { class: 'cfgr-matrix' }, rows) : h('p', { class: 'cfgr-lede', text: this.t('result_empty') });
  };

  Widget.prototype.field = function (key, type, label, required) {
    var self = this;
    var input = h(type === 'textarea' ? 'textarea' : 'input', {
      type: type === 'textarea' ? null : type, name: 'cfgr_' + key, rows: type === 'textarea' ? '3' : null,
      required: required || null, autocomplete: key === 'phone' ? 'tel' : (key === 'email' ? 'email' : (key === 'name' ? 'name' : 'off')),
      oninput: function (ev) { self.form[key] = ev.target.value; }
    });
    input.value = this.form[key];
    return h('label', { class: 'cfgr-field' }, [h('span', { text: label }), input]);
  };

  /* Checkbox with the text of the site and a link to the full wording; never pre-checked. */
  Widget.prototype.consent = function (key, text, link, url) {
    var self = this;
    var box = h('input', { type: 'checkbox', name: 'cfgr-' + key, onchange: function (ev) { self.form[key] = ev.target.checked; } });
    box.checked = this.form[key];
    return h('label', { class: 'cfgr-consent' }, [box, h('span', {}, [
      text + ' ',
      url && link ? h('a', { href: url, target: '_blank', rel: 'noopener', text: link }) : null
    ])]);
  };

  Widget.prototype.stepResult = function (res) {
    var self = this, mode = this.cfg.mode;
    var other = h('textarea', {
      rows: '3', placeholder: this.t('other_hint'),
      oninput: function (ev) { self.state.other = ev.target.value; self.state.touched = true; self.saveDraft(); }
    });
    other.value = this.state.other;
    var out = [
      h('p', { class: 'cfgr-lede', text: this.t('result_lede') }),
      this.matrix(res),
      h('label', { class: 'cfgr-field' }, [h('span', { text: this.t('other_label') }), other])
    ];
    if (this.dropped > 0) { out.push(h('p', { class: 'cfgr-muted', text: this.t('handoff_dropped', { n: this.dropped }) })); }
    if (this.done) { out.push(h('div', { class: 'cfgr-ok', text: this.done })); }
    if (this.error) { out.push(h('div', { class: 'cfgr-error', text: this.error })); }
    if (mode !== 'site') {
      out.push(h('div', { class: 'cfgr-actions' }, [h('button', {
        type: 'button', class: 'cfgr-btn cfgr-btn-primary btn-primary', disabled: this.busy || null,
        onclick: function () { self.submit(); }, text: this.t('save')
      })]));
      return out;
    }
    if (this.data.handoff) {
      out.push(h('p', { class: 'cfgr-lede', text: this.t('handoff_lede') }));
      out.push(h('div', { class: 'cfgr-actions' }, [h('button', {
        type: 'button', class: 'cfgr-btn cfgr-btn-primary btn-primary', disabled: this.busy || null,
        onclick: function () { self.handOff(); }, text: this.t('handoff')
      })]));
      return out;
    }
    if (!this.data.can_request) {
      out.push(h('p', { class: 'cfgr-muted', text: this.t('no_request') }));
      return out;
    }
    var opt = this.data.form || {};
    var hp = h('input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off', oninput: function (ev) { self.form.website = ev.target.value; } });
    out.push(h('form', { class: 'cfgr-form', onsubmit: function (ev) { ev.preventDefault(); self.submit(); } }, [
      h('div', { class: 'cfgr-form-row' }, [
        this.field('name', 'text', this.t('name')),
        this.field('phone', 'tel', this.t('phone')),
        this.field('email', 'email', this.t('email'))
      ]),
      this.field('comment', 'textarea', this.t('comment')),
      h('div', { class: 'cfgr-hp', 'aria-hidden': 'true' }, [hp]),
      this.consent('consent', opt.consent_text, opt.consent_link, opt.consent_url),
      opt.marketing ? this.consent('marketing', opt.marketing.text + ' (' + this.t('optional') + ')', opt.marketing.link, opt.marketing.url) : null,
      h('div', { class: 'cfgr-actions' }, [h('button', {
        type: 'submit', class: 'cfgr-btn cfgr-btn-primary btn-primary', disabled: this.busy || null, text: this.t('send')
      })])
    ]));
    return out;
  };

  Widget.prototype.submit = function () {
    var self = this, mode = this.cfg.mode;
    if (this.busy) { return; }
    this.error = '';
    this.done = '';
    var body = { csrf: this.data.csrf, industry: this.state.industry, items: this.state.items, other: this.state.other };
    if (mode === 'site') {
      if (!this.form.phone.trim() && !this.form.email.trim()) { this.error = this.t('err_contact'); this.render(); return; }
      if (!this.form.consent) { this.error = this.t('err_consent'); this.render(); return; }
      body.name = this.form.name; body.phone = this.form.phone; body.email = this.form.email;
      body.comment = this.form.comment; body.consent = '1';
      if (this.form.marketing) { body.consent_marketing = '1'; }
      body.website = this.form.website;
      body.utm = this.utm();
      if (this.from) { body.from = this.from; }
    } else if (mode === 'manager') {
      body.action = 'save';
    }
    this.busy = true;
    this.render();
    fetch(this.cfg.save, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.data.csrf },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; });
    }).then(function (res) {
      self.busy = false;
      if (!res || !res.ok) {
        self.error = (res && typeof res.error === 'string' && res.error) || self.t('err_send');
        self.render();
        return;
      }
      if (mode === 'manager') { window.location.reload(); return; }
      if (mode === 'site') {
        try { window.localStorage.removeItem(DRAFT_KEY); } catch (e) { /* ignore */ }
        self.sent = true;
      } else {
        self.done = self.t('saved');
      }
      self.render();
    }).catch(function () {
      self.busy = false;
      self.error = self.t('err_send');
      self.render();
    });
  };

  Widget.prototype.handOff = function () {
    var self = this;
    var base = String(this.data.handoff || '').split('#')[0];
    if (!base || this.busy) { return; }
    this.busy = true;
    this.error = '';
    this.render();
    packScope({
      v: 1,
      industry: this.state.industry,
      items: this.state.items,
      other: this.state.other,
      from: window.location.host
    }).then(function (token) {
      window.location.href = base + '#scope=' + token;
    }).catch(function () {
      self.busy = false;
      self.error = self.t('err_send');
      self.render();
    });
  };

  Widget.prototype.utm = function () {
    var out = {}, q = new URLSearchParams(window.location.search);
    ['source', 'medium', 'campaign', 'term', 'content'].forEach(function (k) {
      var v = q.get('utm_' + k);
      if (v) { out[k] = v.slice(0, 128); }
    });
    return out;
  };

  Widget.prototype.render = function () {
    var self = this, step = this.state.step, res = this.resolve();
    var root = h('div', { class: 'cfgr cfgr-mode-' + this.cfg.mode });
    if (this.sent) {
      var after = this.data.form && this.data.form.after_send;
      root.appendChild(h('div', { class: 'cfgr-sent' }, [
        h('h3', { text: this.t('sent_title') }), h('p', { text: this.t('sent_text') }),
        after ? h('div', { class: 'cfgr-after' }, [
          after.text ? h('p', { text: after.text }) : null,
          h('a', { class: 'cfgr-btn cfgr-btn-primary btn-primary', href: after.url, text: after.label })
        ]) : null,
        this.matrix(res)
      ]));
      this.mount.textContent = '';
      this.mount.appendChild(root);
      return;
    }
    var count = Object.keys(res.rank).length;
    var idx = STEPS.indexOf(step);
    root.appendChild(h('div', { class: 'cfgr-steps', role: 'tablist' }, STEPS.map(function (s, i) {
      return h('button', {
        type: 'button', role: 'tab', class: 'cfgr-step' + (s === step ? ' is-current' : '') + (i < idx ? ' is-done' : ''),
        'aria-selected': s === step ? 'true' : 'false',
        onclick: function () { self.go(s); }
      }, [h('span', { class: 'cfgr-step-n', text: String(i + 1) }), h('span', { text: self.t('step_' + s) })]);
    })));
    var body;
    if (step === 'industry') { body = this.stepIndustry(); }
    else if (step === 'features') { body = this.stepFeatures(res); }
    else if (step === 'options') { body = this.stepOptions(res); }
    else if (step === 'integrations') { body = this.stepIntegrations(res); }
    else { body = this.stepResult(res); }
    root.appendChild(h('div', { class: 'cfgr-body' }, body));

    var nav = [];
    if (idx > 0) { nav.push(h('button', { type: 'button', class: 'cfgr-btn btn-secondary', onclick: function () { self.go(STEPS[idx - 1]); }, text: this.t('back') })); }
    nav.push(h('span', { class: 'cfgr-count cfgr-muted', text: this.t('count', { n: count }) }));
    if (count > 0 && this.cfg.mode === 'site') {
      nav.push(h('button', {
        type: 'button', class: 'cfgr-link', onclick: function () {
          if (!window.confirm(self.t('reset_confirm'))) { return; }
          self.state = { industry: '', items: {}, other: '', step: 'industry', touched: false };
          self.changed();
        }, text: this.t('reset')
      }));
    }
    if (idx < STEPS.length - 1 && step !== 'industry') {
      nav.push(h('button', { type: 'button', class: 'cfgr-btn cfgr-btn-primary btn-primary', onclick: function () { self.go(STEPS[idx + 1]); }, text: this.t('next') }));
    }
    root.appendChild(h('div', { class: 'cfgr-nav' }, nav));

    var focus = document.activeElement && this.mount.contains(document.activeElement) ? document.activeElement.getAttribute('name') : null;
    this.mount.textContent = '';
    this.mount.appendChild(root);
    if (focus) {
      var el = this.mount.querySelector('[name="' + focus + '"]');
      if (el) { el.focus(); }
    }
  };

  function start() {
    var mount = findMount();
    if (!mount) { return; }
    var cfg = readConfig(mount);
    if (!cfg || !cfg.catalog) { return; }
    new Widget(mount, cfg).load();
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
