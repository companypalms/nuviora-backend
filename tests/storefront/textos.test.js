// Los textos y las secuencias del formulario (dueño, 22/12/2026: «evalua cada logica y secuencia para que todo este bien»), la
// página: corre resources/storefront/cargador.js entero con un navegador de mentira (mini-dom.js) y los textos de verdad:
//   node --test "tests/storefront/*.test.js"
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
    pay: { prepaid: true, advisor: true }, pixel: { id: null, content_id: 'x', initiate: false }, colors: {}, rate: 100, ts: 1, sig: 'x', extra: null, express: null, ...more,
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
const refuse = () => [422, { ok: false, fields: ['pay'] }];

/* ---------- 1. la forma de pago que el servidor ya no acepta ---------- */
test('B1: pagó y su forma de pago ya no se acepta: no se le cambia nada, no paga otra vez y ve el WhatsApp; nunca un bucle', async () => {
  const p = await page(config(), { orders: refuse });
  await p.toPay(); await p.photo(); await p.submit();
  for (let i = 0; i < 2; i++) {
    assert.equal(p.msg(), TEXTS.pay_not_now_paid);
    assert.equal(p.stage(), 2);
    assert.match(p.contact(), /Ya hice el pago móvil de Bs 1\.000/);
    await p.submit();
  }
  assert.deepEqual(p.sent().map((o) => o.payment), ['pago_movil', 'pago_movil', 'pago_movil']); // nunca «al recibir»
  assert.deepEqual(p.errors(), []);
});

test('B1: todavía no pagó: esa forma deja de salir, elige otra y nada se envía solo', async () => {
  const p = await page(config(), { check: refuse });
  await p.toPay();
  assert.deepEqual([p.msg(), p.stage(), p.sent().length], [TEXTS.pay_not_now, 1, 0]);
  assert.equal(visible(p.by('nvf-pay', 'pago_movil')), false);
  assert.equal(p.contact(), null);
  await p.submit();
  assert.deepEqual(p.sent().map((o) => o.payment), ['cod']);

  const q = await page(config(), { orders: (b) => (b.payment === 'asesora' ? refuse() : [200, OK]) });
  await q.lara(); q.pay('asesora'); await q.submit();
  assert.equal(q.msg(), TEXTS.pay_not_now);
  assert.equal(visible(q.by('nvf-cpay', 'asesora')), false);
  assert.equal(visible(q.by('nvf-cpay', 'pago_movil')), true);
  await q.submit();
  assert.equal(q.stage(), 2); // sigue por la que queda
});

/* ---------- 2. el mensaje de WhatsApp ---------- */
test('B2: el mensaje dice que pagó solo con su foto y con lo que pagó; sin foto pide ayuda; sin lugar no deja «Entrega: .»', async () => {
  const limit = () => [429, { ok: false, message: 'Tope' }];
  const p = await page(config(), { orders: limit });
  await p.toPay(); await p.photo(); await p.submit();
  p.offer(2); // cambió después de pagar: lo que pagó
  assert.match(p.contact(), /Ya hice el pago móvil de Bs 1\.000/);

  const q = await page(config(), { hook: (x) => (x.startsWith('/tienda/pago') ? null : undefined) });
  await q.toPay();
  assert.equal(q.contact(), 'Hola, soy Ana Pérez (04141234567). Necesito ayuda con mi pedido: 1 Faja. Entrega: Valencia, Av. Bolívar 12. Total: Bs 1.000.');
  q.q('.nvf-pay2').querySelector('.nvf-link').fire('click');
  q.where('');
  q.q('.nvf-contact').fire('click'); // los datos de ese momento
  assert.equal(q.contact(), 'Hola, soy Ana Pérez (04141234567). Necesito ayuda con mi pedido: 1 Faja. Total: Bs 1.000.');
});

/* ---------- 3. la empresa ---------- */
test('B3: falta la empresa: se dice debajo de las empresas, con el cursor ahí, y se borra al elegir', async () => {
  const p = await page(config());
  await p.lara(false); await p.submit();
  assert.deepEqual(p.errors(), [TEXTS.error_company]);
  assert.equal(p.q('.nvf-companies').nextSibling.textContent, TEXTS.error_company);
  assert.equal(p.by('nvf-company', 'MRW').focused, true);
  assert.equal(p.msg(), '');
  p.radio('nvf-company', 'Zoom');
  assert.deepEqual(p.errors(), []);
  assert.equal(p.by('nvf-company', 'MRW').getAttribute('aria-invalid'), null);
});

test('B3: con una sola empresa ya viene elegida, con sus oficinas', async () => {
  const p = await page(config({ companies: ['Zoom'] }));
  assert.equal(p.asked('/tienda/oficinas'), 0); // recién cuando hace falta
  p.person().where('s:Lara'); await p.settle();
  assert.equal(p.by('nvf-company', 'Zoom').checked, true);
  assert.deepEqual(p.by('office').options.slice(1).map((o) => o.value), ['502']);
  assert.equal(p.asked('/tienda/oficinas'), 1);
});

/* ---------- 4. la cuenta que no carga ---------- */
test('B4: la cuenta no carga: lo intenta sola una vez, ofrece «Intentar de nuevo» y el WhatsApp sin decir que pagó; al cargar se quita', async () => {
  let up = false;
  const p = await page(config(), { hook: (x) => (x.startsWith('/tienda/pago') && !up ? null : undefined) });
  await p.toPay();
  assert.equal(p.asked('/tienda/pago'), 2);
  assert.ok(p.shows('.nvf-pm-note', TEXTS.pm_error));
  assert.match(p.contact(), /^Hola, soy Ana Pérez .*Necesito ayuda/);
  await p.submit();
  assert.equal(p.msg(), TEXTS.pm_error);
  assert.deepEqual([p.errors(), p.sent().length], [[], 0]); // no le pide la foto de un pago que no pudo hacer
  up = true;
  const retry = p.all('.nvf-link').find((n) => n.textContent === TEXTS.pm_retry);
  retry.fire('click'); await p.settle();
  assert.ok(p.shows('.nvf-pm-row', 'Banco0102Copiar'));
  assert.equal(p.shows('.nvf-pm-note', TEXTS.pm_error), false);
  assert.deepEqual([p.msg(), p.contact()], ['', null]);
  await p.submit();
  assert.deepEqual(p.errors(), [TEXTS.error_receipt]);
});

/* ---------- 5. cada «cargando» con su texto ---------- */
test('B5: las oficinas y la foto no dicen que cargan los datos del pago', async () => {
  const p = await page(config());
  p.person().where('s:Lara').radio('nvf-company', 'MRW');
  assert.equal(p.by('office').textContent, TEXTS.courier_office_loading);
  const q = await page(config());
  await q.toPay();
  const f = q.by('receipt'); f.files = [{}]; f.fire('change');
  assert.equal(q.q('.nvf-upload').textContent, TEXTS.receipt_loading);
  q.q('form').fire('submit');
  assert.equal(q.msg(), TEXTS.receipt_loading);
});

/* ---------- 6. antes de elegir el lugar ---------- */
test('B6: sin elegir el lugar, ni el botón ni la línea del título dicen cómo paga; con todas las ciudades, las nombra', async () => {
  const line = (p) => { const n = p.q('.nvf-headline'); return visible(n) ? n.textContent : null; };
  const p = await page(config({ style: 'pro' }));
  assert.deepEqual([line(p), p.note()], ['Envío gratis a toda Venezuela. Pagas al recibir en Valencia y Caracas.', null]);
  p.home();
  assert.deepEqual([line(p), p.note()], [TEXTS.pro_sub, TEXTS.pro_button_cod]);
  const some = await page(config({ style: 'pro', home: stock(1) }));
  some.offer(2); // en Valencia no alcanza
  assert.equal(line(some), TEXTS.pro_sub_start);
  assert.equal((await page(config())).note(), null); // en el de siempre también
  // sin encomienda posible, como hoy
  const cod = await page(config({ style: 'pro', ship: null }));
  assert.deepEqual([line(cod), cod.note()], [TEXTS.pro_sub, TEXTS.pro_button_cod]);
  // el dueño quitó la línea: no sale
  assert.equal(line(await page(config({ style: 'pro', texts: { pro_sub: '' } }))), null);
});

/* ---------- 7. el hueco antes de elegir el lugar ---------- */
test('B7: antes de elegir el lugar, una tarjeta tranquila en los dos estilos; se va al elegirlo', async () => {
  for (const style of ['classic', 'pro']) {
    const p = await page(config({ style }));
    const w = p.q('.nvf-wait');
    assert.equal(w.querySelector('b').textContent, TEXTS.delivery_wait_title);
    assert.equal(w.lastChild.lastChild.textContent, TEXTS.delivery_wait);
    assert.equal(w.firstChild.getAttribute('aria-hidden'), 'true'); // el camión
    const css = p.env.document.getElementById('nvf-style').textContent;
    for (const rule of css.match(/\.nvf-wait\{[^}]*\}/g)) assert.doesNotMatch(rule, /dashed|border:/);
    p.home();
    assert.equal(visible(w), false);
  }
});

/* ---------- 8. vive en el estado de una ciudad con delivery ---------- */
test('B8: en «Resto del país» eligió el estado de una ciudad con delivery: se le ofrece llevárselo, conserva lo escrito y puede seguir por encomienda', async () => {
  // como en la tienda: la ciudad se llama igual que el estado
  const p = await page(config({ name: 'Carabobo' }));
  assert.deepEqual(p.by('where').options.filter((o) => o.textContent === 'Carabobo').map((o) => o.value), ['c:1', 's:Carabobo']);
  p.person().where('s:Carabobo').set('id_number', 'V-12345678');
  const box = p.q('.nvf-try');
  assert.ok(visible(box));
  assert.equal(box.textContent, '¿Prefieres recibirlo en tu casa? En Carabobo te lo llevamos gratis.Recibirlo en mi dirección');
  assert.equal(visible(p.by('id_number')), true); // el de un pueblo sigue por encomienda si quiere
  box.querySelector('button').fire('click');
  assert.deepEqual([p.by('where').value, visible(p.by('address')), p.by('name').value, p.by('phone').value], ['c:1', true, 'Ana Pérez', '04141234567']);
  p.set('address', 'Av. Bolívar 12'); await p.submit();
  assert.deepEqual([p.sent()[0].city, p.sent()[0].payment], [1, 'cod']);

  const q = await page(config({ home: stock(1) }));
  q.where('s:Carabobo'); assert.ok(visible(q.q('.nvf-try'))); // Valencia, por su estado
  q.offer(2); assert.equal(visible(q.q('.nvf-try')), false); // ahí no alcanza
  q.offer(1).where('s:Lara'); assert.equal(visible(q.q('.nvf-try')), false);
});

/* ---------- 9. el título por encomienda ---------- */
test('B9: el título «paga al recibirlo» no sale por encomienda; uno del dueño que no lo dice, se queda', async () => {
  const p = await page(config());
  p.where('s:Lara'); assert.equal(p.q('.nvf-title').textContent, TEXTS.title_courier);
  p.where('c:1'); assert.equal(p.q('.nvf-title').textContent, TEXTS.title);
  const q = await page(config({ texts: { title: 'PIDE TU FAJA' } }));
  q.where('s:Lara'); assert.equal(q.q('.nvf-title').textContent, 'PIDE TU FAJA');
});

/* ---------- 10. el paso 2 ---------- */
test('B10: en «Realiza tu pago» siguen la garantía y la atención; al volver del banco se le dice que no pague dos veces, hasta que sube la foto', async () => {
  const storage = new Map();
  const cfg = config({ style: 'pro', texts: { pro_guarantee: 'Cambios en 7 días' } });
  const p = await page(cfg, { storage });
  await p.toPay();
  assert.ok(p.q('.nvf-checks').classList.contains('nvf-p2keep'));
  assert.deepEqual(p.q('.nvf-checks').children.filter(visible).map((n) => n.textContent), ['Cambios en 7 días', TEXTS.pro_support]);
  assert.equal(p.shows('.nvf-notice', TEXTS.pay_back), false); // todavía no se ha ido
  const back = await page(cfg, { storage });
  await back.settle();
  assert.equal(back.stage(), 2);
  assert.ok(back.shows('.nvf-notice', TEXTS.pay_back));
  await back.photo();
  assert.equal(back.shows('.nvf-notice', TEXTS.pay_back), false);
});

/* ---------- 11. el aviso junto al botón ---------- */
test('B11: el aviso junto al botón se borra al cambiar el lugar, la oferta, la talla o cómo paga', async () => {
  const changes = [(p) => p.where('c:2'), (p) => p.offer(2), (p) => p.set('size', String(M)), (p) => p.pay('pago_movil')];
  for (const change of changes) {
    const p = await page(config({ sizes: true, home: stock(3, 3, 3), other: stock(3, 3, 3), ship: stock(3, 3, 3) }), { orders: () => [429, { ok: false, message: 'Tope' }] });
    p.home().set('size', String(S)); await p.submit();
    assert.equal(p.msg(), 'Tope');
    p.set('address', 'Av. Bolívar 13'); assert.equal(p.msg(), 'Tope'); // un dato no lo borra
    change(p);
    assert.equal(p.msg(), '');
  }
});

/* ---------- 13. «gracias» ---------- */
test('B13: el mismo pedido otra vez no se lleva solo a WhatsApp; con asesora y cerrado, cuándo le escriben; sin enlace, no se lo promete', async () => {
  const seen = () => new Map([['nvf-ok:WEB-1', '1']]); // este navegador ya le había dado las gracias por ese pedido
  const thanks = async (more, { how, style = 'classic' } = {}) => {
    const p = await page(config({ style }), { orders: () => [200, { ...OK, ...more }], storage: more.duplicate ? seen() : new Map() });
    if (how === 'asesora') { await p.lara(); p.pay('asesora'); } else p.home();
    await p.submit();
    return { text: p.q('.nvf-done').textContent, left: p.env.location.href === 'https://wa.me/1', link: !!p.q('.nvf-done').querySelector('a') };
  };
  for (const style of ['classic', 'pro']) {
    const same = await thanks({ duplicate: true, changed: false }, { style });
    assert.ok(same.text.includes(T('repeat_done_text', { pedido: 'WEB-1' })));
    assert.deepEqual([same.left, same.link], [false, true]);
    const changed = await thanks({ duplicate: true, changed: true }, { style });
    assert.ok(changed.text.includes(T('repeat_changed_text', { pedido: 'WEB-1' })));
    assert.equal(changed.left, true);
    const night = await thanks({ payment: 'asesora', after_hours: true, when: 'Mañana a partir de las 8:00 a. m.' }, { how: 'asesora', style });
    assert.ok(night.text.includes('Tu pedido ya quedó registrado. Mañana a partir de las 8:00 a. m., te escribimos por WhatsApp'));
    assert.ok((await thanks({ payment: 'asesora' }, { how: 'asesora', style })).text.includes(TEXTS.thanks_advisor));
    const plain = await thanks({ whatsapp: null }, { style });
    assert.ok(plain.text.includes(TEXTS.thanks_text_plain));
    assert.doesNotMatch(plain.text, /WhatsApp/);
    assert.equal((await thanks({}, { style })).left, true); // uno nuevo, como siempre
  }
});

/* ---------- 14. las oficinas que no cargan ---------- */
test('B14: si las oficinas no cargan se pueden escribir, no se guarda «no hay» y la otra empresa no lo hereda', async () => {
  let up = false;
  const p = await page(config(), { hook: (x) => (x.includes('empresa=MRW') && !up ? null : undefined) });
  p.person().where('s:Lara').radio('nvf-company', 'MRW'); await p.settle();
  assert.deepEqual([visible(p.by('office_text')), visible(p.by('office'))], [true, false]);
  p.radio('nvf-company', 'Zoom'); await p.settle();
  assert.deepEqual([visible(p.by('office_text')), visible(p.by('office'))], [false, true]);
  up = true;
  p.radio('nvf-company', 'MRW'); await p.settle();
  assert.deepEqual([visible(p.by('office')), p.by('office').options.slice(1).map((o) => o.value)], [true, ['502']]);
  assert.equal(p.asked('empresa=MRW'), 2);
  p.by('nvf-company', 'MRW').fire('click'); // ya cargaron: no se piden más
  assert.equal(p.asked('empresa=MRW'), 2);
});

test('B14: tocar otra vez la misma empresa vuelve a pedir la lista; «No encuentro mi oficina» que tocó él se queda', async () => {
  let up = false;
  const p = await page(config(), { hook: (x) => (x.includes('oficinas') && !up ? [200, { offices: [] }] : undefined) });
  p.person().where('s:Lara').radio('nvf-company', 'MRW'); await p.settle();
  up = true;
  p.by('nvf-company', 'MRW').fire('click'); await p.settle();
  assert.equal(visible(p.by('office')), true);
  p.all('.nvf-link').find((n) => n.textContent === TEXTS.courier_office_missing).fire('click');
  p.radio('nvf-company', 'Zoom'); await p.settle();
  assert.equal(visible(p.by('office_text')), true);
});

/* ---------- 15. la talla que no se puede enviar ---------- */
test('B15: la talla que no se puede enviar se dice también junto al lugar, hasta que elige otra', async () => {
  const p = await page(config({ sizes: true, home: stock(3, 3, 3), other: stock(3, 3, 3), ship: stock(3, 0, 3) }));
  p.set('size', String(S)).where('s:Lara'); await p.settle();
  const text = T('size_not_shipped', { talla: 'S' });
  assert.ok(p.shows('.nvf-offer-note', text));
  assert.equal(p.all('.nvf-offer-note').find((n) => n.textContent === text).getAttribute('role'), 'status');
  p.offer(2); await p.settle();
  assert.ok(p.shows('.nvf-offer-note', text)); // sigue sin talla
  p.set('size', String(M));
  assert.equal(p.shows('.nvf-offer-note', text), false);
});

/* ---------- 16. accesibilidad ---------- */
test('B16: la oferta y la foto se llaman como se ven, el aviso a domicilio no se repite y «tu foto está lista» se anuncia', async () => {
  const p = await page(config());
  assert.equal(p.by('nvf-offer').getAttribute('aria-label'), null);
  assert.equal(p.by('phone').getAttribute('aria-describedby'), 'nvf-phone-tip nvf-phone-err');
  assert.equal(p.all('[id="nvf-phone-tip"]')[0].textContent, TEXTS.phone_hint);
  p.home();
  const note = p.all('.nvf-notice-ok').find((n) => n.textContent === T('cod_notice', { ciudad: 'Valencia' }));
  assert.equal(note.getAttribute('role'), 'status');
  const said = note.firstChild;
  p.pay('pago_movil').set('reference', 'x');
  assert.equal(note.firstChild, said); // no se vuelve a escribir
  await p.submit();
  assert.equal(p.by('receipt').getAttribute('aria-label'), null);
  assert.equal(p.q('.nvf-upload').textContent, TEXTS.receipt_button);
  await p.photo();
  assert.ok(p.all('.nvf-sr').some((n) => n.getAttribute('role') === 'status' && n.textContent === TEXTS.receipt_ready));
});

test('B16: «Ahorras» se lee (4,5 o más) también con el color de la oferta de siempre', async () => {
  const lum = (h) => { const [r, g, b] = [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255).map((x) => (x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4)); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
  const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m); return (x + 0.05) / (y + 0.05); };
  const colors = { offer_selected: '#2EA44F', offer_selected_bg: '#E3F5E8', background: '#FFFFFF', text: '#333333' };
  const p = await page(config({ colors }));
  const css = p.env.document.getElementById('nvf-style').textContent;
  const save = /--nvf-save:(#[0-9A-Fa-f]{6})/.exec(css)[1];
  assert.ok(ratio(colors.offer_selected, colors.offer_selected_bg) < 4.5);
  assert.ok(ratio(save, colors.offer_selected_bg) >= 4.5 && ratio(save, colors.background) >= 4.5);
  assert.match(css, /\.nvf-saving\{[^}]*var\(--nvf-save\)/);
});

/* ---------- 19. un servidor de antes ---------- */
const NEW = ['delivery_wait_title', 'phone_hint', 'pay_label_one', 'pro_sub_start', 'pro_sub_start_cities', 'courier_office_loading', 'courier_try_city', 'courier_try_city_button',
  'size_placeholder', 'error_size', 'error_name', 'error_address', 'error_state', 'error_company', 'send_failed_paid', 'send_contact_message_check', 'pay_not_now', 'pay_not_now_paid',
  'shipping_start', 'pm_retry', 'receipt_loading', 'receipt_ready', 'pay_back', 'thanks_advisor_closed', 'thanks_text_plain', 'repeat_done_text', 'title_courier'];
test('B19: con un servidor de antes (sin los textos nuevos) todo sale con los de antes: nunca «undefined»', async () => {
  for (const k of NEW) assert.ok(TEXTS[k], k);
  const texts = Object.fromEntries(NEW.map((k) => [k, undefined]));
  const clean = (p) => assert.doesNotMatch(p.mount.textContent + p.msg?.(), /undefined|null/);
  for (const style of ['classic', 'pro']) {
    const p = await page(config({ style, texts, sizes: true, home: stock(3, 3, 3), other: null, ship: stock(3, 3, 3) }), { hook: (x) => (x.startsWith('/tienda/pago') ? null : undefined), orders: () => [500, {}] });
    clean(p); await p.submit(); clean(p);
    p.where('s:Carabobo'); await p.submit(); clean(p);
    assert.ok(p.errors().includes(TEXTS.error_office)); // la empresa, con el de antes
    assert.equal(p.by('size').options[0].textContent, TEXTS.size_label);
    p.set('size', String(S)); await p.toPay(); clean(p);
    await p.photo(); await p.submit(); clean(p);
    assert.equal(p.msg(), TEXTS.send_failed);
    assert.ok(p.contact());
    const r = await page(config({ style, texts }), { orders: () => [200, { ok: true, order: 'WEB-1', whatsapp: null, duplicate: true }], storage: new Map([['nvf-ok:WEB-1', '1']]) });
    r.home(); await r.submit();
    assert.ok(r.q('.nvf-done').textContent.includes(T('repeat_text', { pedido: 'WEB-1' })));
  }
});

/* ---------- los textos: que salgan donde dicen ---------- */
test('«Así pagas tu pedido» solo cuando hay una sola forma de pagar', async () => {
  const p = await page(config({ pay: { prepaid: true, advisor: false } }));
  p.where('s:Lara'); assert.ok(p.shows('.nvf-sub', TEXTS.pay_label_one));
  p.where('c:1'); assert.ok(p.shows('.nvf-sub', TEXTS.pay_label));
  const q = await page(config());
  q.where('s:Lara'); assert.ok(q.shows('.nvf-sub', TEXTS.pay_label));
});

test('el Delivery Express queda como estaba (dueño, 22/12/2026)', async () => {
  const p = await page(config({ home: stock(0), ship: null, express: { usd: 2, bs: 200 } }));
  p.home();
  assert.ok(visible(p.q('.nvf-express')));
  assert.ok(p.q('.nvf-express').textContent.includes(TEXTS.express_note));
});

/* ---------- la revisión del 22/12/2026 ---------- */
const kinds = (p) => { p.env.document.visibilityState = 'hidden'; p.docOn.visibilitychange.forEach((fn) => fn()); return p.beacons.flatMap((b) => b[1].kinds || []); };
const later = () => { let go; const wait = new Promise((ok) => { go = ok; }); return { wait, go }; };
const LIMIT = 'En este momento no podemos recibir tu pedido. Inténtalo de nuevo más tarde, por favor.';

test('B13: con mala señal el pedido entra y la respuesta se pierde: el reintento («repetido») es su primera vez: su texto, WhatsApp y el Lead', async () => {
  for (const how of ['cod', 'pago_movil', 'saving', 'otra vez']) {
    let n = 0;
    const lost = how === 'otra vez' ? 4 : 1; // las 4 de una tanda sin red: vuelve a tocar él
    const storage = new Map();
    const p = await page(config(), { storage, orders: (b) => (n++ < lost ? (how === 'saving' ? [409, { ok: false, saving: true, message: 'Guardando' }] : null)
      : [200, { ...OK, id: 7, duplicate: true, changed: false, payment: b.payment }]) });
    const timer = p.env.setTimeout;
    p.env.setTimeout = (fn, ms) => timer(fn, ms === 8000 || ms === 4000 || ms === 6000 ? 1000 : ms); // las esperas largas de la página
    const leads = [];
    p.env.fbq = (...a) => leads.push(a[1]);
    if (how === 'pago_movil') { await p.toPay(); await p.photo(); await p.submit(); await p.settle(); } else { p.home(); await p.submit(); await p.settle(); }
    if (how === 'otra vez') { assert.equal(p.msg(), TEXTS.send_failed); await p.submit(); }
    await p.settle();
    const text = p.q('.nvf-done').textContent;
    assert.doesNotMatch(text, /no se duplicó/, how);
    assert.ok(text.includes(how === 'pago_movil' ? TEXTS.thanks_prepaid_open : TEXTS.thanks_text), how);
    assert.equal(p.env.location.href, 'https://wa.me/1', how);
    assert.equal(leads.filter((x) => x === 'Lead').length, 1, how);
    assert.ok(kinds(p).includes('whatsapp'), how);
    // y si después lo vuelve a hacer, ya lo sabe: no se le lleva solo
    const again = await page(config(), { storage, orders: () => [200, { ...OK, duplicate: true, changed: false }] });
    again.home(); await again.submit();
    assert.ok(again.q('.nvf-done').textContent.includes(T('repeat_done_text', { pedido: 'WEB-1' })), how);
    assert.notEqual(again.env.location.href, 'https://wa.me/1', how);
  }
});

test('B4/B5: «Cargando los datos del pago…» junto al botón se va cuando carga la cuenta y, si falla, dice que falló', async () => {
  for (const ok of [true, false]) {
    const { wait, go } = later();
    const p = await page(config(), { hook: (x) => (x.startsWith('/tienda/pago') ? wait : undefined) });
    await p.toPay(); await p.submit();
    assert.equal(p.msg(), TEXTS.pm_loading);
    go(ok ? [200, { account: { id: 9, details: [{ label: 'Banco', value: '0102' }] } }] : null); await p.settle();
    assert.equal(p.msg(), ok ? '' : TEXTS.pm_error);
  }
});

test('«Todavía no pagas nada» no se le dice a quien ya vio la cuenta o subió su foto', async () => {
  for (const style of ['classic', 'pro']) {
    const p = await page(config({ style }));
    const note = style === 'pro' ? TEXTS.pro_no_charge : TEXTS.continue_note, sel = style === 'pro' ? 'li' : '.nvf-cont-note';
    p.home().pay('pago_movil');
    assert.ok(p.shows(sel, note));
    await p.submit(); await p.photo();
    p.q('.nvf-pay2').querySelector('.nvf-link').fire('click');
    assert.equal(p.stage(), 1);
    assert.equal(p.shows(sel, note), false);
  }
});

test('B1: ya pagó, el servidor no acepta su pago y elige al recibir: sigue leyendo que no pague otra vez, con el WhatsApp', async () => {
  const p = await page(config(), { orders: refuse });
  await p.toPay(); await p.photo(); await p.submit();
  p.q('.nvf-pay2').querySelector('.nvf-link').fire('click');
  p.pay('cod');
  assert.ok(p.shows('.nvf-notice', TEXTS.pay_not_now_paid));
  assert.equal(p.shows('.nvf-notice', TEXTS.pay_receipt_kept), false);
  assert.ok(p.contact());
});

test('B1: sin «Tu WhatsApp» no se le pide escribir a un número que no sale', async () => {
  const p = await page(config({ contact: null }), { orders: refuse });
  await p.toPay(); await p.photo(); await p.submit();
  assert.deepEqual([p.msg(), p.contact()], [TEXTS.send_failed_paid, null]);
});

test('B1: a domicilio, sin «Pagar ahora» sigue a la vista cómo paga: «Así pagas tu pedido» y «Pagar al recibir» marcado', async () => {
  const p = await page(config(), { check: refuse });
  await p.toPay();
  assert.ok(visible(p.by('nvf-pay', 'cod')) && p.by('nvf-pay', 'cod').checked);
  assert.ok(p.shows('.nvf-sub', TEXTS.pay_label_one));
});

test('quien ya subió su foto y choca con un tope o el formulario apagado lee que no pague otra vez, con el WhatsApp; sin foto, el mensaje del servidor', async () => {
  for (const [answer, text] of [[[404, { ok: false, message: LIMIT }], TEXTS.pay_not_now_paid], [[429, { ok: false, message: LIMIT }], TEXTS.pay_not_now_paid],
    [[422, { ok: false, message: LIMIT }], TEXTS.pay_not_now_paid], [[429, { ok: false, busy: true }], TEXTS.send_failed_paid]]) {
    const p = await page(config(), { orders: () => answer });
    await p.toPay(); await p.photo(); await p.submit();
    assert.equal(p.msg(), text);
    assert.match(p.contact(), /Ya hice el pago móvil/);
  }
  const q = await page(config(), { orders: () => [429, { ok: false, message: LIMIT }] });
  q.home(); await q.submit();
  assert.deepEqual([q.msg(), q.contact()], [LIMIT, null]);
  // con la foto, volvió al paso 1 y la revisión ya no lo deja pasar
  let shut = false;
  const r = await page(config(), { check: () => (shut ? [404, { ok: false, message: LIMIT }] : [200, { ok: true }]) });
  await r.toPay(); await r.photo();
  r.q('.nvf-pay2').querySelector('.nvf-link').fire('click');
  shut = true; await r.submit();
  assert.equal(r.msg(), TEXTS.pay_not_now_paid);
});

test('B14: la lista no cargó y toca «Elige tu oficina»: se vuelve a pedir (no una lista vacía)', async () => {
  let up = false;
  const p = await page(config(), { hook: (x) => (x.includes('oficinas') && !up ? null : undefined) });
  p.person().where('s:Lara').radio('nvf-company', 'MRW'); await p.settle();
  const back = p.all('.nvf-link').find((n) => visible(n) && n.textContent === TEXTS.courier_office_placeholder);
  const asked = p.asked('/tienda/oficinas');
  back.fire('click'); await p.settle();
  assert.equal(p.asked('/tienda/oficinas'), asked + 1);
  assert.equal(visible(p.by('office_text')), true); // sigue sin cargar: la puede escribir
  up = true; back.fire('click'); await p.settle();
  assert.deepEqual([visible(p.by('office')), p.by('office').options.slice(1).map((o) => o.value)], [true, ['502']]);
});

test('la oferta se apagó con la página abierta: el botón nunca se queda mudo', async () => {
  const gone = () => [422, { ok: false, fields: ['offer'] }];
  const p = await page(config(), { orders: gone });
  p.home(); await p.submit();
  assert.equal(p.msg(), TEXTS.stock_retry);
  const q = await page(config(), { check: gone });
  await q.toPay();
  assert.equal(q.msg(), TEXTS.stock_retry); // nunca «Completa este dato» sin un campo marcado
});

test('B11: «Puede que tu pedido ya haya entrado» no se borra al cambiar la oferta', async () => {
  const storage = new Map();
  const a = await page(config(), { storage, orders: () => null });
  await a.toPay(); await a.photo(); await a.submit();
  const key = [...storage.keys()].find((k) => k.startsWith('nvf_envio_'));
  storage.set(key, JSON.stringify({ ...JSON.parse(storage.get(key)), at: Date.now() - 31 * 60000 }));
  for (const k of [...storage.keys()]) if (k.startsWith('nvf_p1_')) storage.delete(k);
  const p = await page(config(), { storage });
  p.home(); await p.submit();
  assert.deepEqual([p.msg(), p.sent().length], [TEXTS.pay_maybe_sent, 0]);
  p.offer(2);
  assert.equal(p.msg(), TEXTS.pay_maybe_sent);
});

test('con una sola empresa no se le pide elegirla; y el WhatsApp vacío se pide con su ejemplo', async () => {
  const one = await page(config({ companies: ['Zoom'] })), two = await page(config());
  one.where('s:Lara'); two.where('s:Lara');
  assert.deepEqual([one, two].map((p) => p.shows('.nvf-sub', TEXTS.courier_company_label)), [false, true]);
  await two.submit();
  assert.ok(two.errors().includes(TEXTS.error_phone));
});

test('antes de elegir el lugar el resumen dice «Envío»; la cédula vacía dice cuál falta', async () => {
  for (const style of ['classic', 'pro']) {
    const p = await page(config({ style, other: null, home: stock(3, 3, 3), ship: stock(3, 3, 3) }));
    const ship = () => [...p.mount.querySelectorAll('span')].map((e) => e.textContent.trim());
    assert.ok(ship().includes(TEXTS.shipping_start) && !ship().includes(TEXTS.delivery), style);
    p.where('s:Lara'); await p.submit();
    assert.ok(p.mount.textContent.includes(TEXTS.error_id), style);
    assert.ok(p.mount.textContent.includes(TEXTS.courier_shipping), style);
  }
});

/* ---------- «Ventajas de pagar ahora» (dueño, 26/12/2026) ---------- */
const WHY = ['pay_why_1', 'pay_why_2', 'pay_why_3'];
for (const style of ['classic', 'pro']) {
  test(`Ventajas (${style}): a domicilio salen antes de elegir, con la primera frase en negrita, y siguen con cualquiera de las dos`, async () => {
    const p = await page(config({ style }));
    p.home();
    const box = p.q('.nvf-why');
    assert.ok(visible(box));
    assert.equal(p.q('.nvf-why-title').textContent, TEXTS.pay_why_title);
    assert.equal(box.getAttribute('aria-label'), TEXTS.pay_why_title);
    assert.deepEqual(p.q('.nvf-why').querySelectorAll('li').map((n) => n.textContent), WHY.map((k) => TEXTS[k]));
    assert.deepEqual(p.q('.nvf-why').querySelectorAll('b').map((n) => n.textContent), ['No tienes que estar en casa.', 'Lo preparamos antes.', 'Al recibir no pagas nada.']);
    p.pay('pago_movil');
    assert.ok(visible(box));
    p.pay('cod');
    assert.ok(visible(box));
    await p.submit();
    assert.equal(p.sent()[0].payment, 'cod'); // leerlas no cambia cómo paga
  });

  test(`Ventajas (${style}): no salen en la encomienda, sin pago por adelantado ni cuando ahí solo se paga al recibir`, async () => {
    const p = await page(config({ style }));
    await p.lara();
    assert.equal(visible(p.q('.nvf-why')), false);
    const off = await page(config({ style, pay: { prepaid: false, advisor: false } }));
    off.home();
    assert.equal(visible(off.q('.nvf-why')), false);
    const dry = await page(config({ style, home: stock(0), other: null, ship: null }));
    dry.home();
    assert.equal(visible(dry.by('nvf-pay', 'pago_movil')), false);
    assert.equal(visible(dry.q('.nvf-why')), false);
  });

  test(`Ventajas (${style}): si el pago móvil deja de aceptarse, se van con él`, async () => {
    const p = await page(config({ style }), { check: refuse });
    await p.toPay();
    assert.equal(visible(p.by('nvf-pay', 'pago_movil')), false);
    assert.equal(visible(p.q('.nvf-why')), false);
  });
}

test('Ventajas: el texto propio sale tal cual, la línea vacía no sale y sin ninguna (o con ajustes viejos) no hay cuadro', async () => {
  const p = await page(config({ texts: { pay_why_1: 'Una sola frase <b>sin</b> negrita', pay_why_2: '', pay_why_title: '' } }));
  p.home();
  assert.deepEqual(p.q('.nvf-why').querySelectorAll('li').map((n) => n.textContent), ['Una sola frase <b>sin</b> negrita', TEXTS.pay_why_3]);
  assert.equal(p.q('.nvf-why-title'), null);
  for (const v of ['', undefined]) {
    const q = await page(config({ texts: Object.fromEntries(['pay_why_title', ...WHY].map((k) => [k, v])) }));
    q.home();
    assert.equal(q.q('.nvf-why'), null);
    assert.ok(visible(q.by('nvf-pay', 'pago_movil')));
  }
});
