// La marca (dueño, 22/12/2026: «debe parecer algo de una marca profesional»; «que tenga la opción de copiar todos los datos»; «el
// cliente debe saber qué va a pasar después de subir el comprobante»): corre cargador.js entero con un navegador de mentira y los
// textos de verdad (StorefrontRules::TEXTS):
//   node --test "tests/storefront/*.test.js"
// (el estilo por producto y los textos que cambió el dueño los revisa FormularioMarcaTest.)
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { open } from './mini-dom.js';

const php = readFileSync(new URL('../../app/Services/Storefront/StorefrontRules.php', import.meta.url), 'utf8');
const from = php.indexOf('public const TEXTS = [');
const TEXTS = {};
for (const m of php.slice(from, php.indexOf('\n    ];', from)).matchAll(/^\s+'(\w+)' => '((?:[^'\\]|\\.)*)'/gm)) TEXTS[m[1]] = m[2].replace(/\\'/g, "'");

const stock = (all) => ({ all, sizes: {} });
const OFFERS = [1, 2].map((u) => ({ id: 100 + u, units: u, title: `${u} Cuello${u > 1 ? 's' : ''}`, price_bs: u === 1 ? 38850 : 69930, price_usd: 10 * u, is_default: u === 1 }));
const EXTRA = { id: 5, name: 'Funda', units: 2, title: 'Agrega 2 Funda', price_bs: 1500, price_usd: 1 };
function config({ one = true, extra = null, texts = {}, ...more } = {}) {
  return {
    enabled: true, available: true, never_sold_out: true, show_sold_out: false, cities_out: [], courier_out: null, offers_by_city: true, no_stock_ok: false, min_units: 1,
    offers: one ? OFFERS.slice(0, 1) : OFFERS, variants: [], product: { id: '77', name: 'Cervimax', image: null }, texts: { ...TEXTS, ...texts },
    cities: [{ id: 1, name: 'Valencia', stock: stock(9), state: 'Carabobo', ...(extra ? { stock_x: stock(9) } : {}) }],
    courier: { companies: ['MRW', 'Zoom'], stock: stock(9), city_id: 1 }, express: { usd: 2, bs: 2220 }, extra,
    pay: { prepaid: true, advisor: true }, pixel: { id: null, content_id: 'x', initiate: false }, colors: {}, contact: null, rate: 100, ts: 1, sig: 'x', ...more,
  };
}
const DETAILS = [{ label: 'Banco', value: 'Banco X (0000)' }, { label: 'Teléfono', value: '0414-0000000' }, { label: 'Cédula', value: 'V-00.000.000' }];
const OFFICES = [{ id: 502, name: 'MRW Lara', state: 'Lara', city: 'Barquisimeto' }];
const visible = (n) => { for (let x = n; x; x = x.parentNode) if (x.hidden) return false; return !!n; };

async function page(cfg, { order = {}, copies = true, storage } = {}) {
  const w = await open(cfg, { storage, answer: (path) => {
    if (path.startsWith('/tienda/oficinas')) return [200, { offices: OFFICES }];
    if (path.startsWith('/tienda/pago')) return [200, { account: { id: 9, details: DETAILS } }];
    if (path === '/tienda/pedidos') return [200, { ok: true, order: 'WEB-2', whatsapp: 'https://wa.me/1', after_hours: false, ...order }];
    return [200, { ok: true }];
  } });
  const copied = [];
  if (copies !== 'vieja') w.env.navigator.clipboard = { writeText: (x) => (copies ? (copied.push(x), Promise.resolve()) : Promise.reject(new Error('no'))) };
  w.env.isSecureContext = true;
  w.env.document.execCommand = () => copies === 'vieja';
  const q = (s) => w.mount.querySelector(s), all = (s) => w.mount.querySelectorAll(s);
  const by = (n, v) => all(`[name="${n}"]`).find((x) => v === undefined || x.value === v);
  const p = {
    ...w, q, all, by, copied,
    set(n, v) { const x = by(n); x.value = v; x.fire('input'); x.fire('change'); return p; },
    radio(n, v) { const x = by(n, v); x.checked = true; x.fire('change'); x.fire('click'); return p; },
    check(s) { const x = q(s).querySelector('input'); x.checked = true; x.fire('change'); return p; },
    async settle() { for (let i = 0; i < 8; i++) await w.tick(); return p; },
    async submit() { q('form').fire('submit'); return p.settle(); },
    async photo() { const f = by('receipt'); f.files = [{}]; f.fire('change'); return p.settle(); },
    home() { return p.set('name', 'Ana Pérez').set('phone', '04141234567').set('where', 'c:1').set('address', 'Av. Bolívar 12'); },
    async pay() { p.home().radio('nvf-pay', 'pago_movil'); await p.submit(); return p.settle(); },
    // la cuenta: [lo que dice, cuánto] de cada línea a la vista
    bill: () => q('.nvf-acct').children.filter(visible).map((n) => [n.firstChild.textContent.replace(/\u00a0/g, ' '), n.lastChild.textContent]),
    steps: (root) => q(root).querySelectorAll('li').map((li) => [li.querySelector('b').textContent, li.lastChild.textContent, li.classList.contains('is-done')]),
  };
  return p;
}
const money = (s) => Number(s.replace(/\D/g, ''));

test('estilo de siempre: ni la clase ni los textos de «Profesional»; un servidor de antes (sin style) también', async () => {
  for (const more of [{}, { style: 'classic' }]) {
    const p = await page(config(more));
    assert.equal(p.q('.is-pro'), null);
    assert.equal(p.q('.nvf-title').textContent, TEXTS.title);
    assert.equal(p.q('.nvf-strip'), null);
    assert.doesNotMatch(p.env.document.getElementById('nvf-style').textContent, /is-pro/);
    assert.match(p.q('.nvf-btn').textContent, /CONFIRMAR PEDIDO · Bs 38\.850/);
  }
  // un servidor de antes que mandara style sin los textos: el de siempre
  const t = { ...TEXTS }; Object.keys(t).filter((k) => k.startsWith('pro_')).forEach((k) => delete t[k]);
  const p = await page({ ...config({ style: 'pro' }), texts: t });
  assert.equal(p.q('.is-pro'), null);
});

test('«Profesional»: sus textos, sin emoji, y los mismos campos de siempre', async () => {
  const a = await page(config()), b = await page(config({ style: 'pro', texts: { title: 'PIDE 👇', cod_notice: '🚚 Gratis en {ciudad}. 😀', pro_button: 'Pedir ✅ Cervimax®' } }));
  const names = (p) => [...new Set(p.all('input,select').map((n) => n.getAttribute('name')).filter(Boolean))].sort();
  assert.deepEqual(names(b), names(a));
  b.home();
  assert.ok(b.q('form').classList.contains('is-pro'));
  assert.equal(b.q('.nvf-title').textContent, 'Completa tu pedido');
  assert.doesNotMatch(b.mount.textContent, /[\u{1F000}-\u{1FFFF}\u2705]/u);
  assert.match(b.q('.nvf-btn').textContent, /^Pedir Cervimax®Pagas al recibir$/); // sin el monto, y dice que paga al recibir
  assert.match(b.q('.nvf-strip').textContent, /Cervimax1 unidadBs 38\.850/);
  assert.equal(b.q('.nvf-total').textContent, 'TotalBs 38.850');
});

test('«Profesional» con varias ofertas: se elige la oferta, sin la franja del producto', async () => {
  const p = await page(config({ style: 'pro', one: false }));
  assert.equal(p.q('.nvf-strip'), null);
  assert.equal(p.all('.nvf-offer').length, 2);
  assert.ok(p.all('.is-kept').some((n) => n.textContent.includes(TEXTS.step_offer)));
});

test('la línea debajo del título siempre es cierta, y si el dueño la vacía no sale', async () => {
  const p = await page(config({ style: 'pro' }));
  const line = () => (visible(p.q('.nvf-headline')) ? p.q('.nvf-headline').textContent : null);
  assert.equal(line(), 'Envío gratis a toda Venezuela. Pagas al recibir en Valencia.'); // sin elegir el lugar
  p.home();
  assert.equal(line(), TEXTS.pro_sub);
  p.set('where', 's:Lara');
  assert.equal(line(), 'Envío gratis por MRW o Zoom. Pagas tu pedido antes del envío.');
  const cod = await page(config({ style: 'pro', pay: { prepaid: false, advisor: false }, courier: null }));
  assert.equal(cod.q('.nvf-headline').textContent, TEXTS.pro_sub_cod);
  const none = await page(config({ style: 'pro', texts: { pro_sub: '' } }));
  assert.equal(visible(none.q('.nvf-headline')), false);
});

test('la garantía y la atención salen con su ✓ solo si tienen texto', async () => {
  const items = async (texts) => (await page(config({ style: 'pro', texts }))).q('.nvf-checks').children.filter(visible).map((n) => n.textContent);
  assert.deepEqual(await items({}), [TEXTS.pro_support]);
  assert.deepEqual(await items({ pro_guarantee: 'Garantía total por 30 días', pro_support: '' }), ['Garantía total por 30 días']);
});

for (const style of ['classic', 'pro']) {
  test(`${style}: la cuenta de «Realiza tu pago» cuadra con el total, con Express y venta extra o sin ellos`, async () => {
    const p = await page(config({ style, one: false, extra: EXTRA }));
    p.radio('nvf-offer', '1');
    await p.pay();
    assert.deepEqual(p.bill(), [['Cervimax × 2', 'Bs 69.930'], ['Total a pagar', 'Bs 69.930']]);
    p.q('.nvf-pay2').querySelector('.nvf-link').fire('click'); await p.settle();
    p.check('.nvf-express').check('.nvf-extra');
    await p.submit();
    const b = p.bill();
    assert.deepEqual(b.map((x) => x[0]), ['Cervimax × 2', 'Delivery Express', 'Funda × 2', 'Total a pagar']);
    assert.equal(b.slice(0, -1).reduce((s, x) => s + money(x[1]), 0), money(b.at(-1)[1]));
    assert.equal(money(b.at(-1)[1]), 69930 + 2220 + 1500);
    assert.equal(money(p.q('.nvf-pm-amount').querySelector('b').textContent), money(b.at(-1)[1])); // y es el que copia
  });

  test(`${style}: «Copiar todos los datos» y uno por uno`, async () => {
    const p = await page(config({ style }));
    assert.equal(visible(p.q('.nvf-copy-all')), false); // hasta que carga la cuenta, no
    await p.pay();
    const all = p.q('.nvf-copy-all');
    assert.equal(visible(all), true);
    all.fire('click'); await p.settle();
    assert.equal(p.copied[0], 'Pago móvil\nBanco: Banco X (0000)\nTeléfono: 0414-0000000\nCédula: V-00.000.000\nMonto: 38850');
    const one = p.all('.nvf-copy');
    assert.equal(one.length, 4);
    one.forEach((b) => b.fire('click')); await p.settle();
    assert.deepEqual(p.copied.slice(1), ['38850', ...DETAILS.map((d) => d.value)]);
    assert.equal(all.textContent, TEXTS.copy_all); // vuelve a su letra (en la prueba, enseguida)
    assert.equal(one[1].getAttribute('aria-label'), 'Copiar Banco');
  });

  test(`${style}: si el navegador no deja copiar, prueba la forma vieja; si tampoco, lo dice`, async () => {
    const no = await page(config({ style }), { copies: false });
    await no.pay();
    no.q('.nvf-copy-all').fire('click'); await no.settle();
    assert.ok(no.all('.nvf-pm-alert').some((n) => visible(n) && n.textContent === TEXTS.copy_failed));
    const old = await page(config({ style }), { copies: 'vieja' });
    await old.pay();
    old.q('.nvf-copy-all').fire('click'); await old.settle();
    assert.ok(!old.all('.nvf-pm-alert').some((n) => visible(n) && n.textContent));
  });

  test(`${style}: el aviso de que no dejó copiar sale justo debajo de lo que tocó`, async () => {
    const p = await page(config({ style }), { copies: false });
    await p.pay();
    const notice = () => p.all('.nvf-pm-alert').find((n) => n.textContent === TEXTS.copy_failed);
    p.q('.nvf-copy-all').fire('click'); await p.settle();
    assert.equal(p.q('.nvf-copy-all').nextSibling, notice());
    p.all('.nvf-copy')[3].fire('click'); await p.settle();
    assert.equal(p.all('.nvf-pm-row')[3].nextSibling, notice());
    assert.equal(visible(notice()), true);
  });

  test(`${style}: volvió del banco y el monto ya era otro: ni le dice cuánto pagó ni que no paga nada más`, async () => {
    const storage = new Map();
    await (await page(config({ style }), { storage })).pay();
    const up = (price) => ({ offers: [{ ...OFFERS[0], price_bs: price }] });
    const p = await page(config({ style, ...up(40250) }), { storage });
    const notice = (root) => root.querySelectorAll('.nvf-pm-alert').find((n) => visible(n) && n.textContent);
    assert.equal(notice(p.q('form')).textContent, 'El monto a pagar se actualizó: ahora es Bs 40.250. Si ya pagaste Bs 38.850, sube ese comprobante y te escribimos por WhatsApp si falta algo.');
    if (style === 'pro') assert.equal(notice(p.q('.nvf-p2-sum')), notice(p.q('form'))); // al lado del total
    const want = [[TEXTS.next_receipt, TEXTS.next_receipt_note, false], [TEXTS.next_check, TEXTS.next_check_moved, false], [TEXTS.next_home, TEXTS.next_home, false]]; // la última, sin detalle
    assert.deepEqual(p.steps('.nvf-next'), want);
    // cambia su pedido: el aviso dice el total de ahora
    p.q('.nvf-pay2').querySelector('.nvf-link').fire('click'); await p.settle();
    p.check('.nvf-express'); await p.submit();
    assert.match(notice(p.q('form')).textContent, /ahora es Bs 42\.470\. Si ya pagaste Bs 38\.850/);
    await p.photo();
    assert.deepEqual(p.steps('.nvf-next'), want);
    await p.submit();
    assert.equal(p.calls.find((x) => x[0] === '/tienda/pedidos')[1].seen_total, 38850);
    const text = p.q('.nvf-done').textContent;
    assert.match(text, /Comprobante recibido/);
    assert.ok(text.includes(TEXTS.next_check_moved));
    assert.doesNotMatch(text, /Bs \d|no pagas nada más/);
  });

  test(`${style}: qué pasa después, a domicilio: antes de confirmar y en «gracias»`, async () => {
    const p = await page(config({ style }));
    await p.pay();
    assert.deepEqual(p.steps('.nvf-next'), [[TEXTS.next_receipt, TEXTS.next_receipt_note, false], [TEXTS.next_check, TEXTS.next_check_note, false], [TEXTS.next_home, TEXTS.next_home_note, false]]);
    await p.photo(); await p.submit();
    const s = p.steps('.nvf-done');
    assert.deepEqual(s.map((x) => x[2]), [true, false, false]);
    assert.deepEqual(s[0].slice(0, 2), ['Comprobante recibido', 'Bs 38.850 por pago móvil.']);
    assert.deepEqual(s[2].slice(0, 2), [TEXTS.next_home, TEXTS.next_home_note]);
    assert.match(p.q('.nvf-done').textContent, /WEB-2/);
    assert.equal(p.q('.nvf-done').classList.contains('is-pro'), style === 'pro');
  });

  test(`${style}: por encomienda se envía y se retira: nunca «te llevamos»`, async () => {
    const p = await page(config({ style }));
    p.set('name', 'Ana Pérez').set('phone', '04141234567').set('where', 's:Lara').radio('nvf-company', 'MRW'); await p.settle();
    p.set('office', '502').set('id_number', 'V-12345678');
    await p.submit();
    const last = ['Enviamos tu pedido por MRW', TEXTS.next_courier_note];
    assert.deepEqual(p.steps('.nvf-next')[2].slice(0, 2), last);
    await p.photo(); await p.submit();
    assert.deepEqual(p.steps('.nvf-done')[2].slice(0, 2), last);
    assert.doesNotMatch(p.q('.nvf-done').textContent, /Te llevamos tu pedido/);
  });

  test(`${style}: al recibir, sin hablar de comprobante; repetido, sin la lista; fuera de horario, con el horario`, async () => {
    const cod = await page(config({ style }));
    cod.home(); await cod.submit();
    assert.deepEqual(cod.steps('.nvf-done').map((x) => x[0]), ['Pedido recibido', 'Confirmas por WhatsApp', 'Te llevamos tu pedido']);
    assert.doesNotMatch(cod.q('.nvf-done').textContent, /comprobante|validando|stock|agotad/i);

    const again = await page(config({ style }), { order: { duplicate: true, changed: true } });
    again.home(); await again.submit();
    assert.equal(again.q('.nvf-done').querySelector('.nvf-next-list'), null);

    const late = await page(config({ style }), { order: { after_hours: true, hours: 'de lunes a sábado, de 8 a 7', when: 'Mañana' } });
    await late.pay(); await late.photo(); await late.submit();
    assert.match(late.q('.nvf-done').textContent, /de lunes a sábado, de 8 a 7/);
    assert.equal(late.steps('.nvf-done')[1][0], TEXTS.next_check); // no promete «en unos minutos»
  });
}

test('con una asesora no sale la lista: lo dice su texto', async () => {
  const p = await page(config({ style: 'pro' }));
  p.set('name', 'Ana Pérez').set('phone', '04141234567').set('where', 's:Lara').radio('nvf-company', 'MRW'); await p.settle();
  p.set('office', '502').set('id_number', 'V-12345678').radio('nvf-cpay', 'asesora');
  await p.submit();
  assert.ok(p.q('.nvf-done'));
  assert.equal(p.q('.nvf-next-list'), null);
});

test('el estilo «Profesional» va antes del estilo propio, no le gana, y sus esquinas son de 8 y 12 como mucho', () => {
  const src = readFileSync(process.env.CARGADOR || new URL('../../resources/storefront/cargador.js', import.meta.url), 'utf8');
  const cut = (a, b) => src.slice(src.indexOf(a), src.indexOf(b, src.indexOf(a)));
  const make = (supports) => new Function('CSS', `${cut('  function parseColor(v) {', '  function vivid')}; ${cut('  function readable(', '  // Los 16 colores')}; ${cut('  var PLAIN_CSS =', '  var ICONS = {')}; return css;`)({ supports: () => supports });
  const css = make(true);
  const COLORS = { border: '#DDDDDD', text: '#222222', badge: '#2EA44F', badge_text: '#FFFFFF' };
  const own = '#nuviora-pedido .nvf-btn{background:red}';
  const s = css({ colors: COLORS, radius: 22, style: 'pro', css: own });
  assert.ok(s.endsWith(own));
  assert.ok(s.indexOf('is-pro') < s.lastIndexOf('.nvf-flat{'));
  assert.match(s, /\.is-pro\{--nvf-radius:8px;--nvf-card:12px;/);
  assert.match(css({ colors: COLORS, radius: 4, style: 'pro' }), /--nvf-radius:4px;--nvf-card:6px;/);
  assert.match(css({ colors: COLORS, radius: 0, style: 'pro' }), /--nvf-radius:0px;--nvf-card:0px;/);
  assert.match(s, /#nuviora-pedido :where\(\.is-pro\) \.nvf-btn\{/);
  assert.doesNotMatch(s.slice(s.indexOf('.is-pro{')), /&[ .]|undefined|NaN|uppercase|dashed/); // la única mayúscula que hay es la de siempre, antes
  // la etiqueta: el verde de siempre con letra blanca no se lee (3,2 a 1): más oscuro; el azul de Cervimax queda igual
  assert.match(s, /\.is-pro\{[^}]*--nvf-badge:#25833F;/);
  assert.match(css({ colors: { ...COLORS, badge: '#004A97' }, radius: 8, style: 'pro' }), /\.is-pro\{[^}]*--nvf-badge:#004A97;/);
  assert.match(s, /:where\(\.is-pro\) \.nvf-saving\{[^}]*color:var\(--nvf-text\)/);
  // un teléfono viejo sin :where()
  assert.doesNotMatch(make(false)({ colors: COLORS, radius: 8, style: 'pro' }), /:where\(\.is-pro\)/);
  assert.equal(css({ colors: COLORS, radius: 8, style: 'classic' }), css({ colors: COLORS, radius: 8 }));
});
