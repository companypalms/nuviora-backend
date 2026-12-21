/*
 * Nuviora · formulario de pedido de la tienda (.164). El dueño lo pega en la landing del producto:
 *   <div id="nuviora-pedido"></div>
 *   <script src="https://api.nuviora.cloud/tienda/cargador.js?p={{ product.id }}" data-tasa="…" data-precio="…" defer></script>
 * Dibuja el formulario ya abierto dentro de #nuviora-pedido y, solo cuando ya está dibujado, esconde el de Releasit. Si
 * algo falla (no carga o no logra enviar el pedido), quita el nuestro y deja el de Releasit: nunca un botón de WhatsApp para
 * pedir. A Meta le manda solo lo que mandaba Releasit: InitiateCheckout, Purchase (con su número, el mismo de la API de
 * conversiones) y Lead al pasar a WhatsApp.
 * .168: el pago anticipado (pago móvil con la foto del comprobante), las encomiendas a todo el país (MRW y Zoom, la oficina
 * de una lista) y "hablar con una asesora". A Meta, siempre el "pedido hecho" (AddPaymentInfo); el Purchase, cuando lo
 * dice el servidor (en las campañas "al entregar" sale al entregar, salvo si ya pagó). Nada de lo que ve el cliente
 * nombra a una IA: el pago "lo valida nuestro equipo".
 * .169: en pasos numerados; primero sus datos y su estado o ciudad, y según eso la entrega y el pago.
 * .172: solo lo que se puede entregar con el stock de hoy (cada ciudad, la de las encomiendas, la oferta y la talla). Sin
 * stock en ninguna parte no sale nada: ni el nuestro ni Releasit.
 * .242 (dueño, 14/12/2026): quien eligió pagar ahora con pago móvil nunca pasa a Releasit: si su pedido no se envía,
 * el formulario se queda con sus datos y su foto ("No se pudo enviar…") y, si sigue fallando o ahora no se puede recibir,
 * le da el número de "Tu WhatsApp" con un botón que abre el chat con sus datos escritos (solo a él: a los demás nunca sale un
 * botón de pedir por WhatsApp). Una página abierta más de un día pide una firma nueva y vuelve a enviar. Un reenvío con
 * cambios lo dice ("Guardamos lo que cambiaste"). Un producto "En testeo" (no_stock_ok) sale en todas sus ciudades: donde no
 * hay stock solo se paga al recibir, sin decirle nada distinto al cliente.
 * Ofertas por ciudad (dueño, 15/12/2026, «apruebo todo»): manda la ciudad del cliente (offers_by_city). Su lugar sale si
 * alcanza para la oferta más chica, y la lista ya no cambia con la oferta ni con la talla. Al elegirlo, quedan solo las ofertas
 * y tallas que ese almacén puede despachar hoy (las demás, en gris); si la suya no alcanza, se la cambiamos por la más grande
 * que sí hay y se lo decimos en una línea debajo de su lugar. Nunca cuánto stock hay. Un producto en testeo no pone nada en
 * gris. Si algo de esto falla después de dibujarse, esa página sigue como antes (sin gris), nunca a medias.
 * La venta extra (dueño, 15/12/2026, «apruebo todo»): si el producto tiene una (extra), una casilla antes del resumen: «(OPCIONAL)
 * AGREGA 1 TOALLA… por solo Bs …», solo en bolívares. Va en «Entrega y pago», justo antes de elegir cómo paga (a domicilio o por
 * encomienda), para que quien paga ahora la vea antes de pagar. Sale solo si su lugar la tiene en el mismo almacén que la oferta
 * y la talla elegidas (stock_x); nunca se marca sola. Marcada, suma su fila («Agregado») al resumen, al total, al botón y al
 * monto del pago móvil, y el pedido la lleva (con lo que vio: sus unidades y su precio). Con la foto de su pago móvil ya subida,
 * la casilla ya no cambia el monto que pagó: si no la marcó, no sale; si la marcó, se queda marcada. Si se agotó mientras
 * llenaba, se la quitamos y lo decimos. Si algo de esto falla, la casilla se va y el formulario sigue como antes.
 * El formulario sin terminar (5A, dueño 15/12/2026; sin casilla de permiso: «No coloquemos ninguna casilla de permiso»): con
 * cfg.abandoned.on, cuando el cliente ya escribió su nombre y un WhatsApp válido, el formulario guarda en el servidor su nombre,
 * su WhatsApp, su oferta, su talla y su lugar (nunca la dirección, los puntos de referencia, la cédula ni un pago): cada 8
 * segundos como mucho mientras escribe y, al salir de la página, lo que faltaba. Si toca «CONFIRMAR PEDIDO» y no entra (un tope,
 * se agotó, falló el envío o le salió Releasit), lo marca «bloqueado»: necesita ayuda, no un recordatorio. «Terminar mi pedido»
 * lo trae de vuelta con un código después de # (#nvf=…): se lee antes de anotar de dónde vino la visita y se borra de la
 * dirección (no queda en nvf_ft ni en el pedido); el formulario pide sus datos al servidor y se llena (la dirección no: la
 * vuelve a escribir) sin contar «empezó» ni mandar el InitiateCheckout; si ya pidió, se lo dice. El pedido lleva su código.
 * Nada de esto frena el formulario: si algo falla, sigue como antes.
 * Lo agotado se ve y se cuenta (dueño, 14/12/2026: «contar intentos de talla/ciudad agotada»): con cfg.show_sold_out, lo que no
 * alcanza ni para la oferta más chica sale y se puede tocar: la talla «XL · Agotada» (con las ofertas por ciudad, la que no hay
 * en su lugar), la ciudad con delivery «Carabobo · Agotado» al final y, si las encomiendas no tienen, «Resto del país» con una
 * sola opción, «Envío por MRW o Zoom · Agotado». Si la toca, no queda elegida, se le dice por qué y se cuenta una vez por día en
 * este navegador (producto, talla y ciudad; la encomienda, en la ciudad de donde sale), sin datos personales. Tocarla no es
 * «empezaron» ni manda el InitiateCheckout. Lo que solo no alcanza para la oferta elegida sigue como antes (sin tocar ni
 * contar). Un servidor de antes no lo manda, y apagado, todo como antes. La vista previa lo muestra y no cuenta nada.
 * El chat en las landings (proyecto 3, paso 2; dueño 15/12/2026, «apruebo todo»): con cfg.chat.on, después de dibujar el
 * formulario sale el botón «¿Dudas?» abajo a la derecha, dentro de un iframe del sistema (el píxel de Meta no ve ningún toque
 * del chat y el tema no lo rompe), cargado cuando la página ya terminó. Con «la mitad» (cfg.chat.mode = half), cada visitante
 * cae una sola vez al azar en «con chat» o «sin chat» (guardado en el navegador, por producto) y se cuenta (chat_on o
 * chat_off, una vez por visita); con «todos», siempre con chat y sin contar; ?nvf_chat=si|no lo fuerza para probar y no
 * cuenta. Solo escucha los mensajes de su propio servidor: el botón se ve recién cuando la ventanita avisa «lista» (si no avisa
 * en 20 segundos, sin red, un tope o el chat apagado, se quita: nunca una página de error en la esquina); «abrir» y «cerrar»
 * cambian su tamaño (380 × 560 en la computadora, la pantalla entera en el celular o donde no cabe, como el celular de lado) y
 * «Hacer mi pedido» lo achica, baja al formulario y pone el cursor en el nombre. Va encima de la barra fija del tema si la hay
 * y se esconde mientras taparía «CONFIRMAR PEDIDO» (se vuelve a mirar al mover la página y cuando el formulario cambia: la
 * ciudad, cómo paga, la pantalla de «listo»). Si el formulario cae a Releasit, el botón se va. El pedido lleva chat_g (el lado)
 * y chat_v (su visitante del chat). En la vista previa sale y, al tocarlo, la ventanita manda a «Pruébalo». Si algo del chat
 * falla, el formulario sigue como antes.
 */
/*
 * M1a (plan del pago anticipado, Paso M › M1; G2 a G5 y una parte de G9): la página cuenta, una vez por página y sin datos
 * personales, lo que hace falta para medir (once): el primer toque de «Confirmar pedido», los reintentos, la firma nueva, sin
 * respuesta y tiempo agotado, por qué salió Releasit, en qué campo se equivocó, las visitas que no vieron el formulario, el toque
 * en «Enviar mis datos por WhatsApp», el camino del pago (lugar, «Pagar ahora», asesora, volver a «al recibir», vio la cuenta, la
 * cuenta no cargó, la foto, con qué pagó al enviar) y qué píxel usó. La lista, con lo que quiere decir cada uno, está en
 * StorefrontController::MEASURE. ?nvf_equipo=1 (el equipo probando en la landing): ese día, en ese navegador, todo lo que se manda
 * lleva equipo y el servidor no cuenta nada (?nvf_equipo=0 lo apaga); el pedido y Meta siguen igual. No es ?nvf_prueba=1 (la
 * vista previa, que no manda el pedido). Si algo de esto falla, el formulario sigue como antes.
 */
(function () {
  'use strict';
  if (window.__nuvioraForm) return;
  window.__nuvioraForm = true;

  var BASE = window.__NUVIORA_BASE__ || '';
  var script = document.currentScript || (function () {
    var all = document.querySelectorAll('script[src*="/tienda/cargador.js"]');
    return all[all.length - 1];
  })();
  if (!script) return;
  var src = new URL(script.src, location.href);
  var P = src.searchParams.get('p') || script.getAttribute('data-producto') || '';
  var RATE = script.getAttribute('data-tasa') || '';
  var PAGE_PRICE = script.getAttribute('data-precio') || '';
  var PREVIEW = script.getAttribute('data-prueba') === '1' || /[?&]nvf_prueba=1/.test(location.search);
  // M1a: el equipo probando en la landing (?nvf_equipo=1, recordado ese día en este navegador; ?nvf_equipo=0 lo apaga)
  var TEAM = (function () {
    var on = /[?&]nvf_equipo=1(?:&|$)/.test(location.search);
    try {
      var d = new Date();
      var day = d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate();
      var m = /[?&]nvf_equipo=([01])(?:&|$)/.exec(location.search);
      if (m) localStorage.setItem('nvf_equipo', m[1] === '1' ? day : '');
      return on || localStorage.getItem('nvf_equipo') === day;
    } catch (e) { return on; }
  })();
  var RELEASIT = '[id^="_rsi"],[class*="_rsi-"],[class*="_rsi_"],[id*="releasit" i],[class*="releasit" i],[id*="rsi-cod"],[class*="rsi-cod"]';
  var cfg = null;
  var cfgAt = 0; // .242: cuándo llegó la configuración (su firma vale un día)
  var hideStyle = null;
  var root = null;
  var started = false;
  var queue = [];
  var seenFields = {};
  var soldQueue = []; // lo agotado que tocó el cliente ({v: talla, c: ciudad}), para el próximo envío del embudo
  var wanted = {}; // lo agotado ya contado en esta página (producto|talla|ciudad)

  /* ---------- utilidades ---------- */
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    if (attrs) for (var k in attrs) {
      if (k === 'text') n.textContent = attrs[k];
      else if (k === 'html') n.innerHTML = attrs[k];
      else if (k === 'class') n.className = attrs[k];
      else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) n.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return n;
  }
  function bs(n) {
    if (n === null || n === undefined || !isFinite(n)) return 'Bs --';
    return 'Bs ' + Math.round(Number(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }
  function fill(text, vars) {
    // .168: "…7:00 p. m.. El lunes": el punto de la abreviatura cierra la oración
    return String(text || '').replace(/\{(\w+)\}/g, function (m, k) { return vars[k] !== undefined ? vars[k] : m; }).replace(/([^.])\.\.(?!\.)/g, '$1.');
  }
  function cookie(name) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }
  function store(key, value) {
    try {
      if (value === undefined) return JSON.parse(localStorage.getItem(key) || 'null');
      localStorage.setItem(key, JSON.stringify(value));
    } catch (e) { return null; }
    return value;
  }
  function idOk(v) {
    return /^[VE]?\d{6,9}$/i.test(String(v || '').replace(/[\s.\-]+/g, ''));
  }
  var STATES = ['Amazonas', 'Anzoátegui', 'Apure', 'Aragua', 'Barinas', 'Bolívar', 'Carabobo', 'Cojedes', 'Delta Amacuro', 'Distrito Capital',
    'Falcón', 'Guárico', 'La Guaira', 'Lara', 'Mérida', 'Miranda', 'Monagas', 'Nueva Esparta', 'Portuguesa', 'Sucre', 'Táchira', 'Trujillo',
    'Yaracuy', 'Zulia'];
  function copy(text, button, labels) {
    function ok() { button.textContent = labels[1]; setTimeout(function () { button.textContent = labels[0]; }, 1500); }
    try {
      if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text).then(ok, function () {});
      var a = el('textarea', { text: text, style: 'position:fixed;opacity:0' });
      document.body.appendChild(a); a.select(); document.execCommand('copy'); document.body.removeChild(a); ok();
    } catch (e) { /* nada */ }
  }
  /* La foto del comprobante, achicada (JPEG de hasta 1600 px): así sube rápido con datos móviles. */
  function compress(file, cb) {
    try {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        var k = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight));
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(img.naturalWidth * k));
        c.height = Math.max(1, Math.round(img.naturalHeight * k));
        var g = c.getContext('2d');
        g.fillStyle = '#fff';
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        var data = c.toDataURL('image/jpeg', 0.82);
        cb(data.length < 4000000 ? data : null);
      };
      img.onerror = function () { URL.revokeObjectURL(url); cb(null); };
      img.src = url;
    } catch (e) { cb(null); }
  }
  function phoneOk(v) {
    var d = String(v || '').replace(/\D+/g, '').replace(/^(00)?58/, '').replace(/^0+/, '');
    return d.length === 10 && ['412', '414', '416', '422', '424', '426'].indexOf(d.slice(0, 3)) >= 0;
  }

  /* ---------- el código para volver (formulario sin terminar) ---------- */
  // «Terminar mi pedido» trae al cliente con #nvf=CÓDIGO. Se lee antes de anotar de dónde viene la visita y se borra de la
  // dirección: así el código no queda en nvf_ft, ni en la página ni en el pedido (solo en recover)
  var recoverCode = null;
  try {
    var codeRe = /(^#|&)nvf=([A-Za-z0-9]{6,12})(?=&|$)/;
    var hashMatch = codeRe.exec(location.hash);
    if (hashMatch) {
      recoverCode = hashMatch[2].toUpperCase();
      var rest = location.hash.replace(codeRe, '$1').replace(/^#&/, '#').replace(/&$/, '');
      history.replaceState(history.state, '', location.pathname + location.search + (rest === '#' ? '' : rest));
    }
  } catch (e) { /* nada */ }

  /* ---------- de dónde viene la visita (como la guardaría Shopify) ---------- */
  var visitor = store('nvf_vid') || store('nvf_vid', 'v' + Math.random().toString(36).slice(2) + Date.now().toString(36));
  var first = store('nvf_ft');
  var hasAd = /[?&](utm_|fbclid=)/.test(location.search);
  if (!first || hasAd || Date.now() - (first.ts || 0) > 7 * 864e5) {
    var ref = document.referrer && document.referrer.indexOf(location.host) < 0 ? document.referrer : (first && first.referrer) || '';
    first = store('nvf_ft', { landing: location.href, referrer: ref, ts: Date.now() });
  }
  function fbc() {
    var c = cookie('_fbc');
    if (c) return c;
    var m = (first && first.landing || '').match(/[?&]fbclid=([^&#]+)/);
    return m ? 'fb.1.' + (first.ts || Date.now()) + '.' + m[1] : null;
  }

  /* ---------- Meta (solo lo que mandaba Releasit) ---------- */
  function pixel(name, data, eventId) {
    if (PREVIEW || !cfg) return;
    try {
      // M1a (G5): qué píxel usó la página, la primera vez que le manda algo a Meta
      once(window.fbq ? 'pixel:de_la_pagina' : cfg.pixel && cfg.pixel.id ? 'pixel:propio' : 'pixel:ninguno');
      if (!window.fbq && cfg.pixel.id) {
        /* eslint-disable */
        !function (f, b, e, v, n, t, s) { if (f.fbq) return; n = f.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments) };
          if (!f._fbq) f._fbq = n; n.push = n; n.loaded = !0; n.version = '2.0'; n.queue = []; t = b.createElement(e); t.async = !0; t.src = v;
          s = b.getElementsByTagName(e)[0]; s.parentNode.insertBefore(t, s) }(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js');
        /* eslint-enable */
        window.fbq('init', cfg.pixel.id);
        if (cfg.pixel.pageview) window.fbq('track', 'PageView');
      }
      if (window.fbq) window.fbq('track', name, data, eventId ? { eventID: eventId } : undefined);
    } catch (e) { /* el píxel nunca frena el pedido */ }
  }
  function content(units, usd) {
    return { value: usd, currency: 'USD', content_ids: [cfg.pixel.content_id], content_type: 'product', num_items: units };
  }

  /* ---------- el embudo (sin datos personales) ---------- */
  function track(kind) {
    if (PREVIEW) return;
    queue.push(kind);
    if (queue.length >= 6) flush();
  }
  function flush(order) {
    if ((!queue.length && !soldQueue.length) || !P) return;
    var data = { p: P, kinds: queue.splice(0, queue.length), order: order || null };
    if (TEAM) data.equipo = 1; // M1a: el servidor no cuenta nada de esta visita
    if (soldQueue.length) data.soldout = soldQueue.splice(0, soldQueue.length);
    var body = JSON.stringify(data);
    try {
      if (navigator.sendBeacon) navigator.sendBeacon(BASE + '/tienda/eventos', new Blob([body], { type: 'text/plain' }));
      else fetch(BASE + '/tienda/eventos', { method: 'POST', body: body, keepalive: true, headers: { 'Content-Type': 'text/plain' } });
    } catch (e) { /* nada */ }
  }
  setInterval(function () { flush(); }, 4000);
  // M1a: los contadores de la medición, una sola vez por página (contar nunca frena el formulario)
  var counted = {};
  function once(kind) {
    try {
      if (counted[kind]) return;
      counted[kind] = true;
      track(kind);
    } catch (e) { /* nada */ }
  }
  function place(k) { return k === 'courier' ? 'encomienda' : 'domicilio'; }

  /* ---------- lo agotado: quien lo toca se cuenta (sin datos personales) ---------- */
  // Prendido por el servidor (un servidor de antes no lo manda: apagado)
  function sold() { return !!(cfg && cfg.show_sold_out); }
  function wantKey(vid, city) { return P + '|' + (vid || 0) + '|' + (city || 0); }
  // ¿Ya se contó hoy en este navegador? Con mark, lo anota (la memoria del navegador nunca frena: si falla, solo esta página)
  function wantSeen(key, mark) {
    if (wanted[key]) return true;
    var d = new Date();
    var day = d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate();
    var saved = store('nvf_want');
    var keys = saved && saved.d === day && saved.k && typeof saved.k === 'object' ? saved.k : {};
    if (keys[key]) { wanted[key] = true; return true; }
    if (mark) {
      wanted[key] = true;
      keys[key] = 1;
      store('nvf_want', { d: day, k: keys });
    }
    return false;
  }
  // Tocó algo agotado: se cuenta una vez por día (la vista previa no cuenta nada)
  function want(vid, city) {
    if (PREVIEW || !sold()) return;
    try {
      if (wantSeen(wantKey(vid, city), true)) return;
      soldQueue.push({ v: vid || 0, c: city || 0 });
      flush();
    } catch (e) { /* contar nunca frena el formulario */ }
  }
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') flush(); });

  /* ---------- Releasit: escondido solo cuando el nuestro ya está ---------- */
  function hideReleasit() {
    if (PREVIEW) return;
    var sel = RELEASIT + (cfg && cfg.releasit ? ',' + cfg.releasit : '');
    hideStyle = el('style', { id: 'nvf-hide-releasit', text: sel + '{display:none!important}' });
    document.head.appendChild(hideStyle);
  }
  function fallback(reason) {
    try {
      chatRemove(); // el chat en las landings: sin nuestro formulario, tampoco el botón «¿Dudas?»
      if (hideStyle && hideStyle.parentNode) hideStyle.parentNode.removeChild(hideStyle);
      if (root && root.parentNode) root.parentNode.removeChild(root);
      track('fallback');
      once('releasit:' + ({ load: 'carga', render: 'dibujo', send: 'envio' }[reason] || 'envio')); // M1a (G2): por qué
      flush();
      var r = document.querySelector(RELEASIT);
      if (r && reason === 'send') r.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) { /* nada */ }
  }

  /* ---------- el chat en la landing: el botón «¿Dudas?» (proyecto 3, paso 2) ---------- */
  // frame: el iframe; group: on u off (con «la mitad»; si no, null); open: abierta; bar: la barra fija del tema; cover: taparía
  // «CONFIRMAR PEDIDO»; ready: la ventanita ya cargó bien (avisó «lista»); wait: lo que se le espera; mount y ro: lo que se mira
  // para saber si el formulario cambió de tamaño
  var chat = { frame: null, group: null, visitor: null, open: false, opened: false, bar: 0, cover: false, timer: null, ready: false, wait: null,
    mount: null, ro: null };
  // Lo que se le espera a la ventanita (ya con la página cargada): si no avisa «lista» (sin red, un tope, el chat se apagó), se quita
  var CHAT_WAIT = 20000;
  var CHAT_EVENTS = ['click', 'change', 'input'];
  function chatOrigin() {
    try { return new URL(BASE, location.href).origin; } catch (e) { return ''; }
  }
  // ?nvf_chat=si|no: lo fuerza para probar (no cuenta en «¿Vende más con el chat?»)
  function chatForced() {
    var m = /[?&]nvf_chat=(si|no)(?:&|$)/.exec(location.search);
    return m ? m[1] : null;
  }
  // Con «la mitad»: al azar una sola vez por producto, guardado en este navegador (sin memoria, al azar en cada visita)
  function chatGroup() {
    var all = store('nvf_chat');
    all = all && typeof all === 'object' ? all : {};
    var g = all[P];
    if (g !== 'on' && g !== 'off') {
      g = Math.random() < 0.5 ? 'on' : 'off';
      all[P] = g;
      store('nvf_chat', all);
    }
    return g;
  }
  // Después de dibujar el formulario: el lado de la visita y, si le toca, el botón (cuando la página ya terminó de cargar)
  function chatStart() {
    try {
      var c = cfg && cfg.chat;
      if (!c || !c.on || !root) return;
      var forced = PREVIEW ? 'si' : chatForced();
      var group = !forced && c.mode === 'half' ? chatGroup() : null;
      chat.group = group;
      chat.visitor = visitor || ('p' + Math.random().toString(36).slice(2) + Date.now().toString(36));
      if (group) track(group === 'on' ? 'chat_on' : 'chat_off');
      if (forced ? forced !== 'si' : group === 'off') return;
      if (document.readyState === 'complete') setTimeout(chatFrame, 0);
      else window.addEventListener('load', chatFrame);
    } catch (e) { chatRemove(); }
  }
  function chatFrame() {
    try {
      if (chat.frame || !root || !root.parentNode) return; // el formulario ya no está (Releasit): no hay chat
      var o = window.origin && window.origin !== 'null' ? window.origin : location.origin; // la vista previa es un srcdoc
      var f = document.createElement('iframe');
      f.src = BASE + '/tienda/chat?p=' + encodeURIComponent(P) + '&v=' + encodeURIComponent(chat.visitor) + '&o=' + encodeURIComponent(o)
        + '&tasa=' + encodeURIComponent(RATE) + '&url=' + encodeURIComponent(String(location.href).split('#')[0]) + (PREVIEW ? '&prueba=1' : '') + (TEAM ? '&equipo=1' : ''); // M1a: el chat del equipo no se cuenta
      f.title = (cfg.chat && cfg.chat.title) || '';
      f.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-forms');
      f.setAttribute('allowtransparency', 'true');
      f.setAttribute('data-nvf-chat', '1');
      chat.frame = f;
      chat.ready = false;
      chat.bar = chatBar();
      chatSize(); // escondida y sin tocar hasta que avise «lista»
      document.body.appendChild(f);
      window.addEventListener('message', chatMessage);
      window.addEventListener('resize', chatLater);
      window.addEventListener('scroll', chatLater, { passive: true });
      if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', chatSize);
        window.visualViewport.addEventListener('scroll', chatSize);
      }
      // El formulario cambia de tamaño sin que la página se mueva (elegir la ciudad, cómo paga, la venta extra, la pantalla de
      // «listo»): también ahí se vuelve a mirar si el botón taparía «CONFIRMAR PEDIDO»
      chat.mount = document.getElementById('nuviora-pedido');
      if (chat.mount) CHAT_EVENTS.forEach(function (k) { chat.mount.addEventListener(k, chatLater, true); });
      if (typeof ResizeObserver === 'function') {
        chat.ro = new ResizeObserver(function () { chatLater(); });
        if (chat.mount) chat.ro.observe(chat.mount);
        chat.ro.observe(document.body);
      }
      chat.wait = setTimeout(function () { if (!chat.ready) chatRemove(); }, CHAT_WAIT);
      chatLater();
    } catch (e) { chatRemove(); }
  }
  // El tamaño y el lugar: cerrado, el botón (72 px con su sombra) a 16 px del borde, encima de la barra fija del tema (escondido
  // hasta que la ventanita avisa «lista»: nunca una página de error en la esquina); abierto, 380 × 560 en la computadora y la
  // pantalla entera en el celular o donde no cabe (el celular de lado: lo que se ve, también con el teclado abierto)
  function chatSize() {
    var f = chat.frame;
    if (!f) return;
    try {
      var vv = window.visualViewport;
      var w = window.innerWidth || document.documentElement.clientWidth || 0;
      var h = vv ? vv.height : (window.innerHeight || 0);
      var room = Math.round(h) - 32 - chat.bar; // lo que cabe encima de la barra fija, con 16 px arriba y abajo
      var css = 'position:fixed;z-index:2147483000;border:0;margin:0;padding:0;background:transparent;color-scheme:normal;display:block;'
        + 'max-width:none;max-height:none;min-width:0;min-height:0;box-shadow:none;opacity:1;transform:none;';
      if (chat.open && (w < 600 || room < 320)) {
        css += 'left:0;right:auto;bottom:auto;top:' + Math.round(vv ? vv.offsetTop : 0) + 'px;width:' + w + 'px;height:' + Math.round(h) + 'px;visibility:visible;';
      } else if (chat.open) {
        css += 'left:auto;top:auto;right:16px;bottom:' + (16 + chat.bar) + 'px;width:380px;height:' + Math.min(560, room) + 'px;visibility:visible;';
      } else {
        css += 'left:auto;top:auto;right:12px;bottom:' + (12 + chat.bar) + 'px;width:72px;height:72px;'
          + (chat.cover || !chat.ready ? 'visibility:hidden;pointer-events:none;' : 'visibility:visible;');
      }
      f.style.cssText = css.replace(/;/g, ' !important;');
    } catch (e) { /* nada */ }
  }
  // Al mover la página, cambiar su tamaño o cambiar el formulario, cada 250 ms como mucho: la barra fija del tema y si taparía
  // «CONFIRMAR PEDIDO»
  function chatLater() {
    if (chat.timer || !chat.frame) return;
    chat.timer = setTimeout(function () {
      chat.timer = null;
      chat.bar = chatBar();
      chat.cover = chatCovers();
      chatSize();
    }, 250);
  }
  // La barra fija del tema (por ejemplo, la de «Agregar al carrito»): lo que está pegado abajo de la pantalla
  function chatBar() {
    try {
      if (!document.elementsFromPoint) return 0;
      var h = window.innerHeight, w = window.innerWidth, best = 0;
      [w - 40, Math.round(w / 2), 40].forEach(function (x) {
        var list = Array.prototype.slice.call(document.elementsFromPoint(x, h - 3), 0, 4);
        list.forEach(function (n) {
          for (var e = n; e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
            if (e === chat.frame) return;
            var pos = window.getComputedStyle(e).position;
            if (pos === 'fixed' || pos === 'sticky') {
              var r = e.getBoundingClientRect();
              if (r.bottom >= h - 4 && r.height > 0 && r.height < h * 0.35) best = Math.max(best, Math.round(h - r.top));
              return;
            }
          }
        });
      });
      return Math.min(best, 160);
    } catch (e) { return 0; }
  }
  // ¿El botón cerrado taparía «CONFIRMAR PEDIDO» (o el botón de WhatsApp de después)? Entonces se esconde mientras tanto
  function chatCovers() {
    try {
      if (!root || !root.querySelectorAll) return false;
      var h = window.innerHeight, w = window.innerWidth;
      var box = { left: w - 84, right: w - 12, top: h - 84 - chat.bar, bottom: h - 12 - chat.bar };
      var list = root.querySelectorAll('.nvf-btn, .nvf-contact, .nvf-done a');
      for (var i = 0; i < list.length; i++) {
        var r = list[i].getBoundingClientRect();
        if (r.width && r.height && r.left < box.right && r.right > box.left && r.top < box.bottom && r.bottom > box.top) return true;
      }
      return false;
    } catch (e) { return false; }
  }
  // Solo los mensajes de su ventanita (su servidor y su iframe): lista (ya cargó bien: el botón se ve), abrir, cerrar y «Hacer mi
  // pedido»
  function chatMessage(e) {
    try {
      if (!chat.frame || e.source !== chat.frame.contentWindow || e.origin !== chatOrigin()) return;
      var d = e.data || {};
      if (['ready', 'open', 'close', 'order'].indexOf(d.nvc) < 0) return;
      if (!chat.ready) {
        chat.ready = true;
        clearTimeout(chat.wait);
        chat.wait = null;
      }
      if (d.nvc === 'ready') {
        chat.bar = chatBar();
        chat.cover = chatCovers();
        chatSize();
      } else if (d.nvc === 'open') {
        chat.open = true;
        if (!chat.opened) { chat.opened = true; track('chat_open'); }
        chatSize();
      } else if (d.nvc === 'close') {
        chat.open = false;
        chatSize();
      } else if (d.nvc === 'order') {
        chat.open = false;
        chatSize();
        chatToForm();
      }
    } catch (err) { /* nada */ }
  }
  // «Hacer mi pedido»: baja al formulario y pone el cursor en el nombre (si ya pidió, solo baja a lo que dice su pedido)
  function chatToForm() {
    try {
      var mount = document.getElementById('nuviora-pedido');
      var name = document.getElementById('nvf-name');
      if (name && name.focus) name.focus({ preventScroll: true });
      if (mount && mount.scrollIntoView) mount.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) { /* nada */ }
  }
  function chatRemove() {
    try {
      if (chat.frame && chat.frame.parentNode) chat.frame.parentNode.removeChild(chat.frame);
      chat.frame = null;
      clearTimeout(chat.wait);
      chat.wait = null;
      window.removeEventListener('message', chatMessage);
      window.removeEventListener('resize', chatLater);
      window.removeEventListener('scroll', chatLater);
      window.removeEventListener('load', chatFrame);
      if (chat.mount) CHAT_EVENTS.forEach(function (k) { chat.mount.removeEventListener(k, chatLater, true); });
      chat.mount = null;
      if (chat.ro) chat.ro.disconnect();
      chat.ro = null;
    } catch (e) { /* nada */ }
  }

  /* ---------- el diseño ---------- */
  function css(c) {
    var v = c.colors;
    var font = c.font ? "'" + c.font + "', " : '';
    return '#nuviora-pedido .nvf{--nvf-title:' + v.title + ';--nvf-btn:' + v.button + ';--nvf-btn-text:' + v.button_text + ';--nvf-bg:' + v.background +
      ';--nvf-text:' + v.text + ';--nvf-label:' + v.label + ';--nvf-border:' + v.border + ';--nvf-ico:' + v.field_icon_bg + ';--nvf-on:' + v.offer_selected +
      ';--nvf-on-bg:' + v.offer_selected_bg + ';--nvf-badge:' + v.badge + ';--nvf-badge-text:' + v.badge_text + ';--nvf-sum:' + v.summary_bg +
      ';--nvf-exp:' + v.express_bg + ';--nvf-exp-border:' + v.express_border + ';--nvf-err:' + v.error + ';--nvf-radius:' + (c.radius || 10) + 'px;' +
      'font-family:' + font + 'inherit;color:var(--nvf-text);background:var(--nvf-bg);box-sizing:border-box;width:100%;max-width:640px;margin:0 auto;padding:16px 0;line-height:1.35}' +
      '#nuviora-pedido .nvf *{box-sizing:border-box;font-family:inherit}' +
      '#nuviora-pedido .nvf-title{color:var(--nvf-title);font-weight:700;font-size:20px;text-align:center;margin:0 0 14px}' +
      '#nuviora-pedido .nvf-offers{display:flex;flex-direction:column;gap:12px;margin-bottom:16px}' +
      '#nuviora-pedido .nvf-offer{display:flex;align-items:center;gap:12px;border:1.5px solid var(--nvf-border);border-radius:var(--nvf-radius);padding:10px 12px;cursor:pointer;background:var(--nvf-bg)}' +
      '#nuviora-pedido .nvf-offer.is-on{border-color:var(--nvf-on);background:var(--nvf-on-bg);box-shadow:0 0 0 1px var(--nvf-on)}' +
      '#nuviora-pedido .nvf-offer input{position:absolute;opacity:0;pointer-events:none}' +
      '#nuviora-pedido .nvf-offer:focus-within{outline:2px solid var(--nvf-on);outline-offset:2px}' +
      '#nuviora-pedido .nvf-offer img{width:56px;height:56px;object-fit:cover;border-radius:6px;flex:none}' +
      '#nuviora-pedido .nvf-offer-main{flex:1;min-width:0}' +
      '#nuviora-pedido .nvf-offer-title{font-weight:800;font-size:15px;text-transform:uppercase}' +
      '#nuviora-pedido .nvf-badge{display:inline-block;margin-top:6px;background:var(--nvf-badge);color:var(--nvf-badge-text);font-size:12px;font-weight:700;padding:3px 8px;border-radius:4px}' +
      '#nuviora-pedido .nvf-price{text-align:right;font-weight:800;font-size:16px;white-space:nowrap}' +
      '#nuviora-pedido .nvf-saving{display:block;font-size:11.5px;font-weight:600;color:var(--nvf-on)}' +
      /* Ofertas por ciudad: la oferta que en su lugar no hay, en gris (no se puede elegir). Su porqué («No disponible en …»)
         no se apaga: se tiene que leer */
      '#nuviora-pedido .nvf-offer.is-off{cursor:not-allowed}' +
      '#nuviora-pedido .nvf-offer.is-off>img,#nuviora-pedido .nvf-offer.is-off .nvf-offer-title,#nuviora-pedido .nvf-offer.is-off .nvf-badge,#nuviora-pedido .nvf-offer.is-off .nvf-price{opacity:.5}' +
      '#nuviora-pedido .nvf-offer-off{display:block;font-size:12px;color:var(--nvf-label);margin-top:4px}' +
      '#nuviora-pedido .nvf-label{color:var(--nvf-label);font-weight:600;font-size:15px;margin:4px 0 8px}' +
      '#nuviora-pedido .nvf-ship{display:flex;align-items:center;gap:12px;border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);padding:14px 16px;margin-bottom:18px}' +
      '#nuviora-pedido .nvf-dot{width:18px;height:18px;border-radius:50%;border:5px solid var(--nvf-text);flex:none}' +
      '#nuviora-pedido .nvf-ship span:nth-child(2){flex:1}' +
      '#nuviora-pedido .nvf-row{display:grid;grid-template-columns:34% 1fr;gap:10px 14px;align-items:center;margin-bottom:14px}' +
      '#nuviora-pedido .nvf-row>label{color:var(--nvf-label);font-weight:600;font-size:15px}' +
      '#nuviora-pedido .nvf-row.no-label{grid-template-columns:1fr}' +
      '#nuviora-pedido .nvf-req{color:var(--nvf-err)}' +
      '#nuviora-pedido .nvf-box{display:flex;border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);overflow:hidden;background:#fff}' +
      '#nuviora-pedido .nvf-ico{width:52px;flex:none;display:flex;align-items:center;justify-content:center;background:var(--nvf-ico)}' +
      '#nuviora-pedido .nvf-ico svg{width:20px;height:20px;fill:#222}' +
      '#nuviora-pedido .nvf-box input,#nuviora-pedido .nvf-box select{flex:1;min-width:0;border:0;outline:0;padding:14px 16px;font-size:16px;color:var(--nvf-text);background:transparent;-webkit-appearance:none;appearance:none}' +
      '#nuviora-pedido .nvf-box select{background-image:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2712%27 height=%278%27%3E%3Cpath d=%27M1 1l5 5 5-5%27 fill=%27none%27 stroke=%27%23333%27 stroke-width=%272%27/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 14px center;padding-right:36px;cursor:pointer}' +
      '#nuviora-pedido .nvf-box:focus-within{border-color:var(--nvf-btn);box-shadow:0 0 0 2px var(--nvf-btn)}' +
      '#nuviora-pedido .nvf-box.is-bad{border-color:var(--nvf-err)}' +
      '#nuviora-pedido .nvf-err{grid-column:2;color:var(--nvf-err);font-size:13px;margin-top:-6px;display:none}' +
      '#nuviora-pedido .nvf-row.no-label .nvf-err{grid-column:1}' +
      '#nuviora-pedido .nvf-err.is-on{display:block}' +
      '#nuviora-pedido .nvf-sum{background:var(--nvf-sum);border-radius:var(--nvf-radius);padding:14px 16px;margin:6px 0 16px}' +
      '#nuviora-pedido .nvf-sum div{display:flex;justify-content:space-between;padding:3px 0;font-size:15px}' +
      '#nuviora-pedido .nvf-sum div b{font-weight:800}' +
      '#nuviora-pedido .nvf-sum .nvf-total{border-top:1px solid var(--nvf-border);margin-top:8px;padding-top:12px;font-size:17px;font-weight:800}' +
      '#nuviora-pedido .nvf-express{display:flex;gap:12px;align-items:center;background:var(--nvf-exp);border:2px dashed var(--nvf-exp-border);border-radius:var(--nvf-radius);padding:14px 16px;margin-bottom:18px;cursor:pointer}' +
      '#nuviora-pedido .nvf-express input{width:22px;height:22px;flex:none;accent-color:var(--nvf-exp-border)}' +
      '#nuviora-pedido .nvf-express small{display:block;font-size:13px;margin-top:4px;text-transform:uppercase}' +
      /* La venta extra: una casilla como la del Delivery Express (su foto, su título y su precio en Bs) */
      '#nuviora-pedido .nvf-extra{display:flex;gap:12px;align-items:center;background:var(--nvf-exp);border:2px dashed var(--nvf-exp-border);border-radius:var(--nvf-radius);padding:12px 14px;margin-bottom:14px;cursor:pointer}' +
      '#nuviora-pedido .nvf-extra input{width:22px;height:22px;flex:none;accent-color:var(--nvf-exp-border)}' +
      '#nuviora-pedido .nvf-extra:focus-within{outline:2px solid var(--nvf-exp-border);outline-offset:2px}' +
      '#nuviora-pedido .nvf-extra img{width:48px;height:48px;object-fit:cover;border-radius:6px;flex:none}' +
      '#nuviora-pedido .nvf-extra-main{flex:1;min-width:0;font-size:15px}' +
      '#nuviora-pedido .nvf-extra small{display:block;font-size:12.5px;font-weight:700;margin-top:4px}' +
      '#nuviora-pedido .nvf-btn{width:100%;border:0;border-radius:calc(var(--nvf-radius) + 6px);background:var(--nvf-btn);color:var(--nvf-btn-text);padding:16px 18px;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:14px;box-shadow:0 6px 16px rgba(0,0,0,.18)}' +
      '#nuviora-pedido .nvf-btn:disabled{opacity:.7;cursor:wait}' +
      '#nuviora-pedido .nvf-btn:focus-visible{outline:3px solid var(--nvf-text);outline-offset:2px}' +
      '#nuviora-pedido .nvf-btn b{display:block;font-size:18px;font-weight:800}' +
      '#nuviora-pedido .nvf-btn b span{white-space:nowrap}' +
      '#nuviora-pedido .nvf-btn small{display:block;font-size:14px;margin-top:3px}' +
      '#nuviora-pedido .nvf-msg{color:var(--nvf-err);font-size:14px;text-align:center;margin-top:10px}' +
      '#nuviora-pedido .nvf-foot{text-align:center;font-size:12.5px;font-weight:600;margin-top:14px;color:var(--nvf-label)}' +
      '#nuviora-pedido .nvf-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}' +
      '#nuviora-pedido .nvf-done{text-align:center;padding:28px 16px;border:1px solid var(--nvf-border);border-radius:var(--nvf-radius)}' +
      '#nuviora-pedido .nvf-done h3{color:var(--nvf-title);font-size:21px;margin:0 0 10px}' +
      '#nuviora-pedido .nvf-done a{display:inline-block;margin-top:16px;background:#25D366;color:#fff;font-weight:800;padding:14px 22px;border-radius:999px;text-decoration:none}' +
      '#nuviora-pedido .nvf-done .nvf-done-sub{font-size:13.5px;color:var(--nvf-label);margin-top:10px}' +
      /* .168: elegir envío y pago, la encomienda y el pago móvil */
      '#nuviora-pedido .nvf-ships{display:flex;flex-direction:column;gap:10px;margin-bottom:18px}' +
      '#nuviora-pedido .nvf-ships .nvf-ship{margin-bottom:0}' +
      '#nuviora-pedido label.nvf-ship{cursor:pointer;position:relative}' +
      '#nuviora-pedido label.nvf-ship input{position:absolute;opacity:0;pointer-events:none}' +
      '#nuviora-pedido label.nvf-ship.is-on{border-color:var(--nvf-on);box-shadow:0 0 0 1px var(--nvf-on)}' +
      '#nuviora-pedido label.nvf-ship:not(.is-on) .nvf-dot{border-width:2px}' +
      '#nuviora-pedido label.nvf-ship:focus-within{outline:2px solid var(--nvf-on);outline-offset:2px}' +
      '#nuviora-pedido .nvf-ship small{display:block;font-size:12.5px;font-weight:500;opacity:.8;margin-top:2px}' +
      '#nuviora-pedido .nvf-sub{color:var(--nvf-label);font-weight:600;font-size:15px;margin:4px 0 8px}' +
      '#nuviora-pedido .nvf-courier{border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);background:var(--nvf-sum);padding:14px;margin-bottom:16px}' +
      '#nuviora-pedido .nvf-companies{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px}' +
      '#nuviora-pedido .nvf-company{display:flex;flex-direction:column;gap:2px;border:1.5px solid var(--nvf-border);border-radius:var(--nvf-radius);padding:12px;background:var(--nvf-bg);cursor:pointer;position:relative}' +
      '#nuviora-pedido .nvf-company input{position:absolute;opacity:0;pointer-events:none}' +
      '#nuviora-pedido .nvf-company svg{width:22px;height:22px}' +
      '#nuviora-pedido .nvf-company b{font-size:16px}' +
      '#nuviora-pedido .nvf-company small{font-size:12.5px;color:var(--nvf-on);font-weight:700}' +
      '#nuviora-pedido .nvf-company.is-on{border-color:var(--nvf-on);background:var(--nvf-on-bg);box-shadow:0 0 0 1px var(--nvf-on)}' +
      '#nuviora-pedido .nvf-company:focus-within{outline:2px solid var(--nvf-on);outline-offset:2px}' +
      '#nuviora-pedido .nvf-hint{font-size:12.5px;color:var(--nvf-label);margin:-6px 0 6px}' +
      '#nuviora-pedido .nvf-office-addr{font-size:12.5px;text-transform:uppercase;color:var(--nvf-label);margin:-4px 0 10px}' +
      '#nuviora-pedido .nvf-link{background:none;border:0;padding:0;color:var(--nvf-btn);font-size:13px;font-weight:600;text-decoration:underline;cursor:pointer;margin:0 0 10px}' +
      '#nuviora-pedido .nvf-pm{border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);background:var(--nvf-sum);padding:14px;margin:-6px 0 16px}' +
      '#nuviora-pedido .nvf-pm-title{font-weight:800;margin-bottom:8px}' +
      '#nuviora-pedido .nvf-pm-row{display:flex;align-items:center;gap:10px;padding:7px 0;border-top:1px solid var(--nvf-border)}' +
      '#nuviora-pedido .nvf-pm-row span{flex:1;min-width:0;font-size:14px}' +
      '#nuviora-pedido .nvf-pm-row span small{display:block;font-size:12px;color:var(--nvf-label)}' +
      '#nuviora-pedido .nvf-pm-row b{word-break:break-word}' +
      '#nuviora-pedido .nvf-pm-amount b{font-size:18px}' +
      '#nuviora-pedido .nvf-copy{flex:none;border:1px solid var(--nvf-border);background:var(--nvf-bg);color:var(--nvf-text);border-radius:999px;padding:6px 12px;font-size:12.5px;font-weight:700;cursor:pointer;min-height:32px}' +
      '#nuviora-pedido .nvf-upload{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:12px;border:2px dashed var(--nvf-on);border-radius:var(--nvf-radius);padding:14px;font-weight:700;cursor:pointer;background:var(--nvf-bg);text-align:center}' +
      '#nuviora-pedido .nvf-upload input{position:absolute;opacity:0;width:1px;height:1px}' +
      '#nuviora-pedido .nvf-upload.is-bad{border-color:var(--nvf-err)}' +
      '#nuviora-pedido .nvf-upload:focus-within{outline:2px solid var(--nvf-on);outline-offset:2px}' +
      '#nuviora-pedido .nvf-preview{display:flex;align-items:center;gap:10px;margin-top:10px;font-size:13px}' +
      '#nuviora-pedido .nvf-preview img{width:56px;height:56px;object-fit:cover;border-radius:6px;border:1px solid var(--nvf-border)}' +
      '#nuviora-pedido .nvf-pm-note{font-size:12.5px;color:var(--nvf-label);margin-top:8px}' +
      '#nuviora-pedido .nvf-pm .nvf-err{grid-column:auto;margin-top:6px}' +
      '#nuviora-pedido [hidden]{display:none!important}' +
      /* .169: los pasos numerados, el aviso de cómo le llega y lo que falta elegir */
      '#nuviora-pedido .nvf-step{display:flex;align-items:center;gap:10px;font-weight:800;font-size:16px;color:var(--nvf-title);margin:22px 0 12px}' +
      '#nuviora-pedido .nvf-title+.nvf-step{margin-top:6px}' +
      '#nuviora-pedido .nvf-step-n{width:28px;height:28px;border-radius:50%;background:var(--nvf-btn);color:var(--nvf-btn-text);display:inline-flex;align-items:center;justify-content:center;font-size:14px;font-weight:800;flex:none}' +
      '#nuviora-pedido .nvf-wait{border:1.5px dashed var(--nvf-border);border-radius:var(--nvf-radius);padding:16px;color:var(--nvf-label);font-size:14px;text-align:center}' +
      '#nuviora-pedido .nvf-notice{border-radius:var(--nvf-radius);background:var(--nvf-sum);border-left:4px solid var(--nvf-btn);padding:12px 14px;font-size:14px;line-height:1.45;margin-bottom:14px}' +
      '#nuviora-pedido .nvf-notice-ok{border-left-color:var(--nvf-on)}' +
      '#nuviora-pedido .nvf-links{display:flex;flex-wrap:wrap;gap:4px 16px;margin-bottom:10px}' +
      '#nuviora-pedido .nvf-links .nvf-link{margin:0}' +
      '#nuviora-pedido .nvf-link{min-height:32px}' +
      '#nuviora-pedido .nvf-upload svg{width:20px;height:20px}' +
      /* .242: el número de contacto para quien ya pagó y no puede enviar */
      '#nuviora-pedido .nvf-contact-box{margin:12px 0 0;text-align:center}' +
      '#nuviora-pedido .nvf-contact{display:inline-block;margin-top:10px;background:#25D366;color:#fff;font-weight:800;padding:12px 20px;border-radius:999px;text-decoration:none}' +
      '#nuviora-pedido .nvf-contact:focus-visible{outline:3px solid var(--nvf-text);outline-offset:2px}' +
      /* los "Paso 1, 2, 3" que ponía el CSS de cada landing ya los pone el formulario */
      '#nuviora-pedido form.nvf .nvf-offers::before,#nuviora-pedido form.nvf .nvf-label::before,#nuviora-pedido form.nvf .nvf-sum::before{content:none!important;display:none!important}' +
      '@media (max-width:340px){#nuviora-pedido .nvf-row{grid-template-columns:1fr}#nuviora-pedido .nvf-err{grid-column:1}}' +
      (c.css || '');
  }
  var ICONS = {
    name: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zm0 2c-4 0-8 2-8 5v2h16v-2c0-3-4-5-8-5z"/></svg>',
    phone: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.6 0-3.1-.4-4.4-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.9c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.5.1-.7.3-.2.3-.9.9-.9 2.2s.9 2.5 1 2.7c.1.2 1.8 2.8 4.4 3.9 1.6.7 2.3.8 3.1.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.2-.3-.2-.5-.3z"/></svg>',
    pin: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg>',
    id: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm5 3.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM4 17h8c0-2-1.8-3-4-3s-4 1-4 3zm10-7v2h6v-2h-6zm0 4v2h4v-2h-4z"/></svg>',
    camera: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>',
    truck: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h11v9H3zM14 9h4l3 3v3h-7"/><circle cx="7" cy="17" r="1.8"/><circle cx="17" cy="17" r="1.8"/></svg>'
  };

  /* ---------- el formulario ---------- */
  // .169 (dueño, 2026-11-21: "primero coloque su nombre y apellido, su número de contacto y después… su estado… y
  // dependiendo del estado… si es en Caracas, Valencia y Maracay, le aparecen dos opciones… al resto del país solo pagar
  // anticipado"): pasos numerados (la oferta solo si hay para elegir); sus datos con su estado o ciudad; y según eso, la
  // entrega y el pago: a domicilio (al recibir o ahora) o por encomienda (ahora o con una asesora).
  function render(mount) {
    var t = cfg.texts;
    var pay = cfg.pay || {};
    var courierCfg = cfg.courier && cfg.courier.companies && cfg.courier.companies.length ? cfg.courier : null;
    // where = { kind: 'cod', id, name } (delivery) o { kind: 'courier', state } (encomienda); payment = cod, pago_movil o asesora
    // wanted: la última oferta que tocó el cliente (si en su lugar no alcanza, offer es otra; si cambia de lugar, vuelve a esta)
    // extra: si marcó la venta extra (solo vale mientras su casilla se ve)
    var state = { offer: 0, wanted: 0, express: false, extra: false, where: null, payment: 'cod', company: null, receipt: null, account: null };
    cfg.offers.forEach(function (o, i) { if (o.is_default) state.offer = i; });
    state.wanted = state.offer;
    // El formulario sin terminar (5A): el borrador (lo que ya tiene el servidor, cuándo salió, el que espera, el motivo del bloqueo
    // y si el pedido va en camino)
    var draft = { on: !PREVIEW && !!(cfg.abandoned && cfg.abandoned.on), last: '', at: 0, timer: null, blocked: null, done: false, sending: false };
    if (cfg.font) document.head.appendChild(el('link', { rel: 'stylesheet', href: 'https://fonts.googleapis.com/css2?family=' + encodeURIComponent(cfg.font) + ':wght@400;600;700;800&display=swap' }));
    document.head.appendChild(el('style', { id: 'nvf-style', text: css(cfg) }));

    var form = el('form', { class: 'nvf', novalidate: true, 'aria-label': t.title });
    form.appendChild(el('div', { class: 'nvf-title', text: t.title }));
    // El formulario sin terminar: «Ya tenemos tu pedido WEB-12…» si vuelve con su código y ya pidió
    var recoverNote = form.appendChild(el('div', { class: 'nvf-notice nvf-notice-ok nvf-recover-note', role: 'status', hidden: true }));
    var stepN = 0;
    function step(text) {
      stepN++;
      return form.appendChild(el('div', { class: 'nvf-step' }, [el('span', { class: 'nvf-step-n', 'aria-hidden': 'true', text: String(stepN) }), el('span', { text: text })]));
    }
    var expBox = null;

    // Paso: la oferta (solo si hay para elegir) y la talla
    var offers = el('div', { class: 'nvf-offers', role: 'radiogroup', 'aria-label': t.step_offer });
    var offerNodes = cfg.offers.map(function (o, i) {
      var input = el('input', { type: 'radio', name: 'nvf-offer', value: String(i), 'aria-label': o.title });
      var off = el('small', { class: 'nvf-offer-off', hidden: true }); // «No disponible en {lugar}»
      var node = el('label', { class: 'nvf-offer' }, [
        input,
        cfg.product.image ? el('img', { src: cfg.product.image, alt: '', loading: 'lazy' }) : null,
        el('div', { class: 'nvf-offer-main' }, [el('div', { class: 'nvf-offer-title', text: o.title }), o.badge ? el('span', { class: 'nvf-badge', text: o.badge }) : null, off]),
        el('div', { class: 'nvf-price' }, [bs(o.price_bs), o.saving_bs ? el('span', { class: 'nvf-saving', text: fill(t.saving, { ahorro: bs(o.saving_bs) }) }) : null])
      ]);
      var pickOffer = function () { state.offer = i; state.wanted = i; touched('offer'); refreshStock(); update(); draftLater(); };
      input.addEventListener('change', function () { if (state.offer !== i || state.wanted !== i) pickOffer(); });
      // Ofertas por ciudad: tocar la que el formulario ya le eligió (no hay «change»: ya estaba marcada) también la hace suya
      input.addEventListener('click', function () { if (byCity() && state.wanted !== i && !input.disabled) pickOffer(); });
      offers.appendChild(node);
      return { node: node, input: input, off: off };
    });
    var size = null;
    if (cfg.variants.length) {
      size = el('select', { name: 'size', 'aria-label': t.size_label }, [el('option', { value: '', text: t.size_label })].concat(cfg.variants.map(function (v) {
        return el('option', { value: String(v.id), text: v.title });
      })));
      // Revisión en pantalla (16/12/2026): la talla que eligió el cliente (sizeWanted) vuelve sola si cambia a un lugar donde sí hay
      size.addEventListener('change', function () { if (!soldSize()) { state.sizeWanted = size.value ? Number(size.value) : null; refreshStock(); update(); } });
    }
    var manyOffers = cfg.offers.length > 1;
    if (manyOffers) {
      step(t.step_offer);
      form.appendChild(offers);
      if (size) form.appendChild(row('size', t.size_label, null, size, true));
    }

    // Paso: sus datos, con su estado o ciudad (de ahí sale cómo le llega)
    step(t.step_data);
    if (size && !manyOffers) form.appendChild(row('size', t.size_label, null, size, true));
    var codNames = cfg.cities.map(function (x) { return x.name; });
    // .172: los grupos se llenan según el stock de la oferta y la talla elegidas (fillWhere)
    var wherePlaceholder = el('option', { value: '', text: t.where_placeholder });
    var codGroup = el('optgroup', { label: t.where_group_cod });
    var courierGroup = el('optgroup', { label: t.where_group_courier }, STATES.map(function (x) { return el('option', { value: 's:' + x, text: x }); }));
    // Lo agotado: si las encomiendas no tienen ni para la oferta más chica, «Resto del país» trae solo esta opción
    var soldCourierGroup = el('optgroup', { label: t.where_group_courier }, [el('option', { value: 'x:courier', text: t.courier_sold_out })]);
    var f = {
      name: el('input', { name: 'name', autocomplete: 'name', placeholder: t.name_placeholder, maxlength: '80' }),
      phone: el('input', { name: 'phone', type: 'tel', inputmode: 'tel', autocomplete: 'tel', placeholder: t.phone_placeholder, maxlength: '20' }),
      where: el('select', { name: 'where' }, [wherePlaceholder]),
      address: el('input', { name: 'address', autocomplete: 'street-address', placeholder: t.address_placeholder, maxlength: '250' }),
      reference: el('input', { name: 'reference', placeholder: t.reference_placeholder, maxlength: '250' })
    };
    form.appendChild(row('name', t.name_label, 'name', f.name, true));
    form.appendChild(row('phone', t.phone_label, 'phone', f.phone, true));
    form.appendChild(row('where', t.where_label, 'pin', f.where, true));
    // Ofertas por ciudad: si su oferta no alcanza en su lugar, aquí, debajo de lo último que tocó, le decimos cuál quedó
    var offerNote = form.appendChild(el('div', { class: 'nvf-notice nvf-offer-note', role: 'status', hidden: true }));
    var hp = el('input', { name: 'website', tabindex: '-1', autocomplete: 'off' });
    form.appendChild(el('div', { class: 'nvf-hp', 'aria-hidden': 'true' }, [hp]));

    // Paso: la entrega y el pago (aparece cuando elige su estado o ciudad)
    step(t.step_delivery);
    var waitBox = form.appendChild(el('div', { class: 'nvf-wait', text: t.delivery_wait }));
    function choice(group, value, title, note) {
      var input = el('input', { type: 'radio', name: 'nvf-' + group, value: value });
      // el radio va al final: el texto tiene que ser el segundo hijo (la caja de siempre le da el ancho)
      var node = el('label', { class: 'nvf-ship', 'data-choice': group + ':' + value }, [el('span', { class: 'nvf-dot' }),
        el('span', null, [title, note ? el('small', { text: note }) : null]), input]);
      input.addEventListener('change', function () { state.payment = value; touched('pay'); payTap(value); update(); });
      return { node: node, input: input, value: value };
    }
    function choices(parent, list) {
      var box = parent.appendChild(el('div', { 'data-field': 'pay' }, [el('div', { class: 'nvf-sub', text: t.pay_label })]));
      var group = box.appendChild(el('div', { class: 'nvf-ships', role: 'radiogroup', 'aria-label': t.pay_label }));
      list.forEach(function (n) { group.appendChild(n.node); });
      list.box = box; // .242: en testeo, donde no hay stock se esconde (solo al recibir)
      return list;
    }

    // La venta extra: su casilla, escondida hasta que su lugar la tenga (syncExtra). Va en la rama de su lugar, justo antes de
    // elegir cómo paga: quien paga ahora la ve antes de pagar. Solo bolívares
    var extraBox = null, extraInput = null, extraBroken = false;
    if (cfg.extra) {
      var xPrice = bs(cfg.extra.price_bs);
      extraInput = el('input', { type: 'checkbox', name: 'extra' });
      extraBox = el('label', { class: 'nvf-extra', hidden: true }, [extraInput,
        cfg.extra.image ? el('img', { src: cfg.extra.image, alt: '', loading: 'lazy' }) : null,
        el('div', { class: 'nvf-extra-main' }, [
          el('div', { html: escapeHtml(fill(t.extra_box, { titulo: cfg.extra.title, precio: xPrice })).replace(escapeHtml(xPrice), '<b>' + escapeHtml(xPrice) + '</b>') }),
          cfg.extra.saving_bs ? el('small', { text: fill(t.saving, { ahorro: bs(cfg.extra.saving_bs) }) }) : null
        ])
      ]);
      // con la foto de su pago ya subida no cambia: lo que pagó no se mueve solo
      extraInput.addEventListener('change', function () {
        if (extraLocked()) { extraInput.checked = state.extra; return; }
        state.extra = extraInput.checked; touched('extra'); update();
      });
    }

    // A domicilio (en tus ciudades): la dirección, y pagar al recibir o ahora
    var codBox = form.appendChild(el('div', { class: 'nvf-branch', hidden: true }));
    var codNotice = codBox.appendChild(el('div', { class: 'nvf-notice nvf-notice-ok' }));
    codBox.appendChild(row('address', t.address_label, 'pin', f.address, true));
    codBox.appendChild(row('reference', null, 'pin', f.reference, false));
    var codXSlot = codBox.appendChild(el('div')); // la venta extra
    if (extraBox) codXSlot.appendChild(extraBox);
    var codPay = pay.prepaid ? choices(codBox, [choice('pay', 'cod', t.pay_cod, t.pay_cod_note), choice('pay', 'pago_movil', t.pay_now, t.pay_now_note)]) : [];
    var codPmSlot = codBox.appendChild(el('div'));
    if (cfg.express) {
      var expInput = el('input', { type: 'checkbox', name: 'express' });
      expBox = el('label', { class: 'nvf-express' }, [expInput, el('div', null, [
        el('div', { html: escapeHtml(fill(t.express_title, { precio: bs(cfg.express.bs) })).replace(/(Delivery Express)/, '<b>$1</b>') }),
        el('small', { text: t.express_note })
      ])]);
      expInput.addEventListener('change', function () { state.express = expInput.checked; touched('express'); update(); });
      codBox.appendChild(expBox);
    }

    // Por encomienda (el resto del país): la empresa, la agencia de su estado, quien retira, y pagar ahora o con una asesora
    var courierBox = null, c = {}, courierPay = [], courierPmSlot = null, courierXSlot = null;
    if (courierCfg) {
      courierBox = form.appendChild(el('div', { class: 'nvf-branch', hidden: true }));
      c.notice = courierBox.appendChild(el('div', { class: 'nvf-notice' }));
      courierBox.appendChild(el('div', { class: 'nvf-sub', text: t.courier_company_label }));
      var companies = courierBox.appendChild(el('div', { class: 'nvf-companies', role: 'radiogroup', 'aria-label': t.courier_company_label, 'data-field': 'company' }));
      c.companyNodes = courierCfg.companies.map(function (name) {
        var input = el('input', { type: 'radio', name: 'nvf-company', value: name });
        var node = el('label', { class: 'nvf-company' }, [input, el('span', { html: ICONS.truck }), el('b', { text: name }), el('small', { text: t.courier_free })]);
        input.addEventListener('change', function () { pickCompany(name); touched('company'); });
        companies.appendChild(node);
        return { node: node, input: input, name: name };
      });
      c.office = el('select', { name: 'office', disabled: true }, [el('option', { value: '', text: t.courier_office_placeholder })]);
      c.officeRow = courierBox.appendChild(row('office', fill(t.courier_office_label, { empresa: '' }), 'pin', c.office, true));
      c.officeRow.hidden = true;
      c.hint = courierBox.appendChild(el('div', { class: 'nvf-hint', hidden: true }));
      c.addr = courierBox.appendChild(el('div', { class: 'nvf-office-addr', hidden: true }));
      c.links = courierBox.appendChild(el('div', { class: 'nvf-links', hidden: true }));
      c.allBtn = c.links.appendChild(el('button', { type: 'button', class: 'nvf-link', text: t.courier_office_all }));
      c.missingBtn = c.links.appendChild(el('button', { type: 'button', class: 'nvf-link', text: t.courier_office_missing }));
      c.officeText = el('input', { name: 'office_text', placeholder: t.courier_office_text_placeholder, maxlength: '200' });
      c.textRow = courierBox.appendChild(row('office_text', fill(t.courier_office_label, { empresa: '' }), 'pin', c.officeText, true));
      c.textRow.hidden = true;
      c.id = el('input', { name: 'id_number', inputmode: 'text', placeholder: t.courier_id_placeholder, maxlength: '14', autocomplete: 'off' });
      courierBox.appendChild(row('id_number', t.courier_id_label, 'id', c.id, true));
      c.otherBtn = courierBox.appendChild(el('button', { type: 'button', class: 'nvf-link', text: t.courier_other }));
      c.rName = el('input', { name: 'recipient_name', placeholder: t.name_placeholder, maxlength: '80' });
      c.rPhone = el('input', { name: 'recipient_phone', type: 'tel', inputmode: 'tel', placeholder: t.phone_placeholder, maxlength: '20' });
      c.rNameRow = courierBox.appendChild(row('recipient_name', t.courier_name_label, 'name', c.rName, false));
      c.rPhoneRow = courierBox.appendChild(row('recipient_phone', t.courier_phone_label, 'phone', c.rPhone, false));
      c.rNameRow.hidden = true;
      c.rPhoneRow.hidden = true;
      courierXSlot = courierBox.appendChild(el('div')); // la venta extra
      courierPay = choices(courierBox, [choice('cpay', 'pago_movil', t.pay_courier_now, t.pay_courier_now_note)].concat(pay.advisor
        ? [choice('cpay', 'asesora', t.pay_advisor, t.pay_advisor_note)] : []));
      courierPmSlot = courierBox.appendChild(el('div'));
      c.offices = {};
      c.missing = false;
      c.showAll = false;
      c.office.addEventListener('change', showAddress);
      c.allBtn.addEventListener('click', function () { c.showAll = true; fillOffices(c.offices[state.company] || []); c.office.focus(); });
      c.missingBtn.addEventListener('click', function () { setMissing(!c.missing); });
      c.otherBtn.addEventListener('click', function () { c.rNameRow.hidden = false; c.rPhoneRow.hidden = false; c.otherBtn.hidden = true; c.rName.focus(); });
    }
    function pickCompany(name) {
      state.company = name;
      c.showAll = false;
      c.companyNodes.forEach(function (n) { n.node.classList.toggle('is-on', n.name === name); n.input.checked = n.name === name; });
      [c.officeRow, c.textRow].forEach(function (r) { r.querySelector('label').firstChild.textContent = fill(t.courier_office_label, { empresa: name }) + ' '; });
      c.officeRow.hidden = c.missing;
      c.links.hidden = false;
      clearErr(c.officeRow._box, c.officeRow._err);
      var cached = c.offices[name];
      if (cached) return fillOffices(cached);
      c.office.disabled = true;
      c.office.innerHTML = '';
      c.office.appendChild(el('option', { value: '', text: t.pm_loading }));
      fetch(BASE + '/tienda/oficinas?empresa=' + encodeURIComponent(name)).then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) { c.offices[name] = (j && j.offices) || []; if (state.company === name) fillOffices(c.offices[name]); })
        .catch(function () { c.offices[name] = []; if (state.company === name) fillOffices([]); });
    }
    // Primero las agencias de su estado; las demás, por estado, si pide verlas (o si en su estado no hay)
    function fillOffices(list) {
      var where = state.where && state.where.kind === 'courier' ? state.where.state : null;
      var local = list.filter(function (o) { return o.state === where; });
      var all = c.showAll || !local.length;
      var before = c.office.value;
      c.office.innerHTML = '';
      c.office.appendChild(el('option', { value: '', text: t.courier_office_placeholder }));
      var option = function (o) { return el('option', { value: String(o.id), text: o.name + (o.city && o.city !== o.name ? ' (' + o.city + ')' : '') }); };
      if (all) {
        var groups = {};
        list.forEach(function (o) {
          if (!groups[o.state]) { groups[o.state] = el('optgroup', { label: o.state }); c.office.appendChild(groups[o.state]); }
          groups[o.state].appendChild(option(o));
        });
      } else {
        local.forEach(function (o) { c.office.appendChild(option(o)); });
      }
      if (before && c.office.querySelector('option[value="' + before + '"]')) c.office.value = before;
      c.office.disabled = false;
      c.allBtn.hidden = all;
      c.hint.textContent = where && !local.length && list.length ? fill(t.courier_office_none, { empresa: state.company, estado: where }) : t.courier_office_hint;
      c.hint.hidden = c.missing;
      if (!list.length) setMissing(true);
      showAddress();
    }
    function showAddress() {
      var o = (c.offices[state.company] || []).filter(function (x) { return String(x.id) === c.office.value; })[0];
      var address = o ? String(o.address || '').replace(/\.+$/, '') : '';
      var place = o ? (o.city || o.state) : '';
      c.addr.textContent = o ? (address && place && address.toUpperCase().slice(-place.length) === place.toUpperCase() ? address : [address, place].filter(Boolean).join(', ')) : '';
      c.addr.hidden = !o || c.missing;
    }
    function setMissing(on) {
      c.missing = on;
      c.officeRow.hidden = on;
      c.hint.hidden = on;
      c.textRow.hidden = !on;
      c.allBtn.hidden = on || c.showAll;
      c.missingBtn.textContent = on ? t.courier_office_placeholder : t.courier_office_missing;
      showAddress();
      if (on) c.officeText.focus();
    }

    // El pago móvil: la cuenta del día, el monto exacto y la foto del comprobante (va donde haga falta)
    var pm = null;
    if (pay.prepaid || courierCfg) {
      pm = { box: el('div', { class: 'nvf-pm', hidden: true, 'data-field': 'receipt' }) };
      pm.box.appendChild(el('div', { class: 'nvf-pm-title', text: t.pm_title }));
      pm.rows = pm.box.appendChild(el('div', null, [el('div', { class: 'nvf-pm-note', text: t.pm_loading })]));
      pm.amount = el('b');
      pm.amountCopy = el('button', { type: 'button', class: 'nvf-copy', text: t.pm_copy });
      pm.box.appendChild(el('div', { class: 'nvf-pm-row nvf-pm-amount' }, [el('span', null, [el('small', { text: t.pm_amount }), pm.amount]), pm.amountCopy]));
      pm.amountCopy.addEventListener('click', function () { copy(String(totals().total || ''), pm.amountCopy, [t.pm_copy, t.pm_copied]); });
      pm.file = el('input', { type: 'file', accept: 'image/*', name: 'receipt', 'aria-label': t.receipt_label });
      pm.uploadText = el('span', { text: t.receipt_button });
      pm.upload = pm.box.appendChild(el('label', { class: 'nvf-upload' }, [pm.file, el('span', { 'aria-hidden': 'true', html: ICONS.camera }), pm.uploadText]));
      pm.preview = pm.box.appendChild(el('div', { class: 'nvf-preview', hidden: true }));
      pm.err = pm.box.appendChild(el('div', { class: 'nvf-err', role: 'alert' }));
      pm.box.appendChild(el('div', { class: 'nvf-pm-note', text: t.receipt_note }));
      pm.file.addEventListener('change', function () {
        var file = pm.file.files && pm.file.files[0];
        touched('receipt');
        if (!file) return;
        pm.uploadText.textContent = t.pm_loading;
        compress(file, function (data) {
          once(data ? 'pago:foto_ok' : 'pago:foto_mala'); // M1a (G4)
          state.receipt = data;
          pm.uploadText.textContent = data ? t.receipt_change : t.receipt_button;
          pm.preview.innerHTML = '';
          if (data) {
            pm.preview.appendChild(el('img', { src: data, alt: t.receipt_label }));
            pm.preview.appendChild(el('span', { text: '✓ ' + t.receipt_label }));
            pm.upload.classList.remove('is-bad');
            pm.err.classList.remove('is-on');
          }
          pm.preview.hidden = !data;
          syncExtra(); // la venta extra ya no cambia el monto que pagó
        });
      });
    }
    function loadAccount() {
      if (state.account || pm.loading) return;
      pm.loading = true;
      fetch(BASE + '/tienda/pago?p=' + encodeURIComponent(P)).then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          pm.loading = false;
          pm.rows.innerHTML = '';
          if (!j || !j.account) { pm.failed = true; pm.rows.appendChild(el('div', { class: 'nvf-pm-note', text: t.pm_error })); return; }
          state.account = j.account;
          sawAccount();
          j.account.details.forEach(function (d) {
            var b = el('button', { type: 'button', class: 'nvf-copy', text: t.pm_copy });
            b.addEventListener('click', function () { copy(d.value, b, [t.pm_copy, t.pm_copied]); });
            pm.rows.appendChild(el('div', { class: 'nvf-pm-row' }, [el('span', null, [el('small', { text: d.label }), el('b', { text: d.value })]), b]));
          });
        })
        // M1a: pago:sin_cuenta no se cuenta aquí (puede cargar en el siguiente intento): ver noAccount
        .catch(function () { pm.loading = false; pm.failed = true; pm.rows.innerHTML = ''; pm.rows.appendChild(el('div', { class: 'nvf-pm-note', text: t.pm_error })); });
    }

    // Paso: confirmar (el resumen y el botón)
    step(t.step_confirm);
    var sub = el('b'), exp = el('b'), total = el('b'), shipLabel = el('span', { text: t.delivery });
    var expRow = el('div', null, ['Delivery Express', exp]);
    var xSum = el('b');
    var xRow = el('div', null, [t.extra_sum, xSum]);
    form.appendChild(el('div', { class: 'nvf-sum' }, [
      el('div', null, [t.subtotal, sub]), el('div', null, [shipLabel, el('b', { text: t.shipping_price })]), expRow, xRow,
      el('div', { class: 'nvf-total' }, [t.total, total])
    ]));
    var btnTotal = el('span');
    var btnNote = el('small', { text: t.button_note });
    var btn = el('button', { type: 'submit', class: 'nvf-btn' }, [el('span', null, [el('b', null, [t.button + ' · ', btnTotal]), btnNote]),
      el('span', { 'aria-hidden': 'true', html: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg>' })]);
    form.appendChild(btn);
    var msg = el('div', { class: 'nvf-msg', role: 'alert' });
    form.appendChild(msg);
    form.appendChild(el('div', { class: 'nvf-foot', text: t.footnote }));

    f.where.addEventListener('change', function () { if (String(f.where.value).indexOf('x:') === 0) soldWhere(); else pickWhere(); });
    // auto: lo eligió la página (su lugar recuperado con «Terminar mi pedido»), no el cliente: no cuenta lugar:*
    function pickWhere(auto) {
      var v = f.where.value;
      if (!v) state.where = null;
      else if (v.charAt(0) === 'c') state.where = { kind: 'cod', id: Number(v.slice(2)), name: f.where.options[f.where.selectedIndex].text };
      else state.where = { kind: 'courier', state: v.slice(2) };
      if (state.where && auto !== true) once('lugar:' + place(state.where.kind)); // M1a (G4)
      // a domicilio se paga al recibir o ahora; por encomienda, ahora o con una asesora
      if (state.where && state.where.kind === 'cod' && state.payment === 'asesora') state.payment = 'cod';
      if (state.where && state.where.kind === 'courier' && state.payment === 'cod') state.payment = 'pago_movil';
      inheritedNow(); // M1a (G4): de la encomienda a domicilio con el pago móvil que quedó marcado
      if (state.where && state.where.kind === 'courier' && state.company) { c.showAll = false; fillOffices(c.offices[state.company] || []); }
      if (byCity()) refreshStock(); // Ofertas por ciudad: las ofertas y las tallas siguen el lugar elegido
      update();
    }

    // Lo agotado: tocó un lugar «Agotado». No queda elegido, se le dice por qué (y, si hay encomiendas, que puede pedirlo así) y
    // se cuenta: la ciudad, o la de origen de las encomiendas. Los de la fila de «dónde» corren antes y no hacen nada con esto
    function soldWhere() {
      var v = f.where.value.slice(2);
      var courier = v === 'courier';
      var origin = courierCfg || cfg.courier_out || {};
      var id = courier ? Number(origin.city_id) || 0 : Number(v);
      var vid = size && size.value ? Number(size.value) : 0;
      var city = (cfg.cities_out || []).concat(cfg.cities).filter(function (x) { return x.id === id; })[0];
      var text = courier ? t.courier_sold_out_msg : fill(t.where_sold_out_msg, { ciudad: city ? city.name : '' })
        + (courierHelps(vid) ? ' ' + t.where_sold_out_courier : '');
      want(vid, id);
      f.where.value = '';
      pickWhere();
      bad('where', text);
    }
    // Lo agotado: ¿le sirve pedirlo por encomienda? Solo si «Resto del país» está en la lista y las encomiendas tienen la talla
    // que eligió (sin talla, alguna) para la oferta más chica. Con las ofertas por ciudad, la lista se arma sin talla: si no, el
    // aviso le ofrecería la encomienda y, al elegir su estado, la página le borraría la talla porque ahí se agotó
    function courierHelps(vid) {
      return courierGroup.parentNode === f.where && !!courierCfg && enough(courierCfg.stock, minUnits(), vid || null);
    }
    // Lo agotado: tocó una talla «Agotada» (de verdad: ni la oferta más chica alcanza, en su lugar o en ninguna parte). No queda
    // elegida, se le dice y se cuenta con su lugar. El aviso va después: el change de la fila de la talla corre después y lo
    // borraría
    function soldSize() {
      var o = size.options[size.selectedIndex];
      if (!o || o.getAttribute('data-sold') !== '1') return false;
      var vid = Number(size.value);
      var v = cfg.variants.filter(function (x) { return x.id === vid; })[0];
      var h = byCity() ? here() : null;
      var text = h ? fill(t.size_not_here, { talla: v ? v.title : '', lugar: h.name }) : t.size_sold_out_msg;
      want(vid, cityNow());
      state.sizeWanted = h ? vid : null; // la quiere: si cambia a un lugar donde sí hay, vuelve sola
      size.value = '';
      refreshStock();
      update();
      setTimeout(function () { bad('size', text); }, 0);
      return true;
    }
    // La ciudad de donde saldría su pedido: la suya o, por encomienda, la de origen (0 sin lugar)
    function cityNow() {
      var w = state.where;
      if (!w) return 0;
      if (w.kind === 'cod') return w.id;
      var o = courierCfg || cfg.courier_out;
      return o && o.city_id ? Number(o.city_id) : 0;
    }
    // Una opción agotada elegida (la talla «Agotada» o un lugar «Agotado»): no es escribir
    function soldPick(input) {
      if (!input || input.tagName !== 'SELECT' || input.selectedIndex < 1) return false;
      var o = input.options[input.selectedIndex];
      return !!o && (o.getAttribute('data-sold') === '1' || String(o.value).indexOf('x:') === 0);
    }

    function row(key, label, icon, input, required) {
      var id = 'nvf-' + key;
      input.id = id;
      var box = el('div', { class: 'nvf-box' }, [icon ? el('span', { class: 'nvf-ico', html: ICONS[icon] }) : null, input]);
      var err = el('div', { class: 'nvf-err', id: id + '-err' });
      input.setAttribute('aria-describedby', id + '-err');
      if (required) input.setAttribute('aria-required', 'true');
      input.addEventListener('focus', function () { touched(key); });
      // Lo agotado: tocar una opción agotada no cuenta «empezaron» ni manda el InitiateCheckout, y no borra su aviso
      input.addEventListener('input', function () { if (soldPick(input)) return; typed(key, input); clearErr(box, err); });
      input.addEventListener('change', function () { if (soldPick(input)) return; typed(key, input); clearErr(box, err); });
      var kids = label ? [el('label', { for: id }, [label + ' ', required ? el('span', { class: 'nvf-req', text: '*' }) : null]), box, err] : [box, err];
      var r = el('div', { class: 'nvf-row' + (label ? '' : ' no-label'), 'data-field': key }, kids);
      r._box = box;
      r._err = err;
      return r;
    }
    function clearErr(box, err) { box.classList.remove('is-bad'); err.classList.remove('is-on'); }
    // Revisión en pantalla (16/12/2026): borra el aviso de un campo (el de la talla agotada en el lugar de antes)
    function clearBad(key) {
      var r = form.querySelector('[data-field="' + key + '"]');
      if (!r || !r._box) return;
      clearErr(r._box, r._err);
      var input = r.querySelector('input,select');
      if (input) input.removeAttribute('aria-invalid');
    }
    // .242: dice si lo pudo marcar (un campo que el formulario no tiene, como la oferta, no se puede)
    function bad(key, text) {
      if (key === 'receipt' && pm) {
        pm.upload.classList.add('is-bad');
        pm.err.textContent = text;
        pm.err.classList.add('is-on');
        return true;
      }
      if ((key === 'company' && courierBox) || key === 'pay') {
        msg.textContent = text;
        return true;
      }
      if (key === 'city' || key === 'state') key = 'where';
      if (key === 'office' && c.missing) key = 'office_text';
      var r = form.querySelector('[data-field="' + key + '"]');
      if (!r || !r._box) return false;
      r._box.classList.add('is-bad');
      r._err.textContent = text;
      r._err.classList.add('is-on');
      r.querySelector('input,select').setAttribute('aria-invalid', 'true');
      return true;
    }
    // .165 (dueño: "con solo darle clic puede ser una equivocación"): tocar un campo, cambiar de oferta o marcar el express
    // solo cuenta en qué campos estuvo; "empezaron" y el InitiateCheckout salen la primera vez que escribe algo en un campo
    // (o elige su estado o talla), también con el autocompletar del teléfono.
    function touched(key) {
      if (key !== 'submit' && !seenFields[key]) { seenFields[key] = true; track('field:' + key); }
    }
    function typed(key, input) {
      touched(key);
      if (key === 'name' || key === 'phone' || key === 'where' || key === 'size') draftLater();
      if (started || (input && !String(input.value).trim())) return;
      started = true;
      track('start');
      if (cfg.pixel.initiate) {
        var o = cfg.offers[state.offer];
        pixel('InitiateCheckout', content(o.units, o.price_usd));
      }
    }
    function kind() { return state.where ? state.where.kind : null; }
    function totals() {
      var o = cfg.offers[state.offer];
      var withExp = state.express && kind() === 'cod' && cfg.express;
      var expBs = withExp ? cfg.express.bs : 0;
      // la venta extra, si la marcó (syncExtra la desmarca cuando su casilla se esconde)
      var withX = !!(state.extra && cfg.extra);
      var xBs = withX ? cfg.extra.price_bs : 0;
      return { offer: o, sub: o.price_bs, exp: expBs, extra: xBs, total: o.price_bs === null ? null : o.price_bs + (expBs || 0) + (xBs || 0),
        usd: Math.round((o.price_usd + (withExp ? cfg.express.usd : 0) + (withX ? cfg.extra.price_usd : 0)) * 100) / 100 };
    }
    // La venta extra: sale si su lugar la tiene en el mismo almacén que la oferta y la talla elegidas (stock_x; un servidor de
    // antes no lo manda: no sale)
    function extraHere() {
      var w = state.where;
      if (!cfg.extra || extraBroken || !w) return false;
      var p = w.kind === 'courier' ? courierCfg : cfg.cities.filter(function (x) { return x.id === w.id; })[0];
      return !!(p && p.stock_x) && enough(p.stock_x, cfg.offers[state.offer].units, size && size.value ? Number(size.value) : null);
    }
    // Ya subió la foto de su pago móvil: la casilla ya no cambia el monto que pagó (revisión de la 2B: antes podía marcarla
    // después de pagar y el monto subía sin avisarle). Si vuelve a «al recibir», se suelta
    function extraLocked() { return paying() === 'pago_movil' && !!state.receipt; }
    // La casilla sigue a su lugar, a la oferta y a la talla, en la rama de su lugar. Si se esconde, se desmarca: nunca se suma
    // sola. Con la foto del pago subida, sin marcar no sale y marcada se queda (no se puede quitar). Si algo de esto falla, la
    // casilla se va y el formulario sigue como antes (sin ella)
    function syncExtra() {
      if (!extraBox) return;
      try {
        var slot = kind() === 'courier' && courierXSlot ? courierXSlot : codXSlot;
        if (extraBox.parentNode !== slot) slot.appendChild(extraBox);
        var on = extraHere();
        if (!on) state.extra = false;
        var locked = extraLocked();
        extraInput.checked = state.extra;
        extraInput.disabled = locked;
        extraBox.hidden = !on || (locked && !state.extra);
      } catch (e) {
        extraBroken = true;
        state.extra = false;
        try { extraInput.checked = false; extraBox.hidden = true; } catch (e2) { /* nada */ }
      }
    }
    function paying() {
      if (kind() === 'courier') return state.payment === 'asesora' && pay.advisor ? 'asesora' : 'pago_movil';
      return state.payment === 'pago_movil' && pay.prepaid && canPayNow() ? 'pago_movil' : 'cod';
    }
    // .242 (negocio-1): «Pagar ahora» se ofrece donde hay stock. Si ya subió la foto de su pago móvil, se queda aunque
    // después cambie a una oferta, talla o ciudad sin stock (producto en testeo): ya pagó, así que no se manda «al recibir» sin
    // su foto (la agencia le cobraría otra vez); entra pagado y la vendedora ve que se agotó (ofrécele esperar o devuélvele el pago)
    function canPayNow() { return stocked() || !!state.receipt; }
    // .242 (negocio-1): a domicilio, si la ciudad elegida tiene para la oferta y la talla. En un producto en testeo
    // (no_stock_ok) salen también las ciudades sin stock: ahí solo se paga al recibir (no se cobra antes lo que no tenemos)
    function stocked() {
      var w = state.where;
      if (!w || w.kind !== 'cod') return true;
      var city = cfg.cities.filter(function (x) { return x.id === w.id; })[0];
      return !city || enough(city.stock, cfg.offers[state.offer].units, size && size.value ? Number(size.value) : null);
    }
    // .172 (dueño: "no debería ofrecer si no hay stock"): cada ciudad y la de las encomiendas dicen cuánto pueden entregar
    // (hasta la oferta más grande): de esa talla; sin talla elegida, de alguna; sin tallas, del producto
    function enough(stock, units, vid) {
      if (!stock) return true; // un servidor viejo no lo manda
      var sizes = stock.sizes || {};
      if (vid) return (sizes[vid] || 0) >= units;
      var keys = Object.keys(sizes);
      return keys.length ? keys.some(function (k) { return sizes[k] >= units; }) : stock.all >= units;
    }
    function places(units, vid) {
      // .242: un producto en testeo sale en todas sus ciudades (y sus ofertas y tallas, sin «Agotada»)
      var cities = cfg.no_stock_ok ? cfg.cities : cfg.cities.filter(function (x) { return enough(x.stock, units, vid); });
      return { cities: cities, courier: !!courierCfg && enough(courierCfg.stock, units, vid) };
    }
    function canSell(units, vid) { var p = places(units, vid); return p.cities.length > 0 || p.courier; }
    // Lo agotado: las ciudades con delivery donde no alcanza ni la oferta más chica (las que el servidor no manda y las que la
    // página ya no ve), por nombre; y si las encomiendas no tienen ni para la más chica. Lo que solo no alcanza para la oferta
    // elegida no está agotado: no sale, como antes
    function soldPlaces(p, vid) {
      if (!sold()) return { cities: [], courier: false };
      var min = minUnits();
      var seen = {};
      p.cities.forEach(function (x) { seen[x.id] = true; });
      var list = (cfg.cities_out || []).concat(cfg.cities.filter(function (x) { return !enough(x.stock, min, vid); }))
        .filter(function (x) { if (seen[x.id]) return false; seen[x.id] = true; return true; });
      list.sort(function (a, b) { return String(a.name).localeCompare(String(b.name), 'es'); });
      return { cities: list, courier: !p.courier && (!!cfg.courier_out || (!!courierCfg && !enough(courierCfg.stock, min, vid))) };
    }
    function fillWhere(p, vid) {
      var keep = f.where.value;
      while (f.where.lastChild !== wherePlaceholder) f.where.removeChild(f.where.lastChild);
      var cod = p.cities.map(function (x) { return el('option', { value: 'c:' + x.id, text: x.name }); });
      var out = soldPlaces(p, vid || null);
      out.cities.forEach(function (x) { cod.push(el('option', { value: 'x:' + x.id, text: x.name + ' · ' + t.where_sold_out })); });
      if (courierCfg || out.courier) {
        codGroup.textContent = '';
        cod.forEach(function (o) { codGroup.appendChild(o); });
        if (cod.length) f.where.appendChild(codGroup);
        if (p.courier) f.where.appendChild(courierGroup);
        else if (out.courier) f.where.appendChild(soldCourierGroup);
      } else {
        cod.forEach(function (o) { f.where.appendChild(o); });
      }
      f.where.value = keep;
      if (f.where.value !== keep) { f.where.value = ''; state.where = null; } // ya no se puede: que vuelva a elegir
    }
    // Ofertas por ciudad (dueño, 15/12/2026, «apruebo todo»: «si en su ciudad no alcanza la oferta marcada, se la cambia sola
    // por la más grande que sí hay, se lo dice en una línea y las demás quedan en gris»). Con offers_by_city, menos en un
    // producto en testeo (no_stock_ok: se pide igual, nada en gris) y menos si ya falló en esta página (byCityBroken).
    var byCityBroken = false;
    function byCity() { return !!(cfg.offers_by_city && !cfg.no_stock_ok && !byCityBroken); }
    // La oferta activa más chica (la manda el servidor; si no, la de menos unidades)
    function minUnits() {
      var m = Number(cfg.min_units);
      return m >= 1 ? m : Math.min.apply(null, cfg.offers.map(function (o) { return o.units; }));
    }
    // El lugar elegido, con lo que puede despachar hoy y su nombre para los avisos (null: sin lugar)
    function here() {
      var w = state.where;
      if (!w) return null;
      if (w.kind === 'courier') return courierCfg ? { stock: courierCfg.stock, name: t.place_courier } : null;
      var city = cfg.cities.filter(function (x) { return x.id === w.id; })[0];
      return city ? { stock: city.stock, name: city.name } : null;
    }
    // La oferta que queda: la que tocó, si alcanza; si no, la más grande que sí alcanza (por debajo de la suya); si no hay, la
    // más chica que alcance. -1 si ninguna.
    function choose(ok) {
      var w = state.wanted;
      if (ok[w]) return w;
      var wu = cfg.offers[w] ? cfg.offers[w].units : Infinity;
      var best = -1;
      ok.forEach(function (yes, i) {
        if (yes && cfg.offers[i].units < wu && (best < 0 || cfg.offers[i].units > cfg.offers[best].units)) best = i;
      });
      if (best < 0) ok.forEach(function (yes, i) { if (yes && (best < 0 || cfg.offers[i].units < cfg.offers[best].units)) best = i; });
      return best;
    }
    function refreshHere() {
      var before = state.offer; // la que el cliente veía elegida hasta ahora
      // lo que no se puede entregar en ninguna parte sigue sin salir (como antes)
      offerNodes.forEach(function (n, i) { n.node.hidden = !canSell(cfg.offers[i].units, null); });
      var min = minUnits();
      // la lista de lugares, con la oferta más chica: ya no cambia con la oferta ni con la talla
      fillWhere(places(min, null), null);
      var h = here();
      var vid = size && size.value ? Number(size.value) : null;
      // Revisión en pantalla (16/12/2026): la talla que el cliente eligió y se borró porque en el lugar de antes no había vuelve
      // (como la oferta), y el aviso de ese lugar se quita; si en el lugar nuevo tampoco hay, abajo se borra con el aviso de aquí
      if (size && !vid && state.sizeWanted) {
        clearBad('size');
        if (h || canSell(min, state.sizeWanted)) {
          size.value = String(state.sizeWanted);
          vid = size.value ? state.sizeWanted : null;
        }
      }
      // la talla manda sobre la oferta: si con su talla no alcanza ni la más chica en su lugar, se borra y se lo decimos
      if (h && vid && !enough(h.stock, min, vid)) {
        var gone = cfg.variants.filter(function (v) { return v.id === vid; })[0];
        var sizeText = fill(t.size_not_here, { talla: gone ? gone.title : '', lugar: h.name });
        want(vid, cityNow()); // lo agotado: quiso esa talla en ese lugar
        size.value = '';
        vid = null;
        setTimeout(function () { bad('size', sizeText); }, 0); // el change de la fila de la talla lo limpiaría antes
      }
      // cada oferta: en gris la que en su lugar no alcanza (con su talla)
      var ok = offerNodes.map(function (n, i) { return !n.node.hidden && (!h || enough(h.stock, cfg.offers[i].units, vid)); });
      // Revisión en pantalla (16/12/2026): si en su lugar esa oferta sí alcanza con otra talla, lo que falta es su talla: se dice
      // la talla, no la ciudad (un servidor de antes no manda los textos nuevos: queda el de la ciudad)
      var gone2 = vid ? cfg.variants.filter(function (v) { return v.id === vid; })[0] : null;
      var bySize = function (i) { return !!h && !!gone2 && enough(h.stock, cfg.offers[i].units, null); };
      offerNodes.forEach(function (n, i) {
        var off = !!h && !n.node.hidden && !ok[i];
        n.node.classList.toggle('is-off', off);
        n.input.disabled = off;
        n.off.textContent = !off ? '' : bySize(i) && t.offer_not_here_size ? fill(t.offer_not_here_size, { talla: gone2.title, lugar: h.name })
          : fill(t.offer_not_here, { lugar: h.name });
        n.off.hidden = !off;
      });
      var pick = choose(ok);
      var none = pick < 0;
      if (none) { // ninguna alcanza (no debería pasar: su lugar sale si alcanza la más chica): como antes, la primera que sale
        pick = state.offer;
        for (var j = 0; offerNodes[pick].node.hidden && j < offerNodes.length; j++) { if (!offerNodes[j].node.hidden) pick = j; }
      }
      state.offer = pick;
      // el aviso: si en su lugar quedó otra oferta que la que el cliente tiene por suya. Es la que tocó (o la marcada); si esa
      // no se puede pedir en ninguna parte, la que la página le mostraba sin lugar. También si la que veía elegida se acaba de
      // agotar en todas partes (un 422 de stock) y en su lugar quedó otra: nunca le cambiamos la oferta sin decírselo.
      var shown = offerNodes.map(function (n) { return !n.node.hidden; });
      var his = shown[state.wanted] ? state.wanted : choose(shown);
      var changed = !!h && !none && (pick !== his || (pick !== before && !shown[before]));
      if (changed) {
        offerNote.textContent = bySize(his >= 0 ? his : pick) && t.offer_changed_size
          ? fill(t.offer_changed_size, { talla: gone2.title, lugar: h.name, oferta: cfg.offers[pick].title })
          : fill(t.offer_changed, { lugar: h.name, oferta: cfg.offers[pick].title });
      }
      offerNote.hidden = !changed;
      // las tallas: «Agotada» la que no alcanza ni para la más chica (en su lugar o, sin lugar, en ninguna parte). Lo agotado: con
      // show_sold_out se puede tocar (se cuenta y no queda elegida)
      if (size) {
        cfg.variants.forEach(function (v, i) {
          var can = h ? enough(h.stock, min, v.id) : canSell(min, v.id);
          var opt = size.options[i + 1];
          opt.disabled = !can && !sold();
          opt.setAttribute('data-sold', !can && sold() ? '1' : '');
          opt.textContent = can ? v.title : v.title + ' · ' + t.size_sold_out;
        });
        if (size.value && sizeOff()) size.value = '';
      }
    }
    // Si lo nuevo falló: nada en gris ni apagado, y esa página sigue como antes
    function clearHere() {
      offerNodes.forEach(function (n) {
        try { n.node.classList.remove('is-off'); n.input.disabled = false; n.off.hidden = true; } catch (e) { /* nada */ }
      });
      try { offerNote.hidden = true; } catch (e) { /* nada */ }
    }
    function refreshStock() {
      if (byCity()) {
        try {
          refreshHere();
          return;
        } catch (e) {
          byCityBroken = true;
          clearHere();
        }
      }
      offerNodes.forEach(function (n, i) { n.node.hidden = !canSell(cfg.offers[i].units, null); });
      if (offerNodes[state.offer].node.hidden) {
        for (var i = 0; i < offerNodes.length; i++) { if (!offerNodes[i].node.hidden) { state.offer = i; break; } }
      }
      var units = cfg.offers[state.offer].units;
      if (size) {
        var min = minUnits();
        cfg.variants.forEach(function (v, i) {
          var ok = canSell(units, v.id);
          // lo agotado: la que no alcanza ni para la oferta más chica se puede tocar (se cuenta); la que solo no alcanza para
          // la elegida, como antes
          var all = sold() && !canSell(min, v.id);
          var opt = size.options[i + 1];
          opt.disabled = !ok && !all;
          opt.setAttribute('data-sold', !ok && all ? '1' : '');
          opt.textContent = ok ? v.title : v.title + ' · ' + t.size_sold_out;
        });
        // la talla elegida que ya no se puede (otra oferta) se vacía sola, sin aviso y sin contar
        if (size.value && sizeOff()) size.value = '';
      }
      var vid = size && size.value ? Number(size.value) : null;
      fillWhere(places(units, vid), vid);
    }
    // La talla elegida ya no se puede elegir: apagada, o agotada (se puede tocar, pero no queda elegida)
    function sizeOff() {
      var o = size.options[size.selectedIndex];
      return !o || o.disabled || o.getAttribute('data-sold') === '1';
    }
    function list(names) { return names.length > 1 ? names.slice(0, -1).join(', ') + ' y ' + names[names.length - 1] : names.join(''); }
    function update() {
      offerNodes.forEach(function (n, i) { n.node.classList.toggle('is-on', i === state.offer); n.input.checked = i === state.offer; });
      syncExtra();
      var k = kind();
      var p = paying();
      waitBox.hidden = !!k;
      codBox.hidden = k !== 'cod';
      if (courierBox) courierBox.hidden = k !== 'courier';
      if (k === 'cod') codNotice.textContent = fill(t.cod_notice, { ciudad: state.where.name });
      if (k === 'courier') c.notice.textContent = fill(t.courier_notice, { estado: state.where.state, ciudades: list(codNames) });
      codPay.concat(courierPay).forEach(function (n) { n.node.classList.toggle('is-on', n.value === p); n.input.checked = n.value === p; });
      if (codPay.box) codPay.box.hidden = !canPayNow();
      if (pm) {
        var show = p === 'pago_movil' && !!k;
        var slot = k === 'courier' ? courierPmSlot : codPmSlot;
        if (show && pm.box.parentNode !== slot) slot.appendChild(pm.box);
        pm.box.hidden = !show;
        if (show) loadAccount();
        sawAccount();
      }
      btnNote.textContent = p === 'pago_movil' ? t.button_note_prepaid : p === 'asesora' ? t.button_note_advisor : t.button_note;
      shipLabel.textContent = k === 'courier' ? t.courier_shipping : t.delivery;
      var x = totals();
      sub.textContent = bs(x.sub);
      exp.textContent = bs(x.exp);
      expRow.style.display = x.exp ? '' : 'none';
      xSum.textContent = bs(x.extra);
      xRow.style.display = x.extra ? '' : 'none';
      total.textContent = bs(x.total);
      btnTotal.textContent = bs(x.total);
      if (pm) pm.amount.textContent = bs(x.total);
    }
    function escapeHtml(s) { return String(s).replace(/[&<>"']/g, function (ch) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]; }); }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      once('envio:intento'); // M1a (G2): el primer toque, con o sin errores
      noAccount();
      msg.textContent = '';
      var errors = [];
      var k = kind();
      if (size && !size.value) errors.push(['size', t.error_required]);
      if (f.name.value.trim().length < 3) errors.push(['name', t.error_required]);
      if (!phoneOk(f.phone.value)) errors.push(['phone', f.phone.value.trim() ? t.error_phone : t.error_required]);
      if (!k) errors.push(['where', t.error_where]);
      if (k === 'cod' && f.address.value.trim().length < 5) errors.push(['address', t.error_required]);
      if (k === 'courier') {
        if (!state.company) errors.push(['company', t.error_office]);
        else if (!c.missing && !c.office.value) errors.push(['office', t.error_office]);
        if (c.missing && c.officeText.value.trim().length < 4) errors.push(['office_text', t.error_office]);
        if (!idOk(c.id.value)) errors.push(['id_number', c.id.value.trim() ? t.error_id : t.error_required]);
      }
      if (k && paying() === 'pago_movil' && !state.receipt) errors.push(['receipt', t.error_receipt]);
      if (errors.length) {
        errors.forEach(function (x) { bad(x[0], x[1]); once('error:' + x[0]); }); // M1a (G2): en qué campo
        track('error');
        var firstBad = form.querySelector('[aria-invalid="true"]') || (pm && pm.upload.classList.contains('is-bad') ? pm.file : null);
        if (firstBad) { firstBad.focus(); if (firstBad === (pm && pm.file)) pm.box.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
        return;
      }
      typed('submit');
      track('submit');
      paidWith(paying(), k);
      var x = totals();
      if (PREVIEW) {
        done({ order: 'WEB-0', duplicate: false, whatsapp: null }, true);
        return;
      }
      btn.disabled = true;
      var courier = k === 'courier';
      // .242: un objeto (se convierte a texto en cada envío): si la página lleva más de un día abierta, la firma se renueva
      var payload = {
        p: P, offer: x.offer.id, variant: size ? Number(size.value) : null, name: f.name.value.trim(), phone: f.phone.value.trim(),
        city: courier ? null : state.where.id, address: courier ? null : f.address.value.trim(), reference: courier ? null : f.reference.value.trim(),
        express: !courier && state.express, payment: paying(), account: state.account ? state.account.id : null,
        // la venta extra, si la marcó, y lo que vio: cuál, cuántas y a qué precio (si el dueño la cambia mientras llena, el servidor
        // lo sabe y no le cobra otra cosa)
        extra: !!(state.extra && cfg.extra), extra_id: state.extra && cfg.extra ? cfg.extra.id : null,
        extra_units: state.extra && cfg.extra ? cfg.extra.units : null, extra_usd: state.extra && cfg.extra ? cfg.extra.price_usd : null,
        receipt: paying() === 'pago_movil' ? state.receipt : null,
        courier: courier ? { company: state.company, office_id: c.missing ? null : Number(c.office.value) || null, office_text: c.missing ? c.officeText.value.trim() : null,
          state: state.where.state, id_number: c.id.value.trim(), recipient_name: c.rName.value.trim() || null,
          recipient_phone: c.rPhone.value.trim() || null } : null,
        rate: cfg.rate, visitor: visitor, landing: first && first.landing, referrer: first && first.referrer, page: location.href,
        fbp: cookie('_fbp'), fbc: fbc(), hp: hp.value, ts: cfg.ts, sig: cfg.sig,
        // el formulario sin terminar: el código con el que volvió (el servidor revisa que sea suyo)
        recover: recoverCode
      };
      if (TEAM) payload.equipo = 1; // M1a: el servidor no cuenta las fallas de esta visita
      // el chat en las landings: de qué lado de la comparación venía y su visitante del chat (solo si el chat está en el producto)
      if (cfg.chat) {
        payload.chat_g = chat.group;
        payload.chat_v = chat.visitor;
      }
      draftHold(true);
      newRound(); // Píxel B: una tanda nueva de envíos
      if (Date.now() - cfgAt > 23 * 3600 * 1000) { renew(payload); return; }
      send(payload, 0, false);
    });
    // M1a (G4): el camino del pago, solo con toques de verdad (a domicilio «al recibir» viene marcado; en la encomienda, el pago
    // móvil se marca solo). tappedNow: tocó «Pagar ahora» a domicilio en esta página, o le quedó marcado al pasar de la encomienda
    // a domicilio (pago:ahora_heredado: así pago:ahora + pago:ahora_heredado son todos los que tuvieron el pago móvil a domicilio)
    var tappedNow = false;
    function inheritedNow() {
      try {
        if (!tappedNow && kind() === 'cod' && paying() === 'pago_movil') { tappedNow = true; once('pago:ahora_heredado'); }
      } catch (e) { /* nada */ }
    }
    // La cuenta no cargó y, al tocar «Confirmar pedido» o al irse de la página, sigue sin cargar con el pago móvil a la vista
    // (si carga en otro intento, solo cuenta pago:vio_datos: los dos no salen en la misma página salvo que se vaya y vuelva)
    function noAccount() {
      try {
        if (pm && pm.failed && !state.account && !pm.box.hidden && paying() === 'pago_movil') once('pago:sin_cuenta');
      } catch (e) { /* nada */ }
    }
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { noAccount(); flush(); } });
    function payTap(value) {
      try {
        if (value === 'pago_movil' && kind() === 'cod') { tappedNow = true; once('pago:ahora'); }
        else if (value === 'asesora') once('pago:asesora');
        else if (value === 'cod' && tappedNow) once('pago:cambio_a_recibir');
      } catch (e) { /* nada */ }
    }
    // Vio el monto y la cuenta (el cuadro del pago móvil a la vista, con la cuenta ya cargada), por lugar
    function sawAccount() {
      try {
        if (pm && !pm.box.hidden && state.account && kind()) once('pago:vio_datos:' + place(kind()));
      } catch (e) { /* nada */ }
    }
    // Con qué pagó al enviar (pasó la revisión de la página)
    function paidWith(p, k) {
      try {
        if (p === 'pago_movil') { if (k === 'cod') inheritedNow(); once('envio:ahora:' + place(k)); }
        else if (p === 'asesora') once('envio:asesora');
        else {
          once('envio:al_recibir');
          if (tappedNow) once('envio:al_recibir_tras_ahora');
        }
      } catch (e) { /* nada */ }
    }
    // .242 (tienda-5): quien ya pagó con pago móvil nunca pasa a Releasit. Espera hasta 60 segundos (la foto sube lenta
    // con datos malos; si se corta así, no se reintenta solo: él toca otra vez y, si ya había entrado, el servidor dice que es el
    // mismo pedido). Al recibir y con una asesora siguen como antes: si no sale en 2 intentos, Releasit.
    function send(payload, attempt, renewed) {
      var prepaid = payload.payment === 'pago_movil';
      // M1a (G1): el servidor cuenta el motivo solo del primer envío de cada tanda (un reintento automático no suma otra vez)
      payload.intento = attempt;
      if (renewed) payload.renovada = 1;
      // Píxel B: al recibir también hay tiempo máximo (COD_TIMEOUT): con mala señal la conexión se cuelga en vez de fallar
      var ctrl = window.AbortController ? new AbortController() : null;
      var timedOut = false;
      var timer = ctrl ? setTimeout(function () { timedOut = true; ctrl.abort(); }, prepaid ? 60000 : COD_TIMEOUT) : null;
      fetch(BASE + '/tienda/pedidos', { method: 'POST', body: JSON.stringify(payload), headers: { 'Content-Type': 'text/plain' }, signal: ctrl ? ctrl.signal : undefined })
        // Píxel B: la falla de red (o el tiempo agotado) se marca aparte; una respuesta que no es JSON trae su código
        .then(function (r) {
          return r.json().then(function (j) { return { status: r.status, j: j || {} }; }, function () { return { status: r.status, j: {} }; });
        }, function () { var n = new Error('network'); n.network = true; throw n; })
        .then(function (r) {
          if (timer) clearTimeout(timer);
          if (r.status === 200 && r.j.ok) return done(r.j, false);
          // Píxel B (D2): otro envío de este pedido se está guardando: espera y vuelve a enviar (nunca Releasit)
          if (r.status === 409 && r.j.saving) return saving(payload, attempt, renewed, r.j.message);
          btn.disabled = false;
          draftHold(false);
          // la página llevaba más de un día abierta: firma nueva y otra vez (una sola)
          if (r.status === 422 && r.j.expired && !renewed) return renew(payload);
          // La venta extra se agotó (o se apagó) mientras llenaba: se la quitamos, lo decimos y vuelve a tocar el botón. Su lugar y
          // su oferta se quedan. Es un error de datos, no de conexión: también con pago móvil (el servidor no lo manda si ya pagó)
          if (r.status === 422 && r.j.extra_stock) {
            var at = !state.where ? null : state.where.kind === 'courier' ? courierCfg : cfg.cities.filter(function (x) { return x.id === state.where.id; })[0];
            var noExtra = function (p) { if (p && p.stock_x) p.stock_x = { all: 0, sizes: {} }; };
            noExtra(at);
            // las encomiendas salen de una ciudad con delivery: si ahí ya no está, tampoco en la otra
            if (courierCfg && courierCfg.city_id) {
              if (at === courierCfg) noExtra(cfg.cities.filter(function (x) { return x.id === courierCfg.city_id; })[0]);
              else if (at && at.id === courierCfg.city_id) noExtra(courierCfg);
            }
            state.extra = false;
            update();
            msg.textContent = fill(t.error_extra, { extra: r.j.extra || (cfg.extra && cfg.extra.name) || '' });
            track('error');
            return;
          }
          if (r.status === 422 && r.j.stock) {
            // lo agotado: el servidor ya lo contó (no se vuelve a contar si después toca ese lugar o esa talla)
            if (sold()) { try { wantSeen(wantKey(size && size.value ? Number(size.value) : 0, cityNow()), true); } catch (e) { /* nada */ } }
            draftBlock('stock');
            // .172: se agotó mientras llenaba el formulario: esa ciudad (o las encomiendas) ya no alcanza para lo que eligió
            var units = cfg.offers[state.offer].units;
            var vid = size && size.value ? Number(size.value) : null;
            var where = r.j.courier ? courierCfg : cfg.cities.filter(function (x) { return state.where && x.id === state.where.id; })[0];
            // La venta extra: lo que sale con ella (stock_x) es de ese mismo stock: baja igual
            var lower = function (p) {
              if (!p || !p.stock) return;
              [p.stock, p.stock_x].forEach(function (s) {
                if (!s) return;
                if (vid) { if (s.sizes) s.sizes[vid] = Math.min(s.sizes[vid] || 0, units - 1); } else s.all = Math.min(s.all, units - 1);
              });
            };
            lower(where);
            // Ofertas por ciudad: las encomiendas salen de una ciudad con delivery; si se agotó en una, también en la otra
            if (byCity() && courierCfg && courierCfg.city_id) {
              if (r.j.courier) lower(cfg.cities.filter(function (x) { return x.id === courierCfg.city_id; })[0]);
              else if (where && where.id === courierCfg.city_id) lower(courierCfg);
            }
            refreshStock();
            update();
            bad('where', fill(t.error_stock, { ciudad: r.j.city || '' }));
            track('error');
            return;
          }
          if (r.status === 422 && r.j.fields) {
            var marked = false;
            r.j.fields.forEach(function (k) {
              if (bad(k, ({ phone: t.error_phone, receipt: t.error_receipt, id_number: t.error_id, office: t.error_office, company: t.error_office, city: t.error_where, state: t.error_where })[k] || t.error_required)) marked = true;
            });
            track('error');
            // .242: lo que el cliente no puede corregir aquí (la oferta cambió mientras tenía la página abierta)
            if (!marked && prepaid) stuck(t.send_failed, true);
            return;
          }
          // .242: muchos pedidos desde su conexión (el servidor lo cuenta). Píxel B: si el pedido ya llegó (hubo un 409), nunca Releasit
          if (r.status === 429 && r.j.busy) { draftBlock('limite'); return prepaid ? stuck(t.send_busy, true) : landed ? sendAgain() : giveUp(); }
          // el tope del día o el del teléfono (el servidor no guardó nada): quien ya pagó ve también el número para mandar su
          // comprobante; al recibir, solo el mensaje, como antes
          if (r.status === 429 && r.j.message) {
            draftBlock('limite');
            if (prepaid) return stuck(r.j.message, true);
            msg.textContent = r.j.message;
            return;
          }
          // .242: ahora no se puede recibir (el formulario se apagó, o la firma nueva tampoco sirvió)
          if (prepaid && (r.status === 404 || r.status === 422)) return stuck(r.j.message || t.send_failed, true);
          var err = new Error('status ' + r.status);
          err.status = r.status;
          throw err;
        })
        .catch(function (e) {
          if (timer) clearTimeout(timer);
          if (timedOut) once('envio:tiempo'); else if (e && e.network) once('envio:sin_respuesta'); else if (e && e.status >= 500) once('envio:error_servidor'); // M1a (G2)
          if (prepaid && timedOut) return stuck(t.send_failed, false);
          // Píxel B: un error de esta misma página (no de la red ni del servidor) no se reintenta ni lleva a Releasit
          if (!e || (!e.network && !e.status)) return pageError(prepaid);
          if (e.network) netFailed = true;
          // otra vez el mismo pedido: el borrador sigue esperando (un error del servidor ya lo había soltado). Píxel B: al
          // recibir, sin red o con un error del servidor, 3 reintentos antes de Releasit; lo demás, uno, como antes
          var waits = retryWaits(prepaid, e);
          if (attempt < waits.length) {
            once('envio:reintento'); // M1a (G2)
            btn.disabled = true;
            draftHold(true);
            setTimeout(function () { send(payload, attempt + 1, renewed); }, waits[attempt]);
            return;
          }
          if (prepaid) return stuck(t.send_failed, false);
          if (landed) return sendAgain();
          // Píxel B: sin red, el primer envío pudo entrar: la primera tanda así deja el formulario («toca otra vez»: si entró,
          // contesta «repetido»); si la siguiente tanda tampoco tiene red, Releasit (el servidor puede estar caído)
          if (netFailed && netRounds++ < 1) return sendAgain();
          giveUp();
        });
    }
    // Píxel B (plan del pago anticipado, Paso P; D2): con mala señal el primer envío pudo entrar aunque la respuesta no llegó. Si
    // al recibir pasara a Releasit, quedarían 2 pedidos y 2 Purchase. Por eso: sin red o con un error del servidor, 3 reintentos
    // (1,5, 4 y 8 segundos después de cada falla; el servidor trata el reenvío como el mismo pedido), y el 409 «ya lo estamos
    // guardando» (el candado de ese teléfono está tomado) espera 4 segundos y vuelve a enviar. Después de un 409 el pedido ya
    // llegó al servidor: nunca más Releasit en esta página, solo «toca otra vez» (que contesta «repetido»).
    // Revisión del Píxel B: al recibir, el envío también se corta a los 25 segundos (COD_TIMEOUT) y cuenta como falla de red;
    // un error de la propia página no se reintenta (pageError); sin red en toda una tanda, la primera vez el formulario se queda
    // (netFailed/netRounds); con pago móvil, el 409 espera más (la foto vuelve a subir en cada envío: el servidor la exige);
    // y los eventos del pedido salen una sola vez por navegador (fireEvents), también en un «repetido» sin cambios: así el
    // Purchase del navegador no se pierde cuando la primera respuesta no llegó (el mismo eventID: Meta cuenta uno).
    var RETRY_WAITS = [1500, 4000, 8000];
    var COD_TIMEOUT = 25000;
    var SAVING_WAIT = 4000, SAVING_MAX = 6, SAVING_WAIT_PAID = 10000, SAVING_MAX_PAID = 4;
    var landed = false, busy = 0, netFailed = false, netRounds = 0;
    function newRound() {
      busy = 0;
      netFailed = false;
    }
    function retryWaits(prepaid, e) {
      var status = e && e.status;
      return prepaid || (status >= 400 && status < 500) ? [1500] : RETRY_WAITS;
    }
    function saving(payload, attempt, renewed, text) {
      landed = true;
      var paid = payload.payment === 'pago_movil';
      if (++busy > (paid ? SAVING_MAX_PAID : SAVING_MAX)) {
        busy = 0;
        return paid ? stuck(text || t.send_failed, false) : sendAgain();
      }
      btn.disabled = true;
      draftHold(true);
      msg.textContent = text || '';
      setTimeout(function () { send(payload, attempt, renewed); }, paid ? SAVING_WAIT_PAID : SAVING_WAIT);
    }
    // El pedido ya llegó al servidor (o pudo llegar): el formulario se queda con sus datos y él toca otra vez
    function sendAgain() {
      busy = 0;
      btn.disabled = false;
      draftHold(false);
      msg.textContent = t.send_failed;
    }
    function pageError(prepaid) {
      if (prepaid) return stuck(t.send_failed, false);
      sendAgain();
    }
    // Cada evento una sola vez por navegador (su id: nuv-pedido-N, nuv-web-N); si no se puede guardar, una vez por página
    var fired = {};
    function fireEvents(events) {
      events.forEach(function (e) {
        try {
          var key = 'nvf-ev:' + e.name + ':' + e.id;
          var stored = null;
          try { stored = window.localStorage.getItem(key); } catch (x) { /* sin almacenamiento */ }
          if (fired[key] || stored) return;
          fired[key] = true;
          try { window.localStorage.setItem(key, '1'); } catch (x) { /* sin almacenamiento */ }
          pixel(e.name, { value: e.value, currency: e.currency, content_ids: [cfg.pixel && cfg.pixel.content_id], content_type: 'product', num_items: e.num_items }, e.id);
        } catch (x) { /* el píxel nunca frena el pedido */ }
      });
    }
    // .242 (tienda-5): la página pide una firma nueva (la tasa y lo demás no cambian: es lo que el cliente vio y pagó) y
    // vuelve a enviar a los 3,5 segundos (el servidor pide 3 desde la firma). Si no se puede, como un envío que falló.
    function renew(payload) {
      once('envio:firma_nueva'); // M1a (G2)
      var prepaid = payload.payment === 'pago_movil';
      btn.disabled = true;
      draftHold(true);
      var url = BASE + '/tienda/productos/' + encodeURIComponent(P) + '?tasa=' + encodeURIComponent(RATE) + '&precio=' + encodeURIComponent(PAGE_PRICE);
      fetch(url).then(function (r) { if (!r.ok) throw new Error('status ' + r.status); return r.json(); })
        .then(function (n) {
          if (!n || !n.enabled || !n.ts || !n.sig) {
            btn.disabled = false;
            draftHold(false);
            return prepaid ? stuck(t.send_failed, true) : landed ? sendAgain() : giveUp();
          }
          cfg.ts = n.ts;
          cfg.sig = n.sig;
          if (n.contact !== undefined) cfg.contact = n.contact;
          cfgAt = Date.now();
          payload.ts = n.ts;
          payload.sig = n.sig;
          setTimeout(function () { send(payload, 0, true); }, 3500);
        })
        .catch(function () {
          btn.disabled = false;
          draftHold(false);
          if (prepaid) return stuck(t.send_failed, false);
          if (landed) return sendAgain();
          giveUp();
        });
    }
    // .242 (tienda-5): el formulario se queda con sus datos y su foto, y dice por qué. La primera falla se cuenta; a la
    // segunda (o si ahora no se puede recibir), el número de contacto.
    var fails = 0;
    function stuck(text, contactNow) {
      btn.disabled = false;
      draftHold(false);
      msg.textContent = text;
      fails++;
      draftBlock(contactNow || fails >= 2 ? 'contact' : 'send_failed');
      if (fails === 1) { track('send_failed'); flush(); }
      if (contactNow || fails >= 2) showContact();
    }
    // El número de «Tu WhatsApp» y «Enviar mis datos por WhatsApp», que abre el chat con los datos de su pedido escritos (la
    // foto la adjunta él). Solo le sale a quien eligió pagar ahora con pago móvil.
    var contactBox = null;
    function showContact() {
      if (!cfg.contact || !cfg.contact.number) return;
      if (!contactBox) {
        contactBox = el('div', { class: 'nvf-notice nvf-contact-box', role: 'status' });
        msg.parentNode.insertBefore(contactBox, msg.nextSibling);
        track('contact');
        flush();
      }
      contactBox.innerHTML = '';
      contactBox.appendChild(el('div', { text: fill(t.send_contact, { numero: cfg.contact.text }) }));
      var digits = String(cfg.contact.number).replace(/\D+/g, '');
      var link = el('a', { class: 'nvf-contact', href: 'https://wa.me/' + digits, target: '_blank', rel: 'noopener', text: t.send_contact_button });
      // los datos de ese momento (si corrigió algo después de la falla, van corregidos)
      var refresh = function () { link.href = 'https://wa.me/' + digits + '?text=' + encodeURIComponent(contactMessage()); };
      refresh();
      link.addEventListener('click', refresh);
      link.addEventListener('click', function () { once('contacto:clic'); flush(); }); // M1a (G3)
      contactBox.appendChild(link);
      chatLater(); // el botón «¿Dudas?» no tapa «Enviar mis datos por WhatsApp»
    }
    function contactMessage() {
      var x = totals();
      var w = state.where;
      var variant = size && size.value ? cfg.variants.filter(function (v) { return String(v.id) === size.value; })[0] : null;
      var sizeName = variant ? variant.title : '';
      var addr = f.address.value.trim(), ref = f.reference.value.trim();
      var office = !w || w.kind !== 'courier' ? '' : c.missing ? c.officeText.value.trim() : (c.office.value ? c.office.options[c.office.selectedIndex].text : '');
      var entrega = !w ? '' : w.kind === 'cod'
        ? w.name + (addr ? ', ' + addr : '') + (ref ? ' (' + ref + ')' : '')
        : (state.company || 'encomienda') + (office ? ', ' + office : '') + ', ' + w.state + (c.id.value.trim() ? ' · cédula ' + c.id.value.trim() : '');
      // con la venta extra, si la marcó (el monto ya la lleva)
      var oferta = x.offer.title + (state.extra && cfg.extra ? ' + ' + cfg.extra.units + ' ' + cfg.extra.name : '');
      return fill(t.send_contact_message, { nombre: f.name.value.trim(), telefono: f.phone.value.trim(), oferta: oferta,
        talla: sizeName ? ', talla ' + sizeName : '', entrega: entrega, monto: bs(x.total) });
    }
    function done(res, preview) {
      draftStop();
      busy = 0;
      // .168: los eventos que dice el servidor (el "pedido hecho" siempre; el Purchase si sale al pedir). Píxel B: también en un
      // «repetido» sin cambios (la respuesta del primero pudo no llegar), una sola vez por navegador y con el mismo eventID
      var events = res.events || (res.event ? [{ name: 'Purchase', id: res.event.id, value: res.event.value, currency: res.event.currency, num_items: res.event.num_items }] : []);
      if (!preview && (!res.duplicate || !res.changed)) fireEvents(events);
      var paid = (res.payment || paying()) === 'pago_movil';
      var advisor = (res.payment || paying()) === 'asesora';
      // .242 (tienda-4): si lo volvió a enviar con algo distinto, lo guardamos y una asesora lo confirma por WhatsApp
      var text = res.duplicate ? fill(res.changed ? t.repeat_changed_text : t.repeat_text, { pedido: res.order })
        : (paid ? (res.after_hours ? fill(t.thanks_prepaid_closed, { horario: res.hours || '', cuando: res.when || '' }) : t.thanks_prepaid_open)
          : (advisor ? t.thanks_advisor : t.thanks_text));
      var box = el('div', { class: 'nvf-done', role: 'status' }, [
        el('h3', { text: fill(paid ? t.thanks_prepaid_title : t.thanks_title, { pedido: res.order }) }),
        el('p', { text: text }),
        res.whatsapp && (res.duplicate ? res.changed : (paid || advisor)) ? el('p', { class: 'nvf-done-sub', text: t.thanks_go_whatsapp }) : null
      ]);
      if (res.whatsapp) {
        var a = el('a', { href: res.whatsapp, rel: 'noopener', text: t.thanks_button });
        a.addEventListener('click', function () { goWhatsapp(res); });
        box.appendChild(a);
      }
      form.parentNode.replaceChild(box, form);
      root = box;
      box.scrollIntoView({ behavior: 'smooth', block: 'center' });
      chatLater(); // el botón «¿Dudas?» no tapa el de WhatsApp (también donde el navegador no avisa que el formulario cambió)
      // quien pagó por adelantado lee primero lo de su pago (y el horario, si es de noche)
      if (res.whatsapp && !preview) setTimeout(function () { goWhatsapp(res); location.href = res.whatsapp; }, paid ? 6000 : 1800);
    }
    var wentWhatsapp = false;
    function goWhatsapp(res) {
      if (wentWhatsapp) return;
      wentWhatsapp = true;
      pixel('Lead', { content_ids: [cfg.pixel.content_id], content_type: 'product' });
      track('whatsapp');
      flush(res.id);
    }

    // El formulario sin terminar (5A): el borrador en el servidor, sin casilla (decisión del dueño). Nunca la dirección, los
    // puntos de referencia, la cédula ni un pago. Todo dentro de try: si algo falla, el formulario sigue como antes
    function draftData() {
      var w = state.where;
      var o = cfg.offers[state.offer];
      return { name: f.name.value.trim(), phone: f.phone.value.trim(), offer: o ? o.id : null, variant: size && size.value ? Number(size.value) : null,
        city: w && w.kind === 'cod' ? w.id : null, state: w && w.kind === 'courier' ? w.state : null };
    }
    // beacon: al salir de la página; blocked: tocó «CONFIRMAR» y no entró (se manda aunque no haya cambiado nada)
    function draftSend(beacon, blocked) {
      if (!draft.on || draft.done || (draft.sending && !blocked)) return;
      try {
        clearTimeout(draft.timer);
        draft.timer = null;
        var x = draftData();
        if (x.name.length < 3 || !phoneOk(x.phone)) return;
        var key = JSON.stringify(x);
        if (key === draft.last && !blocked) return;
        draft.last = key;
        draft.at = Date.now();
        var body = JSON.stringify(Object.assign({ p: P, visitor: visitor, landing: first && first.landing, referrer: first && first.referrer, page: location.href,
          fbp: cookie('_fbp'), fbc: fbc(), hp: hp.value, ts: cfg.ts, sig: cfg.sig, recover: recoverCode }, x, blocked ? { blocked: blocked } : {}));
        var url = BASE + '/tienda/borrador';
        if (beacon && navigator.sendBeacon) navigator.sendBeacon(url, new Blob([body], { type: 'text/plain' }));
        else fetch(url, { method: 'POST', body: body, keepalive: true, headers: { 'Content-Type': 'text/plain' } }).catch(function () {});
      } catch (e) { /* el borrador nunca frena el formulario */ }
    }
    // Cada 8 segundos como mucho mientras escribe (la primera vez, enseguida)
    function draftLater() {
      if (!draft.on || draft.done || draft.sending || draft.timer) return;
      try {
        draft.timer = setTimeout(function () { draft.timer = null; draftSend(false); }, Math.max(0, 8000 - (Date.now() - draft.at)));
      } catch (e) { /* nada */ }
    }
    // El primer motivo se queda (el servidor tampoco lo cambia)
    function draftBlock(reason) {
      if (draft.blocked) return;
      draft.blocked = reason;
      draftSend(false, reason);
    }
    function draftStop() { draft.done = true; clearTimeout(draft.timer); draft.timer = null; }
    // Tocó «CONFIRMAR PEDIDO»: mientras el pedido va en camino no sale ningún borrador (si corrigió algo justo antes, ese borrador
    // llegaría con el pedido ya hecho y quedaría como otro formulario sin terminar). Si el pedido no entra, vuelve y sale lo que
    // haya cambiado mientras
    function draftHold(on) {
      draft.sending = on;
      if (on) { clearTimeout(draft.timer); draft.timer = null; } else draftLater();
    }
    // Releasit de respaldo: antes de quitar el formulario, el borrador queda «bloqueado»
    function giveUp() { draftBlock('fallback'); fallback('send'); }
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden' && draft.timer) draftSend(true);
    });
    // Vuelve con su código: sus datos (solo en los 30 minutos después de tocar el botón). Sin datos, el formulario como siempre
    function recover() {
      if (!recoverCode || !draft.on) return;
      try {
        fetch(BASE + '/tienda/borrador/' + encodeURIComponent(recoverCode) + '?p=' + encodeURIComponent(P))
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (j) { if (j) prefill(j); })
          .catch(function () {});
      } catch (e) { /* nada */ }
    }
    function prefill(j) {
      try {
        if (j.ordered) {
          recoverNote.textContent = fill(t.repeat_text, { pedido: j.ordered });
          recoverNote.hidden = false;
          return;
        }
        // si ya empezó a escribir, lo suyo manda
        if (!j.phone || f.name.value.trim() || f.phone.value.trim()) return;
        f.name.value = j.name || '';
        f.phone.value = j.phone;
        // su oferta (por su número o, si el dueño las volvió a guardar, por sus unidades), si sale
        var oi = -1;
        cfg.offers.forEach(function (o, i) { if (oi < 0 && o.id === j.offer) oi = i; });
        if (oi < 0 && j.units) cfg.offers.forEach(function (o, i) { if (oi < 0 && o.units === j.units) oi = i; });
        if (oi >= 0 && !offerNodes[oi].node.hidden) { state.offer = oi; state.wanted = oi; }
        if (size && j.variant) {
          size.value = String(j.variant);
          if (size.selectedIndex < 1 || sizeOff()) size.value = '';
          // Revisión en pantalla (16/12/2026): su talla cuenta como elegida por él; si un lugar sin ella la borra, vuelve sola
          // al cambiar a uno donde sí hay (como cuando la elige a mano)
          else state.sizeWanted = Number(j.variant);
        }
        refreshStock();
        // su lugar, si sigue en la lista (con la 2A, la oferta sigue a su lugar y se lo dice)
        var v = j.city ? 'c:' + j.city : j.state ? 's:' + j.state : '';
        if (v) {
          f.where.value = v;
          if (f.where.value === v) pickWhere(true); // M1a: no lo eligió él ahora
          else f.where.value = '';
        }
        update();
        draft.last = JSON.stringify(draftData()); // lo que ya tiene el servidor: no se vuelve a mandar
        track('recover_open');
      } catch (e) { /* el formulario sigue como siempre */ }
    }

    mount.appendChild(form);
    root = form;
    refreshStock();
    update();
    track('view');
    recover();
  }

  /* ---------- arranque ---------- */
  function start() {
    var mount = document.getElementById('nuviora-pedido');
    if (!mount) {
      mount = el('div', { id: 'nuviora-pedido' });
      script.parentNode.insertBefore(mount, script);
    }
    if (!P || !BASE) return;
    var timer;
    var timeout = new Promise(function (resolve, reject) { timer = setTimeout(function () { reject(new Error('timeout')); }, 4000); });
    var url = BASE + '/tienda/productos/' + encodeURIComponent(P) + '?tasa=' + encodeURIComponent(RATE) + '&precio=' + encodeURIComponent(PAGE_PRICE) + (PREVIEW ? '&prueba=1' : '');
    Promise.race([fetch(url).then(function (r) { if (!r.ok) throw new Error('status ' + r.status); return r.json(); }), timeout])
      .then(function (c) {
        clearTimeout(timer);
        if (!c || !c.enabled || !c.offers || !c.offers.length || !c.cities) return; // apagado: queda Releasit
        // .172: sin stock en ninguna parte no sale nada, ni Releasit (dueño: "no sale agotado ni nada")
        // M1a (G2): las visitas que no vieron el formulario
        if (c.available === false && !PREVIEW) { cfg = c; hideReleasit(); once('carga:agotado'); return; }
        if (!c.cities.length && !c.courier && !PREVIEW) { once('carga:sin_lugar'); return; }
        cfg = c;
        cfgAt = Date.now();
        try {
          render(mount);
          hideReleasit();
        } catch (e) {
          fallback('render');
          return;
        }
        chatStart(); // el chat en las landings: solo con el formulario ya dibujado
      })
      .catch(function () { clearTimeout(timer); fallback('load'); });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
