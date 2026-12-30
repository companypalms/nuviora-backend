<?php

namespace App\Services\Announcements;

use App\Models\Order;
use App\Models\User;
use App\Services\Agencies\CourierTrips;
use App\Services\Finance\ShippingFunds;
use App\Services\Meta\Queue\EditorRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `.225` «Novedades» (dueño, 15/12/2026: «quiero que en su perfil, apenas ellas entran el día de hoy, les aparezca un pop-up
 * bien estético, bien bonito… que sea un lenguaje de decidimos hacer estos cambios para ayudarte como agencia a hacer tu
 * trabajo un poco más fácil… y explicas por qué esto es necesario»): los avisos que salen una sola vez, al entrar, encima de
 * todo. Aquí solo vive qué aviso es para qué rol y quién lo leyó y cuándo (tabla announcement_reads); el contenido vive en el
 * panel (src/components/announcements/announcements.ts), con la misma clave.
 *
 * Para un aviso nuevo: una línea en LIST (la clave y sus roles) y su contenido en el panel.
 * Si es para el repartidor, el operador logístico o el editor de landings: darles también 'api/announcements/*' en
 * App\Http\Middleware\RestrictLimitedRoles (hoy les da 403 y el aviso no saldría). El editor de video y el líder ya pasan.
 *
 * Las guías de los editores, la del calendario del dueño y la de los viajes de la agencia (GUIDES; PLAN-CALIDAD-DE-CREATIVOS, paso 3) usan la misma tabla: quién vio cada parada. No son
 * avisos: no salen al entrar ni en la constancia de «Usuarios».
 */
final class Announcements
{
    /** Cada aviso: su clave => los roles que lo ven. El más nuevo, al final (es el que muestra la constancia del dueño). */
    public const LIST = [
        // .225: lo de la .224 explicado a las agencias (el motorizado de cada salida, «Por recibir» y la barra de arriba)
        'novedades-224' => ['Agencia'],
        // .226: lo de la S1 explicado a las agencias («Por confirmar», la pregunta antes de volver a salir y que una novedad no se pospone)
        'novedades-226' => ['Agencia'],
        // .227: lo de la S10 explicado a las agencias (lo que llega se cuenta y se firma en «Por recibir», y la pregunta del estante)
        'novedades-227' => ['Agencia'],
        // .229: lo de la S5 y la S9 explicado a las agencias (lo que cambia en su cierre: lo retenido hasta que se aclara, la venta
        // no reportada que se descuenta, sin decir cómo se comprueba; y que el cliente de pago móvil recibe la cuenta de la tienda)
        'novedades-229' => ['Agencia'],
        // .230: lo de la S2 explicado a las agencias (la foto de la pieza dañada o del cambio, y lo que decide el dueño, en gris)
        'novedades-230' => ['Agencia'],
        // .231: lo de la S6 y la S7 explicado a las agencias («Mis motorizados» con su nombre y «Sin devolver, no sale»)
        'novedades-231' => ['Agencia'],
        // .315: «Está buena» o «Está mala» en cada pieza que vuelve, y las malas se las lleva el chofer
        'novedades-315' => ['Agencia'],
        // La checklist antes de entregar (PLAN-CALIDAD-DE-CREATIVOS, paso 4): una para cada rol, porque les cambia distinto
        'novedades-276-editor' => [EditorRules::EDITOR],
        'novedades-276-lider' => [EditorRules::LEADER],
        // Devolver con los mismos puntos de la checklist (paso 5)
        'novedades-278-editor' => [EditorRules::EDITOR],
        'novedades-278-lider' => [EditorRules::LEADER],
        // El resto del plan (pasos 6 a 22): una sola por rol
        'novedades-279-editor' => [EditorRules::EDITOR],
        'novedades-279-lider' => [EditorRules::LEADER],
    ];

    /**
     * Los que solo sirven unos días (el reseteo del inventario; dueño, 23/12/2026, y enseñarle a la IA, desde el lunes 28): sus roles, desde
     * cuándo y hasta cuándo salen. Van antes que los demás, porque son para hoy. leaders: de las vendedoras, solo la que lidera un grupo.
     */
    public const TEMPORARY = [
        'reseteo-inventario-agencia' => ['roles' => ['Agencia'], 'from' => '2026-12-23 00:00:00', 'until' => '2026-12-24 07:00:00'],
        'reseteo-inventario-lider' => ['roles' => ['Vendedor'], 'from' => '2026-12-23 00:00:00', 'until' => '2026-12-26 12:00:00', 'leaders' => true],
        'ensena-a-la-ia-lider' => ['roles' => [EditorRules::LEADER], 'from' => '2026-12-28 00:00:00', 'until' => '2027-01-05 00:00:00'],
    ];

    /**
     * Los dos viajes de encomiendas (dueño, 30/12/2026: «que ellos entiendan perfecto este nuevo funcionamiento del sistema»): solo con los
     * viajes encendidos y a la agencia que lleva encomiendas. El más nuevo de la agencia: es el de su constancia.
     */
    public const TRIPS = 'encomiendas-dos-viajes';

    /** El fondo de envíos (dueño, 30/12/2026): sale cuando el dueño le carga el primero, solo a la agencia que tiene uno. */
    public const FUND = 'fondo-de-envios';

    /** La que no lleva una encomienda desde hace tantos días no lo ve (le sale si vuelve a llevar). */
    private const TRIPS_DAYS = 60;

    /** Los que cuentan un cambio, no cómo se trabaja: a quien entra a trabajar después de esa fecha no le salen (le basta la guía). */
    public const ONLY_BEFORE = ['novedades-276-editor' => '2026-12-24', 'novedades-276-lider' => '2026-12-24',
        'novedades-278-editor' => '2026-12-26', 'novedades-278-lider' => '2026-12-26',
        'novedades-279-editor' => '2026-12-28', 'novedades-279-lider' => '2026-12-28'];

    /**
     * La guía encima de la pantalla de verdad: cada parada con su clave y sus roles (el texto y lo que señala, en el panel:
     * src/components/guide/stops.ts). Va por parada para que, cuando un paso agregue una, quien ya hizo la guía vea solo esa.
     */
    public const GUIDES = [
        'guia-entregar-corregir' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-cuida' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-subir' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-avisos' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-origen' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-etapa' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-mirar' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-checklist' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-entregar-boton' => [EditorRules::EDITOR, EditorRules::LEADER],
        'guia-revisar-proposito' => [EditorRules::LEADER],
        'guia-revisar-corregir' => [EditorRules::LEADER],
        'guia-revisar-grave' => [EditorRules::LEADER],
        'guia-revisar-orden' => [EditorRules::LEADER],
        'guia-revisar-comparar' => [EditorRules::LEADER],
        'guia-revisar-puntos' => [EditorRules::LEADER],
        'guia-revisar-etapa' => [EditorRules::LEADER],
        'guia-revisar-origen' => [EditorRules::LEADER],
        'guia-revisar-avisos' => [EditorRules::LEADER],
        'guia-revisar-prueba' => [EditorRules::LEADER],
        'guia-revisar-boton' => [EditorRules::LEADER],
        // El calendario del dueño (24/12/2026: «pop-ups que me vayan guiando con todas las nuevas funciones»)
        'guia-dia-vistas' => ['Admin'],
        'guia-dia-frase' => ['Admin'],
        'guia-dia-anotar' => ['Admin'],
        'guia-dia-entrevista' => ['Admin'],
        'guia-dia-asistente' => ['Admin'],
        'guia-dia-ahora' => ['Admin'],
        'guia-dia-acomodar' => ['Admin'],
        'guia-dia-sin-hora' => ['Admin'],
        'guia-dia-horas' => ['Admin'],
        'guia-dia-automatizar' => ['Admin'],
        'guia-dia-opciones' => ['Admin'],
        'guia-dia-ayuda' => ['Admin'],
        'guia-semana-dias' => ['Admin'],
        'guia-semana-sin-hora' => ['Admin'],
        'guia-semana-arrastrar' => ['Admin'],
        'guia-semana-tocar' => ['Admin'],
        'guia-semana-acomodar' => ['Admin'],
        'guia-semana-flechas' => ['Admin'],
        'guia-mes-dia' => ['Admin'],
        'guia-mes-nota' => ['Admin'],
        'guia-mes-colores' => ['Admin'],
        'guia-tarea-hora' => ['Admin'],
        'guia-tarea-dias' => ['Admin'],
        'guia-tarea-minutos' => ['Admin'],
        'guia-tarea-alarma' => ['Admin'],
        'guia-nota-repetir' => ['Admin'],
        // Los dos viajes de encomiendas (30/12/2026), en la barra de arriba del tablero
        'guia-viajes-tarjeta' => ['Agencia'],
        'guia-viajes-sale' => ['Agencia'],
        'guia-viajes-guias' => ['Agencia'],
    ];

    /** Las claves de avisos que le tocan a ese rol, en orden. */
    public static function forRole(?string $role): array
    {
        return self::keysFor(self::LIST, $role);
    }

    /** Los de esa persona: los de su rol, sin los que son de antes de que entrara a trabajar. */
    public static function forUser(User $user): array
    {
        $role = $user->role?->description;
        $today = array_filter(self::TEMPORARY, fn (array $t) => in_array($role, $t['roles'], true) && now()->gte($t['from']) && now()->lt($t['until'])
            && (empty($t['leaders']) || $user->ledGroup() !== null));

        return [...array_keys($today), ...array_values(array_filter(self::forRole($role), fn (string $key) => !isset(self::ONLY_BEFORE[$key])
            || $user->created_at === null || $user->created_at->lt(self::ONLY_BEFORE[$key]))), ...(self::takesTrips($user, $role) ? [self::TRIPS] : []),
            ...($role === 'Agencia' && ShippingFunds::has($user->id) ? [self::FUND] : [])];
    }

    private static function takesTrips(User $user, ?string $role): bool
    {
        return $role === 'Agencia' && CourierTrips::on()
            && Order::where('agency_id', $user->id)->where('courier_shipment', true)->where('created_at', '>=', now()->subDays(self::TRIPS_DAYS))->exists();
    }

    private static function keysFor(array $list, ?string $role): array
    {
        return array_keys(array_filter($list, fn (array $roles) => in_array($role, $roles, true)));
    }

    /**
     * Lo que esa persona todavía no leyó, en orden (vacío si ningún aviso es para su rol, o si falta la tabla: no traba a nadie).
     * Solo las «Novedades» de LIST: el acuerdo de la S3 ya no sale (dueño, 15/12/2026: «No mandes nada de ningún acuerdo,
     * simplemente darles las notificaciones y ya»).
     */
    public static function pending(User $user): array
    {
        return self::unread($user, self::forUser($user));
    }

    /** Las paradas de la guía que esa persona todavía no vio, en orden (vacío para los demás roles o sin la tabla). */
    public static function pendingGuides(User $user): array
    {
        return self::unread($user, self::keysFor(self::GUIDES, $user->role?->description));
    }

    private static function unread(User $user, array $keys): array
    {
        $out = [];
        if ($keys !== [] && self::ready()) {
            $read = DB::table('announcement_reads')->where('user_id', $user->id)->whereIn('key', $keys)->pluck('key')->all();
            $out = array_values(array_diff($keys, $read));
        }
        return $out;
    }

    /**
     * «Entendido»: el aviso queda leído por esa persona. Queda la primera vez; tocarlo otra vez no cambia la hora (la
     * constancia es de cuándo lo leyó). También una parada de la guía ya vista. null: no existe o no es para su rol (no se
     * guarda nada).
     */
    public static function markRead(User $user, string $key): ?Carbon
    {
        if (!in_array($key, [...self::forUser($user), ...self::keysFor(self::GUIDES, $user->role?->description)], true) || !self::ready()) {
            return null; // .225: sin la tabla (la migración todavía no corrió) tampoco se guarda, sin error
        }
        DB::table('announcement_reads')->insertOrIgnore(['user_id' => $user->id, 'key' => $key, 'read_at' => now()]);
        $at = DB::table('announcement_reads')->where('user_id', $user->id)->where('key', $key)->value('read_at');

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * La constancia del dueño (Configuración › «Usuarios»): de cada persona a la que le toca algún aviso, el más nuevo y cuándo
     * lo leyó («15/12 7:10», hora de Venezuela; null: todavía no). user_id => [key, read_at, read_at_text]. Las cuentas
     * desactivadas no la llevan: ya no entran, así que «Todavía no leyó» ahí sería ruido.
     *
     * @param  iterable<User>  $users  con su rol cargado
     */
    public static function receipts(iterable $users): array
    {
        $latest = [];
        foreach ($users as $user) {
            $keys = self::forUser($user);
            if ($keys !== [] && $user->deactivated_at === null) {
                $latest[$user->id] = end($keys);
            }
        }
        if ($latest === [] || !self::ready()) {
            return []; // sin la tabla (la migración todavía no corrió), la lista de usuarios se ve igual que antes
        }
        $reads = DB::table('announcement_reads')->whereIn('user_id', array_keys($latest))->whereIn('key', array_unique(array_values($latest)))
            ->get(['user_id', 'key', 'read_at'])
            ->keyBy(fn ($r) => $r->user_id . '|' . $r->key);

        $out = [];
        foreach ($latest as $id => $key) {
            $raw = $reads->get($id . '|' . $key)?->read_at;
            $at = $raw ? Carbon::parse($raw) : null;
            $out[$id] = ['key' => $key, 'read_at' => $at?->toIso8601String(), 'read_at_text' => $at?->format('d/m G:i')];
        }

        return $out;
    }

    /** La tabla existe (si el código llega antes que su migración, nada se rompe: el aviso no sale y «Usuarios» se ve como antes). */
    private static function ready(): bool
    {
        return Schema::hasTable('announcement_reads');
    }
}
