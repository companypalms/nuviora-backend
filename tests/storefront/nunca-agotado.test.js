// Nunca «Agotado» (dueño, 22/12/2026), la página: corre resources/storefront/cargador.js entero con un navegador de mentira
// (mini-dom.js) y los textos de verdad (StorefrontRules::TEXTS):
//   node --test "tests/storefront/*.test.js"
// (que el servidor decida lo mismo lo revisan StorefrontRulesTest y NeverSoldOutTest.)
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
const stock = (all, s, m) => ({ all, sizes: s === undefined ? [] : { [S]: s, [M]: m } });
const OFFERS = [1, 2, 3].map((u) => ({ id: 100 + u, units: u, title: `${u} Faja${u > 1 ? 's' : ''}`, price_bs: 1000 * u, price_usd: 10 * u, is_default: u === 1 }));
// home y ship: el stock de Valencia (id 1) y lo más que tiene una ciudad que manda encomiendas (null: ninguna)
function config({ home = stock(3), ship = stock(3), sizes = false, state = 'Carabobo', other = stock(3), ...more } = {}) {
  return {
    enabled: true, available: true, never_sold_out: true, show_sold_out: false, cities_out: [], courier_out: null, offers_by_city: true, no_stock_ok: false, min_units: 1,
    offers: OFFERS, variants: sizes ? [{ id: S, title: 'S' }, { id: M, title: 'M' }] : [], product: { title: 'Faja', image: null }, texts: TEXTS,
    cities: [{ id: 1, name: 'Valencia', stock: home, state }, ...(other ? [{ id: 2, name: 'Caracas', stock: other, state: 'Distrito Capital' }] : [])],
    courier: ship ? { companies: ['MRW', 'Zoom'], stock: ship, city_id: 2 } : null,
    pay: { prepaid: true, advisor: true }, pixel: { id: null, content_id: 'x', initiate: false }, colors: {}, contact: null, rate: 100, ts: 1, sig: 'x', extra: null, express: null, ...more,
  };
}
const OFFICES = [{ id: 501, name: 'MRW Centro', state: 'Carabobo', city: 'Valencia' }, { id: 502, name: 'MRW Lara', state: 'Lara', city: 'Barquisimeto' }, { id: 503, name: 'MRW Zulia', state: 'Zulia', city: 'Maracaibo' }];
const visible = (n) => { for (let x = n; x; x = x.parentNode) if (x.hidden) return false; return !!n; };

async function page(cfg, { orders = () => [200, { ok: true, order: 'WEB-1' }], check = () => [200, { ok: true }], ...rest } = {}) {
  const w = await open(cfg, { ...rest, answer: (path, body) => {
    if (path.startsWith('/tienda/oficinas')) return [200, { offices: OFFICES }];
    if (path.startsWith('/tienda/pago')) return [200, { account: { id: 9, details: [{ label: 'Banco', value: '0102' }] } }];
    if (path === '/tienda/pedidos') return orders(body);
    if (path === '/tienda/revisar') return check(body);
    if (path.startsWith('/tienda/borrador/')) return rest.recover ? [200, rest.recover] : null;
    return [200, { ok: true }];
  } });
  const q = (s) => w.mount.querySelector(s);
  const by = (name, value) => w.mount.querySelectorAll(`[name="${name}"]`).find((n) => value === undefined || n.value === value);
  const p = {
    ...w, q, by,
    text: () => w.mount.textContent,
    set(name, value) { const n = by(name); n.value = value; n.fire('input'); n.fire('change'); return p; },
    radio(name, value) { const n = by(name, value); assert.ok(n && !n.disabled, `${name}=${value} no se puede tocar`); n.checked = true; n.fire('change'); n.fire('click'); return p; },
    where: (v) => p.set('where', v),
    offer: (u) => p.radio('nvf-offer', String(u - 1)),
    size: (v) => p.set('size', v ? String(v) : ''),
    pay: (v) => p.radio(p.kind() === 'courier' ? 'nvf-cpay' : 'nvf-pay', v),
    notices: () => w.mount.querySelectorAll('.nvf-notice').filter((n) => visible(n) && n.textContent).map((n) => n.textContent),
    kind: () => (visible(by('id_number')) ? 'courier' : visible(by('address')) ? 'cod' : null),
    // la forma de pago que se ve marcada en el recuadro a la vista (sin opciones, al recibir)
    paying: () => { const on = w.mount.querySelectorAll('.nvf-ship').filter((n) => n.classList.contains('is-on') && visible(n)); assert.ok(on.length < 2); return on[0] ? on[0].getAttribute('data-choice').split(':')[1] : 'cod'; },
    canPayNow: () => visible(by('nvf-pay', 'pago_movil')),
    picked: () => w.mount.querySelectorAll('[name="nvf-offer"]').findIndex((n) => n.checked) + 1,
    sizes: () => by('size').options.slice(1).map((o) => o.textContent),
    places: () => by('where').options.slice(1).map((o) => o.value),
    errors: () => w.mount.querySelectorAll('.nvf-err').filter((n) => n.classList.contains('is-on')).map((n) => n.textContent),
    msg: () => q('.nvf-msg').textContent,
    button: () => q('.nvf-btn').textContent,
    person() { return p.set('name', 'Ana Pérez').set('phone', '04141234567'); },
    async office(state) { p.radio('nvf-company', 'MRW'); await p.settle(); if (state) p.set('state', state); p.set('office', state === 'Lara' ? '502' : '501').set('id_number', 'V-12345678'); return p; },
    async settle() { for (let i = 0; i < 8; i++) await w.tick(); return p; },
    async submit() { q('form').fire('submit'); return p.settle(); },
    async photo() { const f = by('receipt'); f.files = [{}]; f.fire('change'); return p.settle(); },
    sent: (path = '/tienda/pedidos') => w.calls.filter((c) => c[0] === path).map((c) => c[1]),
    wanted: () => w.beacons.flatMap((b) => b[1].soldout || []).map((x) => [x.v, x.c]),
    clean() { assert.doesNotMatch(p.text(), /agotad|agot[óoa]/i); return p; },
  };
  return p;
}

test('la lista: todas las ciudades aunque no tengan nada, y el resto del país solo si se puede enviar; nunca «Agotado»', async () => {
  const p = await page(config({ home: stock(0), other: stock(0) }));
  assert.deepEqual(p.places().slice(0, 3), ['c:1', 'c:2', 's:Amazonas']);
  assert.equal(p.places().length, 26);
  p.clean();
  const q = await page(config({ home: stock(0), other: stock(0), ship: null, sizes: true }));
  assert.deepEqual(q.places(), ['c:1', 'c:2']);
  assert.deepEqual(q.sizes(), ['S', 'M']); // todas se pueden elegir
  q.clean();
});

test('hay en su ciudad: a domicilio, al recibir o ahora, como siempre', async () => {
  const p = await page(config());
  p.person().where('c:1').set('address', 'Av. Bolívar 12');
  assert.equal(p.kind(), 'cod');
  assert.ok(p.canPayNow());
  assert.equal(p.paying(), 'cod');
  await p.submit();
  const [o] = p.sent();
  assert.deepEqual([o.city, o.courier, o.payment, 'from_city' in o], [1, null, 'cod', false]);
  assert.deepEqual(p.wanted(), []);
});

test('no hay en su ciudad y en otra sí: encomienda a su estado, con el aviso antes de pagar; la revisión y el pedido llevan from_city', async () => {
  const p = await page(config({ home: stock(0) }));
  p.person().where('c:1');
  assert.equal(p.kind(), 'courier');
  assert.ok(p.notices().includes(T('courier_city_notice', { ciudad: 'Valencia' })));
  assert.equal(p.paying(), 'pago_movil');
  assert.equal(p.by('where').value, 'c:1'); // su lugar sigue siendo el que eligió
  await p.office();
  assert.deepEqual(p.by('office').options.slice(1).map((o) => o.value), ['501']); // las de su estado
  await p.submit();
  const [r] = p.sent('/tienda/revisar');
  assert.deepEqual([r.city, r.courier, r.from_city, r.payment], [null, { state: 'Carabobo' }, 1, 'pago_movil']);
  assert.match(p.q('.nvf-p2-sum').textContent, /MRW: MRW Centro \(Valencia\), Carabobo/);
  await p.photo();
  await p.submit();
  const [o] = p.sent();
  assert.deepEqual([o.city, o.address, o.from_city, o.payment, o.courier.state, o.courier.company, o.courier.office_id], [null, null, 1, 'pago_movil', 'Carabobo', 'MRW', 501]);
  assert.deepEqual(p.wanted(), [[0, 1]]); // lo que quiso, en silencio
  p.clean();
});

test('la asesora también sirve en esa encomienda (sin pasar al paso 2)', async () => {
  const p = await page(config({ home: stock(0) }));
  p.person().where('c:1').pay('asesora');
  await p.office();
  await p.submit();
  const [o] = p.sent();
  assert.deepEqual([o.payment, o.from_city, o.receipt], ['asesora', 1, null]);
});

test('no hay en ninguna parte: a domicilio, solo al recibir, sin decirle nada distinto; sin venta extra', async () => {
  const extra = { id: 5, name: 'Toalla', units: 1, title: 'TOALLA', price_bs: 100, price_usd: 1 };
  const cfg = config({ home: stock(0), ship: null, extra });
  cfg.cities[0].stock_x = stock(0);
  const p = await page(cfg);
  p.person().where('c:1').set('address', 'Av. Bolívar 12');
  assert.equal(p.kind(), 'cod');
  assert.equal(p.canPayNow(), false);
  assert.deepEqual(p.notices(), [T('cod_notice', { ciudad: 'Valencia' })]);
  assert.equal(visible(p.q('.nvf-extra')), false);
  await p.submit();
  assert.deepEqual([p.sent()[0].city, p.sent()[0].payment], [1, 'cod']);
  p.clean();
});

test('cambia la oferta: pasa a encomienda y lo dice donde tocó; al volver, a domicilio con la forma de pago que tenía', async () => {
  const p = await page(config({ home: stock(1) }));
  p.where('c:1').set('address', 'Av. Bolívar 12');
  assert.equal(p.paying(), 'cod');
  p.offer(2);
  assert.equal(p.kind(), 'courier');
  assert.equal(p.paying(), 'pago_movil');
  assert.ok(p.notices().includes(T('courier_changed_offer', { oferta: '2 Fajas' })));
  p.offer(3);
  assert.ok(p.notices().includes(T('courier_changed_offer', { oferta: '3 Fajas' }))); // dice la que tocó, no la de antes
  p.pay('asesora');
  p.offer(1);
  assert.deepEqual([p.kind(), p.paying(), p.by('address').value], ['cod', 'cod', 'Av. Bolívar 12']);
  assert.deepEqual(p.notices(), [T('cod_notice', { ciudad: 'Valencia' })]);
  p.offer(2);
  assert.equal(p.paying(), 'asesora'); // y la que había elegido para la encomienda
  p.offer(1).pay('pago_movil').offer(2);
  p.offer(1);
  assert.equal(p.paying(), 'pago_movil');
  assert.deepEqual(p.wanted(), []); // su ciudad sí alcanza para la más chica
  p.clean();
});

test('cambia la talla: el aviso dice la talla; se cuenta la talla con su ciudad, una vez', async () => {
  const p = await page(config({ sizes: true, home: stock(3, 3, 0), ship: stock(3, 3, 3) }));
  p.where('c:1');
  assert.equal(p.kind(), 'cod');
  p.size(M);
  assert.equal(p.kind(), 'courier');
  assert.ok(p.notices().includes(T('courier_changed_size', { talla: 'M' })));
  p.size(S);
  assert.equal(p.kind(), 'cod');
  p.size(M).where('c:2');
  assert.equal(p.kind(), 'courier'); // en Caracas (sin tallas en su stock) tampoco: sin aviso arriba, se lo dice el recuadro
  assert.ok(!p.notices().includes(T('courier_changed_size', { talla: 'M' })));
  p.where('c:1');
  assert.deepEqual(p.wanted().filter((x) => x[1] === 1), [[M, 1]]);
  p.clean();
});

test('había elegido pagar ahora y así solo se puede al recibir: se le dice, y al volver sigue «pagar ahora»', async () => {
  const p = await page(config({ home: stock(1), ship: stock(1) }));
  p.where('c:1').pay('pago_movil');
  p.offer(2);
  assert.deepEqual([p.kind(), p.canPayNow(), p.paying()], ['cod', false, 'cod']);
  assert.ok(p.notices().includes(TEXTS.pay_cod_note));
  assert.match(p.button(), /CONFIRMAR PEDIDO/);
  p.offer(1);
  assert.equal(p.paying(), 'pago_movil');
  assert.ok(!p.notices().includes(TEXTS.pay_cod_note));
});

test('sin el estado de su ciudad, se le pide antes de la oficina', async () => {
  const p = await page(config({ home: stock(0), state: null }));
  p.person().where('c:1');
  p.radio('nvf-company', 'MRW');
  await p.settle();
  assert.equal(visible(p.by('state')), true);
  assert.equal(visible(p.by('office')), false);
  p.set('id_number', 'V-12345678');
  await p.submit();
  assert.deepEqual(p.errors(), [TEXTS.error_where]);
  assert.equal(p.sent('/tienda/revisar').length, 0);
  p.set('state', 'Lara');
  assert.equal(visible(p.by('office')), true);
  assert.deepEqual(p.by('office').options.slice(1).map((o) => o.value), ['502']);
  p.where('c:2').where('c:1'); // va y vuelve: no lo pierde
  assert.equal(p.by('state').value, 'Lara');
  p.set('office', '502');
  await p.submit();
  assert.deepEqual(p.sent('/tienda/revisar')[0].courier, { state: 'Lara' });
});

test('resto del país: la oferta que no se puede enviar, en gris y se cambia con aviso; la talla que no, no sale y se borra con su aviso', async () => {
  const p = await page(config({ sizes: true, home: stock(3, 3, 3), ship: stock(2, 2, 0) }));
  p.offer(3).size(M).where('s:Zulia');
  await p.settle();
  assert.deepEqual(p.sizes(), ['S']);
  assert.equal(p.by('size').value, '');
  assert.deepEqual(p.errors(), [T('size_not_shipped', { talla: 'M' })]);
  assert.equal(p.picked(), 2);
  assert.equal(p.by('nvf-offer', '2').disabled, true);
  p.clean();
  p.where('c:1'); // en la ciudad vuelve todo: su oferta, su talla y todas las tallas
  assert.deepEqual([p.picked(), p.by('size').value, p.sizes(), p.errors(), p.kind()], [3, String(M), ['S', 'M'], [], 'cod']);
  assert.equal(p.by('nvf-offer', '2').disabled, false);
});

const reject = (now, courier = false) => [422, { ok: false, fields: ['where'], stock: true, city: 'Valencia', courier, now }];
const NOW = (home, ship) => ({ cities: [{ id: 1, stock: home }], courier: ship ? { companies: ['MRW', 'Zoom'], stock: ship, city_id: 2 } : null });

test('422 al confirmar al recibir: ahora va por encomienda; no se envía sola: la ve y toca otra vez', async () => {
  let n = 0;
  const p = await page(config(), { orders: () => (n++ ? [200, { ok: true, order: 'WEB-1' }] : reject(NOW(stock(0), stock(3)))) });
  p.person().where('c:1').set('address', 'Av. Bolívar 12');
  await p.submit();
  assert.deepEqual([p.kind(), p.msg(), p.sent().length], ['courier', TEXTS.stock_changed, 1]);
  assert.ok(p.notices().includes(T('courier_city_notice', { ciudad: 'Valencia' })));
  p.clean();
  p.pay('asesora');
  await p.office();
  await p.submit();
  assert.deepEqual([p.sent()[1].from_city, p.sent()[1].payment], [1, 'asesora']);
  assert.deepEqual(p.wanted(), []); // el servidor ya lo contó
});

test('422 y al abrir no había de dónde mandar encomiendas: el recuadro se arma ahí', async () => {
  const p = await page(config({ ship: null }), { orders: () => reject(NOW(stock(0), stock(3))) });
  p.person().where('c:1').set('address', 'Av. Bolívar 12');
  await p.submit();
  assert.equal(p.kind(), 'courier');
  const kids = p.q('form').children;
  assert.ok(kids.findIndex((x) => x.querySelector('[name="id_number"]')) < kids.findIndex((x) => x.textContent.includes(TEXTS.step_confirm)));
  await p.office();
  await p.submit();
  assert.equal(p.sent('/tienda/revisar')[0].from_city, 1);
});

test('422 antes de pagar: de encomienda a domicilio al recibir; y si nada cambió para él, «toca otra vez»', async () => {
  const p = await page(config({ home: stock(0) }), { check: () => reject(NOW(stock(0), null), true) });
  p.person().where('c:1');
  await p.office();
  await p.submit();
  assert.deepEqual([p.kind(), p.canPayNow(), p.msg()], ['cod', false, TEXTS.stock_changed]);
  assert.equal(p.sent().length, 0);
  p.clean();
  const q = await page(config(), { orders: () => reject(NOW(stock(3), stock(3))) });
  q.person().where('c:1').set('address', 'Av. Bolívar 12');
  await q.submit();
  assert.deepEqual([q.kind(), q.msg()], ['cod', TEXTS.stock_retry]);
  // sin now (falló): lo que pidió ya no alcanza ahí
  const r = await page(config(), { orders: () => [422, { ok: false, fields: ['where'], stock: true, city: 'Valencia', courier: false }] });
  r.person().where('c:1').set('address', 'Av. Bolívar 12');
  await r.submit();
  assert.equal(r.kind(), 'courier');
  r.clean();
});

test('422 en el resto del país y ya no hay de dónde: se va de la lista y elige otro lugar', async () => {
  const p = await page(config(), { check: () => reject(NOW(stock(3), null), true) });
  p.person().where('s:Lara');
  p.radio('nvf-company', 'MRW');
  await p.settle();
  p.set('office', '502').set('id_number', 'V-12345678');
  await p.submit();
  assert.deepEqual([p.places(), p.by('where').value, p.errors()], [['c:1', 'c:2'], '', [TEXTS.courier_gone]]);
  // sin lugar elegido todavía no sabe cómo paga: el botón no le dice «YA PAGUÉ»
  assert.equal(p.q('.nvf-btn').querySelector('small').textContent, TEXTS.button_note);
  p.clean();
});

test('la venta extra: en la encomienda sale la suya; si se fue al confirmar, se quita y lo dice sin «agotar»', async () => {
  const extra = { id: 5, name: 'Toalla', units: 1, title: 'TOALLA', price_bs: 100, price_usd: 1 };
  const cfg = config({ home: stock(0), extra });
  cfg.cities[0].stock_x = stock(0);
  cfg.courier.stock_x = stock(3);
  const p = await page(cfg, { orders: () => [422, { ok: false, fields: ['extra'], extra_stock: true, extra: 'Toalla', city: 'Caracas', now: { ...NOW(stock(0), stock(3)) } }] });
  p.person().where('c:1').pay('asesora');
  assert.ok(visible(p.q('.nvf-extra')));
  const box = p.by('extra');
  box.checked = true;
  box.fire('change');
  await p.office();
  await p.submit();
  assert.equal(p.sent()[0].extra, true);
  assert.deepEqual([p.msg(), visible(p.q('.nvf-extra')), p.kind()], [T('extra_gone', { extra: 'Toalla' }), false, 'courier']);
  p.clean();
});

test('vuelve del banco: sigue con la encomienda que aceptó aunque en su ciudad ya haya, con su estado y su oficina, en el paso 2', async () => {
  const storage = new Map();
  const a = await page(config({ home: stock(0), state: null }), { storage });
  a.person().where('c:1');
  await a.office('Lara');
  await a.submit();
  assert.ok(visible(a.q('.nvf-pay2')));
  const b = await page(config({ home: stock(3), state: null }), { storage });
  await b.settle();
  assert.ok(visible(b.q('.nvf-pay2')));
  await b.photo();
  await b.submit();
  const [o] = b.sent();
  assert.deepEqual([o.from_city, o.city, o.courier.state, o.courier.office_id, o.payment], [1, null, 'Lara', 502, 'pago_movil']);
});

test('vuelve del banco y ya no hay de dónde mandar encomiendas: igual entra pagado como lo aceptó (en su ciudad y en el resto del país)', async () => {
  for (const [place, office, from] of [['c:1', '501', 1], ['s:Zulia', '503', undefined]]) {
    const storage = new Map();
    const cfg = { home: stock(0, 0, 0), sizes: true };
    const a = await page(config({ ...cfg, ship: stock(3, 3, 3) }), { storage });
    a.person().where(place).offer(2).size(M);
    a.radio('nvf-company', 'MRW');
    await a.settle();
    a.set('office', office).set('id_number', 'V-12345678');
    await a.submit();
    assert.ok(visible(a.q('.nvf-pay2')), place);
    const b = await page(config({ ...cfg, ship: null }), { storage, check: () => reject(NOW(stock(0, 0, 0), null), true) });
    await b.settle();
    assert.ok(visible(b.q('.nvf-pay2')), place + ' al volver');
    b.clean();
    await b.photo();
    await b.submit();
    const [o] = b.sent();
    assert.deepEqual([o.offer, o.variant, o.from_city, o.courier.office_id, o.payment], [102, M, from, Number(office), 'pago_movil'], place);
  }
});

test('vuelve del banco: aceptó a domicilio pagando ahora y se agotó: no se le cambia a encomienda', async () => {
  const storage = new Map();
  const a = await page(config(), { storage });
  a.person().where('c:1').set('address', 'Av. Bolívar 12').pay('pago_movil');
  await a.submit();
  const b = await page(config({ home: stock(0) }), { storage });
  await b.settle();
  await b.photo();
  await b.submit();
  assert.deepEqual([b.sent()[0].city, b.sent()[0].payment, b.sent()[0].courier], [1, 'pago_movil', null]);
});

test('ya subió su pago: ni la oferta ni la talla lo pasan a «al recibir» o a la asesora', async () => {
  const p = await page(config({ home: stock(2), ship: stock(2) }));
  p.person().where('c:1').set('address', 'Av. Bolívar 12').pay('pago_movil');
  await p.submit();
  await p.photo();
  for (const u of [3, 2, 1, 3]) assert.equal(p.offer(u).paying(), 'pago_movil');
  // tampoco si antes de pagar había elegido la asesora para la encomienda
  const q = await page(config({ home: stock(1) }));
  q.person().where('c:1').set('address', 'Av. Bolívar 12').offer(2).pay('asesora').offer(1).pay('pago_movil');
  await q.submit();
  await q.photo();
  assert.deepEqual([q.offer(2).kind(), q.paying()], ['courier', 'pago_movil']);
});

test('vuelve del banco en un producto sin ciudades con delivery: su talla ya no se puede enviar, pero es la que aceptó', async () => {
  const storage = new Map();
  const only = (m) => ({ ...config({ sizes: true, ship: stock(3, 3, m) }), cities: [] });
  const a = await page(only(3), { storage });
  a.person().where('s:Zulia').size(M);
  a.radio('nvf-company', 'MRW');
  await a.settle();
  a.set('office', '503').set('id_number', 'V-12345678');
  await a.submit();
  const b = await page(only(0), { storage });
  await b.settle();
  await b.photo();
  await b.submit();
  assert.deepEqual([b.sent()[0]?.variant, b.sent()[0]?.payment], [M, 'pago_movil']);
});

test('el borrador guarda la ciudad que eligió, y «Terminar mi pedido» la trae y vuelve a hacer la cuenta', async () => {
  const p = await page(config({ home: stock(0), abandoned: { on: true } }));
  p.person().where('c:1');
  await p.settle();
  const d = p.calls.filter((c) => c[0] === '/tienda/borrador').at(-1)[1];
  assert.deepEqual([d.city, d.state], [1, null]);
  const q = await page(config({ home: stock(0), abandoned: { on: true } }), { hash: '#nvf=ABC12345', recover: { name: 'Ana Pérez', phone: '04141234567', offer: 102, units: 2, city: 1 } });
  await q.settle();
  assert.deepEqual([q.kind(), q.picked(), q.by('where').value], ['courier', 2, 'c:1']);
});

test('la vista previa (paso 1 y paso 2) no cuenta nada ni dice «Agotado»', async () => {
  for (const ship of [stock(3), null]) {
    const p = await page(config({ home: stock(0), ship }), { preview: true });
    p.where('c:1');
    const q = await page(config({ home: stock(0), ship }), { preview: true, step: '2' });
    assert.ok(visible(q.q('.nvf-pay2')));
    assert.deepEqual([p.beacons, q.beacons], [[], []]);
    p.clean();
    q.clean();
  }
});

test('apagado o con un servidor de antes: lo de antes (lo agotado se ve y se cuenta como siempre)', async () => {
  const cfg = config({ home: stock(0), other: stock(3), show_sold_out: true });
  delete cfg.never_sold_out;
  const p = await page(cfg);
  assert.match(p.text(), /Valencia · Agotado/);
  p.where('c:2');
  assert.equal(p.kind(), 'cod');
  assert.equal(p.by('state'), undefined);
});

const CONTACT = { number: '+584141112233', text: '0414 1112233' };
const contacto = (p) => { const n = p.q('.nvf-contact-box'); return !!n && visible(n); };

test('ya vio la cuenta y elige algo que no hay en ninguna parte (otra ciudad o más unidades): no se le deja pagar antes; se le dice y ve el WhatsApp', async () => {
  // Caracas tiene 1, Valencia nada y ninguna ciudad manda encomiendas
  const cities = { 1: stock(0), 2: stock(1) };
  const cfg = () => config({ home: cities[1], other: cities[2], ship: null, contact: CONTACT });
  const now = { cities: [{ id: 1, stock: cities[1] }, { id: 2, stock: cities[2] }], courier: null };
  for (const change of [(p) => p.where('c:1'), (p) => p.offer(3)]) {
    const p = await page(cfg(), { check: (b) => (b.city === 2 && b.offer === 101 ? [200, { ok: true }] : reject(now)) });
    p.person().where('c:2').set('address', 'Av. Bolívar 12').pay('pago_movil');
    await p.submit();
    assert.ok(visible(p.q('.nvf-pay2')));
    change(p);
    assert.deepEqual([p.canPayNow(), p.paying(), visible(p.q('.nvf-pay2')), contacto(p)], [false, 'cod', false, true]);
    assert.ok(p.notices().includes(TEXTS.pay_seen));
    await p.submit(); // el primer toque se lo dice; no envía nada
    assert.deepEqual([p.msg(), p.sent().length], [TEXTS.pay_seen, 0]);
    p.clean();
    await p.submit(); // lo leyó y lo quiere así: al recibir, nunca pagado
    assert.deepEqual([p.sent().length, p.sent()[0].payment, p.sent()[0].receipt], [1, 'cod', null]);
  }
  // y si vuelve a lo que aceptó, sigue pagando como antes (pudo haber pagado), aunque ahora el servidor diga que se agotó
  let gone = false;
  const p = await page(cfg(), { check: () => (gone ? reject({ ...now, cities: [now.cities[0], { id: 2, stock: stock(0) }] }) : [200, { ok: true }]) });
  p.person().where('c:2').set('address', 'Av. Bolívar 12').pay('pago_movil');
  await p.submit();
  p.where('c:1').where('c:2');
  assert.deepEqual([p.paying(), contacto(p), p.notices().includes(TEXTS.pay_seen)], ['pago_movil', false, false]);
  gone = true;
  await p.submit();
  assert.ok(visible(p.q('.nvf-pay2')));
});

test('ya vio la cuenta, cambia a otra que la página creía que había y la revisión dice que no: no ve la cuenta, ve por qué', async () => {
  const now = { cities: [{ id: 1, stock: stock(0) }, { id: 2, stock: stock(1) }], courier: null };
  const p = await page(config({ home: stock(3), other: stock(3), ship: null, contact: CONTACT }), { check: (b) => (b.city === 2 ? [200, { ok: true }] : reject(now)) });
  p.person().where('c:2').set('address', 'Av. Bolívar 12').pay('pago_movil');
  await p.submit();
  p.q('.nvf-pay2').querySelector('.nvf-link').fire('click'); // «Cambiar mis datos»
  p.where('c:1');
  assert.equal(p.paying(), 'pago_movil');
  await p.submit();
  assert.deepEqual([visible(p.q('.nvf-pay2')), p.paying(), contacto(p), p.sent().length], [false, 'cod', true, 0]);
  assert.match(p.msg(), new RegExp(TEXTS.pay_seen.slice(0, 40)));
  p.clean();
});

test('con el interruptor apagado, haber visto la cuenta sigue valiendo para cualquier ciudad, como antes', async () => {
  const p = await page(config({ never_sold_out: false, home: stock(3), other: stock(1), ship: null }), { check: () => [200, { ok: true }] });
  p.person().where('c:2').set('address', 'Av. Bolívar 12').pay('pago_movil');
  await p.submit();
  p.where('c:1');
  assert.deepEqual([p.canPayNow(), p.paying()], [true, 'pago_movil']);
});

test('sin «pago por adelantado» en sus ciudades: vio la cuenta de la encomienda (con o sin foto) y vuelve a domicilio: no se cobra al recibir en silencio', async () => {
  for (const photo of [true, false]) {
    const p = await page(config({ home: stock(1), pay: { prepaid: false, advisor: true }, contact: CONTACT }));
    p.person().where('c:1').set('address', 'Av. Bolívar 12').offer(2);
    await p.office();
    await p.submit();
    assert.ok(visible(p.q('.nvf-pay2')));
    if (photo) await p.photo();
    p.offer(1);
    assert.deepEqual([p.kind(), p.paying(), contacto(p)], ['cod', 'cod', true]);
    assert.ok(p.notices().includes(TEXTS.pay_seen));
    assert.ok(!p.notices().includes(TEXTS.pay_receipt_kept)); // no le pide tocar una opción que no está
    await p.submit();
    assert.deepEqual([p.msg(), p.sent().length], [TEXTS.pay_seen, 0]);
    p.offer(2); // vuelve a la suya: sigue con su pago
    assert.deepEqual([p.kind(), p.paying(), contacto(p)], ['courier', 'pago_movil', false]);
    assert.equal(p.msg(), ''); // el aviso rojo de «se paga al recibir» ya no es verdad
    if (!photo) continue;
    await p.submit();
    await p.submit();
    assert.deepEqual([p.sent()[0].payment, !!p.sent()[0].receipt], ['pago_movil', true]);
  }
});

test('resto del país: al confirmar su talla ya no se puede enviar: lo lee también junto al botón y el cursor va a la talla', async () => {
  const p = await page(config({ sizes: true, home: stock(3, 3, 3), ship: stock(3, 3, 3) }), { check: () => reject(NOW(stock(3, 3, 3), stock(3, 3, 0)), true) });
  p.person().where('s:Lara').size(M);
  await p.office('Lara').catch(() => {}); // (sin «Tu estado»: ya lo eligió)
  p.set('office', '502').set('id_number', 'V-12345678');
  await p.submit();
  assert.deepEqual([p.msg(), p.errors(), p.by('size').value], [T('size_not_shipped', { talla: 'M' }), [T('size_not_shipped', { talla: 'M' })], '']);
  assert.equal(p.by('size').focused, true);
});

test('al confirmar cambia cómo le llega: el aviso también va arriba del recuadro al que lo lleva, y se quita cuando toca algo', async () => {
  const p = await page(config(), { orders: () => reject(NOW(stock(0), stock(3))) });
  p.person().where('c:1').set('address', 'Av. Bolívar 12');
  await p.submit();
  assert.ok(p.notices().includes(TEXTS.stock_changed));
  const kids = p.q('form').children;
  const at = kids.findIndex((x) => x.textContent === TEXTS.stock_changed);
  assert.ok(kids[at + 1].querySelector('[name="id_number"]')); // justo antes de la encomienda
  p.pay('asesora');
  assert.ok(!p.notices().includes(TEXTS.stock_changed));
});

test('el borrador: tras un «no» con otra opción no queda bloqueado; si ya no hay cómo enviárselo, sí (con su estado)', async () => {
  const blocks = (p) => p.calls.filter((c) => c[0] === '/tienda/borrador' && c[1].blocked).map((c) => [c[1].blocked, c[1].state]);
  const p = await page(config({ abandoned: { on: true } }), { orders: () => reject(NOW(stock(0), stock(3))) });
  p.person().where('c:1').set('address', 'Av. Bolívar 12');
  await p.submit();
  assert.equal(p.kind(), 'courier');
  assert.deepEqual(blocks(p), []);
  const q = await page(config({ abandoned: { on: true } }), { check: () => reject(NOW(stock(3), null), true) });
  q.person().where('s:Lara');
  q.radio('nvf-company', 'MRW');
  await q.settle();
  q.set('office', '502').set('id_number', 'V-12345678');
  await q.submit();
  assert.deepEqual(blocks(q), [['stock', 'Lara']]);
});

test('sin stock en ninguna parte: available dice que no hay (para las páginas de antes) y esta muestra el formulario igual', async () => {
  const p = await page(config({ home: stock(0), other: stock(0), ship: null, available: false }));
  assert.deepEqual(p.places(), ['c:1', 'c:2']);
  const q = await page(config({ home: stock(0), other: stock(0), ship: null, available: false, never_sold_out: false }));
  assert.equal(q.q('form'), null);
});

test('volvió del banco con lo que guardó la página de antes de esta versión: su pago sigue valiendo para lo que tenía', async () => {
  const storage = new Map();
  const a = await page(config(), { storage });
  a.person().where('c:1').set('address', 'Av. Bolívar 12').pay('pago_movil');
  await a.submit();
  const key = [...storage.keys()].find((k) => storage.get(k).includes('"held"'));
  const old = JSON.parse(storage.get(key));
  for (const k of ['held', 'states', 'home_pay']) delete old.d[k];
  storage.set(key, JSON.stringify(old));
  const b = await page(config({ home: stock(0), ship: null }), { storage, check: () => reject(NOW(stock(0), null)) });
  await b.settle();
  await b.photo();
  await b.submit();
  assert.deepEqual([b.sent()[0]?.city, b.sent()[0]?.payment], [1, 'pago_movil']);
});

// Todas las combinaciones, en cualquier orden: después de cada toque, la página y lo que envía son lo que manda la regla
test('mil caminos al azar: la entrega, el pago y el pedido siempre coinciden con la regla y con lo que se ve', async () => {
  let seed = 20261222;
  const rnd = (n) => { seed = (seed * 1103515245 + 12345) % 2147483648; return Math.floor((seed / 2147483648) * n); };
  const pick = (l) => l[rnd(l.length)];
  const lots = () => { const s = rnd(4), m = rnd(4); return stock(s + m, s, m); };
  for (let round = 0; round < 60; round++) {
    const sizes = round % 3 > 0;
    const one = () => (sizes ? lots() : stock(rnd(4)));
    const cfg = config({ sizes, home: one(), other: one(), ship: rnd(4) ? one() : null });
    const can = (s, u, v) => !!s && (v ? (s.sizes[v] || 0) >= u : sizes ? Object.values(s.sizes).some((x) => x >= u) : s.all >= u);
    if (!can(cfg.courier?.stock, 1)) cfg.courier = null; // así lo manda el servidor
    let out = null;
    const p = await page(cfg, { orders: (b) => { out = b; return reject({ cities: cfg.cities.map((c) => ({ id: c.id, stock: c.stock })), courier: cfg.courier }); } });
    p.person().set('address', 'Av. Bolívar 12');
    let homePay = 'cod';
    for (let i = 0; i < 18; i++) {
      const step = rnd(4);
      if (step === 0) p.where(pick(p.places()));
      else if (step === 1) { const u = 1 + rnd(3); if (!p.by('nvf-offer', String(u - 1)).disabled) p.offer(u); }
      else if (step === 2 && sizes) { const o = pick(p.by('size').options); p.size(o.value); }
      else if (step === 3 && p.kind() === 'cod' && p.canPayNow()) p.pay(homePay = pick(['cod', 'pago_movil']));
      else if (step === 3 && p.kind() === 'courier') p.pay(pick(['asesora', 'pago_movil']));
      const at = p.by('where').value, u = p.picked(), v = sizes ? Number(p.by('size').value) || null : null;
      const city = at.startsWith('c:') ? cfg.cities.find((c) => c.id === Number(at.slice(2))) : null;
      const label = JSON.stringify({ round, i, at, u, v, home: city?.stock, ship: cfg.courier?.stock });
      p.clean();
      if (!at) { assert.equal(p.kind(), null, label); continue; }
      const mode = city && can(city.stock, u, v) ? 'home' : can(cfg.courier?.stock, u, v) ? 'courier' : city ? 'home_no_stock' : 'none';
      assert.notEqual(mode, 'none', label);
      assert.equal(p.kind(), mode === 'courier' ? 'courier' : 'cod', label);
      if (mode === 'home') assert.deepEqual([p.canPayNow(), p.paying()], [true, homePay], label);
      if (mode === 'home_no_stock') assert.deepEqual([p.canPayNow(), p.paying()], [false, 'cod'], label);
      if (mode === 'courier') assert.notEqual(p.paying(), 'cod', label);
      // en la ciudad nada está en gris y todas las tallas salen
      if (city) assert.ok(p.mount.querySelectorAll('[name="nvf-offer"]').every((n) => !n.disabled) && (!sizes || p.sizes().length === 2), label);
    }
    // y lo que envía es lo que se ve (al recibir)
    const at = p.by('where').value;
    if (!at.startsWith('c:')) continue;
    if (sizes && !p.by('size').value) p.size(S);
    if (p.kind() !== 'cod') continue;
    if (p.canPayNow()) p.pay('cod');
    await p.submit();
    assert.deepEqual([out.city, out.courier, out.payment, out.offer], [Number(at.slice(2)), null, 'cod', 100 + p.picked()]);
  }
});
