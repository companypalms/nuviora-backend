<?php

namespace App\Models;

use App\Services\Meta\Queue\QueueRules;
use Illuminate\Database\Eloquent\Model;

/**
 * Un encargo de la cola de producción (Etapa 5, paso 4a): un batch de creativos de un producto, con sus piezas. Al
 * aprobarlo recibe su número B#### y cada pieza su C####. Ver QueueRules para los estados y EditorRules para los editores.
 */
class CreativeBatch extends Model
{
    protected $fillable = ['product_id', 'number', 'position', 'status', 'kind', 'angle_code', 'concept', 'hypothesis', 'goal', 'test_idea', 'improve', 'audience', 'persona_id', 'testing_round',
        'reference_creative_id', 'learning_city_id', 'format', 'style', 'keep', 'offer', 'deliverables', 'urgency', 'due_date', 'source', 'proposed_on',
        'approved_at', 'approved_by', 'status_at', 'status_by', 'discard_reason', 'testing_at', 'tested_at', 'result', 'learning', 'created_by',
        'editor_id', 'assigned_at', 'assigned_by', 'started_at', 'delivered_at', 'suggested_reference_id',
        'sent_back_at', 'sent_back_by', 'sent_back_note', 'sent_back_pieces', 'sent_back_editor_id'];

    protected $casts = [
        'original_missing_at' => 'datetime',
        'due_date' => 'date:Y-m-d',
        'proposed_on' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'status_at' => 'datetime',
        'testing_at' => 'datetime',
        'tested_at' => 'datetime',
        'result' => 'array',
        'assigned_at' => 'datetime',
        'started_at' => 'datetime',
        'delivered_at' => 'datetime',
        'sent_back_at' => 'datetime',
        'sent_back_pieces' => 'array',
        'owner_review_at' => 'datetime', // .219
        'sample_on' => 'date:Y-m-d', // la «Muestra del día»
    ];

    public function pieces()
    {
        return $this->hasMany(CreativeBatchPiece::class)->orderBy('position');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function reference()
    {
        return $this->belongsTo(MetaCreative::class, 'reference_creative_id');
    }

    public function learningCity()
    {
        return $this->belongsTo(City::class, 'learning_city_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function statusUser()
    {
        return $this->belongsTo(User::class, 'status_by');
    }

    /** .64: el buyer persona de la ficha al que le habla (el editor solo ve ese). */
    public function persona()
    {
        return $this->belongsTo(ProductPersona::class, 'persona_id');
    }

    /** `.148`: quién lo devolvió desde la banca (el dueño) y quién lo había hecho. */
    public function sentBackUser()
    {
        return $this->belongsTo(User::class, 'sent_back_by');
    }

    public function sentBackEditor()
    {
        return $this->belongsTo(User::class, 'sent_back_editor_id');
    }

    /** El editor que lo hace (paso 5a). */
    public function editor()
    {
        return $this->belongsTo(User::class, 'editor_id');
    }

    /** Sus entregas, la más nueva primero. */
    public function deliveries()
    {
        return $this->hasMany(CreativeBatchDelivery::class)->orderByDesc('version');
    }

    /**
     * `.141` (el editor: "este es el que está pidiendo, revisa pues es el mismo no?"): el creativo que este encargo varía.
     * Solo en una iteración; en un concepto nuevo (o un ángulo nuevo, o arriba del embudo) el creativo es la referencia (lo
     * que ya funciona en ese ángulo), no lo que se varía.
     */
    public function iteratesId(): ?int
    {
        return $this->kind === 'iteration' && $this->reference_creative_id ? (int) $this->reference_creative_id : null;
    }

    /**
     * Sin los batches ya hechos que el líder está cargando a la banca (sus videos todavía suben): no son un encargo de nadie
     * (`.95`). Cargándose = en producción y sin ningún video guardado en sus piezas. Uno ya cargado que se devuelve sí es un
     * encargo: sus piezas ya tienen su video (o su enlace).
     */
    public function scopeWithoutLoading($query)
    {
        return $query->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'imported')->orWhere('status', '!=', 'production')
            ->orWhereHas('pieces', fn ($p) => $p->where(fn ($p) => $p->whereNotNull('file_id')->orWhereNotNull('link'))));
    }

    /** El mismo criterio de withoutLoading, para un batch. */
    public function isLoading(): bool
    {
        return $this->source === 'imported' && $this->status === 'production'
            && !$this->pieces()->where(fn ($p) => $p->whereNotNull('file_id')->orWhereNotNull('link'))->exists();
    }

    /** "B0123", o null si todavía no se aprobó. */
    public function code(): ?string
    {
        return $this->number !== null ? QueueRules::batchCode($this->number) : null;
    }
}
