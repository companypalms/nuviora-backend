// La foto que no es un comprobante (dueño, 28/12/2026; ficha guias/trabajo/FICHA-FOTO-QUE-NO-ES-COMPROBANTE.md), la página: corre
// resources/storefront/cargador.js entero:  node --test "tests/storefront/*.test.js"
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { open } from './mini-dom.js';

const php = readFileSync(new URL('../../app/Services/Storefront/StorefrontRules.php', import.meta.url), 'utf8');
const from = php.indexOf('public const TEXTS = [');
const TEXTS = {};
for (const m of php.slice(from, php.indexOf('\n    ];', from)).matchAll(/^\s+'(\w+)' => '((?:[^'\\]|\\.)*)'/gm)) TEXTS[m[1]] = m[2].replace(/\\'/g, "'");
const T = (k, vars = {}) => TEXTS[k].replace(/\{(\w+)\}/g, (m, v) => vars[v] ?? m);

const S = 11, M = 12; // las tallas
const stock = (all, s, m) => ({ all, sizes: s === undefined ? {} : { [S]: s, [M]: m } });
const OFFERS = [1, 2, 3].map((u) => ({ id: 100 + u, units: u, title: `${u} Faja${u > 1 ? 's' : ''}`, price_bs: 1000 * u, price_usd: 10 * u, saving_bs: u > 1 ? 100 * u : null, is_default: u === 1 }));
// home y other: el stock de Valencia (id 1) y de Caracas (id 2; null: no está); ship: lo más que tiene una ciudad que manda encomiendas
function config({ home = stock(3), other = stock(3), ship = stock(3), sizes = false, texts = {}, companies = ['MRW', 'Zoom'], state = 'Carabobo', name = 'Valencia', ...more } = {}) {
  return {
    enabled: true, available: true, never_sold_out: true, show_sold_out: false, cities_out: [], courier_out: null, offers_by_city: true, no_stock_ok: false, min_units: 1,
    offers: OFFERS, variants: sizes ? [{ id: S, title: 'S' }, { id: M, title: 'M' }] : [], product: { name: 'Faja', title: 'Faja', image: null }, texts: { ...TEXTS, ...texts },
    cities: [{ id: 1, name, stock: home, state }, ...(other ? [{ id: 2, name: 'Caracas', stock: other, state: 'Distrito Capital' }] : [])],
    courier: ship ? { companies, stock: ship, city_id: 2 } : null, contact: { number: '584240000000', text: '0424-000-0000' },
    pay: { prepaid: true, advisor: true, check_receipt: true }, pixel: { id: null, content_id: 'x', initiate: false }, colors: {}, rate: 100, ts: 1, sig: 'x', extra: null, express: null, ...more,
  };
}
const OFFICES = [{ id: 501, name: 'MRW Centro', state: 'Carabobo', city: 'Valencia' }, { id: 502, name: 'MRW Lara', state: 'Lara', city: 'Barquisimeto' }];
const visible = (n) => { for (let x = n; x; x = x.parentNode) if (x.hidden) return false; return !!n; };
const OK = { ok: true, order: 'WEB-1', whatsapp: 'https://wa.me/1' };

async function page(cfg, { orders = () => [200, OK], check = () => [200, { ok: true }], hook = () => undefined, ...rest } = {}) {
  const w = await open(cfg, { ...rest, answer: (path, body) => {
    const h = hook(path, body);
    if (h !== undefined) return h;
    if (path.startsWith('/tienda/oficinas')) return [200, { offices: OFFICES }];
    if (path.startsWith('/tienda/pago')) return [200, { account: { id: 9, details: [{ label: 'Banco', value: '0102' }] } }];
    if (path === '/tienda/pedidos') return orders(body);
    if (path === '/tienda/revisar') return check(body);
    return [200, { ok: true }];
  } });
  const q = (s) => w.mount.querySelector(s), all = (s) => w.mount.querySelectorAll(s);
  const by = (n, v) => all(`[name="${n}"]`).find((x) => v === undefined || x.value === v);
  const p = {
    ...w, q, all, by,
    set(n, v) { const x = by(n); x.value = v; x.fire('input'); x.fire('change'); return p; },
    radio(n, v) { const x = by(n, v); assert.ok(x && !x.disabled, `${n}=${v} no se puede tocar`); x.checked = true; x.fire('change'); x.fire('click'); return p; },
    where: (v) => p.set('where', v),
    offer: (u) => p.radio('nvf-offer', String(u - 1)),
    person: () => p.set('name', 'Ana Pérez').set('phone', '04141234567'),
    home: () => p.person().where('c:1').set('address', 'Av. Bolívar 12'),
    pay: (v) => p.radio(visible(by('id_number')) ? 'nvf-cpay' : 'nvf-pay', v),
    async settle() { for (let i = 0; i < 12; i++) await w.tick(); return p; },
    async submit() { q('form').fire('submit'); return p.settle(); },
    async photo() { const f = by('receipt'); f.files = [{}]; f.fire('change'); return p.settle(); },
    async toPay() { p.home().pay('pago_movil'); return p.submit(); },
    async lara(office = true) { p.person().where('s:Lara'); if (office) { p.radio('nvf-company', 'MRW'); await p.settle(); p.set('office', '502'); } p.set('id_number', 'V-12345678'); return p; },
    stage: () => (q('form').classList.contains('is-pay') ? 2 : 1),
    msg: () => q('.nvf-msg').textContent,
    note: () => { const n = q('.nvf-btn').querySelector('small'); return visible(n) ? n.textContent : null; },
    errors: () => all('.nvf-err').filter((n) => n.classList.contains('is-on')).map((n) => n.textContent),
    contact: () => { const n = q('.nvf-contact'); return visible(n) ? decodeURIComponent(n.href.split('?text=')[1]) : null; },
    sent: (path = '/tienda/pedidos') => w.calls.filter((c) => c[0] === path).map((c) => c[1]),
    asked: (what) => w.calls.filter((c) => c[0].includes(what)).length,
    shows: (sel, text) => all(sel).some((n) => visible(n) && n.textContent === text),
  };
  return p;
}

const CHECK = '/tienda/comprobante';
const NO = [200, { ok: true, receipt: false }];
/** answers: lo que contesta el servidor con cada foto, en orden (la última se repite) */
const photos = (...answers) => { let i = 0; return (path) => (path === CHECK ? answers[Math.min(i++, answers.length - 1)] : undefined); };
const help = (p) => { const n = p.q('.nvf-help'); return visible(n) ? n : null; };
const events = (p) => { p.env.document.visibilityState = 'hidden'; p.docOn.visibilitychange.forEach((fn) => fn()); return JSON.stringify(p.beacons); };

test('una foto que no es un comprobante no se usa: se le dice, y sin foto no puede confirmar', async () => {
  const p = await page(config(), { hook: photos(NO) });
  await p.toPay(); await p.photo();
  assert.deepEqual(p.errors(), [TEXTS.error_not_receipt]);
  assert.equal(p.sent(CHECK).length, 1);
  assert.match(p.sent(CHECK)[0].receipt, /^data:image\/jpeg/);
  assert.equal(help(p), null);
  await p.submit();
  assert.equal(p.sent().length, 0);
  const seen = events(p);
  assert.match(seen, /pago:foto_no/);
  assert.doesNotMatch(seen, /pago:foto_ok/);
});

test('después sube su comprobante: entra como siempre', async () => {
  const p = await page(config(), { hook: photos(NO, NO, [200, { ok: true }]) });
  await p.toPay(); await p.photo(); await p.photo();
  assert.ok(help(p));
  await p.photo();
  assert.deepEqual(p.errors(), []);
  assert.equal(help(p), null);
  p.set('payer_phone', '04141234567');
  await p.submit();
  assert.equal(p.sent().length, 1);
  assert.equal(p.sent()[0].payment, 'pago_movil');
  assert.ok(p.sent()[0].receipt);
  assert.equal(p.sent()[0].help, undefined);
});

test('a la segunda, «Hacer mi pedido con una asesora»: el mismo pedido, sin foto y sin pago', async () => {
  const p = await page(config({ pay: { prepaid: true, advisor: false, check_receipt: true } }), { hook: photos(NO) });
  await p.toPay(); await p.photo(); await p.photo();
  assert.ok(help(p).textContent.includes(TEXTS.pay_help));
  const b = help(p).querySelector('button');
  assert.equal(b.textContent, TEXTS.pay_help_button);
  b.fire('click'); b.fire('click');
  await p.settle();
  assert.equal(p.sent().length, 1);
  const o = p.sent()[0];
  assert.deepEqual([o.payment, o.help, o.receipt, o.payer_phone, o.name, o.address], ['asesora', 1, null, null, 'Ana Pérez', 'Av. Bolívar 12']);
  assert.match(events(p), /pago:ayuda/);
});

test('también en una encomienda', async () => {
  const p = await page(config(), { hook: photos(NO) });
  await p.lara(); p.pay('pago_movil'); await p.submit();
  await p.photo(); await p.photo();
  help(p).querySelector('button').fire('click');
  await p.settle();
  const o = p.sent()[0];
  assert.deepEqual([o.payment, o.help, o.courier.state, o.courier.office_id], ['asesora', 1, 'Lara', 502]);
});

for (const [name, answer] of [['sin red', null], ['error del servidor', [500, {}]], ['muchas revisiones', [429, { ok: false }]], ['firma vieja', [422, { ok: false }]], ['un servidor de antes', [404, {}]], ['pasa', [200, { ok: true }]]]) {
  test(`con «${name}» la foto pasa como siempre`, async () => {
    const p = await page(config(), { hook: photos(answer) });
    await p.toPay(); await p.photo();
    p.set('payer_phone', '04141234567');
    await p.submit();
    assert.deepEqual(p.errors(), []);
    assert.equal(p.sent().length, 1);
  });
}

test('si el servidor no revisa las fotos, la página no pregunta', async () => {
  const p = await page(config({ pay: { prepaid: true, advisor: true } }), { hook: photos(NO) });
  await p.toPay(); await p.photo();
  assert.equal(p.sent(CHECK).length, 0);
  assert.deepEqual(p.errors(), []);
});

test('mientras se revisa no se envía, y si elige otra foto manda la última', async () => {
  let first;
  const slow = new Promise((ok) => { first = ok; });
  const p = await page(config(), { hook: photos(slow, [200, { ok: true }]) });
  await p.toPay(); await p.photo();
  p.set('payer_phone', '04141234567');
  await p.submit();
  assert.equal(p.sent().length, 0);
  assert.equal(p.msg(), TEXTS.receipt_checking);
  await p.photo(); // la buena
  first(NO); await p.settle(); // la respuesta de la primera llega tarde
  assert.deepEqual(p.errors(), []);
  await p.submit();
  assert.equal(p.sent().length, 1);
});

test('una foto mala después de una buena: la buena se queda', async () => {
  const p = await page(config(), { hook: photos([200, { ok: true }], NO) });
  await p.toPay(); await p.photo(); await p.photo(); await p.photo();
  assert.deepEqual(p.errors(), [TEXTS.error_not_receipt]);
  assert.equal(help(p), null);
  p.set('payer_phone', '04141234567');
  await p.submit();
  assert.equal(p.sent().length, 1);
  assert.ok(p.sent()[0].receipt);
});

test('el servidor la rechaza al enviar: se quita la foto y sale la ayuda de una vez', async () => {
  const p = await page(config(), { hook: photos([200, { ok: true }]), orders: (b) => (b.payment === 'pago_movil' ? [422, { ok: false, fields: ['receipt'], not_receipt: true }] : [200, OK]) });
  await p.toPay(); await p.photo();
  p.set('payer_phone', '04141234567');
  await p.submit();
  assert.deepEqual(p.errors(), [TEXTS.error_not_receipt]);
  help(p).querySelector('button').fire('click');
  await p.settle();
  assert.equal(p.sent().length, 2);
  assert.equal(p.sent()[1].payment, 'asesora');
});

/* ---------- lo que encontró la revisión ---------- */
const twoBad = async (p) => { await p.toPay(); await p.photo(); await p.photo();
  p.env.setTimeout = (fn, ms) => setTimeout(fn, ms > 8000 ? 1e6 : 0).unref(); // los reintentos de 4 y 8 segundos, enseguida
  help(p).querySelector('button').fire('click'); return p.settle(); };

test('cambia el pedido mientras se revisa la foto: lo que pagó sigue siendo lo de antes y no se envía sin avisar', async () => {
  let answer;
  const p = await page(config(), { hook: photos(new Promise((ok) => { answer = ok; })) });
  await p.toPay(); await p.photo();
  p.offer(2);
  answer([200, { ok: true }]); await p.settle();
  p.set('payer_phone', '04141234567');
  await p.submit();
  if (p.stage() === 2) await p.submit();
  assert.equal(p.sent().length, 0);
});

for (const [name, answer] of [['muchos pedidos desde su conexión', [429, { ok: false, busy: true }]], ['error del servidor', [500, {}]], ['sin red', null], ['el tope de su teléfono', [429, { ok: false, message: 'tope' }]],
  ['se agotó', [422, { ok: false, stock: true, max: 0 }]], ['no se acepta', [422, { ok: false, fields: ['pay'] }]]]) {
  test(`la ayuda falla (${name}): el formulario se queda y ve el WhatsApp`, async () => {
    const p = await page(config(), { hook: photos(NO), orders: () => answer });
    await twoBad(p);
    for (let i = 0; i < 6; i++) await p.settle();
    assert.ok(p.q('form'), 'nunca Releasit');
    assert.ok(visible(p.q('.nvf-contact-box')), 'el WhatsApp');
  });
}

test('la ayuda no salió por la red: «Confirmar» la envía otra vez', async () => {
  let down = true;
  const p = await page(config(), { hook: photos(NO), orders: () => (down ? null : [200, OK]) });
  await twoBad(p);
  for (let i = 0; i < 6; i++) await p.settle();
  down = false;
  await p.submit();
  const last = p.sent().at(-1);
  assert.deepEqual([last.payment, last.help], ['asesora', 1]);
});

test('sube otra foto buena mientras el servidor rechaza la de antes: la nueva se queda', async () => {
  let answer, n = 0;
  const p = await page(config(), { hook: photos(null, [200, { ok: true }]), orders: () => (n++ ? [200, OK] : new Promise((ok) => { answer = ok; })) });
  let k = 0;
  p.html.ownerless = 0;
  const canvas = p.env.document.createElement('canvas').constructor.prototype, old = canvas.toDataURL;
  canvas.toDataURL = () => 'data:image/jpeg;base64,' + String.fromCharCode(65 + k++).repeat(200);
  try {
    await p.toPay(); await p.photo();
    p.set('payer_phone', '04141234567');
    await p.submit(); await p.photo();
    answer([422, { ok: false, fields: ['receipt'], not_receipt: true }]); await p.settle();
    assert.deepEqual(p.errors(), []);
    await p.submit();
  } finally { canvas.toDataURL = old; }
  assert.equal(p.sent().length, 2);
  assert.notEqual(p.sent()[1].receipt, p.sent()[0].receipt);
});

for (const [name, before] of [['la marca', false], ['la quita', true]]) {
  test(`la venta extra, ${name} mientras se revisa la foto: puede volver a lo que pagó y enviar`, async () => {
    let answer;
    const extra = { id: 8, name: 'Toalla', title: 'Toalla', units: 1, price_usd: 2, price_bs: 200, image: null };
    const cfg = config({ extra });
    cfg.cities[0].stock_x = stock(5);
    const p = await page(cfg, { hook: photos(new Promise((ok) => { answer = ok; })) });
    const tick = (on) => { const x = p.by('extra'); assert.ok(visible(x) && !x.disabled, 'se puede tocar'); x.checked = on; x.fire('change'); };
    p.home().pay('pago_movil');
    if (before) tick(true);
    await p.submit(); await p.photo();
    tick(!before);
    answer([200, { ok: true }]); await p.settle();
    p.set('payer_phone', '04141234567');
    await p.submit();
    assert.equal(p.sent().length, 0);
    tick(before);
    await p.submit();
    assert.equal(p.sent().length, 1);
    assert.equal(p.sent()[0].extra, before);
  });
}

test('la ayuda manda siempre la firma con que se le rechazó la foto', async () => {
  let n = 0;
  const p = await page(config(), { hook: photos(NO), orders: () => (n++ ? [200, OK] : [422, { ok: false, expired: true }]) });
  await twoBad(p);
  for (let i = 0; i < 4; i++) await p.settle();
  assert.ok(p.sent().length >= 2);
  for (const o of p.sent()) assert.deepEqual([o.help, o.help_ts, o.help_sig], [1, 1, 'x']);
});
