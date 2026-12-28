<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_service.php';

use PHPUnit\Framework\TestCase;

/** Integração do fluxo atômico de criação usando apenas OS sintéticas do clone. */
final class OsCompromissoCriacaoDbTest extends TestCase
{
    private const HOJE = '2027-12-27';

    /** @var object|null */
    private $db;

    private ?Os_compromisso_service $service = null;

    /** @var list<int> exclusivamente IDs devolvidos pelo serviço nesta classe */
    private array $idsCriados = [];

    /** @var list<string> datas usadas pelos fixtures (linhas de controle do dia). */
    private array $diasUsados = [];

    private int $clienteId = 0;

    private int $tecnicoId = 0;

    private ?string $capacidadeOriginal = null;

    protected function setUp(): void
    {
        if (getenv('MAPOS_LAB_DB') !== '1') {
            $this->markTestSkipped('Requer MAPOS_LAB_DB=1 e o clone MySQL descartável.');
        }
        try {
            $this->db = $this->conectarLab();
        } catch (Throwable $e) {
            $this->markTestSkipped('Conexão de laboratório não disponível: ' . $e->getMessage());
        }
        $this->service = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $c = $this->db->query('SELECT idClientes FROM clientes ORDER BY idClientes LIMIT 1')->row();
        $u = $this->db->query('SELECT idUsuarios FROM usuarios WHERE situacao=1 ORDER BY idUsuarios LIMIT 1')->row();
        if (! is_object($c) || ! is_object($u)) {
            $this->markTestSkipped('O clone não contém cliente/técnico para satisfazer as FKs da OS.');
        }
        $this->clienteId = (int) $c->idClientes;
        $this->tecnicoId = (int) $u->idUsuarios;
        $cap = $this->db->query("SELECT valor FROM configuracoes WHERE config='os_capacidade_diaria'")->row();
        $this->capacidadeOriginal = is_object($cap) ? (string) $cap->valor : null;
        $this->setCapacidade(3);
    }

    protected function tearDown(): void
    {
        if (! is_object($this->db)) {
            return;
        }
        if ($this->idsCriados !== []) {
            $ids = implode(',', array_map('intval', $this->idsCriados));
            $this->db->query('DELETE FROM os_finalizacoes WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os_compromisso_historico WHERE os_id IN (' . $ids . ')');
            for ($i = 0; $i < 10; $i++) {
                $this->db->query('DELETE alvo FROM os_compromissos alvo LEFT JOIN os_compromissos filho ON filho.parent_id=alvo.id WHERE alvo.os_id IN (' . $ids . ') AND filho.id IS NULL');
            }
            $this->db->query('DELETE FROM os_compromissos WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os WHERE idOs IN (' . $ids . ')');
            $this->idsCriados = [];
        }
        foreach (array_unique($this->diasUsados) as $dia) {
            // A linha de controle do dia só sai quando nenhum compromisso (deste ou
            // de outro teste) a utiliza; nunca se apaga agenda em uso.
            $this->db->query('DELETE FROM os_compromisso_dias WHERE data_agenda = ' . $this->db->escape($dia) . ' AND NOT EXISTS (SELECT 1 FROM os_compromissos WHERE data_comprometida = ' . $this->db->escape($dia) . ')');
        }
        $this->diasUsados = [];
        if ($this->capacidadeOriginal === null) {
            $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
        } else {
            $this->db->update('configuracoes', ['valor' => $this->capacidadeOriginal], ['config' => 'os_capacidade_diaria']);
        }
    }

    private function conectarLab(): object
    {
        $host = (string) getenv('LAB_DB_HOSTNAME');
        $user = (string) getenv('LAB_DB_USERNAME');
        $pass = (string) getenv('LAB_DB_PASSWORD');
        $name = (string) getenv('LAB_DB_DATABASE');
        if ($host === '' || $user === '' || $name === '') {
            throw new RuntimeException('Variáveis LAB_DB_* ausentes.');
        }
        require_once BASEPATH . 'database/DB_driver.php';
        require_once BASEPATH . 'database/DB_query_builder.php';
        if (! class_exists('CI_DB', false)) {
            // O alias é criado dinamicamente pelo DB.php no framework normal.
            eval('class CI_DB extends CI_DB_query_builder {}');
        }
        require_once BASEPATH . 'database/drivers/mysqli/mysqli_driver.php';
        $db = new CI_DB_mysqli_driver([
            'dsn' => '', 'hostname' => $host, 'username' => $user, 'password' => $pass, 'database' => $name,
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => true,
            'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci',
            'swap_pre' => '', 'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => true,
        ]);
        if (! $db->initialize() || ! $db->conn_id) {
            throw new RuntimeException('MySQL recusou a conexão.');
        }
        $escape = new ReflectionProperty(CI_DB_driver::class, '_escape_char');
        $escape->setAccessible(true);
        $escape->setValue($db, '`');

        return $db;
    }

    private function setCapacidade(int $valor): void
    {
        if ($this->db->where('config', 'os_capacidade_diaria')->count_all_results('configuracoes') > 0) {
            $this->db->update('configuracoes', ['valor' => (string) $valor], ['config' => 'os_capacidade_diaria']);
        } else {
            $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => (string) $valor]);
        }
    }

    /** @return array<string,mixed> */
    private function create(string $day, bool $urgent = false): array
    {
        $this->diasUsados[] = $day;
        $r = $this->service->criarOsComCompromisso([
            'dataInicial' => self::HOJE, 'dataFinal' => null, 'dataEntrega' => null,
            'clientes_id' => $this->clienteId, 'usuarios_id' => $this->tecnicoId,
            'descricaoProduto' => 'TESTE_SCC_SINTETICO', 'defeito' => 'fixture do clone',
            'status' => 'Aberto', 'faturado' => 0, 'garantia_retorno' => 0, 'garantia_modelo' => 'por_item',
        ], ['data' => $day, 'usuarios_id' => $this->tecnicoId, 'etapa' => 'conserto', 'urgente' => $urgent]);
        if (($r['ok'] ?? false) && (int) ($r['os_id'] ?? 0) > 0) {
            $this->idsCriados[] = (int) $r['os_id'];
        }

        return $r;
    }

    public function testCriaOsECompromissoAtomicos(): void
    {
        $day = '2028-08-07';
        $r = $this->create($day);
        $this->assertTrue($r['ok'], $r['mensagem'] ?? '');
        $id = (int) $r['os_id'];
        $os = $this->db->query('SELECT idOs, descricaoProduto, dataFinal, dataEntrega FROM os WHERE idOs=' . $id)->row();
        $this->assertSame('TESTE_SCC_SINTETICO', $os->descricaoProduto);
        // §5/§7: a data prometida é a fonte canônica única. `dataFinal` deixou de ser
        // entidade independente e passou a ser PROJEÇÃO dela — por isso a OS nasce
        // com o mesmo valor, não com nulo nem com um segundo prazo. A retirada física
        // continua um fato separado (assert abaixo) e é ela, não a promessa, que
        // ancora a garantia (§16).
        $this->assertSame($day, $os->dataFinal, 'coluna legada espelha a promessa canônica');
        $this->assertNull($os->dataEntrega, 'retirada física permanece separada');
        $c = $this->service->compromissoAtivo($id);
        $this->assertSame($day, $c['data_comprometida']);
        $this->assertSame(1, (int) $this->db->where('os_id', $id)->count_all_results('os_compromisso_historico'));
    }

    public function testCapacidadeBloqueiaCriacaoSemDeixarOsOrfa(): void
    {
        $day = '2028-08-14';
        $this->setCapacidade(1);
        $first = $this->create($day);
        $this->assertTrue($first['ok']);
        $second = $this->create($day);
        $this->assertFalse($second['ok']);
        $this->assertSame('sem_capacidade', $second['codigo']);
        $orfas = (int) $this->db->where('descricaoProduto', 'TESTE_SCC_SINTETICO')->where('dataInicial', self::HOJE)->count_all_results('os');
        $this->assertSame(1, $orfas, 'OS recusada não pode ficar órfã sem compromisso');
    }

    public function testUrgenciaPermiteSobrecargaMasNaoDeslocaOutrasOs(): void
    {
        $day = '2028-08-21';
        $this->setCapacidade(1);
        $normal = $this->create($day);
        $this->assertTrue($normal['ok']);
        $urgent = $this->create($day, true);
        $this->assertTrue($urgent['ok']);
        $compromissoUrgente = $urgent['compromisso'] ?? [];
        $this->assertSame(1, (int) ($compromissoUrgente['sobre_reserva'] ?? 0));
        $ids = array_map('intval', $this->idsCriados);
        $this->assertCount(2, $ids);
        $this->assertSame(2, (int) $this->db->where_in('os_id', $ids)->where('estado', 'ativo')->count_all_results('os_compromissos'));
        $urg = $this->db->query('SELECT urgente FROM os WHERE idOs=' . (int) $urgent['os_id'])->row();
        $this->assertSame(1, (int) $urg->urgente);
    }

    public function testFimDeSemanaNaoCriaOs(): void
    {
        $r = $this->create('2028-08-26'); // sábado
        $this->assertFalse($r['ok']);
        $this->assertSame('dia_nao_util', $r['codigo']);
        $this->assertSame([], $this->idsCriados);
    }

    public function testCapacidadeInvalidaFalhaFechadoSemCriarOs(): void
    {
        $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
        $r = $this->create('2028-08-28');
        $this->assertFalse($r['ok']);
        $this->assertSame('capacidade_invalida', $r['codigo']);
        $this->assertSame([], $this->idsCriados);
        $this->setCapacidade(3);
    }
}
