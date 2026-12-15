<?php

namespace App\Services\Agencies;

use App\Models\AgencyAgreement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * S3, el acuerdo de la agencia (dueño, 15/12/2026, aprobado con la recomendada de la pregunta 7: «Una vez, con «Acepto» o «Lo
 * hablo con el dueño»»; el texto con su tono: «decidimos hacer este cambio para ayudarte como agencia», por qué es necesario,
 * sin amenazas y sin información de más).
 *
 * - Sale una sola vez, al entrar, como un aviso de «Novedades» (App\Services\Announcements\Announcements, con la clave KEY)
 *   pero con dos botones: «Acepto», con el nombre de quien acepta, o «Lo hablo con el dueño», que la deja trabajar 24 horas y
 *   le avisa al dueño (secciones/diseno › regla 10, «Nunca trabarse»). Pasadas las 24 horas, le sale otra vez.
 * - Queda la constancia: quién (la cuenta y el nombre que escribió), cuándo, qué eligió y una copia del texto. El dueño la ve en
 *   «Piezas en la calle» y, si lo acordaron por teléfono, toca «Aceptado por teléfono» con una nota.
 * - El texto vive aquí (el panel lo pide): así la copia guardada es exactamente lo que la agencia leyó. Si un día cambia una
 *   regla, se sube VERSION y les sale otra vez.
 *
 * Revisión de la S7 (las tres revisiones, 15/12/2026):
 * - La regla 4 dice lo mismo que hace el freno: desde qué día rige (mientras tiene su fecha) y sus tres motivos (una pieza
 *   vencida sin devolver, un pedido entregado sin reportarlo, dos piezas perdidas en la calle en 30 días), sin decir cómo se
 *   comprueba nada; y que se destraba cuando la pieza llega o el dueño decide.
 * - «Lo hablo con el dueño» otra vez dentro de sus 24 horas no guarda otra constancia ni le manda otra campanita al dueño.
 * - La agencia no ve la nota del dueño de «Aceptado por teléfono» (es del dueño).
 */
final class AgencyAgreements
{
    /** La clave del aviso y la versión del texto. */
    public const KEY = 'acuerdo-agencia-1';

    /** «Lo hablo con el dueño» la deja trabajar estas horas sin volver a preguntar. */
    public const TALK_HOURS = 24;

    public const ANSWERS = ['accept' => 'Aceptó', 'talk' => 'Lo habla con el dueño', 'phone' => 'Aceptado por teléfono'];

    public static function ready(): bool
    {
        return Schema::hasTable('agency_agreements');
    }

    /** El texto del acuerdo, en el tono del dueño (para ayudarte como agencia, por qué es necesario; sin amenazas). */
    public static function text(): array
    {
        $brake = RiderBrakes::state();
        $since = $brake['scheduled'] && $brake['date_text'] ? "Desde el {$brake['date_text']}, un" : 'Un';

        return [
            'version' => self::KEY,
            'eyebrow' => 'Para leer con calma · 2 minutos',
            'title' => 'Nuestro acuerdo de trabajo',
            'intro' => 'Decidimos poner por escrito cómo trabajamos juntos para ayudarte como agencia: con las reglas claras, cada pieza tiene su '
                . 'responsable, tus motorizados saben qué se espera de ellos y el cierre de cada semana cuadra sin discusiones. Si estás de acuerdo, '
                . 'escribe tu nombre y toca «Acepto». Si algo no te queda claro, toca «Lo hablo con el dueño» y lo conversamos.',
            'rules' => [
                ['title' => 'Lo que no se entrega vuelve el mismo día',
                    'text' => 'Toda pieza que sale con un motorizado y no se entrega vuelve a tu bodega ese mismo día o, si fue al final del día, a '
                        . 'primera hora del día siguiente. Así tu estante siempre tiene lo que dice el sistema.'],
                ['title' => 'Una novedad también es una salida',
                    'text' => 'Aunque el pedido no se haya marcado «Asignado a repartidor», si pasa a «Novedades» cuenta como que salió, y su pieza se '
                        . 'confirma en «Por recibir» cuando vuelve.'],
                ['title' => 'Cada pedido sale con un motorizado de tu lista',
                    'text' => 'En cada salida eliges el motorizado de «Mis motorizados», con su nombre y su teléfono. Así siempre sabemos quién tiene '
                        . 'cada pieza, y nadie carga con lo que no le toca.'],
                ['title' => 'Sin devolver, no sale',
                    'text' => "{$since} motorizado no lleva pedidos nuevos mientras tenga una pieza vencida sin devolver, un pedido entregado sin "
                        . 'reportarlo o dos piezas perdidas en la calle en 30 días. Se destraba cuando la pieza llega a tu bodega o cuando el dueño lo '
                        . 'decide. Mientras tanto, eliges a otro motorizado o le pides permiso al dueño.'],
                ['title' => 'Lo que no vuelve se descuenta',
                    'text' => 'Si una pieza no vuelve, se descuenta del cierre de esa semana, al precio de venta. Y si un pedido reportado como no '
                        . 'entregado sí se entregó, la agencia responde por esa venta: se descuenta al precio de venta y no se paga la carrera.'],
                ['title' => 'Se paga solo a la cuenta del pedido',
                    'text' => 'La cuenta para pagar es solo la del pedido. Ningún motorizado le da otra cuenta al cliente.'],
            ],
            'footnote' => 'Queda guardado quién lo aceptó y cuándo. Si algún día cambia una de estas reglas, te la mostramos otra vez antes de que '
                . 'empiece. Gracias por trabajar con nosotros.',
        ];
    }

    /** La última respuesta de la agencia a este texto (o null). */
    public function latest(int $agencyId): ?AgencyAgreement
    {
        return self::ready() ? AgencyAgreement::where('agency_id', $agencyId)->where('version', self::KEY)->orderByDesc('id')->first() : null;
    }

    /** Le falta: no aceptó (ni el dueño lo marcó por teléfono) y no dijo «Lo hablo con el dueño» en las últimas 24 horas. */
    public function pendingFor(User $user): bool
    {
        if ($user->role?->description !== 'Agencia' || !self::ready()) {
            return false;
        }
        $last = $this->latest((int) $user->id);
        if ($last === null) {
            return true;
        }
        if (in_array($last->answer, ['accept', 'phone'], true)) {
            return false;
        }

        return $last->answered_at === null || now()->gte($last->answered_at->copy()->addHours(self::TALK_HOURS));
    }

    /** Lo que ve la agencia: el texto y su respuesta (sin la nota del dueño: revisión de la S7, trampa 5). */
    public function forAgency(User $user): array
    {
        return self::text() + ['state' => ['note' => null] + $this->state($this->latest((int) $user->id)), 'pending' => $this->pendingFor($user)];
    }

    /**
     * La agencia responde: «Acepto» (con el nombre de quien acepta) o «Lo hablo con el dueño» (le avisa al dueño y la deja
     * trabajar 24 horas). Lo aceptado no se cambia desde aquí.
     */
    public function answer(User $user, mixed $rawAnswer, mixed $rawName): array
    {
        if ($user->role?->description !== 'Agencia') {
            return ['ok' => false, 'status' => 403, 'message' => 'El acuerdo es para las agencias.'];
        }
        if (!self::ready()) {
            return ['ok' => false, 'status' => 503, 'message' => 'Todavía no se puede guardar. Intenta en un rato.'];
        }
        if (!in_array($rawAnswer, ['accept', 'talk'], true)) {
            return ['ok' => false, 'status' => 422, 'message' => 'Elige «Acepto» o «Lo hablo con el dueño».'];
        }
        $last = $this->latest((int) $user->id);
        if ($last && in_array($last->answer, ['accept', 'phone'], true)) {
            return ['ok' => true, 'status' => 200, 'message' => 'El acuerdo ya estaba aceptado.', 'state' => ['note' => null] + $this->state($last)];
        }
        // Revisión de la S7 (trampa 8): «Lo hablo con el dueño» otra vez dentro de sus 24 horas no guarda otra ni vuelve a avisar
        if ($rawAnswer === 'talk' && $last && $last->answer === 'talk' && $last->answered_at && now()->lt($last->answered_at->copy()->addHours(self::TALK_HOURS))) {
            return ['ok' => true, 'status' => 200, 'state' => $this->state($last),
                'message' => 'Ya le avisamos al dueño. Mientras tanto, puedes seguir trabajando.'];
        }
        $name = null;
        if ($rawAnswer === 'accept') {
            $name = AgencyRiders::clean($rawName);
            if ($name === null || preg_match_all('/\p{L}/u', $name) < 2 || mb_strlen($name) > 80) {
                return ['ok' => false, 'status' => 422, 'message' => 'Escribe tu nombre para aceptar (al menos 2 letras).'];
            }
        }
        $row = AgencyAgreement::create([
            'agency_id' => $user->id,
            'version' => self::KEY,
            'answer' => $rawAnswer,
            'name' => $name,
            'user_id' => $user->id,
            'text' => json_encode(self::text(), JSON_UNESCAPED_UNICODE),
            'answered_at' => now(),
        ]);
        if ($rawAnswer === 'talk') {
            AgencyRiderList::notifyOwner('Una agencia quiere hablar del acuerdo',
                "{$user->names} tocó «Lo hablo con el dueño» en el acuerdo de trabajo. Puede trabajar 24 horas; si no lo acepta, le vuelve a salir. "
                . 'Si lo acuerdan por teléfono, márcalo en «Piezas en la calle».');
        }

        return ['ok' => true, 'status' => 200, 'state' => $this->state($row),
            'message' => $rawAnswer === 'accept' ? '¡Gracias! Quedó aceptado.' : 'Listo: le avisamos al dueño. Mientras tanto, puedes seguir trabajando.'];
    }

    /** El dueño: «Aceptado por teléfono», con una nota. */
    public function byPhone(int $agencyId, User $owner, mixed $rawNote): array
    {
        $agency = User::with('role')->find($agencyId);
        if (!$agency || $agency->role?->description !== 'Agencia') {
            return ['ok' => false, 'message' => 'Esa cuenta no es una agencia.'];
        }
        $note = trim((string) (is_scalar($rawNote) ? $rawNote : ''));
        if (mb_strlen($note) < 3) {
            return ['ok' => false, 'message' => 'Escribe una nota: con quién hablaste y qué acordaron.'];
        }
        $row = AgencyAgreement::create(['agency_id' => $agencyId, 'version' => self::KEY, 'answer' => 'phone', 'note' => mb_substr($note, 0, 500),
            'user_id' => $owner->id, 'text' => json_encode(self::text(), JSON_UNESCAPED_UNICODE), 'answered_at' => now()]);

        return ['ok' => true, 'message' => "Listo: el acuerdo de {$agency->names} queda aceptado por teléfono.", 'state' => $this->state($row)];
    }

    /** Para el dueño: el acuerdo de cada agencia activa (aceptado, lo habla con el dueño o sin responder). */
    public function overview(): array
    {
        $agencies = User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->orderBy('names')->get(['id', 'names']);
        $latest = self::ready() ? AgencyAgreement::whereIn('agency_id', $agencies->pluck('id')->all())->where('version', self::KEY)->orderBy('id')->get()->keyBy('agency_id')
            : collect();

        return $agencies->map(fn (User $a) => ['agency_id' => (int) $a->id, 'agency' => $a->names] + $this->state($latest[$a->id] ?? null))->values()->all();
    }

    /** La constancia en palabras: «Aceptó Ana Pérez el 15/12 a las 9:40». */
    private function state(?AgencyAgreement $row): array
    {
        if ($row === null) {
            return ['answer' => null, 'label' => 'Sin responder', 'name' => null, 'note' => null, 'at' => null, 'at_text' => null, 'talk_until' => null];
        }
        $at = $row->answered_at;
        $until = $row->answer === 'talk' && $at ? $at->copy()->addHours(self::TALK_HOURS) : null;

        return [
            'answer' => $row->answer,
            'label' => self::ANSWERS[$row->answer] ?? $row->answer,
            'name' => $row->name,
            'note' => $row->note,
            'at' => $at?->toIso8601String(),
            'at_text' => $at ? $at->format('d/m') . ' a las ' . $at->format('G:i') : null,
            'talk_until' => $until && now()->lt($until) ? $until->toIso8601String() : null,
        ];
    }
}
