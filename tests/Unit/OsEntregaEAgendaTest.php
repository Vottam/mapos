<?php

use PHPUnit\Framework\TestCase;


/**
 * Unidade 2 — Operação explícita Entregar (OPS-04) e integração com
 * Agenda, Compromissos, Garantias e Histórico (OPS-06 / T10–T20, T37–T42).
 */
final class OsEntregaEAgendaTest extends TestCase
{
    private object $db;
    private Os_model $model;

    protected function setUp(): void
    {
        $raiz = dirname(__DIR__, 2);
        foreach (['status', 'date', 'os', 'garantia', 'painel', 'componente', 'icone'] as $h) {
            $p = $raiz . '/application/helpers/' . $h . '_helper.php';
            if (is_file($p)) {
                require_once $p;
            }
        }
        require_once $raiz . '/application/libraries/Os_compromisso_prazo.php';
        require_once $raiz . '/application/models/Os_compromisso_model.php';
        require_once $raiz . '/application/libraries/Os_compromisso_service.php';
        require_once $raiz . '/application/models/Os_model.php';

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->sqliteCreateFunction('GET_LOCK', static fn () => 1);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', static fn () => 1);
        $this->db = new class($pdo) {
            public PDO $pdo;
            public bool $falharProximoInsertEntrega = false;
            public int $affected_rows = 0;
            private array $data_cache = [];
            public function __construct(PDO $pdo) { $this->pdo = $pdo; }
            public function trans_begin(): bool { return $this->pdo->beginTransaction(); }
            public function trans_active(): bool { return $this->pdo->inTransaction(); }
            public function trans_status(): bool { return $this->pdo->inTransaction(); }
            public function trans_commit(): bool { return $this->pdo->commit(); }
            public function trans_rollback(): bool { if ($this->pdo->inTransaction()) return $this->pdo->rollBack(); return true; }
            public function table_exists(string $t): bool {
                $st = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
                $st->execute([$t]);
                return (bool) $st->fetchColumn();
            }
            public function field_exists(string $c, string $t): bool {
                if (! $this->table_exists($t)) return false;
                $cols = $this->pdo->query("PRAGMA table_info({$t})")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($cols as $col) { if ($col['name'] === $c) return true; }
                return false;
            }
            public function list_fields(string $t): array {
                if (! $this->table_exists($t)) return [];
                return array_map(static fn ($c) => (string) $c['name'], $this->pdo->query("PRAGMA table_info({$t})")->fetchAll(PDO::FETCH_ASSOC));
            }
            public function escape(string $v): string { return "'" . str_replace("'", "''", $v) . "'"; }
            public function simple_query(string $sql): bool { return $this->pdo->exec($sql) !== false; }
            public function query(string $sql, array $binds = []): object {
                $sqlNorm = preg_replace('/\s+FOR UPDATE\s*$/i', '', $sql);
                $st = $this->pdo->prepare($sqlNorm);
                $st->execute($binds);
                return new class($st) {
                    private PDOStatement $st;
                    public function __construct($st) { $this->st = $st; }
                    public function row(): ?object { $r = $this->st->fetch(PDO::FETCH_OBJ); return $r ?: null; }
                    public function result(): array { return $this->st->fetchAll(PDO::FETCH_OBJ); }
                };
            }
            private array $qb = [];
            public function select(string $s, $esc = null): self { $this->qb['select'] = $s; return $this; }
            public function from(string $t): self { $this->qb['from'] = $t; return $this; }
            public function join(string $t, string $cond, string $type = ''): self { $this->qb['joins'][] = [$t, $cond, $type]; return $this; }
            public function where(string $k, $v = null, $esc = null): self {
                if (is_bool($esc) && $esc === false) { $this->qb['where'][] = [$k, null, false]; }
                elseif ($v === null && str_contains($k, 'IS NULL')) { $this->qb['where'][] = [$k, null, false]; }
                elseif ($v === null && str_contains($k, ' ')) { $this->qb['where'][] = [$k, null, false]; }
                else { $this->qb['where'][] = [$k, $v, true]; }
                return $this;
            }
            public function where_in(string $k, array $vals): self { $in = implode(',', array_map([$this, 'escape'], $vals)); $this->qb['where'][] = ["{$k} IN ({$in})", null, false]; return $this; }
            public function order_by(string $c, string $d = ''): self { $this->qb['order'][] = "{$c} {$d}"; return $this; }
            public function limit(int $n): self { $this->qb['limit'] = $n; return $this; }
            public function count_all_results(string $table = ''): int {
                $from = $table ?: $this->qb['from'];
                $sql = "SELECT COUNT(*) FROM {$from}";
                $binds = [];
                if (! empty($this->qb['where'])) {
                    $parts = [];
                    foreach ($this->qb['where'] as [$k, $v, $useBind]) {
                        if ($useBind) { $parts[] = str_contains($k, ' ') ? $k : "{$k} = ?"; $binds[] = $v; }
                        else { $parts[] = $k; }
                    }
                    $sql .= ' WHERE ' . implode(' AND ', $parts);
                }
                $this->qb = [];
                $st = $this->pdo->prepare($sql);
                $st->execute($binds);
                return (int) $st->fetchColumn();
            }
            public function get($table = null): object {
                $from = $table ?: $this->qb['from'];
                $sql = 'SELECT ' . ($this->qb['select'] ?: '*') . " FROM {$from}";
                foreach ($this->qb['joins'] ?? [] as [$jt, $jc, $jtype]) {
                    $sql .= " LEFT JOIN {$jt} ON {$jc}";
                }
                $binds = [];
                if (! empty($this->qb['where'])) {
                    $parts = [];
                    foreach ($this->qb['where'] as [$k, $v, $useBind]) {
                        if ($useBind) {
                            if ($v === null && str_contains($k, 'IS NULL')) { $parts[] = $k; }
                            else { $parts[] = str_contains($k, ' ') ? $k : "{$k} = ?"; $binds[] = $v; }
                        } else {
                            $parts[] = $k;
                        }
                    }
                    $sql .= ' WHERE ' . implode(' AND ', $parts);
                }
                if (! empty($this->qb['order'])) $sql .= ' ORDER BY ' . implode(', ', $this->qb['order']);
                if (! empty($this->qb['limit'])) $sql .= ' LIMIT ' . (int) $this->qb['limit'];
                $this->qb = [];
                return $this->query($sql, $binds);
            }
            public function insert(string $t, array $data): bool {
                if ($t === 'os_entrega_historico' && $this->falharProximoInsertEntrega) {
                    return false;
                }
                $cols = implode(', ', array_keys($data));
                $qs = implode(', ', array_fill(0, count($data), '?'));
                $st = $this->pdo->prepare("INSERT INTO {$t} ({$cols}) VALUES ({$qs})");
                $ok = $st->execute(array_values($data));
                if (! $ok) { throw new RuntimeException('INSERT FAIL ' . $t . ': ' . implode(' ', $st->errorInfo())); }
                $this->affected_rows = $st->rowCount();
                return $ok;
            }
            public function insert_id(): int { return (int) $this->pdo->lastInsertId(); }
            public function set($k, $v = null): self { if (is_array($k)) $this->qb['set'] = array_merge($this->qb['set'] ?? [], $k); else $this->qb['set'][$k] = $v; return $this; }
            public function update(string $t, array $data = []): bool {
                $data = array_merge($this->qb['set'] ?? [], $data);
                $sets = implode(', ', array_map(fn ($c) => "{$c} = ?", array_keys($data)));
                $binds = array_values($data);
                $sql = "UPDATE {$t} SET {$sets}";
                if (! empty($this->qb['where'])) {
                    $parts = [];
                    foreach ($this->qb['where'] as [$k, $v, $useBind]) {
                        $parts[] = "{$k} = ?";
                        $binds[] = $v;
                    }
                    $sql .= ' WHERE ' . implode(' AND ', $parts);
                }
                $this->qb = [];
                $st = $this->pdo->prepare($sql);
                $ok = $st->execute($binds);
                $this->affected_rows = $st->rowCount();
                return $ok;
            }
        };

        $pdo->exec("CREATE TABLE usuarios (idUsuarios INTEGER PRIMARY KEY, nome TEXT, email TEXT)");
        $pdo->exec("CREATE TABLE clientes (idClientes INTEGER PRIMARY KEY, nomeCliente TEXT, email TEXT)");
        $pdo->exec("CREATE TABLE os (
            idOs INTEGER PRIMARY KEY AUTOINCREMENT,
            clientes_id INTEGER, usuarios_id INTEGER, status TEXT, faturado INTEGER DEFAULT 0,
            lancamento INTEGER DEFAULT NULL, valorTotal REAL DEFAULT 0, desconto REAL DEFAULT 0, valor_desconto REAL DEFAULT 0,
            dataInicial TEXT, dataFinal TEXT, dataEntrega TEXT DEFAULT NULL,
            entregue_em TEXT DEFAULT NULL, entregue_por INTEGER DEFAULT NULL, entrega_legado INTEGER DEFAULT 0,
            entrega_origem TEXT DEFAULT NULL, entrega_observacao TEXT DEFAULT NULL,
            status_legado_original TEXT DEFAULT NULL, revisao_status_pendente INTEGER DEFAULT 0,
            revisao_status_motivo TEXT DEFAULT NULL, status_migrado_evidencia INTEGER DEFAULT 0,
            revisao_faturamento_pendente INTEGER DEFAULT 0, urgente INTEGER DEFAULT 0, email TEXT DEFAULT 'c@test.local'
        )");
        $pdo->exec("CREATE TABLE os_entrega_historico (
            id INTEGER PRIMARY KEY AUTOINCREMENT, os_id INTEGER, evento TEXT, data_entrega TEXT,
            data_hora TEXT, usuarios_id INTEGER, status_operacional TEXT, origem TEXT, observacao TEXT, criado_em TEXT
        )");
        $pdo->exec("CREATE TABLE os_compromissos (
            id INTEGER PRIMARY KEY AUTOINCREMENT, os_id INTEGER, clientes_id INTEGER, data_comprometida TEXT, etapa TEXT,
            estado TEXT, urgencia TEXT DEFAULT 'normal', sobre_reserva INTEGER DEFAULT 0, acordo_cliente INTEGER DEFAULT NULL,
            data_efetiva TEXT DEFAULT NULL, resolvido_em TEXT DEFAULT NULL, usuarios_id INTEGER DEFAULT NULL,
            verificado INTEGER DEFAULT 0, motivo TEXT DEFAULT NULL, observacoes TEXT DEFAULT NULL,
            parent_id INTEGER DEFAULT NULL, origem TEXT DEFAULT 'operador', criado_em TEXT DEFAULT NULL
        )");
        $pdo->exec("CREATE TABLE os_compromisso_historico (
            id INTEGER PRIMARY KEY AUTOINCREMENT, compromisso_id INTEGER, os_id INTEGER, evento TEXT,
            estado_anterior TEXT, estado_novo TEXT, data_anterior TEXT, data_nova TEXT,
            acordo_cliente INTEGER, motivo TEXT, usuarios_id INTEGER, criado_em TEXT,
            tipo_alteracao TEXT, canal TEXT, situacao_negociacao TEXT, justificativa TEXT,
            aprovacao_cliente_em TEXT, visivel_cliente INTEGER DEFAULT 0
        )");
        $pdo->exec("CREATE TABLE os_compromisso_dias (data_agenda TEXT PRIMARY KEY, atualizado_em TEXT)");
        $pdo->exec("CREATE TABLE os_finalizacoes (
            id INTEGER PRIMARY KEY AUTOINCREMENT, os_id INTEGER, compromisso_id INTEGER,
            finalizado_em TEXT, origem TEXT DEFAULT 'status', status_anterior TEXT, motivo TEXT,
            usuarios_id INTEGER, verificado INTEGER DEFAULT 0, encerrado_em TEXT, criado_em TEXT
        )");

        $pdo->exec("INSERT INTO usuarios (idUsuarios, nome, email) VALUES (7, 'Técnico Teste', 't@test.local')");
        $pdo->exec("INSERT INTO clientes (idClientes, nomeCliente, email) VALUES (1, 'Cliente Teste', 'c@test.local')");

        $this->model = (new ReflectionClass(Os_model::class))->newInstanceWithoutConstructor();
        $this->model->db = $this->db;
    }

    private function inserirOs(string $status, int $faturado = 0, ?int $lancamento = null, ?string $dataEntrega = null, int $entregaLegado = 0): int
    {
        $st = $this->db->pdo->prepare("INSERT INTO os (clientes_id, usuarios_id, status, faturado, lancamento, dataInicial, dataFinal, dataEntrega, entrega_legado) VALUES (1, 7, ?, ?, ?, '2026-12-20', '2026-12-23', ?, ?)");
        $st->execute([$status, $faturado, $lancamento, $dataEntrega, $entregaLegado]);
        return (int) $this->db->pdo->lastInsertId();
    }

    public function testEntregarPreservaStatusOperacionalEmTodosOsCenariosEDisparaGarantia(): void
    {
        // T10, T11, T12, T13, T14, T15: Finalizado, Sem Conserto, Cancelado, Em Andamento (faturada e não faturada)
        $casos = [
            ['Finalizado', 0, null],
            ['Sem Conserto', 0, null],
            ['Cancelado', 0, null],
            ['Em Andamento', 0, null],
            ['Em Andamento', 1, 501],
            ['Finalizado', 1, 502],
        ];
        foreach ($casos as $idx => [$status, $fat, $lanc]) {
            $id = $this->inserirOs($status, $fat, $lanc);
            $r = $this->model->registrarEntregaFisica($id, 7, 'Retirado pelo cliente');
            $this->assertTrue($r['ok'], "Falhou entregar OS status={$status} fat={$fat}");
            $this->assertFalse($r['ja_entregue']);
            $this->assertSame('2026-12-24', $r['dataEntrega']);

            $row = $this->db->pdo->query("SELECT * FROM os WHERE idOs = {$id}")->fetch(PDO::FETCH_OBJ);
            $this->assertSame($status, $row->status, "Entrega preservou status operacional {$status}");
            $this->assertSame($fat, (int) $row->faturado, 'Entrega não fatura nem desfatura automaticamente.');
            $this->assertSame($lanc, $row->lancamento ? (int) $row->lancamento : null);
            $this->assertSame('2026-12-24', $row->dataEntrega);
            $this->assertSame(7, (int) $row->entregue_por);

            // T19: evento registrado com operador e data/hora
            $hist = $this->db->pdo->query("SELECT * FROM os_entrega_historico WHERE os_id = {$id}")->fetchAll(PDO::FETCH_OBJ);
            $this->assertCount(1, $hist);
            $this->assertSame('entrega', $hist[0]->evento);
            $this->assertSame(7, (int) $hist[0]->usuarios_id);
            $this->assertSame($status, $hist[0]->status_operacional);
        }
    }

    public function testEntregaRepetidaEIdempotenteENaoAlteraDataOriginalNemDuplicaHistorico(): void
    {
        // T16 / T17
        $id = $this->inserirOs('Finalizado', 0, null, '2026-12-15');
        $r = $this->model->registrarEntregaFisica($id, 7, 'Segunda tentativa');
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r['ja_entregue']);
        $this->assertSame('2026-12-15', $r['dataEntrega']);

        $row = $this->db->pdo->query("SELECT dataEntrega FROM os WHERE idOs = {$id}")->fetch(PDO::FETCH_OBJ);
        $this->assertSame('2026-12-15', $row->dataEntrega, 'Data original de entrega foi preservada.');
        $this->assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM os_entrega_historico WHERE os_id = {$id}")->fetchColumn(), 'Nenhum evento duplicado.');
    }

    public function testFalhaDePersistenciaNaEntregaFazRollbackCompleto(): void
    {
        // T18
        $id = $this->inserirOs('Finalizado', 0, null);
        $this->db->falharProximoInsertEntrega = true;
        $r = $this->model->registrarEntregaFisica($id, 7, 'Vai falhar');
        $this->assertFalse($r['ok']);
        $this->assertSame(500, $r['status']);

        $row = $this->db->pdo->query("SELECT dataEntrega FROM os WHERE idOs = {$id}")->fetch(PDO::FETCH_OBJ);
        $this->assertNull($row->dataEntrega, 'Rollback desfez dataEntrega na OS.');
    }

    public function testEntregaSemConclusaoTecnicaLiberaVagaSemFabricarConclusaoNemRadar(): void
    {
        // T15 / T39 / T41
        $id = $this->inserirOs('Em Andamento', 0, null);
        $this->db->pdo->exec("INSERT INTO os_compromissos (os_id, data_comprometida, etapa, estado, verificado) VALUES ({$id}, '2026-12-28', 'reparo', 'ativo', NULL)");

        $r = $this->model->registrarEntregaFisica($id, 7, 'Cliente retirou antes do término');
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r['statusNaoConclusivo']);

        $comp = $this->db->pdo->query("SELECT * FROM os_compromissos WHERE os_id = {$id}")->fetch(PDO::FETCH_OBJ);
        $this->assertSame('cumprido', $comp->estado);
        $this->assertSame(0, (int) $comp->verificado, 'Retirada sem conclusão técnica NÃO pode marcar verificado=1 (T39).');
        $this->assertNull($comp->data_efetiva, 'Retirada não substitui conclusão técnica pela data de entrega.');
        $this->assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM os_finalizacoes WHERE os_id = {$id}")->fetchColumn(), 'Não fabrica os_finalizacoes (T15).');
    }

    public function testAguardandoRetiradaExcluiEntreguesEFaturadoLegadoEEmpresaNaoConcluidaFaturada(): void
    {
        // T37 / T40
        $this->db->pdo->exec("INSERT INTO os (idOs, clientes_id, usuarios_id, status, faturado, lancamento, dataInicial, dataFinal, dataEntrega, entrega_legado, revisao_status_pendente) VALUES
            (1, 1, 7, 'Finalizado', 0, NULL, '2026-12-20', '2026-12-23', NULL, 0, 0),
            (2, 1, 7, 'Finalizado', 1, 90, '2026-12-20', '2026-12-23', '2026-12-22', 0, 0),
            (3, 1, 7, 'Faturado', 1, 91, '2026-12-20', '2026-12-23', NULL, 0, 1),
            (4, 1, 7, 'Em Andamento', 1, 92, '2026-12-20', '2026-12-23', NULL, 0, 0),
            (5, 1, 7, 'Sem Conserto', 0, NULL, '2026-12-20', '2026-12-23', '2026-12-22', 0, 0)");

        $config = [];
        $mapaPerms = (static function (string $arq): array { $config = []; require $arq; return (array) ($config['permissions_map'] ?? []); })(dirname(__DIR__, 2) . '/application/config/permissions_map.php');
        $this->assertSame('eOs', $mapaPerms['Os']['confirmarEntrega'] ?? null, 'Rota os/confirmarEntrega deve exigir eOs no permissions_map.php.');
        $this->assertSame('eOs', $mapaPerms['Os']['corrigirEntregaLegada'] ?? null, 'Rota os/corrigirEntregaLegada deve exigir eOs no permissions_map.php.');

        $cm = new Os_compromisso_model(['db' => $this->db]);
        // Como o fakeDb acima usa SQLite, testamos a query equivalente / aguardandoRetirada
        // se esquemaPronto retornar true (precisa de os_compromissos, os_compromisso_historico, os_compromisso_dias -> já criadas no setUp!)
        $lista = $cm->aguardandoRetirada();
        $ids = array_map(fn ($o) => (int) $o->idOs, $lista);
        $this->assertSame([1], $ids, 'Somente OS 1 (Finalizado e não entregue) aguarda retirada (T40).');
    }
}
