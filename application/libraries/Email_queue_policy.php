<?php

/** Política única: escolhas comerciais sempre vêm da configuração administrativa. */
final class Email_queue_policy
{
    public static function selectedStatuses($raw): array
    {
        if (is_array($raw)) {
            $list = $raw;
        } else {
            $list = json_decode((string) $raw, true);
        }
        if (! is_array($list)) return [];
        return array_values(array_unique(array_filter(array_map(
            static fn ($status) => is_string($status) ? trim($status) : '',
            $list
        ), static fn ($status) => $status !== '')));
    }

    public static function automaticNotificationAllowed(array $config): bool
    {
        return (string) ($config['email_automatico'] ?? '0') === '1'
            && in_array((string) ($config['os_notification'] ?? 'nenhum'), ['cliente', 'tecnico', 'emitente', 'todos'], true);
    }

    public static function automaticRecipientAllowed(array $config, string $role): bool
    {
        if (! self::automaticNotificationAllowed($config)) return false;
        $mode = (string) ($config['os_notification'] ?? 'nenhum');
        return match ($role) {
            'cliente' => in_array($mode, ['cliente', 'todos'], true),
            'tecnico' => in_array($mode, ['tecnico', 'todos'], true),
            'emitente' => in_array($mode, ['emitente', 'todos'], true),
            default => false,
        };
    }

    public static function automaticStatusAllowed(array $config, ?string $oldStatus, string $newStatus): bool
    {
        return self::automaticNotificationAllowed($config)
            && $oldStatus !== null
            && trim($oldStatus) !== trim($newStatus)
            && in_array(trim($newStatus), self::selectedStatuses($config['os_email_statuses'] ?? $config['os_status_email_notify_list'] ?? null), true);
    }

    /**
     * Eventos independentes (faturamento real e entrega física real) configurados pelo
     * administrador. Nunca habilita notificações desativadas nem hardcoda estados.
     */
    public static function automaticEventAllowed(array $config, string $evento): bool
    {
        if (! self::automaticNotificationAllowed($config)) {
            return false;
        }
        $selecionados = self::selectedStatuses($config['os_email_statuses'] ?? $config['os_status_email_notify_list'] ?? null);
        if ($evento === 'status-portal') return true;
        if ($evento === 'status-create') return in_array('Aberto', $selecionados, true);
        if ($evento === 'faturamento') {
            return (string) ($config['os_email_notificar_faturamento'] ?? '0') === '1'
                || in_array('Faturado', $selecionados, true);
        }
        if ($evento === 'entrega') {
            return (string) ($config['os_email_notificar_entrega'] ?? '0') === '1'
                || in_array('Entregue', $selecionados, true);
        }
        return false;
    }

    public static function recipients(array $config, ?string $customer, ?string $technician, ?string $issuer): array
    {
        $mode = (string) ($config['os_notification'] ?? 'nenhum');
        $allowed = match ($mode) {
            'cliente' => [$customer],
            'tecnico' => [$technician],
            'emitente' => [$issuer],
            'todos' => [$customer, $technician, $issuer],
            default => [],
        };
        return array_values(array_unique(array_filter($allowed, static fn ($value) => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL))));
    }

    public static function portalRecipients(array $config, ?string $responsible): array
    {
        if (! in_array((string) ($config['os_notification'] ?? 'nenhum'), ['tecnico', 'todos'], true)
            || ! is_string($responsible) || ! filter_var($responsible, FILTER_VALIDATE_EMAIL)) return [];
        return [$responsible];
    }

    public static function eventKey(int $osId, string $status, string $recipient, string $eventIdentity = ''): string
    {
        return hash('sha256', 'os-status' . "\0" . $osId . "\0" . mb_strtolower(trim($status)) . "\0" . mb_strtolower(trim($recipient)) . "\0" . trim($eventIdentity));
    }

    public static function manualKey(string $nonce, string $resource, string $recipient): ?string
    {
        $nonce = trim($nonce);
        if ($nonce === '' || strlen($nonce) > 128) return null;
        return hash('sha256', 'manual' . "\0" . $resource . "\0" . mb_strtolower(trim($recipient)) . "\0" . $nonce);
    }
}
