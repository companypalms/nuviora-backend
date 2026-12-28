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
 * 2C (formulario en 2 pasos): quien llega al paso 2 queda «llegó al pago» en su borrador (solo la forma de pago, nunca la foto
 * ni el teléfono del pago) y el borrador se refresca mientras está ahí (al entrar, al salir hacia el banco, al volver y cada 4
 * minutos), sin ningún reloj para el cliente; el embudo cuenta los paso2:* (una vez por página).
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
 * El formulario en 2 pasos (2B, dueño 21/12/2026, la ficha PLAN-FORMULARIO-DOS-PASOS con las 9 recomendadas): solo quien paga por
 * adelantado con pago móvil (lo eligió, o su lugar va por encomienda) ve dos pantallas en el mismo lugar de la landing: «Tus
 * datos» con «CONTINUAR AL PAGO» y «Realiza tu pago» (lo de su pedido con «Cambiar mis datos», el monto en Bs con «Copiar», la
 * cuenta, los pasos para pagar, la foto y el teléfono desde donde pagó, con «Es mi mismo WhatsApp»). Quien paga al recibir o con
 * una asesora sigue en un solo paso. Antes de mostrarle la cuenta se le pregunta al servidor si su pedido entraría
 * (tienda/revisar: topes, apagado y stock, sin crear nada; no en un reenvío); nunca se vuelve a pedir la configuración entre los
 * pasos. El pedido se crea una sola vez, al final, como siempre, con los mismos eventos de Meta (ninguno nuevo al pasar al pago).
 * Lo del paso 1 queda en este teléfono 2 horas (localStorage, nunca la foto ni el teléfono del pago) y se borra al entrar el
 * pedido; el botón «atrás» del celular vuelve al paso 1. El B3: si el total cambia después de subir la foto, «pagaste Bs X y
 * ahora son Bs Y» y no se envía hasta volver a ese monto o subir otra foto; el botón dice «Enviando…». Un envío con pago móvil
 * sin respuesta queda anotado (una huella de su WhatsApp, nunca el número): si vuelve después de 30 minutos, «Puede que tu pedido
 * ya haya entrado» con el WhatsApp de la regla 83 y no se envía otra vez. Si el servidor no acepta un dato del paso 1, vuelve al
 * paso 1 con ese campo en rojo. Sin sus textos (un servidor de antes), el pago móvil sigue en un solo paso.
 * La unión con la Publicación 1 (21/12/2026): el envío del paso 2 (con la foto y el teléfono del pago) es el mismo send() del
 * Píxel B (sus reintentos, el 409 «ya lo estamos guardando» y el píxel una vez por navegador). «El mismo pedido» es uno solo: el
 * servidor lo reconoce 30 minutos (SAME_ORDER_MINUTES) por teléfono y producto; dentro de esa media hora la página reintenta y
 * vuelve a enviar (y no pregunta en tienda/revisar), y la marca del envío sin respuesta (SENT_KEY) solo se borra cuando el pedido
 * entra o cuando el primer envío recibe un «no» (nunca después de un 409, que dice que el pedido ya llegó); pasada la media
 * hora, en vez de reenviar, «Puede que tu pedido ya haya entrado». Los contadores del M1a (G1 a G5) siguen igual en los dos
 * formularios; los paso2:* son extra.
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
/*
 * La estética (dueño, 22/12/2026: «no tiene ningún tipo de borde ni sombra… los colores y la tipografía no son los mismos que el
 * resto de la landing»; ficha PLAN-FORMULARIO-NUNCA-AGOTADO, Paso A): el formulario (el paso 1, el paso 2 y «gracias») va en una
 * tarjeta con borde y sombra del color de su título, así cada producto la tiene de su color sin tocar lo guardado. Y «Copiar los
 * colores de mi landing» (en el panel): el panel abre la landing en otra ventana con ?nvf_colores=<un número al azar>; esta
 * página mira sus propios colores, su letra y sus esquinas, se los manda a la ventana que la abrió y no hace nada más. Sin una
 * ventana que la haya abierto, esa dirección es una visita como cualquiera.
 */
/*
 * Nunca «Agotado» (dueño, 22/12/2026: «no debería aparecer agotado el producto, pues nunca»; Paso B de la misma ficha): con
 * cfg.never_sold_out, el formulario ofrece siempre lo que sí se puede, con la misma regla del servidor
 * (StorefrontRules::deliveryMode). En una ciudad con delivery: a domicilio si ahí alcanza; si no, y otra ciudad que manda
 * encomiendas alcanza, encomienda pagada antes (el recuadro de MRW o Zoom, con su aviso antes de pagar); y si no, a domicilio solo
 * al recibir, sin decirle nada distinto. En el resto del país, encomienda o nada (lo que no se puede enviar no sale).
 * state.where es siempre el lugar que eligió; dest() y kind(), cómo le llega hoy: cambian con la oferta y la talla. La forma de
 * pago de cada una se recuerda (follow): si vuelve a domicilio, vuelve la que tenía. Al pasar al pago, la entrega que aceptó se
 * queda (state.held) aunque al volver del banco el stock sea otro. Si el servidor dice que no (422), trae lo que hay ahora (now):
 * se vuelve a hacer la cuenta, ve la opción que sigue y toca otra vez el botón. Lo que quiso y no había en su ciudad se cuenta en
 * silencio. Apagado, «En testeo» o con un servidor de antes, nada de esto corre.
 */
/*
 * La marca (dueño, 22/12/2026: «se ve muy informal… debe parecer algo de una marca profesional»; «que tenga la opción de copiar
 * todos los datos»; «el cliente debe saber qué va a pasar después de subir el comprobante»; ficha
 * FICHA-FORMULARIO-MARCA-PROFESIONAL). En los dos estilos: en «Realiza tu pago», la cuenta (producto, Delivery Express y venta extra,
 * con los números de totals(): siempre suma el total), «Copiar todos los datos» y «Qué pasa después», que sigue en «gracias» con el
 * primer paso ya hecho. El estilo «Profesional» (cfg.style = pro, por producto): los mismos campos, pasos, eventos y envíos; cambia
 * cómo se ve (el bloque de proCss, que va antes del estilo propio y pesa lo mismo que el de siempre: el del dueño sigue mandando) y
 * los textos (proTexts). El de siempre se ve igual que antes en el paso 1.
 */
(function () {
  'use strict';
  if (window.__nuvioraForm) return;
  window.__nuvioraForm = true;

  /* ---------- los colores: cuentas ---------- */
  // "#ABC", "#AABBCC", "rgb(…)", "rgba(…)" o "color(srgb …)" → [rojo, verde, azul, cuánto tapa (0 a 1)]; lo demás, null
  function parseColor(v) {
    v = String(v || '').trim();
    var h = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(v);
    if (h) {
      h = h[1].length === 3 ? h[1].replace(/./g, '$&$&') : h[1];
      return [parseInt(h.slice(0, 2), 16), parseInt(h.slice(2, 4), 16), parseInt(h.slice(4, 6), 16), 1];
    }
    var m = /^(rgba?|color)\((?:srgb\s+)?([^()]+)\)$/i.exec(v);
    if (!m) return null;
    var n = m[2].split(/[\s,\/]+/).filter(Boolean).map(function (x) { return x.slice(-1) === '%' ? parseFloat(x) / 100 : parseFloat(x); });
    if (n.length < 3 || n.some(function (x) { return !isFinite(x); })) return null;
    var k = m[1].toLowerCase() === 'color' ? 255 : 1;
    return [n[0] * k, n[1] * k, n[2] * k, n.length > 3 ? Math.max(0, Math.min(1, n[3])) : 1];
  }
  function toHex(c) {
    return '#' + c.slice(0, 3).map(function (x) { return ('0' + Math.max(0, Math.min(255, Math.round(x))).toString(16)).slice(-2); }).join('').toUpperCase();
  }
  // a con un poco de b (k de 0 a 1), en #RRGGBB
  function mix(a, b, k) {
    var x = parseColor(a), y = parseColor(b);
    return toHex([0, 1, 2].map(function (i) { return x[i] + (y[i] - x[i]) * k; }));
  }
  function lum(v) {
    var c = parseColor(v) || [0, 0, 0];
    var f = [0, 1, 2].map(function (i) { var x = c[i] / 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); });
    return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2];
  }
  // Cuánto se distingue un color de otro (WCAG, de 1 a 21; 4,5 = se lee bien)
  function contrast(a, b) {
    var x = lum(a), y = lum(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  }

  /* ---------- «Copiar los colores de mi landing» ---------- */
  // Lo que no es de la landing: nuestro formulario, Releasit, la barra de Shopify, los botones de pago, los chats y los avisos
  var NOT_LANDING = '#nuviora-pedido,[id^="_rsi"],[class*="_rsi"],[id*="releasit" i],[class*="releasit" i],[id*="rsi-cod"],[class*="rsi-cod"],'
    + '#PBarNextFrameWrapper,#preview-bar-iframe,[id*="preview-bar" i],.shopify-payment-button,shopify-accelerated-checkout,#shopify-chat,'
    + '[id*="chat-widget" i],[class*="chat-widget" i],[id*="chat-button" i],[class*="chat-button" i],[id*="whatsapp" i],[class*="whatsapp" i],[id*="tidio" i],[id*="cookie" i],[class*="cookie" i],'
    + '#shopify-pc__banner,svg,iframe,script,style,noscript,template';
  // Letras de Google con los gruesos que pide el formulario (400, 600, 700 y 800). Otra: se deja vacía y usa la de la página
  var GOOGLE_FONTS = ['Albert Sans', 'Archivo', 'Assistant', 'Baloo 2', 'Barlow', 'Be Vietnam Pro', 'Bricolage Grotesque', 'Catamaran', 'DM Sans', 'Dosis',
    'EB Garamond', 'Encode Sans', 'Epilogue', 'Exo 2', 'Figtree', 'Fira Sans', 'Geist', 'Heebo', 'Inter', 'Inter Tight', 'Jost', 'Kanit', 'Karla', 'Lexend',
    'Manrope', 'Maven Pro', 'Merriweather Sans', 'Montserrat', 'Mulish', 'Noto Sans', 'Nunito', 'Nunito Sans', 'Onest', 'Open Sans', 'Outfit', 'Overpass',
    'Playfair Display', 'Plus Jakarta Sans', 'Poppins', 'Prompt', 'Public Sans', 'Raleway', 'Red Hat Display', 'Roboto', 'Rubik', 'Saira', 'Sarabun', 'Sora',
    'Source Sans 3', 'Urbanist', 'Work Sans'];
  function landingFont(family) {
    var f = String(family || '').split(',')[0].replace(/["']/g, '').trim().toLowerCase();
    return GOOGLE_FONTS.filter(function (x) { return x.toLowerCase() === f; })[0] || null;
  }
  // Un color de marca: ni blanco, ni negro, ni gris (tampoco los casi)
  function vivid(hex) {
    var c = parseColor(hex);
    var max = Math.max(c[0], c[1], c[2]), d = max - Math.min(c[0], c[1], c[2]);
    return d >= 150 || ((d >= 70 || (d >= 40 && d / max >= 0.5)) && lum(hex) <= 0.82);
  }
  // Un color apagado (azul marino, marrón, verde oscuro, oro rosa, pastel): se parece a un gris azulado de texto, así que solo
  // cuenta como de marca donde va la marca: títulos, precios, botones y etiquetas
  function soft(hex) {
    var c = parseColor(hex);
    var max = Math.max(c[0], c[1], c[2]), d = max - Math.min(c[0], c[1], c[2]);
    return d >= 30 && d / max >= 0.18 && lum(hex) <= 0.82;
  }
  // Los verdes de WhatsApp: un botón para escribir no es el color de la marca (los que dicen que son de WhatsApp ya los salta
  // look()). Casi exactos: un verde común de «Pedir ahora» (#22C55E) no es de estos
  function whatsappGreen(hex) {
    var a = parseColor(hex);
    return ['#25D366', '#128C7E', '#075E54'].some(function (x) {
      var b = parseColor(x);
      return Math.abs(a[0] - b[0]) + Math.abs(a[1] - b[1]) + Math.abs(a[2] - b[2]) <= 12;
    });
  }
  // samples: lo que se ve en la página, [{ kind: 'text' | 'fill', color, chars, size, weight, area, strong, place }]. El color principal:
  // el de marca que más se repite, contando más los títulos, los precios, los botones y las etiquetas. null = la página no tiene.
  // place: 'title', 'button' u 'other' (un precio, una etiqueta); sin él, lo que resalta es un título (letra) o un botón (fondo)
  function mainColor(samples) {
    var groups = [], strong = 0, titles = 0, buttons = 0;
    samples.forEach(function (s) {
      var c = parseColor(s.color);
      if (!c || c[3] < 0.5) return;
      var hex = toHex(c);
      var w = s.kind === 'fill' ? Math.sqrt(Math.min(s.area || 0, 90000)) * (s.strong ? 3 : 1)
        : Math.min(s.chars || 0, 80) * Math.pow((s.size || 16) / 16, 2) * (s.weight >= 600 ? 1.5 : 1) * (s.strong ? 1.5 : 1);
      var place = s.place || (s.strong ? (s.kind === 'fill' ? 'button' : 'title') : 'other');
      if (place === 'title' && lum(hex) <= 0.82) titles += w;
      if (place === 'button' && s.kind === 'fill' && lum(hex) <= 0.82) buttons += w;
      if (s.strong && lum(hex) <= 0.82) strong += w; // también los negros y los grises; lo casi blanco no
      if (!vivid(hex) && !(s.strong && soft(hex))) return;
      var g = groups.filter(function (x) { return x.hex === hex; })[0];
      if (!g) groups.push(g = { hex: hex, vivid: vivid(hex), own: 0, total: 0, title: 0, button: 0, main: 0, at: { title: 0, button: 0 } });
      g.own += w;
      if (place !== 'other') g.at[place] += w;
    });
    // los casi iguales (el mismo azul un poco más claro) suman juntos; queda el que más se ve de ellos
    groups.forEach(function (g) {
      var a = parseColor(g.hex);
      groups.forEach(function (x) {
        var b = parseColor(x.hex);
        if (Math.abs(a[0] - b[0]) + Math.abs(a[1] - b[1]) + Math.abs(a[2] - b[2]) <= 30) {
          g.total += x.own;
          g.title += x.at.title;
          g.button += x.at.button;
        }
      });
      g.main = g.title + g.button;
    });
    // un precio rojo suelto no es la marca: tiene que pesar algo al lado de los títulos y los botones. Un verde de WhatsApp solo
    // cuenta si está en los títulos y en los botones, o si es el de la mayoría de los títulos o de los botones
    groups = groups.filter(function (g) {
      return g.total >= 15 && g.total >= strong * 0.05 && (!whatsappGreen(g.hex) || (g.title > 0 && (g.button > 0 || g.title >= titles * 0.5))
        || (g.button > 0 && g.button >= buttons * 0.5));
    }).sort(function (a, b) { return b.total - a.total || b.own - a.own; });
    if (!groups.length) return null;
    // Deciden los títulos y los botones; los precios, las etiquetas y las cajas, solo si ningún color está ahí
    var placed = groups.filter(function (g) { return g.main >= 15 && g.main >= (titles + buttons) * 0.05; })
      .sort(function (a, b) { return b.main - a.main || b.total - a.total || b.own - a.own; });
    if (!placed.length) return groups[0].hex;
    var live = placed.filter(function (g) { return g.vivid; })[0], calm = placed.filter(function (g) { return !g.vivid; })[0];
    if (!live || !calm) return placed[0].hex;
    // Entre uno vivo y uno apagado gana el vivo si es el de la mayoría de los botones (títulos gris pizarra, botones naranja) o si
    // pesa al menos la mitad que el apagado
    return ((live.button > calm.button && live.button >= buttons * 0.5) || live.main >= calm.main * 0.5 ? live : calm).hex;
  }
  // El color, más oscuro o más claro solo lo necesario para leerse sobre todos esos fondos
  function readable(hex, backs, min) {
    var to = lum(backs[0]) > 0.18 ? '#000000' : '#FFFFFF';
    for (var k = 0; k <= 1; k += 0.05) {
      var c = mix(hex, to, k);
      if (backs.every(function (b) { return contrast(c, b) >= min; })) return c;
    }
    return to;
  }
  // Los 16 colores del formulario (StorefrontRules::COLORS) a partir del principal, del fondo y de la letra de la página
  function palette(main, back, ink) {
    var dark = lum(back) < 0.18;
    var bg = dark ? back : '#FFFFFF';
    var tint = function (k) { return mix(bg, main, dark ? k * 1.6 : k); };
    var backs = [bg, tint(0.05), tint(0.08), tint(0.1)];
    var base = dark ? '#F5F5F5' : '#222222';
    var text = readable(ink && contrast(ink, bg) >= 7 ? toHex(parseColor(ink)) : base, backs, 7);
    var title = readable(main, backs, 4.5);
    // el borde se tiene que ver tanto como el de siempre (#D9D9D9 sobre blanco): con un color muy claro, sale del título
    var border = tint(0.15);
    for (var k = 0.1; k <= 1 && contrast(border, bg) < 1.4; k += 0.02) border = mix(bg, title, k);
    var button = dark ? readable(main, [bg], 3) : main;
    var on = contrast('#FFFFFF', button) >= 4.5 ? '#FFFFFF' : contrast('#111111', button) >= 4.5 ? '#111111' : '#000000';
    return { title: title, button: button, button_text: on, background: bg, text: text, label: readable(mix(text, main, 0.3), backs, 4.5), border: border,
      field_icon_bg: tint(0.1), offer_selected: title, offer_selected_bg: tint(0.08), badge: button, badge_text: on, summary_bg: tint(0.05),
      express_bg: tint(0.08), express_border: title, error: readable(dark ? '#FF6B61' : '#D93025', backs, 4.5) };
  }
  // El fondo de la tarjeta: el de donde va el formulario, salvo que sea una franja del color de la marca (casi igual al principal,
  // o un color en una página clara): ahí va blanca, para que los campos, las cajas y el botón se distingan
  function cardBack(back, page, main) {
    var a = parseColor(back), b = parseColor(main);
    var near = Math.abs(a[0] - b[0]) + Math.abs(a[1] - b[1]) + Math.abs(a[2] - b[2]) <= 60;
    return near || (vivid(back) && lum(page || '#FFFFFF') >= 0.18) ? '#FFFFFF' : back;
  }
  // Todo junto: lo que se vio en la página → lo que recibe el panel
  function landingDesign(seen) {
    var main = mainColor(seen.samples);
    if (!main) return { ok: false };
    return { ok: true, colors: palette(main, cardBack(seen.back, seen.page, main), seen.ink), font: landingFont(seen.font), radius: seen.radius };
  }
  // Lo que más pesa de una lista [[valor, peso]]; null si está vacía
  function heaviest(list) {
    var sum = {}, best = null;
    list.forEach(function (x) { sum[x[0]] = (sum[x[0]] || 0) + x[1]; if (best === null || sum[x[0]] > sum[best]) best = String(x[0]); });
    return best;
  }
  // Un botón para escribir por WhatsApp (por su enlace o por lo que dice), o algo de adentro: su verde no es de la marca
  function isChat(e) {
    var link = e.closest('a[href]');
    if (link && /(^|\/\/|\.)(wa\.me|wa\.link|whatsapp\.com)\/|^whatsapp:/i.test(link.getAttribute('href'))) return true;
    var b = e.closest('a,button,[role="button"],[class*="btn" i],[class*="button" i]');
    var said = b ? String(b.textContent || '').trim() : '';
    return said.length <= 60 && /whats\s?app|escr[ií]benos/i.test(said);
  }
  // Mira la página ya cargada: solo colores, letra y esquinas; nunca lo que dice ni nada de quien la abre
  function look() {
    var samples = [], inks = [], radii = [], panels = [];
    // el fondo de donde va el formulario: el primero de afuera que tape
    var mount = document.getElementById('nuviora-pedido');
    var back = '#FFFFFF';
    for (var n = mount ? mount.parentElement : document.body; n; n = n.parentElement) {
      var b = parseColor(getComputedStyle(n).backgroundColor);
      if (b && b[3] >= 0.9) { back = toHex(b); break; }
    }
    // el de la página entera (sin color = blanco)
    var page = [document.body, document.documentElement].map(function (x) { return parseColor(getComputedStyle(x).backgroundColor); })
      .filter(function (x) { return x && x[3] >= 0.9; })[0];
    var all = document.body.querySelectorAll('*');
    for (var i = 0; i < all.length && i < 6000; i++) {
      var e = all[i];
      if (e.closest(NOT_LANDING) || isChat(e)) continue;
      var r = e.getBoundingClientRect();
      if (r.width < 4 || r.height < 4) continue;
      var c = getComputedStyle(e);
      if (c.visibility === 'hidden' || Number(c.opacity) < 0.3) continue;
      var said = '';
      for (var k = e.firstChild; k; k = k.nextSibling) if (k.nodeType === 3) said += k.nodeValue;
      var chars = (said.match(/[A-Za-z0-9\u00C0-\u024F]/g) || []).length; // las estrellas de las reseñas no cuentan
      // un botón con algo escrito: las flechas, los puntos y los íconos sueltos no dicen de qué color son los de pedir
      var button = (/^(button|input)$/i.test(e.tagName) || /(^|[\s_-])(btn|button)/i.test(String(e.className))) && /[A-Za-z\u00C0-\u024F]/.test(e.textContent || e.value || '');
      var size = parseFloat(c.fontSize) || 16, weight = parseInt(c.fontWeight, 10) || 400, area = r.width * r.height;
      // un precio o un descuento («$28», «-50% OFF»: con números y sin palabras) no es un título, aunque sea grande
      var price = /price|precio/i.test(String(e.className)) || (/\d/.test(said) && !/[A-Za-z\u00C0-\u024F]{4}/.test(said));
      var place = button ? 'button' : !price && (/^h[1-6]$/i.test(e.tagName) || (chars > 0 && size >= 22)) ? 'title' : 'other';
      if (chars && c.textDecorationLine !== 'line-through') {
        samples.push({ kind: 'text', color: c.color, chars: chars, size: size, weight: weight, place: place,
          strong: place !== 'other' || /^(h[1-6]|strong|b)$/i.test(e.tagName) || /price|precio/i.test(String(e.className)) });
        var ink = parseColor(c.color);
        if (ink && ink[3] === 1 && size >= 13 && size <= 20 && !vivid(toHex(ink))) inks.push([toHex(ink), Math.min(chars, 200)]);
      }
      // el fondo, también el primero de un degradado. Resaltan los botones y las etiquetas chicas; una caja con texto, no
      var fill = parseColor(c.backgroundColor);
      if (!fill || fill[3] < 0.5) fill = parseColor((/gradient/.test(c.backgroundImage) && /rgba?\([^)]*\)/.exec(c.backgroundImage) || [])[0]);
      var solid = !!fill && fill[3] >= 0.5;
      if (solid) samples.push({ kind: 'fill', color: toHex(fill), area: area, place: place, strong: button || (chars > 0 && area < 6000) });
      // las esquinas y el fondo de las cajas (no de las píldoras ni de los círculos)
      var round = Math.round(parseFloat(c.borderTopLeftRadius) || 0);
      if (round >= 4 && round <= 30 && round < Math.min(r.width, r.height) / 2 - 1 && area > 6000 && (solid || parseFloat(c.borderTopWidth) > 0)) {
        radii.push([round, 1]);
        if (solid && fill[3] >= 0.9) panels.push([toHex(fill), Math.sqrt(area)]);
      }
    }
    // página oscura entera: el fondo de sus cajas, si también son oscuras. En una clara, el bloque puede estar en una franja del color
    // de la marca: esa la resuelve cardBack
    if (lum(back) < 0.18 && page && lum(toHex(page)) < 0.18) {
      var panel = heaviest(panels.filter(function (x) { return lum(x[0]) < 0.18 && !vivid(x[0]); }));
      if (panel) back = panel;
    }
    var most = heaviest(radii);
    // la letra, la de donde va el formulario (la que heredaría): la del body puede ser la del tema y no la de la landing
    return { samples: samples, back: back, page: page ? toHex(page) : '#FFFFFF', ink: heaviest(inks),
      font: getComputedStyle((mount && mount.parentElement) || document.body).fontFamily, radius: most === null ? null : Number(most) };
  }
  // ¿La abrió el panel para leer sus colores? Entonces los manda y no hace nada más (ni formulario, ni eventos, ni contadores;
  // Releasit queda como está). El número tiene que venir y tiene que haber una ventana que la abrió
  function readColors() {
    var m = /[?&]nvf_colores=([A-Za-z0-9]{16,64})(?:&|$)/.exec(location.search);
    var opener = null;
    try { opener = window.opener; } catch (e) { /* nada */ }
    if (!m || !opener || opener === window) return false;
    var sent = false;
    var go = function () {
      if (sent) return;
      sent = true;
      var out;
      try { out = landingDesign(look()); } catch (e) { out = { ok: false }; }
      out.nvf_colores = m[1];
      out.page = location.origin + location.pathname;
      var told = false;
      // «*»: el panel puede estar en otra dirección, y lo que va es solo lo que cualquiera ve en esta página
      try { opener.postMessage(out, '*'); told = true; } catch (e) { /* se dice abajo */ }
      try {
        document.body.appendChild(el('div', { role: 'status', style: 'position:fixed;left:12px;right:12px;bottom:12px;z-index:2147483647;max-width:420px;margin:0 auto;'
          + 'padding:14px 16px;border-radius:10px;background:#1C2230;color:#fff;font:600 15px/1.4 system-ui,sans-serif;text-align:center',
          text: out.ok && told ? 'Listo: ya puedes volver al panel.' : 'No pudimos leer los colores de esta página. Vuelve al panel.' }));
      } catch (e) { /* nada */ }
    };
    // con la página ya cargada o, si una foto o un video no termina, a los 10 segundos
    if (document.readyState === 'complete') setTimeout(go, 300);
    else window.addEventListener('load', function () { setTimeout(go, 300); });
    setTimeout(go, 10000);
    return true;
  }
  if (readColors()) return;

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
  // El formulario en 2 pasos (2B): la vista previa del panel abre directo en «Realiza tu pago», con datos de muestra
  var PREVIEW_PAY = PREVIEW && script.getAttribute('data-paso') === '2';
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
  // El formulario en 2 pasos (2B): borrar lo guardado en este navegador, y si se puede guardar (el aviso «tus datos quedan
  // guardados en este teléfono» solo sale si es verdad)
  function unstore(key) {
    try { localStorage.removeItem(key); } catch (e) { /* nada */ }
  }
  function canStore() {
    try {
      localStorage.setItem('nvf_t', '1');
      localStorage.removeItem('nvf_t');
      return true;
    } catch (e) { return false; }
  }
  // Los últimos 10 dígitos de un celular, para comparar sin guardar el número tal cual (una marca corta del número: no lo
  // esconde de verdad, con pocos números posibles se puede recuperar; solo evita dejarlo escrito)
  function phoneMark(v) {
    var d = String(v || '').replace(/\D+/g, '').replace(/^(00)?58/, '').replace(/^0+/, '').slice(-10);
    var h = 5381;
    for (var i = 0; i < d.length; i++) h = ((h * 33) ^ d.charCodeAt(i)) >>> 0;
    return d.length === 10 ? 'h' + h.toString(36) : '';
  }
  function idOk(v) {
    return /^[VE]?\d{6,9}$/i.test(String(v || '').replace(/[\s.\-]+/g, ''));
  }
  var STATES = ['Amazonas', 'Anzoátegui', 'Apure', 'Aragua', 'Barinas', 'Bolívar', 'Carabobo', 'Cojedes', 'Delta Amacuro', 'Distrito Capital',
    'Falcón', 'Guárico', 'La Guaira', 'Lara', 'Mérida', 'Miranda', 'Monagas', 'Nueva Esparta', 'Portuguesa', 'Sucre', 'Táchira', 'Trujillo',
    'Yaracuy', 'Zulia'];
  // said(true): copió; said(false): el navegador no dejó; said(null): ya pasó el «Copiado». El botón con dibujo cambia solo su letra
  // (button._face)
  function copy(text, button, labels, said) {
    var face = button._face || button;
    // 2B (revisión): el lector de pantalla también oye «Copiado» (el botón tiene su propio nombre, que se cambia un momento)
    if (button._name === undefined) button._name = button.getAttribute('aria-label');
    function ok() {
      face.textContent = labels[1];
      if (button._name) button.setAttribute('aria-label', labels[1]);
      if (said) said(true);
      clearTimeout(button._back);
      button._back = setTimeout(function () {
        face.textContent = labels[0];
        if (button._name) button.setAttribute('aria-label', button._name);
        if (said) said(null);
      }, 1500);
    }
    // La forma vieja: también para el navegador de Instagram o Facebook, que a veces no deja la nueva
    function old() {
      var a = null, done = false;
      try {
        a = el('textarea', { text: text, readonly: true, style: 'position:fixed;top:0;left:0;opacity:0;font-size:16px' });
        document.body.appendChild(a);
        a.select();
        if (a.setSelectionRange) a.setSelectionRange(0, text.length);
        done = document.execCommand('copy') !== false;
      } catch (e) { done = false; }
      try { if (a && a.parentNode) a.parentNode.removeChild(a); button.focus({ preventScroll: true }); } catch (e) { /* nada */ }
      if (done) ok(); else if (said) said(false, button);
    }
    try {
      if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text).then(ok, old);
    } catch (e) { /* abajo, la forma vieja */ }
    old();
  }
  /* La foto del comprobante, achicada (JPEG de hasta 1600 px): así sube rápido con datos móviles. 2B: si así todavía pesa más
     de lo que acepta el servidor (una captura muy larga), se prueba una vez más chica antes de decir que no sirve. */
  function compress(file, cb) {
    try {
      var url = URL.createObjectURL(file);
      var img = new Image();
      var draw = function (side, quality) {
        var k = Math.min(1, side / Math.max(img.naturalWidth, img.naturalHeight));
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(img.naturalWidth * k));
        c.height = Math.max(1, Math.round(img.naturalHeight * k));
        var g = c.getContext('2d');
        g.fillStyle = '#fff';
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(img, 0, 0, c.width, c.height);
        return c.toDataURL('image/jpeg', quality);
      };
      // 2B (revisión): si el teléfono nunca termina de abrir la foto (una muy grande con poca memoria), a los 15 segundos se dice
      // que no sirve, en vez de quedarse «cargando» para siempre
      var guard = setTimeout(function () { img.onload = img.onerror = null; URL.revokeObjectURL(url); cb(null); }, 15000);
      img.onload = function () {
        clearTimeout(guard);
        var data = null;
        try {
          data = draw(1600, 0.82);
          if (data.length >= 4000000) data = draw(1200, 0.7);
        } catch (e) { data = null; }
        URL.revokeObjectURL(url);
        cb(data && data.indexOf('data:image/jpeg') === 0 && data.length < 4000000 ? data : null);
      };
      img.onerror = function () { clearTimeout(guard); URL.revokeObjectURL(url); cb(null); };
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
  // 2B (revisión): lo guardado del formulario en 2 pasos vence solo, también el de otros productos que el cliente no volvió a
  // abrir: sus datos del paso 1 a las 2 horas y la marca del envío sin respuesta al día
  try {
    for (var si = localStorage.length - 1; si >= 0; si--) {
      var sk = localStorage.key(si);
      if (!/^nvf_(p1|envio)_/.test(sk || '')) continue;
      var so = store(sk);
      var slim = sk.indexOf('nvf_p1_') === 0 ? 2 * 3600 * 1000 : 864e5;
      if (!so || typeof so.at !== 'number' || Date.now() - so.at > slim || so.at - Date.now() > 60000) unstore(sk);
    }
  } catch (e) { /* nada */ }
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
  // (unión, revisión de los contadores) Los G4 de la cuenta y la foto ya contados en esta página se guardan con lo del paso 1
  // (2B, nvf_p1_) y, si vuelve del banco con la página recargada, no se cuentan otra vez: un formulario de un paso no tiene
  // recargas, y así pago:vio_datos, pago:foto_ok y pago:sin_cuenta miden lo mismo en los dos (como lugar:* y pago:ahora)
  var G4_KEPT = /^pago:(vio_datos:(domicilio|encomienda)|foto_ok|foto_mala|foto_no|sin_cuenta)$/;
  function g4Seen() { return Object.keys(counted).filter(function (k) { return G4_KEPT.test(k); }); }
  function g4Restore(list) {
    try {
      if (Object.prototype.toString.call(list) === '[object Array]') list.forEach(function (k) { if (typeof k === 'string' && G4_KEPT.test(k)) counted[k] = true; });
    } catch (e) { /* nada */ }
  }

  /* ---------- lo agotado: quien lo toca se cuenta (sin datos personales) ---------- */
  // Prendido por el servidor (un servidor de antes no lo manda: apagado)
  function sold() { return !!(cfg && cfg.show_sold_out && !cfg.never_sold_out); }
  // Nunca «Agotado» (dueño, 22/12/2026)
  function never() { return !!(cfg && cfg.never_sold_out); }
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
  // Tocó algo agotado (o, con nunca «Agotado», eligió algo que no hay en su ciudad): se cuenta una vez por día (la vista previa no
  // cuenta nada)
  function want(vid, city) {
    if (PREVIEW || !(sold() || never())) return;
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
  // La cuenta, «Copiar todos los datos» y «Qué pasa después», en los dos estilos (solo el paso 2 y «gracias»)
  var PLAIN_CSS =
    '#nuviora-pedido .nvf-acct{margin:10px 0 8px;padding-top:8px;border-top:1px solid var(--nvf-border)}' +
    '#nuviora-pedido .nvf-acct div{display:flex;justify-content:space-between;gap:12px;padding:3px 0}' +
    '#nuviora-pedido .nvf-acct div span{min-width:0;overflow-wrap:anywhere}' +
    '#nuviora-pedido .nvf-acct div b{font-weight:600;white-space:nowrap}' +
    '#nuviora-pedido .nvf-acct .nvf-acct-total{border-top:1px solid var(--nvf-border);margin-top:6px;padding-top:8px;font-weight:700;font-size:16px}' +
    '#nuviora-pedido .nvf-acct .nvf-acct-total b{font-weight:800}' +
    '#nuviora-pedido .nvf-copy-all{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;min-height:48px;margin-bottom:12px;padding:10px 6px;border:1.5px solid var(--nvf-link);' +
    'border-radius:var(--nvf-radius);background:var(--nvf-bg);color:var(--nvf-link);font-size:15px;font-weight:700;cursor:pointer}' +
    '#nuviora-pedido .nvf-copy-all svg{display:block;width:18px;height:18px;flex:none}' +
    '#nuviora-pedido .nvf-copy-all:focus-visible{outline:3px solid var(--nvf-text);outline-offset:2px}' +
    '#nuviora-pedido .nvf-why{margin:-6px 0 18px;padding:12px 14px;border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);background:var(--nvf-sum);color:var(--nvf-text);font-size:14px;line-height:1.45}' +
    '#nuviora-pedido .nvf-why-title{font-weight:700;margin:0 0 8px}' +
    '#nuviora-pedido .nvf-why ul{list-style:none;margin:0;padding:0}' +
    '#nuviora-pedido .nvf-why li{display:flex;gap:8px;margin:0;padding:3px 0}' +
    '#nuviora-pedido .nvf-why li>span:first-child{flex:none;color:var(--nvf-link)}' +
    '#nuviora-pedido .nvf-why svg{display:block;width:18px;height:18px;margin-top:1px}' +
    '#nuviora-pedido .nvf-why b{font-weight:700}' +
    '#nuviora-pedido .nvf-next{margin:16px 0}' +
    '#nuviora-pedido .nvf-next-title{font-weight:800;font-size:16px;color:var(--nvf-title);margin:0 0 12px}' +
    '#nuviora-pedido .nvf-next-list{list-style:none;margin:0;padding:0;text-align:left;font-size:14px;line-height:1.45}' +
    '#nuviora-pedido .nvf-next-list li{position:relative;margin:0;padding:0 0 14px 26px}' +
    '#nuviora-pedido .nvf-next-list li:last-child{padding-bottom:0}' +
    '#nuviora-pedido .nvf-next-list li::before{content:"";position:absolute;left:4px;top:4px;box-sizing:border-box;width:13px;height:13px;border-radius:50%;border:2px solid var(--nvf-link);background:var(--nvf-bg)}' +
    '#nuviora-pedido .nvf-next-list li:not(:last-child)::after{content:"";position:absolute;left:10px;top:18px;bottom:-3px;width:1px;background:var(--nvf-border)}' +
    '#nuviora-pedido .nvf-next-list li.is-done::before{background:var(--nvf-link)}' +
    '#nuviora-pedido .nvf-next-list b{display:block;font-weight:700}' +
    '#nuviora-pedido .nvf-done .nvf-next-list{max-width:320px;margin:18px auto 4px}';
  // El estilo «Profesional». Cada regla cuelga de .is-pro con :where(), que no suma peso: gana a la de siempre por ir después y el
  // estilo propio del dueño, que va al final, sigue ganando. En un teléfono viejo sin :where(), con .is-pro a secas (se ve igual)
  function proAt() {
    try {
      if (typeof CSS !== 'undefined' && CSS.supports && !CSS.supports('selector(:where(a))')) return '.is-pro';
    } catch (e) { /* uno nuevo */ }
    return ':where(.is-pro)';
  }
  // Las esquinas: 8 px como mucho en campos y botones y 12 en la tarjeta (una y media vez); las del dueño, si son menores
  function proRadius(radius) {
    var r = Math.min(8, Math.max(0, typeof radius === 'number' ? radius : 10));
    return { field: r, card: Math.min(12, Math.round(r * 1.5)) };
  }
  function proCss(c) {
    var v = c.colors, r = proRadius(c.radius);
    // el borde de los campos se ve un poco más que las líneas
    var line = parseColor(v.border) && parseColor(v.text) ? mix(v.border, v.text, 0.2) : v.border;
    // la etiqueta de la oferta: su color, más oscuro (o más claro) solo si con el suyo no se lee
    var badge = parseColor(v.badge) && parseColor(v.badge_text) ? readable(v.badge, [v.badge_text], 4.5) : v.badge;
    return ('@.is-pro{--nvf-radius:' + r.field + 'px;--nvf-card:' + r.card + 'px;--nvf-line:' + line + ';--nvf-badge:' + badge + ';padding:20px 18px 22px;border:1px solid var(--nvf-border);border-radius:var(--nvf-card);' +
      'box-shadow:0 1px 2px rgba(20,38,61,.05);line-height:1.5;font-size:15px;font-weight:400;text-align:left;max-width:480px;overflow:hidden}' +
      // el avance: dos barras
      '& .nvf-bar{display:flex;gap:8px;list-style:none;margin:0 0 16px;padding:0;font-size:13px;line-height:1.5;color:var(--nvf-label)}' +
      '& .nvf-bar li{flex:1;margin:0;padding:8px 0 0;border-top:3px solid var(--nvf-border)}' +
      '& .nvf-bar li.is-on{border-color:var(--nvf-link);color:var(--nvf-text);font-weight:600}' +
      '& .nvf-bar li.is-done{border-color:var(--nvf-link)}' +
      '& .nvf-title,& .nvf-p2-title{color:var(--nvf-text);font-weight:600;font-size:20px;line-height:1.3;text-align:left;text-transform:none;margin:0}' +
      '& .nvf-headline{color:var(--nvf-label);font-size:13.5px;margin-top:2px}' +
      '& .nvf-sep{height:0;margin:20px -18px;border-top:1px solid var(--nvf-border)}' +
      '& .nvf-strip{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center;margin:20px -18px;padding:14px 18px;background:var(--nvf-sum);border:solid var(--nvf-border);border-width:1px 0}' +
      '& .nvf-strip img{width:52px;height:52px;object-fit:cover;border-radius:var(--nvf-radius);border:1px solid var(--nvf-border);flex:none}' +
      // con letra grande, el precio baja a otra línea antes de partir una palabra (un teléfono viejo sin min-content, como antes)
      '& .nvf-strip div{flex:1;flex:1 1 min-content;min-width:0;overflow-wrap:break-word}' +
      '& .nvf-strip b{display:block;font-weight:600;font-size:14.5px;line-height:1.35}' +
      '& .nvf-strip small{display:block;font-size:13.5px;color:var(--nvf-label)}' +
      '& .nvf-strip strong{margin-left:auto;font-weight:600;white-space:nowrap}' +
      // los títulos de cada bloque
      '& .nvf-step{display:none}' +
      '& .nvf-step.is-kept,& .nvf-h{display:block;color:var(--nvf-text);font-weight:600;font-size:16px;line-height:1.5;margin:0 0 12px}' +
      '& .nvf-step-n{display:none}' +
      // los campos: el nombre siempre arriba, sin dibujos
      '& .nvf-row,& .nvf-pm .nvf-row{display:block;margin:0 0 14px}' +
      '& .nvf-row>label:first-child,& .nvf-sub{display:block;color:var(--nvf-text);font-weight:500;font-size:14px;line-height:1.5;margin:0 0 6px}' +
      '& .nvf-sub.nvf-h{font-weight:600;font-size:16px;margin-bottom:12px}' +
      '& .nvf-req,& .nvf-ico{display:none}' +
      '& .nvf-box{border-color:var(--nvf-line);border-radius:var(--nvf-radius)}' +
      '& .nvf-box input,& .nvf-box select{height:48px;padding:0 14px;font-size:16px;font-weight:400;line-height:1.3}' +
      '& .nvf-box select{padding-right:38px;text-overflow:ellipsis}' +
      '& .nvf-box input::placeholder{color:var(--nvf-label);opacity:.85}' +
      '& .nvf-box:focus-within{border-color:var(--nvf-link);box-shadow:0 0 0 1px var(--nvf-link)}' +
      '& .nvf-box.is-bad{border-color:var(--nvf-err)}' +
      '& .nvf-box.is-bad:focus-within{box-shadow:0 0 0 1px var(--nvf-err)}' +
      '& .nvf-err,& .nvf-pm .nvf-row .nvf-err{margin-top:6px}' +
      '& .nvf-wait{padding:14px;font-size:13.5px;line-height:1.5}' +
      '& .nvf-wait b{font-weight:600}' +
      '& .nvf-tip{font-size:13.5px;margin-top:6px}' +
      '& .nvf-try{font-size:14px}' +
      '& .nvf-notice{border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);background:var(--nvf-sum);padding:12px 14px;font-size:14px;line-height:1.5}' +
      '& .nvf-branch>.nvf-notice-ok{border:0;padding:0;background:none;color:var(--nvf-label);font-size:13.5px}' +
      '& .nvf-hint{margin:-6px 0 12px;font-size:13.5px}' +
      '& .nvf-office-addr{text-transform:none;font-size:13.5px;margin:-4px 0 12px}' +
      '& .nvf-link{text-decoration:none;font-weight:600;font-size:14px;min-height:44px;margin:0}' +
      '& .nvf-link:hover,& .nvf-link:focus-visible{text-decoration:underline}' +
      // las ofertas, cómo paga y la empresa: opciones pegadas, con una sola línea entre ellas
      '& .nvf-offers{gap:0;margin-bottom:16px}' +
      '& .nvf-ships{gap:0;margin-bottom:0}' +
      '& .nvf-offer,& label.nvf-ship{position:relative;align-items:flex-start;gap:12px;margin:-1px 0 0;padding:14px;border:1px solid var(--nvf-border);border-radius:0;background:var(--nvf-bg)}' +
      '& .nvf-offer:first-child,& label.nvf-ship:first-child{margin-top:0;border-top-left-radius:var(--nvf-radius);border-top-right-radius:var(--nvf-radius)}' +
      '& .nvf-offer:last-child,& label.nvf-ship:last-child{border-bottom-left-radius:var(--nvf-radius);border-bottom-right-radius:var(--nvf-radius)}' +
      '& .nvf-offer.is-on,& label.nvf-ship.is-on{z-index:1;border-color:var(--nvf-on);background:var(--nvf-on-bg);box-shadow:none}' +
      '& .nvf-offer:focus-within,& label.nvf-ship:focus-within{z-index:2;outline:2px solid var(--nvf-on);outline-offset:1px}' +
      '& .nvf-offer{align-items:center;flex-wrap:nowrap}' +
      '& .nvf-offer img{width:48px;height:48px;border-radius:var(--nvf-radius)}' +
      '& .nvf-offer-title{font-weight:600;font-size:14.5px;line-height:1.35;text-transform:none;overflow-wrap:anywhere}' +
      '& .nvf-badge{max-width:100%;font-weight:500;font-size:12px;border-radius:4px}' +
      '& .nvf-price{flex:none;font-weight:600;font-size:15px}' +
      '& .nvf-saving{display:block;margin:0;font-weight:500;font-size:12.5px;color:var(--nvf-text)}' +
      '& label.nvf-ship:not(.is-on) .nvf-dot,& .nvf-dot{width:20px;height:20px;margin-top:1px;border:1.5px solid var(--nvf-label);background:var(--nvf-bg)}' +
      '& label.nvf-ship.is-on .nvf-dot{border:6px solid var(--nvf-on)}' +
      '& .nvf-ship span:nth-child(2){font-weight:600}' +
      '& .nvf-ship small{font-size:13.5px;font-weight:400;opacity:1;color:var(--nvf-label)}' +
      '& .nvf-companies{gap:8px}' +
      '& .nvf-company{border:1px solid var(--nvf-line);padding:12px 14px}' +
      '& .nvf-company svg{color:var(--nvf-link)}' +
      '& .nvf-company b{font-weight:600;font-size:15px}' +
      '& .nvf-company small{font-weight:400;font-size:13.5px;color:var(--nvf-label)}' +
      '& .nvf-company.is-on{border-color:var(--nvf-on);box-shadow:none}' +
      // el Delivery Express y la venta extra: una casilla y su precio
      '& .nvf-express,& .nvf-extra{align-items:flex-start;gap:12px;margin:0;padding:16px 0 0;border:0;border-radius:0;background:none}' +
      '& .nvf-extra{padding:0 0 20px}' +
      '& .nvf-express input,& .nvf-extra input,& .nvf-same input{width:22px;height:22px;margin:0;accent-color:var(--nvf-link)}' +
      '& .nvf-express:focus-within,& .nvf-extra:focus-within{outline:0}' +
      '& .nvf-express{flex-wrap:wrap;gap:0 12px}' +
      '& .nvf-express>div,& .nvf-extra-main{flex:1;flex:1 1 min-content;min-width:0;font-size:15px;overflow-wrap:break-word}' +
      '& .nvf-express b,& .nvf-extra b{font-weight:600}' +
      '& .nvf-express small,& .nvf-extra small{margin-top:0;font-size:13.5px;font-weight:400;text-transform:none;color:var(--nvf-label)}' +
      '& .nvf-express strong,& .nvf-extra strong{font-weight:600;white-space:nowrap}' +
      '& .nvf-express strong{margin-left:auto}' +
      '& .nvf-extra strong{display:block;margin-top:2px}' +
      // la cuenta
      '& .nvf-sum{margin:0;padding:0;border-radius:0;background:none}' +
      '& .nvf-acct{margin:0;padding:0;border:0}' +
      '& .nvf-sum div,& .nvf-acct div{justify-content:space-between;gap:12px;padding:4px 0;font-size:14.5px;line-height:1.5}' +
      '& .nvf-sum div b,& .nvf-acct div b{font-weight:400;white-space:nowrap}' +
      '& .nvf-sum .nvf-total,& .nvf-acct .nvf-acct-total{border-top:1px solid var(--nvf-border);margin-top:8px;padding-top:12px;font-size:18px;font-weight:600}' +
      '& .nvf-sum .nvf-total b,& .nvf-acct .nvf-acct-total b{font-weight:600}' +
      // el botón y lo de abajo
      '& .nvf-btn{min-height:54px;margin-top:16px;padding:12px 18px;border-radius:var(--nvf-radius);box-shadow:none;gap:10px}' +
      '& .nvf-btn b{font-weight:600;font-size:16.5px;line-height:1.35}' +
      '& .nvf-btn small{font-weight:400;font-size:13.5px;margin-top:0}' +
      '& .nvf-btn svg{display:block;width:18px;height:18px;flex:none}' +
      '& .nvf-btn:focus-visible{outline-offset:-5px;outline-color:var(--nvf-btn-text)}' +
      '& .nvf-msg:not(:empty){margin-top:12px;text-align:left}' +
      '& .nvf-msg:empty{margin:0}' +
      '& .nvf-checks{list-style:none;margin:14px 0 0;padding:0;font-size:13.5px;color:var(--nvf-label)}' +
      '& .nvf-checks li{display:flex;gap:8px;margin:0;padding:3px 0;text-align:left;font-size:13.5px}' +
      '& .nvf-checks svg{width:18px;height:18px;flex:none;margin-top:1px;color:var(--nvf-link)}' +
      '& .nvf-under{margin-top:10px;text-align:center;font-size:13.5px;color:var(--nvf-label)}' +
      // «Realiza tu pago»
      '& .nvf-p2-sum{border:0;border-radius:0;margin:0;padding:0;font-size:13.5px;line-height:1.5;color:var(--nvf-label)}' +
      '& .nvf-p2-sum .nvf-acct{color:var(--nvf-text)}' +
      '& .nvf-p2-sum .nvf-p2-where{margin-top:8px}' +
      '& .nvf-p2-sum .nvf-link{margin:0 0 -12px}' +
      '& .nvf-p2-sum+.nvf-notice{margin:16px 0 0}' +
      '& .nvf-pm{border:0;border-radius:0;background:none;margin:0;padding:0}' +
      '& .nvf-data{border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);padding:14px 14px 4px}' +
      '& .nvf-copy-all{border-radius:var(--nvf-radius);font-weight:600}' +
      '& .nvf-pm-row{gap:12px;padding:9px 0;border-top:1px solid var(--nvf-border)}' +
      '& .nvf-data[data-ready="0"] .nvf-pm-row{border-top:0}' +
      '& .nvf-pm-row span small{font-size:12.5px;line-height:1.5;color:var(--nvf-label)}' +
      '& .nvf-pm-row b,& .nvf-pay2 .nvf-pm-amount b{display:block;font-weight:600;font-size:15.5px;line-height:1.4;color:var(--nvf-text)}' +
      '& .nvf-copy,& .nvf-pay2 .nvf-copy{display:flex;align-items:center;gap:6px;min-height:44px;padding:0 4px;border:0;border-radius:4px;background:none;color:var(--nvf-link);font-weight:600;font-size:14px}' +
      '& .nvf-pm-row .nvf-copy span{flex:none;font-size:14px}' +
      '& .nvf-copy svg{display:block;width:18px;height:18px}' +
      '& .nvf-pm-note{font-size:13.5px;margin:12px 0 0}' +
      '& .nvf-data .nvf-pm-note{margin:4px 0 10px}' +
      '& .nvf-pm-alert{font-weight:500;margin:12px 0 0}' +
      '& .nvf-upload{justify-content:flex-start;gap:12px;margin:0 0 16px;padding:14px;border:1.5px solid var(--nvf-line);border-radius:var(--nvf-radius);font-weight:600;text-align:left}' +
      '& .nvf-upload svg{display:block;width:24px;height:24px;color:var(--nvf-link)}' +
      '& .nvf-upload small{display:block;font-weight:400;font-size:13.5px;color:var(--nvf-label)}' +
      '& .nvf-upload.is-bad{border-color:var(--nvf-err)}' +
      '& .nvf-preview{margin:-4px 0 16px;font-size:14px}' +
      '& .nvf-preview img{border-radius:var(--nvf-radius)}' +
      '& .nvf-pm>.nvf-err{margin:-8px 0 14px}' +
      '& .nvf-pm .nvf-row{margin:0}' +
      '& .nvf-same,& .nvf-pm .nvf-row .nvf-same{gap:12px;min-height:44px;margin:4px 0 0;font-size:15px;font-weight:400;color:var(--nvf-text)}' +
      '& .nvf-next{margin:20px -18px;padding:20px 18px;background:var(--nvf-sum);border:solid var(--nvf-border);border-width:1px 0}' +
      '& .nvf-next-title{color:var(--nvf-text);font-weight:600}' +
      '& .nvf-why{margin:10px 0 0}' +
      '& .nvf-why-title,& .nvf-why b{font-weight:600}' +
      '& .nvf-next-list b{font-weight:600}' +
      '&.is-pay .nvf-btn{margin-top:0}' +
      // el WhatsApp (el de quien no pudo enviar y el de «gracias»)
      '& .nvf-contact-box{text-align:left}' +
      '& .nvf-contact,&.nvf-done a{box-sizing:border-box;display:flex;align-items:center;justify-content:center;min-height:54px;margin:0;padding:12px 18px;border-radius:var(--nvf-radius);background:#1B7F4B;color:#fff;font-weight:600;font-size:16.5px;line-height:1.35;text-align:center}' +
      '& .nvf-contact{min-height:48px;margin-top:12px;font-size:15px}' +
      '& button.nvf-contact{width:100%;border:0;font-family:inherit;cursor:pointer}& .nvf-help{margin:12px 0 16px;text-align:left}' +
      // «gracias»
      '&.nvf-done{padding:20px 18px}' +
      '&.nvf-done h3{color:var(--nvf-text);font-family:inherit;font-weight:600;font-size:20px;line-height:1.3;letter-spacing:normal;text-transform:none;margin:0}' +
      '&.nvf-done p{margin:0 0 16px}' +
      '&.nvf-done .nvf-done-sub{margin:4px 0 0;font-size:13.5px}' +
      '&.nvf-done a+.nvf-done-sub{margin-top:10px}' +
      '&.nvf-done .nvf-next-list{max-width:none;margin:0}' +
      '& .nvf-ok{display:grid;place-items:center;width:44px;height:44px;margin-bottom:14px;border-radius:50%;background:#E6F3EC;color:#1B7F4B}' +
      '& .nvf-ok svg{width:24px;height:24px}' +
      // en un teléfono, el precio y el ahorro van debajo del nombre: al lado lo dejaban en una columna muy angosta
      '@media (max-width:400px){& .nvf-offer{flex-wrap:wrap;row-gap:4px}& .nvf-price{flex:1 0 100%}& .nvf-saving{display:inline-block;margin-left:8px}}'
    ).replace('@.is-pro', '#nuviora-pedido ' + proAt().replace(')', '') .replace(':where(', '') ).replace(/&(?=[\s.])/g, '#nuviora-pedido ' + proAt());
  }
  // Si se cambia aquí, cambia también en el panel (storeForm.ts, previewCss)
  function css(c) {
    var v = c.colors;
    // «'Poppins', inherit» no es CSS válido y el navegador lo tira: la letra propia nunca se aplicaba
    var font = c.font ? "'" + c.font + "', sans-serif" : 'inherit';
    // Con un fondo oscuro la letra es clara: los campos van con ese fondo y no en blanco, el dibujo de cada campo toma el color de
    // la letra y los enlaces el del título si el del botón no se ve. Con los colores de siempre, todo queda igual
    var field = contrast(v.text, '#FFFFFF') >= 3 ? '#fff' : v.background;
    var icon = contrast('#222222', v.field_icon_bg) >= 3 ? '#222' : v.text;
    var link = contrast(v.button, v.background) >= 3 ? v.button : v.title;
    // «Ahorras…»: el color de la oferta elegida, más oscuro (o más claro) solo si con el suyo no se lee sobre la oferta
    var save = parseColor(v.offer_selected) && parseColor(v.offer_selected_bg) && parseColor(v.background)
      ? readable(v.offer_selected, [v.offer_selected_bg, v.background], 4.5) : v.offer_selected;
    return '#nuviora-pedido .nvf,#nuviora-pedido .nvf-done{--nvf-field:' + field + ';--nvf-ico-ink:' + icon + ';--nvf-link:' + link + ';--nvf-title:' + v.title + ';--nvf-btn:' + v.button + ';--nvf-btn-text:' + v.button_text + ';--nvf-bg:' + v.background +
      ';--nvf-text:' + v.text + ';--nvf-label:' + v.label + ';--nvf-border:' + v.border + ';--nvf-ico:' + v.field_icon_bg + ';--nvf-on:' + v.offer_selected +
      ';--nvf-on-bg:' + v.offer_selected_bg + ';--nvf-badge:' + v.badge + ';--nvf-badge-text:' + v.badge_text + ';--nvf-sum:' + v.summary_bg +
      ';--nvf-exp:' + v.express_bg + ';--nvf-exp-border:' + v.express_border + ';--nvf-err:' + v.error + ';--nvf-save:' + save + ';--nvf-radius:' + (c.radius || 10) + 'px;' +
      'font-family:' + font + ';color:var(--nvf-text);background:var(--nvf-bg);box-sizing:border-box;width:100%;max-width:640px;margin:12px auto 20px;padding:22px 18px;line-height:1.35;' +
      // la tarjeta (dueño, 22/12/2026): en un teléfono viejo, sin color-mix, el borde de siempre y una sombra gris
      'border:1px solid var(--nvf-border);border-radius:22px;box-shadow:0 1px 3px rgba(15,23,42,.08),0 12px 28px -8px rgba(15,23,42,.18)}' +
      '@supports (color:color-mix(in srgb,red 10%,blue)){#nuviora-pedido .nvf,#nuviora-pedido .nvf-done{border-color:color-mix(in srgb,var(--nvf-title) 20%,var(--nvf-bg));' +
      'box-shadow:0 1px 3px color-mix(in srgb,var(--nvf-title) 12%,transparent),0 12px 28px -8px color-mix(in srgb,var(--nvf-title) 30%,transparent)}}' +
      '#nuviora-pedido .nvf *{box-sizing:border-box;font-family:inherit}' +
      '#nuviora-pedido .nvf-title{color:var(--nvf-title);font-weight:800;font-size:22px;line-height:1.25;text-align:center;text-wrap:balance;margin:0 0 16px}' +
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
      '#nuviora-pedido .nvf-saving{display:block;font-size:11.5px;font-weight:600;color:var(--nvf-save)}' +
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
      '#nuviora-pedido .nvf-box{display:flex;border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);overflow:hidden;background:var(--nvf-field)}' +
      '#nuviora-pedido .nvf-ico{width:52px;flex:none;display:flex;align-items:center;justify-content:center;background:var(--nvf-ico)}' +
      '#nuviora-pedido .nvf-ico svg{width:20px;height:20px;fill:var(--nvf-ico-ink)}' +
      '#nuviora-pedido .nvf-box input,#nuviora-pedido .nvf-box select{flex:1;min-width:0;border:0;outline:0;padding:14px 16px;font-size:16px;color:var(--nvf-text);background:transparent;-webkit-appearance:none;appearance:none}' +
      '#nuviora-pedido .nvf-box select{background-image:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2712%27 height=%278%27%3E%3Cpath d=%27M1 1l5 5 5-5%27 fill=%27none%27 stroke=%27%23777%27 stroke-width=%272%27/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 14px center;padding-right:36px;cursor:pointer}' +
      '#nuviora-pedido .nvf-box option,#nuviora-pedido .nvf-box optgroup{background-color:var(--nvf-field)}' +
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
      '#nuviora-pedido .nvf-done{text-align:center;padding:28px 18px}' +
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
      '#nuviora-pedido .nvf-link{background:none;border:0;padding:0;color:var(--nvf-link);font-size:13px;font-weight:600;text-decoration:underline;cursor:pointer;margin:0 0 10px}' +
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
      '#nuviora-pedido .nvf-wait{display:flex;align-items:center;gap:12px;border-radius:var(--nvf-radius);background:var(--nvf-sum);padding:14px 16px;color:var(--nvf-label);font-size:14px;line-height:1.45;text-align:left;margin-bottom:14px}' +
      '#nuviora-pedido .nvf-wait svg{display:block;width:28px;height:28px;color:var(--nvf-link)}' +
      '#nuviora-pedido .nvf-wait div{flex:1;min-width:0}' +
      '#nuviora-pedido .nvf-wait b{display:block;color:var(--nvf-text);font-weight:700}' +
      /* la línea debajo del WhatsApp, «Recibirlo en mi dirección», la empresa que falta y «Intentar de nuevo» */
      '#nuviora-pedido .nvf-tip{grid-column:2;color:var(--nvf-label);font-size:13px;margin-top:-6px}' +
      '#nuviora-pedido .nvf-try{margin:-4px 0 14px;font-size:14px;line-height:1.45}' +
      '#nuviora-pedido .nvf-try .nvf-link,#nuviora-pedido .nvf-pm-fail .nvf-link{display:block;min-height:44px;margin:0;font-size:14px;text-align:left}' +
      '#nuviora-pedido .nvf-companies.is-bad .nvf-company{border-color:var(--nvf-err)}' +
      '#nuviora-pedido .nvf-companies+.nvf-err{margin:-6px 0 12px}' +
      '#nuviora-pedido .nvf-notice{border-radius:var(--nvf-radius);background:var(--nvf-sum);border-left:4px solid var(--nvf-btn);padding:12px 14px;font-size:14px;line-height:1.45;margin-bottom:14px}' +
      '#nuviora-pedido .nvf-notice-ok{border-left-color:var(--nvf-on)}' +
      '#nuviora-pedido .nvf-links{display:flex;flex-wrap:wrap;gap:4px 16px;margin-bottom:10px}' +
      '#nuviora-pedido .nvf-links .nvf-link{margin:0}' +
      '#nuviora-pedido .nvf-link{min-height:32px}' +
      '#nuviora-pedido .nvf-upload svg{width:20px;height:20px}' +
      /* .242: el número de contacto para quien ya pagó y no puede enviar */
      '#nuviora-pedido .nvf-contact-box{margin:12px 0 0;text-align:center}' +
      '#nuviora-pedido .nvf-contact{display:inline-block;margin-top:10px;background:#25D366;color:#fff;font-weight:800;padding:12px 20px;border-radius:999px;text-decoration:none}' +
      '#nuviora-pedido button.nvf-contact{border:0;font-family:inherit;font-size:16px;cursor:pointer}' +
      '#nuviora-pedido .nvf-help{margin:12px 0 0;text-align:center}' +
      '#nuviora-pedido .nvf-contact:focus-visible{outline:3px solid var(--nvf-text);outline-offset:2px}' +
      /* los "Paso 1, 2, 3" que ponía el CSS de cada landing ya los pone el formulario */
      '#nuviora-pedido form.nvf .nvf-offers::before,#nuviora-pedido form.nvf .nvf-label::before,#nuviora-pedido form.nvf .nvf-sum::before{content:none!important;display:none!important}' +
      /* El formulario en 2 pasos (2B): en «Realiza tu pago» solo se ve lo del pago (lo demás queda escrito, escondido) */
      '#nuviora-pedido form.nvf.is-pay>*:not(.nvf-p2keep){display:none!important}' +
      '#nuviora-pedido .nvf-progress{display:flex;align-items:center;gap:8px;list-style:none;margin:0 0 14px;padding:0;font-size:14px;font-weight:700;color:var(--nvf-label)}' +
      '#nuviora-pedido .nvf-progress li{display:flex;align-items:center;gap:6px;margin:0;padding:0}' +
      '#nuviora-pedido .nvf-progress li.is-on{color:var(--nvf-title)}' +
      '#nuviora-pedido .nvf-progress .nvf-step-n{width:24px;height:24px;font-size:13px}' +
      '#nuviora-pedido .nvf-progress li:not(.is-on):not(.is-done) .nvf-step-n{background:var(--nvf-border);color:var(--nvf-text)}' +
      '#nuviora-pedido .nvf-progress .nvf-progress-line{flex:1;min-width:16px;height:2px;background:var(--nvf-border)}' +
      '#nuviora-pedido .nvf-p2-sum{border:1px solid var(--nvf-border);border-radius:var(--nvf-radius);padding:12px 14px;margin-bottom:14px;font-size:14.5px;line-height:1.45}' +
      '#nuviora-pedido .nvf-p2-sum div{word-break:break-word}' +
      '#nuviora-pedido .nvf-p2-sum .nvf-link{margin:6px 0 0;min-height:44px;font-size:14px}' +
      '#nuviora-pedido .nvf-pm-amount{border-top:0;padding-top:0}' +
      '#nuviora-pedido .nvf-pay2 .nvf-pm-amount b{font-size:24px;font-weight:800;color:var(--nvf-title)}' +
      '#nuviora-pedido .nvf-pm-amount+.nvf-pm-title{margin-top:8px}' +
      '#nuviora-pedido .nvf-pm-steps{margin:10px 0 0;padding:0 0 0 20px;font-size:14px;line-height:1.45}' +
      '#nuviora-pedido .nvf-pm-steps li{margin:3px 0}' +
      '#nuviora-pedido .nvf-pm .nvf-row{grid-template-columns:1fr;gap:6px;margin:14px 0 6px}' +
      '#nuviora-pedido .nvf-pm .nvf-row .nvf-err{grid-column:1;margin-top:0}' +
      '#nuviora-pedido .nvf-same{display:flex;align-items:center;gap:10px;min-height:44px;font-size:14.5px;cursor:pointer}' +
      '#nuviora-pedido .nvf-same input{width:22px;height:22px;flex:none;accent-color:var(--nvf-btn)}' +
      '#nuviora-pedido .nvf-pm-alert{color:var(--nvf-err);font-size:13.5px;font-weight:600;margin:6px 0 2px}' +
      '#nuviora-pedido .nvf-trust{display:flex;align-items:flex-start;gap:8px}' +
      '#nuviora-pedido .nvf-trust svg{width:16px;height:16px;flex:none;margin-top:1px}' +
      '#nuviora-pedido .nvf-pay2:focus{outline:none}' +
      '#nuviora-pedido .nvf-cont-note{text-align:center;font-size:13px;color:var(--nvf-label);margin-top:8px}' +
      '#nuviora-pedido .nvf-pay2 .nvf-copy{min-height:48px;padding:10px 16px;font-size:14px}' +
      // 2B (revisión): con el avance «① Tus datos ② Realiza tu pago» arriba, los títulos de siempre van sin su número
      '#nuviora-pedido form.nvf.is-two .nvf-step .nvf-step-n{display:none}' +
      '#nuviora-pedido .nvf-sr{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}' +
      '@media (max-width:480px){#nuviora-pedido .nvf{padding:18px 14px}#nuviora-pedido .nvf-title{font-size:21px}#nuviora-pedido .nvf-row{grid-template-columns:32% minmax(0,1fr);gap:10px}#nuviora-pedido .nvf-row.no-label,#nuviora-pedido .nvf-pm .nvf-row{grid-template-columns:minmax(0,1fr)}' +
      // la tarjeta le quita ancho a la oferta: foto y letra más chicas, para que el nombre no pise el precio
      '#nuviora-pedido .nvf-offer{gap:8px;padding:10px}#nuviora-pedido .nvf-offer img{width:44px;height:44px}#nuviora-pedido .nvf-offer-title{font-size:13px;overflow-wrap:anywhere}#nuviora-pedido .nvf-price{font-size:14.5px}' +
      '#nuviora-pedido .nvf-ico{width:40px}#nuviora-pedido .nvf-box input,#nuviora-pedido .nvf-box select{padding-left:10px;padding-right:8px}#nuviora-pedido .nvf-box select{padding-right:32px}}' +
      // en un teléfono, el nombre de cada campo va arriba: al lado, «Ingrese su WhatsApp» y «Elige tu estado o ciudad» salían cortados
      '@media (max-width:430px){#nuviora-pedido .nvf-row{grid-template-columns:minmax(0,1fr);gap:6px;margin-bottom:12px}#nuviora-pedido .nvf-err,#nuviora-pedido .nvf-tip{grid-column:1}}' +
      '@media (max-width:340px){' +
      // en los más angostos, el precio de la oferta va abajo del nombre
      '#nuviora-pedido .nvf-offer{flex-wrap:wrap;row-gap:4px}#nuviora-pedido .nvf-price{flex:1 0 100%}#nuviora-pedido .nvf-saving{display:inline-block;margin-left:8px}}' +
      PLAIN_CSS + (c.style === 'pro' ? proCss(c) : '') +
      '#nuviora-pedido .nvf-flat{margin:0 auto;border:0;box-shadow:none}' +
      (c.css || '');
  }
  // ¿El estilo propio le quitó la tarjeta al formulario (la pone en la caja de afuera, como Cerofrizz)? Entonces «gracias» va igual,
  // sin otra tarjeta adentro (.nvf-flat, que va antes del estilo propio: ese sigue mandando)
  function isFlat(node) {
    try {
      var s = getComputedStyle(node);
      return s.boxShadow === 'none' && !(parseFloat(s.borderTopWidth) > 0);
    } catch (e) { return false; }
  }
  var ICONS = {
    name: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zm0 2c-4 0-8 2-8 5v2h16v-2c0-3-4-5-8-5z"/></svg>',
    phone: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.6 0-3.1-.4-4.4-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.9c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.5.1-.7.3-.2.3-.9.9-.9 2.2s.9 2.5 1 2.7c.1.2 1.8 2.8 4.4 3.9 1.6.7 2.3.8 3.1.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.2-.3-.2-.5-.3z"/></svg>',
    pin: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg>',
    id: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm5 3.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM4 17h8c0-2-1.8-3-4-3s-4 1-4 3zm10-7v2h6v-2h-6zm0 4v2h4v-2h-4z"/></svg>',
    camera: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>',
    lock: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>',
    copy: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/></svg>',
    check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 13l4 4L19 7"/></svg>',
    truck: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h11v9H3zM14 9h4l3 3v3h-7"/><circle cx="7" cy="17" r="1.8"/><circle cx="17" cy="17" r="1.8"/></svg>'
  };

  // «Profesional»: sus textos en el lugar de los de siempre, y ninguno con emoji (tampoco los que cambió el dueño; sus palabras
  // quedan). El mensaje de WhatsApp con los datos no se toca: va a otra parte
  var PRO_TEXTS = { title: 'pro_title', phone_label: 'pro_phone_label', phone_placeholder: 'pro_phone_placeholder', where_label: 'pro_where_label',
    address_label: 'pro_address_label', address_placeholder: 'pro_address_placeholder', reference_placeholder: 'pro_reference_placeholder',
    pay_cod: 'pro_pay_cod', pay_cod_note: 'pro_pay_cod_note', pay_now: 'pro_pay_now', pay_now_note: 'pro_pay_now_note', express_note: 'pro_express_note',
    button: 'pro_button', button_note: 'pro_button_cod', button_note_advisor: 'pro_button_advisor', continue_button: 'pro_continue', continue_note: 'pro_no_charge',
    footnote: 'pro_support', step_pay: 'pro_pay_title', pm_title: 'pro_copy_title', receipt_button: 'pro_photo', thanks_title: 'pro_thanks_title',
    thanks_prepaid_title: 'pro_thanks_prepaid_title', error_extra: 'extra_gone' };
  function noEmoji(s) {
    return String(s).replace(/[\uD83C-\uD83E][\uDC00-\uDFFF]|[\u2600-\u27BF\u2B00-\u2BFF\uFE0F\u200D\u20E3]/g, '').replace(/ {2,}/g, ' ').trim();
  }
  function proTexts(own) {
    var out = {};
    Object.keys(own).forEach(function (k) { out[k] = typeof own[k] === 'string' && k.indexOf('send_contact_message') !== 0 ? noEmoji(own[k]) : own[k]; });
    var from = Object.assign({}, out);
    Object.keys(PRO_TEXTS).forEach(function (k) { if (typeof from[PRO_TEXTS[k]] === 'string') out[k] = from[PRO_TEXTS[k]]; });
    return out;
  }

  /* ---------- el formulario ---------- */
  // .169 (dueño, 2026-11-21: "primero coloque su nombre y apellido, su número de contacto y después… su estado… y
  // dependiendo del estado… si es en Caracas, Valencia y Maracay, le aparecen dos opciones… al resto del país solo pagar
  // anticipado"): pasos numerados (la oferta solo si hay para elegir); sus datos con su estado o ciudad; y según eso, la
  // entrega y el pago: a domicilio (al recibir o ahora) o por encomienda (ahora o con una asesora).
  function render(mount) {
    var t = cfg.texts;
    // El estilo «Profesional» (un servidor de antes no lo manda: el de siempre)
    var pro = cfg.style === 'pro' && typeof t.pro_title === 'string';
    cfg.style = pro ? 'pro' : 'classic';
    if (pro) t = proTexts(t);
    var pay = cfg.pay || {};
    var courierCfg = cfg.courier && cfg.courier.companies && cfg.courier.companies.length ? cfg.courier : null;
    // where = { kind: 'cod', id, name } (delivery) o { kind: 'courier', state } (encomienda); payment = cod, pago_movil o asesora
    // wanted: la última oferta que tocó el cliente (si en su lugar no alcanza, offer es otra; si cambia de lugar, vuelve a esta)
    // extra: si marcó la venta extra (solo vale mientras su casilla se ve)
    // 2B: stage (1 «Tus datos», 2 «Realiza tu pago»), reached (ya llegó al paso 2: desde ahí se guarda en el teléfono), paid (el
    // total en Bs cuando subió la foto: el B3), sending (el pedido va en camino: el botón dice «Enviando…»), checking (la revisión
    // antes de pagar)
    // Nunca «Agotado»: homePay y awayPay (la forma de pago que tenía a domicilio y por encomienda), states (el estado que dijo, por
    // ciudad, si no se sabe) y held (la entrega que aceptó al pasar al pago)
    var state = { offer: 0, wanted: 0, express: false, extra: false, where: null, payment: 'cod', company: null, receipt: null, account: null,
      stage: 1, reached: false, paid: null, sending: false, checking: false, homePay: null, awayPay: null, states: {}, held: null };
    cfg.offers.forEach(function (o, i) { if (o.is_default) state.offer = i; });
    state.wanted = state.offer;
    // La vista previa del paso 2 muestra el pago aunque «Pago por adelantado en tus ciudades con delivery» esté apagado
    if (PREVIEW_PAY) pay = Object.assign({}, pay, { prepaid: true });
    // El formulario en 2 pasos (2B, dueño 21/12/2026: «Paso 1… llena… todos sus datos… Paso 2, realiza el respectivo pago»): solo
    // para quien paga por adelantado con pago móvil. Un servidor de antes (o lo guardado 30 segundos por el código de antes) no
    // trae sus textos: sin ellos, el pago móvil sigue en un solo paso, como antes
    var TWO_TEXTS = ['step_pay', 'continue_button', 'continue_note', 'back_button', 'pay_summary', 'pay_summary_where', 'pay_step_1', 'pay_step_2',
      'pay_step_3', 'payer_phone_label', 'payer_phone_placeholder', 'payer_phone_same', 'error_payer_phone', 'pay_amount_changed', 'pay_maybe_sent'];
    var twoReady = TWO_TEXTS.every(function (k) { return typeof t[k] === 'string' && t[k] !== ''; });
    // Lo que se guarda en el teléfono del cliente (2 horas, sin la foto) y el envío que quedó sin respuesta (para no hacer el
    // pedido dos veces si vuelve después de los 30 minutos en que el servidor lo reconoce como el mismo)
    var KEEP_KEY = 'nvf_p1_' + P, KEEP_MS = 2 * 3600 * 1000, SENT_KEY = 'nvf_envio_' + P, SAME_MS = 30 * 60 * 1000;
    // (unión, revisión del envío) Un margen antes de los 30 minutos del servidor (StorefrontRules::SAME_ORDER_MINUTES, contados
    // desde que guardó el pedido): la página decide enviar solo hasta los 25 (SEND_MS) y corta sus reenvíos automáticos (reintentos,
    // la espera del 409, la firma nueva) a los 28 (LATE_MS). Así un reenvío lento (la foto sube con mala señal) no llega pasada la
    // media hora y crea un segundo pedido pagado
    var SEND_MS = 25 * 60 * 1000, LATE_MS = 28 * 60 * 1000;
    var storable = !PREVIEW && canStore();
    var keepsData = PREVIEW || storable; // el aviso «tus datos quedan guardados en este teléfono» solo si es verdad
    // El formulario sin terminar (5A): el borrador (lo que ya tiene el servidor, cuándo salió, el que espera, el motivo del bloqueo
    // y si el pedido va en camino)
    var draft = { on: !PREVIEW && !!(cfg.abandoned && cfg.abandoned.on), last: '', at: 0, timer: null, blocked: null, done: false, sending: false };
    if (cfg.font) document.head.appendChild(el('link', { rel: 'stylesheet', href: 'https://fonts.googleapis.com/css2?family=' + encodeURIComponent(cfg.font) + ':wght@' + (pro ? '400;500;600' : '400;600;700;800') + '&display=swap' }));
    document.head.appendChild(el('style', { id: 'nvf-style', text: css(cfg) }));

    var form = el('form', { class: 'nvf' + (pro ? ' is-pro' : ''), novalidate: true, 'aria-label': t.title });
    // «Profesional»: la línea entre un bloque y otro (en el de siempre no hay)
    function sep(parent) { return pro ? (parent || form).appendChild(el('div', { class: 'nvf-sep', 'aria-hidden': 'true' })) : null; }
    function icon(name) { return el('span', { 'aria-hidden': 'true', html: ICONS[name] }); }
    // 2B (revisión): el título no va en el paso 2 (el de siempre dice «paga al recibirlo»): ahí arriba queda solo el avance
    var titleNode = form.appendChild(el('div', { class: 'nvf-title', text: t.title }));
    var headline = pro ? form.appendChild(el('div', { class: 'nvf-headline', hidden: true })) : null; // la entrega y el pago, en una línea (proHeadline)
    // 2B: «① Tus datos ── ② Realiza tu pago», solo para quien paga por adelantado
    var progress = null;
    if (twoReady) {
      progress = el('ol', { class: (pro ? 'nvf-bar' : 'nvf-progress') + ' nvf-p2keep', hidden: true });
      if (pro) form.insertBefore(progress, titleNode); else form.appendChild(progress);
      // el «✓» del paso 1 es un dibujo: el lector de pantalla oye «(listo)»
      progress._done = el('span', { class: 'nvf-sr', text: ' (listo)', hidden: true });
      progress._one = progress.appendChild(el('li', null, [el('span', { class: 'nvf-step-n', 'aria-hidden': 'true', text: '1' }), el('span', { text: (pro ? '1. ' : '') + t.step_data }), progress._done]));
      if (!pro) progress.appendChild(el('li', { class: 'nvf-progress-line', 'aria-hidden': 'true' }));
      progress._two = progress.appendChild(el('li', null, [el('span', { class: 'nvf-step-n', 'aria-hidden': 'true', text: '2' }), el('span', { text: pro ? '2. ' + t.pro_step_pay : t.step_pay })]));
    }
    // El formulario sin terminar: «Ya tenemos tu pedido WEB-12…» si vuelve con su código y ya pidió
    var recoverNote = form.appendChild(el('div', { class: 'nvf-notice nvf-notice-ok nvf-recover-note', role: 'status', hidden: true }));
    var stepN = 0;
    // kept: en «Profesional» los títulos de los pasos no salen (los separan las líneas), salvo el de elegir la oferta
    function step(text, kept) {
      stepN++;
      return form.appendChild(el('div', { class: 'nvf-step' + (kept && pro ? ' is-kept' : '') }, [el('span', { class: 'nvf-step-n', 'aria-hidden': 'true', text: String(stepN) }), el('span', { text: text })]));
    }
    var expBox = null;

    // Paso: la oferta (solo si hay para elegir) y la talla
    var offers = el('div', { class: 'nvf-offers', role: 'radiogroup', 'aria-label': t.step_offer });
    var offerNodes = cfg.offers.map(function (o, i) {
      var input = el('input', { type: 'radio', name: 'nvf-offer', value: String(i) }); // se llama como se ve: su título, la etiqueta y el precio
      var off = el('small', { class: 'nvf-offer-off', hidden: true }); // «No disponible en {lugar}»
      var node = el('label', { class: 'nvf-offer' }, [
        input,
        cfg.product.image ? el('img', { src: cfg.product.image, alt: '', loading: 'lazy' }) : null,
        el('div', { class: 'nvf-offer-main' }, [el('div', { class: 'nvf-offer-title', text: o.title }), o.badge ? el('span', { class: 'nvf-badge', text: o.badge }) : null, off]),
        el('div', { class: 'nvf-price' }, [bs(o.price_bs), o.saving_bs ? el('span', { class: 'nvf-saving', text: fill(t.saving, { ahorro: bs(o.saving_bs) }) }) : null])
      ]);
      var pickOffer = function () { state.offer = i; state.wanted = i; cause = 'offer'; oldNews(); touched('offer'); refreshStock(); update(); draftLater(); };
      input.addEventListener('change', function () { if (state.offer !== i || state.wanted !== i) pickOffer(); });
      // Ofertas por ciudad: tocar la que el formulario ya le eligió (no hay «change»: ya estaba marcada) también la hace suya
      input.addEventListener('click', function () { if (byCity() && state.wanted !== i && !input.disabled) pickOffer(); });
      offers.appendChild(node);
      return { node: node, input: input, off: off };
    });
    var size = null;
    if (cfg.variants.length) {
      size = el('select', { name: 'size', 'aria-label': t.size_label }, [el('option', { value: '', text: t.size_placeholder || t.size_label })].concat(cfg.variants.map(function (v) {
        return el('option', { value: String(v.id), text: v.title });
      })));
      // Revisión en pantalla (16/12/2026): la talla que eligió el cliente (sizeWanted) vuelve sola si cambia a un lugar donde sí hay
      size.addEventListener('change', function () { if (!soldSize()) { state.sizeWanted = size.value ? Number(size.value) : null; cause = 'size'; oldNews(); refreshStock(); update(); } });
    }
    var manyOffers = cfg.offers.length > 1;
    // «Profesional»: con una sola oferta, qué está pidiendo, arriba (en el de siempre, una sola oferta no sale)
    if (pro && !manyOffers) {
      var only = cfg.offers[0];
      form.appendChild(el('div', { class: 'nvf-strip' }, [cfg.product && cfg.product.image ? el('img', { src: cfg.product.image, alt: '' }) : null,
        el('div', null, [el('b', { text: productName(only) }), el('small', { text: only.units + (only.units === 1 ? ' unidad' : ' unidades')
          + (only.saving_bs ? ' · ' + fill(t.saving, { ahorro: bs(only.saving_bs) }) : '') })]), el('strong', { text: bs(only.price_bs) })]));
    } else sep();
    if (manyOffers) {
      step(t.step_offer, true);
      form.appendChild(offers);
      if (size) form.appendChild(row('size', t.size_label, null, size, true));
    }
    // Nunca «Agotado»: justo debajo de la oferta y la talla, si lo que acaba de tocar cambió cómo le llega (follow)
    var cause = null, went = { kind: null, id: null };
    var wayNote = never() ? el('div', { class: 'nvf-notice nvf-offer-note', role: 'status', hidden: true }) : null;
    if (wayNote && manyOffers) form.appendChild(wayNote);
    if (manyOffers) sep();

    // Paso: sus datos, con su estado o ciudad (de ahí sale cómo le llega)
    step(t.step_data);
    if (size && !manyOffers) form.appendChild(row('size', t.size_label, null, size, true));
    if (wayNote && !manyOffers) form.appendChild(wayNote);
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
    var phoneRow = form.appendChild(row('phone', t.phone_label, 'phone', f.phone, true));
    if (t.phone_hint) { // para qué se le pide: debajo del campo, siempre a la vista
      phoneRow.insertBefore(el('div', { class: 'nvf-tip', id: 'nvf-phone-tip', text: t.phone_hint }), phoneRow._err);
      f.phone.setAttribute('aria-describedby', 'nvf-phone-tip nvf-phone-err');
    }
    form.appendChild(row('where', t.where_label, 'pin', f.where, true));
    // Ofertas por ciudad: si su oferta no alcanza en su lugar, aquí, debajo de lo último que tocó, le decimos cuál quedó
    var offerNote = form.appendChild(el('div', { class: 'nvf-notice nvf-offer-note', role: 'status', hidden: true }));
    // Nunca «Agotado»: su talla no se puede enviar a ese lugar: también aquí, junto al lugar que acaba de tocar (refreshNever)
    var sizeNote = never() && size ? form.appendChild(el('div', { class: 'nvf-notice nvf-offer-note', role: 'status', hidden: true })) : null;
    var hp = el('input', { name: 'website', tabindex: '-1', autocomplete: 'off' });
    form.appendChild(el('div', { class: 'nvf-hp', 'aria-hidden': 'true' }, [hp]));

    // Paso: la entrega y el pago (aparece cuando elige su estado o ciudad)
    step(t.step_delivery);
    var waitBox = form.appendChild(el('div', { class: 'nvf-wait' }, [icon('truck'),
      el('div', null, [t.delivery_wait_title ? el('b', { text: t.delivery_wait_title }) : null, el('span', { text: t.delivery_wait })])]));
    function choice(group, value, title, note) {
      var input = el('input', { type: 'radio', name: 'nvf-' + group, value: value });
      // el radio va al final: el texto tiene que ser el segundo hijo (la caja de siempre le da el ancho)
      var node = el('label', { class: 'nvf-ship', 'data-choice': group + ':' + value }, [el('span', { class: 'nvf-dot' }),
        el('span', null, [title, note ? el('small', { text: note }) : null]), input]);
      input.addEventListener('change', function () { state.payment = value; oldNews(); touched('pay'); payTap(value); update(); });
      return { node: node, input: input, value: value };
    }
    function choices(parent, list) {
      list.title = el('div', { class: 'nvf-sub' + (pro ? ' nvf-h' : '') });
      var box = parent.appendChild(el('div', { 'data-field': 'pay' }, [list.title]));
      list.group = box.appendChild(el('div', { class: 'nvf-ships', role: 'radiogroup' }));
      list.forEach(function (n) { list.group.appendChild(n.node); });
      payTitle(list);
      list.box = box; // .242: en testeo, donde no hay stock se esconde (solo al recibir)
      return list;
    }

    // «¿Cómo quieres pagar?» solo si hay para elegir
    function payTitle(list) {
      if (!list.title) return;
      var one = list.filter(function (n) { return !n.node.hidden; }).length === 1;
      var text = one && t.pay_label_one ? t.pay_label_one : t.pay_label;
      if (list.title.textContent === text) return;
      list.title.textContent = text;
      list.group.setAttribute('aria-label', text);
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
          pro ? el('div', null, [el('b', { text: noEmoji(cfg.extra.title) }), el('strong', { text: '+ ' + xPrice })]) : el('div', { html: escapeHtml(fill(t.extra_box, { titulo: cfg.extra.title, precio: xPrice })).replace(escapeHtml(xPrice), '<b>' + escapeHtml(xPrice) + '</b>') }),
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
    var codNotice = codBox.appendChild(el('div', { class: 'nvf-notice nvf-notice-ok', role: 'status' }));
    codBox.appendChild(row('address', t.address_label, 'pin', f.address, true));
    codBox.appendChild(row('reference', pro ? t.pro_reference_label : null, 'pin', f.reference, false));
    var codSep = sep(codBox); // «Profesional»: solo si debajo hay algo (update)
    var codXSlot = codBox.appendChild(el('div')); // la venta extra
    if (extraBox) codXSlot.appendChild(extraBox);
    var codPay = pay.prepaid ? choices(codBox, [choice('pay', 'cod', t.pay_cod, t.pay_cod_note), choice('pay', 'pago_movil', t.pay_now, t.pay_now_note)]) : [];
    // Las ventajas de pagar ahora (dueño, 26/12/2026), pegadas a esa opción y a la vista antes de elegir. Solo a domicilio: la
    // encomienda siempre se paga antes. La primera frase de cada línea va en negrita; una línea vacía no sale
    var whyLines = [t.pay_why_1, t.pay_why_2, t.pay_why_3].filter(function (x) { return typeof x === 'string' && x.trim(); });
    var whyBox = codPay.box && whyLines.length ? codPay.box.appendChild(el('div', { class: 'nvf-why', role: 'group', 'aria-label': t.pay_why_title || null }, [
      t.pay_why_title ? el('div', { class: 'nvf-why-title', text: t.pay_why_title }) : null,
      el('ul', null, whyLines.map(function (x) {
        var cut = x.trim().match(/^(.+?[.!?])\s+(.+)$/);
        return el('li', null, [icon('check'), el('span', null, cut ? [el('b', { text: cut[1] }), ' ' + cut[2]] : [x.trim()])]);
      }))
    ])) : null;
    // Nunca «Agotado»: había elegido pagar ahora y así solo se paga al recibir: se le dice (el pago nunca cambia callado)
    var payNote = never() && pay.prepaid ? codBox.appendChild(el('div', { class: 'nvf-notice', role: 'status', hidden: true, text: t.pay_cod_note })) : null;
    var codPmSlot = codBox.appendChild(el('div'));
    if (cfg.express) {
      var expInput = el('input', { type: 'checkbox', name: 'express' });
      expBox = pro ? el('label', { class: 'nvf-express' }, [expInput, el('div', null, [el('b', { text: t.pro_express }), el('small', { text: t.express_note })]),
        el('strong', { text: '+ ' + bs(cfg.express.bs) })]) : el('label', { class: 'nvf-express' }, [expInput, el('div', null, [
        el('div', { html: escapeHtml(fill(t.express_title, { precio: bs(cfg.express.bs) })).replace(/(Delivery Express)/, '<b>$1</b>') }),
        el('small', { text: t.express_note })
      ])]);
      expInput.addEventListener('change', function () { state.express = expInput.checked; touched('express'); update(); });
      codBox.appendChild(expBox);
    }

    // Por encomienda (el resto del país): la empresa, la agencia de su estado, quien retira, y pagar ahora o con una asesora
    var courierBox = null, c = {}, courierPay = [], courierPmSlot = null, courierXSlot = null;
    if (courierCfg) buildCourier();
    // Nunca «Agotado»: también se arma después, si al confirmar el servidor dice que ahora va por encomienda y al abrir la página no
    // había de dónde mandarla. Siempre antes de «Confirma tu pedido»
    function buildCourier() {
      courierBox = form.insertBefore(el('div', { class: 'nvf-branch', hidden: true }), confirmStep || null);
      c.notice = courierBox.appendChild(el('div', { class: 'nvf-notice', role: never() ? 'status' : null }));
      // vive en el estado de una ciudad con delivery que alcanza: se le ofrece llevárselo (tryCity). Nada cambia solo: puede ser de un
      // pueblo del interior y seguir por encomienda
      c.tryText = el('div');
      c.tryBtn = el('button', { type: 'button', class: 'nvf-link', text: t.courier_try_city_button || '' });
      c.tryBox = courierBox.appendChild(el('div', { class: 'nvf-try', hidden: true }, [c.tryText, c.tryBtn]));
      c.tryBtn.addEventListener('click', function () {
        var city = tryCity();
        if (!city) return;
        f.where.value = 'c:' + city.id;
        if (f.where.value !== 'c:' + city.id) { f.where.value = 's:' + state.where.state; return; } // (no debería: no está en la lista)
        oldNews();
        typed('where', f.where);
        pickWhere();
        f.address.focus();
      });
      courierBox.appendChild(el('div', { class: 'nvf-sub', text: t.courier_company_label, hidden: courierCfg.companies.length === 1 })); // con una sola ya viene elegida
      var companies = courierBox.appendChild(el('div', { class: 'nvf-companies', role: 'radiogroup', 'aria-label': t.courier_company_label, 'aria-describedby': 'nvf-company-err', 'data-field': 'company' }));
      c.companies = companies;
      c.companyErr = courierBox.appendChild(el('div', { class: 'nvf-err', id: 'nvf-company-err' }));
      c.companyNodes = courierCfg.companies.map(function (name) {
        var input = el('input', { type: 'radio', name: 'nvf-company', value: name });
        var node = el('label', { class: 'nvf-company' }, [input, el('span', { html: ICONS.truck }), el('b', { text: name }), el('small', { text: t.courier_free })]);
        input.addEventListener('change', function () { pickCompany(name); touched('company'); });
        // la suya, otra vez (no hay «change»): si sus oficinas no cargaron, se piden de nuevo
        input.addEventListener('click', function () { if (state.company === name && !c.offices[name] && !c.asking[name]) pickCompany(name); });
        companies.appendChild(node);
        return { node: node, input: input, name: name };
      });
      // Nunca «Agotado»: si de su ciudad con delivery no se sabe el estado, se le pide aquí, antes de la oficina
      if (never()) {
        c.state = el('select', { name: 'state' }, [el('option', { value: '', text: t.courier_state_placeholder })]
          .concat(STATES.map(function (x) { return el('option', { value: x, text: x }); })));
        c.stateRow = courierBox.appendChild(row('state', t.courier_state_label, 'pin', c.state, true));
        c.stateRow.hidden = true;
        c.state.addEventListener('change', function () { if (state.where && state.where.kind === 'cod') state.states[state.where.id] = c.state.value; oldNews(); update(); });
      }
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
      sep(courierBox);
      courierXSlot = courierBox.appendChild(el('div')); // la venta extra
      courierPay = choices(courierBox, [choice('cpay', 'pago_movil', t.pay_courier_now, t.pay_courier_now_note)].concat(pay.advisor
        ? [choice('cpay', 'asesora', t.pay_advisor, t.pay_advisor_note)] : []));
      courierPmSlot = courierBox.appendChild(el('div'));
      c.offices = {}; // las que ya cargaron (nunca una lista vacía: se vuelve a pedir)
      c.asking = {};
      c.missing = false;
      c.missingAuto = false; // «No encuentro mi oficina» lo puso la página porque la lista no cargó
      c.showAll = false;
      c.office.addEventListener('change', showAddress);
      c.allBtn.addEventListener('click', function () { c.showAll = true; if (c.offices[state.company]) fillOffices(c.offices[state.company]); c.office.focus(); });
      c.missingBtn.addEventListener('click', function () {
        setMissing(!c.missing);
        if (!c.missing && !c.offices[state.company]) pickCompany(state.company); // la lista no cargó: se vuelve a pedir
      });
      c.otherBtn.addEventListener('click', function () { c.rNameRow.hidden = false; c.rPhoneRow.hidden = false; c.otherBtn.hidden = true; c.rName.focus(); });
    }
    function pickCompany(name) {
      if (state.company && state.company !== name) c.pendingOffice = null; // la oficina guardada era de la otra
      state.company = name;
      companyOk();
      if (c.missingAuto) setMissing(false); // la lista de la otra no cargó: esta, desde cero
      c.showAll = false;
      c.companyNodes.forEach(function (n) { n.node.classList.toggle('is-on', n.name === name); n.input.checked = n.name === name; });
      [c.officeRow, c.textRow].forEach(function (r) { r.querySelector('label').firstChild.textContent = fill(t.courier_office_label, { empresa: name }) + ' '; });
      c.officeRow.hidden = c.missing;
      c.links.hidden = false;
      clearErr(c.officeRow._box, c.officeRow._err);
      var cached = c.offices[name];
      if (cached) return fillOffices(cached);
      officeView();
      c.office.disabled = true;
      c.office.innerHTML = '';
      c.office.appendChild(el('option', { value: '', text: t.courier_office_loading || t.pm_loading }));
      if (c.asking[name]) return;
      c.asking[name] = true;
      fetch(BASE + '/tienda/oficinas?empresa=' + encodeURIComponent(name)).then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; })
        .then(function (j) {
          c.asking[name] = false;
          var ok = !!(j && j.offices && j.offices.length);
          if (ok) c.offices[name] = j.offices;
          if (state.company !== name) return;
          if (ok) fillOffices(j.offices); else noOffices();
        });
    }
    // No cargaron: que la escriba. No se guarda como «no hay»: si vuelve a tocar la empresa, se piden otra vez
    function noOffices() {
      c.office.innerHTML = '';
      c.office.appendChild(el('option', { value: '', text: t.courier_office_placeholder }));
      c.office.disabled = false;
      if (!c.missing) setMissing(true, true, true);
      if (state.stage === 2) paySummary();
    }
    // Falta la empresa: se le dice debajo de las empresas y el cursor va a la primera
    function companyBad(text) {
      c.companies.classList.add('is-bad');
      c.companyErr.textContent = text;
      c.companyErr.classList.add('is-on');
      c.companyNodes[0].input.setAttribute('aria-invalid', 'true');
    }
    function companyOk() {
      c.companies.classList.remove('is-bad');
      c.companyErr.classList.remove('is-on');
      c.companyNodes[0].input.removeAttribute('aria-invalid');
    }
    // El estado que eligió en «Resto del país» es el de una ciudad con delivery que alcanza para su oferta y su talla
    function tryCity() {
      var w = state.where;
      if (!w || w.kind !== 'courier' || !t.courier_try_city || !t.courier_try_city_button) return null;
      var units = cfg.offers[state.offer].units, vid = sizeId();
      // (sin su estado, el nombre: en la tienda se llaman igual, «Carabobo»)
      return cfg.cities.filter(function (x) { return (x.state || x.name) === w.state && enough(x.stock, units, vid); })[0] || null;
    }
    // Primero las agencias de su estado; las demás, por estado, si pide verlas (o si en su estado no hay)
    function fillOffices(list) {
      var d = dest();
      var where = d && d.kind === 'courier' ? d.state : null;
      c.filledFor = where;
      var local = list.filter(function (o) { return o.state === where; });
      // 2B: la agencia que tenía guardada (volvió del banco); si es de otro estado, se ven todas
      var pending = c.pendingOffice;
      c.pendingOffice = null;
      var all = c.showAll || !local.length || (!!pending && !local.some(function (o) { return String(o.id) === pending; }));
      if (all && pending) c.showAll = true;
      var before = pending || c.office.value;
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
      showAddress();
      officeView();
      if (state.stage === 2) paySummary();
    }
    // Nunca «Agotado»: mientras no diga su estado, la oficina no sale (primero su estado, después las de ahí)
    function officeView() {
      if (!never()) return;
      var wait = !c.stateRow.hidden && !c.state.value;
      c.officeRow.hidden = wait || !state.company || c.missing;
      c.textRow.hidden = wait || !state.company || !c.missing;
      c.links.hidden = wait || !state.company;
      c.hint.hidden = wait || !c.hint.textContent || c.missing;
      if (wait) c.addr.hidden = true; else showAddress();
    }
    function showAddress() {
      var o = (c.offices[state.company] || []).filter(function (x) { return String(x.id) === c.office.value; })[0];
      var address = o ? String(o.address || '').replace(/\.+$/, '') : '';
      var place = o ? (o.city || o.state) : '';
      c.addr.textContent = o ? (address && place && address.toUpperCase().slice(-place.length) === place.toUpperCase() ? address : [address, place].filter(Boolean).join(', ')) : '';
      c.addr.hidden = !o || c.missing;
    }
    // auto: lo puso la página (la lista no cargó), no él: se quita solo cuando cargue
    function setMissing(on, quiet, auto) {
      c.missing = on;
      c.missingAuto = !!(on && auto);
      c.officeRow.hidden = on;
      c.hint.hidden = on;
      c.textRow.hidden = !on;
      c.allBtn.hidden = on || c.showAll;
      c.missingBtn.textContent = on ? t.courier_office_placeholder : t.courier_office_missing;
      showAddress();
      officeView();
      if (on && !quiet) c.officeText.focus();
    }

    // El pago móvil: la cuenta del día, el monto exacto y la foto del comprobante (va donde haga falta)
    var pm = null;
    // 2B: el monto va primero y grande (es lo que copia para pagar); debajo, si cambió después de subir la foto, el aviso del B3.
    // En 2 pasos se suman los 3 pasos para pagar y el teléfono desde donde pagó (con «Es mi mismo WhatsApp»)
    if (pay.prepaid || courierCfg || never()) {
      pm = { box: el('div', { class: 'nvf-pm', hidden: true, 'data-field': 'receipt' }) };
      // «Profesional»: su título y los datos en un recuadro; en el de siempre, todo suelto en el mismo de siempre
      if (pro) pm.box.appendChild(el('div', { class: 'nvf-h', text: '1. ' + t.pm_title }));
      pm.data = pro ? pm.box.appendChild(el('div', { class: 'nvf-data', 'data-ready': '0' })) : pm.box;
      // «Copiar todos los datos» (la marca, 22/12/2026): sale cuando ya cargó la cuenta (showAccount)
      pm.allText = el('span', { text: t.copy_all });
      pm.all = pm.data.appendChild(el('button', { type: 'button', class: 'nvf-copy-all', hidden: true }, [icon('copy'), pm.allText]));
      pm.all._face = pm.allText;
      pm.all.addEventListener('click', function () { if (state.account) copy(allData(), pm.all, [t.copy_all, t.pm_copied], pm.said); });
      pm.amount = el('b');
      pm.amountCopy = copyButton(t.pm_amount);
      pm.data.appendChild(el('div', { class: 'nvf-pm-row nvf-pm-amount' }, [el('span', null, [el('small', { text: t.pm_amount }), pm.amount]), pm.amountCopy]));
      pm.amountCopy.addEventListener('click', function () { copy(amountToCopy(), pm.amountCopy, [t.pm_copy, t.pm_copied], pm.said); });
      // lo que oye el lector de pantalla al copiar y, si el navegador no deja, el aviso (los datos siguen a la vista)
      pm.heard = el('div', { class: 'nvf-sr', role: 'status' });
      pm.noCopy = el('div', { class: 'nvf-pm-alert', role: 'alert', hidden: true });
      pm.said = function (good, button) {
        pm.heard.textContent = good ? t.pm_copied : '';
        if (good === null) return;
        // (revisión) justo debajo de lo que tocó: más abajo no lo veía
        if (!good && button) { var at = button === pm.all ? button : button.parentNode; at.parentNode.insertBefore(pm.noCopy, at.nextSibling); }
        pm.noCopy.textContent = good ? '' : t.copy_failed || '';
        pm.noCopy.hidden = good || !t.copy_failed;
      };
      if (!pro) { pm.box.appendChild(pm.heard); pm.box.appendChild(pm.noCopy); }
      pm.changed = pm.box.appendChild(el('div', { class: 'nvf-pm-alert', role: 'alert', hidden: true })); // el B3
      pm.moved = pm.box.appendChild(el('div', { class: 'nvf-pm-alert', role: 'status', hidden: true })); // volvió y el monto ya es otro
      if (!pro) pm.box.appendChild(el('div', { class: 'nvf-pm-title', text: t.pm_title }));
      pm.rows = pm.data.appendChild(el('div', null, [el('div', { class: 'nvf-pm-note', text: t.pm_loading })]));
      if (pro) {
        pm.box.appendChild(pm.heard);
        pm.box.appendChild(pm.noCopy);
        if (keepsData) pm.box.appendChild(el('div', { class: 'nvf-pm-note', text: t.pay_step_2 })); // «Vuelve a esta página: tus datos quedan guardados…»
        sep(pm.box);
        pm.box.appendChild(el('div', { class: 'nvf-h', text: '2. ' + t.pro_photo_title }));
      } else if (twoReady) {
        pm.steps = pm.box.appendChild(el('ol', { class: 'nvf-pm-steps', hidden: true }, [el('li', { text: t.pay_step_1 }),
          keepsData ? el('li', { text: t.pay_step_2 }) : null, el('li', { text: t.pay_step_3 })]));
      }
      pm.file = el('input', { type: 'file', accept: 'image/*', name: 'receipt', 'aria-describedby': 'nvf-receipt-err' }); // se llama como se ve: «Subir foto…», «Cambiar foto»
      pm.uploadText = el('span', { text: t.receipt_button });
      pm.upload = pm.box.appendChild(el('label', { class: 'nvf-upload' }, [pm.file, el('span', { 'aria-hidden': 'true', html: ICONS.camera }),
        pro ? el('span', null, [pm.uploadText, el('small', { text: t.pro_photo_note })]) : pm.uploadText]));
      pm.preview = pm.box.appendChild(el('div', { class: 'nvf-preview', hidden: true }));
      pm.err = pm.box.appendChild(el('div', { class: 'nvf-err', id: 'nvf-receipt-err', role: 'alert' }));
      // La foto no era un comprobante (dueño, 28/12/2026): desde la segunda, su pedido con una asesora
      pm.help = pm.box.appendChild(el('div', { class: 'nvf-notice nvf-help', role: 'status', hidden: true }));
      pm.note = pm.box.appendChild(el('div', { class: 'nvf-pm-note', text: t.receipt_note }));
      if (pro) pm.note.hidden = true; // va debajo de «Confirmar mi pedido» (payNoteBelow)
      pm.file.addEventListener('change', function () {
        var file = pm.file.files && pm.file.files[0];
        touched('receipt');
        if (!file) return;
        pm.uploadText.textContent = t.receipt_loading || t.pm_loading;
        pm.heard.textContent = '';
        var paidNow = totals().total; // el B3: lo que pagó es lo de este momento (no lo de cuando termine la revisión)
        var turn = pm.turn = (pm.turn || 0) + 1; // eligió otra foto mientras se miraba esta: manda la última
        pm.wait = t.receipt_loading || t.pm_loading;
        pm.busy = true; // 2B (revisión): mientras se achica, «Confirmar» espera (no dice que falta la foto)
        compress(file, function (data) {
          if (turn !== pm.turn) return;
          if (!data) { pm.busy = false; once('pago:foto_mala'); } // M1a (G4)
          // 2B: si no es una foto que el teléfono pueda abrir (un PDF) o sigue pesando mucho, se dice; la foto que ya tenía se queda
          if (!data) {
            pm.uploadText.textContent = state.receipt ? t.receipt_change : t.receipt_button;
            bad('receipt', t.error_receipt_file || t.error_receipt);
            try { pm.file.value = ''; } catch (e) { /* nada */ }
            return;
          }
          pm.wait = pm.uploadText.textContent = t.receipt_checking || pm.wait;
          checkPhoto(data, function (good) {
          if (turn !== pm.turn) return;
          pm.busy = false;
          if (!good) { notReceipt(); return; }
          once('pago:foto_ok'); // M1a (G4)
          pm.help.hidden = true;
          state.receipt = data;
          state.paid = paidNow;
          state.helped = false;
          if (state.stage === 2) paso2('foto'); // 2C
          pm.uploadText.textContent = t.receipt_change;
          pm.preview.innerHTML = '';
          pm.preview.appendChild(el('img', { src: data, alt: t.receipt_label }));
          pm.preview.appendChild(el('span', { text: '✓ ' + t.receipt_label }));
          pm.upload.classList.remove('is-bad');
          pm.err.classList.remove('is-on');
          pm.preview.hidden = false;
          pm.heard.textContent = t.receipt_ready || ''; // el lector de pantalla
          pm.moved.hidden = true;
          if (p2 && p2.hello) p2.hello.hidden = true; // «Qué bueno que volviste…»: ya la subió
          msg.textContent = '';
          syncExtra(); // la venta extra ya no cambia el monto que pagó
          update();
          });
        });
      });
      // El teléfono desde donde hizo el pago móvil (2B): obligatorio en 2 pasos, con el atajo «Es mi mismo WhatsApp»
      if (twoReady) {
        f.payer = el('input', { name: 'payer_phone', type: 'tel', inputmode: 'tel', autocomplete: 'off', placeholder: t.payer_phone_placeholder, maxlength: '20' });
        // marcado de entrada, como en el dibujo de la ficha (menos que escribir); sin ícono: el de WhatsApp haría creer que es otro
        pm.same = el('input', { type: 'checkbox', name: 'payer_same', checked: true });
        pm.payerRow = row('payer_phone', t.payer_phone_label, null, f.payer, true);
        pm.payerRow.appendChild(el('label', { class: 'nvf-same' }, [pm.same, el('span', { text: t.payer_phone_same })]));
        pm.payerRow.hidden = true;
        pm.box.insertBefore(pm.payerRow, pm.note);
        pm.same.addEventListener('change', function () {
          f.payer.value = pm.same.checked ? f.phone.value.trim() : '';
          clearBad('payer_phone');
          if (!pm.same.checked) f.payer.focus();
        });
        f.payer.addEventListener('input', function () { if (pm.same.checked && f.payer.value.trim() !== f.phone.value.trim()) pm.same.checked = false; });
        // la frase de confianza, con su candado (la misma de siempre: «Nuestro equipo valida cada pago…»)
        pm.note.className = 'nvf-pm-note nvf-trust';
        pm.note.textContent = '';
        pm.note.appendChild(el('span', { 'aria-hidden': 'true', html: ICONS.lock }));
        pm.note.appendChild(el('span', { text: t.receipt_note }));
      }
    }
    // La foto del comprobante, al subirla: el servidor dice si claramente no es un comprobante. Con cualquier otra cosa (la duda, sin
    // red, tarda más de 12 segundos, un servidor de antes) sigue como siempre: al enviar, el servidor la mira otra vez
    function checkPhoto(data, cb) {
      if (PREVIEW || !cfg.pay || !cfg.pay.check_receipt) { cb(true); return; }
      var over = false;
      var end = function (good) { if (over) return; over = true; clearTimeout(timer); cb(good); };
      var ctrl = window.AbortController ? new AbortController() : null;
      var timer = setTimeout(function () { end(true); if (ctrl) ctrl.abort(); }, 12000);
      try {
        fetch(BASE + '/tienda/comprobante', { method: 'POST', body: JSON.stringify({ p: P, receipt: data, hp: hp.value, ts: cfg.ts, sig: cfg.sig }),
          headers: { 'Content-Type': 'text/plain' }, signal: ctrl ? ctrl.signal : undefined })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (j) { return !(j && j.receipt === false); }, function () { return true; })
          .then(end);
      } catch (e) { end(true); }
    }
    // No es un comprobante: se le dice y no se usa (la buena que ya tenía se queda). Desde la segunda, «Hacer mi pedido con una asesora»
    function notReceipt() {
      once('pago:foto_no');
      pm.refused = (pm.refused || 0) + 1;
      pm.refusedTs = cfg.ts; // la firma con que el servidor lo recuerda (después de un día abierta, la página la renueva)
      pm.refusedSig = cfg.sig;
      pm.uploadText.textContent = state.receipt ? t.receipt_change : t.receipt_button;
      bad('receipt', t.error_not_receipt || t.error_receipt);
      try { pm.file.value = ''; } catch (e) { /* nada */ }
      msg.textContent = '';
      if (pm.refused < 2 || state.receipt || !t.pay_help_button) return;
      pm.help.textContent = '';
      pm.help.appendChild(el('div', { text: t.pay_help }));
      var ask = pm.help.appendChild(el('button', { type: 'button', class: 'nvf-contact', text: t.pay_help_button }));
      ask.addEventListener('click', askHelp);
      pm.help.hidden = false;
      chatLater(); // el botón «¿Dudas?» no lo tapa
    }
    function loadAccount() {
      if (state.account || pm.loading) return;
      // La vista previa del panel: datos de muestra (con el formulario apagado, la cuenta del día no se puede pedir)
      if (PREVIEW) {
        state.account = { id: null, details: [{ label: 'Banco', value: '0102 · Banco de Venezuela' }, { label: 'Teléfono', value: '0414-000-0000' },
          { label: 'Cédula', value: 'V-00.000.000' }] };
        pm.rows.textContent = '';
        showAccount(state.account);
        pm.rows.appendChild(el('div', { class: 'nvf-pm-note', text: 'Vista previa: son datos de muestra. En tu landing sale la cuenta del día.' }));
        return;
      }
      pm.loading = true;
      fetch(BASE + '/tienda/pago?p=' + encodeURIComponent(P)).then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          pm.loading = false;
          // M1a: pago:sin_cuenta (y en el paso 2, paso2:sin_cuenta) no se cuentan aquí: puede cargar en el siguiente intento (ver
          // noAccount)
          if (!j || !j.account) return accountFailed();
          accountBack();
          state.account = j.account;
          showAccount(j.account);
          sawAccount();
        })
        .catch(function () { if (!state.account) accountFailed(); });
    }
    // La cuenta no cargó: lo dice, con «Intentar de nuevo»; la primera vez lo intenta sola a los 3 segundos y, a la segunda, el
    // WhatsApp (sin decir que pagó: contactMessage)
    function accountFailed() {
      pm.loading = false;
      pm.failed = true;
      pm.tries = (pm.tries || 0) + 1;
      if (!pm.fail) {
        pm.failText = el('div', { class: 'nvf-pm-note', role: 'status' });
        pm.fail = el('div', { class: 'nvf-pm-fail' }, [pm.failText]);
        if (t.pm_retry) {
          pm.retry = pm.fail.appendChild(el('button', { type: 'button', class: 'nvf-link', text: t.pm_retry }));
          pm.retry.addEventListener('click', function () { if (pm.loading) return; pm.failText.textContent = t.pm_loading; loadAccount(); });
        }
        pm.rows.innerHTML = '';
        pm.rows.appendChild(pm.fail);
      }
      if (pm.failText.textContent !== t.pm_error) pm.failText.textContent = t.pm_error;
      if (msg.textContent === t.pm_loading) msg.textContent = t.pm_error; // tocó «Confirmar» mientras cargaba
      if (pm.tries === 1) setTimeout(function () { if (root === form && pmOnView()) loadAccount(); }, 3000);
      else if (pmOnView()) { pm.helped = true; showContact(); }
    }
    // Cargó: se va el aviso y, si el WhatsApp solo salió por esto, también
    function accountBack() {
      pm.rows.innerHTML = '';
      if (msg.textContent === t.pm_error || msg.textContent === t.pm_loading) msg.textContent = '';
      if (!pm.fail) return;
      pm.fail = null;
      if (pm.helped && !fails && !paidElsewhere() && contactBox) contactBox.hidden = true;
      pm.helped = false;
    }
    function showAccount(account) {
      account.details.forEach(function (d) {
        var b = copyButton(d.label);
        b.addEventListener('click', function () { copy(d.value, b, [t.pm_copy, t.pm_copied], pm.said); });
        pm.rows.appendChild(el('div', { class: 'nvf-pm-row' }, [el('span', null, [el('small', { text: d.label }), el('b', { text: d.value })]), b]));
      });
      pm.all.hidden = !t.copy_all; // (recién publicado, sin su texto no sale)
      if (pro) pm.data.setAttribute('data-ready', '1');
    }
    // El «Copiar» de un dato; en «Profesional», con su dibujo (que se queda cuando dice «Copiado»)
    function copyButton(what) {
      var b = el('button', { type: 'button', class: 'nvf-copy', 'aria-label': t.pm_copy + ' ' + what });
      if (!pro) { b.textContent = t.pm_copy; return b; }
      b.appendChild(icon('copy'));
      b._face = b.appendChild(el('span', { text: t.pm_copy }));
      return b;
    }
    function amountToCopy() { return String(totals().total || ''); }
    // Todo lo del pago móvil para pegarlo en un chat o en las notas: cada dato en su línea y el monto como lo copia su botón
    function allData() {
      var lines = ['Pago móvil'].concat(state.account.details.map(function (d) { return d.label + ': ' + d.value; }));
      if (amountToCopy()) lines.push('Monto: ' + amountToCopy());
      return lines.join('\n');
    }
    function productName(o) { return (cfg.product && cfg.product.name) || o.title; }
    function times(name, n) { return name + '\u00a0×\u00a0' + n; } // «Cervimax × 1», sin que el número se vaya solo a otra línea
    function sizeTitle() {
      var v = size && size.value ? cfg.variants.filter(function (x) { return String(x.id) === size.value; })[0] : null;
      return v ? ', talla ' + v.title : '';
    }

    /* ---------- «Qué pasa después» (la marca, 22/12/2026) ---------- */
    // rows: [[título, detalle], …]; done: el primero ya pasó
    function stepList(rows, done) {
      return el('ol', { class: 'nvf-next-list' }, rows.map(function (x, i) {
        return el('li', { class: done && !i ? 'is-done' : '' }, [el('b', { text: x[0] }), done && !i ? el('span', { class: 'nvf-sr', text: '(listo) ' }) : null, x[1] ? el('span', { text: x[1] }) : null]);
      }));
    }
    // Quien pagó: a domicilio se lo llevamos; por encomienda lo retira en la oficina de la empresa que eligió
    function arrives() {
      return kind() === 'courier' ? [fill(t.next_courier, { empresa: state.company || t.place_courier }), t.next_courier_note] : [t.next_home, sawOther() ? '' : t.next_home_note];
    }
    // (revisión) Volvió del banco y el monto ya era otro: no sabemos cuál pagó. No se le dice cuánto pagó ni que no paga nada más
    function sawOther() { return typeof state.seen === 'number' && state.seen !== totals().total; }
    function checks(title, note) { return [title, sawOther() && t.next_check_moved ? t.next_check_moved : note]; }
    function nextSteps() {
      if (!p2 || !p2.next) return;
      var last = arrives();
      if (p2.next._last === last.join()) return; // solo si cambia (el lector de pantalla)
      p2.next._last = last.join();
      if (p2.next.lastChild !== p2.next.firstChild) p2.next.removeChild(p2.next.lastChild);
      p2.next.appendChild(stepList([[t.next_receipt, t.next_receipt_note], checks(t.next_check, t.next_check_note), last], false));
    }
    // En «gracias», con el primero ya hecho. Con una asesora o en un pedido repetido no sale: ya lo dice su texto. Al recibir, sin
    // decir nunca si hay o no en su ciudad
    function doneSteps(res, paid, advisor, preview, again) {
      if (again || advisor || typeof t.done_receipt !== 'string') return null;
      if (paid) {
        return stepList([[t.done_receipt, sawOther() ? '' : fill(t.done_receipt_note, { monto: bs(totals().total) })],
          pro && !res.after_hours ? checks(t.pro_thanks_check, t.pro_thanks_check_note) : checks(t.next_check, t.next_check_note), arrives()], true);
      }
      return stepList([[t.done_order, fill(t.done_order_note, { pedido: res.order })]].concat(res.whatsapp || preview ? [[t.done_confirm, t.done_confirm_note]] : [],
        [[t.next_home, t.done_home_note]]), true);
    }

    // Paso: confirmar (el resumen y el botón)
    var confirmStep = step(t.step_confirm);
    // 2B: «Realiza tu pago». Lo de su pedido (con «Cambiar mis datos») y el recuadro del pago, que se muda aquí. Solo se ve en el
    // paso 2; lo del paso 1 queda escrito y escondido
    var p2 = null;
    if (twoReady && pm) {
      p2 = form.appendChild(el('div', { class: 'nvf-pay2 nvf-p2keep', hidden: true, tabindex: '-1', role: 'region', 'aria-label': t.step_pay }));
      if (pro) { p2.appendChild(el('div', { class: 'nvf-p2-title', text: t.step_pay })); sep(p2); }
      // volvió del banco con la página recargada: que no pague dos veces (showPay; se va al subir la foto)
      if (t.pay_back) p2.hello = p2.appendChild(el('div', { class: 'nvf-notice nvf-notice-ok', role: 'status', hidden: true, text: t.pay_back }));
      p2.sum = p2.appendChild(el('div', { class: 'nvf-p2-sum' }));
      p2.what = p2.sum.appendChild(el('div'));
      if (pro) p2.what.hidden = true; // lo dice la primera línea de la cuenta
      // La cuenta (la marca, 22/12/2026: «está mostrando un monto distinto»): de dónde sale el total, con los números de totals()
      p2.acct = el('div', { class: 'nvf-acct' });
      p2.lines = ['item', 'express', 'extra', 'total'].map(function (k) {
        var n = p2.acct.appendChild(el('div', { class: k === 'total' ? 'nvf-acct-total' : '' }, [el('span'), el('b')]));
        return { node: n, label: n.firstChild, value: n.lastChild };
      });
      if (pro) {
        p2.sum.appendChild(p2.acct);
        [pm.changed, pm.moved].forEach(function (n) { p2.sum.appendChild(n); }); // el monto cambió: se dice al lado del total
      }
      p2.where = p2.sum.appendChild(el('div', { class: 'nvf-p2-where' }));
      if (!pro) p2.sum.appendChild(p2.acct);
      p2.back = p2.sum.appendChild(el('button', { type: 'button', class: 'nvf-link' }, [pro ? null : el('span', { 'aria-hidden': 'true', text: '« ' }), t.back_button]));
      p2.back.addEventListener('click', function () { if (state.stage === 2) paso2('cambiar_datos'); leavePay(); });
      p2.maybe = p2.appendChild(el('div', { class: 'nvf-notice', role: 'status', hidden: true })); // «Puede que tu pedido ya haya entrado»
      sep(p2);
      p2.pmSlot = p2.appendChild(el('div'));
      // Antes de «Confirmar»: qué pasa cuando suba su comprobante
      if (typeof t.next_title === 'string') p2.next = p2.appendChild(el('div', { class: 'nvf-next' }, [el('div', { class: 'nvf-next-title', text: t.next_title })]));
    }
    sep();
    var sub = el('b'), exp = el('b'), total = el('b'), shipLabel = el('span', { text: t.delivery });
    var expRow = el('div', null, ['Delivery Express', exp]);
    var subName = null; // «Profesional»: el producto y cuántos, en vez de «Subtotal»
    var xSum = el('b');
    var xRow = el('div', null, [pro && cfg.extra ? el('span', { text: times(cfg.extra.name, cfg.extra.units) }) : t.extra_sum, xSum]);
    form.appendChild(el('div', { class: 'nvf-sum' }, [
      el('div', null, [pro ? (subName = el('span')) : t.subtotal, sub]), el('div', null, [shipLabel, el('b', { text: t.shipping_price })]), expRow, xRow,
      el('div', { class: 'nvf-total' }, [t.total, total])
    ]));
    // 2B: ya subió la foto de su pago y ahora eligió pagar al recibir (o con una asesora): se le dice
    var paidNote = form.appendChild(el('div', { class: 'nvf-notice', role: 'status', hidden: true }));
    // Nunca «Agotado»: al confirmar cambió cómo le llega: el aviso, arriba del recuadro al que se lo lleva (stockMoved). Sin role: el
    // lector de pantalla ya lee el mismo texto debajo del botón
    var movedNote = never() ? el('div', { class: 'nvf-notice', hidden: true }) : null;
    var btnTotal = el('span');
    var btnLabel = document.createTextNode(t.button + ' · ');
    var btnNote = el('small', { text: t.button_note });
    var btn = el('button', { type: 'submit', class: 'nvf-btn nvf-p2keep' }, [el('span', null, [el('b', null, [btnLabel, btnTotal]), btnNote]),
      pro ? null : el('span', { 'aria-hidden': 'true', html: '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg>' })]);
    var btnLock = pro ? btn.insertBefore(icon('lock'), btn.firstChild) : null; // el candado, en «Confirmar mi pedido» del pago
    form.appendChild(btn);
    // 2B: debajo de «CONTINUAR AL PAGO»: «En el siguiente paso ves los datos para pagar. Aún no se te cobra nada.»
    var contNote = pro ? el('li', { hidden: true }, [icon('check'), el('span', { text: t.continue_note })])
      : form.appendChild(el('div', { class: 'nvf-cont-note', hidden: true, text: t.continue_note || '' }));
    var msg = el('div', { class: 'nvf-msg nvf-p2keep', role: 'alert' });
    form.appendChild(msg);
    // «Profesional»: lo que da confianza, con un ✓ cada cosa (la garantía, solo si el dueño la escribió); y en el paso 2, la frase de
    // siempre de quién valida el pago
    var payNoteBelow = pro ? form.appendChild(el('div', { class: 'nvf-under nvf-p2keep', hidden: true, text: t.receipt_note })) : null;
    if (pro) {
      form.appendChild(el('ul', { class: 'nvf-checks nvf-p2keep' }, [contNote].concat([t.pro_guarantee, t.footnote].filter(Boolean).map(function (x) {
        return el('li', null, [icon('check'), el('span', { text: x })]);
      }))));
    } else {
      form.appendChild(el('div', { class: 'nvf-foot nvf-p2keep', text: t.footnote }));
    }

    // El aviso junto al botón era de lo que tenía antes: al cambiar el lugar, la oferta, la talla o cómo paga, se borra (con el pedido
    // en camino, no: dice cómo va). «Puede que tu pedido ya haya entrado» se queda: sigue siendo verdad
    function oldNews() {
      if (state.sending || state.checking || (msg.textContent && msg.textContent === t.pay_maybe_sent && maybeSent())) return;
      msg.textContent = '';
    }
    f.where.addEventListener('change', function () { oldNews(); if (String(f.where.value).indexOf('x:') === 0) soldWhere(); else pickWhere(); });
    // auto: lo eligió la página (su lugar recuperado con «Terminar mi pedido»), no el cliente: no cuenta lugar:*
    function pickWhere(auto) {
      var v = f.where.value;
      if (!v) state.where = null;
      else if (v.charAt(0) === 'c') state.where = { kind: 'cod', id: Number(v.slice(2)), name: f.where.options[f.where.selectedIndex].text };
      else state.where = { kind: 'courier', state: v.slice(2) };
      if (never()) { cause = 'where'; refreshStock(); } // nunca «Agotado»: cómo le llega depende también de su oferta y su talla
      if (state.where && auto !== true) once('lugar:' + place(kind())); // M1a (G4)
      if (never()) { update(); return; } // la forma de pago y las oficinas las lleva follow()
      // a domicilio se paga al recibir o ahora; por encomienda, ahora o con una asesora
      if (state.where && state.where.kind === 'cod' && state.payment === 'asesora') state.payment = 'cod';
      if (state.where && state.where.kind === 'courier' && state.payment === 'cod') state.payment = 'pago_movil';
      inheritedNow(); // M1a (G4): de la encomienda a domicilio con el pago móvil que quedó marcado
      if (state.where && state.where.kind === 'courier' && state.company && c.offices[state.company]) { c.showAll = false; fillOffices(c.offices[state.company]); }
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
    // 2B: también se le quita el «inválido» al campo (si no, al corregirlo y volver a enviar, el cursor iba a ese campo y no al que falta)
    function clearErr(box, err) {
      box.classList.remove('is-bad');
      err.classList.remove('is-on');
      var input = box.querySelector('input,select');
      if (input) input.removeAttribute('aria-invalid');
    }
    // Revisión en pantalla (16/12/2026): borra el aviso de un campo (el de la talla agotada en el lugar de antes)
    function clearBad(key) {
      var r = form.querySelector('[data-field="' + key + '"]');
      if (!r || !r._box) return;
      clearErr(r._box, r._err);
      var input = r.querySelector('input,select');
      if (input) input.removeAttribute('aria-invalid');
    }
    // Qué escribir en cada campo cuando el servidor no lo acepta (sin su texto nuevo, el de antes)
    function fieldText(k) {
      return ({ size: t.error_size, name: t.error_name, address: t.error_address, phone: t.error_phone, receipt: t.error_receipt, payer_phone: t.error_payer_phone,
        id_number: t.error_id, office: t.error_office, company: t.error_company || t.error_office, city: t.error_where, where: t.error_where,
        state: c.stateRow && !c.stateRow.hidden ? t.error_state || t.error_where : t.error_where })[k] || t.error_required;
    }
    // .242: dice si lo pudo marcar (un campo que el formulario no tiene, como la oferta, no se puede)
    function bad(key, text) {
      if (key === 'receipt' && pm) {
        pm.upload.classList.add('is-bad');
        pm.err.textContent = text;
        pm.err.classList.add('is-on');
        return true;
      }
      if (key === 'company' && courierBox) { companyBad(text); return true; }
      if (key === 'pay') {
        msg.textContent = text;
        return true;
      }
      if (key === 'city' || (key === 'state' && !(c.stateRow && !c.stateRow.hidden))) key = 'where';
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
    // 2C: el paso 2 («Realiza tu pago»), cada contador una vez por página. Son detalle EXTRA: el G4 del M1a (pago:*, envio:*)
    // sigue prendido también en 2 pasos y el «antes y después» compara el G4 con el G4 (pago:ahora con pago:ahora; decidido el
    // 21/12/2026 al unir las ramas). En una página de 2 pasos: paso2:foto = pago:foto_ok, paso2:confirmo:<lugar> =
    // envio:ahora:<lugar> y paso2:sin_cuenta = pago:sin_cuenta (los dos en noAccount). NO son iguales: paso2:continuar (pasó la
    // revisión del paso 1, en cualquier lugar) ≠ pago:ahora (tocó «Pagar ahora», solo a domicilio); paso2:llego − paso2:sin_cuenta
    // se parece a pago:vio_datos pero no es lo mismo; paso2:confirmo_sin_pago (llegó al paso 2) ≠ envio:al_recibir_tras_ahora
    // (tuvo «Pagar ahora» a domicilio). Ojo: en 2 pasos la cuenta carga recién en el paso 2, así que pago:vio_datos ahí quiere
    // decir «llegó al paso 2 y vio la cuenta». La lista completa y lo que quiere decir cada uno: StorefrontController::EVENTS y
    // ::MEASURE (un tipo que no está ahí se tira sin aviso)
    var paso2Seen = {};
    function paso2(what) {
      if (paso2Seen[what]) return;
      paso2Seen[what] = true;
      track('paso2:' + what);
    }
    function paso2Place() { return kind() === 'courier' ? 'encomienda' : 'domicilio'; }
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
    // Cómo le llega: 'cod' (a domicilio) o 'courier' (por encomienda). Con nunca «Agotado», una ciudad con delivery puede ir por
    // encomienda (dest); si no, es el lugar que eligió
    function kind() { var d = dest(); return d ? d.kind : null; }
    function sizeId() { return size && size.value ? Number(size.value) : null; }
    function cityOf(id) { return cfg.cities.filter(function (x) { return x.id === id; })[0]; }
    // La entrega que aceptó al pasar al pago (held), para esa oferta y esa talla en ese lugar: pudo haber pagado así. Si vuelve del
    // banco y el stock ya es otro, no se le cambia (el servidor deja entrar lo pagado, y una encomienda aceptada sigue valiendo)
    function heldBy(units, vid) {
      var h = state.held;
      return h && f.where.value === h.place && units === h.units && vid === h.variant ? h.by : null;
    }
    // La regla de StorefrontRules::deliveryMode, para la ciudad con delivery elegida: 'home', 'courier' o 'home_no_stock' (null: sin
    // ciudad, o con lo de antes)
    function goesBy() {
      var w = state.where;
      if (!never() || !w || w.kind !== 'cod') return null;
      var units = cfg.offers[state.offer].units, vid = sizeId();
      var city = cityOf(w.id);
      var by = heldBy(units, vid);
      if (by === 'courier' && courierCfg) return 'courier';
      if (by === 'cod' || !city || enough(city.stock, units, vid)) return 'home';
      return shipped(units, vid) ? 'courier' : 'home_no_stock';
    }
    // ¿Alguna ciudad que manda encomiendas alcanza? (o es la encomienda que ya aceptó, del resto del país)
    function shipped(units, vid) {
      if (!courierCfg) return false;
      if (enough(courierCfg.stock, units, vid)) return true;
      return !!state.where && state.where.kind === 'courier' && heldBy(units, vid) === 'courier';
    }
    // A dónde va hoy: el lugar elegido o, si su ciudad va por encomienda, la encomienda a su estado (from: su ciudad)
    function dest() {
      var w = state.where;
      if (goesBy() !== 'courier') return w;
      var city = cityOf(w.id);
      return { kind: 'courier', state: (city && city.state) || state.states[w.id] || null, from: w.id, name: w.name };
    }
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
      var p = kind() === 'courier' ? courierCfg : cityOf(w.id);
      return !!(p && p.stock_x) && enough(p.stock_x, cfg.offers[state.offer].units, size && size.value ? Number(size.value) : null);
    }
    // Ya subió la foto de su pago móvil: la casilla ya no cambia el monto que pagó (revisión de la 2B: antes podía marcarla
    // después de pagar y el monto subía sin avisarle). Si vuelve a «al recibir», se suelta
    function extraLocked() { return paying() === 'pago_movil' && !!state.receipt && !amountChanged(); } // si la tocó mientras se revisaba la foto, puede volver a lo que pagó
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
      if (kind() === 'courier') return pay.advisor && (state.payment === 'asesora' || pay.no_courier) ? 'asesora' : 'pago_movil';
      return state.payment === 'pago_movil' && pay.prepaid && canPayNow() ? 'pago_movil' : 'cod';
    }
    // .242 (negocio-1): «Pagar ahora» se ofrece donde hay stock. Si ya subió la foto de su pago móvil, se queda aunque
    // después cambie a una oferta, talla o ciudad sin stock (producto en testeo): ya pagó, así que no se manda «al recibir» sin
    // su foto (la agencia le cobraría otra vez); entra pagado y la vendedora ve que se agotó (ofrécele esperar o devuélvele el pago)
    // (unión, revisión del envío) Lo mismo si ya vio la cuenta (reached): pudo haber pagado. Al volver del banco con la página
    // recargada no hay foto (no se guarda) y, si mientras tanto se agotó, sin esto quedaba «al recibir» sin avisarle (la agencia
    // le cobraría otra vez). El servidor deja entrar el pago por adelantado agotado, con el aviso para la vendedora
    // Nunca «Agotado» (dueño, 22/12/2026): ahora todas las ciudades, ofertas y tallas se pueden elegir, así que haber visto la cuenta
    // solo vale para la entrega que aceptó al verla (held). Si después elige algo que no hay en ninguna parte, eso no se paga antes
    function canPayNow() { return PREVIEW_PAY || stocked() || mayHavePaid(); }
    function mayHavePaid() {
      return !!state.receipt || (never() ? heldBy(cfg.offers[state.offer].units, sizeId()) !== null : state.reached);
    }
    // Nunca «Agotado»: ya vio la cuenta (o subió su foto) y lo que eligió ahora solo se paga al recibir. Si ya pagó, la agencia le
    // cobraría otra vez: se le dice, ve el WhatsApp y el primer toque del botón no lo envía (seenKey: ya lo leyó para eso)
    function paidElsewhere() {
      return never() && !PREVIEW && (state.reached || !!state.receipt) && kind() === 'cod' && paying() === 'cod' && !(pay.prepaid && canPayNow());
    }
    var paidShown = false, seenKey = null;
    function choiceKey() { return [f.where.value, cfg.offers[state.offer].units, sizeId()].join('|'); }
    function paidElsewhereNow() {
      var on = paidElsewhere();
      if (on && !paidShown) showContact();
      else if (!on && paidShown && contactBox && !fails) contactBox.hidden = true;
      if (!on && t.pay_seen && msg.textContent.indexOf(t.pay_seen) >= 0) msg.textContent = ''; // volvió a lo que se paga antes: ese aviso ya no es verdad
      paidShown = on;
      return on;
    }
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
      markOffers(h, vid, ok, before);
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
    // Las ofertas de su lugar: en gris las que no alcanzan (ok), la que queda elegida y, si no es la suya, el aviso (h: su lugar,
    // vid: su talla, before: la que veía elegida)
    function markOffers(h, vid, ok, before) {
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
    }
    // Nunca «Agotado»: todas las ciudades con delivery y, si se puede enviar, el resto del país. En una ciudad (o sin lugar), todas
    // las ofertas y las tallas: ninguna en gris. En el resto del país, lo que se puede enviar (ofertas por ciudad, regla 90): la
    // oferta que no, en gris; la talla que no, no sale
    function refreshNever() {
      var before = state.offer;
      var min = minUnits();
      var home = cfg.cities.length > 0;
      var ships = !!courierCfg && enough(courierCfg.stock, min, null);
      // volvió del banco con su encomienda ya aceptada al resto del país y ya no hay: sale solo su estado, con su oferta y su talla
      var held = !!courierCfg && !!state.held && state.held.by === 'courier' && state.held.place.charAt(0) === 's';
      var only = ships || !held ? '' : state.held.place;
      if (courierGroup._only !== only) {
        courierGroup._only = only;
        courierGroup.textContent = '';
        STATES.forEach(function (x) { if (!only || only === 's:' + x) courierGroup.appendChild(el('option', { value: 's:' + x, text: x })); });
      }
      fillWhere({ cities: cfg.cities, courier: ships || held }, null);
      var rest = !!state.where && state.where.kind === 'courier';
      var vid = sizeId();
      if (size) {
        var out = function (v) { return (rest || !home) && !shipped(min, v) && !(held && state.held.variant === v); };
        // la que quería y no se podía enviar vuelve sola en un lugar donde sí
        if (!vid && state.sizeWanted) {
          if (!out(state.sizeWanted)) { clearBad('size'); vid = state.sizeWanted; }
        } else if (vid && out(vid)) {
          var gone = cfg.variants.filter(function (v) { return v.id === vid; })[0];
          want(vid, cityNow());
          state.sizeWanted = vid;
          vid = null;
          setTimeout(function () { bad('size', fill(t.size_not_shipped, { talla: gone ? gone.title : '' })); }, 0); // el change de la fila lo limpiaría antes
        }
        fillSizes(cfg.variants.filter(function (v) { return !out(v.id); }), vid);
        // junto al lugar, mientras no elija otra
        var lost = rest && !vid && state.sizeWanted && out(state.sizeWanted) ? cfg.variants.filter(function (v) { return v.id === state.sizeWanted; })[0] : null;
        var lostText = lost ? fill(t.size_not_shipped, { talla: lost.title }) : '';
        if (sizeNote.textContent !== lostText) sizeNote.textContent = lostText;
        sizeNote.hidden = !lost;
      }
      offerNodes.forEach(function (n, i) { n.node.hidden = !home && !held && !shipped(cfg.offers[i].units, null); });
      markOffers(rest ? here() : null, vid, offerNodes.map(function (n, i) { return !n.node.hidden && (!rest || shipped(cfg.offers[i].units, vid)); }), before);
      // lo que quiso y no hay en su ciudad (ni para la oferta más chica) se cuenta en silencio, para el plan de compras
      var city = state.where && !rest ? cityOf(state.where.id) : null;
      if (city && (vid || !size) && !enough(city.stock, min, vid)) want(vid, city.id);
    }
    // Las tallas de la lista (solo se rehace si cambian: rehacerla cierra la lista en el teléfono)
    var sizesNow = null;
    function fillSizes(list, vid) {
      var key = list.map(function (v) { return v.id; }).join();
      if (key !== sizesNow) {
        sizesNow = key;
        while (size.options.length > 1) size.removeChild(size.lastChild);
        list.forEach(function (v) { size.appendChild(el('option', { value: String(v.id), text: v.title })); });
      }
      size.value = vid ? String(vid) : '';
    }
    // Nunca «Agotado»: cambió cómo le llega (de domicilio a encomienda o al revés, por la ciudad, la oferta, la talla o el stock). La
    // forma de pago de cada entrega se recuerda: la encomienda se paga antes y, si vuelve a domicilio, vuelve la que tenía. A quien
    // ya pudo pagar nunca se le quita «pagar ahora» (la agencia le cobraría otra vez)
    function follow() {
      var w = state.where, k = kind();
      if (k && k !== went.kind) {
        var paid = (!!state.receipt || state.reached) && state.payment === 'pago_movil';
        if (k === 'courier') {
          state.homePay = state.payment;
          if (!paid) state.payment = state.awayPay || 'pago_movil';
        } else if (went.kind === 'courier') {
          state.awayPay = state.payment;
          if (!paid) state.payment = state.homePay || 'cod';
        }
      }
      // el aviso, debajo de la oferta y la talla: solo si cambió por lo que tocó (al elegir la ciudad se lo dice el recuadro)
      var same = !!w && w.kind === 'cod' && went.id === w.id;
      if (k !== 'courier' || !same) wayNote.hidden = true;
      else if ((cause === 'offer' || cause === 'size') && (went.kind === 'cod' || !wayNote.hidden)) {
        var v = cfg.variants.filter(function (x) { return x.id === sizeId(); })[0];
        wayNote.textContent = cause === 'size' && v ? fill(t.courier_changed_size, { talla: v.title }) : fill(t.courier_changed_offer, { oferta: cfg.offers[state.offer].title });
        wayNote.hidden = false;
      }
      cause = null;
      if (k) went.kind = k;
      if (w) went.id = w.kind === 'cod' ? w.id : null;
      if (k !== 'courier') return;
      // su estado (si no se sabe el de su ciudad) y las oficinas de ahí
      var d = dest(), city = d.from ? cityOf(d.from) : null;
      c.stateRow.hidden = !(d.from && !(city && city.state));
      if (!c.stateRow.hidden) c.state.value = d.state || '';
      if (state.company && c.offices[state.company] && c.filledFor !== d.state) { c.showAll = false; fillOffices(c.offices[state.company]); }
      officeView();
    }
    // Si lo nuevo falló: nada en gris ni apagado, y esa página sigue como antes
    function clearHere() {
      offerNodes.forEach(function (n) {
        try { n.node.classList.remove('is-off'); n.input.disabled = false; n.off.hidden = true; } catch (e) { /* nada */ }
      });
      try { offerNote.hidden = true; } catch (e) { /* nada */ }
    }
    function refreshStock() {
      if (never()) return refreshNever();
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
      if (never()) { follow(); inheritedNow(); }
      // con una sola empresa no hay nada que elegir
      if (courierBox && !state.company && kind() === 'courier' && c.companyNodes.length === 1) pickCompany(c.companyNodes[0].name);
      offerNodes.forEach(function (n, i) { n.node.classList.toggle('is-on', i === state.offer); n.input.checked = i === state.offer; });
      syncExtra();
      var k = kind();
      var p = paying();
      waitBox.hidden = !!k;
      codBox.hidden = k !== 'cod';
      if (courierBox) courierBox.hidden = k !== 'courier';
      if (k === 'cod') {
        var home = fill(t.cod_notice, { ciudad: state.where.name });
        if (codNotice.textContent !== home) codNotice.textContent = home;
      }
      // el título de siempre dice «paga al recibirlo»: por encomienda no es así
      if (!pro) {
        var title = k === 'courier' && t.title_courier && /recib/i.test(t.title) ? t.title_courier : t.title;
        if (titleNode.textContent !== title) { titleNode.textContent = title; form.setAttribute('aria-label', title); }
      }
      if (k === 'courier') {
        var d = dest();
        var notice = d.from ? fill(t.courier_city_notice, { ciudad: d.name }) : fill(t.courier_notice, { estado: d.state, ciudades: list(codNames) });
        if (c.notice.textContent !== notice) c.notice.textContent = notice; // (solo si cambia: el lector de pantalla lo repite)
        var near = tryCity();
        if (near) c.tryText.textContent = fill(t.courier_try_city, { ciudad: near.name });
        c.tryBox.hidden = !near;
      }
      codPay.concat(courierPay).forEach(function (n) { n.node.classList.toggle('is-on', n.value === p); n.input.checked = n.value === p; });
      // la que el servidor dijo que ya no se puede (payRefused) no sale
      if (codPay.box) codPay.box.hidden = !pay.refused && (!canPayNow() || !pay.prepaid);
      codPay.forEach(function (n) { n.node.hidden = n.value === 'pago_movil' && !!pay.refused; }); // queda a la vista cómo paga ahora
      if (whyBox) whyBox.hidden = !!pay.refused || !canPayNow(); // sin «Pagar ahora» no hay ventajas que contar
      payTitle(codPay);
      courierPay.forEach(function (n) { n.node.hidden = n.value === 'asesora' ? !pay.advisor : !!pay.no_courier; });
      payTitle(courierPay);
      if (codSep) codSep.hidden = !((codPay.box && !codPay.box.hidden) || expBox || (extraBox && !extraBox.hidden));
      if (headline) proHeadline(k);
      if (payNote) payNote.hidden = !(k === 'cod' && state.payment === 'pago_movil' && p === 'cod');
      // 2B: con pago móvil, el pago va en su propio paso; si deja de pagar ahora, vuelve al paso 1 (un solo paso, como siempre)
      var two = twoStep();
      if (!two && state.stage === 2) leavePay(); // (revisión) también saca del historial la entrada del paso 2
      if (pm) {
        var show = p === 'pago_movil' && !!k;
        var slot = two ? p2.pmSlot : k === 'courier' ? courierPmSlot : codPmSlot;
        if (show && pm.box.parentNode !== slot) slot.appendChild(pm.box);
        pm.box.hidden = !show;
        // la cuenta, recién al llegar al paso 2 (después de revisar que su pedido entraría)
        if (show && (!two || state.stage === 2)) loadAccount();
        if (pm.steps) pm.steps.hidden = !two;
        if (pm.payerRow) pm.payerRow.hidden = !two;
        sawAccount(); // M1a (G4): en 2 pasos, solo en el paso 2 (pmOnView)
      }
      if (progress) progress.hidden = !two;
      form.classList.toggle('is-two', !!progress && two); // con el avance arriba, los títulos van sin número (no hay dos «paso 1»)
      confirmStep.hidden = two;
      if (p2) p2.hidden = !(two && state.stage === 2);
      shipLabel.textContent = k === 'courier' ? t.courier_shipping : (!k && t.shipping_start) || t.delivery;
      var x = totals();
      if (subName) subName.textContent = times(productName(x.offer), x.offer.units);
      sub.textContent = bs(x.sub);
      exp.textContent = bs(x.exp);
      expRow.style.display = x.exp ? '' : 'none';
      xSum.textContent = bs(x.extra);
      xRow.style.display = x.extra ? '' : 'none';
      total.textContent = bs(x.total);
      if (pm) pm.amount.textContent = bs(x.total);
      // El B3: si el total cambió después de subir la foto, debajo del monto «pagaste Bs X y ahora son Bs Y» (no deja enviar)
      if (pm) {
        var moved = amountChanged();
        pm.changed.hidden = !moved;
        // (revisión) solo si cambia: un aviso reescrito en cada toque, el lector de pantalla lo repite
        var changedText = moved ? fill(t.pay_amount_changed, { pagado: bs(state.paid), ahora: bs(x.total) }) : '';
        if (pm.changed.textContent !== changedText) pm.changed.textContent = changedText;
        // (revisión) volvió con otro monto y después cambió su pedido: el aviso dice el de ahora, el mismo del total
        if (!pm.moved.hidden) movedText();
      }
      // ya subió la foto de su pago y ahora paga al recibir (o con una asesora): que sepa que esa foto no se enviaría
      // (nunca «Agotado»: si «pagar ahora» no se le ofrece, el aviso no se lo pide)
      var elsewhere = paidElsewhereNow();
      // (si el servidor ya no aceptó su pago, no se le pide volver a esa forma: que no pague otra vez y nos escriba)
      var paidText = (state.payRefused ? paidStop() : elsewhere ? t.pay_seen : t.pay_receipt_kept) || '';
      if (paidNote.textContent !== paidText) paidNote.textContent = paidText;
      paidNote.hidden = !(paidText && (elsewhere || ((state.receipt || state.payRefused) && k && p !== 'pago_movil')));
      if (movedNote) movedNote.hidden = true;
      if (two) paySummary();
      setButton();
    }
    // «Profesional»: la línea debajo del título, que siempre sea cierta: «Delivery gratis. Tú eliges cómo pagar.» solo si puede elegir;
    // si su pedido se paga al recibir, o va por encomienda, lo dice. Si el dueño la dejó vacía, no sale
    function proHeadline(k) {
      var o = cfg.offers[state.offer];
      var home = k ? k === 'cod' : cfg.cities.length > 0;
      var choose = !!pay.prepaid && (k ? canPayNow() : cfg.cities.some(function (x) { return enough(x.stock, o.units, sizeId()); }));
      if (!k && home && !choose && pay.prepaid && never() && courierCfg && enough(courierCfg.stock, o.units, sizeId())) home = false;
      // sin elegir el lugar y pudiendo enviárselo: lo que vale para todos (si el dueño cambió su línea, el servidor manda la suya)
      if (freeStart() && typeof t.pro_sub_start === 'string' && typeof t.pro_sub_start_cities === 'string') {
        var all = cfg.cities.length > 0 && cfg.cities.every(function (x) { return enough(x.stock, o.units, sizeId()); });
        var start = !t.pro_sub ? '' : all ? fill(t.pro_sub_start_cities, { ciudades: list(codNames) }) : t.pro_sub_start;
        if (headline.textContent !== start) headline.textContent = start;
        headline.hidden = !start;
        return;
      }
      var text = !t.pro_sub ? '' : !home ? fill(t.pro_sub_courier, { empresa: courierCfg ? courierCfg.companies.join(' o ') : t.place_courier }) : choose ? t.pro_sub : t.pro_sub_cod;
      if (headline.textContent !== text) headline.textContent = text;
      headline.hidden = !text;
    }
    // Todavía no eligió el lugar y lo que pide se puede enviar: no se sabe cómo paga (ni el botón ni el subtítulo se lo dicen)
    function freeStart() { return !kind() && !!courierCfg && enough(courierCfg.stock, cfg.offers[state.offer].units, sizeId()); }
    // 2B: el pago móvil en 2 pasos (con los textos nuevos; el de un servidor de antes sigue en uno)
    function twoStep() { return !!(twoReady && pm && p2 && kind() && paying() === 'pago_movil'); }
    // El B3: el total de ahora no es el que tenía cuando subió la foto
    function amountChanged() {
      return !!(t.pay_amount_changed && state.receipt && state.paid !== null && paying() === 'pago_movil' && totals().total !== state.paid);
    }
    // El botón: «CONTINUAR AL PAGO · Bs X» en el paso 1 de quien paga ahora; «CONFIRMAR PEDIDO · Bs X» con lo de siempre debajo;
    // mientras revisa, «Revisando tu pedido…»; mientras envía, «Enviando…» (el B3; si falla, vuelve a su texto)
    function setButton() {
      var p = paying();
      var first = twoStep() && state.stage === 1;
      // (revisión) en «Realiza tu pago» el botón va sin el monto (con el monto parece que tocarlo cobra): «CONFIRMAR PEDIDO» y
      // debajo «YA PAGUÉ · ENVIAR COMPROBANTE», como en el dibujo de la ficha; el monto queda solo en su recuadro grande
      var second = twoStep() && state.stage === 2;
      var x = totals();
      var waiting = state.checking ? t.continue_checking : state.sending ? t.button_sending : null;
      // en «Profesional» el botón va sin el monto: está justo arriba, en el total
      btnLabel.nodeValue = waiting ? waiting : (first ? t.continue_button : t.button) + (second || pro ? '' : ' · ');
      btnTotal.textContent = waiting || second || pro ? '' : bs(x.total);
      if (btnLock) btnLock.hidden = !second || !!waiting;
      // Nunca «Agotado»: sin lugar elegido (el suyo ya no se puede) no se le dice «YA PAGUÉ»: todavía no sabe cómo paga
      var noPlace = never() && !kind();
      btnNote.textContent = noPlace ? t.button_note : p === 'pago_movil' ? t.button_note_prepaid : p === 'asesora' ? t.button_note_advisor : t.button_note;
      btnNote.hidden = first || !!waiting || freeStart() || (pro && p === 'pago_movil' && !noPlace);
      contNote.hidden = !first || !!state.receipt || state.reached; // quien ya vio la cuenta pudo haber pagado: «Todavía no pagas nada» sería falso
      btn.disabled = state.checking || state.sending;
      // (revisión) con «Puede que tu pedido ya haya entrado» a la vista, lo único que se ofrece es escribirnos
      btn.hidden = !!(second && p2 && !p2.maybe.hidden);
      if (payNoteBelow) payNoteBelow.hidden = !second || btn.hidden;
    }
    function busy(on) { state.sending = on; setButton(); }
    // Lo que se lee arriba del pago: su oferta (y talla) y dónde lo recibe
    function paySummary() {
      try {
        var x = totals();
        var w = dest();
        var variant = size && size.value ? cfg.variants.filter(function (v) { return String(v.id) === size.value; })[0] : null;
        var oferta = x.offer.title + (state.extra && cfg.extra ? ' + ' + cfg.extra.units + ' ' + cfg.extra.name : '');
        var office = !w || w.kind !== 'courier' ? '' : c.missing ? c.officeText.value.trim() : (c.office.value ? c.office.options[c.office.selectedIndex].text : '');
        // (revisión) a domicilio, también su dirección: verla antes de pagar da confianza
        var addr = f.address.value.trim();
        var lugar = !w ? '' : w.kind === 'cod' ? w.name + (addr ? ': ' + addr : '') : [state.company ? state.company + (office ? ': ' + office : '') : office, w.state].filter(Boolean).join(', ');
        p2.what.textContent = fill(t.pay_summary, { oferta: oferta, talla: variant ? ', talla ' + variant.title : '' });
        p2.where.textContent = fill(t.pay_summary_where, { lugar: lugar });
        // la cuenta: cada línea sale solo si suma algo
        var line = function (i, show, label, amount) {
          p2.lines[i].node.hidden = !show;
          p2.lines[i].label.textContent = label;
          p2.lines[i].value.textContent = bs(amount);
        };
        line(0, true, times(productName(x.offer), x.offer.units) + sizeTitle(), x.sub);
        line(1, !!x.exp, 'Delivery Express', x.exp);
        line(2, !!x.extra, cfg.extra ? times(cfg.extra.name, cfg.extra.units) : '', x.extra);
        line(3, true, t.pay_total || t.total, x.total);
        nextSteps();
      } catch (e) { /* nada */ }
    }
    function escapeHtml(s) { return String(s).replace(/[&<>"']/g, function (ch) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]; }); }

    // 2B: los datos del paso 1 que faltan o están mal (office: si la agencia guardada todavía se está cargando, no se marca)
    function dataErrors(pendingOffice) {
      var errors = [];
      var k = kind();
      if (size && !size.value) errors.push(['size', fieldText('size')]);
      if (f.name.value.trim().length < 3) errors.push(['name', fieldText('name')]);
      if (!phoneOk(f.phone.value)) errors.push(['phone', t.error_phone]);
      if (!k) errors.push(['where', t.error_where]);
      if (k === 'cod' && f.address.value.trim().length < 5) errors.push(['address', fieldText('address')]);
      if (k === 'courier') {
        var noState = never() && !dest().state;
        if (!state.company) errors.push(['company', fieldText('company')]);
        if (noState) errors.push(['state', fieldText('state')]); // nunca «Agotado»: primero su estado; la oficina, después
        else if (!state.company) { /* ya está dicho */ }
        else if (!c.missing && !c.office.value && !(pendingOffice && c.pendingOffice)) errors.push(['office', t.error_office]);
        if (c.missing && c.officeText.value.trim().length < 4) errors.push(['office_text', t.error_office]);
        if (!idOk(c.id.value)) errors.push(['id_number', t.error_id || t.error_required]);
      }
      return errors;
    }
    // Marca los errores y lleva el cursor al primero que se ve
    function showErrors(errors) {
      errors.forEach(function (x) { bad(x[0], x[1]); once('error:' + x[0]); }); // M1a (G2): en qué campo (también en el paso 1 de 2)
      track('error');
      var scope = state.stage === 2 && p2 ? p2 : form;
      var photoBad = pm && pm.upload.classList.contains('is-bad') ? pm.file : null;
      // en el paso 2 la foto va antes que el teléfono del pago: el cursor, al primero que falta de arriba hacia abajo
      var firstBad = (state.stage === 2 && photoBad) || scope.querySelector('[aria-invalid="true"]') || photoBad;
      if (firstBad) { focusOn(firstBad); if (firstBad === (pm && pm.file)) pm.box.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
    }
    // El cursor al campo; las empresas (sus círculos no se ven) se traen a la pantalla enteras
    function focusOn(input) {
      input.focus();
      if (c.companies && c.companyNodes[0].input === input) c.companies.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    // Lo del paso 2 (la foto y el teléfono desde donde pagó): lo demás es del paso 1
    var PAY_FIELDS = ['receipt', 'payer_phone'];

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (state.checking || state.sending) return;
      msg.textContent = '';
      var k = kind();
      var two = twoStep();
      var errors = dataErrors(false);
      // 2B: en el paso 1 de quien paga ahora, «CONTINUAR AL PAGO» (sin la foto: se sube en el paso 2)
      if (two && state.stage === 1) {
        if (errors.length) { showErrors(errors); return; }
        paso2('continuar'); // 2C (extra): pasó la revisión de la página en el paso 1 (no es el G4 pago:ahora: ver EVENTS)
        goPay();
        return;
      }
      // M1a (G2): el primer toque de «Confirmar pedido», con o sin errores (en 2 pasos, el del paso 2: «CONTINUAR AL PAGO» no es
      // un envío); y la cuenta que sigue sin cargar al confirmar (G4)
      once('envio:intento');
      noAccount();
      // (revisión) la foto todavía se está achicando: no falta, espera
      if (k && paying() === 'pago_movil' && pm && pm.busy) { msg.textContent = pm.wait; return; }
      if (state.helped && paying() === 'pago_movil' && !state.receipt) { askHelp(); return; }
      // la cuenta no cargó: no pudo pagar, así que no se le pide la foto (si la tiene, sí se envía: pagó antes de recargar)
      if (k && paying() === 'pago_movil' && !state.receipt && !state.account && !errors.length) {
        msg.textContent = pm.failed ? t.pm_error : t.pm_loading;
        track('error');
        loadAccount();
        return;
      }
      if (k && paying() === 'pago_movil' && !state.receipt) errors.push(['receipt', t.error_receipt]);
      if (two && !phoneOk(f.payer.value)) errors.push(['payer_phone', t.error_payer_phone]);
      if (errors.length) {
        // un dato del paso 1 (no debería pasar: ya se revisó): vuelve al paso 1 con ese campo en rojo
        if (two && errors.some(function (x) { return PAY_FIELDS.indexOf(x[0]) < 0; })) leavePay();
        showErrors(errors);
        return;
      }
      // El B3: el monto cambió después de subir la foto: no se envía hasta volver a lo que pagó o subir la foto del monto nuevo
      if (amountChanged()) {
        msg.textContent = fill(t.pay_amount_changed, { pagado: bs(state.paid), ahora: bs(totals().total) });
        track('error');
        if (state.stage === 2 && pm) pm.box.scrollIntoView({ behavior: 'smooth', block: 'start' });
        return;
      }
      // 2B: lo mandó hace más de 30 minutos y no le llegó la respuesta: puede que ya haya entrado (el servidor ya no lo reconocería
      // como el mismo pedido y crearía otro). No se envía: el WhatsApp de la regla 83. (unión, revisión del envío) Con cualquier
      // forma de pago: si volvió al paso 1 y lo manda al recibir o con la asesora, también saldría otro pedido sobre uno ya pagado
      if (maybeSent()) {
        showMaybeSent();
        setButton();
        return;
      }
      // Nunca «Agotado»: ya vio la cuenta y esto se paga al recibir: el primer toque se lo dice; el segundo lo envía
      if (paidElsewhere() && seenKey !== choiceKey()) {
        seenKey = choiceKey();
        msg.textContent = t.pay_seen;
        track('error');
        return;
      }
      order(k, two, paying());
    });
    // No pudo con el comprobante y pide ayuda: el mismo pedido, con una asesora (sin foto y sin pago)
    function askHelp() {
      if (state.checking || state.sending || (pm && pm.busy)) return;
      msg.textContent = '';
      var errors = dataErrors(false);
      if (errors.length) { leavePay(); showErrors(errors); return; }
      if (maybeSent()) { showMaybeSent(); setButton(); return; }
      once('pago:ayuda');
      state.helped = true; // si no se pudo enviar, «Confirmar» lo intenta otra vez
      order(kind(), twoStep(), 'asesora', true);
    }
    // Arma el pedido y lo envía. how: con qué paga; help: pidió ayuda porque su foto no era un comprobante
    function order(k, two, how, help) {
      typed('submit');
      track('submit');
      paidWith(how, k); // M1a (G4), también en 2 pasos
      if (two && state.stage === 2 && !help) paso2('confirmo:' + paso2Place()); // 2C (extra)
      // 2C (extra): llegó al paso 2, volvió y lo manda sin pagar ahora. (unión, revisión de los contadores) No si esta página ya
      // confirmó en el paso 2 (falló y lo manda al recibir): así «se fueron sin confirmar» no descuenta dos veces la misma página
      else if (state.reached && !paso2Seen['confirmo:domicilio'] && !paso2Seen['confirmo:encomienda']) paso2('confirmo_sin_pago');
      var x = totals();
      if (PREVIEW) {
        done({ order: 'WEB-0', duplicate: false, whatsapp: null }, true);
        return;
      }
      busy(true);
      var courier = k === 'courier';
      var to = dest();
      // .242: un objeto (se convierte a texto en cada envío): si la página lleva más de un día abierta, la firma se renueva
      var payload = {
        p: P, offer: x.offer.id, variant: size ? Number(size.value) : null, name: f.name.value.trim(), phone: f.phone.value.trim(),
        city: courier ? null : state.where.id, address: courier ? null : f.address.value.trim(), reference: courier ? null : f.reference.value.trim(),
        express: !courier && state.express, payment: how, account: state.account ? state.account.id : null,
        // la venta extra, si la marcó, y lo que vio: cuál, cuántas y a qué precio (si el dueño la cambia mientras llena, el servidor
        // lo sabe y no le cobra otra cosa)
        extra: !!(state.extra && cfg.extra), extra_id: state.extra && cfg.extra ? cfg.extra.id : null,
        extra_units: state.extra && cfg.extra ? cfg.extra.units : null, extra_usd: state.extra && cfg.extra ? cfg.extra.price_usd : null,
        receipt: how === 'pago_movil' ? state.receipt : null,
        // 2B: el teléfono desde donde hizo el pago móvil (el servidor lo guarda en el pago; nunca va a Meta, a n8n ni al borrador)
        payer_phone: two && !help ? f.payer.value.trim() : null,
        // (revisión) volvió del banco y el monto ya no era el que vio antes de pagar: lo que vio (el pedido lo anota para el equipo)
        seen_total: two && typeof state.seen === 'number' ? state.seen : null,
        courier: courier ? { company: state.company, office_id: c.missing ? null : Number(c.office.value) || null, office_text: c.missing ? c.officeText.value.trim() : null,
          state: to.state, id_number: c.id.value.trim(), recipient_name: c.rName.value.trim() || null,
          recipient_phone: c.rPhone.value.trim() || null } : null,
        rate: cfg.rate, visitor: visitor, landing: first && first.landing, referrer: first && first.referrer, page: location.href,
        fbp: cookie('_fbp'), fbc: fbc(), hp: hp.value, ts: cfg.ts, sig: cfg.sig,
        // el formulario sin terminar: el código con el que volvió (el servidor revisa que sea suyo)
        recover: recoverCode
      };
      if (courier && to.from) payload.from_city = to.from; // nunca «Agotado»: vive en una ciudad con delivery y su pedido va por encomienda
      if (help) { payload.help = 1; payload.help_ts = pm.refusedTs; payload.help_sig = pm.refusedSig; }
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
    }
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
    // En 2 pasos también, y además paso2:sin_cuenta (el mismo hecho, en el paso 2: así paso2:sin_cuenta = pago:sin_cuenta de quien
    // pagaba en 2 pasos)
    function noAccount() {
      try {
        if (pm && pm.failed && !state.account && pmOnView() && paying() === 'pago_movil') {
          once('pago:sin_cuenta');
          if (state.stage === 2) paso2('sin_cuenta');
        }
      } catch (e) { /* nada */ }
    }
    // El cuadro del pago móvil se ve: en 2 pasos vive en «Realiza tu pago», que solo se ve en el paso 2
    function pmOnView() {
      return !!pm && !pm.box.hidden && !(p2 && pm.box.parentNode === p2.pmSlot && state.stage !== 2);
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
        if (pmOnView() && state.account && kind()) once('pago:vio_datos:' + place(kind()));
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
      // (unión, revisión del envío) quien ya vio la cuenta (reached) pudo haber pagado aunque ahora lo mande al recibir o con la
      // asesora: tampoco va a Releasit (el mensaje y el WhatsApp de la regla 83)
      // El que pide ayuda por su comprobante, igual: quizá ya pagó
      var safe = prepaid || state.reached || !!payload.help;
      // (unión, revisión del envío) la marca del envío (2B) pasa los 28 minutos durante los reintentos del Píxel B: no se reenvía
      if (prepaid && tooLate(payload.phone)) return lateStop();
      // M1a (G1): el servidor cuenta el motivo solo del primer envío de cada tanda (un reintento automático no suma otra vez)
      payload.intento = attempt;
      if (renewed) payload.renovada = 1;
      // Píxel B: al recibir también hay tiempo máximo (COD_TIMEOUT): con mala señal la conexión se cuelga en vez de fallar
      var ctrl = window.AbortController ? new AbortController() : null;
      var timedOut = false;
      var timer = ctrl ? setTimeout(function () { timedOut = true; ctrl.abort(); }, prepaid ? 60000 : COD_TIMEOUT) : null;
      // 2B: el envío con pago móvil queda anotado en este navegador hasta que el servidor conteste. Si ya había uno sin respuesta
      // (o es un reintento o un reenvío de esta misma tanda), se queda el primero (pudo entrar aunque este envío sí reciba un «no»)
      var hadSent = prepaid ? sentMark(payload.phone) : false;
      if (prepaid && !hadSent) ownMark = true; // (unión) la marca la puso esta tanda
      fetch(BASE + '/tienda/pedidos', { method: 'POST', body: JSON.stringify(payload), headers: { 'Content-Type': 'text/plain' }, signal: ctrl ? ctrl.signal : undefined })
        // Píxel B: la falla de red (o el tiempo agotado) se marca aparte; una respuesta que no es JSON trae su código
        .then(function (r) {
          return r.json().then(function (j) { return { status: r.status, j: j || {} }; }, function () { return { status: r.status, j: {} }; });
        }, function () { var n = new Error('network'); n.network = true; throw n; })
        .then(function (r) {
          if (timer) clearTimeout(timer);
          if (r.status === 200 && r.j.ok) return done(r.j, false);
          // Píxel B (D2): otro envío de este pedido se está guardando: espera y vuelve a enviar (nunca Releasit). El pedido ya
          // llegó: la marca del envío (2B) se queda
          if (r.status === 409 && r.j.saving) return saving(payload, attempt, renewed, r.j.message);
          // contestó que no (un 4xx): este no entró. (revisión) Un 5xx pudo fallar después de guardarlo: la marca se queda. Después
          // de un 409 en esta página (landed), o en un reintento de esta tanda, tampoco se borra con un «no» de antes del candado (la
          // firma, un dato, el formulario apagado): el primer envío pudo entrar. (unión, revisión del envío) Pero un «no» de adentro
          // del candado (el tope, agotado, la venta extra agotada) llega después de buscar «el mismo pedido» y no lo encontró: ningún
          // envío de esta tanda entró, así que la marca que puso esta tanda (ownMark) se borra (si no, a la media hora le diría
          // «Puede que tu pedido ya haya entrado» sin haber entrado). Una marca de antes (otra tanda) se queda
          var decided = (r.status === 429 && !r.j.busy && !!r.j.message) || (r.status === 422 && (!!r.j.stock || !!r.j.extra_stock));
          if (prepaid && r.status >= 400 && r.status < 500 && ((!hadSent && !landed) || (ownMark && decided))) unstore(SENT_KEY);
          busy(false);
          draftHold(false);
          // la página llevaba más de un día abierta: firma nueva y otra vez (una sola)
          if (r.status === 422 && r.j.expired && !renewed) return renew(payload);
          // La venta extra se agotó (o se apagó) mientras llenaba: se la quitamos, lo decimos y vuelve a tocar el botón. Su lugar y
          // su oferta se quedan. Es un error de datos, no de conexión: también con pago móvil (el servidor no lo manda si ya pagó)
          if (r.status === 422 && r.j.extra_stock) {
            leavePay(); // 2B: la venta extra es del paso 1
            if (payload.help) showContact(); // quizá ya pagó
            if (never()) return extraGone(r.j);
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
            if (sold() || never()) { try { wantSeen(wantKey(size && size.value ? Number(size.value) : 0, cityNow()), true); } catch (e) { /* nada */ } }
            if (!never()) draftBlock('stock'); // nunca «Agotado»: solo si no le queda otra opción (stockMoved)
            noStock(r.j);
            if (payload.help) showContact(); // quizá ya pagó
            return;
          }
          if (r.status === 422 && r.j.fields) {
            // 2B: un dato del paso 1 que el servidor no acepta (la dirección, la oficina, la ciudad…): vuelve al paso 1 con ese campo
            // en rojo, sin perder la foto ni el teléfono del pago
            var wrong = r.j.fields;
            if (wrong.indexOf('pay') >= 0) {
              if (payload.help) return stuck(paidStop(), true);
              if (payRefused()) return;
              wrong = wrong.filter(function (k) { return k !== 'pay'; });
              if (!wrong.length) return;
            }
            if (wrong.some(function (k) { return PAY_FIELDS.indexOf(k) < 0 && k !== 'offer'; })) leavePay();
            // la foto no era un comprobante (no se alcanzó a mirar al subirla): se quita y sube otra. Si mientras tanto ya eligió
            // otra, la nueva se queda y confirma otra vez
            if (r.j.not_receipt) {
              if (pm.busy || (state.receipt && state.receipt !== payload.receipt)) {
                if (state.receipt === payload.receipt) { state.receipt = null; state.paid = null; pm.preview.hidden = true; }
                update();
                msg.textContent = pm.busy ? pm.wait : t.send_failed;
                return;
              }
              state.receipt = null;
              state.paid = null;
              pm.preview.hidden = true;
              pm.refused = Math.max(pm.refused || 0, 1); // ya lo intentó de verdad: con esta, la ayuda sale de una vez
              update();
              notReceipt();
              track('error');
              pm.box.scrollIntoView({ behavior: 'smooth', block: 'center' });
              return;
            }
            var marked = false;
            wrong.forEach(function (k) { if (bad(k, fieldText(k))) marked = true; });
            track('error');
            var firstBad = (state.stage === 2 && p2 ? p2 : form).querySelector('[aria-invalid="true"]');
            if (firstBad) focusOn(firstBad);
            // .242: lo que el cliente no puede corregir aquí (la oferta cambió mientras tenía la página abierta)
            if (!marked && prepaid) stuck(failText(), true);
            else if (!marked) { msg.textContent = t.stock_retry || t.send_failed; if (state.reached) showContact(); } // al recibir: que el botón no se quede mudo
            return;
          }
          // .242: muchos pedidos desde su conexión (el servidor lo cuenta). Píxel B: si el pedido ya llegó (hubo un 409), nunca Releasit
          if (r.status === 429 && r.j.busy) { draftBlock('limite'); return safe ? stuck((state.receipt && t.send_failed_paid) || t.send_busy, true) : landed ? sendAgain() : giveUp(); }
          // el tope del día o el del teléfono (el servidor no guardó nada): quien ya pagó ve también el número para mandar su
          // comprobante; al recibir, solo el mensaje, como antes. Con la foto de su pago, que no pague otra vez (no «más tarde»)
          if (r.status === 429 && r.j.message) {
            draftBlock('limite');
            if (prepaid || state.receipt || payload.help) return stuck(state.receipt ? paidStop() : r.j.message, true);
            msg.textContent = r.j.message;
            return;
          }
          // .242: ahora no se puede recibir (el formulario se apagó, o la firma nueva tampoco sirvió)
          if (prepaid && (r.status === 404 || r.status === 422)) return stuck(state.receipt ? paidStop() : r.j.message || failText(), true);
          var err = new Error('status ' + r.status);
          err.status = r.status;
          throw err;
        })
        .catch(function (e) {
          if (timer) clearTimeout(timer);
          if (timedOut) once('envio:tiempo'); else if (e && e.network) once('envio:sin_respuesta'); else if (e && e.status >= 500) once('envio:error_servidor'); // M1a (G2)
          if (prepaid && timedOut) return stuck(failText(), false);
          // Píxel B: un error de esta misma página (no de la red ni del servidor) no se reintenta ni lleva a Releasit
          if (!e || (!e.network && !e.status)) return pageError(prepaid);
          if (e.network) netFailed = true;
          // otra vez el mismo pedido: el borrador sigue esperando (un error del servidor ya lo había soltado). Píxel B: al
          // recibir, sin red o con un error del servidor, 3 reintentos antes de Releasit; lo demás, uno, como antes
          var waits = retryWaits(prepaid, e);
          if (attempt < waits.length) {
            once('envio:reintento'); // M1a (G2)
            busy(true);
            draftHold(true);
            setTimeout(function () { send(payload, attempt + 1, renewed); }, waits[attempt]);
            return;
          }
          if (prepaid) return stuck(failText(), false);
          if (landed) return sendAgain();
          // Píxel B: sin red, el primer envío pudo entrar: la primera tanda así deja el formulario («toca otra vez»: si entró,
          // contesta «repetido»); si la siguiente tanda tampoco tiene red, Releasit (el servidor puede estar caído)
          if (netFailed && netRounds++ < 1) return sendAgain();
          if (safe) return stuck(failText(), true);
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
    // y los eventos del pedido salen una sola vez por navegador (fireEvents), también en un «repetido» (con o sin cambios): así el
    // Purchase del navegador no se pierde cuando la primera respuesta no llegó (el mismo eventID: Meta cuenta uno).
    var RETRY_WAITS = [1500, 4000, 8000];
    var COD_TIMEOUT = 25000;
    var SAVING_WAIT = 4000, SAVING_MAX = 6, SAVING_WAIT_PAID = 10000, SAVING_MAX_PAID = 4;
    var landed = false, savingTries = 0, netFailed = false, netRounds = 0, ownMark = false;
    function newRound() {
      savingTries = 0;
      netFailed = false;
      ownMark = false;
    }
    function retryWaits(prepaid, e) {
      var status = e && e.status;
      return prepaid || (status >= 400 && status < 500) ? [1500] : RETRY_WAITS;
    }
    function saving(payload, attempt, renewed, text) {
      landed = true;
      var paid = payload.payment === 'pago_movil';
      if (++savingTries > (paid ? SAVING_MAX_PAID : SAVING_MAX)) {
        savingTries = 0;
        return paid ? stuck(text || failText(), false) : sendAgain();
      }
      busy(true);
      draftHold(true);
      msg.textContent = text || '';
      setTimeout(function () { send(payload, attempt, renewed); }, paid ? SAVING_WAIT_PAID : SAVING_WAIT);
    }
    // El pedido ya llegó al servidor (o pudo llegar): el formulario se queda con sus datos y él toca otra vez
    function sendAgain() {
      savingTries = 0;
      busy(false);
      draftHold(false);
      msg.textContent = failText();
      if (state.helped) showContact();
    }
    // Ya subió la foto de su pago: además, que no pague otra vez
    function failText() { return state.receipt && t.send_failed_paid ? t.send_failed_paid : t.send_failed; }
    // Pudo haber pagado y aquí no se puede registrar: que no pague otra vez y nos escriba (sin «Tu WhatsApp» no hay a dónde: el otro)
    function paidStop() { return (cfg.contact && cfg.contact.number && t.pay_not_now_paid) || failText(); }
    // El servidor ya no acepta esa forma de pago (se apagó con la página abierta). Si pudo haber pagado (vio la cuenta o subió su
    // foto), no se le cambia nada: su comprobante, por WhatsApp (true). Si no, esa forma deja de salir y elige otra (false). Nunca se
    // envía solo con la otra
    function payRefused() {
      if (state.reached || state.receipt) {
        state.payRefused = true;
        track('error');
        stuck(paidStop(), true);
        return true;
      }
      var p = paying(), away = kind() === 'courier', left = away ? p === 'pago_movil' && pay.advisor || p === 'asesora' && !pay.no_courier : p === 'pago_movil';
      if (left) {
        if (p === 'asesora') pay.advisor = false; else if (away) pay.no_courier = true; else { pay.prepaid = false; pay.refused = true; }
        state.payment = away ? (p === 'asesora' ? 'pago_movil' : 'asesora') : 'cod';
        update();
      }
      msg.textContent = t.pay_not_now || t.send_failed;
      if (!left) showContact(); // no queda otra
      track('error');
      return false;
    }
    function pageError(prepaid) {
      if (prepaid) return stuck(failText(), false);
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
    // .172: se agotó mientras llenaba el formulario: esa ciudad (o las encomiendas) ya no alcanza para lo que eligió. 2B: lo mismo
    // si se entera al tocar «CONTINUAR AL PAGO» (antes de pagar); en el paso 2, vuelve al paso 1 con su lugar en rojo
    function noStock(j) {
      leavePay();
      if (never()) return stockMoved(j);
      var units = cfg.offers[state.offer].units;
      var vid = size && size.value ? Number(size.value) : null;
      var where = j.courier ? courierCfg : cfg.cities.filter(function (x) { return state.where && x.id === state.where.id; })[0];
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
        if (j.courier) lower(cfg.cities.filter(function (x) { return x.id === courierCfg.city_id; })[0]);
        else if (where && where.id === courierCfg.city_id) lower(courierCfg);
      }
      refreshStock();
      update();
      bad('where', fill(t.error_stock, { ciudad: j.city || '' }));
      track('error');
      try { f.where.focus(); } catch (e) { /* nada */ }
    }
    // Nunca «Agotado»: el servidor dijo que no, con lo que hay ahora (now). Se vuelve a hacer la cuenta y, si algo cambió para él (cómo
    // le llega, su oferta, cómo paga), lo ve y toca otra vez el botón: nada se envía solo. Sin now (falló), lo que pidió ya no alcanza
    function stockMoved(j) {
      var seen = function () { return [f.where.value, goesBy(), state.offer, sizeId(), paying()].join('|'); };
      var before = seen(), sizeBefore = sizeId(), kindBefore = kind(), whereBefore = state.where;
      if (!applyNow(j.now)) lowerHere();
      refreshStock();
      update();
      track('error');
      if (!state.where) { // el resto del país ya no se puede: que elija otro lugar
        // el borrador queda «bloqueado» solo aquí (con el estado que había elegido): en los demás casos puede seguir y, si se va,
        // le llega «Terminar mi pedido»
        state.where = whereBefore;
        draftBlock('stock');
        state.where = null;
        bad('where', t.courier_gone);
        if (state.reached) showContact(); // pudo haber pagado otra entrega
        try { f.where.focus(); } catch (e) { /* nada */ }
        return;
      }
      if (sizeBefore && !sizeId()) { // la talla ya no se puede enviar: lo dice su campo (refreshNever), y aquí y con el cursor en ella
        var gone = cfg.variants.filter(function (v) { return v.id === sizeBefore; })[0];
        msg.textContent = fill(t.size_not_shipped, { talla: gone ? gone.title : '' });
        setTimeout(function () { try { size.focus(); } catch (e) { /* nada */ } }, 0); // después de marcar el campo
        return;
      }
      var text = seen() === before ? t.stock_retry : t.stock_changed;
      if (paidElsewhere()) { text += ' ' + t.pay_seen; seenKey = choiceKey(); } // ya vio la cuenta y ahora se paga al recibir: lo lee ya
      msg.textContent = text;
      if (kind() !== kindBefore) {
        try {
          var box = kind() === 'courier' ? courierBox : codBox;
          movedNote.textContent = text;
          movedNote.hidden = false;
          form.insertBefore(movedNote, box);
          movedNote.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (e) { /* nada */ }
      }
    }
    function applyNow(now) {
      // lo que había aceptado ya no vale, si es lo que acaba de pedir (si pidió otra cosa, por la de antes pudo haber pagado)
      if (heldBy(cfg.offers[state.offer].units, sizeId()) !== null) state.held = null;
      if (!now || !now.cities) return false;
      now.cities.forEach(function (x) {
        var city = cityOf(x.id);
        if (city) { city.stock = x.stock; city.stock_x = x.stock_x; }
      });
      if (now.courier && courierCfg) {
        courierCfg.stock = now.courier.stock;
        courierCfg.stock_x = now.courier.stock_x;
      } else if (now.courier && now.courier.companies && now.courier.companies.length) {
        courierCfg = now.courier;
        buildCourier();
      } else if (courierCfg) {
        courierCfg.stock = { all: 0, sizes: {} };
        courierCfg.stock_x = { all: 0, sizes: {} };
      }
      return true;
    }
    function lowerHere() {
      var units = cfg.offers[state.offer].units, vid = sizeId();
      var p = kind() === 'courier' ? courierCfg : state.where && cityOf(state.where.id);
      [p && p.stock, p && p.stock_x].forEach(function (s) {
        if (!s) return;
        var sizes = s.sizes || {};
        if (vid) sizes[vid] = Math.min(sizes[vid] || 0, units - 1);
        else { s.all = Math.min(s.all, units - 1); Object.keys(sizes).forEach(function (k) { sizes[k] = Math.min(sizes[k], units - 1); }); }
      });
    }
    // Nunca «Agotado»: la venta extra ya no está: se la quitamos, se lo decimos y toca otra vez el botón
    function extraGone(j) {
      var before = kind();
      var held = state.held;
      if (!applyNow(j.now)) state.held = held;
      var p = kind() === 'courier' ? courierCfg : state.where && cityOf(state.where.id);
      if (p) p.stock_x = { all: 0, sizes: {} };
      state.extra = false;
      refreshStock();
      update();
      msg.textContent = fill(t.extra_gone, { extra: j.extra || (cfg.extra && cfg.extra.name) || '' }) + (kind() !== before ? ' ' + t.stock_changed : '');
      track('error');
    }
    // .242 (tienda-5): la página pide una firma nueva (la tasa y lo demás no cambian: es lo que el cliente vio y pagó) y
    // vuelve a enviar a los 3,5 segundos (el servidor pide 3 desde la firma). Si no se puede, como un envío que falló.
    function renew(payload) {
      once('envio:firma_nueva'); // M1a (G2)
      var prepaid = payload.payment === 'pago_movil';
      var safe = prepaid || state.reached || !!payload.help; // (unión) quien ya vio la cuenta nunca va a Releasit
      busy(true);
      draftHold(true);
      var url = BASE + '/tienda/productos/' + encodeURIComponent(P) + '?tasa=' + encodeURIComponent(RATE) + '&precio=' + encodeURIComponent(PAGE_PRICE);
      fetch(url).then(function (r) { if (!r.ok) throw new Error('status ' + r.status); return r.json(); })
        .then(function (n) {
          if (!n || !n.enabled || !n.ts || !n.sig) {
            busy(false);
            draftHold(false);
            return safe ? stuck(failText(), true) : landed ? sendAgain() : giveUp();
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
          busy(false);
          draftHold(false);
          if (prepaid) return stuck(failText(), false);
          if (landed) return sendAgain();
          if (safe) return stuck(failText(), true);
          giveUp();
        });
    }
    // .242 (tienda-5): el formulario se queda con sus datos y su foto, y dice por qué. La primera falla se cuenta; a la
    // segunda (o si ahora no se puede recibir), el número de contacto.
    var fails = 0;
    function stuck(text, contactNow) {
      busy(false);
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
        contactBox = el('div', { class: 'nvf-notice nvf-contact-box nvf-p2keep', role: 'status' });
        msg.parentNode.insertBefore(contactBox, msg.nextSibling);
        track('contact');
        flush();
      }
      contactBox.hidden = false;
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
      var w = dest();
      var variant = size && size.value ? cfg.variants.filter(function (v) { return String(v.id) === size.value; })[0] : null;
      var sizeName = variant ? variant.title : '';
      var addr = f.address.value.trim(), ref = f.reference.value.trim();
      var office = !w || w.kind !== 'courier' ? '' : c.missing ? c.officeText.value.trim() : (c.office.value ? c.office.options[c.office.selectedIndex].text : '');
      var entrega = !w ? '' : w.kind === 'cod'
        ? w.name + (addr ? ', ' + addr : '') + (ref ? ' (' + ref + ')' : '')
        : (state.company || 'encomienda') + (office ? ', ' + office : '') + (w.state ? ', ' + w.state : '') + (c.id.value.trim() ? ' · cédula ' + c.id.value.trim() : '');
      // con la venta extra, si la marcó (el monto ya la lleva)
      var oferta = x.offer.title + (state.extra && cfg.extra ? ' + ' + cfg.extra.units + ' ' + cfg.extra.name : '');
      // «Ya hice el pago móvil…» solo si subió la foto de su pago y va a pagar así (y con lo que pagó); si no, pide ayuda
      var paid = paying() === 'pago_movil' && !!state.receipt;
      var text = paid || !t.send_contact_message_check ? t.send_contact_message : t.send_contact_message_check;
      if (!entrega) text = String(text).replace(/\s*Entrega:\s*\{entrega\}\.?/i, ''); // sin elegir el lugar
      return fill(text, { nombre: f.name.value.trim(), telefono: f.phone.value.trim(), oferta: oferta,
        talla: sizeName ? ', talla ' + sizeName : '', entrega: entrega, monto: bs(paid && state.paid !== null ? state.paid : x.total) });
    }
    /* ---------- el formulario en 2 pasos (2B): «Tus datos» → «Realiza tu pago» ---------- */
    // «CONTINUAR AL PAGO»: antes de mostrarle la cuenta, se le pregunta al servidor (sin crear nada) si su pedido entraría: los
    // topes, el formulario apagado y el stock (tienda/revisar). Si dice que no, se le dice antes de pagar. Si el servidor no
    // contesta (o está ocupado), sigue al pago igual: al confirmar se revisa otra vez. Nunca se vuelve a pedir la configuración:
    // el precio, la tasa y la firma son los que ya vio. En un reenvío (lo mandó hace menos de 30 minutos y no le llegó la
    // respuesta) no se revisa: el servidor ya lo reconoce como el mismo pedido
    // (revisión) shown: el monto que vio antes de ir al banco, si volvió con la página recargada (también se revisa: en esas 2 horas
    // pudo llegar el tope del día o apagarse el formulario). Quien ya vio la cuenta (reached) pudo haber pagado: si ahora no entraría,
    // nunca va a Releasit ni se queda sin salida: el mensaje y el WhatsApp de la regla 83
    function goPay(shown) {
      if (PREVIEW || recentSend()) { showPay(shown); return; }
      // (revisión) el servidor no acepta nada antes de 3 segundos desde la firma (frena robots): si volvió con los datos ya
      // llenos y tocó muy rápido, se espera ese rato en vez de decirle que no se puede
      var wait = cfgAt + 3500 - Date.now();
      if (wait > 0) {
        state.checking = true;
        setButton();
        setTimeout(function () { state.checking = false; goPay(shown); }, wait);
        return;
      }
      state.checking = true;
      setButton();
      var asked = JSON.stringify(checkBody());
      var ctrl = window.AbortController ? new AbortController() : null;
      var timer = setTimeout(function () { if (ctrl) ctrl.abort(); }, 8000);
      var finish = function () { clearTimeout(timer); state.checking = false; setButton(); };
      // ya no le sirve el paso 2 (cambió a pagar al recibir mientras se revisaba): no se muestra la cuenta
      var toPay = function () {
        if (!twoStep() || dataErrors(true).length) return;
        // (revisión) cambió algo de lo revisado (ciudad, oferta, talla…) mientras se revisaba: se revisa otra vez
        if (JSON.stringify(checkBody()) !== asked) return goPay(shown);
        showPay(shown);
      };
      var blocked = function (text) {
        msg.textContent = state.receipt ? paidStop() : text;
        if (state.reached) showContact();
      };
      fetch(BASE + '/tienda/revisar', { method: 'POST', body: asked, headers: { 'Content-Type': 'text/plain' }, signal: ctrl ? ctrl.signal : undefined })
        .then(function (r) { return r.json().then(function (j) { return { status: r.status, j: j || {} }; }); })
        .then(function (r) {
          finish();
          // entraría; o la firma ya tiene más de un día (el envío pide otra); o muchas revisiones desde su conexión: al pago
          if ((r.status === 200 && r.j.ok) || (r.status === 422 && r.j.expired) || (r.status === 429 && r.j.busy)) return toPay();
          // se agotó mientras llenaba: que elija otra cosa (todavía no pagó). (unión, revisión del envío) Quien ya vio la cuenta
          // pudo haber pagado: sigue al pago (el pedido pagado entra igual, con el aviso «se agotó» para la vendedora). Nunca
          // «Agotado»: solo si es la entrega que aceptó al ver la cuenta; otra que no se puede mandar no se cobra antes
          if (r.status === 422 && r.j.stock) {
            if (mayHavePaid()) return toPay();
            if (!never()) draftBlock('stock');
            return noStock(r.j);
          }
          if (r.status === 422 && r.j.fields) {
            var marked = false, wrong = r.j.fields;
            if (wrong.indexOf('pay') >= 0) {
              if (payRefused()) return;
              wrong = wrong.filter(function (k) { return k !== 'pay'; });
              if (!wrong.length) return;
            }
            wrong.forEach(function (k) { if (bad(k, fieldText(k))) marked = true; });
            if (!marked) { msg.textContent = t.stock_retry || t.send_failed; if (state.reached) showContact(); } // la oferta se apagó: no hay campo que corregir
            track('error');
            var firstBad = form.querySelector('[aria-invalid="true"]');
            if (firstBad) focusOn(firstBad);
            return;
          }
          // el tope de su teléfono o el del día: se le dice antes de pagar (no se guardó nada)
          if (r.status === 429 && r.j.message) { draftBlock('limite'); return blocked(r.j.message); }
          // el formulario se apagó mientras llenaba: como cualquiera que todavía no pagó, Releasit (regla 12). (revisión) Quien ya
          // vio la cuenta pudo haber pagado: nunca Releasit, el mensaje y el WhatsApp
          if (r.status === 404) return state.reached ? blocked(r.j.message || failText()) : giveUp();
          // (revisión) otra respuesta (un error del servidor): como si no contestara, sigue al pago (al confirmar se revisa otra vez)
          toPay();
        })
        .catch(function () { finish(); toPay(); });
    }
    // Lo que pregunta la revisión (lo mismo que decide si el pedido entraría)
    function checkBody() {
      var w = dest();
      var courier = !!w && w.kind === 'courier';
      return { p: P, phone: f.phone.value.trim(), city: !w || courier ? null : w.id, offer: cfg.offers[state.offer].id,
        variant: size && size.value ? Number(size.value) : null, payment: paying(), courier: courier ? { state: w.state } : null, from_city: courier && w.from ? w.from : undefined,
        hp: hp.value, ts: cfg.ts, sig: cfg.sig, equipo: TEAM ? 1 : undefined }; // M1a (unión): el equipo no cuenta en el G1
    }
    // El paso 2: lo de su pedido, el monto, la cuenta, los pasos para pagar, la foto y el teléfono desde donde pagó. Lo del paso 1
    // queda guardado en este teléfono (2 horas, sin la foto) y el botón «atrás» del celular vuelve al paso 1
    function showPay(shown) {
      if (!twoStep()) return;
      var first = state.stage !== 2;
      state.stage = 2;
      state.reached = true;
      // nunca «Agotado»: la entrega que aceptó, para esa oferta y esa talla
      if (never()) state.held = { place: f.where.value, units: cfg.offers[state.offer].units, variant: sizeId(), by: kind() };
      form.classList.add('is-pay');
      if (pm.same && pm.same.checked) f.payer.value = f.phone.value.trim();
      setProgress();
      update();
      // volvió (recargó la página o el navegador se cerró mientras pagaba) y el monto ya no es el que vio: se le dice
      if (typeof shown === 'number' && shown !== totals().total && t.pay_amount_moved) {
        state.seen = shown; // (revisión) va con el pedido: el equipo sabe que vio otro monto antes de pagar
        movedText();
        nextSteps(); // y lo que sigue, sin prometer que no falta nada
      }
      if (p2.hello && first) p2.hello.hidden = !(state.restored && !state.receipt && !maybeSent());
      if (maybeSent()) { showMaybeSent(); setButton(); }
      saveStep();
      // 2C: llegó al paso 2 (y si fue volviendo con la página recargada). El borrador queda «llegó al pago» y se refresca
      if (first) {
        paso2('llego:' + paso2Place());
        if (state.restored) paso2('recargo');
      }
      draftSend(false, null, true);
      if (!PREVIEW) {
        try { if (!history.state || !history.state.nvfPay) history.pushState({ nvfPay: 1 }, ''); } catch (e) { /* nada */ }
      }
      if (first) {
        try {
          form.scrollIntoView({ behavior: 'smooth', block: 'start' });
          p2.focus({ preventScroll: true });
        } catch (e) { /* nada */ }
      }
    }
    // De vuelta al paso 1 («Cambiar mis datos», el botón «atrás» o un dato que el servidor no acepta): no se pierde nada
    function showData() {
      if (state.stage !== 2) return;
      state.stage = 1;
      form.classList.remove('is-pay');
      if (p2) p2.maybe.hidden = true;
      setProgress();
      update();
      saveStep();
      try { form.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) { /* nada */ }
    }
    // Volver al paso 1 desde el formulario: también saca del historial lo que puso el paso 2 (así «atrás» después sale de la página)
    function leavePay() {
      if (state.stage !== 2) return;
      var pushed = false;
      try { pushed = !!(history.state && history.state.nvfPay); } catch (e) { /* nada */ }
      showData();
      if (pushed) { try { history.back(); } catch (e) { /* nada */ } }
    }
    function setProgress() {
      if (!progress) return;
      var two = state.stage === 2;
      progress._one.className = two ? 'is-done' : 'is-on';
      progress._one.firstChild.textContent = two && !pro ? '✓' : '1';
      progress._done.hidden = !two;
      progress._two.className = two ? 'is-on' : '';
      if (two) { progress._two.setAttribute('aria-current', 'step'); progress._one.removeAttribute('aria-current'); }
      else { progress._one.setAttribute('aria-current', 'step'); progress._two.removeAttribute('aria-current'); }
    }
    function movedText() {
      var text = sawOther() ? fill(t.pay_amount_moved, { antes: bs(state.seen), ahora: bs(totals().total) }) : '';
      if (pm.moved.textContent !== text) pm.moved.textContent = text;
      pm.moved.hidden = !text;
    }
    // Lo del paso 1, guardado en este teléfono mientras va al banco (2 horas; nunca la foto ni el teléfono del pago). Se borra al
    // entrar el pedido
    function saveStep() {
      if (!storable || !state.reached) return;
      try {
        var o = cfg.offers[state.offer], ow = cfg.offers[state.wanted];
        // shown: lo que vio al entrar a pagar (si volvió y ya era otro, lo de antes: así no se pierde con otra recarga)
        // contact: el WhatsApp de la regla 83, por si al volver no carga la configuración (start: nunca Releasit a quien ya vio la cuenta)
        store(KEEP_KEY, { at: Date.now(), stage: state.stage, contact: cfg.contact || null, m: g4Seen(), shown: typeof state.seen === 'number' ? state.seen : totals().total, d: {
          name: f.name.value, phone: f.phone.value, offer: o ? o.id : null, wanted: ow ? ow.id : null, variant: size && size.value ? Number(size.value) : null,
          where: f.where.value, address: f.address.value, reference: f.reference.value, express: !!state.express, extra: !!state.extra, payment: state.payment,
          held: state.held, states: state.states, home_pay: state.homePay,
          company: state.company, office: c.office ? c.office.value : '', missing: !!c.missing, office_text: c.officeText ? c.officeText.value : '',
          id: c.id ? c.id.value : '', r_name: c.rName ? c.rName.value : '', r_phone: c.rPhone ? c.rPhone.value : '' } });
      } catch (e) { /* guardar nunca frena el formulario */ }
    }
    // Volvió del banco (la página se recargó o el navegador se cerró): sus datos y, si estaba pagando, el paso 2. Lo vencido se borra
    function restoreStep() {
      if (!storable || !twoReady) return false;
      var r = store(KEEP_KEY);
      if (!r || !r.d || typeof r.at !== 'number' || Date.now() - r.at > KEEP_MS || r.at - Date.now() > 60000) {
        if (r) unstore(KEEP_KEY);
        return false;
      }
      try {
        var d = r.d;
        f.name.value = String(d.name || '');
        f.phone.value = String(d.phone || '');
        // nunca «Agotado»: vuelve con la entrega que aceptó antes de ir a pagar, aunque ahora el stock sea otro (también si ya no hay
        // de dónde mandar encomiendas: el recuadro se arma con la empresa que había elegido)
        if (never()) {
          if (d.states && typeof d.states === 'object') state.states = d.states;
          // lo guardó la página de antes de esta versión (sin held): lo que tenía elegido al ver la cuenta
          if (d.held === undefined && d.payment === 'pago_movil' && /^[cs]:/.test(String(d.where))) {
            var paidOffer = cfg.offers.filter(function (o) { return o.id === d.offer; })[0];
            if (paidOffer) d.held = { place: String(d.where), units: paidOffer.units, variant: d.variant ? Number(d.variant) : null, by: String(d.where).charAt(0) === 's' ? 'courier' : 'cod' };
          }
          if (d.held && typeof d.held.place === 'string' && (d.held.by === 'cod' || d.held.by === 'courier')) {
            state.held = d.held;
            if (d.held.by === 'courier' && !courierCfg && d.company) {
              courierCfg = { companies: [String(d.company)], stock: { all: 0, sizes: {} }, city_id: null };
              buildCourier();
            }
            refreshStock();
          }
        }
        var oi = -1;
        cfg.offers.forEach(function (o, i) { if (oi < 0 && o.id === (state.held ? d.offer : d.wanted || d.offer)) oi = i; });
        if (oi >= 0 && !offerNodes[oi].node.hidden) { state.offer = oi; state.wanted = oi; }
        if (size && d.variant) {
          size.value = String(d.variant);
          if (size.selectedIndex < 1 || sizeOff()) size.value = '';
          else state.sizeWanted = Number(d.variant);
        }
        refreshStock();
        if (d.where) {
          f.where.value = String(d.where);
          if (f.where.value === String(d.where) && /^[cs]:/.test(f.where.value)) pickWhere(true); // M1a: no lo eligió él ahora
          else f.where.value = '';
        }
        f.address.value = String(d.address || '');
        f.reference.value = String(d.reference || '');
        if (cfg.express && d.express && expInput) { expInput.checked = true; state.express = true; }
        if (d.payment) state.payment = String(d.payment);
        // M1a (G4): su «Pagar ahora» ya se contó en la página de antes (no es pago:ahora_heredado); si vuelve a «al recibir», sí
        // cuenta pago:cambio_a_recibir y envio:al_recibir_tras_ahora
        if (state.payment === 'pago_movil' && kind() === 'cod') tappedNow = true;
        if (never() && d.home_pay) state.homePay = String(d.home_pay);
        if (courierCfg && kind() === 'courier') {
          c.id.value = String(d.id || '');
          if (d.r_name || d.r_phone) {
            c.rName.value = String(d.r_name || '');
            c.rPhone.value = String(d.r_phone || '');
            c.rNameRow.hidden = false;
            c.rPhoneRow.hidden = false;
            c.otherBtn.hidden = true;
          }
          if (d.company && courierCfg.companies.indexOf(d.company) >= 0) {
            c.pendingOffice = !d.missing && d.office ? String(d.office) : null;
            pickCompany(d.company);
            if (d.missing) { setMissing(true, true); c.officeText.value = String(d.office_text || ''); }
          }
        }
        state.extra = !!d.extra;
        g4Restore(r.m); // (unión) lo que ya contó la página de antes
        state.reached = true;
        started = true; // (revisión) ya empezó antes de ir al banco: «start» y el InitiateCheckout no salen otra vez
        update();
        draft.last = JSON.stringify(draftData()); // lo que ya tiene el servidor: no se vuelve a mandar
        // (revisión) el paso 2 también pasa por la revisión: en esas 2 horas pudo llegar el tope del día o apagarse el formulario
        if (r.stage === 2 && twoStep() && !dataErrors(true).length) {
          state.restored = true; // 2C: al entrar al paso 2, cuenta «recargó en el paso 2»
          goPay(typeof r.shown === 'number' ? r.shown : null);
        }
        return true;
      } catch (e) { return false; }
    }
    // El envío con pago móvil que quedó sin respuesta (una marca de su WhatsApp, no el número escrito; se borra al entrar el pedido
    // o a las 24 horas). Dice si ya había uno de ese WhatsApp (se queda el primero)
    function sentMark(phone) {
      if (!storable) return false;
      var h = phoneMark(phone);
      var rec = store(SENT_KEY);
      if (rec && rec.h === h && Date.now() - rec.at < 864e5) return true;
      store(SENT_KEY, { at: Date.now(), h: h, contact: cfg.contact || null });
      return false;
    }
    function sentAge(phone) {
      if (!storable) return null;
      var rec = store(SENT_KEY);
      if (!rec || typeof rec.at !== 'number') return null;
      var age = Date.now() - rec.at;
      if (age >= 864e5 || age < -60000) { unstore(SENT_KEY); return null; }
      return rec.h === phoneMark(phone !== undefined ? phone : f.phone.value) ? age : null;
    }
    // Lo mandó hace menos de 30 minutos: el servidor lo reconoce como el mismo pedido (un reenvío)
    function recentSend() { var a = sentAge(); return a !== null && a < SEND_MS; }
    // Lo mandó hace más de 30 minutos y no le llegó la respuesta: puede que ya haya entrado. (revisión) También sin «Tu WhatsApp»:
    // reenviarlo crearía otro pedido ya pagado
    function maybeSent() { var a = sentAge(); return a !== null && a >= SEND_MS; }
    // (unión) un reenvío automático que ya llegaría tarde (LATE_MS): no se manda; el aviso «Puede que tu pedido ya haya entrado»
    function tooLate(phone) { var a = sentAge(phone); return a !== null && a >= LATE_MS; }
    function lateStop() {
      busy(false);
      draftHold(false);
      showMaybeSent();
      setButton();
    }
    function showMaybeSent() {
      // (unión) fuera del paso 2 (o sin él) el aviso va donde se lee: debajo del botón
      if (!p2 || state.stage !== 2) {
        msg.textContent = t.pay_maybe_sent || t.send_failed;
        showContact();
        return;
      }
      p2.maybe.textContent = t.pay_maybe_sent;
      p2.maybe.hidden = false;
      msg.textContent = '';
      showContact();
      try { p2.maybe.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { /* nada */ }
    }
    // La vista previa del paso 2 (desde el panel): datos de muestra, sin pedir nada al servidor
    function previewPay() {
      try {
        f.name.value = 'María Pérez';
        f.phone.value = '0414 1234567';
        var opt = Array.prototype.filter.call(f.where.options, function (o) { return /^[cs]:/.test(o.value); })[0];
        if (opt) { f.where.value = opt.value; pickWhere(); }
        else state.where = { kind: 'cod', id: 0, name: (cfg.cities[0] && cfg.cities[0].name) || 'Caracas' };
        f.address.value = 'Av. Principal, edificio 12';
        if (size && !size.value) {
          for (var i = 1; i < size.options.length; i++) { if (!size.options[i].disabled && size.options[i].getAttribute('data-sold') !== '1') { size.value = size.options[i].value; break; } }
        }
        if (kind() === 'courier' && courierCfg && !state.company) state.company = courierCfg.companies[0];
        state.payment = 'pago_movil';
        update();
        showPay();
      } catch (e) { /* la vista previa sigue en el paso 1 */ }
    }
    if (twoReady && !PREVIEW) {
      // el botón «atrás» del celular en el paso 2 vuelve al paso 1, sin salir de la landing
      window.addEventListener('popstate', function () { if (root === form && state.stage === 2) { paso2('cambiar_datos'); showData(); } });
    }
    function done(res, preview) {
      draftStop();
      savingTries = 0;
      // 2B: el pedido entró: se borra lo guardado en este teléfono
      if (!preview) { unstore(KEEP_KEY); unstore(SENT_KEY); }
      // (revisión) y la entrada del paso 2 en el historial: así «atrás» después de «gracias» sale de la página a la primera
      if (!preview) { try { if (history.state && history.state.nvfPay) history.back(); } catch (e) { /* nada */ } }
      // .168: los eventos que dice el servidor (el "pedido hecho" siempre; el Purchase si sale al pedir). Píxel B: también en un
      // «repetido» (la respuesta del primero pudo no llegar), una sola vez por navegador y con el mismo eventID. (unión, revisión del
      // envío) También en un «repetido» con cambios: en 2 pasos, al volver del banco la foto se sube otra vez (otra captura, otro
      // monto u otro teléfono del pago = «con cambios») y, si la primera respuesta se perdió, el Purchase del navegador no salía
      var events = res.events || (res.event ? [{ name: 'Purchase', id: res.event.id, value: res.event.value, currency: res.event.currency, num_items: res.event.num_items }] : []);
      if (!preview) fireEvents(events);
      var paid = (res.payment || paying()) === 'pago_movil';
      var advisor = (res.payment || paying()) === 'asesora';
      // .242 (tienda-4): si lo volvió a enviar con algo distinto, lo guardamos y una asesora lo confirma por WhatsApp
      // el mismo pedido otra vez, sin cambios: ya lo tenemos (y no se le lleva solo a WhatsApp: pudo haber escrito ya). Solo si este
      // navegador ya le había dado las gracias por él: con mala señal el pedido entra, la respuesta se pierde y el reintento contesta
      // «repetido» sin que haya visto nada: para él es la primera vez (el texto, el salto a WhatsApp y el Lead de siempre)
      var known = !preview && !!store('nvf-ok:' + res.order);
      if (!preview) store('nvf-ok:' + res.order, 1);
      var again = !!res.duplicate && (!!res.changed || known);
      var same = again && !res.changed;
      var text = again ? fill(!same ? t.repeat_changed_text : (res.whatsapp && t.repeat_done_text) || t.repeat_text, { pedido: res.order })
        : (paid ? (res.after_hours ? fill(t.thanks_prepaid_closed, { horario: res.hours || '', cuando: res.when || '' }) : t.thanks_prepaid_open)
          : advisor ? (res.after_hours && res.when && t.thanks_advisor_closed ? fill(t.thanks_advisor_closed, { cuando: res.when, horario: res.hours || '' }) : t.thanks_advisor)
            : !res.whatsapp && !preview && t.thanks_text_plain ? t.thanks_text_plain : t.thanks_text); // sin enlace no se le promete WhatsApp
      // La marca (22/12/2026): «Qué pasa después», con lo primero ya hecho. Quien pagó en horario lo lee ahí («Profesional»: su texto de
      // siempre va en el segundo paso); fuera de horario se queda el texto con el horario
      var steps = doneSteps(res, paid, advisor, preview, again);
      var title = paid ? t.thanks_prepaid_title : t.thanks_title;
      var go = res.whatsapp && (again ? res.changed : (paid || advisor)) ? el('p', { class: 'nvf-done-sub', text: t.thanks_go_whatsapp }) : null;
      var box = el('div', { class: 'nvf-done' + (pro ? ' is-pro' : '') + (isFlat(form) ? ' nvf-flat' : ''), role: 'status' }, [
        pro ? el('div', { class: 'nvf-ok', 'aria-hidden': 'true', html: ICONS.check }) : null,
        el('h3', { text: fill(title, { pedido: res.order }) }),
        pro && String(title).indexOf('{pedido}') < 0 ? el('div', { class: 'nvf-done-sub', text: fill(t.pro_thanks_order, { pedido: res.order }) }) : null,
        pro ? sep(el('div')) : null,
        pro && paid && steps && !res.after_hours ? null : el('p', { text: text }),
        steps,
        pro ? null : go
      ]);
      if (res.whatsapp) {
        if (pro) sep(box);
        var a = el('a', { href: res.whatsapp, rel: 'noopener', text: t.thanks_button });
        a.addEventListener('click', function () { goWhatsapp(res); });
        box.appendChild(a);
        if (pro && go) box.appendChild(go);
      }
      form.parentNode.replaceChild(box, form);
      root = box;
      box.scrollIntoView({ behavior: 'smooth', block: 'center' });
      chatLater(); // el botón «¿Dudas?» no tapa el de WhatsApp (también donde el navegador no avisa que el formulario cambió)
      // quien pagó por adelantado lee primero lo de su pago (y el horario, si es de noche)
      if (res.whatsapp && !preview && !same) setTimeout(function () { goWhatsapp(res); location.href = res.whatsapp; }, paid ? 6000 : 1800);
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
      // 2C: payment = «llegó al pago»: solo la forma de pago con la que vio la cuenta (en 2 pasos, siempre el pago móvil). Nunca la
      // foto ni el teléfono del pago. Una vez que llegó queda (aunque vuelva al paso 1: pudo haber pagado)
      return { name: f.name.value.trim(), phone: f.phone.value.trim(), offer: o ? o.id : null, variant: size && size.value ? Number(size.value) : null,
        city: w && w.kind === 'cod' ? w.id : null, state: w && w.kind === 'courier' ? w.state : null, payment: state.reached ? 'pago_movil' : null };
    }
    // beacon: al salir de la página; blocked: tocó «CONFIRMAR» y no entró (se manda aunque no haya cambiado nada); fresh (2C): en el
    // paso 2 se manda aunque no haya cambiado nada, para que el borrador no pase a «sin terminar» mientras paga
    function draftSend(beacon, blocked, fresh) {
      if (!draft.on || draft.done || (draft.sending && !blocked)) return;
      try {
        clearTimeout(draft.timer);
        draft.timer = null;
        var x = draftData();
        if (x.name.length < 3 || !phoneOk(x.phone)) return;
        var key = JSON.stringify(x);
        if (key === draft.last && !blocked && !fresh) return;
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
      // 2C: en el paso 2, salir de la página (al banco u otra app, pero también recargarla o cerrarla: el navegador la esconde
      // antes) o volver refresca el borrador y se cuenta. Lo contado sale enseguida: la página escondida puede no volver
      if (root === form && state.stage === 2) {
        if (document.visibilityState === 'hidden') {
          paso2('salio');
          saveStep(); // (unión) con lo ya contado (la cuenta, la foto): si la página se recarga, no se cuenta otra vez
          flush();
          draftSend(true, null, true);
          return;
        }
        if (paso2Seen.salio) paso2('volvio');
        draftSend(false, null, true);
        return;
      }
      if (document.visibilityState === 'hidden' && draft.timer) draftSend(true);
    });
    // 2C (pregunta 4: sin reloj para el cliente): mientras está en el paso 2 con la página a la vista, el borrador se refresca cada 4
    // minutos (pasa a «sin terminar» a los 15 sin tocarlo). Con la página escondida el teléfono suele frenar esto: por eso también
    // al salir y al volver
    if (draft.on) {
      setInterval(function () {
        if (root === form && state.stage === 2 && document.visibilityState !== 'hidden') draftSend(false, null, true);
      }, 4 * 60 * 1000);
    }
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
    setProgress();
    track('view');
    // 2B: la vista previa del paso 2, o lo que el cliente dejó guardado en su teléfono (volvió del banco)
    if (PREVIEW_PAY) previewPay();
    else restoreStep();
    recover();
  }

  /* ---------- arranque ---------- */
  // (unión, revisión del envío) Volvió del banco y la configuración no carga (mala señal) o el formulario se apagó: si en este
  // teléfono quedó que ya vio la cuenta (nvf_p1_, 2 horas) o que mandó un pago móvil sin respuesta (nvf_envio_, 24 horas), pudo haber
  // pagado. Releasit le haría un pedido al recibir sobre algo ya pagado: en su lugar, un aviso corto con el WhatsApp de la regla 83
  // (guardado con lo suyo). Devuelve ese WhatsApp ({} si no se guardó) o null si no hay nada vigente
  function paidPending() {
    try {
      var now = Date.now();
      var k = store('nvf_p1_' + P), s = store('nvf_envio_' + P);
      var kOk = !!k && typeof k.at === 'number' && now - k.at <= 2 * 3600 * 1000 && k.at - now <= 60000;
      var sOk = !!s && typeof s.at === 'number' && now - s.at < 864e5 && s.at - now <= 60000;
      if (!kOk && !sOk) return null;
      var c = (kOk && k.contact) || (sOk && s.contact) || null;
      return c && c.number ? c : {};
    } catch (e) { return null; }
  }
  function pendingNotice(mount, contact) {
    try {
      hideReleasit();
      var text = 'No pudimos cargar el formulario. Si ya hiciste tu pago, no lo hagas otra vez: escríbenos por WhatsApp'
        + (contact.text ? ' al ' + contact.text : '') + ' con la foto de tu pago y te decimos si ya tenemos tu pedido.';
      var box = el('div', { class: 'nvf-notice nvf-contact-box', role: 'status' }, [el('div', { text: text })]);
      if (contact.number) {
        box.appendChild(el('a', { class: 'nvf-contact', href: 'https://wa.me/' + String(contact.number).replace(/\D+/g, ''), target: '_blank',
          rel: 'noopener', text: 'Escribir por WhatsApp' }));
      }
      mount.appendChild(box);
    } catch (e) { /* nada */ }
  }
  // Por qué salió Releasit (dueño, 28/12/2026, «Sí, apruebo la ficha»): solo contar, sin cambiar lo que hace la página. En qué se fue
  // la carga: en el editor de Shopify, porque el cliente se fue mientras cargaba, pasaron los 4 segundos, el servidor contestó mal o
  // no hubo conexión (o la dirección no tiene permiso: el navegador no los distingue)
  function loadReason(e, left) {
    try {
      if (window.Shopify && window.Shopify.designMode) return 'editor';
      if (left) return 'salio';
      var m = String((e && e.message) || '');
      if (m === 'timeout') return 'tiempo';
      return /^status \d/.test(m) || (e && e.name === 'SyntaxError') ? 'servidor' : 'red';
    } catch (x) { return 'red'; }
  }
  function start() {
    var mount = document.getElementById('nuviora-pedido');
    if (!mount) {
      mount = el('div', { id: 'nuviora-pedido' });
      script.parentNode.insertBefore(mount, script);
    }
    if (!P || !BASE) return;
    var from = Date.now(), left = false;
    function leaving() { left = true; }
    // Solo mientras carga: un «beforeunload» puesto para siempre le quita al navegador el «atrás» instantáneo
    function watchLeave(on) {
      try { ['beforeunload', 'pagehide'].forEach(function (n) { window[on ? 'addEventListener' : 'removeEventListener'](n, leaving); }); } catch (e) { /* nada */ }
    }
    watchLeave(true);
    var timer;
    var timeout = new Promise(function (resolve, reject) { timer = setTimeout(function () { reject(new Error('timeout')); }, 4000); });
    var url = BASE + '/tienda/productos/' + encodeURIComponent(P) + '?tasa=' + encodeURIComponent(RATE) + '&precio=' + encodeURIComponent(PAGE_PRICE) + (PREVIEW ? '&prueba=1' : '') + (TEAM ? '&equipo=1' : '');
    Promise.race([fetch(url).then(function (r) { if (!r.ok) throw new Error('status ' + r.status); return r.json(); }), timeout])
      .then(function (c) {
        clearTimeout(timer);
        watchLeave(false);
        var took = Date.now() - from;
        if (!c || !c.enabled || !c.offers || !c.offers.length || !c.cities) { // apagado: queda Releasit
          var pend = PREVIEW ? null : paidPending();
          if (pend) pendingNotice(mount, pend); // (unión) salvo a quien pudo haber pagado
          return;
        }
        // .172: sin stock en ninguna parte no sale nada, ni Releasit (dueño: "no sale agotado ni nada")
        // M1a (G2): las visitas que no vieron el formulario
        // Nunca «Agotado»: sin stock en ninguna parte sí sale (se pide al recibir). available sigue diciendo que no hay para que una
        // página de antes, todavía en caché, no muestre un formulario sin ningún lugar para elegir
        if (c.available === false && !(c.never_sold_out && c.cities.length) && !PREVIEW) { cfg = c; hideReleasit(); once('carga:agotado'); return; }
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
        once('carga:' + (took < 1000 ? 'menos_1s' : took < 2000 ? '1_a_2s' : '2_a_4s'));
        chatStart(); // el chat en las landings: solo con el formulario ya dibujado
      })
      .catch(function (e) {
        clearTimeout(timer);
        watchLeave(false);
        var pend = PREVIEW ? null : paidPending();
        if (pend) { pendingNotice(mount, pend); return; } // (unión) quien pudo haber pagado: nunca Releasit
        once('carga_falla:' + loadReason(e, left)); // antes de fallback(), que manda lo contado
        fallback('load');
      });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
