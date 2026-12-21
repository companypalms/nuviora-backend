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

// Una página: where = 'cod' o 'courier'; pm = el cuadro del pago móvil (hidden) y state.account
function page(where) {
  return new Function('where', `
    var sent = [];
    function track(k) { sent.push(k); }
    ${onceBlock}
    var state = { account: null };
    var pm = { box: { hidden: true } };
    function kind() { return where; }
    ${payBlock}
    return { sent: sent, payTap: payTap, paidWith: paidWith, sawAccount: sawAccount, state: state, pm: pm, once: once,
      setWhere: function (w) { where = w; } };
  `)(where);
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
