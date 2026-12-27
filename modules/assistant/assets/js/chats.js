/* Separate chats and projects on /assistant: side panel, chat menu, search. Messages are handled by assistant.js. */
(function () {
  'use strict';
  var root = document.getElementById('achats');
  if (!root) return;
  var T = JSON.parse(root.dataset.i18n || '{}');
  var chatId = +root.dataset.chat;
  var projectId = +root.dataset.project;
  var $ = function (id) { return document.getElementById(id); };
  var chat = $('assistant-chat');

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function act(body, go) {
    return fetch('/assistant/chats', {
      method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) throw new Error(d.error || T.error);
      if (go !== false) location.href = d.href;
      return d;
    }).catch(function (e) { alert(e.message || T.error); throw e; });
  }
  function ask(label, value) {
    var d = $('achats-dialog');
    var f = $('achats-dialog-input');
    $('achats-dialog-label').textContent = label;
    f.value = value || '';
    d.returnValue = '';
    d.showModal();
    f.select();
    return new Promise(function (ok) {
      d.addEventListener('close', function () { ok(d.returnValue === 'ok' ? f.value.trim() : ''); }, { once: true });
    });
  }


  // ——— Own questions: edit and send again (another model if needed), switch between versions ———
  function edit(node, m) {
    if (chat.assistantBusy() || node.querySelector('.achats-edit')) return;
    var f = el('form', 'achats-edit');
    var text = el('textarea');
    text.value = m.content;
    text.required = true;
    text.setAttribute('aria-label', T.edit);
    var row = el('div', 'achats-row');
    var head = $('achats-profile');
    var model = head ? head.cloneNode(true) : null;
    if (model) {
      model.id = 'achats-edit-profile';
      model.value = head.value;
      row.appendChild(model);
    }
    var ok = el('button', 'btn-primary', T.send);
    var no = el('button', 'btn-secondary', T.cancel);
    no.type = 'button';
    row.append(ok, no);
    f.append(text, row);
    var close = function () { f.remove(); node.classList.remove('is-editing'); };
    no.onclick = close;
    text.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') close();
      if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) { ev.preventDefault(); f.requestSubmit(); }
    });
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var v = text.value.trim();
      if (!v || chat.assistantBusy()) return;
      if (model) head.value = model.value;
      while (node.nextSibling) node.nextSibling.remove();
      node.remove();
      chat.assistantSend(v, false, { edit_id: m.id });
    });
    node.classList.add('is-editing');
    node.appendChild(f);
    text.style.height = Math.min(text.scrollHeight + 4, 320) + 'px';
    text.focus();
  }
  function decorate() {
    (chat.assistantMessages || []).forEach(function (m) {
      var node = m.role === 'user' && m.id ? $('m' + m.id) : null;
      if (!node || node.querySelector('.achats-own')) return;
      var bar = el('div', 'achats-own');
      var add = function (label, sign, fn) {
        var b = el('button', 'achats-icon', sign);
        b.type = 'button';
        b.title = label;
        b.setAttribute('aria-label', label);
        b.onclick = fn;
        bar.appendChild(b);
        return b;
      };
      var all = m.versions || [];
      var n = all.indexOf(m.id);
      var go = function (id) {
        if (chat.assistantBusy()) return;
        act({ op: 'chat.version', id: chatId, message_id: id }, false).then(function (d) {
          chat.assistantRender(d.history);
          setTimeout(function () { var x = $('m' + id); if (x) x.scrollIntoView({ block: 'center' }); }, 350);
        });
      };
      if (n >= 0) {
        add(T.version_prev, '‹', function () { go(all[n - 1]); }).disabled = n === 0;
        var at = el('small', '', (n + 1) + '/' + all.length);
        at.title = T.version.replace('{n}', n + 1).replace('{total}', all.length);
        bar.appendChild(at);
        add(T.version_next, '›', function () { go(all[n + 1]); }).disabled = n === all.length - 1;
      }
      add(T.edit, '✎', function () { edit(node, m); });
      node.appendChild(bar);
    });
  }

  // ——— Conversation: this page adds the chat to every request and reacts to the answer ———
  if (root.dataset.separate === '1') {
    chat.assistantExtra = function () {
      var p = $('achats-profile');
      if ($('achats-hello')) $('achats-hello').hidden = true;
      return { chat_id: chatId, project_id: projectId, profile: p ? p.value : '' };
    };
    chat.addEventListener('assistant:render', decorate);
    decorate();
    chat.addEventListener('assistant:answer', function (ev) {
      var d = ev.detail;
      if (d.chat_id && !chatId) {
        chatId = d.chat_id;
        history.replaceState(null, '', '/assistant?chat=' + chatId);
        $('achats-title').textContent = d.chat_title;
        refresh();
      }
      if (d.ok || !chatId) return;
      var box = chat.querySelector('.assistant-chat__log').lastElementChild;
      var fb = box.querySelector('.assistant-fb');
      if (fb) fb.remove();
      var again = function (label, before) {
        var b = el('button', 'btn-secondary achats-retry', label);
        b.type = 'button';
        b.onclick = function () {
          if (chat.assistantBusy()) return;
          before().then(function () { box.remove(); chat.assistantSend('', true); });
        };
        box.appendChild(b);
      };
      var allow = function () {
        return act({ op: 'chat.update', id: chatId, egress_allowed: true }, false).then(refresh);
      };
      if (!d.need_egress) return again(T.retry, function () { return Promise.resolve(); });
      again(T.allow, allow);
      again(T.allow_all, function () {
        return act({ op: 'settings.save', egress_all: true }, false).then(allow);
      });
    });
    if (location.hash) {
      setTimeout(function () {
        var m = document.querySelector(location.hash.replace(/[^#\w]/g, ''));
        if (m) m.scrollIntoView({ block: 'center' });
      }, 500);
    }
  }

  // ——— Side panel: collapse, folders, redraw without leaving the page ———
  var lists = $('achats-lists');
  var OPEN_KEY = 'freesaas.achats.open';
  function data(node, name) { return JSON.parse(node.dataset[name]); }
  function folders(fn) { lists.querySelectorAll('.achats-folder').forEach(function (f) { fn(f, data(f, 'project').id); }); }
  function openIds() {
    try { return JSON.parse(localStorage.getItem(OPEN_KEY)) || []; } catch (e) { return []; }
  }
  folders(function (f, id) { if (openIds().indexOf(id) >= 0) f.open = true; });
  lists.addEventListener('toggle', function () {
    var ids = [];
    folders(function (f, id) { if (f.open) ids.push(id); });
    try { localStorage.setItem(OPEN_KEY, JSON.stringify(ids)); } catch (e) {}
  }, true);
  function page(url) {
    return fetch(url, { headers: { Accept: 'text/html' } }).then(function (r) { return r.text(); }).then(function (h) {
      return new DOMParser().parseFromString(h, 'text/html');
    });
  }
  function refresh() {
    return page(location.pathname + location.search).then(function (doc) {
      var fresh = doc.getElementById('achats-lists');
      if (!fresh) { location.reload(); return; }
      var was = {};
      folders(function (f, id) { was[id] = f.open; });
      lists.innerHTML = fresh.innerHTML;
      folders(function (f, id) { if (id in was) f.open = was[id]; });
      ['achats-title', 'achats-menu'].forEach(function (id) {
        var n = doc.getElementById(id);
        if (n && $(id)) $(id).replaceWith(n);
      });
    });
  }
  function toggleSide() {
    if (window.matchMedia('(max-width: 980px)').matches) { root.classList.toggle('is-side'); return; }
    var off = root.classList.toggle('is-collapsed');
    document.cookie = 'achats_side=' + (off ? '0' : '1') + '; path=/assistant; max-age=31536000; samesite=lax';
  }

  // ——— Width of the panel: drag the border, arrows on the keyboard, double click = the usual width ———
  var grip = $('achats-resize');
  var setWidth = function (px, keep) {
    var w = px ? Math.round(Math.max(200, Math.min(px, 900, innerWidth * 0.6))) : 0;
    if (w) root.style.setProperty('--achats-w', w + 'px'); else root.style.removeProperty('--achats-w');
    if (keep) document.cookie = 'achats_width=' + w + '; path=/assistant; max-age=' + (w ? 31536000 : 0) + '; samesite=lax';
  };
  // With the main menu collapsed the panel is wider than the variable by its extra padding.
  var extra = function () { return document.body.classList.contains('rail-collapsed') ? 2 * parseFloat(getComputedStyle(document.documentElement).fontSize) : 0; };
  var widthNow = function () { return $('achats-side').offsetWidth - extra(); };
  grip.addEventListener('pointerdown', function (ev) {
    if (ev.button !== 0) return;
    ev.preventDefault();
    var from = ev.clientX;
    var was = widthNow();
    var moved = false;
    var move = function (e) { moved = true; setWidth(was + e.clientX - from); };
    var end = function () {
      grip.removeEventListener('pointermove', move);
      grip.removeEventListener('pointerup', end);
      grip.removeEventListener('pointercancel', end);
      root.classList.remove('is-resizing');
      if (moved) setWidth(widthNow(), true);
    };
    grip.setPointerCapture(ev.pointerId);
    root.classList.add('is-resizing');
    grip.addEventListener('pointermove', move);
    grip.addEventListener('pointerup', end);
    grip.addEventListener('pointercancel', end);
  });
  grip.addEventListener('dblclick', function () { setWidth(0, true); });
  grip.addEventListener('keydown', function (ev) {
    var step = { ArrowLeft: -20, ArrowRight: 20 }[ev.key];
    if (!step) return;
    ev.preventDefault();
    setWidth(widthNow() + step, true);
  });

  // ——— Chat menu: right click on a chat, "⋯" in the list and in the header ———
  var ctx = $('achats-ctx');
  function save(c, patch) {
    return act(Object.assign({ op: 'chat.update', id: c.id }, patch), false).then(refresh);
  }
  function openMenu(c, x, y) {
    var show = function (items) {
      ctx.textContent = '';
      items.forEach(function (i) {
        if (!i) return;
        var b = el('button', i[2] || '', i[0]);
        b.type = 'button';
        b.setAttribute('role', 'menuitem');
        b.onclick = function () { if (i[1]() !== true) ctx.close(); };
        ctx.appendChild(b);
      });
      if (!ctx.open) ctx.showModal();
      ctx.style.left = Math.max(8, Math.min(x, innerWidth - ctx.offsetWidth - 8)) + 'px';
      ctx.style.top = Math.max(8, Math.min(y, innerHeight - ctx.offsetHeight - 8)) + 'px';
      ctx.firstChild.focus();
    };
    var projects = [];
    folders(function (f) { projects.push(data(f, 'project')); });
    var main = function () {
      show([
        !c.archived && [c.pinned ? T.unpin : T.pin, function () { save(c, { pinned: !c.pinned }); }],
        [T.rename, function () { ask(T.rename, c.title).then(function (v) { if (v) save(c, { title: v }); }); }],
        !c.archived && [T.move + ' ›', move],
        !c.archived && c.project > 0 && [T.move_out, function () { save(c, { project_id: 0 }); }],
        [c.egress ? T.egress_off : T.egress_on, function () { save(c, { egress_allowed: !c.egress }); }],
        [c.archived ? T.unarchived : T.archive, function () { save(c, { archived: !c.archived }); }],
        [T.delete, function () {
          if (!confirm(T.delete_chat)) return;
          act({ op: 'chat.delete', id: c.id }, false).then(function () { if (c.id === chatId) location.href = '/assistant'; else refresh(); });
        }, 'is-danger']
      ]);
      return true;
    };
    var move = function () {
      show([['‹ ' + T.back, main]].concat(projects.filter(function (p) { return p.id !== c.project; }).map(function (p) {
        return [p.name, function () { save(c, { project_id: p.id }); }];
      }), [['＋ ' + T.new_project, function () { editProject(null, function (id) { save(c, { project_id: id }); }); }]]));
      return true;
    };
    main();
  }
  ctx.addEventListener('click', function (ev) { if (ev.target === ctx) ctx.close(); });
  ctx.addEventListener('contextmenu', function (ev) { ev.preventDefault(); ctx.close(); });
  ctx.addEventListener('keydown', function (ev) {
    var step = { ArrowDown: 1, ArrowUp: -1 }[ev.key];
    if (!step) return;
    ev.preventDefault();
    var all = [].slice.call(ctx.children);
    all[(all.indexOf(document.activeElement) + step + all.length) % all.length].focus();
  });
  root.addEventListener('contextmenu', function (ev) {
    var row = ev.target.closest('.achats-item');
    if (!row) return;
    ev.preventDefault();
    var at = row.getBoundingClientRect();
    openMenu(data(row, 'chat'), ev.clientX || at.left + 20, ev.clientY || at.bottom);
  });

  /** The project window; p = null creates a project, then done(id) or its page. */
  function editProject(p, done) {
    var d = $('achats-project');
    var f = d.querySelector('form').elements;
    $('achats-project-title').textContent = p ? T.edit_project : T.new_project;
    f.name.value = p ? p.name : '';
    f.instructions.value = p ? p.instructions : '';
    f.isolated.checked = !!p && p.isolated;
    d.querySelector('[value="delete"]').hidden = !p;
    d.returnValue = '';
    d.showModal();
    d.addEventListener('close', function () {
      if (d.returnValue === 'delete' && confirm(T.delete_project)) {
        act({ op: 'project.delete', id: p.id }, false).then(function () { if (p.id === projectId && !chatId) location.href = '/assistant'; else refresh(); });
      }
      if (d.returnValue !== 'ok') return;
      act({ op: 'project.save', id: p ? p.id : 0, name: f.name.value, instructions: f.instructions.value, isolated: f.isolated.checked }, !p && !done).then(function (r) {
        if (done) done(r.id); else if (p) refresh();
      });
    }, { once: true });
  }

  root.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-achats-side]')) { toggleSide(); return; }
    var b = ev.target.closest('[data-act]');
    if (!b) return;
    ev.preventDefault();
    var folder = b.closest('.achats-folder');
    switch (b.dataset.act) {
      case 'menu':
        var at = b.getBoundingClientRect();
        openMenu(data(b.closest('[data-chat]'), 'chat'), at.left, at.bottom + 4);
        break;
      case 'project-new': editProject(null); break;
      case 'project-edit': editProject(data(folder, 'project')); break;
      case 'project-all':
        page(b.href).then(function (doc) {
          var id = data(folder, 'project').id;
          doc.querySelectorAll('.achats-folder').forEach(function (f) { if (data(f, 'project').id === id) { f.open = true; folder.replaceWith(f); } });
        });
        break;
    }
  });
  if ($('achats-profile')) {
    $('achats-profile').addEventListener('change', function () {
      if (chatId) act({ op: 'chat.update', id: chatId, profile: this.value }, false);
    });
  }

  // ——— Search ———
  var timer = 0;
  var seq = 0;
  $('achats-search').addEventListener('input', function () {
    var q = this.value.trim();
    clearTimeout(timer);
    var n = ++seq;
    var box = $('achats-found');
    if (q.length < 2) { box.hidden = true; lists.hidden = false; return; }
    timer = setTimeout(function () {
      fetch('/assistant/chats?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
        if (n !== seq) return;
        box.textContent = '';
        (d.items || []).forEach(function (s) {
          var a = el('a');
          a.href = s.href;
          a.appendChild(el('b', '', s.title));
          a.appendChild(document.createTextNode(' '));
          a.appendChild(el('small', '', s.date));
          if (s.text) a.appendChild(el('span', '', s.text));
          box.appendChild(a);
        });
        if (!box.firstChild) box.appendChild(el('p', 'achats-hint', T.nothing));
        box.hidden = false;
        lists.hidden = true;
      });
    }, 250);
  });

})();
