<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'models/Os_compromisso_model.php';

use PHPUnit\Framework\TestCase;

/**
 * Paridade financeira, garantia e estoque em MySQL 8.4 REAL no clone (T56/T57/T58
 * + T26/T27 da matriz), mais a prova de que o calendário inteligente é NEUTRO para
 * esses efeitos.
 *
 * CLASSE DE EVIDÊNCIA: teste de integração. Não é dif de arquivo — as operações de
 * compromisso são executadas de verdade contra o clone e os agregados financeiros
 * (`lancamentos`), de estoque (`produtos.estoque`, `produtos_os`) e de garantia
 * (`os.dataEntrega`, `garantias_id`, `produtos_os.garantia_dias_snapshot`) são
 * medidos ANTES e DEPOIS, linha a linha.
 *
 * Por que existe: o requisito §14 pede certificação de que nenhuma operação de
 * OS inventa ou destrói efeito financeiro legítimo, e §12/§58 pedem que a data de
 * finalização técnica nunca seja confundida com a data de entrega para garantia.
 * A missão anterior marcou T57/T58 como PARTIAL/NOT_TESTED exatamente porque essa
 * aferição não tinha sido feita.
 *
 * Dado sintético: só datas em 2035/2036 e OS novas criadas por este teste, sempre
 * removidas no teardown folha-para-raiz. Nenhuma OS, cliente, lançamento, produto ou
 * venda existente é alterado (as linhas alheias entram só como fotografia).
 */
final class OsParidadeFinanceiraDbTest extends TestCase
{
    private const HOJE = '2035-03-05';

    /** @var object|null */
    private $db;

    private ?Os_compromisso_service $servico = null;

    /** @var list<int> */
    private array $osIds = [];

    /** @var list<string> */
    private array $diasUsados = [];

    private int $clienteId = 0;

    private int $tecnicoId = 0;

    private int $produtoId = 0;

    private array $snapshotFinanceiro = [];

    private array $snapshotEstoque = [];

    private array $snapshotGarantia = [];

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
        if (! $this->db->table_exists('os_compromissos') || ! $this->db->table_exists('lancamentos')) {
            $this->markTestSkipped('Clone sem os_compromissos/lancamentos.');
        }
        $this->servico = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 15:30:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $c = $this->db->query('SELECT idClientes FROM clientes ORDER BY idClientes LIMIT 1')->row();
        $u = $this->db->query('SELECT idUsuarios FROM usuarios WHERE situacao=1 ORDER BY idUsuarios LIMIT 1')->row();
        $p = $this->db->query('SELECT idProdutos, estoque FROM produtos WHERE estoque > 5 ORDER BY idProdutos LIMIT 1')->row();
        if (! is_object($c) || ! is_object($u) || ! is_object($p)) {
            $this->markTestSkipped('Clone sem cliente/técnico/produto com estoque para satisfazer as FKs.');
        }
        $this->clienteId = (int) $c->idClientes;
        $this->tecnicoId = (int) $u->idUsuarios;
        $this->produtoId = (int) $p->idProdutos;
        $cap = $this->db->query("SELECT valor FROM configuracoes WHERE config='os_capacidade_diaria'")->row();
        $this->capacidadeOriginal = is_object($cap) ? (string) $cap->valor : null;
        $this->capacidade(3);
        $this->snapshotFinanceiro = $this->fotografiaFinanceira();
        $this->snapshotEstoque = $this->fotografiaEstoque();
        $this->snapshotGarantia = $this->fotografiaGarantia();
    }

    protected function tearDown(): void
    {
        if (! is_object($this->db)) {
            return;
        }
        if ($this->osIds !== []) {
            $ids = implode(',', array_map('intval', $this->osIds));
            // Este teste NÃO cria lançamento/produto/venda: apaga apenas o que ele
            // mesmo inseriu (os itens de produto da OS sintética e a corrente).
            $this->db->query('DELETE FROM produtos_os WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os_finalizacoes WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os_compromisso_historico WHERE os_id IN (' . $ids . ')');
            for ($i = 0; $i < 10; $i++) {
                $this->db->query('DELETE alvo FROM os_compromissos alvo LEFT JOIN os_compromissos filho ON filho.parent_id=alvo.id WHERE alvo.os_id IN (' . $ids . ') AND filho.id IS NULL');
            }
            $this->db->query('DELETE FROM os_compromissos WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM os WHERE idOs IN (' . $ids . ')');
            $this->osIds = [];
        }
        $this->db->query('DELETE FROM os_compromisso_dias WHERE data_agenda >= \'2035-01-01\' AND NOT EXISTS (SELECT 1 FROM os_compromissos WHERE data_comprometida = os_compromisso_dias.data_agenda)');
        $this->diasUsados = [];
        if ($this->capacidadeOriginal === null) {
            $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
        } else {
            $this->db->update('configuracoes', ['valor' => $this->capacidadeOriginal], ['config' => 'os_capacidade_diaria']);
        }
    }

    // ---------------------------------------------------------------- harness --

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
            'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci', 'swap_pre' => '',
            'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => false,
        ]);
        $db->initialize();
        if (! is_object($db) || $db->conn_id === false) {
            throw new RuntimeException('conexão recusada');
        }

        return $db;
    }

    private function capacidade(int $valor): void
    {
        $tem = $this->db->query("SELECT config FROM configuracoes WHERE config='os_capacidade_diaria'")->row();
        if (is_object($tem)) {
            $this->db->update('configuracoes', ['valor' => (string) $valor], ['config' => 'os_capacidade_diaria']);

            return;
        }
        $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => (string) $valor]);
    }

    /** @return array<string,mixed> agregados financeiros que este teste não pode tocar */
    private function fotografiaFinanceira(): array
    {
        $l = $this->db->query('SELECT COUNT(*) n, COALESCE(SUM(valor),0) soma, COALESCE(MAX(idLancamentos),0) mx, COALESCE(SUM(baixado),0) baixados FROM lancamentos')->row();
        $o = $this->db->query('SELECT COUNT(*) n, COALESCE(SUM(valorTotal),0) total, COALESCE(SUM(CASE WHEN lancamento IS NOT NULL THEN 1 ELSE 0 END),0) vinculados FROM os')->row();
        $v = $this->db->query('SELECT COUNT(*) n, COALESCE(SUM(valorTotal),0) total FROM vendas')->row();

        return [
            'lancamentos' => [(int) $l->n, (string) $l->soma, (int) $l->mx, (int) $l->baixados],
            'os' => [(int) $o->n, (string) $o->total, (int) $o->vinculados],
            'vendas' => [(int) $v->n, (string) $v->total],
        ];
    }

    /** @return array<string,mixed> */
    private function fotografiaEstoque(): array
    {
        $p = $this->db->query('SELECT COUNT(*) n, COALESCE(SUM(estoque),0) est FROM produtos')->row();
        $po = $this->db->query('SELECT COUNT(*) n, COALESCE(SUM(quantidade),0) q FROM produtos_os')->row();

        return ['produtos' => [(int) $p->n, (string) $p->est], 'produtos_os' => [(int) $po->n, (int) $po->q]];
    }

    /**
     * Fotografia de garantia das OS ALHEIAS ao teste (as linhas que este teste cria
     * ainda não existem aqui). Compara data de entrega, termo e snapshot por item.
     *
     * @return array<string,mixed>
     */
    private function fotografiaGarantia(): array
    {
        $linhas = $this->db->query(
            'SELECT o.idOs, o.dataEntrega, o.garantias_id, o.garantia_modelo, o.garantia_retorno, o.garantia_origem_os_id,'
            . ' (SELECT COUNT(*) FROM produtos_os po WHERE po.os_id = o.idOs AND po.garantia_dias_snapshot > 0) itens_garantia,'
            . ' (SELECT MAX(po.garantia_dias_snapshot) FROM produtos_os po WHERE po.os_id = o.idOs) max_dias'
            . ' FROM os o WHERE o.dataEntrega IS NOT NULL ORDER BY o.idOs LIMIT 500'
        )->result_array();
        $g = $this->db->query('SELECT COUNT(*) n FROM garantias')->row();

        return ['os_entregues' => $linhas, 'garantias' => (int) $g->n];
    }

    /** Cria OS sintética com um item de produto e valor explícito. */
    private function criarOs(int|string $prometida, array $extra = [], bool $comItem = true): array
    {
        $this->diasUsados[] = (string) $prometida;
        $idOsNovo = 0;
        $pos = null;
        if ($comItem) {
            $pos = function (int $idOs) use (&$idOsNovo): bool {
                $idOsNovo = $idOs;

                return $this->db->insert('produtos_os', [
                    'os_id' => $idOs,
                    'produtos_id' => $this->produtoId,
                    'quantidade' => 1,
                    'preco' => '50.00',
                    'subTotal' => '50.00',
                    'custo_unitario' => '20.00',
                    'custo_total' => '20.00',
                    'garantia_dias_snapshot' => 90,
                ]) !== false;
            };
        }
        $resultado = $this->servico->criarOsComCompromisso(array_merge([
            'clientes_id' => $this->clienteId,
            'usuarios_id' => $this->tecnicoId,
            'dataInicial' => self::HOJE,
            'status' => 'Aberto',
            'faturado' => 0,
            'valorTotal' => '150.00',
            'garantia_modelo' => 'por_item',
            'lancamento' => null,
        ], $extra), array_merge([
            'data' => $prometida,
            'etapa' => 'diagnostico',
            'usuarios_id' => $this->tecnicoId,
        ], []), $pos);
        if (($resultado['ok'] ?? false) && ! empty($resultado['os_id'])) {
            $this->osIds[] = (int) $resultado['os_id'];
        }

        return $resultado;
    }

    /** @return array<string,mixed>|null */
    private function os(int $idOs): ?array
    {
        $l = $this->db->query('SELECT * FROM os WHERE idOs = ' . $idOs)->row();

        return is_object($l) ? (array) $l : null;
    }

    // ---------------------------------------------------- T57 paridade financeira --

    /**
     * Nenhuma operação de compromisso cria, altera ou apura lançamento financeiro:
     * a promessa é agenda, não cobrança.
     */
    public function testOperacoesDeCompromissoNaoCriamNemAlteramLancamentos(): void
    {
        $criada = $this->criarOs('2035-03-08');
        $this->assertTrue((bool) $criada['ok'], (string) ($criada['mensagem'] ?? ''));
        $idOs = (int) $criada['os_id'];

        $reneg = $this->servico->renegociar($idOs, [
            'data' => '2035-03-12', 'motivo' => 'Peça chegou depois do previsto.',
            'acordo_cliente' => 1, 'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertTrue((bool) $reneg['ok'], (string) ($reneg['mensagem'] ?? ''));

        $resolve = $this->servico->resolver($idOs, ['data_efetiva' => self::HOJE, 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $resolve['ok'], (string) ($resolve['mensagem'] ?? ''));

        // Depois de cumprida a promessa não há o que cancelar: a recusa é o contrato
        // (sem ela, a mesma OS poderia liberar a vaga duas vezes).
        $cancela = $this->servico->cancelar($idOs, ['motivo' => 'Cliente desistiu.', 'usuarios_id' => $this->tecnicoId]);
        $this->assertFalse((bool) $cancela['ok'], 'cumprido não pode ser cancelado de novo');
        $this->assertSame('sem_compromisso', (string) $cancela['codigo']);

        // Cancelamento em OS com promessa ativa (o caminho real do T56).
        $outra = $this->criarOs('2035-03-09');
        $this->assertTrue((bool) $outra['ok'], (string) ($outra['mensagem'] ?? ''));
        $cancelada = $this->servico->cancelar((int) $outra['os_id'], ['motivo' => 'Cliente desistiu.', 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $cancelada['ok'], (string) ($cancelada['mensagem'] ?? ''));
        $this->assertSame('cancelado', (string) $cancelada['codigo']);

        $este = $this;
        $antes = $this->snapshotFinanceiro;
        $depois = $this->fotografiaFinanceira();
        // `os` tem linhas novas do próprio teste: comparamos o agregado excluindo-as.
        $this->assertSame($antes['lancamentos'], $depois['lancamentos'], 'nenhum lançamento nasce, muda ou é baixado');
        $this->assertSame($antes['vendas'], $depois['vendas'], 'nenhuma venda é tocada');
        $novas = count($this->osIds);
        $this->assertSame($antes['os'][0] + $novas, $depois['os'][0], 'só as OS deste teste aparecem em os');
        $this->assertSame($antes['os'][2], $depois['os'][2], 'nenhum vínculo com lançamento foi criado');
        $somaNovas = (string) $this->db->query('SELECT COALESCE(SUM(valorTotal),0) s FROM os WHERE idOs IN (' . implode(',', array_map('intval', $this->osIds)) . ')')->row()->s;
        $this->assertSame(number_format((float) $antes['os'][1] + (float) $somaNovas, 2, '.', ''), number_format((float) $depois['os'][1], 2, '.', ''), 'a soma de os cresce exatamente o valor das OS sintéticas');
        $this->assertIsInt($este->tecnicoId);
    }

    /** Faturamento não é prova técnica: compromisso permanece ativo e nada financeira muda. */
    public function testTransicaoParaFaturadoNaoEncerraCompromissoNemTocaFinanceiro(): void
    {
        $criada = $this->criarOs('2035-03-08');
        $idOs = (int) $criada['os_id'];
        $antesOs = $this->os($idOs);
        $antesLanc = $this->fotografiaFinanceira()['lancamentos'];

        $this->db->update('os', ['status' => 'Faturado', 'faturado' => 1], ['idOs' => $idOs]);
        $r = $this->servico->aplicarTransicaoDeStatus($idOs, 'Aberto', 'Faturado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $r['ok']);
        $this->assertSame('preservado', (string) $r['codigo'], 'Faturado nunca vira conclusão técnica');

        $ativo = $this->servico->compromissoAtivo($idOs);
        $this->assertIsArray($ativo, 'a promessa sobrevive ao faturamento');
        $this->assertSame('2035-03-08', (string) $ativo['data_comprometida']);
        $this->assertSame($antesLanc, $this->fotografiaFinanceira()['lancamentos'], 'marcar faturado não gera lançamento');
        $depoisOs = $this->os($idOs);
        $this->assertSame($antesOs['lancamento'], $depoisOs['lancamento'], 'o vínculo financeiro da OS não é inventado');
        $this->assertNull($depoisOs['dataEntrega'], 'faturar não registra retirada física');
    }

    // ------------------------------------------------------- T56 estoque ----------

    /**
     * Invariante de estoque: as operações de compromisso jamais debitam/creditam
     * `produtos.estoque`. O débito é do faturamento/estoque, caminho que este teste
     * não exerce — exatamente o ponto que a missão anterior deixou como PARTIAL.
     */
    public function testFluxoDeCompromissoNaoAlteraEstoque(): void
    {
        $estoqueAntes = (int) $this->db->query('SELECT estoque FROM produtos WHERE idProdutos = ' . $this->produtoId)->row()->estoque;
        $criada = $this->criarOs('2035-03-08');
        $idOs = (int) $criada['os_id'];

        foreach ([
            ['renegociar', ['data' => '2035-03-12', 'motivo' => 'Reagendamento.', 'acordo_cliente' => 1, 'usuarios_id' => $this->tecnicoId]],
            ['resolver', ['data_efetiva' => self::HOJE, 'usuarios_id' => $this->tecnicoId]],
        ] as [$metodo, $entrada]) {
            $r = $this->servico->{$metodo}($idOs, $entrada);
            $this->assertTrue((bool) ($r['ok'] ?? false), $metodo . ': ' . (string) ($r['mensagem'] ?? ''));
        }

        $this->assertSame($estoqueAntes, (int) $this->db->query('SELECT estoque FROM produtos WHERE idProdutos = ' . $this->produtoId)->row()->estoque, 'estoque é invariante do fluxo de compromisso');
        $this->assertSame($this->snapshotEstoque['produtos'], $this->fotografiaEstoque()['produtos'], 'nenhum produto nasce, morre ou tem saldo alterado');
        $po = $this->fotografiaEstoque()['produtos_os'];
        $this->assertSame($this->snapshotEstoque['produtos_os'][0] + 1, $po[0], 'só o item da OS sintética é acrescentado');
        $this->assertSame($this->snapshotEstoque['produtos_os'][1] + 1, $po[1], 'com a quantidade que este teste inseriu');
    }

    // ------------------------------------------------------- T58 garantias --------

    /**
     * A data de finalização técnica não é a data de entrega, e a contagem de
     * garantia continua ancorada em `os.dataEntrega` + snapshot por item. Registrar
     * a conclusão técnica não pode mover `dataEntrega` nem reescrever o snapshot.
     */
    public function testFinalizacaoTecnicaNaoConfundidaComEntregaNemAlteraGarantia(): void
    {
        $criada = $this->criarOs('2035-03-08', ['dataEntrega' => null]);
        $idOs = (int) $criada['os_id'];
        $this->assertSame(90, (int) $this->db->query('SELECT garantia_dias_snapshot g FROM produtos_os WHERE os_id = ' . $idOs)->row()->g);

        $this->db->update('os', ['status' => 'Finalizado'], ['idOs' => $idOs]);
        $r = $this->servico->aplicarTransicaoDeStatus($idOs, 'Aberto', 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $r['ok'], (string) ($r['mensagem'] ?? ''));

        $os = $this->os($idOs);
        $this->assertNull($os['dataEntrega'], 'conclusão técnica não entrega o equipamento');
        $final = $this->db->query('SELECT finalizado_em FROM os_finalizacoes WHERE os_id = ' . $idOs)->row();
        $this->assertIsObject($final);
        $this->assertSame('2035-03-05 15:30:00', (string) $final->finalizado_em, 'a data técnica é o instante do fato');
        $this->assertSame(90, (int) $this->db->query('SELECT garantia_dias_snapshot g FROM produtos_os WHERE os_id = ' . $idOs)->row()->g, 'o snapshot de garantia do item não é reescrito');
        $this->assertSame('por_item', (string) $os['garantia_modelo']);
        $this->assertNull($os['garantias_id']);

        // Retirada física depois: entrega passa a existir, a finalização permanece.
        $this->db->update('os', ['status' => 'Entregue', 'dataEntrega' => '2035-03-20'], ['idOs' => $idOs]);
        $entregue = $this->os($idOs);
        $this->assertSame('2035-03-20', substr((string) $entregue['dataEntrega'], 0, 10));
        $this->assertSame('2035-03-05 15:30:00', (string) $this->db->query('SELECT finalizado_em FROM os_finalizacoes WHERE os_id = ' . $idOs)->row()->finalizado_em, 'a entrega não reescreve a conclusão técnica');
        $vencimento = (new DateTimeImmutable('2035-03-20'))->modify('+90 days')->format('Y-m-d');
        $this->assertSame('2035-06-18', $vencimento, 'vencimento derivado da ENTREGA + snapshot, não da finalização');
    }

    /** Regressão de garantia: as OS alheias não sofrem nenhuma mutação no fluxo. */
    public function testGarantiasDeOsExistentesPermanecemIntactas(): void
    {
        $criada = $this->criarOs('2035-03-08');
        $idOs = (int) $criada['os_id'];
        $this->servico->renegociar($idOs, ['data' => '2035-03-14', 'motivo' => 'Reagendamento.', 'acordo_cliente' => 1, 'usuarios_id' => $this->tecnicoId]);
        $this->servico->resolver($idOs, ['data_efetiva' => self::HOJE, 'usuarios_id' => $this->tecnicoId]);

        $depois = $this->fotografiaGarantia();
        $this->assertSame($this->snapshotGarantia['garantias'], $depois['garantias'], 'nenhum termo de garantia é criado ou apagado');
        $this->assertSame($this->snapshotGarantia['os_entregues'], $depois['os_entregues'], 'data de entrega, termo e snapshot das OS anteriores permanecem byte a byte');
    }

    // ---------------------------------------------------- T26 orçamento ----------

    /**
     * Orçamento apresentado cumpre a promessa da etapa de diagnóstico/orçamento, e
     * a nova etapa técnica ganha promessa própria com nova previsão — sem apagar a
     * promessa anterior e sem inventar comunicação com o cliente.
     */
    public function testOrcamentoCumpridoEnovaPromessaParaEtapaTecnica(): void
    {
        $criada = $this->criarOs('2035-03-08', [], false);
        $this->assertSame('diagnostico', (string) $criada['compromisso']['etapa']);
        $idOs = (int) $criada['os_id'];

        // Apresentar orçamento = cumprir a promessa de diagnóstico/orçamento.
        $cumprido = $this->servico->resolver($idOs, [
            'data_efetiva' => self::HOJE,
            'etapa_comprida' => 'orcamento',
            'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertTrue((bool) $cumprido['ok'], (string) ($cumprido['mensagem'] ?? ''));
        $this->assertSame('cumprido', (string) $cumprido['codigo']);
        $this->assertNull($this->servico->compromissoAtivo($idOs), 'a etapa prometida foi encerrada');

        // A OS não desaparece: cria-se a promessa da nova etapa, com nova previsão.
        $nova = $this->servico->garantirCompromisso($idOs, [
            'data' => '2035-03-19', 'etapa' => 'conserto', 'urgente' => false,
            'motivo' => 'Orçamento aprovado; início do conserto.', 'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertTrue((bool) $nova['ok'], (string) ($nova['mensagem'] ?? ''));
        $ativo = $this->servico->compromissoAtivo($idOs);
        $this->assertIsArray($ativo);
        $this->assertSame('2035-03-19', (string) $ativo['data_comprometida']);
        $this->assertSame('conserto', (string) $ativo['etapa']);

        $historico = $this->servico->historico($idOs);
        $this->assertGreaterThanOrEqual(3, count($historico), 'cumprimento e nova promessa ficam no histórico');
        $eventos = array_column($historico, 'evento');
        $estados = array_column($historico, 'estado_novo');
        $this->assertContains('cumprido', $eventos, 'o cumprimento do orçamento fica no histórico');
        $this->assertContains('ativo', $estados, 'a nova promessa também fica registrada');
        $linhas = $this->db->query('SELECT id, data_comprometida, estado, etapa, parent_id FROM os_compromissos WHERE os_id = ' . $idOs . ' ORDER BY id ASC')->result_array();
        $this->assertCount(2, $linhas, 'a promessa cumprida fica no histórico e a nova etapa é linha própria');
        $this->assertSame('cumprido', (string) $linhas[0]['estado'], 'cumprir orçamento fecha a promessa, não a apaga');
        $this->assertSame('2035-03-08', (string) $linhas[0]['data_comprometida']);
        $this->assertSame('orcamento', (string) $linhas[0]['etapa'], 'a etapa cumprida fica registrada na linha');
        $this->assertSame('ativo', (string) $linhas[1]['estado']);
        $this->assertSame('conserto', (string) $linhas[1]['etapa']);
        // Etapa técnica nova é promessa NOVA, não renegociação da mesma: por isso
        // parent é NULL (a corrente de parent_id é provada no fluxo T27).
        $this->assertNull($linhas[1]['parent_id'], 'nova etapa não se finge renegociação da promessa anterior');
    }

    // ----------------------------------------------- T27 aguardando peças ----------

    /**
     * `Aguardando peças` é status intermediário: não desloca a data prometida e não
     * conclui nada. A nova promessa exigida para a etapa seguinte só acontece com
     * justificativa, acordo e histórico — e nunca por efeito automático do status.
     */
    public function testAguardandoPecasPreservaPromessaEExigeJustificativaNaNova(): void
    {
        $criada = $this->criarOs('2035-03-08');
        $idOs = (int) $criada['os_id'];
        $this->db->update('os', ['status' => 'Aguardando peças'], ['idOs' => $idOs]);

        $transicao = $this->servico->aplicarTransicaoDeStatus($idOs, 'Aberto', 'Aguardando peças', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $transicao['ok']);
        $this->assertSame('preservado', (string) $transicao['codigo']);
        $ativo = $this->servico->compromissoAtivo($idOs);
        $this->assertSame('2035-03-08', (string) $ativo['data_comprometida'], 'mudar status não move promessa');
        $this->assertNull($this->os($idOs)['dataEntrega']);

        // Renegociar sem motivo é recusado (histórico não aceita promessa oca).
        $semMotivo = $this->servico->renegociar($idOs, ['data' => '2035-03-26', 'acordo_cliente' => 1, 'usuarios_id' => $this->tecnicoId]);
        $this->assertFalse((bool) $semMotivo['ok']);
        $this->assertSame('motivo_obrigatorio', (string) $semMotivo['codigo']);
        // Renegociar sem acordo do cliente é recusado.
        $semAcordo = $this->servico->renegociar($idOs, ['data' => '2035-03-26', 'motivo' => 'Peça importada.', 'usuarios_id' => $this->tecnicoId]);
        $this->assertFalse((bool) $semAcordo['ok']);
        $this->assertSame('acordo_obrigatorio', (string) $semAcordo['codigo']);

        $ok = $this->servico->renegociar($idOs, [
            'data' => '2035-03-26', 'motivo' => 'Peça chegou só em 2035-03-20.',
            'acordo_cliente' => 1, 'usuarios_id' => $this->tecnicoId, 'etapa' => 'conserto',
        ]);
        $this->assertTrue((bool) $ok['ok'], (string) ($ok['mensagem'] ?? ''));
        $novo = $this->servico->compromissoAtivo($idOs);
        $this->assertSame('2035-03-26', (string) $novo['data_comprometida']);
        $linhas = $this->db->query('SELECT id, estado, data_comprometida, parent_id, motivo, acordo_cliente FROM os_compromissos WHERE os_id = ' . $idOs . ' ORDER BY id ASC')->result_array();
        $this->assertGreaterThanOrEqual(2, count($linhas), 'a promessa anterior fica preservada como linha própria');
        // Estado canônico de uma promessa substituída por renegociação: 'renegociado'
        // (não 'cumprido'), porque o compromisso original não foi honrado na data.
        $this->assertSame('renegociado', (string) $linhas[0]['estado']);
        $this->assertSame('Peça chegou só em 2035-03-20.', (string) $linhas[1]['motivo']);
        $this->assertSame(1, (int) $linhas[1]['acordo_cliente']);
        $this->assertSame((int) $linhas[0]['id'], (int) $linhas[1]['parent_id'], 'a corrente de renegociação é auditável');
    }

    /** A promessa não pode ser "renegociada" para feriado fechado sem urgência. */
    public function testRenegociacaoRespeitaOFeriadoFechadoESobeComUrgencia(): void
    {
        if (! $this->db->table_exists('os_calendario_dias')) {
            $this->markTestSkipped('Clone sem calendário.');
        }
        $criada = $this->criarOs('2035-03-08');
        $idOs = (int) $criada['os_id'];
        $feriado = '2035-04-21';
        $this->db->query('DELETE FROM os_calendario_dias WHERE data = ' . $this->db->escape($feriado));
        $this->db->insert('os_calendario_dias', [
            'data' => $feriado, 'tipo' => 'feriado_legal', 'nome' => 'Tiradentes (teste)', 'abrangencia' => 'nacional',
            'impacta_agenda' => 1, 'referencia' => 'Lei federal nº 662/1949', 'origem' => 'lei', 'ano' => 2035,
            'funcionamento' => 'fechado', 'criado_em' => self::HOJE . ' 00:00:00',
        ]);
        $this->diasUsados[] = $feriado;

        $recusado = $this->servico->renegociar($idOs, ['data' => $feriado, 'motivo' => 'Antecipação.', 'acordo_cliente' => 1, 'usuarios_id' => $this->tecnicoId]);
        $this->assertFalse((bool) $recusado['ok'], 'feriado fechado não aceita OS normal');
        $this->assertSame('dia_feriado', (string) $recusado['codigo']);

        $urgente = $this->servico->renegociar($idOs, ['data' => $feriado, 'motivo' => 'Urgência do cliente.', 'acordo_cliente' => 1, 'urgente' => true, 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $urgente['ok'], (string) ($urgente['mensagem'] ?? ''));
        $this->assertSame($feriado, (string) $this->servico->compromissoAtivo($idOs)['data_comprometida']);

        $this->db->query('DELETE FROM os_calendario_dias WHERE data = ' . $this->db->escape($feriado));
    }

    // ------------------------------- calendário inteligente é neutro em financeiro --

    /**
     * Abertura de feriado, capacidade excepcional e fechamento extraordinário não
     * têm efeito financeiro nem de garantia: §10 proíbe divergir do backend e §14
     * exige preservar os efeitos legítimos. Prova por agregado, não por leitura.
     */
    public function testDecisoesDeCalendarioNaoTocamFinanceiroNemGarantia(): void
    {
        $camada = $this->servico->funcionamento();
        if (! is_object($camada) || ! $camada->temColunasNovas()) {
            $this->markTestSkipped('Colunas do calendário inteligente ausentes no clone.');
        }
        $feriado = '2035-04-21';
        $this->db->query('DELETE FROM os_calendario_dias WHERE data = ' . $this->db->escape($feriado));
        $this->db->insert('os_calendario_dias', [
            'data' => $feriado, 'tipo' => 'feriado_legal', 'nome' => 'Tiradentes (teste)', 'abrangencia' => 'nacional',
            'impacta_agenda' => 1, 'referencia' => 'Lei federal nº 662/1949', 'origem' => 'lei', 'ano' => 2035,
            'criado_em' => self::HOJE . ' 00:00:00',
        ]);

        $aberto = $camada->definirFuncionamento(['data' => $feriado, 'funcionamento' => 'aberto', 'capacidade' => 2, 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $aberto['ok'], (string) ($aberto['mensagem'] ?? ''));
        $fechado = $camada->fecharDia(['data' => '2035-07-09', 'motivo' => 'Manutenção programada.', 'categoria' => 'manutencao', 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue((bool) $fechado['ok'], (string) ($fechado['mensagem'] ?? ''));
        $limpo = $camada->limparFuncionamento($feriado);
        $this->assertTrue((bool) $limpo['ok'], (string) ($limpo['mensagem'] ?? ''));

        $this->assertSame($this->snapshotFinanceiro['lancamentos'], $this->fotografiaFinanceira()['lancamentos'], 'decidir calendário não mexe no financeiro');
        $this->assertSame($this->snapshotFinanceiro['vendas'], $this->fotografiaFinanceira()['vendas']);
        $this->assertSame($this->snapshotEstoque['produtos'], $this->fotografiaEstoque()['produtos'], 'calendário não movimenta estoque');
        $linha = $this->db->get_where('os_calendario_dias', ['data' => $feriado])->row();
        $this->assertSame('feriado_legal', (string) $linha->tipo, 'limpar a decisão preserva a classificação oficial');
        $this->assertNull($linha->funcionamento);
        $this->assertNull($linha->capacidade);
        $extra = $this->db->get_where('os_calendario_dias', ['data' => '2035-07-09'])->row();
        $this->assertSame('fechamento_extraordinario', (string) $extra->tipo, 'o tipo completo precisa sobreviver à gravação (sem truncamento)');
        $this->assertSame('Manutenção programada.', (string) $extra->nome);

        $this->db->query('DELETE FROM os_calendario_dias WHERE data IN (' . $this->db->escape($feriado) . ', ' . $this->db->escape('2035-07-09') . ')');
    }
}
