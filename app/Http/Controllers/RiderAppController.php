<?php

namespace App\Http\Controllers;

use App\Constants\LogisticsStatus;
use App\Models\DispatchOffer;
use App\Models\LogisticsIncident;
use App\Models\LogisticsNovelty;
use App\Models\LogisticsOrder;
use App\Models\RiderLocation;
use App\Models\RiderProfile;
use App\Models\RoadReport;
use App\Services\Delivery\TariffBook;
use App\Services\Logistics\Candidates;
use App\Services\Logistics\Dispatcher;
use App\Services\Logistics\Incidents;
use App\Services\Logistics\LogisticsSettings;
use App\Services\Logistics\Novelties;
use App\Services\Logistics\RiderCash;
use App\Services\Logistics\RoadReports;
use App\Services\Logistics\Routes;
use App\Services\Payments\PaymentAccountRules;
use App\Services\Payments\PaymentAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Lo que usa la app del rider (logística propia, §6, §22; R1: Android por ahora). El rider solo ve lo suyo: su perfil,
 * su centro y, cuando gana una ronda, su ruta (§3: no ve otros pedidos ni stock).
 */
class RiderAppController extends Controller
{
    /**
     * Cada cuánto manda la app su ubicación (decisión nuestra; ver tasks/logistica-propia/plan.md, 1.1). Sin distancia
     * mínima: Android pide las dos cosas a la vez, y un rider quieto esperando órdenes dejaba de mandar y a los 5 min
     * quedaba "sin_gps" (prueba en el emulador del 27/10).
     */
    public const LOCATION_EVERY_SECONDS = 30;
    public const LOCATION_EVERY_METERS = 0;

    public function me()
    {
        $profile = $this->profile();
        $center = $profile->center()->with('warehouse:id,name,latitude,longitude,maps_url')->first();

        return response()->json([
            'status' => true,
            'rider' => Auth::user()->only(['id', 'names', 'surnames', 'phone']),
            'profile' => $profile->only(['is_active', 'suspended_at', 'schedule', 'notifications_enabled', 'location_permission', 'last_location_at', 'push_error']),
            'center' => $center ? [
                'id' => $center->id,
                'name' => $center->name,
                'address' => $center->address,
                'latitude' => $center->warehouse?->latitude,
                'longitude' => $center->warehouse?->longitude,
                'maps_url' => $center->warehouse?->maps_url,
                'opening_hours' => $center->opening_hours,
            ] : null,
            'location' => ['every_seconds' => self::LOCATION_EVERY_SECONDS, 'every_meters' => self::LOCATION_EVERY_METERS],
            'gps_max_age_seconds' => app(LogisticsSettings::class)->for($center)['gps_max_age_seconds'],
            // §22.4: "Mostrar efectivo bajo custodia… Mostrar obligación de regresar si alcanza USD 60"
            'cash' => app(RiderCash::class)->balance($profile->user_id) + [
                'limit_usd' => $center ? app(RiderCash::class)->limit($center) : null,
                'over_limit' => $center && app(RiderCash::class)->overLimit($profile->user_id, $center),
            ],
        ]);
    }

    /** El teléfono del rider: a dónde mandarle la alarma y si tiene los permisos que hacen falta (§6.1, R1). */
    public function device(Request $request)
    {
        $data = $request->validate([
            'push_target_type' => 'nullable|in:fid,token',
            'push_target' => 'nullable|required_with:push_target_type|string|max:4096',
            'platform' => 'required|in:android,ios',
            'app_version' => 'nullable|string|max:30',
            'notifications_enabled' => 'required|boolean',
            'location_permission' => 'required|in:siempre,en_uso,negado',
        ]);
        $profile = $this->profile();
        $changedTarget = ($data['push_target'] ?? null) !== null && $data['push_target'] !== $profile->push_target;
        $profile->fill([
            'platform' => $data['platform'],
            'app_version' => $data['app_version'] ?? null,
            'notifications_enabled' => $data['notifications_enabled'],
            'location_permission' => $data['location_permission'],
            'device_reported_at' => now(),
        ]);
        if (array_key_exists('push_target', $data) && $data['push_target'] !== null) {
            $profile->fill(['push_target_type' => $data['push_target_type'], 'push_target' => $data['push_target']]);
            if ($changedTarget) {
                $profile->push_error = null;
            }
        }
        $profile->save();

        return response()->json(['status' => true, 'message' => 'Teléfono registrado.', 'ready' => $profile->hasPushTarget() && $profile->notifications_enabled && $profile->location_permission === RiderProfile::PERMISSION_ALWAYS]);
    }

    /** Ubicaciones de la app, de a varias (la app las junta si se queda sin señal). Se queda la más nueva como última. */
    public function locations(Request $request)
    {
        $data = $request->validate([
            'points' => 'required|array|min:1|max:200',
            'points.*.lat' => 'required|numeric|between:-90,90',
            'points.*.lng' => 'required|numeric|between:-180,180',
            'points.*.accuracy' => 'nullable|numeric|min:0',
            'points.*.speed' => 'nullable|numeric',
            'points.*.recorded_at' => 'required|date',
            // Android avisa si la ubicación viene de una app que la simula (informe del 27/10, sección 06)
            'points.*.mocked' => 'nullable|boolean',
        ]);
        $profile = $this->profile();
        $now = now();
        $rows = [];
        $latest = null;
        foreach ($data['points'] as $point) {
            // La app manda la hora en UTC ("…Z"); la base guarda la hora de Caracas. Sin pasarla, quedaba 4 h adelantada
            $at = Carbon::parse($point['recorded_at'])->setTimezone(config('app.timezone'));
            // Un reloj del teléfono adelantado no puede dejar una ubicación "del futuro" como la más reciente
            if ($at->gt($now->copy()->addMinutes(2))) {
                $at = $now->copy();
            }
            $rows[] = [
                'user_id' => $profile->user_id,
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'accuracy' => $point['accuracy'] ?? null,
                'speed' => $point['speed'] ?? null,
                'mocked' => (bool) ($point['mocked'] ?? false),
                'recorded_at' => $at,
                'created_at' => $now,
            ];
            if (!$latest || $at->gt($latest['recorded_at'])) {
                $latest = end($rows);
            }
        }
        DB::transaction(function () use ($rows, $latest, $profile) {
            RiderLocation::insert($rows);
            if (!$profile->last_location_at || $latest['recorded_at']->gt($profile->last_location_at)) {
                $profile->forceFill([
                    'last_lat' => $latest['lat'],
                    'last_lng' => $latest['lng'],
                    'last_accuracy' => $latest['accuracy'],
                    'last_location_at' => $latest['recorded_at'],
                ])->save();
            }
        });
        // GPS falso: el rider queda marcado y fuera de las rondas hasta que administración lo revise
        if (collect($rows)->contains('mocked', true)) {
            $first = !$profile->mock_location_at;
            $profile->forceFill(['mock_location_at' => $now])->save();
            if ($first && $profile->center) {
                app(\App\Services\Logistics\Alerts::class)->raise($profile->center, 'gps_falso', \App\Models\LogisticsAlert::RED,
                    "{$profile->user?->names}: el teléfono dice que su ubicación es simulada (app de GPS falso). Queda fuera de las rondas hasta que administración lo revise.",
                    "gps_falso:{$profile->user_id}", null, (int) $profile->user_id);
            }
        }

        return response()->json(['status' => true, 'saved' => count($rows)]);
    }

    /**
     * Las oportunidades abiertas del rider (§8, §22.1). Sin nada del destino: ni zona, ni cliente, ni km, ni pago, ni
     * monto, ni producto (§8.1). Solo el centro, al que tiene que poder ir de inmediato.
     */
    public function offers()
    {
        $profile = $this->profile();
        $center = $profile->center;
        $offers = DispatchOffer::with(['round:id,number', 'logisticsOrder:id,pickup_rider_id'])->where('rider_id', $profile->user_id)->whereNull('response')
            ->where('expires_at', '>', now())->orderBy('id')->get();

        return response()->json([
            'status' => true,
            'offers' => $offers->map(fn (DispatchOffer $o) => [
                'id' => $o->id,
                'round' => $o->round?->number,
                'expires_at' => $o->expires_at->toIso8601String(),
                'seconds_left' => max(0, (int) now()->diffInSeconds($o->expires_at, false)),
                // §14.2: un reemplazo recoge el paquete donde está el rider que tuvo la incidencia, no en el centro
                'replacement' => (bool) $o->logisticsOrder?->pickup_rider_id,
                'message' => $o->logisticsOrder?->pickup_rider_id
                    ? 'Reemplazo disponible: recoges el paquete donde está otro rider. Confirmar disponibilidad.'
                    : 'Nueva asignación disponible. Debes poder dirigirte al centro logístico inmediatamente. Confirmar disponibilidad.',
                'center' => ['name' => $center?->name, 'address' => $center?->address],
            ]),
        ]);
    }

    /** §26: "seen_at si existe". */
    public function seen(DispatchOffer $offer)
    {
        $profile = $this->profile();
        abort_unless((int) $offer->rider_id === (int) $profile->user_id, 403);
        if (!$offer->seen_at) {
            $offer->forceFill(['seen_at' => now()])->save();
        }

        return response()->json(['status' => true]);
    }

    /** §8.2: el primero que confirma gana; a los demás, "Ya otro rider aceptó". */
    public function confirm(DispatchOffer $offer, Dispatcher $dispatcher)
    {
        $this->profile();
        $out = $dispatcher->confirm($offer, Auth::user());

        return response()->json(['status' => $out['ok'], 'message' => $out['message']]
            + ($out['ok'] ? ['logistics_order_id' => $offer->logistics_order_id] : []), $out['code']);
    }

    /**
     * Lo que el rider ve después de confirmar (§9.1): el centro para recoger, el cliente, la dirección y su GPS, el cobro y
     * cómo pagó, y su pago estimado si ya tiene tarifario. Solo sus órdenes en curso (§3). En una ruta de varias paradas,
     * en el orden oficial y con cuál toca ahora (§12, §22.3: no puede cambiar el orden).
     */
    public function assignment(TariffBook $tariffs, Routes $routes)
    {
        $profile = $this->profile();
        // También sus retornos pendientes (§16.1) y la orden cuyo paquete todavía tiene mientras llega su reemplazo (§14)
        $me = (int) $profile->user_id;
        $rows = LogisticsOrder::with(['center.warehouse', 'order.client', 'order.payments', 'order.paymentAccount', 'pickupRider:id,names,phone',
            'incidents' => fn ($q) => $q->whereIn('status', LogisticsIncident::ACTIVE)])
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('rider_id', $me)->whereIn('status', [...Candidates::BUSY, LogisticsStatus::RETURN_PENDING]))
                ->orWhere(fn ($w) => $w->where('pickup_rider_id', $me)->whereNotIn('status', LogisticsStatus::FINISHED)))
            ->orderBy('route_id')->orderBy('route_stop')->orderBy('id')->get();
        $stopsByRoute = LogisticsOrder::with('order:id,name')->whereIn('route_id', $rows->pluck('route_id')->filter()->unique())
            ->orderBy('route_stop')->get()->groupBy('route_id');

        return response()->json([
            'status' => true,
            'assignments' => $rows->map(function (LogisticsOrder $row) use ($tariffs, $profile, $me, $routes, $stopsByRoute) {
                $route = $this->routeInfo($row, $stopsByRoute, $routes);
                $order = $row->order;
                $incident = $row->incidents->sortByDesc('id')->first();
                // §14: el que tuvo la incidencia espera a su reemplazo con el paquete; el reemplazo lo recoge donde está él
                $handingOver = (int) $row->pickup_rider_id === $me && (int) $row->rider_id !== $me;
                $pickingUp = $row->pickup_rider_id && (int) $row->rider_id === $me;
                $returning = $row->status === LogisticsStatus::RETURN_PENDING || $handingOver;
                $client = $order?->client;
                $tariff = $row->center ? $tariffs->find($me, (int) $row->center->city_id, now(config('app.timezone'))->toDateString()) : null;
                // §18.2: en una ruta de varias paradas se paga el tramo desde la parada anterior
                $legMeters = Routes::legMeters($row);
                $quote = $tariff && $legMeters !== null ? $tariffs->quote($tariff, $legMeters) : null;

                return [
                    'logistics_order_id' => $row->id,
                    'status' => $handingOver ? 'reemplazo' : $row->status,
                    'status_label' => $handingOver ? 'Reemplazo en camino' : LogisticsStatus::label($row->status),
                    // .168: el que pagó por adelantado no paga al recibir (la app ya muestra este texto: sin APK nuevo)
                    'next_action' => self::withPrepaid($order, $returning, match (true) {
                        $handingOver => $row->rider_id
                            ? 'Otro rider va a recoger el paquete donde estás: entrégaselo cuando llegue.'
                            : 'El operador está buscando quién recoja el paquete donde estás. Espera sus instrucciones.',
                        (bool) $pickingUp => 'Recoge el paquete donde está ' . ($row->pickupRider?->names ?? 'el otro rider') . ' y toca "Recibí el paquete".',
                        $route && $route['waiting_for'] !== null => "Primero entrega la parada {$route['waiting_for']['stop']} (orden {$route['waiting_for']['order']}). Después sigue esta.",
                        $route && in_array($row->status, Routes::BEFORE_DEPARTURE, true)
                            => "Ruta de {$route['stops']} paradas: recoge los {$route['stops']} paquetes juntos en el centro.",
                        default => self::NEXT_ACTION[$row->status] ?? null,
                    }),
                    'route' => $route,
                    'pickup' => $pickingUp ? [
                        'name' => $row->pickupRider?->names,
                        'phone' => $row->pickupRider?->phone,
                        'latitude' => $incident?->lat,
                        'longitude' => $incident?->lng,
                    ] : null,
                    'open_incident' => $incident && (int) $incident->rider_id === $me
                        ? ['id' => $incident->id, 'type' => $incident->type, 'type_label' => $incident->typeLabel(), 'status' => $incident->status] : null,
                    'center' => [
                        'name' => $row->center?->name,
                        'address' => $row->center?->address,
                        'latitude' => $row->center?->warehouse?->latitude,
                        'longitude' => $row->center?->warehouse?->longitude,
                        'maps_url' => $row->center?->warehouse?->maps_url,
                    ],
                    'order' => [
                        'id' => $order?->id,
                        'name' => $order?->name,
                        'total' => (float) $order?->current_total_price,
                        'currency' => $order?->currency,
                        'payment_method' => $order?->payment_method,
                        'payments' => $order?->payments->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount])->values(),
                        'courier_shipment' => (bool) $order?->courier_shipment,
                        // `.61`: si se paga por pago móvil, los datos de la cuenta de ESTA orden para dárselos al cliente
                        // (los mismos de la plantilla de la agencia) y lo que paga en Bs. En un retorno, no
                        // .168: si ya pagó por adelantado (formulario de la tienda), no se le muestran datos para cobrarle
                        // .244 (dinero-17): una cuenta desactivada ya no se da (la app no muestra el recuadro, ni su monto en Bs)
                    'prepaid' => $order?->prepaid_at !== null,
                    'payment_account' => !$returning && !$order?->prepaid_at && !$order?->payment_receipt_missing && $order?->paymentAccount?->is_active && $order->payments->contains('method', PaymentAccounts::METHOD)
                            ? PaymentAccounts::present($order->paymentAccount) + ['amount_bs' => PaymentAccountRules::orderBs($order->payments)]
                            : null,
                    ],
                    // Un retorno ya no va al cliente: no se le muestran sus datos
                    'client' => $returning ? null : [
                        'name' => trim(($client?->first_name ?? '') . ' ' . ($client?->last_name ?? '')),
                        'phone' => $client?->phone,
                        'address' => $client?->address1,
                        'location' => $order?->location,
                        'latitude' => $order?->location_lat,
                        'longitude' => $order?->location_lng,
                    ],
                    'estimated_pay' => $quote && !$returning ? (float) $quote['price'] : null,
                    'open_novelty' => LogisticsNovelty::where('logistics_order_id', $row->id)->whereNull('resolved_at')->latest('id')->first()?->only(['id', 'type', 'description', 'owner', 'opened_at', 'escalated_at']),
                ];
            }),
        ]);
    }

    /** §13, §22.2: "Reportar novedad". Le llega al operador, no a la vendedora. */
    public function novelty(Request $request, LogisticsOrder $logisticsOrder, Novelties $novelties)
    {
        $this->profile();
        $data = $request->validate([
            'type' => 'required|in:' . implode(',', array_keys(LogisticsNovelty::TYPES)),
            'description' => 'nullable|string|max:500',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);
        $out = $novelties->report($logisticsOrder, Auth::user(), $data['type'], $data['description'] ?? null, $data['lat'] ?? null, $data['lng'] ?? null);

        return response()->json(['status' => $out['ok'], 'message' => $out['message']], $out['code']);
    }

    /** Los tipos de novedad para la pantalla del rider (§13). */
    public function noveltyTypes()
    {
        return response()->json(['status' => true, 'types' => collect(LogisticsNovelty::TYPES)->map(fn ($t, $k) => ['value' => $k, 'label' => $t['label']])->values()]);
    }

    /** §14.1: "Reportar incidencia de ruta", con motivo, comentario y GPS. */
    public function incident(Request $request, LogisticsOrder $logisticsOrder, Incidents $incidents)
    {
        $this->profile();
        $data = $request->validate([
            'type' => 'required|in:' . implode(',', array_keys(LogisticsIncident::TYPES)),
            'comment' => 'nullable|string|max:500',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);
        $out = $incidents->report($logisticsOrder, Auth::user(), $data['type'], $data['comment'] ?? null, $data['lat'] ?? null, $data['lng'] ?? null);

        return response()->json(['status' => $out['ok'], 'message' => $out['message']], $out['code']);
    }

    /** §15: las incidencias viales activas del centro del rider, y los tipos para reportar una. */
    public function roadReports(RoadReports $reports)
    {
        $profile = $this->profile();

        return response()->json([
            'status' => true,
            'reports' => $profile->center ? $reports->active($profile->center)->values() : [],
            'types' => collect(RoadReport::TYPES)->map(fn ($label, $k) => ['value' => $k, 'label' => $label])->values(),
        ]);
    }

    /** §15: el rider reporta algo en la vía; "el GPS toma la ubicación del reporte" (o su última ubicación). */
    public function roadReport(Request $request, RoadReports $reports)
    {
        $profile = $this->profile();
        $data = $request->validate([
            'type' => 'required|in:' . implode(',', array_keys(RoadReport::TYPES)),
            'comment' => 'nullable|string|max:300',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);
        $lat = $data['lat'] ?? $profile->last_lat;
        $lng = $data['lng'] ?? $profile->last_lng;
        if ($lat === null || $lng === null || !$profile->center) {
            return response()->json(['status' => false, 'message' => 'No tenemos tu ubicación: activa el GPS y vuelve a intentar.'], 422);
        }
        $reports->report($profile->center, Auth::user(), $data['type'], $data['comment'] ?? null, (float) $lat, (float) $lng);

        return response()->json(['status' => true, 'message' => 'Gracias: los demás riders y el operador ya lo ven.']);
    }

    public function roadReportVote(Request $request, RoadReport $report, RoadReports $reports)
    {
        $profile = $this->profile();
        abort_unless((int) $report->center_id === (int) $profile->center_id, 403);
        $data = $request->validate(['vote' => 'required|in:activo,despejado']);
        $out = $reports->vote($report, Auth::user(), $data['vote']);

        return response()->json(['status' => $out['ok'], 'message' => $out['message']], $out['code']);
    }

    public function incidentTypes()
    {
        return response()->json(['status' => true, 'types' => collect(LogisticsIncident::TYPES)->map(fn ($label, $k) => ['value' => $k, 'label' => $label])->values()]);
    }

    /** §14.3: el reemplazo confirma que recibió el paquete del rider que tuvo la incidencia. */
    public function transfer(Request $request, LogisticsOrder $logisticsOrder, Incidents $incidents)
    {
        $this->profile();
        $data = $request->validate(['lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180']);
        $out = $incidents->transfer($logisticsOrder, Auth::user(), $data['lat'] ?? null, $data['lng'] ?? null);

        return response()->json(['status' => $out['ok'], 'message' => $out['message']], $out['code']);
    }

    /**
     * La parada dentro de su ruta: cuál es, de cuántas, la que sigue (§22.3: "pasar automáticamente a siguiente parada")
     * y, si todavía hay una anterior sin resultado, cuál (§12: "termina la primera parada y luego la segunda").
     */
    private function routeInfo(LogisticsOrder $row, $stopsByRoute, Routes $routes): ?array
    {
        if (!$row->route_id || !isset($stopsByRoute[$row->route_id])) {
            return null;
        }
        $stops = $stopsByRoute[$row->route_id];
        $blocking = $routes->blockingStop($row);
        $next = $stops->first(fn (LogisticsOrder $s) => $s->route_stop > $row->route_stop);

        return [
            'id' => (int) $row->route_id,
            'stop' => (int) $row->route_stop,
            'stops' => $stops->count(),
            'next_logistics_order_id' => $next?->id,
            'waiting_for' => $blocking ? ['stop' => (int) $blocking->route_stop, 'order' => $blocking->order?->name, 'logistics_order_id' => $blocking->id] : null,
        ];
    }

    /** `.168`: al que pagó por adelantado (formulario de la tienda) no se le cobra al entregar. */
    private static function withPrepaid(?\App\Models\Order $order, bool $returning, ?string $next): ?string
    {
        // Dueño, 28/12/2026: dice que está pagado y no hay comprobante: el repartidor pregunta antes
        if (!$returning && $order?->payment_receipt_missing) {
            return trim(($order->courier_shipment ? '⚠️ Todavía no la mandes: falta el comprobante del pago. Avísale a la vendedora. '
                : '⚠️ Falta el comprobante del pago: pregúntale a la vendedora antes de cobrar. ') . ($next ?? ''));
        }

        return !$returning && $order?->prepaid_at ? trim('✅ Ya pagó por adelantado: NO le cobres. ' . ($next ?? '')) : $next;
    }

    public const NEXT_ACTION = [
        LogisticsStatus::RIDER_CONFIRMED => 'Ve al centro a recoger el paquete.',
        LogisticsStatus::PREPARING => 'Ve al centro: el operador está preparando el paquete.',
        LogisticsStatus::READY => 'El paquete está listo: recógelo en el centro.',
        LogisticsStatus::EN_ROUTE => 'Lleva el paquete al cliente y marca "Entregado" con la foto del comprobante.',
        LogisticsStatus::INCIDENT => 'Novedad abierta: espera las instrucciones del operador.',
        LogisticsStatus::RETURN_PENDING => 'No se entregó: devuelve el producto al centro hoy. Si vas a recoger otra orden, entrégalo primero.',
    ];

    private function profile(): RiderProfile
    {
        $profile = RiderProfile::where('user_id', Auth::id())->first();
        if (!$profile) {
            abort(response()->json(['status' => false, 'message' => 'Todavía no estás dado de alta como rider de un centro. Habla con administración.'], 403));
        }

        return $profile;
    }
}
