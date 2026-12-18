<?php

declare(strict_types=1);

/**
 * Isolated queue_fence tests (candidato 5.3.4 + adendo K4_MAPOS_534).
 *
 * This harness stubs CodeIgniter's DB and SMTP parent class. It never opens a
 * socket and uses only a temporary copy of the candidate library/config.
 *
 * Contract under test:
 *  - missing/invalid/inconsistent fence: fail-closed, zero SMTP, zero mutation;
 *  - valid fence but NO enabled generation: nothing dispatches (the candidate
 *    worker only ever sees individually claimed transactional rows);
 *  - activated generation: only rows above the fence AND above the generation
 *    epoch, created after activation, non-automatic and queued are claimed and
 *    sent exactly once; the legacy block (id <= resume_after_id) stays frozen;
 *  - retry never reopens `sending`, indeterminate or automatic records;
 *  - automatic status-notice rows (source='automatic') are never dispatchable.
 */

final class FakeResult
{
    public function __construct(private array $rows) {}

    public function result(): array
    {
        return array_map(static fn (array $row): object => (object) $row, $this->rows);
    }

    public function row(): ?object
    {
        return $this->rows === [] ? null : (object) $this->rows[0];
    }

    public function num_rows(): int
    {
        return count($this->rows);
    }
}

final class FakeLoader
{
    public function database(string $group = 'default'): void {}
}

final class FakeDB
{
    public string $database = 'isolated_queue_fence';
    private array $rows;
    private array $generations;
    private array $attempts = [];
    private int $autoIncrement;
    private array $where = [];
    private array $orWhere = [];
    private array $set = [];
    private ?string $fromTable = null;
    private bool $schemaColumns;
    private int $affected = 0;

    public function __construct(array $rows, int $autoIncrement, array $generations = [], bool $schemaColumns = true)
    {
        $this->rows = $rows;
        $this->autoIncrement = $autoIncrement;
        $this->generations = $generations;
        $this->schemaColumns = $schemaColumns;
    }

    public function where(string $key, mixed $value = null): self
    {
        if ($value === null) {
            $this->where[] = ['raw', $key];
        } elseif (preg_match('/^(.*) (<=|>=|<>|!=|=|<|>)$/', $key, $match)) {
            $this->where[] = ['op', trim($match[1]), $match[2], $value];
        } else {
            $this->where[] = ['eq', $key, $value];
        }

        return $this;
    }

    public function or_where(string $condition): self
    {
        $this->orWhere[] = $condition;

        return $this;
    }

    public function select(string $fields): self
    {
        return $this;
    }

    public function from(string $table): self
    {
        $this->fromTable = $table;

        return $this;
    }

    public function order_by(string $col, string $dir = 'asc'): self
    {
        return $this;
    }

    public function limit(int $limit, int $offset = 0): self
    {
        return $this;
    }

    public function field_exists(string $field, string $table): bool
    {
        return $this->schemaColumns && in_array($field, [
            'created_at', 'message_id', 'attempts', 'os_id', 'event',
            'idempotency_key', 'source', 'delivery_state', 'generation_id', 'retry_at',
        ], true);
    }

    public function table_exists(string $table): bool
    {
        return $this->schemaColumns && in_array($table, ['email_queue_generations', 'email_queue_attempts'], true);
    }

    public function count_all_results(string $table): int
    {
        $count = count(array_filter($this->rows, fn (array $row): bool => $this->matches($row)));
        $this->reset();

        return $count;
    }

    public function get(?string $table = null): FakeResult
    {
        $table ??= $this->fromTable;
        if ($table === 'information_schema.TABLES') {
            $result = new FakeResult([['AUTO_INCREMENT' => $this->autoIncrement]]);
        } elseif ($table === 'email_queue_generations') {
            $enabled = array_values(array_filter($this->generations, fn (array $g): bool => (int) $g['enabled'] === 1));
            $result = new FakeResult($enabled === [] ? [] : [end($enabled)]);
        } elseif ($table === 'email_queue_attempts') {
            $result = new FakeResult($this->attempts);
        } else {
            $rows = array_filter($this->rows, fn (array $row): bool => $this->matches($row));
            $result = new FakeResult(array_values($rows));
        }
        $this->reset();

        return $result;
    }

    public function set(string $key, mixed $value): self
    {
        $this->set[$key] = $value;

        return $this;
    }

    public function update(string $table, ?array $data = null): bool
    {
        $changes = $data ?? $this->set;
        $this->affected = 0;
        if ($table === 'email_queue_attempts') {
            $this->affected = $this->attempts === [] ? 0 : 1;
            $this->reset();

            return true;
        }
        foreach ($this->rows as &$row) {
            if ($this->matches($row)) {
                foreach ($changes as $key => $value) {
                    $row[$key] = $value;
                }
                $this->affected++;
            }
        }
        unset($row);
        $this->reset();

        return true;
    }

    public function insert(string $table, array $data): bool
    {
        if ($table === 'email_queue_attempts') {
            $data['id'] = count($this->attempts) + 1;
            $this->attempts[] = $data;
        }

        return true;
    }

    public function query(string $sql, array $binds = []): FakeResult
    {
        if (str_contains($sql, "UPDATE email_queue SET status='sending'")) {
            [$now, $id, $generation, $fence, $epoch, $activatedAt] = $binds;
            $this->affected = 0;
            foreach ($this->rows as &$row) {
                if ((int) $row['id'] === (int) $id && ($row['status'] ?? '') === 'pending'
                    && ($row['delivery_state'] ?? 'queued') === 'queued' && ($row['source'] ?? '') !== 'automatic'
                    && (int) ($row['generation_id'] ?? -1) === (int) $generation && (int) $row['id'] > (int) $fence
                    && (int) $row['id'] > (int) $epoch && ($row['created_at'] ?? '') >= $activatedAt) {
                    $row['status'] = 'sending';
                    $row['delivery_state'] = 'in_flight';
                    $row['attempts'] = (int) ($row['attempts'] ?? 0) + 1;
                    $row['date'] = $now;
                    $this->affected++;
                }
            }
            unset($row);

            return new FakeResult([]);
        }

        return new FakeResult([]);
    }

    public function affected_rows(): int
    {
        return $this->affected;
    }

    public function trans_begin(): void {}
    public function trans_commit(): void {}
    public function trans_rollback(): void {}
    public function trans_status(): bool { return true; }

    public function rows(): array
    {
        return $this->rows;
    }

    private function matches(array $row): bool
    {
        $base = true;
        foreach ($this->where as $condition) {
            if (!$this->matchesCondition($row, $condition)) {
                $base = false;
                break;
            }
        }

        if ($this->orWhere === []) {
            return $base;
        }

        if ($base) {
            return true;
        }

        foreach ($this->orWhere as $condition) {
            if ($this->matchesRaw($row, $condition)) {
                return true;
            }
        }

        return false;
    }

    private function matchesCondition(array $row, array $condition): bool
    {
        if ($condition[0] === 'raw') {
            return $this->matchesRaw($row, $condition[1]);
        }

        $left = $row[$condition[1]] ?? null;
        $right = $condition[0] === 'eq' ? $condition[2] : $condition[3];
        $operator = $condition[0] === 'eq' ? '=' : $condition[2];

        return match ($operator) {
            '=' => (string) $left === (string) $right,
            '>' => (int) $left > (int) $right,
            '>=' => (string) $left >= (string) $right,
            '<' => (string) $left < (string) $right,
            '<=' => (int) $left <= (int) $right,
            '<>' => (string) $left !== (string) $right,
            '!=' => (string) $left !== (string) $right,
            default => false,
        };
    }

    private function matchesRaw(array $row, string $raw): bool
    {
        if (preg_match("/^\\(date < '([^']+)' AND status = 'sending'\\)$/", $raw, $match)) {
            return ($row['date'] ?? '') < $match[1] && ($row['status'] ?? '') === 'sending';
        }

        if (preg_match('/^status = \'failed\' AND id > (\\d+)$/', $raw, $match)) {
            return ($row['status'] ?? '') === 'failed' && (int) ($row['id'] ?? 0) > (int) $match[1];
        }

        return false;
    }

    private function reset(): void
    {
        $this->where = [];
        $this->orWhere = [];
        $this->set = [];
        $this->fromTable = null;
    }
}

class CI_Email
{
    public static int $sendCount = 0;
    protected array $_recipients = [];
    protected array $_cc_array = [];
    protected array $_bcc_array = [];
    protected array $_headers = [];
    protected string $_body = '';

    public function __construct(array $config = []) {}

    public function send($skip_job = false)
    {
        self::$sendCount++;

        return true;
    }

    public function to(array|string $value): self { $this->_recipients = (array) $value; return $this; }
    public function cc(array|string $value): self { $this->_cc_array = (array) $value; return $this; }
    public function bcc(array|string $value): self { $this->_bcc_array = (array) $value; return $this; }
    public function message(string $value): self { $this->_body = $value; return $this; }
    public function print_debugger(): string { return 'isolated stub'; }
}

function &get_instance(): object
{
    return $GLOBALS['CI_INSTANCE'];
}

function log_message(string $level, string $message): void
{
    $GLOBALS['QUEUE_LOG'][] = [$level, $message];
}

function fail(string $message): never
{
    fwrite(STDERR, "FAIL {$message}\n");
    exit(1);
}

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fail($message);
    }
}

$scenario = $argv[1] ?? '';
$root = dirname(__DIR__, 2);
$source = $root.'/application/libraries/MY_Email.php';
$fence = $root.'/application/config/email_queue_fence.json';
$tmpBase = getenv('TMPDIR') ?: '/tmp';
$tmp = $tmpBase.'/mapos-queue-fence-test-'.($scenario ?: 'suite').'-'.bin2hex(random_bytes(4));
mkdir($tmp.'/application/config', 0700, true);
mkdir($tmp.'/application/libraries', 0700, true);
copy($source, $tmp.'/application/libraries/MY_Email.php');

if ($scenario !== 'missing') {
    if ($scenario === 'invalid') {
        file_put_contents($tmp.'/application/config/email_queue_fence.json', '{}');
    } else {
        copy($fence, $tmp.'/application/config/email_queue_fence.json');
    }
}

if (!defined('BASEPATH')) define('BASEPATH', 'isolated');
if (!defined('FCPATH')) define('FCPATH', $tmp.'/');
if (!defined('APPPATH')) define('APPPATH', $tmp.'/application/');

require $tmp.'/application/libraries/MY_Email.php';

$mk = static fn (array $row): array => $row + [
    'cc' => '', 'bcc' => '', 'headers' => '{}', 'source' => 'transactional',
    'delivery_state' => 'legacy', 'generation_id' => null, 'created_at' => null,
    'attempts' => 0, 'retry_at' => null,
];
$baseRows = [
    $mk(['id' => 318, 'status' => 'failed', 'date' => '2026-05-28 13:24:10', 'to' => 'qa@example.invalid', 'message' => 'old failed']),
    $mk(['id' => 319, 'status' => 'failed', 'date' => '2026-05-28 16:18:10', 'to' => 'qa@example.invalid', 'message' => 'old failed']),
    $mk(['id' => 427, 'status' => 'failed', 'date' => '2026-09-29 02:52:01', 'to' => 'qa@example.invalid', 'message' => 'quarantined failed']),
    $mk(['id' => 450, 'status' => 'pending', 'date' => '2026-10-29 01:00:00', 'to' => 'qa@example.invalid', 'message' => 'new pending 1',
         'delivery_state' => 'queued', 'generation_id' => 1, 'created_at' => '2026-10-29 01:00:00']),
    $mk(['id' => 451, 'status' => 'pending', 'date' => '2026-10-29 01:01:00', 'to' => 'qa@example.invalid', 'message' => 'new pending 2',
         'delivery_state' => 'queued', 'generation_id' => 1, 'created_at' => '2026-10-29 01:01:00']),
    $mk(['id' => 453, 'status' => 'sending', 'date' => '2026-10-19 11:24:12', 'to' => 'qa@example.invalid', 'message' => 'new sending',
         'delivery_state' => 'in_flight', 'generation_id' => 1, 'created_at' => '2026-10-19 11:24:12', 'attempts' => 1]),
    $mk(['id' => 454, 'status' => 'failed', 'date' => '2026-10-29 01:02:00', 'to' => 'qa@example.invalid', 'message' => 'new failed indeterminate',
         'delivery_state' => 'indeterminate', 'generation_id' => 1, 'created_at' => '2026-10-29 01:02:00', 'attempts' => 1]),
    $mk(['id' => 455, 'status' => 'failed', 'date' => '2026-10-29 01:03:00', 'to' => 'qa@example.invalid', 'message' => 'failed retryable',
         'delivery_state' => 'retryable_pre_acceptance', 'generation_id' => 1, 'created_at' => '2026-10-29 01:03:00',
         'attempts' => 1, 'retry_at' => '2020-01-01 00:00:00']),
];

$generation = [['id' => 1, 'activated_at' => '2026-10-29 00:00:00', 'activation_epoch' => 449, 'enabled' => 1, 'created_by' => 'test']];

function fresh_ctx(FakeDB $db): void
{
    $GLOBALS['CI_INSTANCE'] = (object) ['db' => $db, 'load' => new FakeLoader()];
    $GLOBALS['QUEUE_LOG'] = [];
    CI_Email::$sendCount = 0;
}

if ($scenario === 'missing' || $scenario === 'invalid') {
    $db = new FakeDB($baseRows, 466, $generation);
    fresh_ctx($db);
    $email = new MY_Email();
    $before = $db->rows();
    $email->send_queue();
    $email->retry_queue();
    assert_true(CI_Email::$sendCount === 0, 'fail-closed must not call SMTP parent');
    assert_true($db->rows() === $before, 'fail-closed must not mutate queue rows');
} elseif ($scenario === 'legacy-mismatch') {
    $rows = $baseRows;
    $rows[] = $mk(['id' => 323, 'status' => 'pending', 'date' => '2026-06-02 16:33:56', 'to' => 'qa@example.invalid', 'message' => 'legacy pending']);
    $db = new FakeDB($rows, 466, $generation);
    fresh_ctx($db);
    $email = new MY_Email();
    $before = $db->rows();
    $email->send_queue();
    assert_true(CI_Email::$sendCount === 0, 'legacy mismatch must block sending');
    assert_true($db->rows() === $before, 'legacy mismatch must not mutate rows');
} elseif ($scenario === 'auto-increment') {
    $db = new FakeDB($baseRows, 427, $generation);
    fresh_ctx($db);
    $email = new MY_Email();
    $before = $db->rows();
    $email->send_queue();
    assert_true(CI_Email::$sendCount === 0, 'invalid AUTO_INCREMENT must block sending');
    assert_true($db->rows() === $before, 'invalid AUTO_INCREMENT must not mutate rows');
} elseif ($scenario === 'no-generation') {
    // Adendo contract: valid fence WITHOUT an enabled generation dispatches
    // nothing — no durable delivery path exists for status notices.
    $db = new FakeDB($baseRows, 466, []);
    fresh_ctx($db);
    $email = new MY_Email();
    $before = $db->rows();
    $email->send_queue();
    $email->retry_queue();
    assert_true(CI_Email::$sendCount === 0, 'no enabled generation must block dispatch');
    assert_true($db->rows() === $before, 'no enabled generation must not mutate rows');
} elseif ($scenario === 'schema-drift') {
    // Pre-migration schema (no created_at/generation_id columns): the worker
    // must refuse to run instead of crashing or dispatching.
    $db = new FakeDB($baseRows, 466, $generation, false);
    fresh_ctx($db);
    $email = new MY_Email();
    $before = $db->rows();
    $email->send_queue();
    $email->retry_queue();
    assert_true(CI_Email::$sendCount === 0, 'missing schema must block dispatch');
    assert_true($db->rows() === $before, 'missing schema must not mutate rows');
} elseif ($scenario === 'valid') {
    $db = new FakeDB($baseRows, 466, $generation);
    fresh_ctx($db);
    $email = new MY_Email();
    $email->send_queue();
    $email->send_queue();
    $rows = $db->rows();
    $byId = [];
    foreach ($rows as $row) $byId[$row['id']] = $row;
    assert_true(CI_Email::$sendCount === 2, 'second send_queue call must not duplicate sent messages');
    assert_true($byId[318]['status'] === 'failed' && $byId[319]['status'] === 'failed' && $byId[427]['status'] === 'failed', 'historical failed/quarantined rows must stay failed');
    assert_true($byId[450]['status'] === 'sent' && $byId[451]['status'] === 'sent', 'eligible pending rows must be sent by the isolated parent stub');
    assert_true($byId[453]['status'] === 'sending', 'sending row must not be changed by send_queue');
    $email->retry_queue();
    $rows = $db->rows();
    foreach ($rows as $row) $byId[$row['id']] = $row;
    assert_true($byId[453]['status'] === 'sending' && $byId[453]['delivery_state'] === 'in_flight', 'retry must never reopen an in-flight sending row');
    assert_true($byId[454]['status'] === 'failed' && $byId[454]['delivery_state'] === 'indeterminate', 'retry must never reopen indeterminate outcomes');
    assert_true($byId[455]['status'] === 'pending' && $byId[455]['delivery_state'] === 'queued', 'only explicit retryable_pre_acceptance failed rows may return to queued');
    $beforeThird = CI_Email::$sendCount;
    $email->retry_queue();
    $email->send_queue();
    $rows = $db->rows();
    foreach ($rows as $row) $byId[$row['id']] = $row;
    assert_true(CI_Email::$sendCount === $beforeThird + 1, 'released retryable row dispatched once');
    assert_true($byId[455]['status'] === 'sent', 'retryable row sent after claim');
    // an automatic status-notice row must never be selectable by the worker
    $db2 = new FakeDB(array_merge($baseRows, [
        $mk(['id' => 460, 'status' => 'pending', 'date' => '2026-10-29 02:00:00', 'to' => 'qa@example.invalid',
             'message' => 'automatic status notice', 'source' => 'automatic', 'delivery_state' => 'queued',
             'generation_id' => 1, 'created_at' => '2026-10-29 02:00:00']),
    ]), 466, $generation);
    fresh_ctx($db2);
    $email2 = new MY_Email();
    $email2->send_queue();
    $rows2 = [];
    foreach ($db2->rows() as $row) $rows2[$row['id']] = $row;
    assert_true(CI_Email::$sendCount === 2, 'automatic-source rows excluded from worker dispatch');
    assert_true($rows2[460]['status'] === 'pending', 'automatic row untouched by worker');
} else {
    fail('unknown scenario');
}

$log = json_encode($GLOBALS['QUEUE_LOG'], JSON_UNESCAPED_SLASHES);
assert_true(!str_contains($log, 'smtp') && !str_contains($log, 'curl'), 'test must not use external transport');

fwrite(STDOUT, "PASS {$scenario} smtp_calls=".CI_Email::$sendCount."\n");

function remove_tree(string $path): void
{
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $full = $path.'/'.$entry;
        is_dir($full) ? remove_tree($full) : unlink($full);
    }
    rmdir($path);
}

remove_tree($tmp);
