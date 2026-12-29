<?php

defined('BASEPATH') or exit('No direct script access allowed');
/**
 * CodeIgniter Email Queue
 *
 * A CodeIgniter library to queue e-mails.
 *
 * @category    Libraries
 *
 * @author      Thaynã Bruno Moretti
 *
 * @link    http://www.meau.com.br/
 *
 * @license http://www.opensource.org/licenses/mit-license.html
 *
 * Updated by @RamonSilva for Map-OS
 */
class MY_Email extends CI_Email
{
    // DB table
    private $table_email_queue = 'email_queue';
    private $CI;

    // Main controller
    private $main_controller = 'email/process';

    // PHP Nohup command line
    private $phpcli = 'nohup php';

    private $expiration = null;

    // Status (pending, sending, sent, failed)
    private $status;
    private $smtpPhase = 'before_data';
    private $smtpReplyCode = null;
    protected string $lastDeliveryOutcome = 'unknown';
    protected string $lastImmediateFailure = '';
    protected ?string $lastSmtpCode = null;
    private bool $deliveryDecided = false;

    /**
     * Constructor
     */
    public function __construct($config = [])
    {
        parent::__construct($config);

        log_message('debug', 'Email Queue Class Initialized');

        $this->expiration = 60 * 5;
        $this->CI = &get_instance();

        $this->load_email_fence_helper();
        $this->CI->load->database('default');
    }

    public function set_status($status)
    {
        $this->status = $status;

        return $this;
    }

    /**
     * Get
     *
     * Get queue emails.
     *
     * @return mixed
     */
    public function get($limit = null, $offset = null)
    {
        if ($this->status != false) {
            $this->CI->db->where('status', $this->status);
        }

        $query = $this->CI->db->get("{$this->table_email_queue}", $limit, $offset);

        return $query->result();
    }

    public function send_immediate_once(array $message): array
    {
        $key = (string) ($message['idempotency_key'] ?? '');
        $origin = (string) ($message['origin'] ?? '');
        $recipient = trim((string) ($message['to'] ?? ''));
        if ($this->external_delivery_forbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        if ($this->protocol !== 'smtp') return ['sent' => false, 'state' => 'unsupported_transport'];
        if ($key === '' || strlen($key) !== 64 || ! ctype_xdigit($key)
            || ! in_array($origin, ['automatic', 'manual'], true)
            || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || trim((string) ($message['message_id'] ?? '')) === ''
            || ! $this->claimImmediateNotice($key, $message, $origin, $recipient)) {
            return ['sent' => false, 'state' => 'duplicate_or_invalid'];
        }
        $this->smtp_timeout = 5;
        $this->smtp_keepalive = false;
        $this->smtpPhase = 'before_data';
        $this->smtpReplyCode = null;
        $this->lastDeliveryOutcome = 'unknown';
        $this->lastSmtpCode = null;
        $this->deliveryDecided = false;
        try {
            $headers = (array) ($message['headers'] ?? []);
            foreach (['From', 'Subject'] as $requiredHeader) {
                if (! isset($headers[$requiredHeader]) || trim((string) $headers[$requiredHeader]) === '') {
                    $this->finishImmediateNotice($key, 'rejected_permanent', 'invalid_message');
                    return ['sent' => false, 'state' => 'rejected_permanent', 'classification' => 'invalid_message'];
                }
            }
            // RFC 5322 exige Date e To no cabecalho. O caminho imediato substitui
            // $this->_headers por um array proprio, perdendo o Date que o
            // CI_Email::clear() define e sem preencher o To (so ha RCPT no
            // envelope). Sem eles o rspamd penaliza MISSING_DATE/MISSING_TO e
            // receptores estritos podem recusar a mensagem.
            if (! isset($headers['Date']) || trim((string) $headers['Date']) === '') {
                $headers['Date'] = date('r'); // RFC 2822, igual ao CI_Email::_set_date()
            }
            if (! isset($headers['To']) || trim((string) $headers['To']) === '') {
                $headers['To'] = $recipient;
            }
            $this->_headers = $headers;
            $this->_headers['Message-ID'] = (string) $message['message_id'];
            $this->_recipients = [$recipient];
            $this->_cc_array = [];
            $this->_bcc_array = [];
            $this->_body = (string) ($message['body'] ?? '');
            $accepted = parent::send(false);
            $state = $accepted ? 'accepted' : ($this->lastDeliveryOutcome === 'permanent_pre_acceptance' ? 'rejected_permanent' : ($this->lastDeliveryOutcome === 'temporary_pre_acceptance' ? 'rejected_temporary' : 'indeterminate'));
            $classification = $this->deliveryClassification($state);
            $this->finishImmediateNotice($key, $state, $classification);
            return ['sent' => $accepted, 'state' => $state, 'classification' => $classification, 'smtp_code' => $this->lastSmtpCode];
        } catch (Throwable $e) {
            $this->lastImmediateFailure = get_class($e) . ': ' . $e->getMessage();
            $this->finishImmediateNotice($key, 'indeterminate', 'post_acceptance_indeterminate');
            log_message('error', 'E-mail MapOS terminal indeterminate; detail_hash=' . hash('sha256', $e->getMessage()));
            return ['sent' => false, 'state' => 'indeterminate', 'classification' => 'post_acceptance_indeterminate'];
        } finally {
            $this->clear(true);
        }
    }

    private function claimImmediateNotice(string $key, array $message, string $origin, string $recipient): bool
    {
        if (! $this->CI->db->table_exists('email_status_notice_ledger')) return false;
        $this->CI->db->query(
            'INSERT IGNORE INTO email_status_notice_ledger (idempotency_key,message_id,os_id,status,recipient_hash,origin,state,created_at) VALUES (?,?,?,?,?,?,?,?)',
            [$key, (string) $message['message_id'], max(0, (int) ($message['os_id'] ?? 0)), substr((string) ($message['status'] ?? 'manual'), 0, 100), hash('sha256', strtolower($recipient)), $origin, 'claimed', date('Y-m-d H:i:s')]
        );
        return $this->CI->db->affected_rows() === 1;
    }

    private function finishImmediateNotice(string $key, string $state, string $classification = ''): void
    {
        if ($classification === '') {
            $classification = $this->deliveryClassification($state);
        }
        try {
            $this->CI->db->query(
                'UPDATE email_status_notice_ledger SET state=?, classification=?, smtp_code=?, finished_at=? WHERE idempotency_key=? AND state=\'claimed\'',
                [$state, $classification, $this->lastSmtpCode, date('Y-m-d H:i:s'), $key]
            );
        } catch (Throwable $e) {
            // O estado terminal ja foi decidido no transporte; uma falha de
            // gravacao nao pode virar erro fatal na requisicao do operador.
            log_message('error', 'E-mail MapOS ledger write failed; state=' . $state . ' detail_hash=' . hash('sha256', $e->getMessage()));
        }
    }

    /**
     * Terminal delivery class, independent of the commercial/policy state.
     *
     * accepted                     = transport accepted the message (class D)
     * server_rejected              = server answered 4xx/5xx explicitly (class C)
     * pre_acceptance_failure       = failure provably before acceptance (class A)
     * post_acceptance_indeterminate= acceptance cannot be ruled out (class B)
     * invalid_message              = refused locally before any transport
     */
    private function deliveryClassification(string $state): string
    {
        if ($state === 'accepted') {
            return 'accepted';
        }
        if ($state === 'indeterminate') {
            return 'post_acceptance_indeterminate';
        }
        if ($this->lastSmtpCode !== null && preg_match('/^[245]\d\d$/', (string) $this->lastSmtpCode)) {
            return 'server_rejected';
        }
        return 'pre_acceptance_failure';
    }

    public function latestStatusTransitionIdentity(int $osId, string $newStatus): string
    {
        if ($osId < 1 || ! $this->CI->db->table_exists('os_historico')) return '';
        $row = $this->CI->db->select('idHistorico')->from('os_historico')
            ->where('os_id', $osId)->where('status_novo', $newStatus)
            ->order_by('idHistorico', 'desc')->limit(1)->get()->row();
        return $row ? 'transition:' . (int) $row->idHistorico : '';
    }

    public function send_status_notice_once(array $message): array
    {
        if ($this->external_delivery_forbidden()) return ['sent' => false, 'state' => 'transport_forbidden'];
        $key = (string) ($message['idempotency_key'] ?? '');
        $osId = (int) ($message['os_id'] ?? 0);
        $recipient = trim((string) ($message['to'] ?? ''));
        $messageId = trim((string) ($message['message_id'] ?? ''));
        if ($key === '' || strlen($key) !== 64 || ! ctype_xdigit($key)
            || $osId < 1 || $messageId === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || empty($message['status'])) {
            return ['sent' => false, 'state' => 'invalid_event'];
        }
        $os = $this->CI->db->get_where('os', ['idOs' => $osId])->row();
        if (! $os || trim((string) $os->status) !== trim((string) $message['status'])) {
            return ['sent' => false, 'state' => 'superseded'];
        }
        $transition = $this->latestStatusTransitionIdentity($osId, (string) $message['status']);
        if ($transition === '' || ! class_exists('Email_queue_policy')
            || ! hash_equals(Email_queue_policy::eventKey($osId, (string) $message['status'], $recipient, $transition), $key)) {
            return ['sent' => false, 'state' => 'invalid_event_identity'];
        }
        $message['origin'] = 'automatic';
        return $this->send_immediate_once($message);
    }

    protected function _send_with_smtp()
    {
        $this->smtpPhase = 'before_data';
        $this->smtpReplyCode = null;
        $this->lastDeliveryOutcome = 'unknown';
        $this->lastSmtpCode = null;
        $result = parent::_send_with_smtp();
        if ($result) {
            $this->lastDeliveryOutcome = 'accepted';
            $this->lastSmtpCode = '250';
            $this->deliveryDecided = true;
            return true;
        }
        if ($this->smtpPhase === 'await_acceptance' && $this->lastDeliveryOutcome === 'unknown') {
            $this->lastDeliveryOutcome = 'indeterminate';
            $this->deliveryDecided = true;
        }
        if ($this->deliveryDecided) {
            // Decisao terminal ja tomada apos o terminador (ou na escrita dele).
            // Respostas tardias lidas em QUIT/RSET nao podem reclassificar.
            return false;
        }
        if ($this->smtpReplyCode !== null && (int) $this->smtpReplyCode[0] === 4) {
            $this->lastDeliveryOutcome = 'temporary_pre_acceptance';
        } elseif ($this->smtpReplyCode !== null && (int) $this->smtpReplyCode[0] === 5) {
            $this->lastDeliveryOutcome = 'permanent_pre_acceptance';
        } elseif (in_array($this->smtpPhase, ['before_data', 'body'], true) && $this->smtpReplyCode === null) {
            $this->lastDeliveryOutcome = 'temporary_pre_acceptance';
        } else {
            $this->lastDeliveryOutcome = 'indeterminate';
        }
        $this->lastSmtpCode = $this->smtpReplyCode;
        return false;
    }

    protected function _send_command($cmd, $data = '')
    {
        $start = count($this->_debug_msg);
        $result = parent::_send_command($cmd, $data);
        if ($cmd === 'data' && $result) $this->smtpPhase = 'body';
        if (! $result && ! $this->deliveryDecided && $this->smtpPhase !== 'await_acceptance') {
            $replyText = strip_tags(implode("\n", array_slice($this->_debug_msg, $start)));
            if (preg_match('/(?:^|\s)([245]\d\d)(?:\s|$)/m', $replyText, $match)) {
                $this->smtpReplyCode = $match[1];
                $this->lastSmtpCode = $match[1];
                $this->lastDeliveryOutcome = (int) $match[1][0] === 4 ? 'temporary_pre_acceptance' : 'permanent_pre_acceptance';
            }
        }
        return $result;
    }

    protected function _get_smtp_data()
    {
        $reply = parent::_get_smtp_data();
        if ($this->smtpPhase === 'await_acceptance') {
            $this->smtpPhase = 'classified';
            $this->deliveryDecided = true;
            if (preg_match('/^([245]\d\d)/', trim($reply), $match)) {
                $this->smtpReplyCode = $match[1];
                $this->lastSmtpCode = $match[1];
                $this->lastDeliveryOutcome = (int) $match[1][0] === 2 ? 'accepted' : ((int) $match[1][0] === 4 ? 'temporary_pre_acceptance' : 'permanent_pre_acceptance');
            } else {
                $this->lastDeliveryOutcome = 'indeterminate';
            }
        }
        return $reply;
    }

    protected function _send_data($data)
    {
        $phase = $this->smtpPhase;
        if ($phase === 'body' && trim((string) $data) === '.') {
            // A partir do instante em que o terminador comeca a ser escrito a
            // aceitacao pelo par nao pode mais ser descartada: falha de escrita
            // aqui e resultado indeterminado, nunca "temporario antes do DATA".
            $this->smtpPhase = 'await_acceptance';
            $result = parent::_send_data($data);
            if (! $result) {
                $this->lastDeliveryOutcome = 'indeterminate';
                $this->deliveryDecided = true;
            }
            return $result;
        }
        $result = parent::_send_data($data);
        if (! $result && ! $this->deliveryDecided && $phase !== 'await_acceptance') {
            $this->smtpReplyCode = '421';
            $this->lastSmtpCode = '421';
            $this->lastDeliveryOutcome = 'temporary_pre_acceptance';
        }
        return $result;
    }

    public function send($skip_job = false): bool
    {
        // Transport is private to send_immediate_once(), which validates policy,
        // acquires the terminal ledger claim and records the final outcome.
        // Neither the legacy queue branch nor send(true) may bypass that path.
        log_message('error', 'MapOS email direct send blocked; use Email_delivery_service.');
        return false;
    }

    /**
     * Start process
     *
     * Start php process to send emails
     *
     * @return mixed
     */
    public function start_process()
    {
        return false;
    }

    private function load_email_fence_helper(): void
    {
        $helper = APPPATH . 'helpers/email_fence_helper.php';
        if (is_file($helper)) {
            require_once $helper;
        }
    }

    private function external_delivery_forbidden(): bool
    {
        $this->load_email_fence_helper();

        // Missing policy code is a hard deny: delivery must never fail open.
        return ! function_exists('mapos_email_external_delivery_forbidden')
            || mapos_email_external_delivery_forbidden();
    }

    /**
     * Legacy backlog fence
     *
     * Le a cerca canonica de identidade da fila. A fila ficou parada entre
     * 2026-06-02 e 2026-09-29 porque o cron do host chamava um container
     * removido (mapos_php-fpm), falhando em silencio. Durante a janela
     * congelaram 102 mensagens 'pending' (id 323-424) cujo conteudo divergiria
     * do estado atual do banco e que NUNCA devem ser enviadas automaticamente.
     *
     * A cerca e por identidade (id AUTO_INCREMENT monotonico), nao por data:
     * o campo 'date' e sobrescrito em toda transicao de status e nao serve
     * como criterio de elegibilidade.
     *
     * @return int|null id exclusivo da cerca, ou null em fail-closed
     */
    private function queue_fence()
    {
        $candidates = [
            FCPATH.'application/config/email_queue_fence.json',
            APPPATH.'cache/email_queue_fence.json',
        ];

        $fence = null;
        $used = null;

        foreach ($candidates as $file) {
            if (is_readable($file)) {
                $decoded = json_decode((string) file_get_contents($file), true);

                if (is_array($decoded) && isset($decoded['resume_after_id'])) {
                    $fence = $decoded;
                    $used = $file;
                    break;
                }
            }
        }

        if ($fence === null) {
            log_message('error', 'Email queue ABORTADA (fail-closed): email_queue_fence.json ausente ou invalido em '.implode(' | ', $candidates).'. Nenhuma mensagem foi enviada.');

            return null;
        }

        $idExclusive = (int) $fence['resume_after_id'];

        if ($idExclusive < 0) {
            log_message('error', 'Email queue ABORTADA (fail-closed): resume_after_id invalido em '.$used.'.');

            return null;
        }

        // Guarda 1: o bloco legado precisa continuar integro e congelado.
        if (isset($fence['legacy_pending_count'])) {
            $this->CI->db->where('status', 'pending');
            $this->CI->db->where('id <=', $idExclusive);
            $frozen = (int) $this->CI->db->count_all_results($this->table_email_queue);

            if ($frozen !== (int) $fence['legacy_pending_count']) {
                log_message('error', 'Email queue ABORTADA (fail-closed): bloco legado divergente em '.$used.'. Esperado '.$fence['legacy_pending_count'].' pending com id <= '.$idExclusive.', encontrado '.$frozen.'.');

                return null;
            }
        }

        // Guarda 2: o AUTO_INCREMENT precisa estar acima da cerca (monotonicidade).
        $meta = $this->CI->db->select('AUTO_INCREMENT')
            ->from('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $this->CI->db->database)
            ->where('TABLE_NAME', $this->table_email_queue)
            ->limit(1)
            ->get()
            ->row();

        if ($meta === null || (int) $meta->AUTO_INCREMENT <= $idExclusive) {
            log_message('error', 'Email queue ABORTADA (fail-closed): AUTO_INCREMENT de email_queue nao esta acima de '.$idExclusive.' (fence '.$used.').');

            return null;
        }

        return $idExclusive;
    }

    /**
     * Send queue
     *
     * Send queue emails. Apenas mensagens com id acima da cerca de backlog
     * legado sao selecionadas; o bloco congelado nao e tocado.
     *
     * @return void
     */
    /**
     * Send only individually claimed rows in the enabled generation. Legacy
     * records and all automatic status notices are excluded by source/epoch.
     */
    public function send_queue(): void
    {
        return;
    }

    /**
     * Retry failed emails
     *
     * Resend failed or expired emails
     *
     * @return void
     */
    public function activateNewGeneration(string $actor): ?int
    {
        log_message('error', 'MapOS legacy email queue generation activation is disabled.');
        return null;
    }

    public function enqueueTransactional(array $message): bool
    {
        log_message('error', 'MapOS email_queue insertion rejected; immediate delivery only.');
        return false;
    }

    public function retry_queue(): void
    {
        return;
    }
}
