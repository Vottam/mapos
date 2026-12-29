<?php

declare(strict_types=1);

if (!defined('BASEPATH')) define('BASEPATH', 'isolated');
if (!defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2) . '/application/');

function mapos_email_external_delivery_forbidden(): bool { return (bool) ($GLOBALS['FORBIDDEN'] ?? true); }
function &get_instance(): object { return $GLOBALS['CI_INSTANCE']; }
function log_message(string $level, string $message): void { $GLOBALS['LOG'][] = [$level, $message]; }

final class FakeQuery { public function result(): array { return []; } public function row(): ?object { return null; } }
final class FakeDb {
    public int $inserts = 0;
    public array $queries = [];
    private array $claimed = [];
    private int $affected = 0;
    public function table_exists(string $table): bool { return $table === 'email_status_notice_ledger'; }
    public function query(string $sql, array $binds = []): FakeQuery {
        $this->queries[] = $sql;
        if (str_starts_with($sql, 'INSERT IGNORE INTO email_status_notice_ledger')) {
            $key = (string) ($binds[0] ?? '');
            $this->affected = isset($this->claimed[$key]) ? 0 : 1;
            if ($this->affected === 1) $this->claimed[$key] = true;
        } elseif (str_starts_with($sql, 'UPDATE email_status_notice_ledger')) {
            $this->affected = 1;
        }
        return new FakeQuery();
    }
    public function affected_rows(): int { return $this->affected; }
    public function where(string $key, mixed $value): self { return $this; }
    public function update(string $table, array $data): bool { return true; }
    public function get_where(string $table, array $where): FakeQuery { return new FakeQuery(); }
    public function get(string $table): FakeQuery { return new FakeQuery(); }
}
final class FakeLoader { public function library(string $name): void {} public function database(string $name): void {} }
class CI_Email {
    public static int $parentSendCalls = 0;
    protected float $smtp_timeout = 5;
    protected bool $smtp_keepalive = false;
    protected array $_headers = [];
    protected array $_recipients = [];
    protected array $_cc_array = [];
    protected array $_bcc_array = [];
    protected string $_body = '';
    protected string $protocol = 'smtp';
    protected string $lastDeliveryOutcome = 'unknown';
    public function __construct($config = []) {}
    public function send($auto_clear = true): bool { self::$parentSendCalls++; return true; }
    public function to(string|array $to): self { $this->_recipients = (array) $to; return $this; }
    public function message(string $body): self { $this->_body = $body; return $this; }
    public function clear(bool $clear_attachments = false): void { $this->_headers = []; $this->_recipients = []; $this->_body = ''; }
}

require_once APPPATH . 'libraries/Email_queue_policy.php';
require_once APPPATH . 'libraries/MY_Email.php';
require_once APPPATH . 'libraries/Email_delivery_service.php';

function setup(FakeDb $db, bool $forbidden): MY_Email {
    CI_Email::$parentSendCalls = 0;
    $GLOBALS['CI_INSTANCE'] = (object)['db' => $db, 'load' => new FakeLoader()];
    $GLOBALS['LOG'] = [];
    $GLOBALS['FORBIDDEN'] = $forbidden;
    $mail = new MY_Email();
    $GLOBALS['CI_INSTANCE']->email = $mail;
    return $mail;
}

// Public compatibility methods cannot insert a durable row or call transport.
$db = new FakeDb();
$mail = setup($db, false);
$mail->to('synthetic@example.invalid')->message('synthetic');
if ($mail->send(false) !== false || $mail->send(true) !== false || CI_Email::$parentSendCalls !== 0 || $db->inserts !== 0) {
    fwrite(STDERR, "FAIL public send bypass\n"); exit(1);
}
$mail->send_queue();
$mail->retry_queue();
if (CI_Email::$parentSendCalls !== 0 || count($db->queries) !== 0) {
    fwrite(STDERR, "FAIL legacy worker/retry\n"); exit(1);
}

// The central service applies the commercial gate and the transition identity.
$db = new FakeDb();
$mail = setup($db, false);
$service = new Email_delivery_service();
$config = ['email_automatico' => '1', 'os_notification' => 'cliente', 'os_email_statuses' => '["Aberto"]'];
$args = [$config, 9, 'Orçamento', 'Aberto', 17, 'cliente', 'synthetic@example.invalid', 'synthetic body', ['From' => 'noreply@example.invalid', 'Subject' => 'Synthetic']];
$automatic = $service->automaticStatus(...$args);
$automaticDuplicate = $service->automaticStatus(...$args);
if (($automatic['state'] ?? '') !== 'accepted' || ($automaticDuplicate['state'] ?? '') !== 'duplicate_or_invalid'
    || CI_Email::$parentSendCalls !== 1 || count($db->queries) !== 3) {
    fwrite(STDERR, "FAIL central automatic terminal ledger\n"); exit(1);
}
$blocked = $service->automaticStatus(['email_automatico' => '0', 'os_notification' => 'cliente', 'os_email_statuses' => '["Aberto"]'], 9, 'X', 'Aberto', 18, 'cliente', 'synthetic@example.invalid', 'body', ['From' => 'noreply@example.invalid']);
if (($blocked['state'] ?? '') !== 'commercially_disabled' || CI_Email::$parentSendCalls !== 1) {
    fwrite(STDERR, "FAIL commercial disable gate\n"); exit(1);
}

// Fence is fail-closed; there is no queue fallback.
$db = new FakeDb();
$mail = setup($db, true);
$mail->to('synthetic@example.invalid')->message('synthetic');
$forbidden = $mail->send_immediate_once([
    'idempotency_key' => hash('sha256', 'event'), 'origin' => 'automatic', 'os_id' => 7, 'status' => 'Aberto',
    'to' => 'synthetic@example.invalid', 'body' => 'synthetic', 'headers' => ['From' => 'noreply@example.invalid'],
    'message_id' => '<mapos-synthetic@example.invalid>',
]);
if (($forbidden['state'] ?? '') !== 'transport_forbidden' || CI_Email::$parentSendCalls !== 0 || $db->inserts !== 0 || $db->queries !== []) {
    fwrite(STDERR, "FAIL staging fail-closed\n"); exit(1);
}

// A new transition permits a later recurrence; manual retries need a new nonce.
if (Email_queue_policy::eventKey(10, 'A', 'x@example.invalid', 'transition:1') === Email_queue_policy::eventKey(10, 'A', 'x@example.invalid', 'transition:3')) {
    fwrite(STDERR, "FAIL distinct transition identities\n"); exit(1);
}
if (Email_queue_policy::manualKey('nonce-1', 'os:10', 'x@example.invalid') === Email_queue_policy::manualKey('nonce-2', 'os:10', 'x@example.invalid')) {
    fwrite(STDERR, "FAIL intentional manual retry nonce\n"); exit(1);
}
echo "PASS assertions=10 SMTP_fixture_calls=1 queue_inserts=0 ledger_claims=1\n";
