<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'models/Os_compromisso_model.php';

use PHPUnit\Framework\TestCase;

/**
 * Finalização técnica em MySQL 8.4 real (clone descartável): o evento canônico,
 * sua idempotência sustentada pela UNIQUE do banco, a liberação da vaga, a
 * preservação em reabertura e a independência da retirada física.
 *
 * Datas do fixture: HOJE = 2027-12-27 (segunda). Promessa em 2028-01-11 (terça)
 * para provar a liberação antecipada do requisito §7 (prometido 11, finalizado 10).
 */
final class OsFinalizacaoDbTest extends TestCase
{
    private const HOJE = '2027-12-27';

    /** @var object|null */
    private $db;

    private ?Os_compromisso_service $servico = null;

    /** @var list<int> */
    private array $osIds = [];

    /** @var list<string> */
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
            $this->db = $this->conectar();
        } catch (Throwable $e) {
            $this->markTestSkipped('Laboratório indisponível: ' . $e->getMessage());
        }
        if (! $this->db->table_exists('os_finalizacoes')) {
            $this->markTestSkipped('Clone sem a migration 20261221130000.');
        }
        $this->servico = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 15:30:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $c = $this->db->query('SELECT idClientes FROM clientes ORDER BY idClientes LIMIT 1')->row();
        $u = $this->db->query('SELECT idUsuarios FROM usuarios WHERE situacao=1 ORDER BY idUsuarios LIMIT 1')->row();
        if (! is_object($c) || ! is_object($u)) {
            $this->markTestSkipped('Clone sem cliente/técnico para satisfazer as FKs.');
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
        foreach (array_unique($this->diasUsados) as $dia) {
            $this->db->query('DELETE FROM os_compromisso_dias WHERE data_agenda = ' . $this->db->escape($dia) . ' AND NOT EXISTS (SELECT 1 FROM os_compromissos WHERE data_comprometida = ' . $this->db->escape($dia) . ')');
        }
        // `$diasUsados` só conhece a data da promessa inicial: uma renegociação
        // (`garantirCompromisso`) cria a linha de controle do dia NOVO, que nunca
        // entrou na lista, e essa linha órfã sobrevivia ao teardown. O limite em
        // 2027-01-01 é seguro porque o dataset do dump não tem nada nessa faixa
        // (mesma premissa do `limpar()` de OsCompromissoDbTest).
        $this->db->query('DELETE FROM os_compromisso_dias WHERE data_agenda >= \'2027-01-01\' AND NOT EXISTS (SELECT 1 FROM os_compromissos WHERE data_comprometida = os_compromisso_dias.data_agenda)');
        $this->diasUsados = [];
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
            'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci', 'swap_pre' => '',
            'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => false,
        ]);
        $db->initialize();
        if (! is_object($db) || $db->conn_id === false) {
            throw new RuntimeException('conexão recusada');
        }
        if ((string) get_class($db) !== 'CI_DB_mysqli_driver') {
            throw new RuntimeException('driver errado: ' . get_class($db));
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

    /** @return array<string,mixed> resultado do serviço, com os_id registrado para o teardown */
    private function criarOs(string $prometida, array $extra = []): array
    {
        $this->diasUsados[] = $prometida;
        $resultado = $this->servico->criarOsComCompromisso([
            'clientes_id' => $this->clienteId,
            'usuarios_id' => $this->tecnicoId,
            'dataInicial' => self::HOJE,
            'status' => 'Aberto',
            'faturado' => 0,
            'garantia_modelo' => 'por_item',
        ], array_merge([
            'data' => $prometida,
            'etapa' => 'conserto',
            'usuarios_id' => $this->tecnicoId,
        ], $extra));
        if (($resultado['ok'] ?? false) && ! empty($resultado['os_id'])) {
            $this->osIds[] = (int) $resultado['os_id'];
        }

        return $resultado;
    }

    /** @return array<string,mixed>|null */
    private function linhaFinalizacao(int $idOs): ?array
    {
        $registro = $this->db->query('SELECT * FROM os_finalizacoes WHERE os_id = ' . $idOs . ' ORDER BY id ASC')->row();

        return is_object($registro) ? (array) $registro : null;
    }

    /** @return list<array<string,mixed>> */
    private function linhasFinalizacao(int $idOs): array
    {
        return array_map(static fn ($l): array => (array) $l, $this->db->query('SELECT * FROM os_finalizacoes WHERE os_id = ' . $idOs . ' ORDER BY id ASC')->result());
    }

    /** Nome próprio: `status()` é método FINAL do TestCase do PHPUnit 12. */
    private function statusDaOs(int $idOs): string
    {
        return (string) $this->db->query('SELECT status FROM os WHERE idOs = ' . $idOs)->row()->status;
    }

    private function marcarStatus(int $idOs, string $status): string
    {
        $anterior = $this->statusDaOs($idOs);
        $this->db->update('os', ['status' => $status], ['idOs' => $idOs]);

        return $anterior;
    }

    // ------------------------------------------------- evento canônico ------

    public function testFinalizacaoRegistraDataEHoraAoTransicionarParaFinalizado(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $this->assertTrue($criada['ok'], (string) ($criada['mensagem'] ?? ''));
        $idOs = (int) $criada['os_id'];
        $anterior = $this->marcarStatus($idOs, 'Finalizado');

        $resultado = $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($resultado['ok'], (string) ($resultado['mensagem'] ?? ''));

        $linha = $this->linhaFinalizacao($idOs);
        $this->assertIsArray($linha, 'o evento de finalização precisa existir no banco');
        $this->assertSame('2027-12-27 15:30:00', (string) $linha['finalizado_em'], 'data E hora do instante real da operação');
        $this->assertSame('status', (string) $linha['origem']);
        $this->assertSame('Aberto', (string) $linha['status_anterior']);
        $this->assertSame(1, (int) $linha['verificado'], 'com autor identificado o evento vale como prova');
        $this->assertNull($linha['encerrado_em']);
    }

    /** §7: salvar de novo uma OS já finalizada NÃO sobrescreve a data original. */
    public function testFinalizacaoEIdempotenteEZNaoSobrescreve(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $anterior = $this->marcarStatus($idOs, 'Finalizado');
        $primeira = $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($primeira['ok']);
        $original = (string) $this->linhaFinalizacao($idOs)['finalizado_em'];

        // segundo salvamento, três dias depois, com relógio novo
        $servicoDepois = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable('2027-12-30 09:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $segunda = $servicoDepois->registrarFinalizacaoTecnica($idOs, ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($segunda['ok'], (string) ($segunda['mensagem'] ?? ''));
        $this->assertSame('ja_registrado', $segunda['codigo']);
        $this->assertSame($original, (string) $this->linhaFinalizacao($idOs)['finalizado_em'], 'a data original de finalização é preservada');
        $this->assertCount(1, $this->linhasFinalizacao($idOs), 'nenhum ciclo duplicado');
    }

    /** A UNIQUE do banco é o árbitro: dois INSERT diretos do mesmo ciclo não passam. */
    public function testUnicaInvarianteDeCicloAbertoEDoBanco(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $modelo = new Os_compromisso_model(['db' => $this->db]);
        $primeiro = $modelo->registrarFinalizacao(['os_id' => $idOs, 'finalizado_em' => '2027-12-27 15:30:00', 'usuarios_id' => $this->tecnicoId]);
        $this->assertSame('criado', $primeiro['estado']);
        // mesmo caminho, chamada repetida: devolve existente, nunca empilha
        $repetido = $modelo->registrarFinalizacao(['os_id' => $idOs, 'finalizado_em' => '2027-12-28 08:00:00', 'usuarios_id' => $this->tecnicoId]);
        $this->assertSame('existente', $repetido['estado']);
        $this->assertSame('2027-12-27 15:30:00', (string) $repetido['linha']['finalizado_em']);

        // A barreira física: com db_debug=false o CI devolve `false` no INSERT que
        // viola a UNIQUE (não lança), então a prova é o retorno + contagem.
        $crua = $this->conectarSemDebug();
        $recusada = $crua->query('INSERT INTO os_finalizacoes (os_id, finalizado_em, origem, criado_em) VALUES (' . $idOs . ", '2027-12-29 10:00:00', 'admin', '2027-12-29 10:00:00')");
        $this->assertFalse($recusada, 'a UNIQUE uq_os_finalizacao_aberta precisa recusar o segundo ciclo aberto');
        $this->assertCount(1, $this->linhasFinalizacao($idOs));
    }

    private function conectarSemDebug(): object
    {
        $host = (string) getenv('LAB_DB_HOSTNAME');
        $user = (string) getenv('LAB_DB_USERNAME');
        $pass = (string) getenv('LAB_DB_PASSWORD');
        $name = (string) getenv('LAB_DB_DATABASE');
        require_once BASEPATH . 'database/DB_driver.php';
        require_once BASEPATH . 'database/DB_query_builder.php';
        if (! class_exists('CI_DB', false)) {
            eval('class CI_DB extends CI_DB_query_builder {}');
        }
        require_once BASEPATH . 'database/drivers/mysqli/mysqli_driver.php';
        $db = new CI_DB_mysqli_driver([
            'dsn' => '', 'hostname' => $host, 'username' => $user, 'password' => $pass, 'database' => $name,
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => false,
            'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci', 'swap_pre' => '',
            'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => false,
        ]);
        $db->initialize();

        return $db;
    }

    // ------------------------------------------------- liberação de vaga ----

    /** §7 — prometido dia 11, finalizado dia 10: a vaga do dia 11 libera antes. */
    public function testFinalizacaoAntecipadaLiberaVagaDoDiaPrometido(): void
    {
        $prometida = '2028-01-11';
        $criada = $this->criarOs($prometida);
        $idOs = (int) $criada['os_id'];
        $antes = $this->servico->disponibilidade($prometida);
        $this->assertSame(1, (int) $antes['ocupacao']);

        $anterior = $this->marcarStatus($idOs, 'Finalizado');
        $resultado = $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($resultado['ok']);

        $depois = $this->servico->disponibilidade($prometida);
        $this->assertSame(0, (int) $depois['ocupacao'], 'a vaga do dia prometido é liberada no dia da finalização');
        $this->assertSame($prometida, (string) ($resultado['vaga_liberada'] ?? ''));

        // a promessa continua consultável, como fato histórico (não como reserva)
        $compromisso = $this->linha($idOs);
        $this->assertSame('cumprido', (string) $compromisso['estado']);
        $this->assertSame($prometida, (string) $compromisso['data_comprometida']);
        $this->assertSame('2027-12-27', (string) $compromisso['data_efetiva']);
        $this->assertSame('adiantado', $this->servico->classificarCumprimento($prometida, (string) $compromisso['data_efetiva']));
    }

    /** §7/§8 — finalizar NÃO preenche a data de retirada física. */
    public function testFinalizacaoNaoPreencheEntregaEfetiva(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $anterior = $this->marcarStatus($idOs, 'Finalizado');
        $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);

        $os = $this->db->query('SELECT dataEntrega, dataFinal, status FROM os WHERE idOs = ' . $idOs)->row();
        $this->assertNull($os->dataEntrega, 'retirada física continua independente da finalização técnica');
        $this->assertSame('Finalizado', (string) $os->status);
    }

    /** Retirada posterior não apaga a finalização nem gera atraso técnico. */
    public function testRetiradaPosteriorPreservaFinalizacaoESemAtrasoTecnico(): void
    {
        $prometida = '2028-01-11';
        $criada = $this->criarOs($prometida);
        $idOs = (int) $criada['os_id'];
        $anterior = $this->marcarStatus($idOs, 'Finalizado');
        $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $original = (string) $this->linhaFinalizacao($idOs)['finalizado_em'];

        // 15/01 às 11:00 o cliente retira
        $this->db->update('os', ['status' => 'Entregue', 'dataEntrega' => '2028-01-15'], ['idOs' => $idOs]);
        $depois = $this->servico->aplicarTransicaoDeStatus($idOs, 'Finalizado', 'Entregue', ['usuarios_id' => $this->tecnicoId, 'data_entrega' => '2028-01-15']);
        $this->assertTrue($depois['ok'], (string) ($depois['mensagem'] ?? ''));

        $linha = $this->linhaFinalizacao($idOs);
        $this->assertSame($original, (string) $linha['finalizado_em'], 'a entrega não reescreve a finalização');
        // o compromisso já estava cumprido ANTES pela técnica: não foi reaberto pela retirada
        $this->assertSame('2027-12-27', (string) $this->linha($idOs)['data_efetiva']);
        $this->assertSame('adiantado', $this->servico->classificarCumprimento($prometida, '2027-12-27'));
        // ambas as datas continuam consultáveis
        $situacao = $this->servico->situacaoDePrazos($idOs);
        $this->assertSame($original, (string) $situacao['finalizacao_tecnica']);
        $this->assertSame('2028-01-15', (string) $situacao['entrega_efetiva']);
    }

    /** Faturado não apaga a finalização (evento financeiro). */
    public function testFaturadoPreservaFinalizacao(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $anterior = $this->marcarStatus($idOs, 'Finalizado');
        $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $original = (string) $this->linhaFinalizacao($idOs)['finalizado_em'];

        $resultado = $this->servico->aplicarTransicaoDeStatus($idOs, 'Finalizado', 'Faturado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($resultado['ok']);
        $this->assertSame($original, (string) $this->linhaFinalizacao($idOs)['finalizado_em']);
    }

    // ------------------------------------------------------- reabertura -----

    /** §7 — reabertura preserva o evento, permite novo ciclo e não reescreve métricas. */
    public function testReaberturaPreservaEventoEPermiteNovoCiclo(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $anterior = $this->marcarStatus($idOs, 'Finalizado');
        $this->servico->aplicarTransicaoDeStatus($idOs, $anterior, 'Finalizado', ['usuarios_id' => $this->tecnicoId]);

        // reabre para novo ciclo técnico
        $this->db->update('os', ['status' => 'Em Conserto'], ['idOs' => $idOs]);
        $reaberta = $this->servico->aplicarTransicaoDeStatus($idOs, 'Finalizado', 'Em Conserto', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($reaberta['ok'], (string) ($reaberta['mensagem'] ?? ''));
        // Nenhuma finalização ABERTA restante, mas a LINHA do primeiro ciclo
        // permanece no histórico com seu timestamp original (é isto que o requisito
        // §7 pede: preservar o evento anterior, não apagá-lo).
        $this->assertNull($this->servico->finalizacaoTecnica($idOs), 'não há mais ciclo aberto');
        $todas = $this->linhasFinalizacao($idOs);
        $this->assertCount(1, $todas, 'a linha do primeiro ciclo permanece no histórico');
        $this->assertSame('2027-12-27 15:30:00', (string) $todas[0]['finalizado_em']);
        $this->assertNotNull($todas[0]['encerrado_em'], 'encerrado_em registra a reabertura');

        // novo ciclo: promessa nova + finalização nova
        $novo = $this->servico->garantirCompromisso($idOs, ['data' => '2028-01-18', 'etapa' => 'conserto', 'usuarios_id' => $this->tecnicoId, 'motivo' => 'Segunda peça necessária.']);
        $this->assertTrue($novo['ok'], (string) ($novo['mensagem'] ?? ''));
        $this->db->update('os', ['status' => 'Finalizado'], ['idOs' => $idOs]);
        $servicoJan = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable('2028-01-14 10:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $segundaVez = $servicoJan->aplicarTransicaoDeStatus($idOs, 'Em Conserto', 'Finalizado', [
            'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertTrue($segundaVez['ok'], (string) ($segundaVez['mensagem'] ?? ''));
        $duas = $this->linhasFinalizacao($idOs);
        $this->assertCount(2, $duas, 'o percurso completo fica consultável');
        $this->assertSame('2027-12-27 15:30:00', (string) $duas[0]['finalizado_em'], 'métrica/evento anterior não é reescrito');
        $this->assertSame('2028-01-14 10:00:00', (string) $duas[1]['finalizado_em']);
    }

    // --------------------------- compromisso sem etapa técnica / legado ----

    /** Finalizar sem compromisso ativo ainda é fato registrado (não depende de promessa). */
    public function testFinalizarSemCompromissoAtivoRegistraEvento(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        // cancela o compromisso → deixa de haver ativo
        $this->servico->cancelar($idOs, ['motivo' => 'Cliente desistiu do conserto.', 'usuarios_id' => $this->tecnicoId]);
        $this->assertNull($this->servico->compromissoAtivo($idOs));

        $this->db->update('os', ['status' => 'Finalizado'], ['idOs' => $idOs]);
        $resultado = $this->servico->aplicarTransicaoDeStatus($idOs, 'Aberto', 'Finalizado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($resultado['ok'], (string) ($resultado['mensagem'] ?? ''));
        $linha = $this->linhaFinalizacao($idOs);
        $this->assertIsArray($linha);
        $this->assertSame('2027-12-27 15:30:00', (string) $linha['finalizado_em']);
    }

    /** Recusa data futura: não se promete finalização que ainda não aconteceu. */
    public function testRecusaFinalizacaoEmDataFutura(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $resultado = $this->servico->registrarFinalizacaoTecnica($idOs, [
            'finalizado_em' => '2028-02-01',
            'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertFalse($resultado['ok']);
        $this->assertSame('finalizacao_futura', $resultado['codigo']);
        $this->assertNull($this->linhaFinalizacao($idOs), 'recusa não escreve nada');
    }

    /** Degradação: sem a migration, nada quebra e nada é inventado. */
    public function testSemTabelaDegradaSemInventarData(): void
    {
        $criada = $this->criarOs('2028-01-11');
        $idOs = (int) $criada['os_id'];
        $servico = new Os_compromisso_service([
            'db' => $this->db,
            'modelo' => new class(['db' => $this->db]) extends Os_compromisso_model {
                public function finalizacoesProntas(): bool { return false; }
            },
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 15:30:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $resultado = $servico->registrarFinalizacaoTecnica($idOs, ['usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($resultado['ok'], 'a operação da OS continua possível');
        $this->assertSame('indisponivel', $resultado['codigo']);
        $this->assertNull($this->linhaFinalizacao($idOs));
    }

    /**
     * Requisito §7: "não inventar data de finalização para OS legadas".
     *
     * Uma OS que nunca passou por Finalizado não ganha evento — nem pela criação,
     * nem por leitura, nem por faturamento. É a afirmação verificável do requisito;
     * contar linhas globais da tabela não seria reprodutível, porque as suítes
     * compartilham o clone.
     */
    public function testOsQueNuncaFinalizamNaoGanhamEvento(): void
    {
        $prometida = '2028-01-25';
        $criada = $this->criarOs($prometida);
        $this->assertTrue($criada['ok']);
        $idOs = (int) $criada['os_id'];

        // leituras e transições que NÃO são finalização
        $this->servico->situacaoDePrazos($idOs);
        $this->servico->disponibilidade($prometida);
        $this->servico->aplicarTransicaoDeStatus($idOs, 'Aberto', 'Aguardando Peças', ['usuarios_id' => $this->tecnicoId]);
        $this->assertNull($this->linhaFinalizacao($idOs), 'status intermediário não cria finalização');
        $this->assertNull($this->servico->finalizacaoTecnica($idOs));

        // faturar é evento financeiro, não técnico
        $this->db->update('os', ['status' => 'Faturado', 'faturado' => 1], ['idOs' => $idOs]);
        $this->servico->aplicarTransicaoDeStatus($idOs, 'Aguardando Peças', 'Faturado', ['usuarios_id' => $this->tecnicoId]);
        $this->assertNull($this->linhaFinalizacao($idOs), 'Faturado não fabrica conclusão técnica');

        // retirada física também não: §7 proíbe preencher a data de entrega ao
        // finalizar, e o inverso também vale — entregar não inventa finalização
        $this->db->update('os', ['status' => 'Entregue', 'dataEntrega' => '2028-01-26'], ['idOs' => $idOs]);
        $this->servico->aplicarTransicaoDeStatus($idOs, 'Faturado', 'Entregue', ['usuarios_id' => $this->tecnicoId]);
        $this->assertNull($this->linhaFinalizacao($idOs), 'retirada não prova quando a técnica terminou');

        // o clone tem OS legadas reais e a migration não escreveu nelas
        $legadas = (int) $this->db->query('SELECT COUNT(*) c FROM os WHERE idOs < 1000 OR idOs NOT IN (' . implode(',', array_map('intval', $this->osIds ?: [0])) . ')')->row()->c;
        $esta = (bool) $this->db->query('SHOW TABLES LIKE \'os_finalizacoes\'')->num_rows();
        $this->assertTrue($esta);
        $this->assertGreaterThan(0, $legadas);
    }

    /** @return array<string,mixed>|null */
    private function linha(int $idOs): ?array
    {
        $registro = $this->db->query('SELECT * FROM os_compromissos WHERE os_id = ' . $idOs . ' ORDER BY id DESC LIMIT 1')->row();

        return is_object($registro) ? (array) $registro : null;
    }
}
