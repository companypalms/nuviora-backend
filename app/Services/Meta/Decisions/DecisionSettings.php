<?php

namespace App\Services\Meta\Decisions;

use App\Models\Setting;

/**
 * Los números con los que decide el dueño (Etapa 5, paso 2), en settings con la clave meta.decisions. Se cambian en
 * Meta Ads › Reglas sin tocar código. Los valores iniciales son los de su entrevista y su manual (2026-10-30); los de
 * video los aprobó con la ficha del paso 2 (sus 3 % y 2 % son de CTR único).
 * "×C" = veces el CPA objetivo de esa ciudad.
 */
class DecisionSettings
{
    public const KEY = 'meta.decisions';

    /** clave => [valor inicial, mínimo, máximo] */
    public const FIELDS = [
        // Estados de un anuncio o batch (con su gasto y sus compras de todo el período)
        'no_data_cpa' => [1.0, 0.1, 10],        // gasto < 1×C = sin datos
        'loser_spend_cpa' => [2.0, 0.5, 20],    // gasto ≥ 2×C con 0 o 1 compra = perdedor
        'evaluation_cap_cpa' => [3.0, 1, 30],   // con 2+ compras y CPA ≥ BE: en evaluación hasta 3×C
        // .127 (dueño, 2026-11-09: "sí acepto gastar 3C" cuando sus variables —hook rate, hold rate, etcétera— son buenas): un
        // perdedor por 0 o 1 compra con buenas señales (2 buenas y ninguna floja) no se apaga a 2×C: se le da hasta 3×C
        'patience_cpa' => [2.5, 1, 30],         // .186: 3 → 2,5 y solo con 1 compra
        // .101 (dueño, 2026-11-04): con menos de 20 compras, perdedor por el BE solo con el CPA 20 % o más encima
        'loser_be_margin_pct' => [10, 0, 100],         // .186: 20 → 10 %
        'loser_be_margin_purchases' => [10, 2, 1000],  // .186: 20 → 10 compras
        // .187 (dueño, 2026-11-28: "si el creativo está en BE pero la campaña está saludable… no se debe tocar. Los creativos en BE
        // solo se deben tocar si está afectando a la campaña general"): "Vigila" mira la campaña. Está sana con su CPA de 3 días como
        // mucho este % encima de C (y debajo del BE)…
        'healthy_above_c_pct' => [10, 0, 100],
        // …y ahí no se apaga el creativo que en su semana vende como mucho este % encima del BE
        'watch_above_be_pct' => [20, 0, 200],
        // .120 (dueño, 2026-11-09): una campaña con C y sin BE no se queda sin límite: se estima en C × esto hasta que ponga el real
        'be_estimate_mult' => [1.5, 1, 5],
        // .121: un perdedor que en los últimos 3 días vendió esto o más con el CPA en C o debajo se recuperó: no se apaga
        'recovered_purchases' => [2, 1, 100],
        'promising_purchases' => [3, 1, 100],   // 3+ compras con CPA ≤ C = prometedor
        'proven_purchases' => [5, 1, 100],      // 5+ compras con CPA ≤ C = PROVEN
        // Embudo y frecuencia alta (frecuencia de los 3 días cerrados). .123: la frecuencia alta es solo un aviso, no frena la subida
        'funnel_middle_from' => [1.3, 1, 5],
        'funnel_bottom_above' => [1.5, 1, 5],
        'saturation_from' => [1.6, 1, 5],
        // Qué cambió (3 días contra los 3 anteriores o contra todo el período)
        'freq_rise_pct' => [15, 1, 200],
        'ctr_drop_pct' => [15, 1, 100],
        'cpm_rise_pct' => [20, 1, 300],
        'conv_drop_pct' => [25, 1, 100],
        'tracking_low_pct' => [80, 1, 100],     // Meta ve menos del 80 % de los pedidos reales = problema de tracking
        'tracking_high_pct' => [110, 100, 300],
        // Video: bueno desde / flojo debajo de (en %)
        'hook_good' => [40, 0, 100], 'hook_weak' => [30, 0, 100],
        'hold_good' => [40, 0, 100], 'hold_weak' => [30, 0, 100],
        'ctr_good' => [3, 0, 100], 'ctr_weak' => [2, 0, 100],
        'visit_ok' => [70, 0, 100], 'visit_leak' => [55, 0, 100],
        // .80: "justo después del hook" es el hold rate (hold_weak); el 25 % sobre las reproducciones ya no decide nada
        'retention_body' => [40, 0, 100],       // de los que llegan al 25 %, menos del 40 % llega al 75 % = se van en el medio
        'retention_end' => [50, 0, 100],        // de los que llegan al 75 %, menos del 50 % termina = se van al final
        'watch_good' => [30, 0, 100], 'watch_weak' => [15, 0, 100], // tiempo medio sobre la duración
        'winners_gap_pct' => [20, 1, 100],      // 20 % o más debajo de la mediana de los ganadores del producto = flojo
        // Estados automáticos de los creativos
        'archive_days' => [14, 1, 365],
        // Paso 2b — qué hacer con cada campaña (producto × ciudad)
        'scale_min_purchases' => [10, 1, 1000],  // escalar con 10+ compras en los 3 días
        // .79 (dueño, 2026-11-02): cuánto subir según qué tan debajo de C está el CPA de 3 días; nunca más del 20 % en 24 horas
        'scale_mid_below_pct' => [10, 1, 90],    // +15 % si está entre un 10 % y un 25 % debajo de C
        'scale_big_below_pct' => [25, 1, 90],    // +20 % si está un 25 % o más debajo de C
        'scale_big_pct' => [20, 1, 20],
        'scale_mid_pct' => [15, 1, 20],
        'scale_small_pct' => [10, 1, 20],        // menos de un 10 % debajo de C
        'decrease_pct' => [20, 1, 20],           // −20 % si sigue en el BE o encima… (.190: nunca más de 20 %, la regla del dueño)
        // .220: «bajar 2 días después de intervenir» y «pausar a los 5» se reemplazaron por la escalera (floor_budget, floor_days)
        // .123 (dueño, 2026-11-09): entre C y BE, un cambio grande a la vez: primero el batch nuevo y, si en 3 días cerrados no
        // volvió a C, devolver la última subida (una de los últimos 14 días); después de cada cambio, otros 3 días cerrados
        'band_wait_days' => [3, 1, 30],
        'band_undo_days' => [14, 1, 90],
        // .144 (dueño, 2026-11-14): una subida a la vez; a los días cerrados se revisa, y si lo que deja por día cayó, se devuelve
        'raise_wait_days' => [3, 1, 14],
        'raise_drop_pct' => [10, 0, 100],
        // .185 (dueño, 2026-11-28: "priorizar la ganancia neta"): toda la escalera de subidas de estos días se compara con la
        // semana antes de la primera (0 = no se mira); y una subida devuelta queda de techo hasta un batch nuevo con el CPA de
        // 3 días este % debajo de C
        'climb_days' => [21, 0, 60],
        // .187 (la revisión del 2026-11-28: con una subida sola, 7 días no alcanzan para saber si dejó más o menos; la suerte de
        // cada día pesa más): la escalera se juzga cuando el presupuesto ya está este % encima de donde empezó
        'climb_min_pct' => [40, 0, 200],
        'ceiling_below_pct' => [10, 1, 50],
        // .125 (dueño, 2026-11-09: "sí debemos establecer un límite… dependiendo de su CPA y si hicimos cambios y no mejoró"; "puede
        // ser que la campaña se esté comenzando a recuperar"): una campaña que en 14 días vendió en el BE o encima (con 10×C
        // gastado) y en los últimos 3 días también, se pausa; el producto entero así, con 2 batches o más lanzados, es una misión
        // para decidir. Y si los datos de Meta tienen más de 6 horas, se avisa
        'chronic_days' => [5, 3, 60],            // .186: 14 → 5 días (primero un batch nuevo; si no funciona, pausar)
        // .187 (dueño, 2026-11-28: "se le debe dar máximo a ese batch 2 días. 3 es demasiado tiempo, si no funciona perderíamos
        // dinero en vano"): los días cerrados que se le dan al batch nuevo antes de pausar la ciudad
        'chronic_batch_days' => [2, 1, 14],
        // .220 (dueño, 11/12/2026): la escalera de una campaña que no deja dinero en 3 días: batch (sus días, chronic_batch_days) →
        // bajar al mínimo (floor_budget, con floor_days días cerrados) → pausar. Se juzga con ladder_min_cpa×C gastado en esos 3
        // días; con few_running_ads anuncios corriendo o menos no se pausa mientras haya batches: se lanzan few_launch
        'ladder_min_cpa' => [3, 1, 50],
        'floor_budget' => [25, 5, 1000],
        'floor_days' => [2, 1, 14],
        // .233 (meta-ads-7; dueño, 14/12/2026: "solo cuenta como «ya probé el mínimo» una bajada que dejó el presupuesto en $30 o
        // menos"): una bajada más arriba (un −10 % a mano, «Devolver la subida») no salta el paso del mínimo. Nunca vale menos
        // que floor_budget (MetaDecisions::plan usa el mayor de los dos)
        'floor_tested_max' => [30, 5, 1000],
        'few_running_ads' => [2, 0, 20],
        'few_launch' => [2, 1, 5],
        // .221 (dueño, 11/12/2026, DrainBlast): en el mínimo y sin nada en la banca no se pausa: se le pide un batch urgente al líder
        // y se esperan estos días cerrados a que llegue
        'batch_wait_days' => [3, 1, 14],
        // .233, el tope (meta-ads-3; el dueño todavía no lo eligió: se deja como número de «Reglas»): una ciudad con el pedido urgente
        // bloqueado (no se pudo pedir: producto Malo, sin ángulo, sin ciudad o batch descartado) que lleva estos días cerrados así
        // y en esos días no dejó dinero (compras × BE − gasto ≤ 0, la cuenta de la .126) se pausa. 0 = nunca (sin tope). La ficha
        // obligatoria (dueño, 15/12/2026): la ficha que falta no cuenta, ni los días ni la pausa (BatchAsks::isProfile)
        'batch_blocked_max_days' => [7, 0, 60],
        'chronic_min_cpa' => [5, 1, 500],         // .186: 10 → 5×C
        'drop_min_batches' => [1, 0, 20],         // .186: 2 → 1 batch nuevo
        'drop_days' => [7, 3, 60],                // .186: el producto entero, 7 días (antes los 14 de la campaña)
        'sync_stale_hours' => [6, 1, 72],
        'relaunch_batches' => [3, 1, 10],        // .117: una campaña apagada se prende con 3 batches nunca publicados en esa ciudad
        // .188 (dueño, 2026-11-28: "si dejamos toda la campaña en manos de solamente 2 o 3 creativos… no le estamos dando suficiente
        // variedad a Meta"): una ciudad con menos de estos creativos prendidos pide un batch (además de los 2 batches vivos)
        'min_live_creatives' => [4, 0, 20],
        // .188 (dueño, 2026-11-28: "que esté en liquidación solo significa que no conseguimos más de esos productos con los
        // proveedores. Pero si quedan bastantes unidades todavía en stock hay que tratar de ganarle las máximas unidades a esas,
        // ahora, cuando ya queden pocas, entonces sí se puede permitir que estén en BE"): en liquidación, una ciudad con unidades
        // para estos días de ventas o más sigue las reglas de siempre; con menos, se acepta vender en el BE…
        'liquidation_low_days' => [7, 1, 60],
        // …pero si en los días sin dejar dinero (chronic_days) está más de este % encima del BE, se pausa la ciudad
        'liquidation_be_margin_pct' => [10, 0, 100],
        'startup_min_mult' => [2.5, 1, 10],      // presupuesto de arranque = C × batches nuevos × 2,5 a 3
        'startup_max_mult' => [3, 1, 10],
        'mins_ok_pct' => [40, 0, 100],           // los mínimos de los ad sets: hasta el 40 % del presupuesto, bien
        'mins_review_pct' => [50, 0, 100],       // hasta 50 % revisar; más, no
        // .124 (dueño, 2026-11-09): el gasto mínimo de un batch es solo mientras se prueba: se pide quitarlo cuando ya tiene
        // veredicto en esa ciudad o, si no, a los 7 días de prendido
        'min_spend_days' => [7, 1, 60],
        // .140 (dueño, 2026-11-12): bajar el precio de un producto Bueno solo con el CPA real de 14 días 40 % o más debajo del
        // C ("solo cuando el espacio es muy claro"); un escalón de hasta 10 %; el C nuevo, al menos 25 % encima del CPA real.
        // Después se mide 7 días antes contra 7 después con la ganancia en dólares (reemplaza "probar bajar de a $2")
        'price_room_pct' => [40, 5, 90],
        'price_step_max_pct' => [10, 1, 50],
        'price_cushion' => [1.25, 1, 3],
        'price_min_purchases' => [20, 1, 1000],  // compras de Meta en esos 14 días
        'price_watch_days' => [7, 3, 30],
        'stock_warn_days' => [3, 1, 90],         // .79: avisar "poco stock" con menos de 3 días de ventas (el stock ya no frena la subida)
        // .101: con 5+ pedidos esperando stock (de los últimos 14 días) en una ciudad: aviso con lo gastado y no se sube ahí
        'stock_waiting_min' => [5, 1, 1000],
        // .111 (dueño, 2026-11-06): después de un cambio grande en una campaña (subir o bajar el presupuesto, un batch nuevo,
        // volver a prenderla), 24 horas sin otro cambio grande ahí; y un anuncio nuevo no se apaga antes de 24 horas
        'change_wait_hours' => [24, 0, 168],
        'new_ad_hours' => [24, 0, 168],
        // Paso 4 — la cola de producción y la banca (el manual: 1–2 batches aprobados sin testear por producto)
        // .100: un batch a la vez por producto: la reserva es 1 (o 0: solo cuando una ciudad lo necesita)
        'bank_min' => [1, 0, 1],
        'bank_max' => [2, 0, 10],
        'batch_pieces' => [3, 1, 10],            // piezas (anuncios) por batch
        'video_editors' => [2, 0, 50],
        'batches_per_editor' => [2, 0.5, 20],    // por editor por día…
        'corrections_pct' => [30, 0, 100],       // …más ≈30 % de correcciones
        'due_days' => [1, 0, 30],                // plazo de un encargo al aprobarlo
        // .88: la reserva y los batches de inicio de un producto nuevo, para dentro de 2 días; el pronóstico de los editores
        'reserve_due_days' => [2, 0, 30],
        'corrections_days' => [1, 0, 10],        // .89: después de la entrega, las correcciones del líder (entrega + 1 = lista)
        'new_products_month' => [4, 0, 60],      // productos nuevos al mes (dueño: "1 por semana")…
        'start_batches' => [3, 0, 10],           // …con 3 batches de inicio cada uno
        'batch_life_days' => [7, 1, 90],         // lo que dura un batch bueno, mientras no haya historia en Meta
        // .116: con 3 batches perdidos seguidos un ángulo (o un creativo, con sus iteraciones) descansa 14 días
        'angle_rest_batches' => [3, 1, 20],
        'angle_rest_days' => [14, 1, 365],
        // .166 (dueño, 2026-11-20): un ganador apagado descansa 14 días y se revive con una copia, si en esa ciudad tuvo 20+
        // compras y su CPA de toda su vida quedó debajo del punto medio entre la C y el BE; a los 10 revividos juzgados se decide
        'revive_rest_days' => [14, 1, 365],
        'revive_min_purchases' => [20, 1, 1000],
        'revive_measure' => [10, 1, 100],
        // .139 (dueño, 2026-11-12: "los recursos son finitos… determinar si un producto es bueno, regular… o malo y no vale la
        // pena seguir renovando creativos"): la etiqueta de cada producto por su efectividad, con sus pedidos maduros sin los
        // que esperaron stock. Eligió Bueno desde 55 % y Malo debajo de 45 % (Solo Brillo no cuenta: es la excepción). `.147`
        // (dueño, 2026-11-16: "debemos bajar la etiqueta del 45% al 40% igual que la de la primera lectura"; ResistBarPro salía
        // Malo con 44 % y dejando ~$40 por día): Malo debajo de 40 % también en la lectura completa
        'worth_good_pct' => [55, 1, 100],
        'worth_bad_pct' => [40, 1, 100],
        // "En dos tiempos": con 30 pedidos solo se dice Malo si está claramente mal (debajo de 40 %); con 50, las líneas de arriba
        'worth_early_orders' => [30, 10, 200],
        'worth_early_bad_pct' => [40, 1, 100],
        'worth_full_orders' => [50, 10, 500],
        'worth_min_days' => [7, 1, 30],          // los productos grandes juntan 50 pedidos en un día: al menos los últimos 7
        'worth_max_days' => [60, 14, 120],
        'worth_rescue_gain' => [500, 0, 100000], // efectividad mala con $500+ de ganancia en 4 semanas: Regular, no Malo
        // Paso 6a — las landings: con menos no se opina
        'landing_min_clicks' => [100, 1, 100000],   // de la visita
        'landing_min_visits' => [300, 1, 1000000],  // de la compra
        // Paso 6b — los encargos de landing y su test antes/después con los mismos anuncios
        'landing_due_days' => [2, 0, 30],             // plazo al aprobarlo
        'landing_test_before_days' => [7, 1, 60],     // antes: los 7 días anteriores a publicar
        'landing_test_min_days' => [3, 1, 60],        // después: al menos 3 días…
        'landing_test_max_days' => [14, 1, 90],       // …y como mucho 14
        'landing_test_min_purchases' => [10, 1, 1000], // muestra de cada lado
        'landing_test_min_visits' => [300, 1, 1000000],
        'landing_test_win_pct' => [15, 1, 100],       // gana o pierde si la compra cambia 15 % o más
        // Paso 6c — cuántos encargos de landing proponen las reglas por día (uno por landing, lo más grave primero)
        'landing_proposals_max' => [3, 0, 20],
        // La prueba de una referencia (PLAN-CALIDAD-DE-CREATIVOS, paso 11; los números, del dueño, 24/12/2026): con estos días ya es un ganador; con estas
        // copias además, un súper ganador; con estas vistas, vale la pena probarlo
        'ref_days' => [20, 1, 365],
        'ref_copies' => [3, 1, 1000],
        'ref_views' => [100000, 1000, 1000000000],
        // Lo que se repite (paso 14): el mismo punto en estas piezas de sus últimas tantas; y las limpias seguidas que acortan su lista
        'piece_repeat' => [3, 2, 10],
        'piece_repeat_window' => [10, 3, 50],
        'piece_short_after' => [10, 3, 100],
        // Lo que se mide de cada video (pasos 17 y 18): la toma más larga y el espacio sin voz que se aceptan, y cuánto se espera para entregar
        'piece_shot_max' => [3, 1, 30],
        'piece_gap_max' => [0.5, 0.1, 5],
        'piece_wait_min' => [10, 1, 60],
        'piece_alerts_max' => [5, 1, 10],
        // Lo más que gasta la IA que mira los creativos en un mes, en dólares (paso 19)
        'piece_ai_month_usd' => [40, 0, 1000],
    ];

    /** Se puede apagar sin publicar: los estados vuelven a quedar como estén. */
    public const SWITCHES = ['auto_statuses' => true,
        // .219: cada batch que llega a la banca queda «por revisar» para el dueño en «Tu día» (apagado: no sale nada)
        'owner_review' => true,
        // La checklist antes de entregar (PLAN-CALIDAD-DE-CREATIVOS, paso 4). Apagada: se entrega sin ella
        'piece_checklist' => true,
        // Medir los videos, que los mire la IA, y que lo que dice la IA le llegue al editor (pasos 17, 19 y 20). Empiezan apagados: PieceWatch
        'piece_measure' => false, 'piece_ai' => false, 'piece_ai_editor' => false,
        // Que la IA diga además si cada archivo es TOFU, MOFU o BOFU, y le avise al líder de una BOFU (PieceStage). Apagado hasta probarlo
        'piece_ai_stage' => false,
        // Que la IA compruebe si cada creativo cumple lo que pedía su batch (PiecePurpose). Apagado hasta probarlo
        'piece_ai_purpose' => false];

    public function get(): array
    {
        return self::normalize(Setting::get(self::KEY));
    }

    /** Guarda lo que mandó la pantalla; lo que no venga o no tenga sentido queda como estaba. */
    public function save(array $input): array
    {
        $values = self::normalize(array_merge($this->get(), $input));
        Setting::set(self::KEY, $values);

        return $values;
    }

    /** Los valores con sus límites (PHP puro). Un número fuera de rango vuelve al inicial. */
    public static function normalize(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : (is_string($stored) ? (json_decode($stored, true) ?: []) : []);
        $out = [];
        foreach (self::FIELDS as $key => [$default, $min, $max]) {
            $v = $stored[$key] ?? null;
            $out[$key] = is_numeric($v) && (float) $v >= $min && (float) $v <= $max ? (float) $v : (float) $default;
        }
        foreach (self::SWITCHES as $key => $default) {
            $out[$key] = array_key_exists($key, $stored) ? filter_var($stored[$key], FILTER_VALIDATE_BOOL) : $default;
        }

        return $out;
    }

    public static function defaults(): array
    {
        return self::normalize([]);
    }
}
