<?php

declare(strict_types=1);

/**
 * Classificacao terminal das tentativas unicas de entrega (classes A/B/C/D).
 *
 *   A pre_acceptance_failure        falha comprovadamente antes da aceitacao
 *   B post_acceptance_indeterminate aceitacao nao pode ser descartada
 *   C server_rejected               resposta SMTP explicita 4xx/5xx
 *   D accepted                      transporte confirmou aceitacao
 *
 * Usa sockets reais em 127.0.0.1: um sink SMTP deterministico e iniciado como
 * processo filho (`php <este arquivo> --sink <modo>`); nenhuma mensagem sai do
 * loopback e nenhum banco e aberto (stub em memoria).
 */

// ---------------------------------------------------------------- sink mode --
if (($argv[1] ?? '') === '--sink') {
    $mode = $argv[2] ?? 'accept';
    $port = (int) ($argv[3] ?? 0);
    $server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
    if (! $server) {
        fwrite(STDERR, "sink bind failed: $errstr\n");
        exit(1);
    }
    file_put_contents($argv[4], (string) (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1));
    if ($mode === 'refuse') {
        // Fecha o socket de escuta imediatamente: conexao recusada.
        fclose($server);
        while (true) { usleep(100000); }
    }
    $dl = microtime(true) + 40;
    while (microtime(true) < $dl) {
        $conn = @stream_socket_accept($server, 2);
        if (! $conn) { continue; }
        if ($mode === 'silent_hello') {
            // Aceita TCP e nunca envia o banner: timeout antes de qualquer DATA.
            sleep(12);
            fclose($conn);
            continue;
        }
        fwrite($conn, "220 lab-sink ESMTP\r\n");
        $inData = false;
        while (! feof($conn)) {
            $line = fgets($conn, 8192);
            if ($line === false) { break; }
            if ($inData) {
                if (trim($line) === '.') {
                    if ($mode === 'hang_after_data') { sleep(9); @fwrite($conn, "451 4.3.0 too late\r\n"); }
                    elseif ($mode === 'drop_after_data') { fclose($conn); $conn = null; break; }
                    elseif ($mode === 'temp') { fwrite($conn, "451 4.3.0 temporary failure\r\n"); }
                    elseif ($mode === 'perm') { fwrite($conn, "550 5.1.1 unavailable\r\n"); }
                    else { fwrite($conn, "250 2.0.0 Ok\r\n"); }
                    $inData = false;
                    continue;
                }
                continue;
            }
            $cmd = strtoupper(substr(trim($line), 0, 4));
            if ($cmd === 'EHLO' || $cmd === 'HELO') { fwrite($conn, "250-lab-sink\r\n250 8BITMIME\r\n"); }
            elseif ($cmd === 'MAIL' || $cmd === 'RCPT' || $cmd === 'RSET') { fwrite($conn, "250 2.1.0 Ok\r\n"); }
            elseif ($cmd === 'DATA') { fwrite($conn, "354 End data with <CR><LF>.<CR><LF>\r\n"); $inData = true; }
            elseif ($cmd === 'QUIT') { fwrite($conn, "221 2.0.0 Bye\r\n"); break; }
            else { fwrite($conn, "250 2.0.0 Ok\r\n"); }
        }
        if ($conn) { @fclose($conn); }
    }
    exit(0);
}

// ------------------------------------------------------------- test harness --
if (! defined('BASEPATH')) define('BASEPATH', 'isolated');
if (! defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2) . '/application/');
if (! defined('FCPATH')) define('FCPATH', dirname(__DIR__, 2) . '/');
if (! defined('ICONV_ENABLED')) define('ICONV_ENABLED', function_exists('iconv'));
if (! defined('MB_ENABLED')) define('MB_ENABLED', function_exists('mb_strlen'));

function &get_instance(): object { return $GLOBALS['CI_INSTANCE']; }
function log_message(string $level, string $message): void { $GLOBALS['LOG'][] = [$level, $message]; }
function is_php(string $version): bool { return version_compare(PHP_VERSION, $version, '>='); }
function config_item(string $key) { return $key === 'charset' ? 'UTF-8' : null; }
function mapos_email_external_delivery_forbidden(): bool { return false; }

final class FakeQuery { public function result(): array { return []; } public function row(): ?object { return null; } }
final class FakeDb
{
    public array $ledger = [];
    private int $affected = 0;
    public function table_exists(string $table): bool { return $table === 'email_status_notice_ledger'; }
    public function query(string $sql, array $binds = []): FakeQuery
    {
        if (str_starts_with($sql, 'INSERT IGNORE INTO email_status_notice_ledger')) {
            $key = (string) ($binds[0] ?? '');
            $this->affected = isset($this->ledger[$key]) ? 0 : 1;
            if ($this->affected === 1) {
                $this->ledger[$key] = ['state' => (string) ($binds[6] ?? 'claimed'), 'classification' => null, 'smtp_code' => null];
            }
        } elseif (str_starts_with($sql, 'UPDATE email_status_notice_ledger')) {
            $key = (string) ($binds[4] ?? '');
            if (isset($this->ledger[$key])) {
                $this->ledger[$key]['state'] = (string) ($binds[0] ?? '');
                $this->ledger[$key]['classification'] = (string) ($binds[1] ?? '');
                $this->ledger[$key]['smtp_code'] = $binds[2] ?? null;
                $this->affected = 1;
            } else {
                $this->affected = 0;
            }
        }
        return new FakeQuery();
    }
    public function affected_rows(): int { return $this->affected; }
    public function get_where(string $table, array $where): FakeQuery { return new FakeQuery(); }
    public function where(string $k, mixed $v): self { return $this; }
    public function update(string $t, array $d): bool { return true; }
}
final class FakeLoader { public function database(string $name): void {} public function library(string $name): void {} }

require_once APPPATH . 'vendor/codeigniter/framework/system/libraries/Email.php';
require_once APPPATH . 'libraries/Email_queue_policy.php';
require_once APPPATH . 'libraries/MY_Email.php';

$GLOBALS['LOG'] = [];
$db = new FakeDb();
$GLOBALS['CI_INSTANCE'] = (object) [
    'db' => $db,
    'load' => new FakeLoader(),
    'lang' => new class { public function load($f) {} public function line($k) { return false; } },
    'config' => new class { public function item($k) { return null; } },
];

function free_port(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

function start_sink(string $mode, int $port): array
{
    $portFile = tempnam(sys_get_temp_dir(), 'sinkport');
    @unlink($portFile);
    $cmd = [PHP_BINARY, __FILE__, '--sink', $mode, (string) $port, $portFile];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $dl = microtime(true) + 5;
    while (! is_file($portFile) && microtime(true) < $dl) { usleep(20000); }
    if (! is_file($portFile)) { fwrite(STDERR, "sink did not start ($mode)\n"); exit(1); }
    usleep(100000);
    return [$proc, $portFile];
}

function stop_sink(array $sink): void
{
    [$proc, $portFile] = $sink;
    $status = proc_get_status($proc);
    if ($status['running']) { proc_terminate($proc, 9); }
    proc_close($proc);
    @unlink($portFile);
}

function run_case(string $label, string $mode, string $host, int $port): array
{
    global $db, $GLOBALS;
    $mail = new MY_Email([
        'protocol' => 'smtp',
        'smtp_host' => $host,
        'smtp_port' => $port,
        'smtp_timeout' => 5,
        'smtp_user' => '',
        'smtp_pass' => '',
        'smtp_crypto' => '',
        'mailtype' => 'html',
        'charset' => 'utf-8',
        'newline' => "\r\n",
        'crlf' => "\r\n",
    ]);
    $key = hash('sha256', 'classification-' . $label);
    $message = [
        'idempotency_key' => $key,
        'origin' => 'manual',
        'os_id' => 0,
        'status' => 'manual',
        'to' => 'sink-recipient@example.invalid',
        'body' => '<p>MapOS classification ' . $label . '</p>',
        'headers' => ['From' => 'noreply@example.invalid', 'Subject' => 'MapOS classification ' . $label, 'Return-Path' => ''],
        'message_id' => '<classification-' . substr($key, 0, 20) . '@lab.invalid>',
    ];
    $first = $mail->send_immediate_once($message);
    $second = $mail->send_immediate_once($message);
    $row = $db->ledger[$key] ?? [];
    return [
        'label' => $label,
        'first' => $first['state'] ?? null,
        'classification' => $first['classification'] ?? ($row['classification'] ?? null),
        'smtp_code' => $first['smtp_code'] ?? ($row['smtp_code'] ?? null),
        'second' => $second['state'] ?? null,
        'ledger_state' => $row['state'] ?? null,
        'ledger_classification' => $row['classification'] ?? null,
    ];
}

$results = [];
$failures = [];

// D: aceitacao confirmada.
$port = free_port();
$sink = start_sink('accept', $port);
$results[] = run_case('accept', 'accept', '127.0.0.1', $port);
stop_sink($sink);

// C: rejeicao explicita 4xx e 5xx.
foreach (['temp' => ['451', 'rejected_temporary'], 'perm' => ['550', 'rejected_permanent']] as $mode => [$code, $state]) {
    $port = free_port();
    $sink = start_sink($mode, $port);
    $r = run_case('rejected_' . $mode, $mode, '127.0.0.1', $port);
    $results[] = $r;
    stop_sink($sink);
    if ($r['first'] !== $state || $r['classification'] !== 'server_rejected' || $r['smtp_code'] !== $code) {
        $failures[] = "server_rejection_$mode expected $state/server_rejected/$code got " . json_encode($r);
    }
}

// B: queda da conexao depois do terminador -> indeterminado.
$port = free_port();
$sink = start_sink('drop_after_data', $port);
$r = run_case('drop_after_data', 'drop_after_data', '127.0.0.1', $port);
$results[] = $r;
stop_sink($sink);
if ($r['first'] !== 'indeterminate' || $r['classification'] !== 'post_acceptance_indeterminate') {
    $failures[] = 'drop_after_data expected indeterminate/post_acceptance_indeterminate got ' . json_encode($r);
}

// B: timeout depois de escrever o terminador -> indeterminado.
$port = free_port();
$sink = start_sink('hang_after_data', $port);
$r = run_case('hang_after_data', 'hang_after_data', '127.0.0.1', $port);
$results[] = $r;
stop_sink($sink);
if ($r['first'] !== 'indeterminate' || $r['classification'] !== 'post_acceptance_indeterminate') {
    $failures[] = 'hang_after_data expected indeterminate/post_acceptance_indeterminate got ' . json_encode($r);
}

// A: timeout antes de qualquer aceitacao (sem banner).
$port = free_port();
$sink = start_sink('silent_hello', $port);
$r = run_case('silent_hello', 'silent_hello', '127.0.0.1', $port);
$results[] = $r;
stop_sink($sink);
if ($r['first'] !== 'rejected_temporary' || $r['classification'] !== 'pre_acceptance_failure') {
    $failures[] = 'silent_hello expected rejected_temporary/pre_acceptance_failure got ' . json_encode($r);
}

// A: destino indisponivel (conexao recusada).
$port = free_port();
$r = run_case('connection_refused', 'refuse', '127.0.0.1', $port);
$results[] = $r;
if ($r['first'] !== 'rejected_temporary' || $r['classification'] !== 'pre_acceptance_failure') {
    $failures[] = 'connection_refused expected rejected_temporary/pre_acceptance_failure got ' . json_encode($r);
}

// Fail-closed: o offset do UPDATE do ledger tem de casar com o binding real.
foreach ($results as $r) {
    if ($r['second'] !== 'duplicate_or_invalid') {
        $failures[] = 'second attempt not deduplicated: ' . json_encode($r);
    }
    if ($r['ledger_state'] !== $r['first'] || $r['ledger_classification'] !== $r['classification']) {
        $failures[] = 'ledger divergence: ' . json_encode($r);
    }
}

// B (regra nova): falha ao escrever o terminador SMTP e indeterminada.
$ref = new ReflectionClass(MY_Email::class);
$probe = new MY_Email([
    'protocol' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'smtp_timeout' => 1,
    'smtp_user' => '', 'smtp_pass' => '', 'smtp_crypto' => '', 'mailtype' => 'html',
    'charset' => 'utf-8', 'newline' => "\r\n", 'crlf' => "\r\n",
]);
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$dead = $pair[0];
fclose($pair[1]); // peer fechado: o fwrite do terminador falha com broken pipe
$prop = $ref->getProperty('_smtp_connect');
$prop->setAccessible(true);
$prop->setValue($probe, $dead);
$ref->getProperty('smtpPhase')->setValue($probe, 'body');
$sendData = $ref->getMethod('_send_data');
$sendData->setAccessible(true);
$writeResult = $sendData->invoke($probe, '.');
$phaseAfter = $ref->getProperty('smtpPhase')->getValue($probe);
$outcomeAfter = $ref->getProperty('lastDeliveryOutcome')->getValue($probe);
if ($writeResult !== false || $phaseAfter !== 'await_acceptance' || $outcomeAfter !== 'indeterminate') {
    $failures[] = "terminator_write expected await_acceptance/indeterminate got {$phaseAfter}/{$outcomeAfter}";
}
$results[] = ['label' => 'terminator_write', 'write' => $writeResult, 'phase' => $phaseAfter, 'outcome' => $outcomeAfter];

echo json_encode(['cases' => $results, 'failures' => $failures], JSON_UNESCAPED_SLASHES) . "\n";
if ($failures !== []) {
    fwrite(STDERR, "FAIL\n");
    exit(1);
}
echo 'PASS cases=' . count($results) . " classes=A,B,C,D asserted\n";
exit(0);
