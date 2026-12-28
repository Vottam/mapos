<?php

declare(strict_types=1);

/**
 * §12 — Sem Conserto como resolução técnica válida, com pontualidade medida.
 *
 * CLASSE DE EVIDÊNCIA: integração MySQL 8.4 real no clone do laboratório. Nada é
 * mock: a transição de status é executada pelo serviço e o estado é lido de volta do
 * banco, incluindo a vaga liberada e o agregado de qualidade.
 *
 * Por que esta suíte existe: a missão anterior cobriu Finalizado (T21), Entregue
 * (T22), Cancelado (T23/T24) e Faturado/intermediários (T28), mas `Sem Conserto` foi
 * roteado pelo MESMO caminho de `Cancelado`. O §12 aprovado pelo proprietário diz o
 * contrário: sem conserto é resolução técnica e deve ser classificado em
 * antecipado / no prazo / atrasado. O balde `cancelado` tem `avaliavel = false` na
 * fórmula de qualidade, então a oficina perdia o crédito por ter respondido dentro do
 * prazo — e um atendimento atrasado ficava invisível.
 *
 * Dado sintético: OS novas criadas por este teste, sempre removidas no teardown. As
 * OS de homologação do proprietário não são tocadas.
 */
require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'models/Os_compromisso_model.php';

use PHPUnit\Framework\TestCase;

final class OsSemConsertoDbTest extends TestCase
{
    private const HOJE = '2028-03-06'; // segunda-feira, fora do dataset do dump

    /** @var object|null */
    private $db;

    private ?Os_compromisso_service $servico = null;

    /** @var list<int> */
    private array $osIds = [];

    private int $clienteId = 0;

    private int $tecnicoId = 0;

    private ?string $capacidadeOriginal = null;

    protected function setUp(): void
    {
        if (getenv('MAPOS_LAB_DB') !== '1') {
            $this->markTestSkipped('Requer MAPOS_LAB_DB=1 e o clone MySQL descartável.');
        }
        try {
            $this->db = $this->conectar();
        } catch (Throwable $e) {
            $this->markTestSkipped('Laboratório indisponível: ' . $e->getMessage());
        }
        $this->servico = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $c = $this->db->query('SELECT idClientes FROM clientes ORDER BY idClientes LIMIT 1')->row();
        $u = $this->db->query('SELECT idUsuarios FROM usuarios WHERE situacao=1 ORDER BY idUsuarios LIMIT 1')->row();
        if (! is_object($c) || ! is_object($u)) {
            $this->markTestSkipped('Clone sem cliente/técnico para satisfazer FKs.');
        }
        $this->clienteId = (int) $c->idClientes;
        $this->tecnicoId = (int) $u->idUsuarios;
        $cap = $this->db->query("SELECT valor FROM configuracoes WHERE config='os_capacidade_diaria'")->row();
        $this->capacidadeOriginal = is_object($cap) ? (string) $cap->valor : null;
        $this->capacidade(3);
    }

    protected function tearDown(): void
    {
        if (! is_object($this->db)) {
            return;
        }
        if ($this->osIds !== []) {
            $ids = implode(',', array_map('intval', $this->osIds));
            $this->db->query('DELETE FROM os_finalizacoes WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os_compromisso_historico WHERE os_id IN (' . $ids . ')');
            for ($i = 0; $i < 10; $i++) {
                $this->db->query('DELETE alvo FROM os_compromissos alvo LEFT JOIN os_compromissos filho ON filho.parent_id=alvo.id WHERE alvo.os_id IN (' . $ids . ') AND filho.id IS NULL');
            }
            $this->db->query('DELETE FROM os_compromissos WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os WHERE idOs IN (' . $ids . ')');
            $this->osIds = [];
        }
        $this->db->query("DELETE FROM os_compromisso_dias WHERE data_agenda >= '2028-01-01' AND NOT EXISTS (SELECT 1 FROM os_compromissos WHERE data_comprometida = os_compromisso_dias.data_agenda)");
        if ($this->capacidadeOriginal === null) {
            $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
        } else {
            $this->db->update('configuracoes', ['valor' => $this->capacidadeOriginal], ['config' => 'os_capacidade_diaria']);
        }
    }

    private function conectar(): object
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
        $escape->setValue($db, '`');

        return $db;
    }

    private function capacidade(int $valor): void
    {
        if ($this->db->where('config', 'os_capacidade_diaria')->count_all_results('configuracoes') > 0) {
            $this->db->update('configuracoes', ['valor' => (string) $valor], ['config' => 'os_capacidade_diaria']);

            return;
        }
        $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => (string) $valor]);
    }

    /** Cria OS sintética com promessa em `$dia` e devolve o idOs. */
    private function osComPromessa(string $dia, array $entradaExtra = []): int
    {
        $r = $this->servico->criarOsComCompromisso([
            'dataInicial' => self::HOJE, 'clientes_id' => $this->clienteId, 'usuarios_id' => $this->tecnicoId,
            'descricaoProduto' => 'TESTE_SCC_SEM_CONSERTO', 'defeito' => 'fixture', 'status' => 'Em Andamento',
            'faturado' => 0, 'garantia_modelo' => 'por_item', 'garantia_retorno' => 0,
        ], array_merge(['data' => $dia, 'usuarios_id' => $this->tecnicoId, 'etapa' => 'conserto'], $entradaExtra));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $id = (int) $r['os_id'];
        $this->assertGreaterThan(0, $id);
        $this->osIds[] = $id;
        // Promessa no passado relativo ao HOJE do teste exige regularização; os casos
        // abaixo usam datas futuras/vencidas construídas diretamente na tabela.
        return $id;
    }

    /** @return array<string,mixed> */
    private function linhaUnica(int $idOs): array
    {
        $linhas = $this->servico->compromissosDaOs($idOs);
        $this->assertNotEmpty($linhas);

        return (array) $linhas[0];
    }

    /** P22 — promessa no futuro, sem conserto hoje: antecipado e vaga liberada. */
    public function testSemConsertoAntecipadoLiberaVagaEClassificaAntecipado(): void
    {
        $dia = '2028-03-20'; // segunda futura
        $id = $this->osComPromessa($dia);
        $this->assertSame(1, $this->servico->disponibilidade($dia)['ocupacao']);

        $r = $this->servico->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Sem Conserto', [
            'usuarios_id' => $this->tecnicoId,
            'motivo' => 'Placa com defeio irrecuperável.',
        ]);

        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertSame('sem_conserto', $r['codigo']);
        $this->assertSame('adiantado', $r['classificacao_temporal'], 'respondeu antes do prometido');
        $this->assertFalse($r['reparo_concluido'], 'sem conserto não simula reparo bem-sucedido');
        $this->assertSame(0, $this->servico->disponibilidade($dia)['ocupacao'], '§10/§12: a vaga é liberada na hora');

        $linha = $this->linhaUnica($id);
        $this->assertSame('cumprido', (string) $linha['estado'], 'resolução técnica válida é avaliável, não cancelamento');
        $this->assertSame(self::HOJE, (string) $linha['data_efetiva']);
        $this->assertNotNull($linha['resolvido_em']);
        $this->assertSame(1, (int) $linha['verificado']);
        // A natureza do fato fica no EVENTO do histórico, não no motivo: quando o
        // operador informa um motivo, ele descreve a decisão técnica ("placa
        // irrecuperável") e é preservado. O que garante que a linha nunca será lida
        // como reparo concluído é o evento `sem_conserto` + o payload
        // `reparo_concluido = false` aferidos acima.
        $linhasTransicao = $this->db->query('SELECT evento, estado_novo, motivo FROM os_compromisso_historico WHERE os_id=' . $id . ' ORDER BY id')->result_array();
        $eventos = array_column($linhasTransicao, 'evento');
        $this->assertContains('sem_conserto', $eventos, 'histórico precisa nomear a resolução como sem conserto');
        // O motivo digitado pelo operador descreve a decisão técnica e é preservado
        // como está; a medição temporal vai na própria transição, que precisa citar a
        // promessa original e a classificação — é isso que torna o caso auditável.
        $transicaoSemConserto = null;
        foreach ($linhasTransicao as $t) {
            if ((string) $t['evento'] === 'sem_conserto') {
                $transicaoSemConserto = (string) $t['motivo'];
            }
        }
        $this->assertNotNull($transicaoSemConserto);
        $this->assertStringContainsString('prometido: ' . $dia, $transicaoSemConserto, 'a transição registra a promessa original');
        $this->assertStringContainsString('adiantado', $transicaoSemConserto, 'a transição registra a classificação');
        $this->assertStringContainsString('placa com defeio irrecuperável', strtolower($transicaoSemConserto), 'o motivo do operador não é descartado');
    }

    /** P23 — sem conserto exatamente no dia prometido: CUMPRIDO_NO_PRAZO. */
    public function testSemConsertoNoPrazoTemClassificacaoCorreta(): void
    {
        // Promessa = hoje do relógio do teste: a OS é criada com a data e a
        // resolução acontece no mesmo dia.
        // R20: prometer o próprio dia exige urgência manual declarada.
        $id = $this->osComPromessa(self::HOJE, ['urgente' => true]);
        $this->assertSame(1, $this->servico->disponibilidade(self::HOJE)['ocupacao']);

        $r = $this->servico->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Sem Conserto', ['usuarios_id' => $this->tecnicoId]);

        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertSame('em_dia', $r['classificacao_temporal']);
        $this->assertSame(0, $this->servico->disponibilidade(self::HOJE)['ocupacao']);
        $linha = $this->linhaUnica($id);
        $this->assertSame(self::HOJE, (string) $linha['data_efetiva']);
    }

    /** P24 — sem conserto depois do prometido: o atraso é preservado, não apagado. */
    public function testSemConsertoAtrasadoPreservaOAtraso(): void
    {
        $prometida = '2028-02-14'; // passada em relação a HOJE (2028-03-06)
        $id = $this->osComPromessa('2028-03-20');
        // Move a promessa para o passado pelo caminho direto (simula OS vencida que
        // ficou sem resposta): `data_comprometida` é imutável pelo serviço, e é
        // justamente por isso que o teste a ajusta no banco, não pela API.
        $this->db->update('os_compromissos', ['data_comprometida' => $prometida], ['os_id' => $id]);

        $r = $this->servico->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Sem Conserto', ['usuarios_id' => $this->tecnicoId]);

        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertSame('atrasado', $r['classificacao_temporal'], 'responder depois do prazo não pode virar cumprimento em dia');
        $linha = $this->linhaUnica($id);
        $this->assertSame($prometida, (string) $linha['data_comprometida']);
        $this->assertSame(self::HOJE, (string) $linha['data_efetiva']);

        // O agregado de qualidade precisa enxergar o atraso: a chave do agregador é
        // `distribuicao` (não existe `baldes` no retorno), e o balde `atrasado` conta
        // linhas `cumprido` com data_efetiva > prometida e verificado = 1.
        $qualidade = $this->servico->qualidade();
        $this->assertArrayHasKey('distribuicao', $qualidade, 'chaves do agregado: ' . implode(',', array_keys($qualidade)));
        $this->assertGreaterThanOrEqual(1, (int) ($qualidade['distribuicao']['atrasado'] ?? 0),
            'atraso de sem-conserto precisa pontuar como atraso, não ser descartado');
        $this->assertGreaterThanOrEqual(1, (int) $qualidade['avaliaveis']);
    }

    /** §12 não cruza com entrega física nem com finalização técnica. */
    public function testSemConsertoNaoPreencheEntregaNFemFinalizacaoTecnica(): void
    {
        $dia = '2028-03-27';
        $id = $this->osComPromessa($dia);

        $r = $this->servico->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Sem Conserto', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($r['ok']);

        $os = $this->db->query('SELECT dataEntrega, status FROM os WHERE idOs=' . $id)->row();
        $this->assertNull($os->dataEntrega, 'sem conserto não declara retirada física (§12)');

        $finalizacoes = (int) $this->db->query('SELECT COUNT(*) n FROM os_finalizacoes WHERE os_id=' . $id)->row()->n;
        $this->assertSame(0, $finalizacoes, 'sem conserto não registra conclusão técnica de reparo (§12: não simular reparo)');
    }

    /** Sem promessa ativa: nada a resolver, e nenhuma linha é inventada. */
    public function testSemConsertoSemCompromissoNaoFabricaLinha(): void
    {
        $dia = '2028-04-03';
        $id = $this->osComPromessa($dia);
        // Cancela a promessa antes: fica sem ativo.
        $this->servico->cancelar($id, ['motivo' => 'fixture', 'usuarios_id' => $this->tecnicoId]);
        $this->assertNull($this->servico->compromissoAtivo($id));
        $antes = (int) $this->db->query('SELECT COUNT(*) n FROM os_compromissos WHERE os_id=' . $id)->row()->n;

        $r = $this->servico->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Sem Conserto', ['usuarios_id' => $this->tecnicoId]);

        $this->assertTrue($r['ok']);
        $this->assertSame('nada_a_fazer', $r['codigo']);
        $depois = (int) $this->db->query('SELECT COUNT(*) n FROM os_compromissos WHERE os_id=' . $id)->row()->n;
        $this->assertSame($antes, $depois, 'sem compromisso vigente não se cria promessa retroativa (§6-F)');
    }

    /** Cancelamento continua cancelamento: a separação §12/§13 não vazou. */
    public function testCanceladoContinuaNoBaldeCanceladoESemClassificacaoTecnica(): void
    {
        $dia = '2028-04-10';
        $id = $this->osComPromessa($dia);

        $r = $this->servico->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Cancelado', [
            'usuarios_id' => $this->tecnicoId, 'motivo' => 'Cliente desistiu.',
        ]);

        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $linha = $this->linhaUnica($id);
        $this->assertSame('cancelado', (string) $linha['estado'], 'cancelamento não virou cumprimento (§13)');
        $this->assertNull($linha['data_efetiva'], 'cancelamento não fabrica resolução técnica (§13)');
        $this->assertSame(0, $this->servico->disponibilidade($dia)['ocupacao']);
    }
}
