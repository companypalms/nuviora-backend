<?php

namespace App\Services\Meta\Upload;

use App\Models\MetaConnection;
use App\Services\Meta\MetaApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * `.155`: lo único que el sistema puede escribir en Meta, para "Aprobar y subir" (dueño, 2026-11-17). Va aparte de
 * MetaClient, que sigue siendo de solo lectura.
 * - Crea videos, imágenes, creativos y anuncios, y copia un ad set dentro de su misma campaña.
 * - Del ad set nuevo solo cambia el nombre, el gasto mínimo y si está prendido.
 * - `.190`: el presupuesto diario de una campaña, como mucho un 20 % de una vez (la regla del dueño queda aquí, no solo
 *   en el análisis), y solo cuando el dueño lo aprobó (Apply\MetaApply).
 * - `.191`: prender o apagar un anuncio, un ad set o una campaña, y quitar el gasto mínimo de un ad set (en 0), cuando el
 *   dueño lo aprobó (Apply\MetaTurnOff).
 * - `.193`: crear la campaña del testeo de un producto nuevo, siempre apagada (Apply\MetaNewCampaigns).
 * - No tiene ningún método para borrar: un estado solo puede ser ACTIVE o PAUSED (nunca DELETED ni ARCHIVED).
 * - El token va en la cabecera, como en MetaClient, y nunca queda en un mensaje de error.
 */
final class MetaWriter
{
    private const BASE = 'https://graph.facebook.com';
    private const VIDEO_BASE = 'https://graph-video.facebook.com';

    /** Lo único que se le cambia a un ad set. */
    public const ADSET_FIELDS = ['name', 'status', 'daily_min_spend_target'];

    /** Los únicos estados que se pueden poner: prender o apagar, nunca borrar ni archivar. */
    public const STATUSES = ['ACTIVE', 'PAUSED'];

    /** `.190` (dueño, 2026-11-02: "nunca más de 20 % en 24 h"): lo más que cambia un presupuesto de una vez. */
    public const BUDGET_MAX_PCT = 20;

    private string $version;

    public function __construct(private readonly string $token, private readonly ?string $appSecret = null, ?string $version = null)
    {
        $this->version = $version ?: (string) config('services.meta.graph_version', 'v26.0');
    }

    public static function for(MetaConnection $connection): self
    {
        return new self((string) $connection->access_token, $connection->app_secret ?: null);
    }

    /** Un video que Meta baja de un enlace (el del almacén o el de Drive). @return string el id del video */
    public function videoFromUrl(string $act, string $url, string $name): string
    {
        return (string) $this->post(self::BASE, "{$act}/advideos", ['file_url' => $url, 'name' => $name])['id'];
    }

    /** Un video que se le manda a Meta (los del almacén de esta PC, que Meta no puede bajar). @return string el id */
    public function videoFromFile(string $act, string $bytes, string $fileName, string $name): string
    {
        return (string) $this->post(self::VIDEO_BASE, "{$act}/advideos", ['name' => $name], ['source', $bytes, $fileName])['id'];
    }

    /** Una imagen. @return string su hash */
    public function image(string $act, string $bytes, string $name): string
    {
        $r = $this->post(self::BASE, "{$act}/adimages", ['bytes' => base64_encode($bytes), 'name' => $name]);
        $first = is_array($r['images'] ?? null) ? reset($r['images']) : null;
        if (!is_array($first) || empty($first['hash'])) {
            throw new MetaApiException(MetaApiException::META, 'Meta no devolvió la imagen subida.');
        }

        return (string) $first['hash'];
    }

    /** Copia un ad set (sin sus anuncios) dentro de una campaña, apagado. @return string el id del ad set nuevo */
    public function copyAdset(string $adsetId, string $campaignId): string
    {
        $r = $this->post(self::BASE, "{$adsetId}/copies", ['campaign_id' => $campaignId, 'deep_copy' => false, 'status_option' => 'PAUSED']);
        $id = $r['copied_adset_id'] ?? null;
        if (!$id) {
            throw new MetaApiException(MetaApiException::META, 'Meta no devolvió el ad set copiado.');
        }

        return (string) $id;
    }

    /** El nombre, el gasto mínimo o el estado de un ad set (nada más). */
    public function updateAdset(string $adsetId, array $fields): void
    {
        $extra = array_diff(array_keys($fields), self::ADSET_FIELDS);
        if ($extra !== [] || !preg_match('/^\d+$/', $adsetId)) {
            throw new \InvalidArgumentException('Al ad set solo se le cambia el nombre, el gasto mínimo o el estado.');
        }
        $this->post(self::BASE, $adsetId, $fields);
    }

    /**
     * `.190`: el presupuesto diario de una campaña (CBO), en centavos de la moneda de la cuenta. Solo si sabe de cuánto
     * parte y el cambio es como mucho un 20 %; si no, ni llama a Meta. `.220` "floor": bajar al mínimo antes de pausar puede ser
     * más (solo una bajada).
     */
    public function campaignBudget(string $campaignId, int $fromCents, int $toCents, bool $floor = false): void
    {
        if (!preg_match('/^\d+$/', $campaignId) || $fromCents <= 0 || $toCents <= 0) {
            throw new \InvalidArgumentException('Falta la campaña o el presupuesto.');
        }
        if (!($floor && $toCents < $fromCents) && abs($toCents - $fromCents) > (int) ceil($fromCents * self::BUDGET_MAX_PCT / 100)) {
            throw new \InvalidArgumentException('Un presupuesto no cambia más de ' . self::BUDGET_MAX_PCT . ' % de una vez.');
        }
        $r = $this->post(self::BASE, $campaignId, ['daily_budget' => $toCents]);
        if (($r['success'] ?? null) !== true) {
            throw new MetaApiException(MetaApiException::META, 'Meta no confirmó el presupuesto nuevo.');
        }
    }

    /** `.191`: prender o apagar un anuncio, un ad set o una campaña (ACTIVE o PAUSED: nunca borrar ni archivar). */
    public function status(string $objectId, string $status): void
    {
        if (!preg_match('/^\d+$/', $objectId) || !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Solo se prende o se apaga, y con su número de Meta.');
        }
        $r = $this->post(self::BASE, $objectId, ['status' => $status]);
        if (($r['success'] ?? null) !== true) {
            throw new MetaApiException(MetaApiException::META, 'Meta no confirmó el cambio.');
        }
    }

    /** `.193`: lo único que lleva una campaña nueva. */
    public const CAMPAIGN_FIELDS = ['name', 'objective', 'status', 'special_ad_categories', 'daily_budget', 'bid_strategy', 'buying_type'];

    /**
     * `.193`: una campaña nueva (la del testeo de un producto nuevo), siempre APAGADA: el dueño la revisa y la prende.
     * @return string el id de la campaña
     */
    public function createCampaign(string $act, array $fields): string
    {
        if (!preg_match('/^act_\d+$/', $act) || array_diff(array_keys($fields), self::CAMPAIGN_FIELDS) !== [] || empty($fields['name'])) {
            throw new \InvalidArgumentException('Una campaña nueva lleva solo su nombre, objetivo, presupuesto y estrategia.');
        }
        $fields['status'] = 'PAUSED';
        $fields['special_ad_categories'] ??= [];

        return (string) $this->post(self::BASE, "{$act}/campaigns", $fields)['id'];
    }

    /** @return string el id del creativo */
    public function creative(string $act, array $spec): string
    {
        return (string) $this->post(self::BASE, "{$act}/adcreatives", $spec)['id'];
    }

    /** @return string el id del anuncio */
    public function ad(string $act, array $fields): string
    {
        return (string) $this->post(self::BASE, "{$act}/ads", $fields)['id'];
    }

    /** @param ?array{0: string, 1: string, 2: string} $file el campo, el contenido y el nombre del archivo */
    private function post(string $base, string $path, array $params, ?array $file = null): array
    {
        if (!preg_match('#^(act_\d+/(advideos|adimages|adcreatives|ads|campaigns)|\d+/copies|\d+)$#', $path)) {
            throw new \InvalidArgumentException("No se escribe en {$path}.");
        }
        // .190: nunca borrar ni archivar, por ningún camino
        foreach (['status', 'status_option'] as $field) {
            if (array_key_exists($field, $params) && !in_array($params[$field], self::STATUSES, true)) {
                throw new \InvalidArgumentException('Un estado solo puede ser ' . implode(' o ', self::STATUSES) . '.');
            }
        }
        $proof = $this->appSecret ? hash_hmac('sha256', $this->token, $this->appSecret) : null;
        if ($proof) {
            $params['appsecret_proof'] = $proof;
        }
        $params = array_map(fn ($v) => is_array($v) ? json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), $params);
        $url = $base . '/' . $this->version . '/' . $path;

        try {
            $request = Http::withToken($this->token)->acceptJson()->connectTimeout(10)->timeout($file ? 75 : 50);
            $response = $file ? $request->attach(...$file)->post($url, $params) : $request->asForm()->post($url, $params);
        } catch (ConnectionException $e) {
            throw new MetaApiException(MetaApiException::TIMEOUT, MetaApiException::clean($e->getMessage(), [$this->token, $proof]));
        }
        if ($response->failed()) {
            $error = $response->json('error');
            if (!is_array($error)) {
                $error = ['message' => 'HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 300)];
            }
            throw MetaApiException::fromError($response->status(), $error, [$this->token, $proof]);
        }
        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
