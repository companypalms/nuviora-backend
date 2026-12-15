<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Setting;
use App\Services\Assignment\AssignOrderService;

class BusinessController extends Controller
{
    protected function ensureManager(): void
    {
        $role = Auth::user()->role?->description;
        if (!in_array($role, ['Gerente', 'Admin'])) abort(403, 'No autorizado');
    }

    public function status(Request $request)
    {
        $this->ensureManager();
        $shopId = $request->get('shop_id');
        
        $today = now()->toDateString();
        
        if ($shopId) {
            $day = \App\Models\BusinessDay::where('date', $today)->where('shop_id', $shopId)->first();

            // pedidos-8: con la jornada de hoy cerrada, «Tiendas» dice a qué hora se cerró y qué hizo el cierre; al Admin le
            // ofrece «Reabrir jornada», salvo que la tienda automática ya haya pasado su hora de cierre (reopen_blocked), y
            // le cuenta cuántos salen de «Sin Stock» al reabrir (waiting_open: esos sí avisan al cliente, como cada mañana)
            $service = app(\App\Services\Business\BusinessService::class);
            $closed = $day && $day->open_at && $day->close_at;
            $blocked = $closed ? $service->reopenBlocked((int) $shopId) : null;

            return response()->json([
                'status' => true,
                'data' => [
                    'is_open'       => $day ? $day->is_open : false,
                    'open_at'       => $day ? optional($day->open_at)->toDateTimeString() : null,
                    'close_at'      => $day ? optional($day->close_at)->toDateTimeString() : null,
                    'last_open_dt'  => $day ? optional($day->open_at)->toDateTimeString() : null,
                    'last_close_dt' => $day ? optional($day->close_at)->toDateTimeString() : null,
                    'date'          => $today,
                    'closed_at_text' => $closed ? $service::atClock($day->close_at->format('H:i')) : null,
                    'reopened_at'    => $day ? optional($day->reopened_at)->toDateTimeString() : null,
                    'can_reopen'     => $closed && $blocked === null && $this->isAdmin(),
                    'reopen_blocked' => $blocked,
                    'closed_summary' => $closed ? $service->closedSummary((int) $shopId, $day->close_at) : null,
                    'waiting_open'   => $closed ? $service->waitingForOpening((int) $shopId) : 0,
                ]
            ]);
        }

        // Behavior for calls without shop_id (Legacy / Global fallback)
        return response()->json([
            'status' => true,
            'data' => [
                'is_open'      => (bool) Setting::get('business_is_open', false),
                'open_at'      => Setting::get('business_open_at', null),
                'close_at'     => Setting::get('business_close_at', null),
                'date'         => $today
            ]
        ]);
    }

    public function open(Request $request)
    {
        $this->ensureManager();
        $shopId = $request->get('shop_id');
        if (!$shopId) return response()->json(['error' => 'shop_id required'], 400);

        try {
            $service = app(\App\Services\Business\BusinessService::class);
            $result = $service->openShop(
                $shopId, 
                $request->boolean('assign_backlog', false),
                Auth::id()
            );

            return response()->json([
                'status'  => true,
                'message' => $result['assigned'] > 0
                    ? "Jornada abierta. Backlog asignado: {$result['assigned']} órdenes."
                    : "Jornada abierta.",
                'data'    => $result
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        }
    }

    public function close(Request $request)
    {
        $this->ensureManager();
        $shopId = $request->get('shop_id');
        if (!$shopId) return response()->json(['error' => 'shop_id required'], 400);

        try {
            $service = app(\App\Services\Business\BusinessService::class);
            $result = $service->closeShop($shopId, Auth::id());

            return response()->json([
                'status'  => true,
                'message' => $this->closeMessage($result),
                'data'    => $result
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        }
    }

    /**
     * pedidos-8 (dueño, 14/12/2026: «aviso antes de cerrar con cuántos vuelven a «Nuevo» y cuántos se cancelan»): lo que
     * haría el cierre ahora, sin cambiar nada. Lo pide la ventana «¿Cerrar la jornada…?» de «Tiendas».
     */
    public function closePreview(Request $request)
    {
        $this->ensureManager();
        $shopId = (int) $request->get('shop_id');
        if (!$shopId) return response()->json(['error' => 'shop_id required'], 400);

        return response()->json([
            'status' => true,
            'data'   => app(\App\Services\Business\BusinessService::class)->closePreview($shopId),
        ]);
    }

    /**
     * pedidos-8 «Reabrir jornada», solo el Admin (dueño, 14/12/2026). Deshace un cierre por error de hoy:
     * BusinessService::reopenShop.
     */
    public function reopen(Request $request)
    {
        if (!$this->isAdmin()) {
            return response()->json(['status' => false, 'message' => 'Solo el Admin puede reabrir la jornada.'], 403);
        }
        $shopId = (int) $request->get('shop_id');
        if (!$shopId) return response()->json(['error' => 'shop_id required'], 400);

        try {
            $result = app(\App\Services\Business\BusinessService::class)->reopenShop($shopId, Auth::id());

            return response()->json([
                'status'  => true,
                'message' => $this->reopenMessage($result),
                'data'    => $result,
            ]);
        } catch (\Exception $e) {
            $code = $e->getCode();
            if (!is_int($code) || $code < 400 || $code > 599) {
                report($e);
                $code = 500;
            }

            return response()->json(['status' => false, 'message' => $e->getMessage()], $code);
        }
    }

    private function isAdmin(): bool
    {
        return Auth::user()?->role?->description === 'Admin';
    }

    /**
     * «Jornada cerrada: 2 pedidos volvieron a «Nuevo», 1 se canceló, 1 «Reprogramado para hoy» pasó a mañana y 1 programado
     * para otro día quedó sin vendedora hasta su día.» (los cuatro grupos de closingGroups: la revisión del 15/12/2026 pidió
     * nombrar también el último, que antes no salía y el cierre igual movía)
     */
    private function closeMessage(array $r): string
    {
        $new = (int) ($r['to_new'] ?? 0);
        $cancel = (int) ($r['to_cancel'] ?? 0);
        $tomorrow = (int) ($r['to_tomorrow'] ?? 0);
        $released = (int) ($r['released'] ?? 0);
        $parts = [];
        if ($new > 0) {
            $parts[] = $new === 1 ? '1 pedido volvió a «Nuevo»' : "{$new} pedidos volvieron a «Nuevo»";
        }
        if ($cancel > 0) {
            $parts[] = $cancel === 1 ? ($parts ? '1 se canceló' : '1 pedido se canceló') : ($parts ? "{$cancel} se cancelaron" : "{$cancel} pedidos se cancelaron");
        }
        if ($tomorrow > 0) {
            $parts[] = $tomorrow === 1 ? '1 «Reprogramado para hoy» pasó a mañana' : "{$tomorrow} «Reprogramado para hoy» pasaron a mañana";
        }
        if ($released > 0) {
            $parts[] = ($released === 1 ? ($parts ? '1 programado' : '1 pedido programado') . ' para otro día quedó'
                : ($parts ? "{$released} programados" : "{$released} pedidos programados") . ' para otro día quedaron') . ' sin vendedora hasta su día';
        }
        if (!$parts) {
            return 'Jornada cerrada: ningún pedido cambió de estado.';
        }
        $last = array_pop($parts);

        return 'Jornada cerrada: ' . ($parts ? implode(', ', $parts) . ' y ' : '') . $last . '.';
    }

    /** «Jornada reabierta: 5 pedidos volvieron como estaban.» y lo demás que pasó, si pasó. */
    private function reopenMessage(array $r): string
    {
        [$restored, $unassigned, $skipped, $sinStock, $assigned] = array_map(fn ($k) => (int) ($r[$k] ?? 0),
            ['restored', 'unassigned', 'skipped', 'released_sin_stock', 'assigned']);
        $text = match (true) {
            $restored === 1 => 'Jornada reabierta: 1 pedido volvió como estaba.',
            $restored > 1 => "Jornada reabierta: {$restored} pedidos volvieron como estaban.",
            default => 'Jornada reabierta.',
        };
        if ($unassigned > 0) {
            $text .= $unassigned === 1 ? ' 1 volvió sin vendedora porque su cuenta está desactivada.'
                : " {$unassigned} volvieron sin vendedora porque su cuenta está desactivada.";
        }
        if ($skipped > 0) {
            $text .= $skipped === 1 ? ' 1 no se tocó porque alguien lo movió después del cierre.'
                : " {$skipped} no se tocaron porque alguien los movió después del cierre.";
        }
        if ($sinStock > 0) {
            $text .= $sinStock === 1 ? ' 1 salió de «Sin Stock».' : " {$sinStock} salieron de «Sin Stock».";
        }
        if ($assigned > 0) {
            $text .= $assigned === 1 ? ' 1 se repartió.' : " {$assigned} se repartieron.";
        }
        if (($r['roster'] ?? null) === 'missing') {
            $text .= ' Arma el roster de hoy con «Guardar Roster»: nadie recibe pedidos hasta que lo guardes.';
        }

        return $text;
    }
}
