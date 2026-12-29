<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** Centralize commercial gates and terminal, immediate delivery attempts. */
final class Email_delivery_service
{
    private object $CI;

    public function __construct()
    {
        $this->CI = &get_instance();
        require_once APPPATH . 'helpers/email_fence_helper.php';
        require_once APPPATH . 'libraries/Email_queue_policy.php';
        $this->CI->load->library('email');
    }

    private function externalDeliveryForbidden(): bool
    {
        return ! function_exists('mapos_email_external_delivery_forbidden')
            || mapos_email_external_delivery_forbidden();
    }

    public function createActionNonce(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * Issue a per-render manual action nonce bound to a resource. A double
     * submit reuses the same nonce (deduplicated by the ledger); an explicit
     * retry requires re-rendering the screen, which yields a fresh nonce.
     */
    public function issueManualNonce(string $resource): string
    {
        $nonce = bin2hex(random_bytes(24));
        $map = $this->CI->session->userdata('email_manual_nonces');
        if (! is_array($map)) $map = [];
        $now = time();
        $map = array_filter($map, static function ($entry) use ($now) {
            return is_array($entry) && (int) ($entry['expires'] ?? 0) > $now;
        });
        if (count($map) > 12) $map = array_slice($map, -12, 12, true);
        $map[$nonce] = ['resource' => $resource, 'expires' => $now + 300];
        $this->CI->session->set_userdata('email_manual_nonces', $map);
        return $nonce;
    }

    public function manualNonceValid(string $nonce, string $resource): bool
    {
        if (strlen($nonce) !== 48 || ! ctype_xdigit($nonce)) return false;
        $map = $this->CI->session->userdata('email_manual_nonces');
        if (! is_array($map) || ! isset($map[$nonce]) || ! is_array($map[$nonce])) return false;
        $entry = $map[$nonce];
        if ((int) ($entry['expires'] ?? 0) <= time()) return false;
        return hash_equals((string) ($entry['resource'] ?? ''), $resource);
    }

    public function configuration(): array
    {
        $rows = $this->CI->db->get('configuracoes')->result();
        $config = [];
        foreach ($rows as $row) {
            $config[(string) $row->config] = $row->valor;
        }
        return $config;
    }

    public function automaticRecipients(array $config, ?string $customer, ?string $technician, ?string $issuer): array
    {
        if ($this->externalDeliveryForbidden() || ! Email_queue_policy::automaticNotificationAllowed($config)) {
            return [];
        }
        return Email_queue_policy::recipients($config, $customer, $technician, $issuer);
    }

    public function portalRecipients(array $config, ?string $responsible): array
    {
        if ($this->externalDeliveryForbidden()
            || ! Email_queue_policy::automaticNotificationAllowed($config)
            || ! Email_queue_policy::automaticEventAllowed($config, 'status-portal')) {
            return [];
        }
        return Email_queue_policy::portalRecipients($config, $responsible);
    }

    public function automaticStatus(array $config, int $osId, ?string $oldStatus, string $status, int $transitionId, string $recipientRole, string $recipient, string $body, array $headers): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        if (! Email_queue_policy::automaticStatusAllowed($config, $oldStatus, $status)
            || ! Email_queue_policy::automaticRecipientAllowed($config, $recipientRole)) {
            return ['sent' => false, 'state' => 'commercially_disabled'];
        }
        if ($oldStatus === null || $osId < 1 || $transitionId < 1 || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'state' => 'invalid_event'];
        }
        $key = Email_queue_policy::eventKey($osId, $status, $recipient, 'transition:' . $transitionId);
        return $this->attempt($key, 'automatic', $osId, $status, $recipient, $body, $headers);
    }

    public function automaticEvent(array $config, int $osId, string $event, string $eventId, string $recipientRole, string $recipient, string $body, array $headers): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        if (! Email_queue_policy::automaticEventAllowed($config, $event)
            || ! Email_queue_policy::automaticRecipientAllowed($config, $recipientRole)) {
            return ['sent' => false, 'state' => 'commercially_disabled'];
        }
        if ($osId < 1 || trim($eventId) === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'state' => 'invalid_event'];
        }
        if ($event === 'faturamento' && preg_match('/^payment:(\d+):/', $eventId, $match)) {
            $os = $this->CI->db->get_where('os', ['idOs' => $osId])->row();
            $paymentId = (int) $match[1];
            $payment = $this->CI->db->get_where('lancamentos', ['idLancamentos' => $paymentId])->row();
            if (! $os || (int) ($os->lancamento ?? 0) !== $paymentId
                || ! $payment || (string) ($payment->tipo ?? '') !== 'receita' || (int) ($payment->baixado ?? 0) !== 1) {
                return ['sent' => false, 'state' => 'event_not_confirmed'];
            }
        }
        if ($event === 'entrega' && preg_match('/^delivery:(\d+):/', $eventId, $match)) {
            $delivery = $this->CI->db->get_where('os_entrega_historico', ['id' => (int) $match[1], 'os_id' => $osId])->row();
            if (! $delivery || ! in_array((string) $delivery->evento, ['entrega', 'correcao'], true)) {
                return ['sent' => false, 'state' => 'event_not_confirmed'];
            }
        }
        $key = Email_queue_policy::eventKey($osId, $event, $recipient, $eventId);
        return $this->attempt($key, 'automatic', $osId, $event, $recipient, $body, $headers);
    }

    public function automaticRegistration(array $config, string $event, int $customerId, string $recipientRole, string $recipient, string $body, array $headers, string $eventIdentity): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        if (! Email_queue_policy::automaticNotificationAllowed($config)
            || ! Email_queue_policy::automaticRecipientAllowed($config, $recipientRole)) {
            return ['sent' => false, 'state' => 'commercially_disabled'];
        }
        if ($customerId < 1 || trim($eventIdentity) === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'state' => 'invalid_event'];
        }
        $key = Email_queue_policy::eventKey($customerId, $event, $recipient, $eventIdentity);
        return $this->attempt($key, 'automatic', 0, $event, $recipient, $body, $headers);
    }

    public function passwordRecovery(string $freshToken, string $recipient, string $body, array $headers): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        if ((string) ($this->configuration()['email_automatico'] ?? '0') !== '1') return ['sent' => false, 'state' => 'commercially_disabled'];
        if ($freshToken === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'state' => 'invalid_action'];
        }
        $key = hash('sha256', 'password-recovery' . "\0" . hash('sha256', $freshToken) . "\0" . mb_strtolower(trim($recipient)));
        return $this->attempt($key, 'automatic', 0, 'password-recovery', $recipient, $body, $headers);
    }

    /**
     * Bind a caller-supplied idempotency key to an authenticated actor/resource
     * in this HTTP session. A retry with the same key reuses it; a different
     * identity cannot replay it. The transport ledger remains the cross-process
     * duplicate barrier, so a process crash after claim stays terminal.
     */
    public function bindManualNonceToIdentity(string $nonce, string $identity): bool
    {
        if (strlen($nonce) < 32 || strlen($nonce) > 128 || ! ctype_xdigit($nonce) || $identity === '') return false;
        $map = $this->CI->session->userdata('email_manual_nonces');
        if (! is_array($map)) $map = [];
        $now = time();
        $map = array_filter($map, static function ($entry) use ($now) {
            return is_array($entry) && (int) ($entry['expires'] ?? 0) > $now;
        });
        if (isset($map[$nonce])) {
            $entry = $map[$nonce];
            if (! hash_equals((string) ($entry['resource'] ?? ''), $identity)) return false;
        } else {
            if (count($map) >= 12) $map = array_slice($map, -11, 11, true);
            $map[$nonce] = ['resource'=>$identity, 'expires'=>$now + 300];
        }
        $this->CI->session->set_userdata('email_manual_nonces', $map);
        return true;
    }

    public function manual(string $nonce, string $resource, string $recipient, string $body, array $headers): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        $key = Email_queue_policy::manualKey($nonce, $resource, $recipient);
        if ($key === null || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'state' => 'invalid_action'];
        }
        return $this->attempt($key, 'manual', 0, 'manual:' . substr(hash('sha256', $resource), 0, 32), $recipient, $body, $headers);
    }

    public function send_status_notice_once(array $message): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        return $this->CI->email->send_status_notice_once($message);
    }

    /**
     * Mensagem operacional para um estado terminal de envio imediato.
     *
     * O caso `indeterminate` (falha depois de o terminador SMTP ter sido
     * escrito: a aceitacao pelo par nao pode ser descartada) nunca pode ser
     * apresentado como "nao enviado" sem avisar do risco de duplicacao em uma
     * nova tentativa manual explicita.
     *
     * @return array{level:string,message:string}
     */
    public static function operatorOutcome(string $state): array
    {
        return match ($state) {
            'accepted' => ['level' => 'success', 'message' => 'E-mail aceito pelo transporte; isso não confirma entrega na caixa postal.'],
            'indeterminate' => ['level' => 'error', 'message' => 'Resultado indeterminado: o servidor SMTP pode ter aceitado a mensagem antes da falha. Nenhum reenvio automático será feito. Confira a caixa de entrada antes de tentar novamente — uma nova tentativa explícita pode duplicar o e-mail.'],
            'duplicate_or_invalid' => ['level' => 'error', 'message' => 'Esta ação de envio já foi processada ou é inválida; nenhuma nova mensagem foi enviada.'],
            'rejected_permanent' => ['level' => 'error', 'message' => 'O servidor SMTP recusou o e-mail definitivamente; nenhum reenvio automático será feito.'],
            'rejected_temporary' => ['level' => 'error', 'message' => 'O servidor SMTP recusou o e-mail temporariamente; nenhum reenvio automático será feito.'],
            'transport_forbidden' => ['level' => 'error', 'message' => 'O envio externo de e-mail está bloqueado neste ambiente.'],
            'commercially_disabled' => ['level' => 'error', 'message' => 'Notificação de e-mail desativada pela configuração comercial.'],
            'event_not_confirmed' => ['level' => 'error', 'message' => 'Evento comercial não confirmado; nenhuma notificação foi enviada.'],
            default => ['level' => 'error', 'message' => 'O e-mail não foi aceito pelo transporte; nenhum reenvio automático será feito.'],
        };
    }

    /**
     * Consolida varios destinatarios de uma acao em uma unica mensagem.
     * Prioridade: indeterminado (risco de duplicacao) > recusa > duplicado > aceito.
     *
     * @param array<int,array<string,mixed>> $results
     * @return array{level:string,message:string}
     */
    public static function aggregateOutcome(array $results): array
    {
        $states = [];
        foreach ($results as $result) {
            if (is_array($result) && isset($result['state'])) {
                $states[] = (string) $result['state'];
            }
        }
        if ($states === []) {
            return self::operatorOutcome('');
        }
        foreach (['indeterminate', 'rejected_permanent', 'rejected_temporary', 'transport_forbidden', 'commercially_disabled', 'event_not_confirmed', 'duplicate_or_invalid'] as $priority) {
            if (in_array($priority, $states, true)) {
                return self::operatorOutcome($priority);
            }
        }
        if (in_array('accepted', $states, true)) {
            return self::operatorOutcome('accepted');
        }
        return self::operatorOutcome($states[0]);
    }

    public function latestStatusTransitionIdentity(int $osId, string $newStatus): string
    {
        return $this->CI->email->latestStatusTransitionIdentity($osId, $newStatus);
    }

    private function attempt(string $key, string $origin, int $osId, string $event, string $recipient, string $body, array $headers): array
    {
        if ($this->externalDeliveryForbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        if (! method_exists($this->CI->email, 'send_immediate_once')) {
            return ['sent' => false, 'state' => 'service_unavailable'];
        }
        return $this->CI->email->send_immediate_once([
            'idempotency_key' => $key,
            'origin' => $origin,
            'os_id' => $osId,
            'status' => $event,
            'to' => $recipient,
            'body' => $body,
            'headers' => $headers,
            'message_id' => '<mapos-' . substr($key, 0, 40) . '@' . $origin . '.invalid>',
        ]);
    }
}
