<?php

namespace App\Models;

use App\Services\Payments\ReceiptChecker;
use App\Services\Payments\ReceiptReader;
use App\Support\SchemaCheck;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CompanyAccount extends Model
{
    protected $fillable = [
        'name',
        'icon',
        'method',
        'currency',
        'statement_source_id',
        'financial_account_id',
        'details',
        'is_active',
        'takes_orders', // .60: recibe órdenes nuevas de pago móvil (pausarla sin desactivarla)
    ];

    protected $casts = [
        'details' => 'array',
        'is_active' => 'boolean',
        'takes_orders' => 'boolean',
    ];

    protected $appends = ['statement_source_name'];

    /** Las monedas en que se registra un método (documento de Fran del 2026-10-06, §2). */
    public const CURRENCIES = ['VES', 'USD', 'USDT', 'EUR'];

    /**
     * Plan «.236» (datos-2, dueño 14/12/2026): dónde queda anotado que una cuenta recibió pagos (tabla => columna). Las cinco
     * primeras tienen la llave con nullOnDelete: borrar la cuenta les quitaba a qué cuenta se pagó. pay_notices (el aviso
     * «Antes de recibir» de la .229) guarda la cuenta que se le mandó al cliente. Una cuenta que aparece en alguna ya no se
     * borra: solo se apaga.
     */
    public const USED_IN = [
        'orders' => 'payment_account_id',
        'receipt_checks' => 'company_account_id',
        'reconciliation_items' => 'company_account_id',
        'payable_payments' => 'company_account_id',
        'inventory_transfer_trips' => 'company_account_id',
        'pay_notices' => 'payment_account_id',
    ];

    /** Plan «.236»: de estas cuentas, las que ya se usaron (una consulta por tabla). @return list<int> */
    public static function usedIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $used = [];
        foreach (self::USED_IN as $table => $column) {
            // pay_notices nació en la .229: si la migración todavía no corrió, no se mira
            if ($table === 'pay_notices' && !SchemaCheck::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn($column, $ids)->distinct()->pluck($column) as $id) {
                $used[(int) $id] = true;
            }
        }

        return array_values(array_filter($ids, fn ($id) => isset($used[$id])));
    }

    /** Plan «.236»: si algún pedido, comprobante, conciliación, pago o aviso al cliente tiene esta cuenta. */
    public function isUsed(): bool
    {
        return self::usedIds([$this->id]) !== [];
    }

    /**
     * Los métodos digitales que puede tener una cuenta: los tipos de comprobante que distingue la IA (§2 del documento
     * de Fran: el método, la moneda y el extracto de cada cuenta se configuran aquí, no en el código).
     * @return array<string, string> código => nombre
     */
    public static function methods(): array
    {
        $kinds = array_diff(ReceiptReader::KINDS, ['efectivo', 'otro', 'ilegible']);

        return array_combine($kinds, array_map(fn ($k) => ReceiptChecker::KIND_LABEL[$k] ?? $k, $kinds));
    }

    public function statementSource()
    {
        return $this->belongsTo(StatementSource::class);
    }

    /** La cuenta de la caja a la que entra lo que llega por este método (Módulo 4, R14 y §75). */
    public function financialAccount()
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    public function getStatementSourceNameAttribute(): ?string
    {
        return $this->statementSource?->name;
    }
}
