// La estética (dueño, 22/12/2026): «Copiar los colores de mi landing» y la tarjeta del formulario. Toma de
// resources/storefront/cargador.js las cuentas de los colores y las corre con páginas de mentira, sin navegador:
//   node --test tests/storefront/colores.test.js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(process.env.CARGADOR || new URL('../../resources/storefront/cargador.js', import.meta.url), 'utf8');
function cut(from, to) {
  const a = src.indexOf(from);
  const b = src.indexOf(to, a);
  assert.ok(a > 0 && b > a, 'no encontré ' + from.trim());
  return src.slice(a, b);
}
const block = cut('  /* ---------- los colores: cuentas', '  if (readColors()) return;');
const c = new Function(`${block}; return { parseColor, toHex, contrast, lum, vivid, mainColor, palette, landingFont, landingDesign };`)();
const KEYS = ['title', 'button', 'button_text', 'background', 'text', 'label', 'border', 'field_icon_bg', 'offer_selected', 'offer_selected_bg', 'badge',
  'badge_text', 'summary_bg', 'express_bg', 'express_border', 'error'];

const text = (color, chars = 40, size = 16, weight = 400, strong = false) => ({ kind: 'text', color, chars, size, weight, strong });
const fill = (color, area, strong = false) => ({ kind: 'fill', color, area, strong });

function readableAll(p) {
  assert.deepEqual(Object.keys(p).sort(), [...KEYS].sort());
  for (const k of KEYS) assert.match(p[k], /^#[0-9A-F]{6}$/, k);
  for (const back of [p.background, p.summary_bg, p.offer_selected_bg, p.express_bg]) {
    for (const k of ['title', 'text', 'label', 'offer_selected']) assert.ok(c.contrast(p[k], back) >= 4.5, `${k} ${p[k]} sobre ${back}`);
  }
  assert.ok(c.contrast(p.error, p.background) >= 4.5, 'los errores se leen');
  assert.ok(c.contrast(p.button_text, p.button) >= 4.5);
  assert.ok(c.contrast(p.badge_text, p.badge) >= 4.5);
}

test('Cervimax: el azul de sus títulos y etiquetas, letra blanca en el botón, cajas azul claro, Poppins y esquinas de 14', () => {
  const r = c.landingDesign({
    samples: [text('rgb(1, 74, 154)', 45, 27, 900, true), fill('rgb(1, 74, 154)', 4200, true), text('rgb(255, 255, 255)', 20, 14, 700),
      text('rgb(93, 117, 143)', 80), text('rgb(93, 117, 143)', 80), text('rgb(93, 117, 143)', 80), fill('rgb(243, 249, 255)', 90000), text('rgb(46, 164, 79)', 12, 14)],
    back: '#FFFFFF', ink: '#5D758F', font: 'Poppins, sans-serif', radius: 14,
  });
  assert.equal(r.ok, true);
  assert.equal(r.colors.title, '#014A9A');
  assert.equal(r.colors.button, '#014A9A');
  assert.equal(r.colors.button_text, '#FFFFFF');
  assert.equal(r.colors.background, '#FFFFFF');
  assert.equal(r.colors.error, '#D93025');
  assert.equal(r.font, 'Poppins');
  assert.equal(r.radius, 14);
  readableAll(r.colors);
  // las cajas y los bordes, del mismo azul, muy claros (la landing usa #F3F9FF y #D9E6F4)
  assert.ok(c.lum(r.colors.summary_bg) > 0.88 && c.lum(r.colors.border) > 0.7);
});

test('una landing negra con dorado: fondo oscuro, letra clara y botón dorado con letra oscura', () => {
  const r = c.landingDesign({ samples: [text('rgb(212, 175, 55)', 30, 32, 800, true), fill('rgb(212, 175, 55)', 12000, true), text('rgb(240, 240, 240)', 80), fill('rgb(17, 17, 17)', 90000)],
    back: '#111111', ink: '#F0F0F0', font: '"Playfair Display", serif', radius: null });
  assert.equal(r.colors.background, '#111111');
  assert.equal(r.colors.button, '#D4AF37');
  assert.equal(r.colors.button_text, '#111111');
  assert.equal(r.colors.text, '#F0F0F0');
  assert.equal(r.font, 'Playfair Display');
  assert.equal(r.radius, null);
  readableAll(r.colors);
});

test('colores difíciles (amarillo, naranja, azul marino sobre negro, rojo): todo se lee', () => {
  for (const main of ['#FFD600', '#FF6600', '#D93025', '#0B1F3A', '#00B8A9', '#7B2CBF']) {
    for (const back of ['#FFFFFF', '#FAF5EE', '#0A0A0A', '#14213D']) readableAll(c.palette(main, back, null));
  }
  // el amarillo queda en el botón tal cual; el título se oscurece lo necesario
  const p = c.palette('#FFD600', '#FFFFFF', null);
  assert.equal(p.button, '#FFD600');
  assert.equal(p.button_text, '#111111');
  assert.notEqual(p.title, '#FFD600');
});

test('una página sin color (blanco, negro y grises), o vacía: ok false', () => {
  const grays = [text('rgb(0, 0, 0)', 80, 30, 900, true), text('rgb(93, 117, 143)', 80), fill('rgb(243, 249, 255)', 90000), fill('rgb(17, 24, 39)', 9000, true), text('rgb(245, 222, 179)', 5)];
  assert.deepEqual(c.landingDesign({ samples: grays, back: '#FFFFFF', ink: null, font: 'Arial', radius: 8 }), { ok: false });
  assert.deepEqual(c.landingDesign({ samples: [], back: '#FFFFFF', ink: null, font: '', radius: null }), { ok: false });
});

test('rgba, transparentes y formatos nuevos: lo transparente no cuenta y lo raro no rompe', () => {
  assert.deepEqual(c.parseColor('rgba(1, 74, 154, 0.5)'), [1, 74, 154, 0.5]);
  assert.deepEqual(c.parseColor('rgb(1 74 154 / 50%)'), [1, 74, 154, 0.5]);
  assert.equal(c.toHex(c.parseColor('color(srgb 0 0.5 1)')), '#0080FF');
  assert.equal(c.toHex(c.parseColor('#abc')), '#AABBCC');
  for (const x of ['transparent', '', null, undefined, 'oklch(0.5 0.2 200)', 'var(--x)', 'rgb(1)']) assert.equal(c.parseColor(x), null);
  assert.equal(c.mainColor([fill('rgba(255, 0, 0, 0)', 90000, true), fill('rgba(255, 0, 0, 0.2)', 90000, true), fill('transparent', 90000), text('rgb(1, 74, 154)', 30, 24, 800, true)]), '#014A9A');
});

test('los casi iguales suman juntos y gana el que más se repite', () => {
  assert.equal(c.mainColor([text('rgb(1, 74, 154)', 30), text('rgb(5, 80, 160)', 20), text('rgb(200, 30, 30)', 40)]), '#014A9A');
});

test('la letra: solo una de Google que el formulario puede cargar; otra o la del teléfono, vacía', () => {
  assert.equal(c.landingFont('"Plus Jakarta Sans", sans-serif'), 'Plus Jakarta Sans');
  assert.equal(c.landingFont('poppins'), 'Poppins');
  for (const f of ['-apple-system, Roboto', 'Arial, Poppins', 'Lato', 'inherit', '', null, "x'; } body{"]) assert.equal(c.landingFont(f), null);
});

// ---------- cuándo se leen ----------
function visit({ search = '', opener = null, broken = false }) {
  const posted = [];
  const notices = [];
  const timers = [];
  const window = { addEventListener() {} };
  window.opener = opener === 'self' ? window : opener && { postMessage: (m, to) => posted.push([m, to]) };
  const read = new Function('window', 'location', 'document', 'setTimeout', 'getComputedStyle', 'el', `${block};
    look = function () { ${broken ? 'throw new Error("x")' : "return { samples: [{ kind: 'fill', color: '#014A9A', area: 90000, strong: true }], back: '#FFFFFF', ink: null, font: 'Poppins', radius: 14 }"}; };
    return readColors();`)(window, { search, origin: 'https://meloon.store', pathname: '/products/cervimax' },
    { readyState: 'complete', body: { appendChild: (x) => notices.push(x.text) } }, (f) => timers.push(f), () => ({}), (tag, a) => a);
  timers.forEach((f) => f());
  return { read, posted, notices };
}
const NONCE = 'abcdef0123456789abcdef0123456789';

test('con el número y la ventana que la abrió: manda una sola vez, solo lo visual, y lo dice', () => {
  const v = visit({ search: `?view=a&nvf_colores=${NONCE}`, opener: true });
  assert.equal(v.read, true);
  assert.equal(v.posted.length, 1);
  assert.deepEqual(Object.keys(v.posted[0][0]).sort(), ['colors', 'font', 'nvf_colores', 'ok', 'page', 'radius']);
  assert.equal(v.posted[0][0].nvf_colores, NONCE);
  assert.equal(v.posted[0][0].page, 'https://meloon.store/products/cervimax');
  assert.deepEqual(v.notices, ['Listo: ya puedes volver al panel.']);
});

test('si no se puede leer, también avisa (ok false)', () => {
  const v = visit({ search: `?nvf_colores=${NONCE}`, opener: true, broken: true });
  assert.equal(v.posted[0][0].ok, false);
  assert.match(v.notices[0], /^No pudimos leer/);
});

test('un visitante normal nunca cae ahí: sin ventana, sin número o con uno raro, la página sigue como siempre', () => {
  for (const x of [{ search: `?nvf_colores=${NONCE}` }, { search: `?nvf_colores=${NONCE}`, opener: 'self' }, { search: '', opener: true },
    { search: '?nvf_colores=', opener: true }, { search: '?nvf_colores=abc', opener: true }, { search: '?nvf_colores=%3Cscript%3E12345678', opener: true }]) {
    assert.deepEqual(visit(x), { read: false, posted: [], notices: [] });
  }
});

test('se decide antes de pedir la configuración, contar, guardar o mirar si es del equipo', () => {
  const at = src.indexOf('  if (readColors()) return;');
  assert.ok(at > 0);
  const before = src.slice(src.indexOf("  'use strict';"), at).replace(/\/\/.*$/gm, '');
  assert.doesNotMatch(before, /fetch\(|sendBeacon|localStorage|setInterval|fbq|cookie\(|TEAM/);
  for (const x of ['var TEAM = ', 'var visitor = ', 'setInterval(function () { flush(); }', 'function start() {']) assert.ok(src.indexOf(x) > at, x);
});

// ---------- la tarjeta ----------
const cssOf = new Function(`${block}; ${cut('  function css(c) {', '  var ICONS = {')}; return css;`)();
const BASE = { title: '#1A73E8', button: '#0A6CFF', button_text: '#FFFFFF', background: '#FFFFFF', text: '#333333', label: '#5F6368', border: '#D9D9D9',
  field_icon_bg: '#E5E5E5', offer_selected: '#2EA44F', offer_selected_bg: '#E3F5E8', badge: '#2EA44F', badge_text: '#FFFFFF', summary_bg: '#F3F3F3', express_bg: '#A8E6C1',
  express_border: '#2EA44F', error: '#D93025' };

test('la tarjeta: el formulario y «gracias», con un borde y una sombra que también salen en un teléfono viejo, y el CSS del dueño al final', () => {
  const css = cssOf({ colors: BASE, font: null, radius: 10, css: '#nuviora-pedido .nvf{border:0}' });
  assert.match(css, /^#nuviora-pedido \.nvf,#nuviora-pedido \.nvf-done\{/);
  const support = css.indexOf('@supports (color:color-mix(');
  assert.ok(support > 0);
  assert.doesNotMatch(css.slice(0, support), /color-mix/); // con var() adentro, uno que el teléfono no entiende borraría el de antes
  assert.match(css.slice(0, support), /border:1px solid var\(--nvf-border\);border-radius:22px;box-shadow:[^;]*rgba\(/);
  assert.ok(css.endsWith('#nuviora-pedido .nvf{border:0}'));
  // con los colores de siempre, los campos, los dibujos y los enlaces quedan como estaban
  assert.match(css, /--nvf-field:#fff;--nvf-ico-ink:#222;--nvf-link:#0A6CFF;/);
});

test('la letra propia sale con CSS válido; con fondo oscuro los campos no quedan con letra clara sobre blanco', () => {
  assert.match(cssOf({ colors: BASE, font: 'Poppins', radius: 10 }), /font-family:'Poppins', sans-serif;/);
  assert.match(cssOf({ colors: BASE, font: null, radius: 10 }), /font-family:inherit;/);
  const p = c.palette('#D4AF37', '#111111', null);
  assert.match(cssOf({ colors: p, font: null, radius: 10 }), /--nvf-field:#111111;--nvf-ico-ink:#F5F5F5;--nvf-link:#D4AF37;/);
});
