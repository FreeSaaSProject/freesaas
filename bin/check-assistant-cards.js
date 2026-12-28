#!/usr/bin/env node
/* Cards in assistant answers (modules/assistant/assets/js/cards.js): hostile markup, limits, live controls. Run: node bin/check-assistant-cards.js */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const dir = path.join(__dirname, '../modules/assistant/assets/js/');
const win = {};
const box = vm.createContext({ window: win, document: { currentScript: { src: 'https://x/js/cards.js' }, addEventListener() {} }, navigator: {} });
for (const f of ['markdown.js', 'cards.js']) vm.runInContext(fs.readFileSync(dir + f, 'utf8'), box, { filename: f });
const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const link = (s) => esc(s).replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
const mk = (text, act) => new win.AssistantCards.Message(text, { linkify: link, copyLabel: 'Copy', copy() {}, act });
let failed = 0;
function t(name, src, test) {
  const act = { on: false, sent: [], opened: [], copy() {}, open(v) { this.opened.push(v); }, send(v) { this.sent.push(v); } };
  const start = Date.now();
  let ok = false;
  let html = '';
  try {
    const m = mk(src, act);
    html = m.draw();
    ok = test(html, m, act) && Date.now() - start < 2000;
  } catch (e) {
    html = e.message;
  }
  if (!ok) failed++;
  console.log((ok ? 'OK   ' : 'FAIL ') + name + (ok ? '' : ': ' + html.slice(0, 300)));
}
const clean=h=>!/<script|onerror|onload|javascript:|<img|<iframe|<foreignObject|<animate|<a [^>]*href="(?!https?:|\/)/i.test(h.replace(/&lt;[^&]*/g,''));
t('script in text','<card><script>alert(1)</script><img src=x onerror=alert(1)></card>',clean);
t('html from expression','<card>{"<img src=x onerror=alert(1)>"}</card>',clean);
t('attr break','<card background=\'red" onload="alert(1)\'><badge color={"x\\" onload=\\"a"}>a</badge></card>',h=>!/ onload=/.test(h));
t('style injection','<box background="red;position:fixed;top:0" width="1px;position:fixed" padding="url(x)">x</box>',h=>!/position/.test(h));
t('background url','<box background="url(https://evil/x)"/><box background="linear-gradient(url(//e/x),red)">x</box>',h=>!/evil|url\(/.test(h));
t('svg','<svg viewBox="0 0 1 1" onload="alert(1)"><foreignObject><b>x</b></foreignObject><rect fill="url(https://e/x)" onclick="a"/><use href="//e"/><path d="M0 0\\" onload=\\"x"/></svg>',h=>!/onload=|onclick|<foreignObject|url\(|<use/.test(h));
t('constructor','<card>{"a".constructor.constructor("return 1")()} {[].constructor} {({}).__proto__} {Math.constructor} {(x=>x).constructor("alert(1)")()} {Object.getPrototypeOf(1)} {Object.assign({},1)}</card>',(h,m)=>m.bad.length>=4&&!/native|function/.test(h));
t('globals','<card>{window.location} {document.cookie} {fetch("/x")} {eval("1")} {globalThis}</card>',(h,m)=>m.bad.length===5);
t('proto in object','<card>{({"__proto__":{a:1}}).a}</card>',h=>!/>1</.test(h));
t('endless map','{@body const a=Array.from({length:9000})}<card>{a.map(x=>a.map(y=>a.map(z=>1)))}</card>',(h,m)=>m.bad.length>0);
t('string bomb','<card>{"a".repeat(1e9)} {"a".padStart(1e9)} {Array(1e9)} {"aaaaaaaaaa".split("").reduce((s,x)=>s+s,"abcdefghijabcdefghijabcdefghijabcdefghij".repeat(100))}</card>',(h,m)=>m.bad.length>=4);
t('recursion','{@body const f=n=>f(n+1)}<card>{f(1)}</card>',(h,m)=>m.bad.length>0);
t('deep nesting','<box>'.repeat(3000)+'x',h=>true);
t('each bomb','{@body const a=Array.from({length:5000})}<card>{#each a as x}{#each a as y}<box>1</box>{/each}{/each}</card>',(h, m) => m.bad.length > 0);
t('no action while drawing','<card>{lib.openUrl("https://e")}{sendMessage("x")}</card>',(h,m,a)=>!a.opened.length&&!a.sent.length);
t('link scheme','<Link url="javascript:alert(1)" title="x"/><Link url="//evil" title="y"/>',h=>!/href/.test(h));
t('slider','{@body const [a,setA]=useState(5)}\n{@body const s=a*1000}\n<card><slider min={0} max={10} value={a} onChange={setA}/>**{s.toLocaleString("ru-RU")} ₽**</card>',(h,m,a)=>{a.on=true;m.on[0]({value:'7'});a.on=false;const h2=m.draw();return /5\s000/.test(h)&&/7\s000/.test(h2)&&/value="7"/.test(h2)});
t('button','{@body const [d,setD]=useState([1])}<card><button onClick={()=>{setD(o=>[...o,2]);sendMessage("n "+d.length)}}>Go</button>{d.length}</card>',(h,m,a)=>{a.on=true;m.on[0]({});a.on=false;return a.sent[0]==='n 1'&&/2<\/p>/.test(m.draw())});
t('radio groups in a loop','{@body const v=[0,1]}<card>{#each v as x}<radio-group value={x}><radio value={0}>a</radio><radio value={1}>b</radio></radio-group>{/each}</card>',(h)=>new Set(h.match(/name="[^"]+"/g)).size===2&&(h.match(/ checked/g)||[]).length===2);
t('code kept','```\n<card>{x}</card>\n```\n<card>a `{b}` c</card>',h=>/&lt;card&gt;\{x\}/.test(h)&&/<code>\{b\}/.test(h));
t('unclosed','<card><row>a **b**\n<caption>c',h=>/ac-caption/.test(h));
t('not markup','a < b, {x}, <Foo>, 5 <text',h=>/&lt; b, \{x\}, &lt;Foo&gt;/.test(h));
process.exit(failed ? 1 : 0);
