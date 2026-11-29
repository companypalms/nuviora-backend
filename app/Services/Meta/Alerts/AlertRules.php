<?php

namespace App\Services\Meta\Alerts;

/**
 * `.189` (dueño, 2026-11-29: "avisarme si alguna campaña o ads ha sido bloqueado o restringido, al igual que una CP o BM"):
 * qué cuenta como un problema de Meta, cómo se dice y qué hacer (PHP puro). Solo lo que el dueño tiene prendido: un
 * anuncio apagado o de una campaña apagada no avisa. Los códigos de las cuentas son los de la referencia de Meta
 * (Ad Account: account_status y disable_reason, leída el 2026-11-29).
 */
class AlertRules
{
    /** Cada tipo de aviso: qué es, qué tan grave (red o amber) y qué hacer. */
    public const KINDS = [
        'ad_rejected' => ['level' => 'red', 'steps' => 'Ábrelo en Meta y mira el motivo. Corrige el anuncio y pide otra revisión, o apágalo y usa otro creativo. Mientras esté rechazado, no sale.'],
        'ad_issues' => ['level' => 'amber', 'steps' => 'Ábrelo en Meta: ahí dice qué hay que arreglar. Mientras tanto puede gastar poco o nada.'],
        'adset_issues' => ['level' => 'amber', 'steps' => 'Ábrelo en Meta: ahí dice qué hay que arreglar. Mientras tanto, sus anuncios pueden gastar poco o nada.'],
        'campaign_issues' => ['level' => 'amber', 'steps' => 'Ábrela en Meta: ahí dice qué hay que arreglar. Mientras tanto, sus anuncios pueden gastar poco o nada.'],
        'billing' => ['level' => 'red', 'steps' => 'Revisa el método de pago de la cuenta en Meta (Configuración de pagos). Hasta que se pague, esos anuncios no salen.'],
        'account_billing' => ['level' => 'red', 'steps' => 'Revisa el método de pago de la cuenta en Meta (Configuración de pagos). Mientras no se pague, no sale ningún anuncio de esta cuenta.'],
        'account' => ['level' => 'red', 'steps' => 'Ábrela en Calidad de la cuenta de Meta: ahí dice el motivo y si puedes pedir una revisión. Mientras tanto, no sale ningún anuncio de esta cuenta.'],
        'account_lost' => ['level' => 'red', 'steps' => 'Revisa en tu BM que el usuario del sistema siga teniendo acceso a esta cuenta (Configuración del negocio › Usuarios del sistema). Mientras tanto, el sistema no ve sus campañas.'],
        'token' => ['level' => 'red', 'steps' => 'Genera un token nuevo del usuario del sistema y pégalo en Integraciones › Meta Ads › Conexiones (GUIA-PERMISO-META.md). Mientras tanto, el sistema no ve tus campañas y el análisis queda con datos viejos.'],
        'bm' => ['level' => 'red', 'steps' => 'Ábrelo en Calidad de la cuenta de Meta: si está restringido, ahí dice el motivo y cómo pedir una revisión.'],
    ];

    /** Los que salen de leer los anuncios, conjuntos y campañas de una cuenta (MetaAlerts::entities). */
    public const ENTITY_KINDS = ['ad_rejected', 'ad_issues', 'adset_issues', 'campaign_issues', 'billing'];

    /** Los de las cuentas y el BM (MetaAlerts::accounts). */
    public const ACCOUNT_KINDS = ['account', 'account_billing', 'account_lost', 'bm'];

    /** Los estados de Meta que son un problema en un anuncio, conjunto o campaña. */
    public const BAD_STATUSES = ['DISAPPROVED', 'WITH_ISSUES', 'PENDING_BILLING_INFO'];

    /** account_status de Meta, en palabras (1 y 201 están bien). */
    public const ACCOUNT_STATUS = [
        2 => 'desactivada', 3 => 'sin pagar', 7 => 'en revisión de Meta', 8 => 'con un pago pendiente', 9 => 'en período de gracia (hay un pago sin hacer)',
        100 => 'por cerrarse', 101 => 'cerrada', 202 => 'cerrada',
    ];

    /** disable_reason de Meta, en palabras: por qué la desactivó. */
    public const DISABLE_REASONS = [
        1 => 'las políticas de publicidad (integridad)',
        2 => 'una revisión de propiedad intelectual',
        3 => 'un riesgo en el pago',
        4 => 'actividad sospechosa: Meta la cerró',
        5 => 'una revisión de cumplimiento de anuncios',
        6 => 'la integridad del negocio (el BM)',
        7 => 'un cierre definitivo',
        8 => 'no usarse (cuenta de revendedor)',
        9 => 'no usarse',
        10 => 'ser una cuenta paraguas de agencia',
        11 => 'las políticas del Business Manager (el BM)',
        12 => 'datos falsos o engañosos de la cuenta',
        13 => 'dejar de compartirse con la empresa dueña',
        14 => 'una revisión de los mensajes (anuncios a WhatsApp o Messenger)',
        15 => 'que Meta cree que la hackearon',
    ];

    /** Los motivos que apuntan al BM (BUSINESS_INTEGRITY_RAR y BUSINESS_MANAGER_INTEGRITY_POLICY). */
    public const BM_REASONS = [6, 11];

    /**
     * El problema de un anuncio, conjunto o campaña que el dueño tiene prendido, o null. Lo apagado no avisa: si el dueño lo
     * apagó, ya no es un problema que tenga que resolver.
     */
    public static function entity(string $level, ?string $status, ?string $effective): ?string
    {
        if ($status !== 'ACTIVE') {
            return null;
        }

        return match (true) {
            $effective === 'PENDING_BILLING_INFO' => 'billing',
            $level === 'ad' && $effective === 'DISAPPROVED' => 'ad_rejected',
            $effective === 'WITH_ISSUES' => "{$level}_issues",
            default => null,
        };
    }

    /** El problema de una cuenta publicitaria por su estado: [tipo, nivel], o null si está bien. */
    public static function account(?int $status): ?array
    {
        if ($status === null || in_array($status, [1, 201], true)) {
            return null;
        }

        return match ($status) {
            3, 8 => ['account_billing', 'red'],
            9 => ['account_billing', 'amber'],
            7 => ['account', 'amber'],
            default => ['account', 'red'],
        };
    }

    /** "Está desactivada por las políticas de publicidad (integridad)." */
    public static function accountReason(?int $status, ?int $reason): string
    {
        $text = 'Está ' . (self::ACCOUNT_STATUS[$status] ?? "con el estado {$status} de Meta");
        if ($reason && isset(self::DISABLE_REASONS[$reason])) {
            $text .= ' por ' . self::DISABLE_REASONS[$reason];
        } elseif ($reason) {
            $text .= " (motivo {$reason} de Meta)";
        }

        return $text . '.';
    }

    /**
     * El motivo que da Meta, en una línea: el de la revisión de un anuncio (ad_review_feedback: {global: {política: texto}}
     * y por plataforma) y el de los problemas de cualquier nivel (issues_info: [{error_summary, error_message}]).
     */
    public static function reason(array $row): ?string
    {
        $parts = [];
        $feedback = (array) ($row['ad_review_feedback'] ?? []);
        $maps = [(array) ($feedback['global'] ?? [])];
        foreach ((array) ($feedback['placement_specific'] ?? []) as $byPlatform) {
            $maps[] = (array) $byPlatform;
        }
        foreach ($maps as $map) {
            foreach ($map as $policy => $text) {
                $text = trim(is_scalar($text) ? (string) $text : '');
                $policy = is_string($policy) ? trim(str_replace('_', ' ', $policy)) : '';
                $parts[] = $policy !== '' && $text !== '' && !str_contains($text, $policy) ? "{$policy}: {$text}" : ($text ?: $policy);
            }
        }
        foreach ((array) ($row['issues_info'] ?? []) as $issue) {
            $summary = trim((string) ($issue['error_summary'] ?? ''));
            $message = trim((string) ($issue['error_message'] ?? ''));
            $parts[] = $summary !== '' && $message !== '' && $summary !== $message ? "{$summary}: {$message}" : ($message ?: $summary);
        }
        $parts = array_values(array_unique(array_filter($parts, fn ($p) => $p !== '')));

        return $parts ? mb_substr(implode(' · ', $parts), 0, 500) : null;
    }

    /**
     * Lo que ve el dueño de un aviso: el título, dónde, el motivo, qué hacer y el enlace para arreglarlo.
     *
     * @param array{kind: string, level: string, name: ?string, reason: ?string, target_meta_id: ?string, account_meta_id: ?string,
     *              account_name: ?string, connection_name: ?string} $a
     */
    public static function view(array $a): array
    {
        $name = $a['name'] ?: 'sin nombre';
        $account = $a['account_name'] ?: ($a['account_meta_id'] ? "act_{$a['account_meta_id']}" : 'sin nombre');
        $connection = $a['connection_name'] ?: 'sin nombre';
        $title = match ($a['kind']) {
            'ad_rejected' => "Meta rechazó el anuncio «{$name}»",
            'ad_issues' => "El anuncio «{$name}» tiene un problema en Meta",
            'adset_issues' => "El conjunto «{$name}» tiene un problema en Meta",
            'campaign_issues' => "La campaña «{$name}» tiene un problema en Meta",
            'billing' => "Hay anuncios esperando el pago en la cuenta «{$account}»",
            'account_billing' => "La cuenta publicitaria «{$account}» tiene un problema de pago",
            'account' => "La cuenta publicitaria «{$account}» tiene un problema",
            'account_lost' => "La conexión «{$connection}» ya no ve la cuenta «{$account}»",
            'token' => "Se cayó la conexión con Meta «{$connection}»",
            'bm' => "Tu BM «{$connection}» puede estar restringido",
            default => "Problema en Meta: «{$name}»",
        };

        // Lo de los anuncios, conjuntos y campañas es lo que escribió Meta; lo de las cuentas ya lo dice el sistema
        $reason = $a['reason'] && in_array($a['kind'], ['ad_rejected', 'ad_issues', 'adset_issues', 'campaign_issues'], true) ? "Meta dice: {$a['reason']}" : $a['reason'];

        return ['title' => $title, 'reason' => $reason, 'steps' => self::KINDS[$a['kind']]['steps'] ?? null, 'link' => self::link($a)];
    }

    /** Dónde se arregla: el anuncio, conjunto o campaña en el Administrador de anuncios, los pagos, la calidad de la cuenta… */
    public static function link(array $a): ?array
    {
        $act = $a['account_meta_id'] ?? null;
        $id = $a['target_meta_id'] ?? null;
        $manager = fn (string $tab, string $param) => $act && $id
            ? ['label' => 'Abrir en Meta', 'url' => "https://adsmanager.facebook.com/adsmanager/manage/{$tab}?act={$act}&selected_{$param}_ids={$id}", 'internal' => false]
            : null;

        return match ($a['kind']) {
            'ad_rejected', 'ad_issues' => $manager('ads', 'ad'),
            'adset_issues' => $manager('adsets', 'adset'),
            'campaign_issues' => $manager('campaigns', 'campaign'),
            'billing', 'account_billing' => $act ? ['label' => 'Ver los pagos en Meta', 'url' => "https://business.facebook.com/billing_hub/payment_settings/?asset_id={$act}", 'internal' => false] : null,
            'account', 'bm' => ['label' => 'Ver la calidad de la cuenta', 'url' => 'https://www.facebook.com/accountquality/', 'internal' => false],
            'account_lost' => ['label' => 'Ver los usuarios del sistema', 'url' => 'https://business.facebook.com/settings/system-users', 'internal' => false],
            'token' => ['label' => 'Ir a Conexiones', 'url' => '/admin/integraciones?seccion=meta&tab=connections', 'internal' => true],
            default => null,
        };
    }

    /**
     * Un solo mensaje para la campanita con lo nuevo de una lectura: "Meta: 2 anuncios rechazados (C0100, C0230); la cuenta
     * «Meloon 2» con un problema de pago. Se arregló: 1 anuncio rechazado."
     *
     * @param list<array{kind: string, name: ?string, account_name?: ?string, connection_name?: ?string}> $opened
     * @param list<array{kind: string, name: ?string, account_name?: ?string, connection_name?: ?string}> $closed
     */
    public static function bell(array $opened, array $closed): string
    {
        $text = '';
        if ($opened) {
            $text = 'Meta: ' . implode('; ', self::summary($opened)) . '.';
        }
        if ($closed) {
            $text .= ($text ? ' ' : 'Meta: ') . 'Se arregló: ' . implode('; ', self::summary($closed, false)) . '.';
        }

        return mb_substr($text, 0, 400);
    }

    /** Los avisos de una lectura agrupados por tipo, con hasta 3 nombres. */
    private static function summary(array $rows, bool $names = true): array
    {
        $counted = [
            'ad_rejected' => ['anuncio rechazado', 'anuncios rechazados'],
            'ad_issues' => ['anuncio con problemas', 'anuncios con problemas'],
            'adset_issues' => ['conjunto con problemas', 'conjuntos con problemas'],
            'campaign_issues' => ['campaña con problemas', 'campañas con problemas'],
        ];
        $parts = [];
        foreach (collect($rows)->groupBy('kind') as $kind => $group) {
            if (isset($counted[$kind])) {
                $n = $group->count();
                $list = $group->pluck('name')->filter()->unique()->take(3)->implode(', ');
                $parts[] = "{$n} " . $counted[$kind][$n === 1 ? 0 : 1] . ($names && $list !== '' ? " ({$list}" . ($n > 3 ? '…' : '') . ')' : '');
                continue;
            }
            foreach ($group as $r) {
                $account = ($r['account_name'] ?? null) ?: ($r['name'] ?? '');
                $connection = ($r['connection_name'] ?? null) ?: ($r['name'] ?? '');
                $parts[] = match ($kind) {
                    'billing' => "anuncios esperando el pago en «{$account}»",
                    'account_billing' => "la cuenta «{$account}» con un problema de pago",
                    'account' => "la cuenta «{$account}» con un problema",
                    'account_lost' => "la conexión ya no ve la cuenta «{$account}»",
                    'token' => "la conexión «{$connection}» caída",
                    'bm' => "tu BM «{$connection}» puede estar restringido",
                    default => (string) ($r['name'] ?? $kind),
                };
            }
        }

        return $parts;
    }
}
