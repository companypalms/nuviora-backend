// Píxel B (plan del pago anticipado, Paso P; D2): cómo envía el pedido el formulario de la tienda con mala señal. Toma de
// resources/storefront/cargador.js el código desde send() hasta el final de done() y lo corre con un reloj falso, un fetch
// que contesta lo que dice cada prueba y un píxel que anota lo que dispara. Sin navegador ni dependencias:
//   node --test tests/storefront/
// La promesa: al recibir, después de un 409 «ya lo estamos guardando» nunca Releasit; un error de la propia página no se
// reintenta; y cada evento sale una sola vez por navegador, también si la primera respuesta se perdió.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(process.env.CARGADOR || new URL('../../resources/storefront/cargador.js', import.meta.url), 'utf8');
const a = src.indexOf('    function send(payload, attempt, renewed) {');
const b = src.indexOf('    var wentWhatsapp = false;');
assert.ok(a > 0 && b > a, 'no encontré send() y done() en cargador.js');
const seg = src.slice(a, b);

const dup = (changed = false) => ({ status: 200, j: { ok: true, duplicate: true, changed, order: 'WEB-1', events: events() } });
const fresh = () => ({ status: 200, j: { ok: true, duplicate: false, order: 'WEB-1', events: events() } });
const events = () => [{ name: 'AddPaymentInfo', id: 'nuv-pedido-1', value: 10, currency: 'USD', num_items: 1 },
  { name: 'Purchase', id: 'nuv-web-1', value: 10, currency: 'USD', num_items: 1 }];
const s409 = { status: 409, j: { ok: false, saving: true, message: 'guardando' } };

// Una página: su almacenamiento (localStorage) se puede compartir entre dos páginas del mismo navegador
function page(payment, responses, opts = {}) {
  const log = { delays: [], done: 0, giveUp: 0, stuck: 0, calls: 0, pixels: [], once: [], intentos: [] };
  let now = 0, seq = 0;
  const timers = [];
  const storage = opts.storage || new Map();
  const env = {
    log,
    setTimeout: (f, ms) => { const id = ++seq; timers.push({ id, at: now + ms, f, ms }); return id; },
    clearTimeout: (id) => { const i = timers.findIndex((x) => x.id === id); if (i >= 0) timers.splice(i, 1); },
    fetch: (url, o) => {
      log.calls++;
      try { const b = JSON.parse(o.body); log.intentos.push(b.renovada ? b.intento + 'r' : b.intento); } catch (e) { /* no es el pedido */ }
      const x = responses.length ? responses.shift() : 'net';
      if (x === 'net') return Promise.reject(new TypeError('Failed to fetch'));
      if (x === 'hang') {
        return new Promise((_, reject) => o && o.signal && o.signal.addEventListener('abort', () => reject(new Error('AbortError'))));
      }
      if (x.html) return Promise.resolve({ status: x.status, ok: false, json: () => Promise.reject(new SyntaxError('html')) });
      return Promise.resolve({ status: x.status, ok: x.status === 200, json: () => Promise.resolve(x.j) });
    },
    window: { AbortController, localStorage: { getItem: (k) => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v) } },
    form: opts.brokenForm ? null : { parentNode: { replaceChild: () => { log.done++; } } },
  };
  const api = new Function('env', 'payment', `
    var log = env.log, setTimeout = env.setTimeout, clearTimeout = env.clearTimeout, fetch = env.fetch, window = env.window;
    var form = env.form, root = null, location = { href: '' };
    var BASE = 'x', P = '1', RATE = 1, PAGE_PRICE = 1, cfgAt = 0, PREVIEW = false;
    var cfg = { pixel: { content_id: 'c' }, contact: null };
    var t = { send_failed: 'FALLO', send_busy: 'OCUPADO' };
    var btn = { disabled: true }, msg = { textContent: '', parentNode: { insertBefore: function () {} } };
    function el() { return { appendChild: function () {}, scrollIntoView: function () {}, addEventListener: function () {} }; }
    function giveUp() { log.giveUp++; } function draftHold() {} function draftBlock() {} function draftStop() {}
    function track() {} function flush() {} function once(k) { if (log.once.indexOf(k) < 0) log.once.push(k); } function chatLater() {} function fill(s) { return s; } function goWhatsapp() {}
    function paying() { return payment; } function bs(x) { return x; }
    function pixel(name, data, id) { log.pixels.push(name + ':' + id); }
    var _stuck = null;
    ${seg}
    return {
      submit: function () { btn.disabled = true; if (typeof newRound === 'function') newRound(); send({ payment: payment }, 0, false); },
      done: done, btn: btn, msg: msg, stuckCount: function () { return fails; }
    };
  `)(env, payment);
  // corre el reloj falso hasta que no quede nada pendiente
  api.settle = async () => {
    for (let i = 0; i < 400; i++) {
      for (let k = 0; k < 6; k++) await new Promise((r) => setImmediate(r));
      if (!timers.length) return;
      timers.sort((x, y) => x.at - y.at);
      const next = timers.shift();
      now = next.at;
      log.delays.push(next.ms);
      next.f();
    }
    throw new Error('no terminó');
  };
  api.log = log;
  return api;
}
const run = async (payment, responses, opts) => { const p = page(payment, responses, opts); p.submit(); await p.settle(); return p; };
const retries = (l) => l.delays.filter((ms) => ms !== 25000 && ms !== 60000 && ms !== 6000 && ms !== 1800);

test('al recibir: falla la red una vez y el reintento es «repetido»: el pedido y el píxel una vez', async () => {
  const p = await run('contra_entrega', ['net', dup()]);
  assert.equal(p.log.done, 1);
  assert.equal(p.log.giveUp, 0);
  assert.deepEqual(retries(p.log), [1500]);
  assert.deepEqual(p.log.pixels, ['AddPaymentInfo:nuv-pedido-1', 'Purchase:nuv-web-1']);
});

test('al recibir: sin red en toda la tanda, la primera vez se queda el formulario; la segunda tanda igual, Releasit', async () => {
  const p = page('contra_entrega', ['net', 'net', 'net', 'net', 'net', 'net', 'net', 'net']);
  p.submit();
  await p.settle();
  assert.deepEqual(retries(p.log), [1500, 4000, 8000]);
  assert.equal(p.log.calls, 4);
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.btn.disabled, false);
  assert.equal(p.msg.textContent, 'FALLO');
  p.submit();
  await p.settle();
  assert.equal(p.log.calls, 8);
  assert.equal(p.log.giveUp, 1);
});

test('al recibir: la segunda tanda encuentra el pedido («repetido») y no va a Releasit', async () => {
  const p = page('contra_entrega', ['net', 'net', 'net', 'net', dup()]);
  p.submit();
  await p.settle();
  p.submit();
  await p.settle();
  assert.equal(p.log.done, 1);
  assert.equal(p.log.giveUp, 0);
});

test('al recibir: un error 500 cuatro veces (el servidor contesta) va a Releasit como antes', async () => {
  const e = { status: 500, j: {} };
  const p = await run('contra_entrega', [e, e, e, e]);
  assert.equal(p.log.giveUp, 1);
  assert.equal(p.log.calls, 4);
});

test('al recibir: 500 tres veces y entra', async () => {
  const e = { status: 500, j: {} };
  const p = await run('contra_entrega', [e, e, e, dup()]);
  assert.equal(p.log.done, 1);
  assert.equal(p.log.giveUp, 0);
});

test('al recibir: un 503 con una página HTML (no JSON) se reintenta', async () => {
  const p = await run('contra_entrega', [{ status: 503, html: true }, dup()]);
  assert.equal(p.log.done, 1);
  assert.deepEqual(retries(p.log), [1500]);
});

test('al recibir: 404 -> un reintento y Releasit (como antes)', async () => {
  const p = await run('contra_entrega', [{ status: 404, j: {} }, { status: 404, j: {} }]);
  assert.equal(p.log.giveUp, 1);
  assert.equal(p.log.calls, 2);
});

test('al recibir: falla, 409, 409, «repetido»', async () => {
  const p = await run('contra_entrega', ['net', s409, s409, dup()]);
  assert.equal(p.log.done, 1);
  assert.equal(p.log.giveUp, 0);
  assert.deepEqual(retries(p.log), [1500, 4000, 4000]);
});

test('al recibir: 409 y después sin red: nunca Releasit', async () => {
  const p = await run('contra_entrega', [s409, 'net', 'net', 'net', 'net']);
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.log.done, 0);
  assert.equal(p.log.calls, 5);
  assert.equal(p.btn.disabled, false);
});

test('al recibir: 409 siempre: se rinde sin Releasit', async () => {
  const p = await run('contra_entrega', Array(20).fill(s409));
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.log.calls, 7);
});

test('al recibir: 409 y después el tope de la conexión (429 busy): nunca Releasit', async () => {
  const p = await run('contra_entrega', [s409, { status: 429, j: { ok: false, busy: true } }]);
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.msg.textContent, 'FALLO');
  assert.equal(p.btn.disabled, false);
});

test('al recibir: 409 y la firma vencida que no se puede renovar: nunca Releasit', async () => {
  const p = await run('contra_entrega', [s409, { status: 422, j: { ok: false, expired: true } }, 'net']);
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.btn.disabled, false);
});

test('al recibir: la conexión colgada se corta a los 25 segundos y se reintenta', async () => {
  const p = await run('contra_entrega', ['hang', dup()]);
  assert.ok(p.log.delays.includes(25000));
  assert.deepEqual(retries(p.log), [1500]);
  assert.equal(p.log.done, 1);
  assert.equal(p.log.giveUp, 0);
});

test('un error de la propia página al terminar no se reintenta ni lleva a Releasit', async () => {
  const p = await run('contra_entrega', [fresh(), dup()], { brokenForm: true });
  assert.equal(p.log.calls, 1);
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.msg.textContent, 'FALLO');
  assert.equal(p.btn.disabled, false);
});

test('el píxel: el pedido nuevo dispara sus dos eventos; un «repetido» en el mismo navegador no los repite', async () => {
  const storage = new Map();
  const first = await run('contra_entrega', [fresh()], { storage });
  assert.deepEqual(first.log.pixels, ['AddPaymentInfo:nuv-pedido-1', 'Purchase:nuv-web-1']);
  // la misma página recargada (el mismo navegador)
  const again = await run('contra_entrega', [dup()], { storage });
  assert.deepEqual(again.log.pixels, []);
  assert.equal(again.log.done, 1);
});

test('el píxel: un «repetido» con cambios no dispara nada; sin cambios, en otro navegador, sí (el mismo eventID)', async () => {
  assert.deepEqual((await run('contra_entrega', [dup(true)])).log.pixels, []);
  assert.deepEqual((await run('contra_entrega', [dup(false)])).log.pixels, ['AddPaymentInfo:nuv-pedido-1', 'Purchase:nuv-web-1']);
});

test('pago móvil: 2 fallas de red -> se queda (sin Releasit)', async () => {
  const p = await run('pago_movil', ['net', 'net']);
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.log.calls, 2);
  assert.equal(p.stuckCount(), 1);
});

test('pago móvil: el 409 espera 10 segundos y, siempre ocupado, se queda tras 4 vueltas (la foto sube menos veces)', async () => {
  const p = await run('pago_movil', Array(20).fill(s409));
  assert.equal(p.log.giveUp, 0);
  assert.equal(p.log.calls, 5);
  assert.deepEqual(retries(p.log), [10000, 10000, 10000, 10000]);
  assert.equal(p.stuckCount(), 1);
});

test('pago móvil: 409 y «repetido»', async () => {
  const p = await run('pago_movil', [s409, dup()]);
  assert.equal(p.log.done, 1);
  assert.equal(p.log.giveUp, 0);
});

// M1a (G2): lo que la página cuenta al enviar (una vez por página; aquí, la lista de lo contado)
test('M1a: sin red y el reintento entra -> envio:sin_respuesta y envio:reintento, sin envio:tiempo', async () => {
  const p = await run('contra_entrega', ['net', dup()]);
  assert.deepEqual(p.log.once, ['envio:sin_respuesta', 'envio:reintento']);
});

test('M1a: la conexión se cuelga y se corta a los 25 segundos -> envio:tiempo (no sin_respuesta)', async () => {
  const p = await run('contra_entrega', ['hang', dup()]);
  assert.deepEqual(p.log.once, ['envio:tiempo', 'envio:reintento']);
  assert.equal(p.log.done, 1);
});

test('M1a: un error del servidor se reintenta sin contar «sin respuesta»; un pedido que entra a la primera no cuenta nada', async () => {
  const p = await run('contra_entrega', [{ status: 500, j: {} }, dup()]);
  // revisión: el error del servidor queda contado con su motivo
  assert.deepEqual(p.log.once, ['envio:error_servidor', 'envio:reintento']);
  const q = await run('contra_entrega', [fresh()]);
  assert.deepEqual(q.log.once, []);
});

test('M1a: pago móvil con tiempo agotado -> envio:tiempo y se queda', async () => {
  const p = await run('pago_movil', ['hang']);
  assert.deepEqual(p.log.once, ['envio:tiempo']);
  assert.equal(p.stuckCount(), 1);
});

// Revisión del M1a (G1): el servidor cuenta el motivo solo del primer envío de cada tanda; la página le dice cuál es
test('M1a (revisión): al recibir, un 404 o un 422 sin campos se reintentan una vez con intento 1 (el servidor no los cuenta otra vez)', async () => {
  const p = await run('contra_entrega', [{ status: 404, j: { ok: false } }, { status: 404, j: { ok: false } }]);
  assert.deepEqual(p.log.intentos, [0, 1]);
  const q = await run('contra_entrega', [{ status: 422, j: { ok: false } }, { status: 422, j: { ok: false } }]);
  assert.deepEqual(q.log.intentos, [0, 1]);
  assert.deepEqual(q.log.once, ['envio:reintento']); // un 4xx no es error del servidor
});

test('M1a (revisión): sin red, cada reintento lleva su número; el envío que sigue a un 409 lleva el mismo', async () => {
  const p = await run('contra_entrega', ['net', s409, 'net', dup()]);
  assert.deepEqual(p.log.intentos, [0, 1, 1, 2]);
});
