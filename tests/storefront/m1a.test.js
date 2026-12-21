// M1a (plan del pago anticipado, Paso M › M1; G4 y ?nvf_equipo=1): el camino del pago que cuenta el formulario y la marca del
// equipo. Toma de resources/storefront/cargador.js esos pedazos y los corre con lo mínimo alrededor, sin navegador:
//   node --test tests/storefront/m1a.test.js
// (que cada tipo que manda la página lo acepte el servidor lo revisa StorefrontTest › «M1a».)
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
const payBlock = cut('    // M1a (G4): el camino del pago', '    // .242 (tienda-5): quien ya pagó');
const onceBlock = cut('  var counted = {};', '\n  /* ---------- lo agotado');
const teamBlock = cut('  var TEAM = (function () {', '  var RELEASIT');
const trackBlock = cut('  function track(kind) {', '  function flush(order) {');
const pixelBlock = cut('  function pixel(name, data, eventId) {', '  function content(');

// Una página: where = 'cod' o 'courier'; pm = el cuadro del pago móvil (hidden), pm.failed (la cuenta no cargó) y state.account;
// pay = la forma de pago marcada (paying()); hide() = la página queda escondida (visibilitychange)
function page(where, pay = 'cod') {
  return new Function('where', 'pay', `
    var sent = [], flushed = 0, hidden = [];
    function track(k) { sent.push(k); }
    function flush() { flushed++; }
    var document = { visibilityState: 'visible', addEventListener: function (n, f) { if (n === 'visibilitychange') hidden.push(f); } };
    ${onceBlock}
    var state = { account: null, stage: 1 };
    var pm = { box: { hidden: true, parentNode: null } };
    // el formulario en 2 pasos: p2 (con su lugar para el cuadro del pago) solo si la prueba lo pide (two())
    var p2 = null;
    function paso2(k) { if (sent.indexOf('paso2:' + k) < 0) sent.push('paso2:' + k); }
    function kind() { return where; }
    function paying() { return pay; }
    ${payBlock}
    return { sent: sent, payTap: payTap, paidWith: paidWith, sawAccount: sawAccount, inheritedNow: inheritedNow, noAccount: noAccount,
      state: state, pm: pm, once: once, two: function () { p2 = { pmSlot: {} }; pm.box.parentNode = p2.pmSlot; }, setWhere: function (w) { where = w; }, setPay: function (p) { pay = p; },
      hide: function () { document.visibilityState = 'hidden'; hidden.forEach(function (f) { f(); }); }, flushed: function () { return flushed; } };
  `)(where, pay);
}

test('a domicilio: «Pagar ahora», vuelve a «al recibir» y envía así: cada paso una vez', () => {
  const p = page('cod');
  p.payTap('cod'); // «al recibir» sin haber tocado «Pagar ahora»: no es volver
  p.payTap('pago_movil');
  p.payTap('cod');
  p.payTap('pago_movil');
  p.payTap('cod');
  p.paidWith('cod', 'cod');
  assert.deepEqual(p.sent, ['pago:ahora', 'pago:cambio_a_recibir', 'envio:al_recibir', 'envio:al_recibir_tras_ahora']);
});

test('a domicilio, sin tocar nada del pago: solo envio:al_recibir', () => {
  const p = page('cod');
  p.paidWith('cod', 'cod');
  assert.deepEqual(p.sent, ['envio:al_recibir']);
});

test('vio la cuenta solo con el cuadro a la vista y la cuenta cargada, una vez por lugar; envía pagando', () => {
  const p = page('cod');
  p.sawAccount();
  p.pm.box.hidden = false;
  p.sawAccount(); // todavía sin cuenta
  p.state.account = { id: 1 };
  p.sawAccount();
  p.sawAccount();
  p.setWhere('courier');
  p.sawAccount();
  p.paidWith('pago_movil', 'courier');
  assert.deepEqual(p.sent, ['pago:vio_datos:domicilio', 'pago:vio_datos:encomienda', 'envio:ahora:encomienda']);
});

test('encomienda: el pago móvil marcado solo no es «Pagar ahora»; la asesora sí se cuenta', () => {
  const p = page('courier');
  p.payTap('pago_movil');
  p.payTap('asesora');
  p.paidWith('asesora', 'courier');
  assert.deepEqual(p.sent, ['pago:asesora', 'envio:asesora']);
});

test('revisión: de la encomienda a domicilio con el pago móvil que quedó marcado -> pago:ahora_heredado, y envía pagando', () => {
  // así lo hace pickWhere: el pago móvil se marca solo en la encomienda y, al volver a domicilio, se queda
  const p = page('courier', 'pago_movil');
  p.inheritedNow(); // en la encomienda: nada
  p.setWhere('cod');
  p.inheritedNow();
  p.pm.box.hidden = false;
  p.state.account = { id: 1 };
  p.sawAccount();
  p.paidWith('pago_movil', 'cod');
  assert.deepEqual(p.sent, ['pago:ahora_heredado', 'pago:vio_datos:domicilio', 'envio:ahora:domicilio']);
  // vuelve a «al recibir»: cuenta como volver (lo tenía marcado)
  p.payTap('cod');
  assert.equal(p.sent.at(-1), 'pago:cambio_a_recibir');
});

test('revisión: el pago móvil heredado que nunca pasó por pickWhere se cuenta al enviar; y si tocó «Pagar ahora», no es heredado', () => {
  const p = page('cod', 'pago_movil');
  p.paidWith('pago_movil', 'cod');
  assert.deepEqual(p.sent, ['pago:ahora_heredado', 'envio:ahora:domicilio']);
  const q = page('cod', 'pago_movil');
  q.payTap('pago_movil');
  q.inheritedNow();
  q.paidWith('pago_movil', 'cod');
  assert.deepEqual(q.sent, ['pago:ahora', 'envio:ahora:domicilio']);
});

test('revisión: la cuenta falla y después carga -> solo pago:vio_datos; si sigue sin cargar al enviar o al irse -> pago:sin_cuenta', () => {
  const p = page('cod', 'pago_movil');
  p.pm.box.hidden = false;
  p.pm.failed = true;
  p.state.account = { id: 1 };
  p.sawAccount();
  p.noAccount();
  p.hide();
  assert.deepEqual(p.sent, ['pago:vio_datos:domicilio']);

  const q = page('courier', 'pago_movil');
  q.pm.box.hidden = false;
  q.pm.failed = true;
  q.hide();
  q.noAccount();
  assert.deepEqual(q.sent, ['pago:sin_cuenta']);
  assert.equal(q.flushed(), 1); // se manda antes de irse

  // sin el cuadro a la vista (volvió a «al recibir») no cuenta
  const r = page('cod', 'cod');
  r.pm.failed = true;
  r.noAccount();
  assert.deepEqual(r.sent, []);
});

test('revisión: ?nvf_prueba=1 (la vista previa) no manda ningún contador ni pixel:*', () => {
  const sent = [];
  const fbq = [];
  new Function('sent', 'fbq', `
    var PREVIEW = true, queue = [], cfg = { pixel: { id: '1' } };
    var window = { fbq: function () { fbq.push(arguments); } };
    function flush() {}
    ${trackBlock}
    ${onceBlock}
    ${pixelBlock}
    once('envio:intento'); once('pago:ahora'); pixel('Purchase', {}, 'x');
    sent.push.apply(sent, queue);
  `)(sent, fbq);
  assert.deepEqual(sent, []);
  assert.equal(fbq.length, 0);
});

function team(search, saved) {
  const storage = new Map(saved ? [['nvf_equipo', saved]] : []);
  const ls = { getItem: (k) => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v) };
  const TEAM = new Function('location', 'localStorage', `${teamBlock}; return TEAM;`)({ search }, ls);
  return { TEAM, saved: storage.get('nvf_equipo') };
}
const d = new Date();
const today = d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate();

test('?nvf_equipo=1 marca la visita y se recuerda ese día; ?nvf_equipo=0 lo apaga; otro día ya no', () => {
  assert.deepEqual(team('?nvf_equipo=1'), { TEAM: true, saved: today });
  assert.equal(team('', today).TEAM, true);
  assert.equal(team('?utm_source=fb', '2020-1-1').TEAM, false);
  assert.deepEqual(team('?nvf_equipo=0', today), { TEAM: false, saved: '' });
  assert.equal(team('?nvf_prueba=1').TEAM, false); // la vista previa es otra cosa
});

test('revisión: pickWhere revisa el pago móvil heredado y el lugar recuperado con «Terminar mi pedido» no cuenta como elegido', () => {
  const pick = cut('    function pickWhere(auto) {', '    // Lo agotado: tocó un lugar');
  assert.match(pick, /if \(state\.where && auto !== true\) once\('lugar:'/);
  assert.match(pick, /state\.payment = 'pago_movil';\s+inheritedNow\(\);/);
  assert.match(cut('    function prefill(j) {', '    mount.appendChild(form);'), /pickWhere\(true\)/);
  // el cambio de lugar que hace el cliente sí cuenta
  assert.match(src, /else pickWhere\(\); \}\);/);
});

// La unión con el formulario en 2 pasos (2B/2C, 21/12/2026): el G4 sigue prendido también en 2 pasos (el «antes y después» compara
// pago:ahora con pago:ahora); el cuadro del pago vive en «Realiza tu pago» y solo se ve en el paso 2
test('2 pasos: «Pagar ahora» cuenta igual; la cuenta se ve (y se cuenta) solo en el paso 2', () => {
  const p = page('cod', 'cod');
  p.two();
  p.payTap('pago_movil');
  p.setPay('pago_movil');
  p.pm.box.hidden = false;
  p.state.account = { id: 1 }; // (cargada antes: volvió al paso 1)
  p.sawAccount(); // paso 1: el cuadro está escondido dentro del paso 2
  assert.deepEqual(p.sent, ['pago:ahora']);
  p.state.stage = 2;
  p.sawAccount();
  p.paidWith('pago_movil', 'cod');
  assert.deepEqual(p.sent, ['pago:ahora', 'pago:vio_datos:domicilio', 'envio:ahora:domicilio']);
});

test('2 pasos: la cuenta que sigue sin cargar al confirmar o al irse cuenta pago:sin_cuenta y paso2:sin_cuenta juntos (solo en el paso 2)', () => {
  const p = page('courier', 'pago_movil');
  p.two();
  p.pm.box.hidden = false;
  p.pm.failed = true;
  p.noAccount(); // en el paso 1 no se ve
  assert.deepEqual(p.sent, []);
  p.state.stage = 2;
  p.hide();
  p.noAccount();
  assert.deepEqual(p.sent, ['pago:sin_cuenta', 'paso2:sin_cuenta']);
});

test('2 pasos: el envío cuenta intento y errores en el paso 2, no en «CONTINUAR AL PAGO»; restoreStep no cuenta el lugar ni un «heredado»', () => {
  const submit = cut("    form.addEventListener('submit', function (e) {", '    // M1a (G4): el camino del pago');
  const stage1 = submit.indexOf('if (two && state.stage === 1) {');
  const intento = submit.indexOf("once('envio:intento');");
  assert.ok(stage1 > 0 && intento > stage1, 'envio:intento va después del paso 1');
  assert.ok(submit.indexOf('noAccount();') > stage1);
  assert.match(submit, /paidWith\(paying\(\), k\);[^\n]*\n\s+if \(two && state\.stage === 2\) paso2\('confirmo:'/);
  assert.match(cut('    function showErrors(errors) {', '    // Lo del paso 2'), /once\('error:' \+ x\[0\]\)/);
  const restore = cut('    function restoreStep() {', '    // El envío con pago móvil que quedó sin respuesta');
  assert.match(restore, /pickWhere\(true\)/);
  assert.match(restore, /tappedNow = true/);
});
