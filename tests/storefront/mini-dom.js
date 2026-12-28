// Un navegador de mentira, chiquito, para correr resources/storefront/cargador.js ENTERO en node (sin instalar nada): lo justo
// del DOM que usa el formulario. No mide ni pinta: lo que se ve se decide con hidden (el paso 2 se esconde con CSS).
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

const FILE = process.env.CARGADOR || new URL('../../resources/storefront/cargador.js', import.meta.url);

class Node {
  constructor(tag, text) {
    this.tag = tag; this.childNodes = []; this.parentNode = null; this.attrs = {}; this.on = {}; this.style = {}; this.data = text || '';
    this.checkedNow = undefined; this.valueNow = undefined;
    const node = this;
    this.classList = {
      list: () => node.className.split(/\s+/).filter(Boolean),
      contains(c) { return this.list().includes(c); },
      add(c) { if (!this.contains(c)) node.className = [...this.list(), c].join(' '); },
      remove(c) { node.className = this.list().filter((x) => x !== c).join(' '); },
      toggle(c, on) { const want = on === undefined ? !this.contains(c) : !!on; if (want) this.add(c); else this.remove(c); return want; },
    };
  }
  get tagName() { return this.tag.toUpperCase(); }
  get className() { return this.attrs.class || ''; }
  set className(v) { this.attrs.class = String(v); }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  removeAttribute(k) { delete this.attrs[k]; }
  get children() { return this.childNodes.filter((n) => n.tag !== '#text'); }
  get firstChild() { return this.childNodes[0] || null; }
  get lastChild() { return this.childNodes.at(-1) || null; }
  get nextSibling() { const l = this.parentNode ? this.parentNode.childNodes : []; return l[l.indexOf(this) + 1] || null; }
  get parentElement() { return this.parentNode; }
  insertBefore(n, ref) {
    if (n.parentNode) n.parentNode.removeChild(n);
    const at = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    if (at < 0) throw new Error('insertBefore: no está');
    this.childNodes.splice(at, 0, n); n.parentNode = this;
    return n;
  }
  appendChild(n) { return this.insertBefore(n, null); }
  removeChild(n) { const at = this.childNodes.indexOf(n); if (at < 0) throw new Error('removeChild: no está'); this.childNodes.splice(at, 1); n.parentNode = null; return n; }
  replaceChild(n, old) { this.insertBefore(n, old); this.removeChild(old); return old; }
  get nodeValue() { return this.data; }
  set nodeValue(v) { this.data = String(v); }
  get textContent() { return this.tag === '#text' ? this.data : this.childNodes.map((n) => n.textContent).join(''); }
  set textContent(v) {
    if (this.tag === '#text') { this.data = String(v); return; }
    this.childNodes.forEach((n) => { n.parentNode = null; });
    this.childNodes = [];
    if (String(v ?? '') !== '') this.appendChild(new Node('#text', String(v)));
  }
  set innerHTML(v) { this.textContent = String(v).replace(/<[^>]*>/g, '').replace(/&quot;/g, '"').replace(/&amp;/g, '&'); }
  get innerHTML() { return this.textContent; }
  *all() { for (const n of this.children) { yield n; yield* n.all(); } }
  matches(sel) {
    return sel.split(',').some((one) => {
      const m = /^([a-z0-9]*)((?:\.[\w-]+)*)(?:\[([\w-]+)="([^"]*)"\])?$/i.exec(one.trim());
      if (!m) throw new Error('selector: ' + sel);
      return (!m[1] || m[1] === this.tag) && m[2].split('.').filter(Boolean).every((c) => this.classList.contains(c)) && (!m[3] || this.getAttribute(m[3]) === m[4]);
    });
  }
  querySelectorAll(sel) { return [...this.all()].filter((n) => n.matches(sel)); }
  querySelector(sel) { for (const n of this.all()) if (n.matches(sel)) return n; return null; }
  get options() { return this.querySelectorAll('option'); }
  get selectedIndex() { return this.options.findIndex((o) => o === this.picked()); }
  picked() { return this.pick && this.options.includes(this.pick) ? this.pick : this.pick === null ? null : this.options[0] || null; }
  get text() { return this.textContent; }
  get value() {
    if (this.tag === 'select') { const o = this.picked(); return o ? o.value : ''; }
    if (this.tag === 'option') return this.getAttribute('value') ?? this.textContent;
    return this.valueNow ?? this.getAttribute('value') ?? '';
  }
  set value(v) { if (this.tag === 'select') this.pick = this.options.find((o) => o.value === String(v)) || null; else this.valueNow = String(v); }
  get checked() { return this.checkedNow ?? 'checked' in this.attrs; }
  set checked(v) { this.checkedNow = !!v; }
  addEventListener(name, fn) { (this.on[name] ||= []).push(fn); }
  fire(name) { (this.on[name] || []).slice().forEach((fn) => fn({ type: name, preventDefault() {}, target: this })); }
  focus() { this.focused = true; }
  select() {}
  scrollIntoView() {}
  getContext() { return { fillRect() {}, drawImage() {} }; }
  toDataURL() { return 'data:image/jpeg;base64,' + 'A'.repeat(200); }
}
for (const k of ['hidden', 'disabled']) {
  Object.defineProperty(Node.prototype, k, { get() { return k in this.attrs; }, set(v) { if (v) this.attrs[k] = ''; else delete this.attrs[k]; } });
}

export const tick = (ms = 0) => new Promise((ok) => setTimeout(ok, ms));

// Abre una página con el formulario. answer(ruta, cuerpo) contesta como el servidor: [código, objeto], null (sin red) o una promesa
// de eso (una respuesta lenta).
// load(env) contesta la carga del formulario en vez de config (igual que answer; el env, para avisar que se va de la página); con
// waitLoad, los 4 segundos de esa carga sí pasan.
// Las esperas cortas (los 3,5 segundos de la firma) corren enseguida; las de 4 segundos o más, nunca
export async function open(config, { answer = () => null, storage = new Map(), preview = false, step = '', search = '', hash = '', load = null, shopify = null, waitLoad = false } = {}) {
  const body = new Node('body'), head = new Node('head'), html = new Node('html');
  html.appendChild(head); html.appendChild(body);
  const mount = body.appendChild(new Node('div'));
  mount.setAttribute('id', 'nuviora-pedido');
  const script = body.appendChild(new Node('script'));
  script.src = 'https://api.test/tienda/cargador.js?p=77';
  if (preview) script.setAttribute('data-prueba', '1');
  if (step) script.setAttribute('data-paso', step);
  const beacons = [], calls = [], docOn = {}, winOn = {};
  let clock = 0;
  class Clock extends Date { constructor(...a) { if (a.length) super(...a); else super(Date.now() + clock); } static now() { return Date.now() + clock; } }
  const env = {
    document: { body, head, documentElement: html, readyState: 'complete', visibilityState: 'visible', cookie: '', referrer: '', currentScript: script,
      createElement: (t) => new Node(t), createTextNode: (t) => new Node('#text', t), getElementById: (id) => [...html.all()].find((n) => n.getAttribute('id') === id) || null,
      querySelectorAll: (s) => { try { return html.querySelectorAll(s); } catch { return []; } }, querySelector: () => null,
      addEventListener: (n, fn) => (docOn[n] ||= []).push(fn), getElementsByTagName: () => [script] },
    location: { search, hash, href: 'https://tienda.test/p' + search, origin: 'https://tienda.test', pathname: '/p', host: 'tienda.test' },
    history: { state: null, pushState(s) { this.state = s; }, replaceState(s) { this.state = s; }, back() { this.state = null; } },
    localStorage: { getItem: (k) => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, String(v)), removeItem: (k) => storage.delete(k), key: (i) => [...storage.keys()][i] ?? null, get length() { return storage.size; } },
    navigator: { sendBeacon: (url, b) => { beacons.push([url, JSON.parse(b.text)]); return true; } },
    Blob: class { constructor(p) { this.text = p.join(''); } },
    fetch: (url, o) => {
      const path = String(url).replace('https://api.test', '');
      const sent = o && o.body ? JSON.parse(o.body) : null;
      calls.push([path, sent]);
      const a = path.startsWith('/tienda/productos/') ? (load ? load(env) : [200, structuredClone(config)]) : answer(path, sent);
      const reply = (x) => (x ? Promise.resolve({ ok: x[0] < 400, status: x[0], json: () => Promise.resolve(structuredClone(x[1])) }) : Promise.reject(new TypeError('red')));
      return a && a.then ? a.then(reply) : reply(a);
    },
    setTimeout: (fn, ms) => { if (ms >= 4000 && !(waitLoad && ms === 4000)) return 0; return setTimeout(() => { if (ms > 0) clock += ms; fn(); }, 0); },
    clearTimeout, setInterval: () => 0, clearInterval() {}, getComputedStyle: () => ({ boxShadow: 'x', borderTopWidth: '1px' }), Date: Clock, console,
    URL: Object.assign(class extends URL {}, { createObjectURL: () => 'blob:1', revokeObjectURL() {} }),
    Image: class { constructor() { this.naturalWidth = 800; this.naturalHeight = 1200; } set src(v) { setTimeout(() => this.onload && this.onload(), 0); } },
    addEventListener: (n, fn) => (winOn[n] ||= []).push(fn), removeEventListener: (n, fn) => { winOn[n] = (winOn[n] || []).filter((x) => x !== fn); },
    fireWindow: (n) => (winOn[n] || []).slice().forEach((fn) => fn({ type: n })), ...(shopify ? { Shopify: shopify } : {}),
  };
  env.window = env; env.top = env; env.__NUVIORA_BASE__ = 'https://api.test';
  vm.runInNewContext(readFileSync(FILE, 'utf8'), env, { filename: 'cargador.js' });
  for (let i = 0; i < 4; i++) await tick();
  return { mount, html, calls, beacons, storage, env, docOn, winOn, tick };
}
