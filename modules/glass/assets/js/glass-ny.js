/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/* Новогоднее оформление (модуль glass, с 05.12.2026): снег и кнопка-снежинка внизу меню.
   Тему подключает сервер (lib/GlassNewYear.php); здесь — только снег и личный выбор сотрудника.
   Настройки — <script type="application/json" id="lg-ny-cfg"> (только после входа).
   Личный выбор — cookie fs_glass_ny ('' — как у компании, off, ключ темы) и fs_glass_snow=0 (без снега);
   просмотр у себя при выключенной у компании теме — fs_glass_ny_try (до закрытия браузера).
   Снег: один canvas, до 60 снежинок (телефон — до 24), ~30 кадров в секунду, пауза в скрытой вкладке,
   pointer-events: none (glass-ny.css). При «Уменьшить движение» снега нет.
   Часть снежинок — хрустальные картинки темы (SPRITES), медленно вращаются.
   В теме gold вместо снега — редкие мерцающие золотые искры (SPARKS), тот же canvas и та же cookie fs_glass_snow.
   Огоньки на гирлянде (LIGHTS, темы classic, frost и gold) — свой canvas над рамкой; выключить у себя — fs_glass_lights=0. */
(function () {
  'use strict';
  var NY_COOKIE = 'fs_glass_ny';
  var SNOW_COOKIE = 'fs_glass_snow';
  var TRY_COOKIE = 'fs_glass_ny_try';
  var LIGHTS_COOKIE = 'fs_glass_lights';
  var MASCOT = { frost: 'frost/ded-moroz.svg', classic: 'classic/santa.svg', gold: 'gold/watch.svg' };
  // Хрустальные снежинки в снегопаде (картинки из assets/img/ny/<тема>/) — примерно каждая восьмая.
  var SPRITES = { frost: ['frost/ice-a.svg', 'frost/ice-b.svg', 'frost/ice-c.svg'] };
  // Темы, где вместо снега — редкие золотые искры: медленно плывут вниз и мерцают (цвет — --lg-ny-snow).
  var SPARKS = { gold: true };
  // Огоньки на гирлянде по краям окна (тема включает их переменной --lg-ny-lights-on: 1): цвета ламп.
  // frost — ледяные голубые и белые, изредка тёплый янтарный (в тон красным фигуркам гирлянды).
  // gold — самоцветы в тон игрушкам: золото, рубин, изумруд, сапфир, тёплый белый; золота больше всего.
  var LIGHTS = {
    classic: ['#ffd36e', '#fff1c8', '#ff5a4a', '#ffd36e', '#fff1c8'],
    frost: ['#8fd3ff', '#d8f0ff', '#5cb8ff', '#ffffff', '#ffd98a', '#b5e3ff', '#8fd3ff'],
    gold: ['#ffc94d', '#ff6a6a', '#ffe8a8', '#5fe0a0', '#ffc94d', '#7fb8ff', '#fff3d6']
  };
  var IMG_BASE = '/modules/glass/assets/img/ny/';
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');

  function readCfg() {
    var el = document.getElementById('lg-ny-cfg');
    if (!el) return null;
    try { return JSON.parse(el.textContent || '{}'); } catch (e) { return null; }
  }

  function cssVar(name) {
    return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  }

  function getCookie(name) {
    var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : '';
  }

  // session — без срока (до закрытия браузера), иначе на год. Пустое значение удаляет cookie.
  function setCookie(name, value, session) {
    var secure = location.protocol === 'https:' ? '; Secure' : '';
    var life = value === '' ? '; Max-Age=0' : (session ? '' : '; Max-Age=31536000');
    document.cookie = name + '=' + (value === '' ? '' : encodeURIComponent(value)) + life + '; Path=/; SameSite=Lax' + secure;
  }

  // Стираем весь буфер в физических пикселях. Координаты частиц и ламп — в пикселях окна.
  function clearLayer(ctx, width, height) {
    var canvas = ctx.canvas;
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.setTransform(canvas.width / width, 0, 0, canvas.height / height, 0, 0);
  }

  // ---------- Снег ----------
  var snow = null;

  function snowWanted(theme) {
    return !!theme && getCookie(SNOW_COOKIE) !== '0' && !(reduce && reduce.matches) && cssVar('--lg-ny-snow-on') === '1';
  }

  function startSnow(theme) {
    if (snow) return;
    var sprites = [];
    (SPRITES[theme] || []).forEach(function (src) {
      var im = new Image();
      im.decoding = 'async';
      im.onload = function () { sprites.push(im); };
      im.src = IMG_BASE + src;
    });
    var c = document.createElement('canvas');
    c.className = 'lg-ny-snow';
    c.setAttribute('aria-hidden', 'true');
    document.body.appendChild(c);
    var ctx = c.getContext('2d');
    if (!ctx) { c.remove(); return; }
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    var W = 0, H = 0, flakes = [], color = '', raf = 0, last = 0;
    var sparks = !!SPARKS[theme], glint = null;

    // Заготовка искры: мягкое свечение и четыре тонких луча (длинные — вертикаль и горизонталь, короткие — диагонали).
    function makeGlint() {
      var px = Math.ceil(40 * dpr), m = px / 2;
      var s = document.createElement('canvas');
      s.width = s.height = px;
      var g = s.getContext('2d');
      var gr = g.createRadialGradient(m, m, 0, m, m, m * 0.42);
      gr.addColorStop(0, '#fffaf0');
      gr.addColorStop(0.25, color);
      gr.addColorStop(1, 'rgba(255,220,140,0)');
      g.fillStyle = gr;
      g.fillRect(0, 0, px, px);
      g.fillStyle = color;
      function ray(ang, len, w) {
        g.save(); g.translate(m, m); g.rotate(ang);
        g.beginPath(); g.moveTo(-len, 0); g.lineTo(0, -w); g.lineTo(len, 0); g.lineTo(0, w); g.closePath(); g.fill();
        g.restore();
      }
      ray(0, m * 0.98, 1.1 * dpr); ray(Math.PI / 2, m * 0.98, 1.1 * dpr);
      ray(Math.PI / 4, m * 0.5, 0.8 * dpr); ray(-Math.PI / 4, m * 0.5, 0.8 * dpr);
      glint = s;
    }

    function pickColor() {
      color = cssVar('--lg-ny-snow') || (sparks ? 'rgba(255,214,130,.95)' : 'rgba(255,255,255,.85)');
      if (sparks) makeGlint();
    }

    function makeFlake(top) {
      if (sparks) {
        var g = 5 + Math.pow(Math.random(), 1.8) * 9; // искра 5–14 px, больше мелких
        return {
          x: Math.random() * W, y: top ? -g : Math.random() * H, r: g / 2,
          vy: 5 + Math.random() * 9, sway: 4 + Math.random() * 10,
          ph: Math.random() * Math.PI * 2, fq: 0.15 + Math.random() * 0.3,
          a: 0.55 + Math.random() * 0.45,
          tw: Math.random() * Math.PI * 2, tf: 0.7 + Math.random() * 1.5, // мерцание
          rot: (Math.random() - 0.5) * 0.5, spark: true
        };
      }
      if (sprites.length && Math.random() < 0.12) {
        var s = 12 + Math.random() * 10; // хрустальная снежинка 12–22 px, медленно вращается
        return {
          x: Math.random() * W, y: top ? -s : Math.random() * H, r: s / 2,
          vy: 14 + Math.random() * 10, sway: 8 + Math.random() * 12,
          ph: Math.random() * Math.PI * 2, fq: 0.3 + Math.random() * 0.4,
          a: 0.75 + Math.random() * 0.2,
          img: sprites[Math.floor(Math.random() * sprites.length)],
          rot: Math.random() * Math.PI * 2, vr: (Math.random() - 0.5) * 0.8
        };
      }
      var r = 0.8 + Math.pow(Math.random(), 2.2) * 3.2; // больше мелких
      return {
        x: Math.random() * W,
        y: top ? -r * 2 : Math.random() * H,
        r: r,
        vy: 12 + r * 9 + Math.random() * 8,       // пикс/с
        sway: 6 + Math.random() * 14,
        ph: Math.random() * Math.PI * 2,
        fq: 0.4 + Math.random() * 0.6,
        a: 0.45 + Math.random() * 0.5,
        star: r > 2.6                                // крупные — шестилучевые
      };
    }

    function resize() {
      W = Math.max(1, window.innerWidth); H = Math.max(1, window.innerHeight);
      dpr = Math.min(window.devicePixelRatio || 1, 2);
      c.width = Math.round(W * dpr); c.height = Math.round(H * dpr);
      var n = W < 700 ? 24 : Math.min(60, Math.round(W * H / 26000));
      if (sparks) n = Math.round(n * 0.45); // искр заметно меньше, чем снежинок
      while (flakes.length < n) flakes.push(makeFlake(false));
      flakes.length = n;
    }

    function drawStar(f, x, y) {
      ctx.beginPath();
      for (var k = 0; k < 3; k++) {
        var ang = f.ph + k * Math.PI / 3;
        var dx = Math.cos(ang) * f.r * 1.6, dy = Math.sin(ang) * f.r * 1.6;
        ctx.moveTo(x - dx, y - dy); ctx.lineTo(x + dx, y + dy);
      }
      ctx.stroke();
    }

    function frame(t) {
      raf = requestAnimationFrame(frame);
      if (t - last < 33) return; // ~30 кадров/с хватает, бережём батарею
      var dt = last ? Math.min((t - last) / 1000, 0.1) : 0.033;
      last = t;
      clearLayer(ctx, W, H);
      ctx.fillStyle = color; ctx.strokeStyle = color; ctx.lineWidth = 0.9; ctx.lineCap = 'round';
      for (var i = 0; i < flakes.length; i++) {
        var f = flakes[i];
        f.y += f.vy * dt;
        f.ph += f.fq * dt;
        var x = f.x + Math.sin(f.ph) * f.sway;
        if (f.y - f.r * 2 > H) { flakes[i] = makeFlake(true); continue; }
        if (f.spark) {
          f.tw += f.tf * dt;
          var v = 0.5 + 0.5 * Math.sin(f.tw);
          ctx.globalAlpha = f.a * (0.15 + 0.85 * v * v);
          var gs = f.r * 2 * (0.8 + 0.35 * v);
          ctx.save(); ctx.translate(x, f.y); ctx.rotate(f.rot);
          ctx.drawImage(glint, -gs, -gs, gs * 2, gs * 2); // лучи длиннее самой искры
          ctx.restore();
          continue;
        }
        ctx.globalAlpha = f.a;
        if (f.img) {
          f.rot += f.vr * dt;
          var d = f.r * 2, k = d / Math.max(f.img.width, f.img.height);
          ctx.save(); ctx.translate(x, f.y); ctx.rotate(f.rot);
          ctx.drawImage(f.img, -f.img.width * k / 2, -f.img.height * k / 2, f.img.width * k, f.img.height * k);
          ctx.restore();
        }
        else if (f.star) { drawStar(f, x, f.y); }
        else { ctx.beginPath(); ctx.arc(x, f.y, f.r, 0, Math.PI * 2); ctx.fill(); }
      }
      ctx.globalAlpha = 1;
    }

    function play() { if (!raf && !document.hidden) { last = 0; raf = requestAnimationFrame(frame); } }
    function pause() { if (raf) { cancelAnimationFrame(raf); raf = 0; } }
    function onVis() { if (document.hidden) pause(); else play(); }

    pickColor(); resize(); play();
    window.addEventListener('resize', resize);
    document.addEventListener('visibilitychange', onVis);
    var mo = new MutationObserver(pickColor); // смена светлой / тёмной
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

    snow = {
      stop: function () {
        pause();
        window.removeEventListener('resize', resize);
        document.removeEventListener('visibilitychange', onVis);
        mo.disconnect();
        c.remove();
        snow = null;
      }
    };
  }

  function stopSnow() { if (snow) snow.stop(); }

  // ---------- Огоньки на гирлянде ----------
  // Тёплые лампочки вдоль рамки (в середине полосы --lg-ny-band) медленно разгораются и гаснут, каждая в своём ритме.
  // Свой canvas сразу над рамкой (z-index 46), ~20 кадров в секунду, пауза в скрытой вкладке.
  // «Уменьшить движение» — огоньки горят ровно, без мерцания. Полноэкранное меню — без огоньков (там нет рамки).
  var lights = null;

  function lightsWanted(theme) {
    return !!LIGHTS[theme] && getCookie(LIGHTS_COOKIE) !== '0' && cssVar('--lg-ny-lights-on') === '1';
  }

  function startLights(theme) {
    if (lights || !LIGHTS[theme]) return;
    var c = document.createElement('canvas');
    c.className = 'lg-ny-lights';
    c.setAttribute('aria-hidden', 'true');
    document.body.appendChild(c);
    var ctx = c.getContext('2d');
    if (!ctx) { c.remove(); return; }
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    var W = 0, H = 0, band = 48, bulbs = [], sprites = {}, raf = 0, last = 0;
    var colors = LIGHTS[theme];

    // Заготовка свечения одного цвета: яркая середина и мягкий ореол.
    function sprite(col, R) {
      var k = col + R;
      if (sprites[k]) return sprites[k];
      var s = document.createElement('canvas');
      var px = Math.ceil(R * 2 * dpr);
      s.width = s.height = px;
      var g = s.getContext('2d');
      var gr = g.createRadialGradient(px / 2, px / 2, 0, px / 2, px / 2, px / 2);
      gr.addColorStop(0, '#fffdf5');
      gr.addColorStop(0.12, col);
      gr.addColorStop(0.35, col + '66');
      gr.addColorStop(1, col + '00');
      g.fillStyle = gr;
      g.fillRect(0, 0, px, px);
      sprites[k] = s;
      return s;
    }

    // Псевдослучайные числа с зерном — после смены размера окна лампочки остаются на своих местах.
    function rng(seed) { return function () { seed = (seed * 16807) % 2147483647; return (seed - 1) / 2147483646; }; }

    function layout() {
      W = Math.max(1, window.innerWidth); H = Math.max(1, window.innerHeight);
      dpr = Math.min(window.devicePixelRatio || 1, 2);
      c.width = Math.round(W * dpr); c.height = Math.round(H * dpr);
      band = parseFloat(cssVar('--lg-ny-band')) || 48;
      var step = Math.max(26, band * 1.45), R = Math.max(6, band * 0.3), rnd = rng(7919);
      bulbs = [];
      function edge(len, place) {
        var n = Math.max(2, Math.round(len / step)), st = len / n;
        for (var i = 0; i < n; i++) {
          var along = (i + 0.5) * st + (rnd() - 0.5) * st * 0.5;
          var depth = band * (0.5 + (rnd() - 0.5) * 0.4);
          var col = colors[Math.floor(rnd() * colors.length)];
          var p = place(along, depth);
          bulbs.push({ x: p[0], y: p[1], img: sprite(col, R), R: R, ph: rnd() * Math.PI * 2, sp: 0.45 + rnd() * 0.8 });
        }
      }
      var cor = band * 1.1; // углы закрыты букетами — лампочки начинаются после них
      edge(W - 2 * cor, function (a, d) { return [cor + a, d]; });
      edge(W - 2 * cor, function (a, d) { return [cor + a, H - d]; });
      edge(H - 2 * cor, function (a, d) { return [d, cor + a]; });
      edge(H - 2 * cor, function (a, d) { return [W - d, cor + a]; });
    }

    function draw(t) {
      clearLayer(ctx, W, H);
      if (document.body.classList.contains('rail-mega')) return;
      var still = reduce && reduce.matches;
      for (var i = 0; i < bulbs.length; i++) {
        var b = bulbs[i];
        var v = still ? 0.85 : 0.5 + 0.5 * Math.sin(b.ph + t * b.sp / 1000);
        ctx.globalAlpha = 0.25 + 0.75 * v * v;
        ctx.drawImage(b.img, b.x - b.R, b.y - b.R, b.R * 2, b.R * 2);
      }
      ctx.globalAlpha = 1;
    }

    function frame(t) {
      raf = requestAnimationFrame(frame);
      if (t - last < 50) return; // ~20 кадров/с: мерцание медленное
      last = t;
      draw(t);
    }

    function play() {
      if (reduce && reduce.matches) { pause(); draw(0); return; }
      if (!raf && !document.hidden) { last = 0; raf = requestAnimationFrame(frame); }
    }
    function pause() { if (raf) { cancelAnimationFrame(raf); raf = 0; } }
    function onVis() { if (document.hidden) pause(); else play(); }
    function onResize() { layout(); if (!raf) draw(0); }

    layout(); play();
    window.addEventListener('resize', onResize);
    document.addEventListener('visibilitychange', onVis);
    if (reduce && reduce.addEventListener) reduce.addEventListener('change', play);

    lights = {
      stop: function () {
        pause();
        window.removeEventListener('resize', onResize);
        document.removeEventListener('visibilitychange', onVis);
        if (reduce && reduce.removeEventListener) reduce.removeEventListener('change', play);
        c.remove();
        lights = null;
      }
    };
  }

  function stopLights() { if (lights) lights.stop(); }

  // ---------- Кнопка-снежинка и меню выбора ----------
  // Значок snowflake — Lucide 0.469.0 (ISC License).
  var SNOWFLAKE = '<line x1="2" x2="22" y1="12" y2="12"/><line x1="12" x2="12" y1="2" y2="22"/>'
    + '<path d="m20 16-4-4 4-4"/><path d="m4 8 4 4-4 4"/><path d="m16 4-4 4-4-4"/><path d="m8 20 4-4 4 4"/>';

  function icon() {
    var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    s.setAttribute('viewBox', '0 0 24 24');
    s.setAttribute('fill', 'none');
    s.setAttribute('stroke', 'currentColor');
    s.setAttribute('stroke-width', '1.8');
    s.setAttribute('stroke-linecap', 'round');
    s.setAttribute('stroke-linejoin', 'round');
    s.setAttribute('aria-hidden', 'true');
    s.setAttribute('focusable', 'false');
    s.setAttribute('class', 'lg-icon lg-icon-snowflake');
    s.innerHTML = SNOWFLAKE;
    return s;
  }

  function buildPop(cfg) {
    var pop = document.createElement('div');
    pop.className = 'lg-ny-pop';
    pop.id = 'lg-ny-pop';
    pop.setAttribute('role', 'dialog');
    pop.setAttribute('aria-label', 'Новогоднее оформление');
    pop.hidden = true;

    var h = document.createElement('h3');
    h.textContent = 'Новогоднее оформление';
    pop.appendChild(h);
    // Герой темы в углу меню (картинка из assets/img/ny/<тема>/).
    var hero = MASCOT[cfg.current || cfg.company];
    if (hero && cfg.img) {
      var im = document.createElement('img');
      im.className = 'lg-ny-pop-hero';
      im.src = cfg.img + hero;
      im.alt = '';
      im.decoding = 'async';
      pop.appendChild(im);
    }

    var themes = cfg.themes || {};
    var opts, cookieName, mine;
    if (cfg.trying) {
      // Просмотр у себя (у компании тема выключена): cookie до закрытия браузера.
      cookieName = TRY_COOKIE;
      mine = cfg.current || '';
      opts = [];
      Object.keys(themes).forEach(function (k) { opts.push([k, themes[k], 'Просмотр: видите только вы']); });
      opts.push(['', 'Закончить просмотр', 'У компании новогодняя тема выключена']);
    } else {
      cookieName = NY_COOKIE;
      mine = cfg.mine || '';
      opts = [['', 'Как у всех', themes[cfg.company] || '']];
      Object.keys(themes).forEach(function (k) { if (k !== cfg.company) opts.push([k, themes[k], '']); });
      opts.push(['off', 'Выключить у себя', 'Обычное оформление в этом браузере']);
    }

    opts.forEach(function (o) {
      var l = document.createElement('label');
      var r = document.createElement('input');
      r.type = 'radio';
      r.name = 'lg-ny-theme';
      r.value = o[0];
      r.checked = mine === o[0];
      r.addEventListener('change', function () {
        setCookie(cookieName, r.value, cookieName === TRY_COOKIE);
        location.reload(); // тему подключает сервер — перезагружаем страницу
      });
      var span = document.createElement('span');
      span.textContent = o[1];
      if (o[2]) { var sm = document.createElement('small'); sm.textContent = o[2]; span.appendChild(sm); }
      l.appendChild(r); l.appendChild(span);
      pop.appendChild(l);
    });

    pop.appendChild(document.createElement('hr'));
    var ls = document.createElement('label');
    var cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.checked = getCookie(SNOW_COOKIE) !== '0';
    cb.disabled = !cfg.current;
    cb.addEventListener('change', function () {
      setCookie(SNOW_COOKIE, cb.checked ? '' : '0');
      if (cb.checked && snowWanted(cfg.current)) startSnow(cfg.current); else stopSnow();
    });
    var st = document.createElement('span');
    var isSparks = !!SPARKS[cfg.current];
    st.textContent = isSparks ? 'Золотые искры' : 'Снег';
    var ss = document.createElement('small');
    ss.textContent = reduce && reduce.matches
      ? (isSparks ? 'Выключены' : 'Выключен') + ': в системе выбрано «Уменьшить движение»'
      : (isSparks ? 'Плывут и мерцают поверх страниц, щелчкам не мешают' : 'Падает поверх страниц, щелчкам не мешает');
    st.appendChild(ss);
    ls.appendChild(cb); ls.appendChild(st);
    pop.appendChild(ls);

    // Огоньки — только в теме, где они есть (LIGHTS).
    if (LIGHTS[cfg.current]) {
      var ll = document.createElement('label');
      var cl = document.createElement('input');
      cl.type = 'checkbox';
      cl.checked = getCookie(LIGHTS_COOKIE) !== '0';
      cl.addEventListener('change', function () {
        setCookie(LIGHTS_COOKIE, cl.checked ? '' : '0');
        if (cl.checked && lightsWanted(cfg.current)) startLights(cfg.current); else stopLights();
      });
      var lt = document.createElement('span');
      lt.textContent = 'Огоньки на гирлянде';
      var lsm = document.createElement('small');
      lsm.textContent = reduce && reduce.matches ? 'Горят ровно: в системе выбрано «Уменьшить движение»' : 'Медленно мерцают по краям окна';
      lt.appendChild(lsm);
      ll.appendChild(cl); ll.appendChild(lt);
      pop.appendChild(ll);
    }

    document.body.appendChild(pop);
    return pop;
  }

  function placePop(pop, btn) {
    var r = btn.getBoundingClientRect();
    var w = pop.offsetWidth, hgt = pop.offsetHeight;
    var left = Math.max(8, Math.min(r.left + r.width / 2 - w / 2, window.innerWidth - w - 8));
    // Внизу меню — открываем вверх, в верхней полосе телефона — вниз.
    var top = r.top > window.innerHeight / 2 ? r.top - hgt - 8 : r.bottom + 8;
    pop.style.left = Math.round(left) + 'px';
    pop.style.top = Math.round(Math.max(8, top)) + 'px';
  }

  function setupButtons(cfg) {
    var pop = null, openBtn = null;

    function close() {
      if (!pop || pop.hidden) return;
      pop.hidden = true;
      if (openBtn) { openBtn.setAttribute('aria-expanded', 'false'); openBtn = null; }
    }

    function toggle(btn) {
      if (!pop) pop = buildPop(cfg);
      if (!pop.hidden && openBtn === btn) { close(); return; }
      close();
      pop.hidden = false;
      openBtn = btn;
      btn.setAttribute('aria-expanded', 'true');
      placePop(pop, btn);
      var first = pop.querySelector('input:checked') || pop.querySelector('input');
      if (first) first.focus();
    }

    var groups = document.querySelectorAll('[data-theme-switch]');
    for (var i = 0; i < groups.length; i++) {
      if (groups[i].querySelector('.lg-ny-btn')) continue;
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'lg-ny-btn' + (cfg.current ? ' is-on' : '');
      b.title = 'Новогоднее оформление';
      b.setAttribute('aria-label', 'Новогоднее оформление: тема и снег');
      b.setAttribute('aria-haspopup', 'dialog');
      b.setAttribute('aria-expanded', 'false');
      b.setAttribute('aria-controls', 'lg-ny-pop');
      b.appendChild(icon());
      b.addEventListener('click', function (ev) { ev.stopPropagation(); toggle(ev.currentTarget); });
      groups[i].appendChild(b);
    }

    document.addEventListener('click', function (ev) {
      if (pop && !pop.hidden && !pop.contains(ev.target)) close();
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && pop && !pop.hidden) { var b = openBtn; close(); if (b) b.focus(); }
    });
    window.addEventListener('resize', close);
  }

  function init() {
    var cfg = readCfg();
    // Без настроек (страница входа) тема известна из CSS: --lg-ny задаёт файл темы.
    var theme = cfg ? (cfg.current || '') : cssVar('--lg-ny');
    if (cfg && cfg.img) IMG_BASE = cfg.img;
    if (cfg) setupButtons(cfg);
    if (snowWanted(theme)) startSnow(theme);
    if (lightsWanted(theme)) startLights(theme);
    if (reduce && reduce.addEventListener) {
      reduce.addEventListener('change', function () { if (snowWanted(theme)) startSnow(theme); else stopSnow(); });
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
