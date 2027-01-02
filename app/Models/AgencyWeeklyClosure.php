<?php

namespace App\Models;

use App\Services\Business\Holidays;
use App\Services\Delivery\Closures\ClosureFileError;
use App\Services\Finance\EstimatedAgencyDebts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * El cierre semanal de una agencia (Módulo 3 de Fran, §20 a §37, §46): una semana de lunes a domingo, el archivo que
 * sube la agencia, lo que el sistema calculó, lo que la agencia cobra y el monto final aprobado.
 */
class AgencyWeeklyClosure extends Model
{
    /**
     * La primera semana que la agencia tiene que subir sí o sí (dueño, 31/12/2026: «vamos a colocar obligatorio que la agencia monte en el
     * sistema el PDF… todos los miércoles»): su ventana sale el miércoles 06/01/2027. Las de antes se pagaron por fuera y no se piden.
     */
    public const REQUIRED_FROM = '2026-12-28';

    // §36
    public const PENDING_FILE = 'pendiente_archivo';
    public const FILE_RECEIVED = 'archivo_recibido';
    public const PROCESSING = 'procesando';
    public const PENDING_REVIEW = 'pendiente_revision';
    public const READY = 'listo_pago';
    public const PAID = 'pagado';

    public const STATUS_LABEL = [
        self::PENDING_FILE => 'Pendiente de archivo',
        self::FILE_RECEIVED => 'Archivo recibido',
        self::PROCESSING => 'Procesando',
        self::PENDING_REVIEW => 'Pendiente de revisión',
        self::READY => 'Listo para pago',
        self::PAID => 'Pagado',
    ];

    /** §38: lo que ve la agencia. Sin montos internos ni discrepancias: solo en qué punto está. */
    public const AGENCY_LABEL = [
        self::PENDING_FILE => 'Pendiente',
        self::FILE_RECEIVED => 'Archivo recibido',
        self::PROCESSING => 'Archivo recibido',
        self::PENDING_REVIEW => 'En revisión',
        self::READY => 'Procesado',
        self::PAID => 'Pagado',
    ];

    protected $fillable = [
        'agency_id', 'period_start', 'period_end', 'status', 'trips_count', 'expected_total', 'reported_total',
        'final_approved_total', 'manual_total', 'manual_reason', 'summary', 'processing_error', 'uploaded_at', 'processed_at', 'approved_at', 'approved_by',
        'paid_at', 'paid_by', 'payment_amount', 'payment_date', 'payment_method', 'payment_reference', 'payment_receipt_path',
        'charges_total', // .206: lo que se descontó por faltantes al pagarlo
    ];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'expected_total' => 'float',
        'reported_total' => 'float',
        'final_approved_total' => 'float',
        'charges_total' => 'float',
        'manual_total' => 'float',
        'payment_amount' => 'float',
        'payment_date' => 'date:Y-m-d',
        'summary' => 'array',
        'uploaded_at' => 'datetime',
        'processed_at' => 'datetime',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function agency()
    {
        return $this->belongsTo(User::class, 'agency_id');
    }

    public function files()
    {
        return $this->hasMany(AgencyClosureFile::class, 'closure_id')->orderByDesc('version');
    }

    public function currentFile()
    {
        return $this->hasOne(AgencyClosureFile::class, 'closure_id')->where('is_current', true)->latestOfMany('version');
    }

    public function rows()
    {
        return $this->hasMany(AgencyClosureRow::class, 'closure_id')->where('is_current', true)->orderBy('position');
    }

    public function discrepancies()
    {
        return $this->hasMany(AgencyClosureDiscrepancy::class, 'closure_id')->where('is_current', true);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /** "5–11 octubre" (§23, §31). */
    public function weekLabel(): string
    {
        $from = $this->period_start;
        $to = $this->period_end;
        $month = fn (Carbon $d) => $d->copy()->locale('es')->translatedFormat('F');

        return $from->month === $to->month
            ? "{$from->day}–{$to->day} {$month($to)}"
            : "{$from->day} {$month($from)} – {$to->day} {$month($to)}";
    }

    /**
     * §104: el monto provisional mientras no se apruebe: lo que el sistema calculó del archivo o, si la agencia todavía no
     * lo sube, lo que cuestan sus carreras de esa semana (lo mismo que resta la ganancia: EstimatedAgencyDebts, 02/01/2027). Finanzas ›
     * Agencias y la misión "Pagar a las agencias" (.135).
     */
    public function provisionalTotal(): float
    {
        return round((float) ($this->expected_total ?? app(EstimatedAgencyDebts::class)->amounts(collect([$this]))[$this->id]['amount']), 2);
    }

    /** Se pagó por fuera del sistema, sin su archivo («Ya lo pagué por fuera», AgencyCash::payOutside): se puede deshacer. */
    public function paidOutside(): bool
    {
        return $this->status === self::PAID && !empty($this->summary['outside']);
    }

    /** No tiene un archivo leído ni leyéndose: el sistema no sabe lo que cobra la agencia. */
    public function withoutReadFile(): bool
    {
        return $this->status === self::PENDING_FILE || ($this->status === self::FILE_RECEIVED && $this->processing_error !== null);
    }

    /** §21 y §22: el momento del aviso, en la semana siguiente (por defecto, el miércoles a las 11:00). Si es feriado, el siguiente día de trabajo. */
    public function reminderAt(AgencyClosureSetting $setting): Carbon
    {
        $day = max(1, min(7, (int) $setting->closing_day));

        $at = Carbon::parse($this->period_end->toDateString() . ' ' . $setting->timeLabel(), config('app.timezone'))->addDays($day);
        for ($moved = Holidays::isHoliday($at); $moved && (Holidays::isHoliday($at) || $at->isSunday());) {
            $at->addDay();
        }

        return $at;
    }

    public function isRequired(): bool
    {
        return $this->period_start->toDateString() >= self::REQUIRED_FROM;
    }

    /** El archivo que subió no sirve y tiene que mandar otro. Si la falla fue nuestra, o ya había cumplido y administración lo cambió, no. */
    public function needsNewFile(): bool
    {
        return $this->status === self::FILE_RECEIVED && $this->badFile();
    }

    /** El último archivo que mandó no se pudo leer por culpa del archivo, aunque la semana ya se haya pagado por fuera. */
    public function badFile(): bool
    {
        return $this->processing_error !== null && $this->processed_at === null // si ya se leyó una vez, cumplió
            && ($this->summary['failure']['kind'] ?? null) !== ClosureFileError::OURS && empty($this->summary['delivered']);
    }

    public function missingFile(): bool
    {
        return $this->status === self::PENDING_FILE || $this->needsNewFile();
    }

    /** §22: se ve desde el día del aviso hasta que la agencia sube un archivo que se pueda leer. */
    public function reminderDue(AgencyClosureSetting $setting, ?Carbon $now = null): bool
    {
        return $setting->reminder_active && $this->missingFile()
            && ($now ?? now(config('app.timezone')))->greaterThanOrEqualTo($this->reminderAt($setting));
    }
}
