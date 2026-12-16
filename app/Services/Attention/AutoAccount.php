<?php

namespace App\Services\Attention;

use App\Models\InventoryAuditLog;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\SchemaCheck;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * La cuenta «Atención automática» (dueño, 15/12/2026, la pregunta 5 de la ficha de la IA como primera línea: «los pedidos que
 * cierra el sistema solo quedan de una cuenta «Atención automática», sin comisión, que se mide en Equipo como una vendedora
 * más»). Es una cuenta del rol Vendedor que ninguna persona usa:
 * - nadie entra con ella: su contraseña es al azar y no se guarda en ningún lado;
 * - nunca recibe pedidos ni chats del reparto, aunque alguien la marque en el roster (AssignOrderService y
 *   CrmAssignmentService la saltan): solo le llegan los pedidos que el cliente confirmó con el botón (ConfirmByButton);
 * - no cobra comisión (CommissionService la salta);
 * - en Equipo sale como una vendedora más (SellerKpis cuenta el rol Vendedor).
 * Se crea sola la primera vez que hace falta (al encender «Confirmar con el botón»), queda en la auditoría del inventario
 * (auto_attention_account) y su número se guarda en el ajuste «attention.account_id».
 */
final class AutoAccount
{
    public const SETTING = 'attention.account_id';
    public const EMAIL = 'atencion-automatica@sistema.nuviora';
    public const NAME = 'Atención automática';

    /** Lo leído se guarda un minuto en el proceso (como Holidays): el reparto la mira por cada vendedora. */
    private const MEMO = 'attention-auto-account';

    private const MEMO_SECONDS = 60;

    /** El número de la cuenta, o null si todavía no existe. */
    public static function id(): ?int
    {
        $app = app();
        $known = $app->bound(self::MEMO) ? $app->make(self::MEMO) : null;
        if (is_array($known) && abs(now()->getTimestamp() - $known['at']) < self::MEMO_SECONDS) {
            return $known['id'];
        }
        $id = self::read();
        $app->instance(self::MEMO, ['at' => now()->getTimestamp(), 'id' => $id]);

        return $id;
    }

    /** ¿Es la cuenta «Atención automática»? */
    public static function is(int|string|null $userId): bool
    {
        if ($userId === null || $userId === '') {
            return false;
        }
        $id = self::id();

        return $id !== null && (int) $userId === $id;
    }

    /** Olvida lo leído (después de crearla, y en las pruebas). */
    public static function forget(): void
    {
        app()->forgetInstance(self::MEMO);
    }

    /** La cuenta; si todavía no existe, la crea (del rol Vendedor, sin forma de entrar). */
    public static function get(): User
    {
        if (($id = self::id()) && ($user = User::find($id))) {
            return $user;
        }
        $user = User::where('email', self::EMAIL)->first();
        if (!$user) {
            $roleId = Role::where('description', 'Vendedor')->value('id') ?? Role::forceCreate(['description' => 'Vendedor'])->id;
            $attributes = ['names' => self::NAME, 'surnames' => '', 'email' => self::EMAIL, 'password' => Hash::make(Str::random(64)), 'role_id' => $roleId];
            // Las columnas que en la base real no aceptan vacío (en la base de las pruebas no existen todas)
            foreach (['phone' => '', 'address' => '', 'color' => '#8A919C', 'theme' => 'light'] as $column => $value) {
                if (SchemaCheck::hasColumn('users', $column)) {
                    $attributes[$column] = $value;
                }
            }
            $user = User::forceCreate($attributes);
            try {
                InventoryAuditLog::record('auto_attention_account', 'user', $user->id, null, ['name' => self::NAME, 'email' => self::EMAIL],
                    'Se creó la cuenta «Atención automática» (sin comisión, nadie entra con ella): de ella quedan los pedidos que el cliente confirma con el botón.');
            } catch (\Throwable $e) {
                report($e);
            }
        }
        Setting::set(self::SETTING, (string) $user->id);
        self::forget();

        return $user;
    }

    private static function read(): ?int
    {
        if (!SchemaCheck::hasTable('settings')) {
            return null;
        }
        try {
            $id = Setting::get(self::SETTING);
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }
}
