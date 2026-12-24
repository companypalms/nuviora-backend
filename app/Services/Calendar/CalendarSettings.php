<?php

namespace App\Services\Calendar;

use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * La configuración del calendario del dueño (Etapa 3), en la tabla settings como un solo JSON (como las metas):
 * - started_on: desde qué día existe. Las atrasadas se cuentan desde ese día, para no arrancar con meses de atrasos. Se
 *   guarda la primera vez que se abre el calendario.
 * - rules: los recordatorios del sistema encendidos o apagados, y el día de la revisión semanal (ReminderRules).
 * - timezone (.108, dueño 2026-11-06: "yo estoy en Portugal… mi horario del calendario debe ser en horario portugués…
 *   pero todo el sistema debe seguir en horario de Venezuela"): la hora en que el dueño ve y anota las horas de su
 *   calendario. Los días siguen siendo los del negocio (cambian a medianoche de Venezuela, lo eligió el dueño).
 * - phrase (24/12/2026, dueño: «Quiero poder colocar una frase arriba de mi día que yo decida»): la frase en grande de «Tu
 *   día». Sin guardar, la que pidió ese día; guardada vacía, sin frase.
 * - day_start (24/12/2026, dueño: «yo me despierto todos los días a horas distintas»): «Hoy empiezo a las…», en minutos desde la
 *   medianoche de su hora. Queda la última que eligió.
 * - advice_ai (24/12/2026): si la IA escribe la frase y el porqué de «Tu asistente». Sin guardar, apagada: la enciende el dueño.
 * - interview_ai (24/12/2026): lo mismo, para «Tu entrevista de la mañana».
 * - goals (24/12/2026): sus metas en sus palabras, hasta tres, y el mes en que se le preguntaron (se le vuelven a preguntar cada mes).
 */
class CalendarSettings
{
    public const SETTING = 'calendar';

    /** La frase que pidió el dueño el 24/12/2026, mientras no ponga otra. */
    public const PHRASE = 'Piensa en hacer mejores sistemas y en mejorar los que ya tienes';

    public const PHRASE_MAX = 140;

    /** Las zonas que se eligen ("Tu hora"). */
    public const ZONES = [
        'Europe/Lisbon' => 'Portugal',
        'Europe/Madrid' => 'España',
        'America/Caracas' => 'Venezuela',
        'America/Bogota' => 'Colombia',
        'America/New_York' => 'Miami',
    ];

    /** La hora del negocio: lo de siempre, mientras el dueño no elija otra. */
    public const BUSINESS_ZONE = 'America/Caracas';

    public function get(): array
    {
        $config = Setting::get(self::SETTING);

        return is_array($config) ? $config : [];
    }

    /** El primer día del calendario ("Y-m-d"); si todavía no tiene, es hoy. */
    public function startedOn(CarbonImmutable $now): string
    {
        $config = $this->get();
        if (empty($config['started_on'])) {
            $config['started_on'] = $now->toDateString();
            Setting::set(self::SETTING, $config);
        }

        return $config['started_on'];
    }

    /** La zona de las horas del calendario ("Europe/Lisbon"); sin elegir, la del negocio. */
    public function timezone(): string
    {
        $zone = $this->get()['timezone'] ?? null;

        return is_string($zone) && isset(self::ZONES[$zone]) ? $zone : self::BUSINESS_ZONE;
    }

    /** @return array{key: string, label: string} */
    public function zone(): array
    {
        $zone = $this->timezone();

        return ['key' => $zone, 'label' => self::ZONES[$zone]];
    }

    public function saveTimezone(string $zone, User $by, CarbonImmutable $now): void
    {
        if (!isset(self::ZONES[$zone])) {
            throw ValidationException::withMessages(['timezone' => 'Elige una de las zonas de la lista.']);
        }
        $config = $this->get();
        $config['started_on'] ??= $now->toDateString();
        $config['timezone'] = $zone;
        $config['updated_by'] = trim($by->names . ' ' . $by->surnames);
        $config['updated_at'] = $now->format('Y-m-d H:i');
        Setting::set(self::SETTING, $config);
    }

    public function phrase(): string
    {
        $phrase = $this->get()['phrase'] ?? null;

        return is_string($phrase) ? $phrase : self::PHRASE;
    }

    /** Guarda la frase en una sola línea y devuelve cómo quedó. */
    public function savePhrase(string $phrase, User $by, CarbonImmutable $now): string
    {
        $phrase = trim((string) preg_replace('/\s+/u', ' ', $phrase));
        if (mb_strlen($phrase) > self::PHRASE_MAX) {
            throw ValidationException::withMessages(['phrase' => 'La frase puede tener hasta ' . self::PHRASE_MAX . ' letras.']);
        }
        $config = $this->get();
        $config['started_on'] ??= $now->toDateString();
        $config['phrase'] = $phrase;
        $config['updated_by'] = trim($by->names . ' ' . $by->surnames);
        $config['updated_at'] = $now->format('Y-m-d H:i');
        Setting::set(self::SETTING, $config);

        return $phrase;
    }

    /** Desde qué hora se acomoda el día (sin elegir, las 7:00). */
    public function dayStart(): int
    {
        $start = $this->get()['day_start'] ?? null;

        return is_int($start) && $start >= DayHours::START && $start <= DayHours::LAST_DAY_START ? $start : DayHours::START;
    }

    public function saveDayStart(int $start, User $by, CarbonImmutable $now): void
    {
        if ($start < DayHours::START || $start > DayHours::LAST_DAY_START || $start % 30 !== 0) {
            throw ValidationException::withMessages(['start' => 'Elige una hora entre las 7:00 y las 16:00, cada media hora.']);
        }
        $config = $this->get();
        $config['started_on'] ??= $now->toDateString();
        $config['day_start'] = $start;
        $config['updated_by'] = trim($by->names . ' ' . $by->surnames);
        $config['updated_at'] = $now->format('Y-m-d H:i');
        Setting::set(self::SETTING, $config);
    }

    /** Si la IA escribe en «Tu asistente» (apagada mientras el dueño no la encienda). */
    public function adviceAi(): bool
    {
        return ($this->get()['advice_ai'] ?? false) === true;
    }

    public function saveAdviceAi(bool $on, User $by, CarbonImmutable $now): void
    {
        $config = $this->get();
        $config['started_on'] ??= $now->toDateString();
        $config['advice_ai'] = $on;
        $config['updated_by'] = trim($by->names . ' ' . $by->surnames);
        $config['updated_at'] = $now->format('Y-m-d H:i');
        Setting::set(self::SETTING, $config);
    }

    /** Si la IA ayuda en «Tu entrevista de la mañana» (apagada mientras el dueño no la encienda). */
    public function interviewAi(): bool
    {
        return ($this->get()['interview_ai'] ?? false) === true;
    }

    public function saveInterviewAi(bool $on, User $by, CarbonImmutable $now): void
    {
        $this->put(['interview_ai' => $on], $by, $now);
    }

    /** @return array{list: list<string>, month: ?string} */
    public function goals(): array
    {
        $goals = $this->get()['goals'] ?? [];

        return ['list' => array_values(array_filter((array) ($goals['list'] ?? []), 'is_string')), 'month' => $goals['month'] ?? null];
    }

    /** @param list<string> $goals */
    public function saveGoals(array $goals, User $by, CarbonImmutable $now): void
    {
        $this->put(['goals' => ['list' => $goals, 'month' => $now->format('Y-m')]], $by, $now);
    }

    private function put(array $values, User $by, CarbonImmutable $now): void
    {
        $config = $values + $this->get();
        $config['started_on'] ??= $now->toDateString();
        $config['updated_by'] = trim($by->names . ' ' . $by->surnames);
        $config['updated_at'] = $now->format('Y-m-d H:i');
        Setting::set(self::SETTING, $config);
    }

    /** @return array<string, array{on: bool, weekday?: int, apart?: bool}> */
    public function rules(): array
    {
        return ReminderRules::normalizeSettings($this->get()['rules'] ?? null);
    }

    /** Guarda qué recordatorios están encendidos y el día de la revisión semanal; si algo está mal, avisa qué. */
    public function saveRules(array $input, User $by, CarbonImmutable $now): array
    {
        if ($problems = ReminderRules::settingsProblems($input)) {
            throw ValidationException::withMessages($problems);
        }
        $config = $this->get();
        $config['started_on'] ??= $now->toDateString();
        $config['rules'] = ReminderRules::normalizeSettings(array_replace_recursive($this->rules(), $input));
        $config['updated_by'] = trim($by->names . ' ' . $by->surnames);
        $config['updated_at'] = $now->format('Y-m-d H:i');
        Setting::set(self::SETTING, $config);

        return $config['rules'];
    }
}
