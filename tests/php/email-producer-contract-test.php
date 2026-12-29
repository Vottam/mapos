<?php

declare(strict_types=1);

if (!defined('BASEPATH')) define('BASEPATH', 'isolated');
if (!defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2) . '/application/');

function mapos_email_external_delivery_forbidden(): bool { return (bool) ($GLOBALS['FORBIDDEN'] ?? true); }
function &get_instance(): object { return $GLOBALS['CI_INSTANCE']; }
function log_message(string $level, string $message): void { $GLOBALS['LOG'][] = [$level, $message]; }

final class FakeQuery {
    public function __construct(private array $rows = []) {}
    public function result(): array { return array_map(static fn($row) => (object) $row, $this->rows); }
    public function row(): ?object { return $this->rows === [] ? null : (object) $this->rows[0]; }
}
final class FakeDb {
    public array $inserts = [];
    private array $claims = [];
    private int $affected = 0;
    public function table_exists(string $table): bool { return in_array($table, ['email_status_notice_ledger', 'os_historico'], true); }
    public function query(string $sql, array $binds = []): FakeQuery {
        if (str_starts_with($sql, 'INSERT IGNORE INTO email_status_notice_ledger')) {
            $key = (string) ($binds[0] ?? '');
            $this->affected = isset($this->claims[$key]) ? 0 : 1;
            if ($this->affected === 1) { $this->claims[$key] = true; $this->inserts[] = $key; }
        } elseif (str_starts_with($sql, 'UPDATE email_status_notice_ledger')) {
            $key = (string) ($binds[2] ?? '');
            $this->affected = isset($this->claims[$key]) ? 1 : 0;
        }
        return new FakeQuery();
    }
    public function affected_rows(): int { return $this->affected; }
    public function where(string $key, mixed $value): self { return $this; }
    public function update(string $table, array $data): bool { return true; }
    public function get_where(string $table, array $where): FakeQuery {
        if ($table === 'os_entrega_historico') return new FakeQuery([['id'=>12,'os_id'=>5,'evento'=>'entrega']]);
        if ($table === 'lancamentos') return new FakeQuery([['idLancamentos'=>8,'tipo'=>'receita','baixado'=>1]]);
        if ($table === 'os') return new FakeQuery([['idOs'=>5,'status'=>'Aberto','lancamento'=>8,'situacao_entrega'=>'entregue']]);
        return new FakeQuery();
    }
    public function select(string $fields): self { return $this; }
    public function from(string $table): self { return $this; }
    public function order_by(string $column, string $direction = 'asc'): self { return $this; }
    public function limit(int $limit): self { return $this; }
    public function get(string $table = ''): FakeQuery {
        return $table === 'configuracoes'
            ? new FakeQuery([['config'=>'email_automatico','valor'=>'1']])
            : new FakeQuery([['idHistorico'=>42]]);
    }
}
final class FakeLoader {
    public object $session;
    public function __construct() { $this->session = new class { public array $data=[]; public function userdata($k){return $this->data[$k]??null;} public function set_userdata($k,$v){$this->data[$k]=$v;} }; }
    public function library(string $name): void {
        if ($name === 'email') $GLOBALS['CI_INSTANCE']->email ??= new CI_Email();
    }
    public function database(string $name): void {}
}
class CI_Email {
    public static int $acceptedAttempts = 0;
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
    public function send($auto_clear = true): bool { self::$acceptedAttempts++; return true; }
    public function to(string|array $to): self { $this->_recipients=(array)$to; return $this; }
    public function message(string $body): self { $this->_body=$body; return $this; }
    public function clear(bool $clear_attachments = false): void { $this->_headers=[]; $this->_recipients=[]; $this->_body=''; }
}

require_once APPPATH . 'libraries/Email_queue_policy.php';
require_once APPPATH . 'libraries/MY_Email.php';
require_once APPPATH . 'libraries/Email_delivery_service.php';

$db = new FakeDb();
$GLOBALS['CI_INSTANCE'] = (object)['db'=>$db,'load'=>new FakeLoader()];
$GLOBALS['CI_INSTANCE']->session = $GLOBALS['CI_INSTANCE']->load->session;
$GLOBALS['FORBIDDEN'] = false;
$GLOBALS['LOG'] = [];
$mail = new MY_Email();
$GLOBALS['CI_INSTANCE']->email = $mail;
$service = new Email_delivery_service();
$token = 'same-reset-token-for-this-synthetic-test';
$headers = ['From'=>'noreply@example.invalid','Subject'=>'Synthetic recovery'];
$first = $service->passwordRecovery($token,'synthetic@example.invalid','synthetic body',$headers);
$second = $service->passwordRecovery($token,'synthetic@example.invalid','synthetic body',$headers);
if (($first['state'] ?? '') !== 'accepted' || ($second['state'] ?? '') !== 'duplicate_or_invalid' || CI_Email::$acceptedAttempts !== 1 || count($db->inserts) !== 1) {
    fwrite(STDERR,"FAIL password recovery stable idempotency\n"); exit(1);
}

$statusMessage = [
    'idempotency_key'=>Email_queue_policy::eventKey(5,'Aberto','synthetic@example.invalid','transition:42'),
    'os_id'=>5,'status'=>'Aberto','to'=>'synthetic@example.invalid','body'=>'synthetic status','message_id'=>'<synthetic-status@example.invalid>',
    'headers'=>['From'=>'noreply@example.invalid','Subject'=>'Synthetic status'],
];
$wrong = $mail->send_status_notice_once($statusMessage);
$statusMessage['idempotency_key'] = Email_queue_policy::eventKey(5,'Aberto','synthetic@example.invalid','transition:41');
$invalidIdentity = $mail->send_status_notice_once($statusMessage);
if (($wrong['state'] ?? '') !== 'accepted' || ($invalidIdentity['state'] ?? '') !== 'invalid_event_identity' || CI_Email::$acceptedAttempts !== 2) {
    fwrite(STDERR,"FAIL status transition identity\n"); exit(1);
}

$superseded = $statusMessage;
$superseded['status'] = 'Finalizado';
$supersededResult = $mail->send_status_notice_once($superseded);
if (($supersededResult['state'] ?? '') !== 'superseded') {
    fwrite(STDERR,"FAIL superseded status\n"); exit(1);
}

$identityBound = $service->bindManualNonceToIdentity('c1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718', 'api:5:2');
$identitySame = $service->bindManualNonceToIdentity('c1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718', 'api:5:2');
$identityMismatch = $service->bindManualNonceToIdentity('c1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718', 'api:6:2');
if (! $identityBound || ! $identitySame || $identityMismatch) {
    fwrite(STDERR,"FAIL API nonce actor/resource binding\\n"); exit(1);
}

$manualHeaders = ['From'=>'noreply@example.invalid','Subject'=>'Manual'];
$m1 = $service->manual('a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718', 'os:5', 'synthetic@example.invalid', 'body', $manualHeaders);
$m2 = $service->manual('a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718', 'os:5', 'synthetic@example.invalid', 'body', $manualHeaders);
$m3 = $service->manual('b1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718', 'os:5', 'synthetic@example.invalid', 'body', $manualHeaders);
if (($m1['state'] ?? '') !== 'accepted' || ($m2['state'] ?? '') !== 'duplicate_or_invalid' || ($m3['state'] ?? '') !== 'accepted' || CI_Email::$acceptedAttempts !== 4) {
    fwrite(STDERR,"FAIL manual double-submit and intentional retry\n"); exit(1);
}

echo "PASS assertions=11 recovery_retry_terminal=1 transition_identity_enforced=1 manual_double_submit_deduplicated=1 API_nonce_actor_binding=1 intentional_retry_allowed=1 SMTP_fixture_calls=4\n";
