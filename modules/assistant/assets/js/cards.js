/*
 * Cards inside an assistant answer: <card>, <row>, <grid>, <svg>, {#each}, {#if}, sliders, buttons, fields.
 * Nothing from the answer is executed or inserted as HTML. Expressions are read by the small parser below (no eval),
 * only listed tags, attributes and functions exist, every text is escaped by the Markdown renderer.
 * Format for the model and the list of tags: modules/assistant/docs/agent.md, "Cards in an answer".
 */
(function () {
  'use strict';
  var MAX_STEPS = 300000;
  var MAX_SIZE = 100000;
  var SCRIPT = document.currentScript ? document.currentScript.src : '';
  var ICONS = SCRIPT.replace(/js\/cards\.js.*$/, 'vendor/lucide/icons.svg');

  function set(words) {
    var o = Object.create(null);
    words.split(' ').forEach(function (w) { o[w] = true; });
    return o;
  }
  var SVG = set('svg g path rect line circle ellipse polyline polygon text tspan defs marker stop linearGradient radialGradient');
  var KNOWN = set('card box row col grid grid-item title text caption label divider spacer badge icon button pressable checkbox '
    + 'slider input textarea select segmented-control radio-group radio list list-item table table-row table-cell favicon '
    + 'underline strong b em i u br svg Cite MemoryCite FileCite DisplayAutomation SuggestAutomation AsyncImage AsyncImageGroup '
    + 'WritingBlock Link Entity Chart MapWidgetV2 form');
  var VOID = set('divider spacer icon slider input favicon br path rect line circle ellipse polyline polygon stop '
    + 'Cite MemoryCite FileCite DisplayAutomation SuggestAutomation AsyncImage AsyncImageGroup Link Entity Chart MapWidgetV2');
  var EMPTY = set('Cite MemoryCite FileCite DisplayAutomation SuggestAutomation MapWidgetV2');
  var INLINE = set('Link Entity underline strong b em i u br favicon');
  var SOFT = set('icon badge text caption label');
  var TRIGGER = /<(?:card|box|row|col|grid|svg|list|table|title|text|caption|icon|badge|button|slider|segmented-control|divider|form|Chart|MapWidgetV2|Cite|MemoryCite|FileCite|WritingBlock|Link|Entity|AsyncImage|AsyncImageGroup|DisplayAutomation|SuggestAutomation)[\s/>]|\{@(?:body|const)\s|\{#(?:each|if)\s/;

  // ——— Parser: markup and expressions share one position in the text ———
  function Parser(s) {
    this.s = s;
    this.p = 0;
    this.id = 0;
    this.open = [];
  }
  var P = Parser.prototype;
  P.at = function (re) {
    re.lastIndex = this.p;
    return re.exec(this.s);
  };
  P.fail = function (why) {
    throw new Error(why + ' @' + this.p);
  };
  P.ws = function () {
    this.p += this.at(/(?:\s+|\/\*[\s\S]*?\*\/)*/y)[0].length;
  };
  P.is = function (str) {
    this.ws();
    return this.s.startsWith(str, this.p);
  };
  P.eat = function (str) {
    if (!this.is(str)) return false;
    this.p += str.length;
    return true;
  };
  P.need = function (str) {
    if (!this.eat(str)) this.fail('expected ' + str);
  };
  P.word = function () {
    this.ws();
    var m = this.at(/[A-Za-z_$][\w$]*/y);
    if (!m) return '';
    this.p += m[0].length;
    return m[0];
  };

  /** Nodes up to the end of the enclosing element or block. */
  P.nodes = function () {
    var out = [];
    var buf = '';
    var self = this;
    function flush() {
      if (buf !== '') out.push({ t: 'text', v: buf });
      buf = '';
    }
    function add(n) {
      flush();
      out.push(n);
    }
    while (this.p < this.s.length) {
      var m = this.at(/[^`~<{]+/y);
      if (m) {
        buf += m[0];
        this.p += m[0].length;
        continue;
      }
      var c = this.s[this.p];
      if (c === '`' || c === '~') {
        m = /(^|\n)[ \t]*$/.test(this.p ? this.s.slice(Math.max(0, this.p - 40), this.p) : '')
          ? this.at(/(```|~~~)[\s\S]*?(?:\n[ \t]*\1[^\n]*|$)/y) : null;
        m = m || this.at(/`[^`\n]+`/y) || [c];
        buf += m[0];
        this.p += m[0].length;
        continue;
      }
      var from = this.p;
      if (c === '<') {
        if ((m = this.at(/<!--[\s\S]*?-->/y))) {
          this.p += m[0].length;
          continue;
        }
        if ((m = this.at(/<\/([A-Za-z][\w-]*)\s*>/y)) && this.known(m[1])) {
          var i = this.open.lastIndexOf(m[1]);
          if (i < 0) {
            this.p += m[0].length;
            continue;
          }
          if (i === this.open.length - 1) this.p += m[0].length;
          break;
        }
        if ((m = this.at(/<([A-Za-z][\w-]*)(?=[\s/>])/y)) && this.known(m[1])) {
          try {
            add(this.element(m[1]));
            continue;
          } catch (e) {
            this.p = from;
          }
        }
        buf += c;
        this.p++;
        continue;
      }
      if (this.at(/\{(?:\/(?:each|if)|:else)/y)) {
        if (this.open.some(function (o) { return o[0] === '{'; })) break;
        this.p += this.at(/\{[^}]*\}?/y)[0].length;
        continue;
      }
      try {
        add(self.brace());
      } catch (e) {
        this.p = from + 1;
        buf += c;
      }
    }
    flush();
    return out;
  };
  P.known = function (name) {
    return this.open.indexOf('svg') >= 0 ? SVG[name] : KNOWN[name];
  };

  P.inside = function (name) {
    this.open.push(name);
    var kids = this.nodes();
    this.open.pop();
    return kids;
  };

  P.element = function (name) {
    var from = this.p;
    var n = { t: 'el', name: name, a: Object.create(null), kids: [], id: ++this.id };
    this.p += name.length + 1;
    for (;;) {
      this.ws();
      if (this.eat('/>')) break;
      if (this.eat('>')) {
        var m;
        if (name === 'WritingBlock') {
          m = this.at(/([\s\S]*?)(?:<\/WritingBlock\s*>|$)/y);
          n.raw = m[1];
          this.p += m[0].length;
        } else if (VOID[name]) {
          m = this.at(new RegExp('\\s*</' + name + '\\s*>', 'y'));
          if (m) this.p += m[0].length;
        } else {
          n.kids = this.inside(name);
        }
        break;
      }
      if (this.eat('{')) {
        this.need('...');
        this.expr();
        this.need('}');
        continue;
      }
      var k = this.at(/[A-Za-z_][\w:-]*/y);
      if (!k) this.fail('attribute');
      this.p += k[0].length;
      if (!this.eat('=')) {
        n.a[k[0]] = { t: 'lit', v: true };
        continue;
      }
      this.ws();
      var v = this.at(/"([^"]*)"|'([^']*)'/y);
      if (v) {
        this.p += v[0].length;
        n.a[k[0]] = { t: 'lit', v: v[1] !== undefined ? v[1] : v[2] };
      } else if (this.eat('{')) {
        n.a[k[0]] = this.expr();
        this.need('}');
      } else {
        v = this.at(/[^\s>{}"'=]+?(?=\s|\/?>)/y);
        if (!v) this.fail('value');
        this.p += v[0].length;
        n.a[k[0]] = { t: 'lit', v: v[0] };
      }
    }
    n.src = this.s.slice(from, this.p);
    return n;
  };

  /** {expression}, {#each}, {#if}, {@body const …}, {comment} */
  P.brace = function () {
    var from = this.p++;
    var n;
    var m;
    if ((m = this.at(/@(?:body|const)\s+/y))) {
      this.p += m[0].length;
      n = this.decl(m[0][1] === 'c');
      this.eat(';');
      this.need('}');
      return n;
    }
    if (this.eat('#each')) {
      n = { t: 'each', of: this.expr() };
      if (this.word() !== 'as') this.fail('as');
      n.pat = this.pattern();
      if (this.eat(',')) n.i = this.word();
      if (this.eat('(')) {
        this.expr();
        this.need(')');
      }
      this.need('}');
      n.kids = this.inside('{each');
      n.other = this.eat('{:else}') ? this.inside('{each') : [];
      this.eat('{/each}');
      return n;
    }
    if (this.eat('#if')) {
      n = { t: 'if', c: this.expr() };
      this.need('}');
      n.kids = this.inside('{if');
      n.other = this.otherwise();
      return n;
    }
    this.ws();
    if (this.eat('}')) return { t: 'text', v: '' };
    n = { t: 'expr', e: this.expr() };
    this.need('}');
    n.src = this.s.slice(from, this.p);
    return n;
  };
  P.otherwise = function () {
    var m = this.at(/\{:else\s+if\s/y);
    if (m) {
      this.p += m[0].length;
      var n = { t: 'if', c: this.expr() };
      this.need('}');
      n.kids = this.inside('{if');
      n.other = this.otherwise();
      return [n];
    }
    var other = this.eat('{:else}') ? this.inside('{if') : [];
    this.eat('{/if}');
    return other;
  };

  // ——— Expressions: the part of JavaScript such cards use ———
  P.decl = function (bare) {
    if (!bare) {
      var w = this.word();
      if (w !== 'const' && w !== 'let' && w !== 'var') this.fail('const');
    }
    var n = { t: 'decl', id: ++this.id, pat: this.pattern() };
    this.need('=');
    n.e = this.expr();
    return n;
  };
  P.pattern = function () {
    var list = [];
    var end = this.eat('[') ? ']' : this.eat('{') ? '}' : '';
    if (!end) {
      var name = this.word();
      if (!name) this.fail('name');
      return name;
    }
    while (!this.eat(end)) {
      if (end === ']' && this.is(',')) {
        list.push(null);
      } else if (end === '}') {
        var key = this.word();
        if (!key) this.fail('name');
        list.push([key, this.eat(':') ? this.pattern() : key]);
      } else {
        list.push(this.pattern());
      }
      if (!this.eat(',') && !this.is(end)) this.fail('pattern');
    }
    return { arr: end === ']', list: list };
  };
  var LEVELS = [/\|\||\?\?/y, /&&/y, /[!=]==?/y, /[<>]=?/y, /[+-](?![+-])/y, /[*/%](?!\*)/y];
  P.expr = function () {
    this.ws();
    var m = this.at(/(?:([A-Za-z_$][\w$]*)|\(([^()]*)\))\s*=>/y);
    if (m) {
      var params = [];
      if (m[1]) {
        params.push(m[1]);
        this.p += m[0].length;
      } else {
        this.p++;
        while (!this.eat(')')) {
          params.push(this.pattern());
          if (!this.eat(',') && !this.is(')')) this.fail('parameters');
        }
        this.need('=>');
      }
      return { t: 'fn', params: params, body: this.eat('{') ? this.block() : this.expr() };
    }
    var c = this.binary(0);
    if (!this.is('?') || this.is('?.') || this.is('??')) return c;
    this.need('?');
    var a = this.expr();
    this.need(':');
    return { t: 'cond', c: c, a: a, b: this.expr() };
  };
  P.block = function () {
    var list = [];
    while (!this.eat('}')) {
      if (this.eat(';')) continue;
      var m = this.at(/(const|let|return|if)\b/y);
      if (!m) {
        list.push(this.expr());
      } else if (m[1] === 'return') {
        this.p += 6;
        list.push({ t: 'ret', e: this.is(';') || this.is('}') ? { t: 'lit' } : this.expr() });
      } else if (m[1] === 'if') {
        this.p += 2;
        this.need('(');
        var n = { t: 'when', c: this.expr() };
        this.need(')');
        n.a = this.eat('{') ? this.block() : this.at(/\s*return\b/y) ? this.block1() : this.expr();
        list.push(n);
      } else {
        list.push(this.decl(false));
      }
    }
    return { t: 'block', list: list };
  };
  P.block1 = function () {
    this.word();
    return { t: 'block', list: [{ t: 'ret', e: this.expr() }] };
  };
  P.binary = function (level) {
    if (level === LEVELS.length) return this.unary();
    var a = this.binary(level + 1);
    for (;;) {
      this.ws();
      var m = this.at(LEVELS[level]);
      if (!m) return a;
      this.p += m[0].length;
      a = { t: 'bin', op: m[0], a: a, b: this.binary(level + 1) };
    }
  };
  P.unary = function () {
    this.ws();
    var m = this.at(/[!+-](?![+-])|typeof\b/y);
    if (m) {
      this.p += m[0].length;
      return { t: 'un', op: m[0], a: this.unary() };
    }
    var a = this.postfix();
    return this.eat('**') ? { t: 'bin', op: '**', a: a, b: this.unary() } : a;
  };
  P.list = function (end) {
    var out = [];
    while (!this.eat(end)) {
      out.push(this.eat('...') ? { t: 'spread', e: this.expr() } : this.expr());
      if (!this.eat(',') && !this.is(end)) this.fail('list');
    }
    return out;
  };
  P.postfix = function () {
    var a = this.primary();
    for (;;) {
      var opt = false;
      if (this.is('?.')) {
        this.p += 2;
        opt = true;
      }
      if (this.eat('(')) {
        a = { t: 'call', f: a, args: this.list(')'), opt: opt };
      } else if (this.eat('[')) {
        a = { t: 'get', o: a, k: this.expr(), opt: opt };
        this.need(']');
      } else if (opt || (this.is('.') && !this.is('...'))) {
        if (!opt) this.p++;
        a = { t: 'get', o: a, k: { t: 'lit', v: this.word() || this.fail('member') }, opt: opt };
      } else {
        return a;
      }
    }
  };
  var CONST = { true: true, false: false, null: null, undefined: undefined, NaN: NaN, Infinity: Infinity };
  var ESC = { n: '\n', t: '\t', r: '\r', b: '', f: '', v: '', 0: '' };
  function unescape(s) {
    return s.replace(/\\(?:u\{([0-9a-f]{1,6})\}|u([0-9a-f]{4})|x([0-9a-f]{2})|([\s\S]))/gi, function (_, a, b, c, d) {
      return d !== undefined ? (d in ESC ? ESC[d] : d === '\n' ? '' : d) : String.fromCodePoint(Math.min(0x10ffff, parseInt(a || b || c, 16)));
    });
  }
  P.primary = function () {
    this.ws();
    var m;
    if ((m = this.at(/(?:\d[\d_]*\.?\d*|\.\d+)(?:e[+-]?\d+)?/iy))) {
      this.p += m[0].length;
      return { t: 'lit', v: Number(m[0].replace(/_/g, '')) };
    }
    if ((m = this.at(/"((?:[^"\\\n]|\\[\s\S])*)"|'((?:[^'\\\n]|\\[\s\S])*)'/y))) {
      this.p += m[0].length;
      return { t: 'lit', v: unescape(m[1] !== undefined ? m[1] : m[2]) };
    }
    if (this.eat('`')) {
      var parts = [];
      for (;;) {
        m = this.at(/(?:[^`\\$]|\\[\s\S]|\$(?!\{))*/y);
        parts.push({ t: 'lit', v: unescape(m[0]) });
        this.p += m[0].length;
        if (this.s[this.p] === '`') {
          this.p++;
          return { t: 'tpl', parts: parts };
        }
        if (!this.s.startsWith('${', this.p)) this.fail('template');
        this.p += 2;
        parts.push(this.expr());
        this.need('}');
      }
    }
    if (this.eat('(')) {
      var e = this.expr();
      this.need(')');
      return e;
    }
    if (this.eat('[')) return { t: 'arr', list: this.list(']') };
    if (this.eat('{')) {
      var props = [];
      while (!this.eat('}')) {
        if (this.eat('...')) {
          props.push([null, this.expr()]);
        } else {
          var k;
          if (this.eat('[')) {
            k = this.expr();
            this.need(']');
          } else if (this.at(/["'\d]/y)) {
            k = this.primary();
          } else {
            k = { t: 'lit', v: this.word() || this.fail('key') };
          }
          props.push([k, this.eat(':') ? this.expr() : { t: 'var', n: k.v }]);
        }
        if (!this.eat(',') && !this.is('}')) this.fail('object');
      }
      return { t: 'obj', props: props };
    }
    if ((m = this.at(/<([A-Za-z][\w-]*)(?=[\s/>])/y)) && this.known(m[1])) return { t: 'jsx', n: this.element(m[1]) };
    var w = this.word();
    if (!w || w === 'new' || w === 'function' || w === 'this' || w === 'await') this.fail('expression');
    return w in CONST ? { t: 'lit', v: CONST[w] } : { t: 'var', n: w };
  };

  // ——— Evaluation: only the functions listed here can be called ———
  var STR = set('toUpperCase toLowerCase trim trimStart trimEnd slice substring split includes startsWith endsWith indexOf lastIndexOf '
    + 'replace replaceAll charAt concat repeat padStart padEnd toString at localeCompare toLocaleUpperCase toLocaleLowerCase');
  var NUM = set('toFixed toLocaleString toString toPrecision');
  var ARR = set('map filter reduce reduceRight some every find findIndex findLast includes indexOf join slice concat reverse sort flat '
    + 'flatMap at keys fill push toSorted toReversed forEach toString');
  function own(o, k) {
    return Object.prototype.hasOwnProperty.call(o, k);
  }
  function sized(v) {
    if ((typeof v === 'string' || Array.isArray(v)) && v.length > MAX_SIZE) throw new Error('too large');
    return v;
  }
  function pick(names, from) {
    var o = Object.create(null);
    names.split(' ').forEach(function (k) { o[k] = from[k]; });
    return o;
  }
  var GLOBAL = Object.create(null);
  GLOBAL.Math = pick(Object.getOwnPropertyNames(Math).join(' '), Math);
  GLOBAL.Number = function (v) { return Number(v); };
  GLOBAL.String = function (v) { return String(v); };
  GLOBAL.Boolean = function (v) { return Boolean(v); };
  GLOBAL.parseInt = function (v, r) { return parseInt(v, r); };
  GLOBAL.parseFloat = function (v) { return parseFloat(v); };
  GLOBAL.isNaN = function (v) { return isNaN(v); };
  GLOBAL.isFinite = function (v) { return isFinite(v); };
  GLOBAL.Object = function (v) { return v; };
  GLOBAL.Array = function (n) { return blank(n); };
  function blank(n) {
    n = Math.floor(Number(n)) || 0;
    if (n < 0 || n > 10000) throw new Error('too large');
    return Array.apply(null, { length: n });
  }
  var STATIC = new Map([
    [GLOBAL.Number, pick('isFinite isInteger isNaN parseFloat parseInt', Number)],
    [GLOBAL.Object, pick('keys values entries fromEntries', Object)],
    [GLOBAL.Array, {
      __proto__: null,
      isArray: Array.isArray,
      from: function (v, fn) {
        var list = Array.isArray(v) || typeof v === 'string' ? Array.from(v) : blank(v && own(v, 'length') ? v.length : 0);
        return fn ? list.map(fn) : list;
      }
    }]
  ]);
  var ACTIONS = { issueNewTurn: 'send', sendMessage: 'send', openUrl: 'open', copy: 'copy' };

  function Runner(state, act) {
    this.state = state;
    this.act = act;
    this.steps = 0;
  }
  var R = Runner.prototype;
  R.tick = function (n) {
    this.steps += n;
    if (this.steps > MAX_STEPS) throw new Error('too many steps');
  };
  R.get = function (o, k) {
    if (typeof o === 'string' || Array.isArray(o)) {
      if (k === 'length') return o.length;
      return /^\d+$/.test(String(k)) ? o[k] : undefined;
    }
    if (typeof o === 'function') return STATIC.has(o) ? STATIC.get(o)[k] : undefined;
    if (o === null || o === undefined) throw new Error('no value for ' + String(k));
    return typeof o === 'object' && own(o, k) ? o[k] : undefined;
  };
  R.method = function (o, k, args) {
    var list = typeof o === 'string' ? STR : typeof o === 'number' ? NUM : Array.isArray(o) ? ARR : null;
    if (list) {
      if (!list[k]) throw new Error('no method ' + String(k));
      if ((k === 'repeat' || k === 'padStart' || k === 'padEnd') && args[0] * Math.max(1, o.length) > MAX_SIZE) throw new Error('too large');
      return sized(o[k].apply(o, args));
    }
    var f = this.get(o, k);
    if (typeof f !== 'function') throw new Error('no method ' + String(k));
    return sized(f.apply(null, args));
  };
  R.find = function (name, sc) {
    for (; sc; sc = sc.up) if (name in sc.v) return sc.v;
    return name in GLOBAL ? GLOBAL : null;
  };
  R.args = function (list, sc) {
    var out = [];
    for (var i = 0; i < list.length; i++) {
      if (list[i].t === 'spread') out.push.apply(out, sized(Array.from(this.ev(list[i].e, sc))));
      else out.push(this.ev(list[i], sc));
    }
    return sized(out);
  };
  function scope(up) {
    return { v: Object.create(null), up: up };
  }
  R.bind = function (pat, v, sc) {
    if (typeof pat === 'string') {
      sc.v[pat] = v;
    } else if (pat) {
      for (var i = 0; i < pat.list.length; i++) {
        var p = pat.list[i];
        if (p !== null) this.bind(pat.arr ? p : p[1], this.get(v, pat.arr ? i : p[0]), sc);
      }
    }
  };
  /** Declaration; useState keeps its value between redraws. */
  R.declare = function (n, sc) {
    var f = n.e.t === 'call' ? n.e.f : null;
    if (f && (f.t === 'var' ? f.n : f.t === 'get' ? f.k.v : '') === 'useState') {
      var state = this.state;
      var act = this.act;
      if (!state.has(n.id)) {
        var first = n.e.args[0] ? this.ev(n.e.args[0], sc) : undefined;
        state.set(n.id, typeof first === 'function' ? first() : first);
      }
      this.bind(n.pat, [state.get(n.id), function (v) {
        if (!act.on) return;
        state.set(n.id, typeof v === 'function' ? v(state.get(n.id)) : v);
        act.dirty = true;
      }], sc);
      return;
    }
    this.bind(n.pat, this.ev(n.e, sc), sc);
  };
  R.block = function (n, sc) {
    for (var i = 0; i < n.list.length; i++) {
      var s = n.list[i];
      if (s.t === 'ret') return { v: this.ev(s.e, sc) };
      if (s.t === 'decl') {
        this.declare(s, sc);
      } else if (s.t === 'when') {
        if (this.ev(s.c, sc)) {
          var r = s.a.t === 'block' ? this.block(s.a, scope(sc)) : (this.ev(s.a, sc), null);
          if (r) return r;
        }
      } else {
        this.ev(s, sc);
      }
    }
    return null;
  };
  R.call = function (n, sc) {
    var f = n.f;
    var name = f.t === 'var' ? f.n : f.t === 'get' && f.k.t === 'lit' ? f.k.v : '';
    // Actions of a card: the name of the library before the dot does not matter.
    if (own(ACTIONS, name) && (f.t === 'var' ? !this.find(name, sc) : f.o.t === 'var' && !this.find(f.o.n, sc))) {
      var arg = this.args(n.args, sc)[0];
      if (this.act.on) this.act[ACTIONS[name]](String(arg === undefined ? '' : arg));
      return undefined;
    }
    if (f.t === 'get') {
      var o = this.ev(f.o, sc);
      if ((o === null || o === undefined) && (f.opt || n.opt)) return undefined;
      return this.method(o, this.ev(f.k, sc), this.args(n.args, sc));
    }
    var fn = this.ev(f, sc);
    if (typeof fn !== 'function') {
      if (n.opt) return undefined;
      throw new Error('not a function');
    }
    return sized(fn.apply(null, this.args(n.args, sc)));
  };
  R.ev = function (n, sc) {
    this.tick(1);
    var self = this;
    var a;
    var b;
    switch (n.t) {
      case 'lit': return n.v;
      case 'var':
        a = this.find(n.n, sc);
        if (!a) throw new Error('unknown name ' + n.n);
        return a[n.n];
      case 'get':
        a = this.ev(n.o, sc);
        return (a === null || a === undefined) && n.opt ? undefined : this.get(a, this.ev(n.k, sc));
      case 'call': return this.call(n, sc);
      case 'cond': return this.ev(this.ev(n.c, sc) ? n.a : n.b, sc);
      case 'arr': return this.args(n.list, sc);
      case 'jsx': return { $el: n.n, sc: sc };
      case 'tpl':
        return sized(n.parts.map(function (p) { return String(self.ev(p, sc)); }).join(''));
      case 'obj':
        a = Object.create(null);
        n.props.forEach(function (p) {
          if (p[0]) a[String(self.ev(p[0], sc))] = self.ev(p[1], sc);
          else Object.assign(a, self.ev(p[1], sc));
        });
        return a;
      case 'fn':
        return function () {
          var s = scope(sc);
          for (var i = 0; i < n.params.length; i++) self.bind(n.params[i], arguments[i], s);
          if (n.body.t !== 'block') return self.ev(n.body, s);
          var r = self.block(n.body, s);
          return r ? r.v : undefined;
        };
      case 'un':
        a = this.ev(n.a, sc);
        return n.op === '!' ? !a : n.op === '-' ? -a : n.op === '+' ? +a : typeof a;
      case 'bin':
        a = this.ev(n.a, sc);
        if (n.op === '&&') return a ? this.ev(n.b, sc) : a;
        if (n.op === '||') return a ? a : this.ev(n.b, sc);
        if (n.op === '??') return a === null || a === undefined ? this.ev(n.b, sc) : a;
        b = this.ev(n.b, sc);
        switch (n.op) {
          case '+': return sized(a + b);
          case '-': return a - b;
          case '*': return a * b;
          case '/': return a / b;
          case '%': return a % b;
          case '**': return Math.pow(a, b);
          case '<': return a < b;
          case '>': return a > b;
          case '<=': return a <= b;
          case '>=': return a >= b;
          case '===': return a === b;
          case '!==': return a !== b;
          case '==': return a == b; // eslint-disable-line eqeqeq
          case '!=': return a != b; // eslint-disable-line eqeqeq
        }
    }
    throw new Error('cannot evaluate ' + n.t);
  };

  // ——— Drawing: an HTML string made only of the pieces below ———
  function esc(v) {
    return String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  function url(v) {
    v = String(v).trim();
    return /^https?:\/\/[^\s"<>\\]+$/i.test(v) || /^\/(?![/\\])[^\s"<>\\]*$/.test(v) ? v : '';
  }
  var TONE = {
    default: 'var(--text)', primary: 'var(--text)', secondary: 'var(--muted)', tertiary: 'color-mix(in srgb, var(--muted) 75%, transparent)',
    success: 'var(--ok)', warning: 'var(--warn)', danger: 'var(--danger)', info: 'var(--accent)', accent: 'var(--accent)'
  };
  var RAW_COLOR = /^(?:#[0-9a-f]{3,8}|(?:rgb|hsl)a?\([\d\s.,%/]+\)|[a-z]{3,24})$/i;
  function color(v) {
    v = String(v).trim();
    return own(TONE, v) ? TONE[v] : RAW_COLOR.test(v) ? v : '';
  }
  function backdrop(v) {
    v = String(v).trim();
    var m;
    if (v === 'surface') return 'var(--bg1)';
    if (v === 'surface-secondary') return 'color-mix(in srgb, var(--text) 5%, transparent)';
    if (v === 'surface-tertiary') return 'color-mix(in srgb, var(--text) 11%, transparent)';
    if ((m = /^(?:surface-)?(success|warning|danger|info|accent|primary|secondary)\b/.exec(v))) return 'color-mix(in srgb, ' + TONE[m[1]] + ' 15%, transparent)';
    if (/^(?:linear|radial)-gradient\([\w\s#%.,()-]+\)$/.test(v) && v.indexOf('url') < 0) return v;
    return RAW_COLOR.test(v) ? v : '';
  }
  /** Light or dark text for a background given as a plain color. */
  function themeOf(v) {
    var m = /#([0-9a-f]{6}|[0-9a-f]{3})\b/i.exec(String(v));
    if (!m) return '';
    var h = m[1].length === 3 ? m[1].replace(/./g, '$&$&') : m[1];
    var n = parseInt(h, 16);
    return 0.299 * (n >> 16) + 0.587 * (n >> 8 & 255) + 0.114 * (n & 255) > 150 ? 'light' : 'dark';
  }
  function size(v) {
    if (typeof v === 'number') return isFinite(v) ? v + 'px' : '';
    v = String(v).trim();
    if (/^-?[\d.]+$/.test(v)) return v + 'px';
    return /^(?:auto|0|-?[\d.]+(?:px|%|r?em|ch|vw|vh|fr))$/.test(v) || /^(?:calc|min|max|clamp)\([\d\s.,%a-z()*/+-]+\)$/.test(v) ? v : '';
  }
  /** Spacing: a number is a step of 4 pixels. */
  function space(v) {
    if (v !== null && typeof v === 'object') {
      var side = function (k, axis) { return space(own(v, k) ? v[k] : own(v, axis) ? v[axis] : 0) || '0'; };
      return [side('top', 'y'), side('right', 'x'), side('bottom', 'y'), side('left', 'x')].join(' ');
    }
    if (typeof v === 'number' || /^[\d.]+$/.test(String(v))) return Math.min(64, Number(v) * 4) + 'px';
    return String(v).trim().split(/\s+/).slice(0, 4).map(size).join(' ');
  }
  var RADIUS = { none: '0', '2xs': '2px', xs: '4px', sm: '6px', md: '8px', lg: '10px', xl: '14px', '2xl': '18px', '3xl': '24px', full: '999px' };
  var ALIGN = { start: 'flex-start', end: 'flex-end', center: 'center', baseline: 'baseline', stretch: 'stretch', between: 'space-between', around: 'space-around', evenly: 'space-evenly' };
  var TEXT_ALIGN = { start: 'start', left: 'start', center: 'center', end: 'end', right: 'end' };
  var FONT = { '3xs': '.65rem', '2xs': '.7rem', xs: '.78rem', sm: '.88rem', md: '1rem', lg: '1.12rem', xl: '1.3rem', '2xl': '1.6rem', '3xl': '2rem', '4xl': '2.4rem' };
  var WEIGHT = { normal: 400, regular: 400, medium: 500, semibold: 600, bold: 700 };
  var ICON = { '2xs': 10, xs: 12, sm: 14, md: 16, lg: 18, xl: 22, '2xl': 28, '3xl': 36 };
  function from(map, v) {
    return own(map, String(v)) ? map[String(v)] : '';
  }
  var STYLE = {
    gap: ['gap', space], padding: ['padding', space], radius: ['border-radius', function (v) { return from(RADIUS, v) || size(v); }],
    background: ['background', backdrop], color: ['color', color], width: ['width', size], height: ['height', size],
    minWidth: ['min-width', size], maxWidth: ['max-width', size], minHeight: ['min-height', size], maxHeight: ['max-height', size],
    align: ['align-items', from.bind(null, ALIGN)], justify: ['justify-content', from.bind(null, ALIGN)],
    textAlign: ['text-align', from.bind(null, TEXT_ALIGN)],
    weight: ['font-weight', function (v) { return from(WEIGHT, v) || (/^[1-9]00$/.test(v) ? v : ''); }],
    opacity: ['opacity', function (v) { return Number(v) >= 0 && Number(v) <= 1 ? Number(v) : ''; }],
    flex: ['flex', function (v) {
      if (Number(v) > 0) return Number(v) + ' 1 0';
      return /^[\d.]+ [\d.]+ [\w.%]+$/.test(v) ? v : '';
    }]
  };
  function style(a, keys, extra) {
    var out = extra ? [extra] : [];
    keys.split(' ').forEach(function (k) {
      if (a[k] === undefined || a[k] === null || a[k] === false || (typeof a[k] === 'object' && k !== 'padding')) return;
      var v = STYLE[k][1](a[k]);
      if (v !== '') out.push(STYLE[k][0] + ':' + v);
    });
    return out.length ? ' style="' + esc(out.join(';')) + '"' : '';
  }
  var FRAME = 'gap padding radius background color width height minWidth maxWidth minHeight maxHeight align justify flex textAlign opacity';
  var WORDS = 'color textAlign weight width opacity flex maxWidth';
  var SVG_ATTR = {};
  ('x y x1 y1 x2 y2 cx cy r rx ry dx dy d points width height fill stroke transform opacity offset orient id refX refY markerWidth markerHeight '
    + 'gradientUnits gradientTransform viewBox preserveAspectRatio fx fy markerUnits').split(' ').forEach(function (k) { SVG_ATTR[k] = k; });
  ('strokeWidth strokeDasharray strokeDashoffset strokeLinecap strokeLinejoin strokeOpacity fillOpacity fillRule fontSize fontWeight '
    + 'textAnchor dominantBaseline alignmentBaseline stopColor stopOpacity markerEnd markerStart markerMid letterSpacing').split(' ').forEach(function (k) {
    SVG_ATTR[k] = k.replace(/[A-Z]/g, function (c) { return '-' + c.toLowerCase(); });
  });

  function Drawing(run, tools, uid) {
    this.run = run;
    this.tools = tools;
    this.uid = uid;
    this.slots = [];
    this.on = [];
    this.bad = [];
    this.groups = 0;
  }
  var D = Drawing.prototype;
  D.slot = function (html) {
    return '\uE000' + (this.slots.push(html) - 1) + '\uE001';
  };
  D.fill = function (html) {
    var slots = this.slots;
    return html.replace(/<p>((?:\s|<br>|\uE000\d+\uE001)*)<\/p>/g, '$1').replace(/\uE000(\d+)\uE001/g, function (_, i) { return slots[i]; });
  };
  D.listen = function (fn) {
    return this.on.push(fn) - 1;
  };
  D.attrs = function (n, sc) {
    var out = {};
    for (var k in n.a) {
      try {
        out[k] = this.run.ev(n.a[k], sc);
      } catch (e) {
        this.bad.push(e.message);
      }
    }
    return out;
  };
  /** Children as Markdown source; elements are left out as numbered marks. mode: block, inline, row, svg */
  D.source = function (nodes, sc, mode, ctx) {
    var src = '';
    var self = this;
    function value(v) {
      if (v === null || v === undefined || typeof v === 'boolean' || typeof v === 'function') return;
      if (Array.isArray(v)) v.forEach(value);
      else if (typeof v === 'object') {
        if (v.$el) element(v.$el, v.sc, false);
      } else src += String(v).replace(/[\uE000\uE001]/g, '');
    }
    function element(n, s, soft) {
      if (EMPTY[n.name]) {
        src = src.replace(/[ \t]+$/, '');
        return;
      }
      var inl = mode === 'inline' || !!INLINE[n.name] || (soft && !!SOFT[n.name]);
      var html;
      try {
        html = self.element(n, s, inl, ctx);
      } catch (e) {
        if (!ctx.top) throw e;
        self.bad.push(e.message);
        html = window.AssistantMarkdown(plain(n.src), self.tools.linkify, self.tools.copyLabel);
      }
      src += mode === 'svg' || (inl && mode !== 'row') ? self.slot(html) : '\n\n' + self.slot(html) + '\n\n';
    }
    nodes.forEach(function (n, i) {
      if (n.t === 'text') {
        src += n.v.replace(/[\uE000\uE001]/g, '');
      } else if (n.t === 'el') {
        var before = nodes[i - 1];
        var after = nodes[i + 1];
        element(n, sc, !!((before && (before.t === 'expr' || (before.t === 'text' && /[^\s][^\n]*$/.test(before.v))))
          || (after && (after.t === 'expr' || (after.t === 'text' && /^[^\n]*[^\s]/.test(after.v))))));
      } else if (n.t === 'expr') {
        try {
          value(self.run.ev(n.e, sc));
        } catch (e) {
          self.bad.push(e.message);
          src += n.src;
        }
      } else if (n.t === 'decl') {
        if (!n.done) self.run.declare(n, sc);
      } else if (n.t === 'if') {
        src += self.source(self.run.ev(n.c, sc) ? n.kids : n.other, scope(sc), mode, ctx);
      } else if (n.t === 'each') {
        var list = self.run.ev(n.of, sc);
        list = Array.isArray(list) ? list : [];
        if (!list.length) src += self.source(n.other, sc, mode, ctx);
        list.forEach(function (v, j) {
          var s = scope(sc);
          self.run.tick(5);
          self.run.bind(n.pat, v, s);
          if (n.i) s.v[n.i] = j;
          src += self.source(n.kids, s, mode, ctx);
        });
      }
    });
    return src;
  };
  function dedent(src) {
    var lines = src.split('\n');
    var min = 99;
    lines.forEach(function (l, i) {
      if (i && l.trim() !== '' && l.charCodeAt(0) !== 0xE000) min = Math.min(min, /^[ \t]*/.exec(l)[0].length);
    });
    return lines.map(function (l, i) { return i ? l.slice(Math.min(min, /^[ \t]*/.exec(l)[0].length)) : l.trimStart(); }).join('\n');
  }
  D.block = function (nodes, sc, ctx) {
    var src = this.source(nodes, sc, 'block', ctx || {});
    return this.fill(window.AssistantMarkdown(ctx && ctx.top ? src : dedent(src), this.tools.linkify, this.tools.copyLabel));
  };
  D.inline = function (nodes, sc, ctx) {
    var src = this.source(nodes, sc, 'inline', ctx || {}).trim();
    if (/\n[ \t]*\n|(?:^|\n)[ \t]*(?:[-*+]|\d+[.)])[ \t]/.test(src)) {
      return this.fill(window.AssistantMarkdown(dedent(src), this.tools.linkify, this.tools.copyLabel));
    }
    return this.fill(window.AssistantMarkdown.inline(src.replace(/\s*\n\s*/g, ' '), this.tools.linkify));
  };
  /** Every line of text and every element is an item of its own. */
  D.row = function (nodes, sc, ctx) {
    var self = this;
    return this.source(nodes, sc, 'row', ctx || {}).split('\n').map(function (l) {
      l = l.trim();
      if (l === '') return '';
      return self.fill(/^\uE000\d+\uE001$/.test(l) ? l : '<span>' + window.AssistantMarkdown.inline(l, self.tools.linkify) + '</span>');
    }).join('');
  };
  D.icon = function (name, px, tone) {
    return '<svg class="ac-icon" width="' + px + '" height="' + px + '" aria-hidden="true"' + style({ color: tone }, 'color') + '><use href="'
      + esc(ICONS + '#' + String(name).replace(/[^a-z0-9-]/g, '')) + '"/></svg>';
  };
  D.options = function (v) {
    return (Array.isArray(v) ? v : []).slice(0, 200).map(function (o) {
      return o !== null && typeof o === 'object' ? { label: String(o.label === undefined ? o.value : o.label), value: o.value } : { label: String(o), value: o };
    });
  };
  function call(fn, v) {
    if (typeof fn === 'function') fn(v);
  }
  D.svg = function (n, sc) {
    var a = this.attrs(n, sc);
    var self = this;
    var attr = '';
    for (var k in a) {
      var v = a[k];
      if (!own(SVG_ATTR, k) || v === null || v === undefined || typeof v === 'object' || typeof v === 'function') continue;
      v = String(v).trim();
      if (k === 'id') {
        v = /^[\w-]+$/.test(v) ? self.uid + v : '';
      } else if (/^url\(\s*['"]?#([\w-]+)['"]?\s*\)$/.test(v)) {
        v = v.replace(/^url\(\s*['"]?#([\w-]+)['"]?\s*\)$/, 'url(#' + self.uid + '$1)');
      } else if (k === 'fill' || k === 'stroke' || k === 'stopColor') {
        v = color(v);
      } else if (!/^[\w\s.,%()+-]*$/.test(v)) {
        v = '';
      }
      if (v !== '') attr += (/^(?:fill|stroke|stop-color)$/.test(SVG_ATTR[k]) && v.indexOf('(') > 0 && v.indexOf('url') < 0)
        ? ' style="' + SVG_ATTR[k] + ':' + esc(v) + '"' : ' ' + SVG_ATTR[k] + '="' + esc(v) + '"';
    }
    var words = n.name === 'text' || n.name === 'tspan';
    var kids = this.source(n.kids, sc, 'svg', {});
    if (n.name === 'svg') {
      var w = /^\s*[\d.-]+[\s,]+[\d.-]+[\s,]+([\d.]+)/.exec(String(a.viewBox || ''));
      attr += ' class="ac-svg"' + (w ? ' style="max-width:' + Math.round(Math.max(120, w[1] * 1.45)) + 'px"' : '');
    }
    // Between shapes there may be only marks of other shapes; text belongs to <text>.
    kids = words ? esc(kids.replace(/\s+/g, ' ')) : (kids.match(/\uE000\d+\uE001/g) || []).join('');
    return '<' + n.name + attr + '>' + this.fill(kids) + '</' + n.name + '>';
  };
  function plainSvg(n) {
    return n.name === 'svg' || n.inSvg;
  }

  D.element = function (n, sc, inl, ctx) {
    this.run.tick(40);
    if (ctx.svg || plainSvg(n)) {
      mark(n.kids);
      return this.svg(n, sc);
    }
    var a = this.attrs(n, sc);
    var self = this;
    var tag = inl ? 'span' : 'div';
    var theme = a.theme === 'dark' || a.theme === 'light' ? a.theme : a.background ? themeOf(a.background) : '';
    var tint = (theme ? ' ac-' + theme : '') + (a.border ? ' ac-border' : '') + (a.clip ? ' ac-clip' : '') + (a.scrollable ? ' ac-scroll' : '');
    var press;
    switch (n.name) {
      case 'card':
        return '<div class="ac-card' + tint + '"' + style(a, FRAME) + '>' + this.block(n.kids, sc) + '</div>';
      case 'box':
      case 'col':
      case 'row':
      case 'pressable':
        if (a.size !== undefined && n.name === 'box') {
          a.width = a.width === undefined ? a.size : a.width;
          a.height = a.height === undefined ? a.size : a.height;
        }
        var row = n.name === 'row' || a.direction === 'row';
        press = n.name === 'pressable' && a.onClick ? ' role="button" tabindex="0" data-ac-click="' + this.listen(function () { call(a.onClick); }) + '"' : '';
        return '<div class="' + (row ? 'ac-row' : 'ac-box') + (press ? ' ac-press' : '') + (a.wrap ? ' ac-wrap' : '') + tint + '"' + press
          + style(a, FRAME, (a.size !== undefined || (a.width !== undefined && /px$|^\d/.test(size(a.width)) && !/%$/.test(size(a.width)))) && a.flex === undefined ? 'flex-shrink:0' : '')
          + '>' + (row ? this.row(n.kids, sc) : this.block(n.kids, sc)) + '</div>';
      case 'form':
        var submit = this.submit;
        this.submit = a.onSubmit;
        var form = '<div class="ac-box"' + style(a, FRAME) + '>' + this.block(n.kids, sc) + '</div>';
        this.submit = submit;
        return form;
      case 'grid':
        var cols = a.columns === undefined ? 2 : a.columns;
        var gap = a.gap === undefined ? '8px' : space(a.gap);
        var count = Math.min(24, Math.floor(Number(cols)));
        var tpl = count > 0
          ? 'repeat(' + (count > 4 ? count : 'auto-fit') + ',minmax(' + (count > 4 ? '0' : 'max(76px,calc((100% - ' + (count - 1) + ' * ' + gap + ') / ' + count + ' - 1px))') + ',1fr))'
          : /^[\w\s.%(),-]+$/.test(String(cols)) && String(cols).indexOf('url') < 0 ? String(cols) : '1fr';
        return '<div class="ac-grid' + tint + '"' + style(a, 'padding radius background color width align', 'grid-template-columns:' + tpl + ';gap:' + gap) + '>'
          + this.block(n.kids, sc) + '</div>';
      case 'grid-item':
        return '<div class="ac-cell' + tint + '"' + style(a, 'gap padding radius background color align justify', Number(a.span) > 1 ? 'grid-column:span ' + Math.floor(Number(a.span)) : '')
          + '>' + this.block(n.kids, sc) + '</div>';
      case 'title':
      case 'text':
      case 'caption':
      case 'label':
        var font = from(FONT, a.size);
        return '<' + tag + ' class="ac-' + n.name + (a.tabularNums ? ' ac-nums' : '') + (a.preserveWhitespace ? ' ac-pre' : '') + (a.lineThrough ? ' ac-done' : '') + '"'
          + style(a, WORDS, font ? 'font-size:' + font : '') + '>' + this.inline(n.kids, sc) + '</' + tag + '>';
      case 'underline':
      case 'u':
        return '<u>' + this.inline(n.kids, sc) + '</u>';
      case 'strong':
      case 'b':
        return '<b>' + this.inline(n.kids, sc) + '</b>';
      case 'em':
      case 'i':
        return '<i>' + this.inline(n.kids, sc) + '</i>';
      case 'br': return '<br>';
      case 'divider': return '<div class="ac-divider"' + style({ background: a.color === 'subtle' ? undefined : a.color }, 'background') + '></div>';
      case 'spacer': return '<div class="ac-spacer"' + (a.minSize !== undefined ? ' style="min-width:' + esc(space(a.minSize)) + '"' : '') + '></div>';
      case 'badge':
        return '<span class="ac-badge"' + style({ color: a.color, background: a.background || a.color }, 'color background') + '>' + this.inline(n.kids, sc) + '</span>';
      case 'icon':
        return this.icon(a.name, from(ICON, a.size) || Math.min(96, Math.max(8, parseFloat(a.size) || 16)), a.color);
      case 'favicon':
        return this.icon('globe', 16, 'secondary');
      case 'button':
        var done = a.onClick || (a.submit ? this.submit : null);
        return '<button type="button" class="ac-btn is-' + (/^(?:outline|ghost|soft)$/.test(a.variant) ? a.variant : a.color === 'secondary' ? 'outline' : 'solid')
          + (/^(?:xs|2xs|sm)$/.test(a.size) ? ' is-small' : '') + (a.block ? ' is-block' : '') + '"' + (a.disabled ? ' disabled' : '')
          + style({ color: /^(?:danger|success|warning)$/.test(a.color) ? a.color : undefined }, 'color')
          + ' data-ac-click="' + this.listen(function () { call(done); }) + '">' + this.inline(n.kids, sc) + '</button>';
      case 'checkbox':
        return '<label class="ac-check' + (a.lineThrough ? ' ac-done' : '') + '"><input type="checkbox"' + (a.checked ? ' checked' : '') + (a.disabled ? ' disabled' : '')
          + ' data-ac-in="' + this.listen(function (el) { call(a.onChange, el.checked); }) + '"><div class="ac-box">' + (n.kids.length ? this.block(n.kids, sc) : esc(a.label || '')) + '</div></label>';
      case 'slider':
        var min = Number(a.min) || 0;
        var max = a.max === undefined ? 100 : Number(a.max);
        var val = Math.min(max, Math.max(min, Number(a.value) || 0));
        var part = function (v) { return max > min ? Math.round((v - min) / (max - min) * 1000) / 10 : 0; };
        var marks = this.options(a.marks);
        return '<div class="ac-slider"><input type="range" min="' + min + '" max="' + max + '" step="' + (Number(a.step) || 1) + '" value="' + val + '" style="--ac-part:' + part(val) + '%"'
          + (a.disabled ? ' disabled' : '') + ' aria-label="' + esc(a.label || '') + '" data-ac-in="' + this.listen(function (el) { call(a.onChange, Number(el.value)); }) + '">'
          + (marks.length ? '<div class="ac-marks">' + marks.map(function (m) { return '<span style="left:' + part(Number(m.value)) + '%">' + esc(m.label) + '</span>'; }).join('') + '</div>' : '') + '</div>';
      case 'input':
        var type = /^(?:date|time|email|tel|url|month|datetime-local)$/.test(a.inputType || a.type) ? a.inputType || a.type : 'text';
        var num = (a.inputType || a.type) === 'number';
        return '<input class="ac-input" type="' + type + '"' + (num ? ' inputmode="decimal"' : '') + ' value="' + esc(a.value === undefined || a.value === null ? '' : a.value) + '"'
          + (a.placeholder ? ' placeholder="' + esc(a.placeholder) + '"' : '') + (a.disabled ? ' disabled' : '')
          + ' data-ac-in="' + this.listen(function (el) { call(a.onChange, num ? el.value.replace(/\s/g, '').replace(',', '.') : el.value); }) + '">';
      case 'textarea':
        return '<textarea class="ac-input" rows="' + Math.min(20, Math.max(2, Number(a.rows) || 3)) + '"' + (a.placeholder ? ' placeholder="' + esc(a.placeholder) + '"' : '')
          + ' data-ac-in="' + this.listen(function (el) { call(a.onChange, el.value); }) + '">\n' + esc(a.value === undefined || a.value === null ? '' : a.value) + '</textarea>';
      case 'select':
        var opts = this.options(a.options);
        return '<select class="ac-input" data-ac-in="' + this.listen(function (el) { if (opts[el.value]) call(a.onChange, opts[el.value].value); }) + '">'
          + opts.map(function (o, i) { return '<option value="' + i + '"' + (o.value === a.value ? ' selected' : '') + '>' + esc(o.label) + '</option>'; }).join('') + '</select>';
      case 'segmented-control':
        return '<div class="ac-seg" role="group">' + this.options(a.options).map(function (o) {
          return '<button type="button" aria-pressed="' + (o.value === a.value) + '" data-ac-click="' + self.listen(function () { call(a.onChange, o.value); }) + '">' + esc(o.label) + '</button>';
        }).join('') + '</div>';
      case 'radio-group':
        return '<div class="' + (a.direction === 'row' ? 'ac-row ac-wrap' : 'ac-box') + '" role="radiogroup">'
          + this[a.direction === 'row' ? 'row' : 'block'](n.kids, sc, { radio: { a: a, name: this.uid + 'r' + (++this.groups) } }) + '</div>';
      case 'radio':
        var g = ctx.radio || { a: a, name: this.uid + n.id };
        return '<label class="ac-check"><input type="radio" name="' + g.name + '"' + (ctx.radio && g.a.value === a.value ? ' checked' : '')
          + ' data-ac-in="' + this.listen(function () { call(g.a.onChange, a.value); }) + '"><div>' + (n.kids.length ? this.inline(n.kids, sc) : esc(a.label || a.value)) + '</div></label>';
      case 'list':
        return '<div class="ac-list' + (a.connector ? ' ac-linked' : '') + '"' + style(a, 'gap') + '>' + this.block(n.kids, sc, { list: { marker: a.marker, n: 0 } }) + '</div>';
      case 'list-item':
        var l = ctx.list || { n: 0 };
        var mk = a.marker === undefined ? l.marker : a.marker;
        l.n++;
        mk = mk === 'number' ? String(l.n) : mk === 'none' ? null : mk && mk.$el ? this.element(mk.$el, mk.sc, true, {}) : typeof mk === 'string' && mk.length < 4 ? esc(mk) : '•';
        return '<div class="ac-item">' + (mk === null ? '' : '<span class="ac-mark">' + mk + '</span>') + '<div class="ac-box">' + this.block(n.kids, sc) + '</div></div>';
      case 'table':
        return '<div class="ac-scroll"><table class="ac-table">' + this.block(n.kids, sc, { table: true }) + '</table></div>';
      case 'table-row':
        return '<tr>' + this.block(n.kids, sc, { head: !!a.header }) + '</tr>';
      case 'table-cell':
        var cell = ctx.head || a.header ? 'th' : 'td';
        return '<' + cell + style({ width: a.width, textAlign: a.align || a.textAlign }, 'width textAlign') + '>' + this.inline(n.kids, sc) + '</' + cell + '>';
      case 'Link':
        var href = url(a.url || a.href || '');
        var label = esc(a.title || a.url || '');
        return href ? '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer">' + label + '</a>' : label;
      case 'Entity':
        return esc(a.value || a.name || '');
      case 'AsyncImage':
      case 'AsyncImageGroup':
        return [].concat(a.query || []).map(function (q) { return '<div class="ac-image">' + self.icon('image', 16) + '<span>' + esc(q) + '</span></div>'; }).join('');
      case 'Chart':
        var ch = a.content || {};
        var lines = (Array.isArray(ch.series) ? ch.series : []).slice(0, 12);
        return '<div class="ac-scroll"><table class="ac-table"><tr><th></th>' + lines.map(function (x) { return '<th>' + esc(x.label || x.dataKey) + '</th>'; }).join('') + '</tr>'
          + (Array.isArray(ch.data) ? ch.data : []).slice(0, 400).map(function (d) {
            return '<tr><td>' + esc(d[ch.xKey]) + '</td>' + lines.map(function (x) { return '<td>' + esc(d[x.dataKey]) + esc(x.valueSuffix || '') + '</td>'; }).join('') + '</tr>';
          }).join('') + '</table></div>';
      case 'WritingBlock':
        var raw = dedent(n.raw || '').trim();
        var head = [a.title, a.subject, a.recipient].filter(Boolean).map(esc).join(' · ');
        return '<div class="ac-note"><div class="ac-row"><span class="ac-caption">' + head + '</span><div class="ac-spacer"></div><button type="button" class="ac-btn is-ghost is-small" data-ac-click="'
          + this.listen(function (el) { self.tools.copy(raw, el); }) + '">' + esc(this.tools.copyLabel) + '</button></div>'
          + window.AssistantMarkdown(raw, this.tools.linkify, this.tools.copyLabel) + '</div>';
    }
    return '';
  };
  /** Everything inside <svg> is drawn as a shape, whatever block it sits in. */
  function mark(nodes) {
    nodes.forEach(function (n) {
      if (n.t === 'el') n.inSvg = true;
      if (n.kids) mark(n.kids);
      if (n.other) mark(n.other);
    });
  }

  /** The same text without markup: when a card cannot be drawn. */
  function plain(text) {
    var out = '';
    var depth = 0;
    text = String(text).replace(/<\/(?:card|box|row|col|grid|grid-item|title|text|caption|label|list-item|table-row)>|<br\s*\/?>/g, '\n');
    text = text.replace(/<\/?([A-Za-z][\w-]*)(?:"[^"]*"|\{(?:[^{}]|\{[^{}]*\})*\}|[^<>"{}])*>/g, function (m, name) { return KNOWN[name] || SVG[name] ? ' ' : m; });
    for (var i = 0; i < text.length; i++) {
      if (text[i] === '{') depth++;
      if (!depth) out += text[i];
      if (text[i] === '}' && depth) depth--;
    }
    return out.replace(/[ \t]+/g, ' ').replace(/\s*\n\s*\n\s*/g, '\n\n').trim();
  }

  /** Variables are declared for the whole message, wherever the line stands (except inside blocks). */
  function declareAll(nodes, run, sc, bad) {
    nodes.forEach(function (n) {
      if (n.t === 'decl') {
        n.done = true;
        try {
          run.declare(n, sc);
        } catch (e) {
          bad.push(e.message);
        }
      } else if (n.t === 'el') {
        declareAll(n.kids, run, sc, bad);
      }
    });
  }

  /** Bring the drawn nodes to the new state without replacing them: a slider keeps being dragged, a field keeps its cursor. */
  function morph(a, b) {
    var x = a.firstChild;
    var y = b.firstChild;
    while (y) {
      var nx = x ? x.nextSibling : null;
      var ny = y.nextSibling;
      if (!x) {
        a.appendChild(y);
      } else if (x.nodeType !== y.nodeType || x.nodeName !== y.nodeName) {
        a.replaceChild(y, x);
      } else if (x.nodeType === 3) {
        if (x.nodeValue !== y.nodeValue) x.nodeValue = y.nodeValue;
      } else if (x.nodeType === 1) {
        Array.from(x.attributes).forEach(function (t) { if (!y.hasAttribute(t.name)) x.removeAttribute(t.name); });
        Array.from(y.attributes).forEach(function (t) { if (x.getAttribute(t.name) !== t.value) x.setAttribute(t.name, t.value); });
        var want = y.value;
        morph(x, y);
        if (/^(?:INPUT|TEXTAREA|SELECT)$/.test(x.nodeName)) {
          if (x.type === 'checkbox' || x.type === 'radio') x.checked = y.checked;
          else if (x.value !== want && !(x === document.activeElement && x.inputMode === 'decimal' && x.value.replace(/\s/g, '').replace(',', '.') === want)) x.value = want;
        }
      }
      x = nx;
      y = ny;
    }
    while (x) {
      var next = x.nextSibling;
      a.removeChild(x);
      x = next;
    }
  }

  var uids = 0;
  /** A message with cards: draw() returns HTML for the current state. */
  function Message(text, tools) {
    var tree = new Parser(String(text).replace(/\r/g, '')).nodes();
    var state = new Map();
    var uid = 'ac' + (++uids) + '-';
    this.act = tools.act;
    this.on = [];
    this.bad = [];
    this.draw = function () {
      var run = new Runner(state, tools.act);
      var d = new Drawing(run, tools, uid);
      var sc = scope(null);
      declareAll(tree, run, sc, d.bad);
      var html = d.block(tree, sc, { top: true });
      this.on = d.on;
      this.bad = d.bad;
      this.run = run;
      return html;
    };
  }

  function copyText(text, el) {
    if (!navigator.clipboard) return;
    navigator.clipboard.writeText(text).then(function () {
      if (!el) return;
      var was = el.textContent;
      el.textContent = '✓';
      setTimeout(function () { el.textContent = was; }, 1500);
    });
  }

  /** Draw an answer with cards into `body`. false = there is no card markup in the text. */
  function mount(body, text, linkify, copyLabel) {
    if (!TRIGGER.test(text)) return false;
    var pressed = null;
    var act = {
      on: false,
      dirty: false,
      copy: function (v) { copyText(v, pressed); },
      open: function (v) { if (url(v)) window.open(url(v), '_blank', 'noopener,noreferrer'); },
      // The text only gets into the input field: a person sees what is sent and sends it.
      send: function (v) { body.dispatchEvent(new CustomEvent('assistant:draft', { bubbles: true, detail: { text: v.slice(0, 4000) } })); }
    };
    var msg;
    try {
      msg = new Message(text, { linkify: linkify, copyLabel: copyLabel, copy: copyText, act: act });
      body.innerHTML = msg.draw();
    } catch (e) {
      body.innerHTML = window.AssistantMarkdown(plain(text), linkify, copyLabel);
      return true;
    }
    var waiting = false;
    function redraw() {
      waiting = false;
      var next = document.createElement('div');
      try {
        next.innerHTML = msg.draw();
      } catch (e) {
        return;
      }
      morph(body, next);
    }
    function fire(attr, ev) {
      var el = ev.target.closest ? ev.target.closest('[' + attr + ']') : null;
      if (!el || !body.contains(el) || el.disabled) return false;
      var fn = msg.on[Number(el.getAttribute(attr))];
      if (!fn) return false;
      act.on = true;
      pressed = el;
      msg.run.steps = 0;
      try {
        fn(el);
      } catch (e) {
        /* a mistake in the card must not break the page */
      }
      act.on = false;
      // A field without a handler returns to the value of the card.
      if ((act.dirty || attr === 'data-ac-in') && !waiting) {
        waiting = true;
        requestAnimationFrame(redraw);
      }
      act.dirty = false;
      return true;
    }
    body.addEventListener('click', function (ev) { fire('data-ac-click', ev); });
    body.addEventListener('input', function (ev) { fire('data-ac-in', ev); });
    body.addEventListener('keydown', function (ev) {
      if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.getAttribute('role') === 'button' && fire('data-ac-click', ev)) ev.preventDefault();
    });
    return true;
  }

  window.AssistantCards = { mount: mount, plain: plain, Message: Message, has: function (t) { return TRIGGER.test(t); } };
})();
