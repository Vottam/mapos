<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_service.php';

use PHPUnit\Framework\TestCase;

/**
 * Reproduz no MySQL 8.4 do clone o contrato exato do controller de edição:
 * lock da agenda ANTES de trans_begin, FOR UPDATE do dia dentro da transação
 * externa, serviço operando sobre essa transação e liberação do lock só depois
 * do commit. É este contrato que impede a promessa de fugir da capacidade quando
 * a OS é salva pela tela, pela API v1 ou pelo portal.
 *
 * Só opera sobre OS sintéticas criadas pelo próprio serviço.
 */
final class OsCompromissoEdicaoDbTest extends TestCase
{
    private const HOJE = '2027-12-27';

    /** @var object|null */
    private $db;

    private ?Os_compromisso_service $service = null;

    /** @var list<int> */
    private array $osIds = [];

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
            $this->db = $this->conectar();
        } catch (Throwable $e) {
            $this->markTestSkipped('Laboratório indisponível: ' . $e->getMessage());
        }
        $this->service = new Os_compromisso_service([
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

    /** Marca datas usadas fora do fluxo padrão (rollback com dia cheio). */
    private function registrarDatas(string ...$datas): void
    {
        foreach ($datas as $d) {
            $this->diasUsados[] = $d;
        }
    }

    private function capacidade(int $valor): void
    {
        if ((int) $this->db->where('config', 'os_capacidade_diaria')->count_all_results('configuracoes') > 0) {
            $this->db->update('configuracoes', ['valor' => (string) $valor], ['config' => 'os_capacidade_diaria']);
        } else {
            $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => (string) $valor]);
        }
    }

    /** @return array<string,mixed> */
    private function criarOs(string $dia, bool $urgente = false): array
    {
        $this->diasUsados[] = $dia;
        $r = $this->service->criarOsComCompromisso([
            'dataInicial' => self::HOJE, 'dataFinal' => null, 'dataEntrega' => null,
            'clientes_id' => $this->clienteId, 'usuarios_id' => $this->tecnicoId,
            'descricaoProduto' => 'TESTE_SCC_EDICAO', 'defeito' => 'fixture do clone',
            'status' => 'Aberto', 'faturado' => 0, 'garantia_retorno' => 0, 'garantia_modelo' => 'por_item',
        ], ['data' => $dia, 'etapa' => 'diagnostico', 'urgente' => $urgente, 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($r['ok'], 'fixture falhou: ' . ($r['mensagem'] ?? ''));
        $this->osIds[] = (int) $r['os_id'];

        return $r;
    }

    /**
     * Executa o contrato do controller: lock externo -> trans_begin -> bloqueio
     * da linha -> callback do serviço -> commit -> liberação.
     *
     * @param  callable(Os_compromisso_service):array<string,mixed>  $acao
     * @return array<string,mixed>
     */
    private function fluxoEdicao(array $datas, int $idOs, callable $acao): array
    {
        // Toda data tocada pela edição (inclusive a NOVA de uma renegociação)
        // ganha uma linha de controle; o teardown só consegue limpá-la se ela
        // estiver registrada aqui.
        foreach ($datas as $dia) {
            $this->diasUsados[] = $dia;
        }
        $preparo = $this->service->prepararEdicaoOs($datas, $idOs);
        $this->assertTrue($preparo['ok'], (string) ($preparo['mensagem'] ?? ''));

        $this->db->trans_begin();
        $this->assertTrue($this->db->trans_active(), 'a transação externa deveria estar ativa');
        $bloqueado = $this->service->bloquearEdicaoOs($datas);
        if (! $bloqueado) {
            $this->db->trans_rollback();
            $this->service->encerrarEdicaoOs();
            $this->fail('bloquearEdicaoOs falhou');
        }

        $resultado = $acao($this->service);
        if (! ($resultado['ok'] ?? false)) {
            $this->db->trans_rollback();
            $this->service->encerrarEdicaoOs();

            return $resultado + ['commit' => false];
        }
        $status = $this->db->trans_status();
        if ($status === false) {
            $this->db->trans_rollback();
            $this->service->encerrarEdicaoOs();

            return ['ok' => false, 'codigo' => 'falha_transacional', 'commit' => false];
        }
        $this->db->trans_commit();
        $this->service->encerrarEdicaoOs();

        return $resultado + ['commit' => true];
    }

    private function lockLivre(string $dia, int $idOs): bool
    {
        $nomes = Os_compromisso_service::chavesLock([$dia], $idOs);
        foreach ($nomes as $nome) {
            $livre = (int) $this->db->query('SELECT IS_FREE_LOCK(' . $this->db->escape($nome) . ') AS livre')->row()->livre;
            if ($livre !== 1) {
                return false;
            }
        }

        return true;
    }

    public function testEdicaoMesmaDataPreservaPromessaELiberaLock(): void
    {
        $dia = '2028-09-04';
        $os = $this->criarOs($dia);
        $id = (int) $os['os_id'];
        $antes = $this->service->compromissoAtivo($id);

        $r = $this->fluxoEdicao([$dia], $id, fn ($s) => $s->garantirCompromisso($id, ['data' => $dia, 'etapa' => 'diagnostico', 'usuarios_id' => $this->tecnicoId]));
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['commit']);
        $this->assertSame('preservado', $r['codigo']);
        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame((int) $antes['id'], (int) $depois['id']);
        $this->assertSame($dia, $depois['data_comprometida']);
        $this->assertSame(1, $this->service->disponibilidade($dia)['ocupacao']);
        // lock realmente liberado após o commit
        $this->assertTrue($this->lockLivre($dia, $id), 'lock advisory permaneceu preso');
    }

    public function testRenegociacaoConfirmadaAtonomaNaTransacaoDaOs(): void
    {
        $antiga = '2028-09-11';
        $nova = '2028-09-18';
        $os = $this->criarOs($antiga);
        $id = (int) $os['os_id'];
        $antes = $this->service->compromissoAtivo($id);

        $r = $this->fluxoEdicao([$antiga, $nova], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $nova,
            'etapa' => 'diagnostico',
            'motivo' => 'Aguardando peças',
            'acordo_cliente' => 1,
            'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertTrue($r['commit']);
        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame($nova, $depois['data_comprometida']);
        $this->assertNotSame((int) $antes['id'], (int) $depois['id']);
        // data histórica continua consultável e a vaga antiga foi liberada
        $this->assertSame('renegociado', $this->service->compromissosDaOs($id)[0]['estado']);
        $this->assertSame($antiga, $this->service->compromissosDaOs($id)[0]['data_comprometida']);
        $this->assertSame(0, $this->service->disponibilidade($antiga)['ocupacao']);
        $this->assertSame(1, $this->service->disponibilidade($nova)['ocupacao']);
        $this->assertTrue($this->lockLivre($antiga, $id));
        $this->assertTrue($this->lockLivre($nova, $id));
    }

    /**
     * HOM-16 §4 (regressão encontrada no navegador): o controller de edição chama
     * `garantirCompromisso()`, não `renegociar()` diretamente. Se o repasse perder a
     * trilha declarada no modal, a renegociação é gravada sem tipo, canal, situação e
     * justificativa — o registro incompleto que a homologação vedou. As demais
     * assinaturas de `renegociar()` cobrem a regra; esta cobre o caminho da tela.
     */
    public function testEdicaoPeloControllerPreservaTrilhaDeNegociacaoNoHistorico(): void
    {
        $antiga = '2028-09-11';
        $nova = '2028-09-18';
        $os = $this->criarOs($antiga);
        $id = (int) $os['os_id'];

        $r = $this->fluxoEdicao([$antiga, $nova], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $nova,
            'etapa' => 'diagnostico',
            'motivo' => 'Necessidade de peça',
            'acordo_cliente' => 1,
            'tipo' => 'renegociacao',
            'canal' => 'whatsapp',
            'situacao' => 'cliente_concordou',
            'declaracao' => 'Cliente aceitou o novo prazo por WhatsApp.',
            'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));

        $trilha = $this->trilhaDaOs($id);
        $this->assertNotSame([], $trilha, 'nenhum histórico de negociação foi gravado');
        $nova_linha = null;
        foreach ($trilha as $linha) {
            if ((string) $linha['data_nova'] === $nova) {
                $nova_linha = $linha;
                break;
            }
        }
        $this->assertNotNull($nova_linha, 'nenhuma transição registra a nova promessa');
        $this->assertSame('renegociacao', (string) $nova_linha['tipo_alteracao']);
        $this->assertSame('whatsapp', (string) $nova_linha['canal']);
        $this->assertSame('cliente_concordou', (string) $nova_linha['situacao_negociacao']);
        $this->assertStringContainsString('WhatsApp', (string) $nova_linha['justificativa']);
        // §6: nada é publicado ao cliente nesta versão.
        $this->assertSame(0, (int) $nova_linha['visivel_cliente']);
        $this->assertNull($nova_linha['aprovacao_cliente_em'], 'aprovação digital do cliente não é presumida');
    }

    /** @return list<array<string,mixed>> transições da OS com as colunas da trilha */
    private function trilhaDaOs(int $idOs): array
    {
        $q = $this->service->getDB()->query(
            'SELECT evento, tipo_alteracao, canal, situacao_negociacao, justificativa,'
            . ' acordo_cliente, data_anterior, data_nova, visivel_cliente, aprovacao_cliente_em'
            . ' FROM os_compromisso_historico WHERE os_id = ' . $idOs . ' ORDER BY id'
        );

        return $q ? $q->result_array() : [];
    }

    /**
     * HOM-16-R1: o que bloqueia é a AUSÊNCIA de fidelidade (nenhuma situação
     * declarada), não a ausência de aceite. A recusa continua não gravando nada e
     * liberando os locks — a integridade do caminho de erro é a mesma certificada em
     * H06/H08; o que mudou é o código/motivo da recusa.
     */
    public function testRenegociacaoSemSituacaoNaoTocaPromessaELockSaiLivre(): void
    {
        $antiga = '2028-09-25';
        $nova = '2028-10-02';
        $os = $this->criarOs($antiga);
        $id = (int) $os['os_id'];
        $antes = $this->service->compromissoAtivo($id);

        $r = $this->fluxoEdicao([$antiga, $nova], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $nova, 'etapa' => 'diagnostico', 'acordo_cliente' => 0, 'motivo' => 'tentativa',
            'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertFalse($r['ok']);
        $this->assertSame('situacao_obrigatoria', $r['codigo']);
        $this->assertFalse($r['commit']);
        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame((int) $antes['id'], (int) $depois['id']);
        $this->assertSame($antiga, $depois['data_comprometida']);
        $this->assertSame(0, $this->service->disponibilidade($nova)['ocupacao']);
        $this->assertTrue($this->lockLivre($antiga, $id), 'lock externo vazou no caminho de erro');
    }

    /**
     * HOM-16-R1 (diretriz do proprietário): com situação SEM aceite declarada, a data
     * OPERACIONAL muda — a oficina não fica parada esperando o cliente — e o que fica
     * registrado é exatamente a verdade: linha encerrada com acordo 0, trilha com a
     * situação, vaga antiga liberada, nova reserva feita, um só POST.
     */
    public function testRenegociacaoOperacionalSemAcordoMudaDataESemCreditoFicticio(): void
    {
        $antiga = '2028-09-25';
        $nova = '2028-10-02';
        $os = $this->criarOs($antiga);
        $id = (int) $os['os_id'];

        $r = $this->fluxoEdicao([$antiga, $nova], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $nova,
            'etapa' => 'diagnostico',
            'motivo' => 'Necessidade de peça',
            'acordo_cliente' => '',
            'situacao' => 'aguardando_confirmacao',
            'canal' => 'whatsapp',
            'tipo' => 'renegociacao',
            'declaracao' => 'Cliente avisado por WhatsApp; ainda sem resposta.',
            'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertTrue($r['commit']);

        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame($nova, $depois['data_comprometida']);
        $this->assertSame(1, $this->service->disponibilidade($nova)['ocupacao']);
        $this->assertSame(0, $this->service->disponibilidade($antiga)['ocupacao']);

        // R21: sem aceite NÃO pode haver crédito de renegociação tempestiva. A linha
        // encerrada fica com acordo 0 (nunca 1 herdado) e a fórmula a lê como
        // vencido_sem_resposta com tempestividade operacional sem acordo.
        $encerrada = $this->service->compromissosDaOs($id)[0] ?? null;
        $this->assertIsArray($encerrada);
        $this->assertSame('renegociado', (string) $encerrada['estado']);
        $this->assertSame(0, (int) $encerrada['acordo_cliente'], 'alteração unilateral não pode parecer acordo');
        $qualidade = Os_compromisso_qualidade::classificar($encerrada, '2028-09-28');
        $this->assertSame('vencido_sem_resposta', $qualidade['balde']);
        $this->assertFalse($qualidade['confiavel'], 'radar não dá crédito fictício');

        $trilha = $this->trilhaDaOs($id);
        $linha = null;
        foreach ($trilha as $t) {
            if ((string) $t['data_nova'] === $nova) {
                $linha = $t;
                break;
            }
        }
        $this->assertIsArray($linha, 'nenhuma trilha de renegociação foi gravada');
        $this->assertSame('aguardando_confirmacao', (string) $linha['situacao_negociacao']);
        $this->assertSame('whatsapp', (string) $linha['canal']);
        $this->assertSame(0, (int) $linha['acordo_cliente']);
        $this->assertTrue($this->lockLivre($antiga, $id));
        $this->assertTrue($this->lockLivre($nova, $id));
    }

    public function testDiaCheioRollbackCompletoDaEdicao(): void
    {
        // T36: a OS tenta entrar em dia cuja última vaga já foi tomada POR OUTRA OS;
        // o rollback externo deve desfazer também qualquer escrita da própria OS.
        $dia = '2028-10-09';
        $this->capacidade(1);
        $dono = $this->criarOs($dia);
        $tentativa = $this->criarOs('2028-10-16');
        $idTent = (int) $tentativa['os_id'];
        $original = $this->service->compromissoAtivo($idTent);

        $r = $this->fluxoEdicao([(string) $original['data_comprometida'], $dia], $idTent, function ($s) use ($idTent, $dia) {
            // simula a OS editando a OS (dataFinal) e depois pedindo o dia cheio
            $s->getDB()->update('os', ['dataFinal' => '2028-10-20'], ['idOs' => $idTent]);
            // mover promessa vigente exige acordo; a recusa aqui vem da CAPACIDADE, não do acordo
            $res = $s->garantirCompromisso($idTent, [
                'data' => $dia,
                'etapa' => 'diagnostico',
                'acordo_cliente' => 1,
                'motivo' => 'teste de rollback',
                'usuarios_id' => $this->tecnicoId,
            ]);
            if (! ($res['ok'] ?? false)) {
                return $res;
            }
            // se houvesse sucesso, o os.dataFinal deveria acompanhar o commit
            return $res;
        });
        $this->assertFalse($r['ok']);
        $this->assertSame('sem_capacidade', $r['codigo']);
        $this->assertFalse($r['commit']);
        $this->assertSame($original['data_comprometida'], $this->service->compromissoAtivo($idTent)['data_comprometida']);
        $os = $this->db->query('SELECT dataFinal FROM os WHERE idOs=' . $idTent)->row();
        // §5/§7: `dataFinal` é projeção da promessa canônica, então a OS já não tem a
        // coluna nula — ela carrega a própria promessa (2028-10-16). O que este teste
        // precisa provar é que o ROLLBACK desfez a escrita não confirmada: a data
        // gravada dentro da transação abortada (2028-10-20) não pode ter sobrevivido.
        $this->assertSame((string) $original['data_comprometida'], $os->dataFinal,
            'rollback não desfez a escrita da OS (projeção deve voltar à promessa vigente)');
        $this->assertSame(1, $this->service->disponibilidade($dia)['ocupacao'], 'capacidade do dono preservada');
        $this->assertSame(1, $this->service->disponibilidade($dia)['registrados']);
    }

    public function testFinalizadoLiberaVagaNaMesmaTransacao(): void
    {
        $dia = '2028-10-23';
        $os = $this->criarOs($dia);
        $id = (int) $os['os_id'];
        $this->db->query('UPDATE os SET status = \'Finalizado\' WHERE idOs=' . $id);

        $r = $this->fluxoEdicao([$dia], $id, fn ($s) => $s->aplicarTransicaoDeStatus($id, 'Em Andamento', 'Finalizado', ['usuarios_id' => $this->tecnicoId]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertTrue($r['commit']);
        $this->assertSame(0, $this->service->disponibilidade($dia)['ocupacao']);
        $linha = $this->service->compromissosDaOs($id)[0];
        $this->assertSame('cumprido', $linha['estado']);
        $this->assertSame(self::HOJE, $linha['data_efetiva']);
        $this->assertSame(1, (int) $linha['verificado']);
    }

    public function testEntregueLiberaVagaSemProvarConclusaoTecnica(): void
    {
        $dia = '2028-10-30';
        $os = $this->criarOs($dia);
        $id = (int) $os['os_id'];

        $r = $this->fluxoEdicao([$dia], $id, fn ($s) => $s->aplicarTransicaoDeStatus($id, 'Orçamento', 'Entregue', [
            'usuarios_id' => $this->tecnicoId,
            'data_entrega' => self::HOJE,
        ]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertFalse($r['provou_qualidade']);
        $this->assertSame(0, $this->service->disponibilidade($dia)['ocupacao']);
        $linha = $this->service->compromissosDaOs($id)[0];
        $this->assertSame('cumprido', $linha['estado']);
        $this->assertNull($linha['data_efetiva'], 'retirada física não pode inventar data técnica');
        $this->assertSame(0, (int) $linha['verificado'], 'linha de retirada fora dos indicadores');
        $osRow = $this->db->query('SELECT dataEntrega FROM os WHERE idOs=' . $id)->row();
        $this->assertNull($osRow->dataEntrega, 'o serviço não escreve dataEntrega (pertence ao fluxo de entrega)');
    }

    public function testFaturadoMantemCompromissoAtivo(): void
    {
        $dia = '2028-11-06';
        $os = $this->criarOs($dia);
        $id = (int) $os['os_id'];
        $antes = $this->service->compromissoAtivo($id);

        $r = $this->fluxoEdicao([$dia], $id, fn ($s) => $s->aplicarTransicaoDeStatus($id, 'Finalizado', 'Faturado', ['usuarios_id' => $this->tecnicoId]));
        $this->assertTrue($r['ok']);
        $this->assertSame('preservado', $r['codigo']);
        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame((int) $antes['id'], (int) $depois['id']);
        $this->assertSame('ativo', $depois['estado']);
        $this->assertSame(1, $this->service->disponibilidade($dia)['ocupacao']);
    }

    public function testUrgenciaSemDataNaoDeslocaPromessa(): void
    {
        $dia = '2028-11-13';
        $os = $this->criarOs($dia);
        $id = (int) $os['os_id'];
        $antes = $this->service->compromissoAtivo($id);

        $r = $this->fluxoEdicao([$dia], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $dia, 'etapa' => (string) $antes['etapa'], 'urgente' => true, 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertSame('atualizado', $r['codigo']);
        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame((int) $antes['id'], (int) $depois['id']);
        $this->assertSame($dia, $depois['data_comprometida']);
        $this->assertSame('urgente', $depois['urgencia']);
        $this->assertSame(1, (int) $this->db->query('SELECT urgente FROM os WHERE idOs=' . $id)->row()->urgente);
    }

    public function testResumoDoDiaCompilaNumerosReais(): void
    {
        $dia = '2028-12-11';
        $a = $this->criarOs($dia);
        $b = $this->criarOs($dia, true);
        // um vencido sem resposta: promete no passado regulado, não resolve
        $v = $this->criarOs('2028-12-04');
        $this->db->query('UPDATE os_compromissos SET data_comprometida = \'2027-12-20\' WHERE os_id = ' . (int) $v['os_id']);
        $this->diasUsados[] = '2027-12-20';
        $this->capacidade(3);

        $r = $this->service->resumoDoDia($dia);
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertTrue($r['dia_util']);
        $this->assertSame(3, $r['capacidade']);
        $this->assertSame(2, $r['programado']);
        $this->assertSame(1, $r['urgentes']);
        $this->assertSame(2, $r['ocupacao']);
        $this->assertSame(1, $r['vagas']);
        $this->assertGreaterThanOrEqual(1, $r['vencidos']);
        $this->assertGreaterThanOrEqual(3, $r['pendentes_resposta'], '2 do dia + vencido(s) aguardando resposta');
        // contagens vêm do banco, não de fixture em memória
        $this->assertSame($r['programado'], (int) $this->db->where('data_comprometida', $dia)->where('estado', 'ativo')->count_all_results('os_compromissos'));
        unset($a, $b);
    }

    public function testResumoDeFimDeSemanaNaoInventaVagas(): void
    {
        $sabado = '2028-12-09';
        $this->capacidade(3);
        $r = $this->service->resumoDoDia($sabado);
        $this->assertTrue($r['ok']);
        $this->assertFalse($r['dia_util']);
        $this->assertSame(0, $r['programado']);
        $this->assertSame(0, $r['vagas'], 'fim de semana não tem reserva normal');
        $this->assertFalse((bool) $r['capacidade_valida'], 'capacidade não se aplica ao dia');
        $this->assertSame(3, $r['capacidade'], 'a capacidade configurada continua sendo a do admin');
    }

    public function testResumoComCapacidadeInvalidaNaoDivulgaVagasFicticias(): void
    {
        $dia = '2029-01-08';
        $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
        try {
            $r = $this->service->resumoDoDia($dia);
            $this->assertTrue($r['ok']);
            $this->assertTrue($r['dia_util']);
            $this->assertFalse((bool) $r['capacidade_valida']);
            $this->assertSame(0, $r['vagas']);
        } finally {
            $this->capacidade(3);
        }
    }

    public function testResumoDataInvalidaRecusa(): void
    {
        $r = $this->service->resumoDoDia('ontem');
        $this->assertFalse($r['ok']);
        $this->assertSame('data_invalida', $r['codigo']);
    }

    public function testLegadoSemCompromissoGanhaPrimeiraPromessaSemAcordo(): void
    {
        // OS histórica sem compromisso estruturado: registrar a primeira promessa é
        // regularização, e NÃO pode exigir acordo do cliente (F03).
        $id = $this->criarOs('2028-11-20')['os_id'];
        $this->db->query('DELETE FROM os_compromissos WHERE os_id=' . $id);
        $this->db->query('DELETE FROM os_compromisso_historico WHERE os_id=' . $id);
        $this->db->query('UPDATE os SET dataFinal = \'2028-11-27\' WHERE idOs=' . $id);
        $novo = '2028-12-04';

        $r = $this->fluxoEdicao([$novo], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $novo, 'etapa' => 'conserto', 'urgente' => false, 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertSame('reservado', $r['codigo']);
        $c = $this->service->compromissoAtivo($id);
        $this->assertSame($novo, $c['data_comprometida']);
        $os = $this->db->query('SELECT dataFinal FROM os WHERE idOs=' . $id)->row();
        $this->assertSame('2028-11-27', (string) $os->dataFinal, 'promessa não pode sobrescrever dataFinal legado');
    }

    /**
     * R06 — a resposta do cliente pode chegar DEPOIS de a data operacional já ter sido
     * movida sem aceite. confirmacao_posterior deve: gravar o aceite com a data/hora
     * REAIS do registro, manter a MESMA data, criar uma única transição, liberar os
     * locks e tocar apenas a linha vigente. A recusa posterior é registrada com a mesma
     * fidelidade (acordo 0) e a inconsistência (dizer "não concordou" marcando acordo)
     * é recusada. `aprovacao_cliente_em` continua intocável (aprovação digital é
     * integração futura, fora do escopo desta missão).
     */
    public function testConfirmacaoPosteriorSemMudarPrazoEComHoraReal(): void
    {
        $antiga = '2028-12-11';
        $nova = '2028-12-18';
        $os = $this->criarOs($antiga);
        $id = (int) $os['os_id'];

        // primeiro: movimenta a data com situação pendente (sem aceite)
        $r1 = $this->fluxoEdicao([$antiga, $nova], $id, fn ($s) => $s->garantirCompromisso($id, [
            'data' => $nova, 'etapa' => 'diagnostico', 'motivo' => 'peça', 'situacao' => 'aguardando_confirmacao',
            'canal' => 'whatsapp', 'tipo' => 'renegociacao', 'declaracao' => 'Avisado; sem resposta.',
            'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r1['ok'], (string) ($r1['mensagem'] ?? ''));
        $vigente = $this->service->compromissoAtivo($id);
        $this->assertSame($nova, $vigente['data_comprometida']);
        $this->assertNotSame(1, (int) ($vigente['acordo_cliente'] ?? 0));

        $linhasAntes = count($this->service->compromissosDaOs($id));

        // depois: o cliente responde SIM, sem nova alteração de prazo
        $r2 = $this->fluxoEdicao([$nova], $id, fn ($s) => $s->confirmarNegociacao($id, [
            'acordo_cliente' => 1, 'situacao' => 'cliente_concordou', 'canal' => 'telefone',
            'declaracao' => 'Cliente confirmou por telefone depois da mudança.', 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r2['ok'], (string) ($r2['mensagem'] ?? ''));
        $this->assertSame('confirmacao_registrada', $r2['codigo']);

        $depois = $this->service->compromissoAtivo($id);
        $this->assertSame((int) $vigente['id'], (int) $depois['id'], 'confirmação não pode criar nova linha');
        $this->assertSame($nova, $depois['data_comprometida'], 'confirmação não pode mover prazo');
        $this->assertSame(1, (int) $depois['acordo_cliente']);
        $this->assertSame($linhasAntes, count($this->service->compromissosDaOs($id)));

        $tr = $this->db->query('SELECT evento, criado_em, acordo_cliente, data_nova, situacao_negociacao FROM os_compromisso_historico WHERE compromisso_id=' . (int) $depois['id'] . ' AND evento=\'confirmacao_cliente\'')->result_array();
        $this->assertCount(1, $tr, 'exatamente uma transição de confirmação');
        $this->assertSame($nova, (string) $tr[0]['data_nova']);
        $this->assertSame(1, (int) $tr[0]['acordo_cliente']);
        $this->assertSame('cliente_concordou', (string) $tr[0]['situacao_negociacao']);
        // hora REAL do REGISTRO: o serviço carimba o próprio instante (relógio injetado
        // do harness = 2027-12-27 12:00:00) — nunca herda a data prometida nem a
        // antecedência do contato. Aqui o prazo é 2028-12-18, e criado_em tem que ser o
        // momento do registro, provando que a confirmação não é retroativa.
        $criado = (string) $tr[0]['criado_em'];
        $this->assertSame('2027-12-27 12:00:00', $criado, 'criado_em deve ser o instante real do registro');
        $this->assertNotSame(substr($nova, 0, 10) . ' 00:00:00', $criado, 'confirmação não pode ser carimbada com a data prometida');

        // recusa posterior é fato e não vira aceite
        $r3 = $this->fluxoEdicao([$nova], $id, fn ($s) => $s->confirmarNegociacao($id, [
            'acordo_cliente' => 0, 'situacao' => 'cliente_nao_concordou', 'canal' => 'telefone',
            'declaracao' => 'Cliente recusou o novo prazo.', 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($r3['ok'], (string) ($r3['mensagem'] ?? ''));
        $this->assertSame('resposta_registrada', $r3['codigo']);

        // inconsistência declarada é recusada (acordo 1 + situação de recusa)
        $r4 = $this->fluxoEdicao([$nova], $id, fn ($s) => $s->confirmarNegociacao($id, [
            'acordo_cliente' => 1, 'situacao' => 'cliente_nao_concordou', 'canal' => 'telefone',
            'declaracao' => 'declarou discordância marcando aceite.', 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertFalse($r4['ok']);
        $this->assertSame('acordo_inconsistente', $r4['codigo']);
        $this->assertFalse($r4['commit']);

        $this->assertTrue($this->lockLivre($nova, $id));
    }
}
