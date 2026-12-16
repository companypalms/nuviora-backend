<?php

namespace Tests\Support;

use App\Models\Setting;
use App\Models\StorefrontDraft;
use App\Services\Business\Holidays;
use App\Services\Storefront\AbandonedMessages;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * El formulario sin terminar, la 5B (dueño 15/12/2026): la base de sus pruebas (tests/Feature/Storefront/AbandonedMessagesTest.php).
 * Arma la tienda de la 5A (TiendaBase: Solo Brillo en la tienda 4, Distrito Capital con la agencia 20 y Carabobo con la 21) y le
 * suma lo de WhatsApp: los mensajes, las conversaciones, el reparto, los avisos a n8n y la tabla de «No, gracias» (la migración
 * de la 5B). Meta y n8n son de mentira (Http::fake): las 2 plantillas se aprueban o no con $plantillas, cada envío contesta con
 * su número («wamid.1», «wamid.2»…) y la nota del número sale de $nota. En la base en memoria: nunca la local, ni Meta, ni n8n.
 */
final class SinTerminarBase
{
    public const N8N = 'https://n8n.prueba.test/webhook/formulario-sin-terminar';

    /** El estado de cada plantilla en Meta (APPROVED, PAUSED… o null: no existe). */
    public static array $plantillas = [];

    /** Los botones como los tiene Meta (null: los de la ficha, en su orden). */
    public static ?array $botones = null;

    /** La nota del número en Meta (GREEN, YELLOW, RED) o null: Meta no deja leerla. */
    public static ?string $nota = 'GREEN';

    public static int $enviados = 0;

    /** Lo que Meta contesta al mandar (null: lo acepta con su número). */
    public static ?array $rechazo = null;

    public static function armar(): void
    {
        TiendaBase::armar();
        Schema::table('clients', function ($t) {
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->timestamp('last_whatsapp_received_at')->nullable();
            $t->timestamp('last_interaction_at')->nullable();
        });
        Schema::table('users', fn ($t) => $t->json('agency_schedule')->nullable());
        Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(),
            $t->string('message_id')->nullable(), $t->text('body'), $t->boolean('is_from_client'), $t->string('message_type')->default('outgoing_agent_message'),
            $t->string('template_name', 120)->nullable(), $t->string('status')->default('sent'), $t->integer('error_code')->nullable(),
            $t->string('error_reason', 500)->nullable(), $t->json('media')->nullable(), $t->timestamp('sent_at')->nullable(), $t->timestamps()]);
        Schema::create('whatsapp_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(),
            $t->unsignedBigInteger('shop_id')->nullable(), $t->string('status')->default('open'), $t->string('conversation_bucket')->nullable(),
            $t->timestamp('last_message_at')->nullable(), $t->boolean('is_manual_bucket')->default(false), $t->timestamps()]);
        Schema::create('daily_agent_rosters', fn ($t) => [$t->id(), $t->date('date'), $t->unsignedBigInteger('agent_id'), $t->unsignedBigInteger('shop_id'),
            $t->boolean('is_active')->default(true), $t->boolean('is_whatsapp_active')->default(false), $t->timestamps()]);
        // las plantillas del panel (/send las busca por su nombre o su etiqueta)
        Schema::create('whatsapp_templates', fn ($t) => [$t->id(), $t->string('name')->unique(), $t->string('label'), $t->text('body'), $t->string('language')->nullable(),
            $t->boolean('is_official')->default(false), $t->boolean('visible_to_sellers')->default(true), $t->json('meta_components')->nullable(), $t->timestamps()]);
        Schema::create('webhooks', fn ($t) => [$t->id(), $t->string('name'), $t->string('url'), $t->string('event_type')->default('order.status_changed'),
            $t->unsignedBigInteger('status_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
        (require database_path('migrations/2026_12_15_235800_create_whatsapp_opt_outs.php'))->up();
        // los feriados de fin de año, como los siembra en producción la migración de la .236 (2026_12_15_140000_seed_business_holidays)
        Setting::set(Holidays::SETTING, ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01']);
        DB::table('webhooks')->insert(['name' => 'Formulario sin terminar', 'url' => self::N8N, 'event_type' => 'storefront.abandoned', 'is_active' => true]);
        config(['app.external_api_key' => 'clave-de-prueba']);
        self::meta();
    }

    /** Meta y n8n de mentira. */
    public static function meta(array $plantillas = ['formulario_sin_terminar_1' => 'APPROVED', 'formulario_sin_terminar_2' => 'APPROVED']): void
    {
        self::$plantillas = $plantillas;
        self::$botones = null;
        self::$nota = 'GREEN';
        self::$enviados = 0;
        self::$rechazo = null;
        config(['services.whatsapp.access_token' => 'token-de-prueba', 'services.whatsapp.phone_number_id' => 'P1', 'services.whatsapp.waba_id' => 'W1']);
        Http::fake([
            'graph.facebook.com/v21.0/W1/message_templates*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $name = $q['name'] ?? '';
                $status = self::$plantillas[$name] ?? null;

                return Http::response(['data' => $status === null ? [] : [self::plantilla($name, $status)]]);
            },
            'graph.facebook.com/v21.0/P1/messages' => function () {
                if (self::$rechazo !== null) {
                    return Http::response(['error' => self::$rechazo], 400);
                }

                return Http::response(['messages' => [['id' => 'wamid.' . (++self::$enviados)]]]);
            },
            'graph.facebook.com/v21.0/P1?*' => fn () => self::$nota === null ? Http::response(['error' => ['message' => 'sin permiso']], 403)
                : Http::response(['quality_rating' => self::$nota, 'id' => 'P1']),
            'n8n.prueba.test/*' => Http::response(['ok' => true]),
        ]);
    }

    /** Una plantilla como la devuelve Meta (con los botones de la ficha). */
    public static function plantilla(string $name, string $status): array
    {
        $n = AbandonedMessages::numberOf($name);
        $buttons = self::$botones ?? [
            ['type' => 'URL', 'text' => 'Terminar mi pedido', 'url' => 'https://api.nuviora.cloud/tienda/volver/{{1}}', 'example' => ['https://api.nuviora.cloud/tienda/volver/K7P2QX9MHA']],
            ['type' => 'QUICK_REPLY', 'text' => 'No, gracias'],
        ];

        return ['name' => $name, 'status' => $status, 'language' => 'es', 'category' => 'MARKETING', 'id' => "T-{$name}",
            'components' => [['type' => 'BODY', 'text' => AbandonedMessages::TEMPLATES[$n]['text']], ['type' => 'BUTTONS', 'buttons' => $buttons]]];
    }

    /** Prende «Guardar el formulario sin terminar» (5A) y «Escribirle por WhatsApp» (5B), como al aprobarlo el dueño. */
    public static function prender(array $x = []): void
    {
        StorefrontCatalog::saveSettings($x + ['abandoned_on' => true, 'abandoned_whatsapp_on' => true, 'abandoned_whatsapp_since' => now()->subDay()->toDateTimeString()]);
    }

    /** Un código que (no) le toca al grupo sin mensajes (crc32 % 5). */
    public static function codigo(bool $control = false, int $desde = 0): string
    {
        for ($i = $desde; ; $i++) {
            $code = 'K7P2QX' . strtoupper(str_pad(base_convert((string) $i, 10, 36), 4, 'A', STR_PAD_LEFT));
            if ((crc32($code) % 5 === 0) === $control && !StorefrontDraft::where('code', $code)->exists()) {
                return $code;
            }
        }
    }

    /** Un formulario «sin terminar» de María (0414-1234567) en Distrito Capital, que se fue hace un minuto. */
    public static function borrador(array $x = []): StorefrontDraft
    {
        $d = new StorefrontDraft();
        $d->forceFill($x + ['product_id' => 7, 'code' => self::codigo(), 'visitor_id' => 'v-5b', 'phone_last10' => '4141234567',
            'phone' => '+584141234567', 'name' => 'María José Pérez', 'offer_id' => 32, 'units' => 2, 'city_id' => 1,
            'landing_url' => 'https://solobrillo.com/products/solo-brillo?utm_campaign=1202', 'page_url' => 'https://solobrillo.com/products/solo-brillo',
            'last_activity_at' => now()->subMinutes(16), 'status' => StorefrontDraft::SIN_TERMINAR, 'abandoned_at' => now()->subMinute(),
            'created_at' => now()->subMinutes(20), 'updated_at' => now()->subMinute()])->save();

        return $d->fresh();
    }

    /** La respuesta de WhatsApp de Meta (un botón de una plantilla o un texto). */
    public static function webhook(string $messageId, array $message, string $from = '584141234567'): array
    {
        return ['entry' => [['changes' => [['value' => ['messages' => [['from' => $from, 'id' => $messageId, 'timestamp' => (string) now()->timestamp] + $message]]]]]]];
    }

    /** Lo que Meta avisa de un mensaje que salió (entregado, leído o fallido con su código). */
    public static function estado(string $waId, string $status, ?int $code = null): array
    {
        return ['entry' => [['changes' => [['value' => ['statuses' => [['id' => $waId, 'status' => $status, 'timestamp' => (string) now()->timestamp]
            + ($code ? ['errors' => [['code' => $code, 'title' => 'error']]] : [])]]]]]]];
    }
}
