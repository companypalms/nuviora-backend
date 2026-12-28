// Por qué salió Releasit (dueño, 28/12/2026; ficha guias/trabajo/FICHA-CUENTA-Y-RESPALDO-DEL-FORMULARIO.md): corre
// resources/storefront/cargador.js entero:  node --test "tests/storefront/*.test.js"
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { open } from './mini-dom.js';

const CONFIG = { enabled: true, available: true, never_sold_out: true, cities_out: [], offers_by_city: true, min_units: 1, texts: {}, variants: [], colors: {}, rate: 100, ts: 1, sig: 'x',
  offers: [{ id: 1, units: 1, title: 'Uno', price_bs: 1000, price_usd: 10, is_default: true }], product: { name: 'Faja', title: 'Faja' }, contact: { number: '584240000000', text: 'x' },
  cities: [{ id: 1, name: 'Valencia', stock: { all: 3, sizes: {} }, state: 'Carabobo' }], pay: { prepaid: true, advisor: true }, pixel: { id: null, content_id: 'x', initiate: false } };

// Abre la página y devuelve lo contado (al esconderla sale todo) y si el formulario quedó dibujado
async function counted(options) {
  const p = await open(CONFIG, options);
  p.env.document.visibilityState = 'hidden';
  (p.docOn.visibilitychange || []).forEach((fn) => fn());
  const kinds = p.beacons.flatMap((b) => b[1].kinds || []);
  return { ...p, kinds, load: kinds.filter((k) => /^(fallback|view|releasit|carga)/.test(k)), form: p.mount.querySelector('form') };
}
const failed = (why) => ['carga_falla:' + why, 'fallback', 'releasit:carga'];
const never = () => new Promise(() => {});

test('la red, el servidor, los 4 segundos, el cliente que se va y el editor: cada uno con su motivo, y Releasit como siempre', async () => {
  const cases = [
    ['red', { load: () => null }],
    ['servidor', { load: () => [500, {}] }],
    ['servidor', { load: () => [429, { busy: true }] }],
    ['tiempo', { load: never, waitLoad: true }],
    ['salio', { load: (env) => { env.fireWindow('pagehide'); return null; } }],
    ['salio', { load: (env) => { env.fireWindow('beforeunload'); return null; } }],
    ['editor', { load: () => null, shopify: { designMode: true } }],
  ];
  for (const [why, options] of cases) {
    const p = await counted(options);
    assert.deepEqual(p.load, failed(why), why);
    assert.equal(p.form, null);
    assert.equal(p.html.querySelectorAll('style').some((s) => s.getAttribute('id') === 'nvf-hide-releasit'), false, 'Releasit a la vista');
  }
});

test('una respuesta que no es un JSON es del servidor', async () => {
  const src = readFileSync(process.env.CARGADOR || new URL('../../resources/storefront/cargador.js', import.meta.url), 'utf8');
  const at = src.indexOf('  function loadReason(e, left) {');
  const loadReason = new Function('window', src.slice(at, src.indexOf('  function start() {', at)) + 'return loadReason;')({});
  assert.equal(loadReason(new SyntaxError('x'), false), 'servidor');
  assert.equal(loadReason(new TypeError('Failed to fetch'), false), 'red');
  assert.equal(loadReason(undefined, false), 'red');
});

test('cuando carga: una vez «view», cuánto tardó y ninguna falla; deja de mirar si se va', async () => {
  for (const [ms, kind] of [[0, 'menos_1s'], [1500, '1_a_2s'], [3000, '2_a_4s']]) {
    const p = await counted({ load: (env) => { const D = env.Date; env.Date = class extends D { static now() { return D.now() + ms; } }; return [200, structuredClone(CONFIG)]; } });
    assert.deepEqual(p.load, ['view', 'carga:' + kind]);
    assert.ok(p.form);
    assert.deepEqual([p.winOn.beforeunload.length, p.winOn.pagehide.length], [0, 0]);
  }
});

test('falla al dibujar, apagado, quien pudo haber pagado y la vista previa: ningún motivo de carga', async () => {
  const broken = await counted({ load: () => [200, { ...structuredClone(CONFIG), texts: null }] });
  assert.deepEqual(broken.load, ['fallback', 'releasit:dibujo']);
  assert.deepEqual((await counted({ load: () => [200, { enabled: false }] })).load, []);
  const paid = await counted({ load: () => null, storage: new Map([['nvf_p1_77', JSON.stringify({ at: Date.now(), contact: { number: '584240000000', text: 'x' } })]]) });
  assert.deepEqual(paid.load, []);
  assert.match(paid.mount.textContent, /No pudimos cargar el formulario/);
  assert.deepEqual((await counted({ load: () => null, preview: true })).kinds, []);
});

test('no se pudo enviar (al recibir): vuelve Releasit y cuenta «envio», no una falla de carga; el equipo avisa en la dirección', async () => {
  const p = await open(CONFIG, { answer: (path) => (path === '/tienda/pedidos' ? [403, {}] : [200, { ok: true }]) });
  const by = (n) => p.mount.querySelectorAll(`[name="${n}"]`)[0];
  const set = (n, v) => { const x = by(n); x.value = v; x.fire('input'); x.fire('change'); };
  set('name', 'Ana Pérez'); set('phone', '04141234567'); set('where', 'c:1'); set('address', 'Av. Bolívar 12');
  p.mount.querySelector('form').fire('submit');
  for (let i = 0; i < 60; i++) await p.tick();
  assert.equal(p.html.querySelectorAll('.nvf').length, 0);
  const load = p.beacons.flatMap((b) => b[1].kinds || []).filter((k) => /^(fallback|view|releasit|carga)/.test(k));
  assert.deepEqual(load, ['view', 'carga:menos_1s', 'fallback', 'releasit:envio']);
  assert.doesNotMatch(p.calls[0][0], /equipo/);
  assert.match((await open(CONFIG, { search: '?nvf_equipo=1' })).calls[0][0], /&equipo=1$/);
});
