<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'libraries/Os_compromisso_qualidade.php';

use PHPUnit\Framework\TestCase;

/**
 * HOM-20/21/22 no MySQL do clone descartável.
 *
 * A homologação manual do proprietário provou que testar serviço isolado não certify a
 * tela: a missão anterior tinha `confirmarNegociacao()` verde em laboratório e mesmo
 * assim o operador não encontrava o caminho. Este teste vai um degrau além do serviço e
 * afirma o CONTRATO DE LEITURA que a superfície consume:
 *  - a trilha rica persistida vira uma negociação com identidade (T01/T02/T03);
 *  - o mesmo movimento não aparece duas vezes (T04/T05/T06/T07);
 *  - atualizar é acréscimo auditável, nunca sobrescrita (T08–T11);
 *  - nada se move: nem prazo, nem vaga, nem equipamento (T16/T17/T22);
 *  - a proposta superada recebe sua própria resposta, sem crédito fictício no Radar
 *    e sem contaminação temporal (T14/T15/T18/T19);
 *  - posse é verificada antes de escrever (T20).
 *
 * Só opera sobre OS sintéticas criadas pelo próprio serviço.
 */
final class OsCompromissoNegociacaoDbTest extends TestCase
{
    private const HOJE = '2027-12-27';

    /** @var object|null */
    private $db;

    private ?Os_compromisso_service $service = null;

    /** @var list<int> */
    private array $osIds = [];

    /** @var list<int> */
    private array $equipamentoIds = [];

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
            $this->db->query('DELETE FROM produtos_os WHERE os_id IN (' . $ids . ')');
            $this->db->query('DELETE FROM servicos_os WHERE os_id IN (' . $ids . ')');
            if ($this->equipamentoIds !== []) {
                $equipamentos = implode(',', array_map('intval', $this->equipamentoIds));
                $this->db->query('DELETE FROM equipamentos_os WHERE os_id IN (' . $ids . ') AND equipamentos_id IN (' . $equipamentos . ')');
                $this->db->query('DELETE FROM equipamentos WHERE idEquipamentos IN (' . $equipamentos . ')');
                $this->equipamentoIds = [];
            }
            $this->db->query('DELETE FROM os WHERE idOs IN (' . $ids . ')');
            $this->osIds = [];
        }
        foreach (array_unique($this->diasUsados) as $dia) {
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
            'descricaoProduto' => 'TESTE_CHC_NEGOCIACAO', 'defeito' => 'fixture do clone',
            'status' => 'Aberto', 'faturado' => 0, 'garantia_retorno' => 0, 'garantia_modelo' => 'por_item',
        ], ['data' => $dia, 'etapa' => 'diagnostico', 'urgente' => $urgente, 'usuarios_id' => $this->tecnicoId]);
        $this->assertTrue($r['ok'], 'fixture falhou: ' . ($r['mensagem'] ?? ''));
        $this->osIds[] = (int) $r['os_id'];

        return $r;
    }

    /**
     * Renegociação pelo contrato do controller (lock -> transação -> serviço -> commit).
     *
     * @return array<string,mixed>
     */
    private function negociar(int $idOs, string $nova, array $trilha): array
    {
        $this->diasUsados[] = $nova;
        $ativa = $this->service->compromissoAtivo($idOs);
        $datas = array_values(array_unique([(string) $ativa['data_comprometida'], $nova]));

        return $this->fluxoEdicao($datas, $idOs, fn ($s) => $s->negociar($idOs, $trilha + [
            'data' => $nova, 'etapa' => 'diagnostico', 'usuarios_id' => $this->tecnicoId,
        ]));
    }

    /** @return array<string,mixed> */
    private function fluxoEdicao(array $datas, int $idOs, callable $acao): array
    {
        foreach ($datas as $dia) {
            $this->diasUsados[] = $dia;
        }
        $preparo = $this->service->prepararEdicaoOs($datas, $idOs);
        $this->assertTrue($preparo['ok'], (string) ($preparo['mensagem'] ?? ''));

        $this->db->trans_begin();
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
        if ($this->db->trans_status() === false) {
            $this->db->trans_rollback();
            $this->service->encerrarEdicaoOs();

            return ['ok' => false, 'codigo' => 'falha_transacional', 'commit' => false];
        }
        $this->db->trans_commit();
        $this->service->encerrarEdicaoOs();

        return $resultado + ['commit' => true];
    }

    /** Atualização de negociação fora do fluxo de edição da OS (rota própria). */
    private function atualizar(int $compromissoId, array $entrada): array
    {
        $linha = $this->db->query('SELECT os_id, data_comprometida FROM os_compromissos WHERE id=' . (int) $compromissoId)->row();
        $this->assertTrue(is_object($linha), 'negociação inexistente no fixture');
        $this->diasUsados[] = (string) $linha->data_comprometida;

        return $this->service->atualizarNegociacao($compromissoId, $entrada + [
            'os_id' => (int) $linha->os_id,
            'usuarios_id' => $this->tecnicoId,
        ]);
    }

    /** @return array<string,mixed>|null */
    private function negociacaoDe(int $compromissoId): ?array
    {
        return $this->service->negociacao($compromissoId);
    }

    /** @return list<array<string,mixed>> */
    private function trilhaSql(int $osId): array
    {
        $q = $this->db->query('SELECT id, compromisso_id, evento, tipo_alteracao, canal, situacao_negociacao, justificativa,'
            . ' acordo_cliente, data_anterior, data_nova, criado_em, usuarios_id, visivel_cliente'
            . ' FROM os_compromisso_historico WHERE os_id=' . (int) $osId . ' ORDER BY id');

        return $q ? $q->result_array() : [];
    }

    private function marcarEquipamento(int $osId, string $serial): void
    {
        // T22: equipamento inteiramente sintético do clone, criado para esta OS.
        // Não reutilizar nem editar uma linha da seed compartilhada.
        $this->db->insert('equipamentos', [
            'equipamento' => 'FIXTURE HOM22 ' . $osId,
            'num_serie' => $serial,
            'descricao' => 'fixture descartável da negociação',
            'clientes_id' => $this->clienteId,
        ]);
        $id = (int) $this->db->insert_id();
        $this->equipamentoIds[] = $id;
        $this->db->insert('equipamentos_os', ['os_id' => $osId, 'equipamentos_id' => $id]);
    }

    // ------------------------------------------------- T01/T02/T03 — consulta --

    /**
     * T01+T02+T03: duas negociações distintas da mesma OS, cada uma consultável pelo
     * próprio id, com os dados originais completos — sem formulário vazio e sem repetir
     * a mais recente em todas.
     */
    public function testConsultaDevolveCadaNegociacaoComSuaTrilhaIntegral(): void
    {
        $os = $this->criarOs('2028-03-01', true);
        $id = (int) $os['os_id'];
        $primeira = (int) $this->service->compromissoAtivo($id)['id'];

        $r1 = $this->negociar($id, '2028-03-10', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'cliente_concordou', 'declaracao' => 'Cliente aceitou 10/03 por WhatsApp.',
            'acordo_cliente' => 1,
        ]);
        $this->assertTrue($r1['ok'], (string) ($r1['mensagem'] ?? ''));
        $segunda = (int) $this->service->compromissoAtivo($id)['id'];

        $r2 = $this->negociar($id, '2028-03-20', [
            'motivo' => 'Atraso de fornecedor', 'tipo' => 'renegociacao', 'canal' => 'telefone',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Liguei, cliente ainda não respondeu.',
        ]);
        $this->assertTrue($r2['ok'], (string) ($r2['mensagem'] ?? ''));
        $terceira = (int) $this->service->compromissoAtivo($id)['id'];

        $n2 = $this->negociacaoDe($segunda);
        $n3 = $this->negociacaoDe($terceira);
        $this->assertNotNull($n2, 'T01: negociação intermediária precisa ser consultável');
        $this->assertNotNull($n3);

        // T02 — dados originais daquela negociação, não os da vigente.
        $this->assertSame('2028-03-10', (string) $n2['promessa_atual']);
        $this->assertSame('2028-03-01', (string) $n2['promessa_anterior'], 'T05: data anterior correta');
        $this->assertSame('whatsapp', (string) $n2['canal']);
        $this->assertSame('cliente_concordou', (string) $n2['situacao_atual']);
        $this->assertSame('Cliente aceitou 10/03 por WhatsApp.', (string) $n2['justificativa'], 'T04: justificativa integral');
        $this->assertSame('Necessidade de peça', (string) $n2['motivo']);

        $this->assertSame('2028-03-20', (string) $n3['promessa_atual']);
        $this->assertSame('2028-03-10', (string) $n3['promessa_anterior']);
        $this->assertSame('telefone', (string) $n3['canal'], 'T06: canal próprio de cada registro');
        $this->assertSame('aguardando_confirmacao', (string) $n3['situacao_atual']);
        $this->assertNotSame((string) $n2['canal'], (string) $n3['canal'], 'T03: registros não podem colapsar no mesmo conteúdo');

        // identidade persistente vinculada à OS
        $this->assertSame($id, (int) $n3['os_id']);
        $this->assertSame($segunda, (int) $n2['id']);

        // T24-correlato: consultar não escreve
        $antes = $this->trilhaSql($id);
        $this->service->negociacao($segunda);
        $this->service->negociacoesDaOs($id);
        $this->service->linhaDoTempo($id);
        $this->assertSame($antes, $this->trilhaSql($id), 'T01/T12: ler não pode gravar nada na trilha');
        $this->assertSame('2028-03-20', (string) $this->service->compromissoAtivo($id)['data_comprometida'], 'ler não move prazo');

        // T20 — id inexistente devolve null, nunca a mais recente
        $this->assertNull($this->negociacaoDe(999999999));
        $this->assertNull($this->service->negociacao(0));
    }

    // ----------------------------------------- T04..T07 — linha do tempo --

    /**
     * T04+T05+T06+T07: o movimento aparece UMA vez, inteiro, e a aceitação se distingue
     * da pendência. O defeito homologado era exatamente o par genérico e desconexo.
     */
    public function testLinhaDoTempoAgrupaOMovimentoEODistingueDaPendencia(): void
    {
        $os = $this->criarOs('2028-05-01', true);
        $id = (int) $os['os_id'];

        $r1 = $this->negociar($id, '2028-05-08', [
            'motivo' => 'Solicitação do cliente', 'tipo' => 'renegociacao', 'canal' => 'email',
            'situacao' => 'cliente_concordou', 'declaracao' => 'Cliente pediu para empurrar uma semana.',
            'acordo_cliente' => 1,
        ]);
        $this->assertTrue($r1['ok']);
        $aceita = (int) $this->service->compromissoAtivo($id)['id'];

        $r2 = $this->negociar($id, '2028-05-15', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Avisado, sem resposta até agora.',
        ]);
        $this->assertTrue($r2['ok']);

        $eventos = $this->service->linhaDoTempo($id);
        $renegociacoes = array_values(array_filter($eventos, static fn (array $e): bool => (string) ($e['tipo'] ?? '') === 'renegociado'));

        // dois movimentos, não quatro (o par encerramento+criação de cada um)
        $this->assertCount(2, $renegociacoes, 'cada movimento deve aparecer uma única vez');
        $idsOrdem = array_map(static fn (array $e): int => (int) $e['compromisso_id'], $renegociacoes);
        $this->assertSame([$aceita, (int) $this->service->compromissoAtivo($id)['id']], $idsOrdem, 'ordem cronológica preservada');

        foreach ($renegociacoes as $evento) {
            $negociacao = $evento['negociacao'] ?? null;
            $this->assertIsArray($negociacao, 'T04: o evento precisa carregar a negociação');
            $this->assertNotSame('', (string) ($negociacao['justificativa'] ?? ''), 'T04: justificativa visível');
            $this->assertNotSame('', (string) ($negociacao['canal'] ?? ''), 'T06: canal visível');
            $this->assertNotSame('', (string) ($negociacao['promessa_anterior'] ?? ''), 'T05: data anterior');
            $this->assertNotSame('', (string) ($negociacao['promessa_atual'] ?? ''), 'T05: nova data');
            $this->assertMatchesRegularExpression('/Nova promessa: \d{2}\/\d{2}\/\d{4} \(em vez de \d{2}\/\d{2}\/\d{4}\)/', (string) $evento['rotulo']);
        }

        // T07: aceita ≠ pendente
        $porId = [];
        foreach ($renegociacoes as $evento) {
            $porId[(int) $evento['compromisso_id']] = $evento;
        }
        $this->assertSame('cliente_concordou', (string) $porId[$aceita]['negociacao']['situacao_atual']);
        $pendente = array_values(array_filter($porId, static fn (array $e): bool => (int) $e['compromisso_id'] !== $aceita));
        $this->assertNotSame('cliente_concordou', (string) $pendente[0]['negociacao']['situacao_atual']);
        $this->assertTrue((bool) $pendente[0]['negociacao']['possui_pendencia'], 'T07: pendência é identificável');
        $this->assertArrayHasKey('pendencia', $pendente[0], 'T07: o evento pendente traz o marcador');
        $this->assertArrayNotHasKey('pendencia', $porId[$aceita]);

        // a negociação vigente é marcada como tal
        $vigenteId = (int) $this->service->compromissoAtivo($id)['id'];
        $this->assertTrue((bool) $porId[$vigenteId]['negociacao']['vigente'], 'T07: promessa vigente identificada');

        // nenhum evento de negociação existe sem identidade
        foreach ($eventos as $evento) {
            if (isset($evento['negociacao'])) {
                $this->assertGreaterThan(0, (int) ($evento['negociacao']['id'] ?? 0), 'identidade persistente obrigatória');
            }
        }
    }

    // ------------------------------ T08/T15 — confirmação posterior correta --

    /**
     * T08 + T15: registrar a resposta numa proposta SUPERSEDADE documenta aquela proposta.
     * Não pode mover a data vigente nem ser atribuída à proposta mais recente — é a
     * lacuna que a missão anterior deixava (sempre escrevia na vigente).
     */
    public function testConfirmacaoTardiaDePropostaSuperadaNaoContaminaAVigente(): void
    {
        $os = $this->criarOs('2028-07-03', true);
        $id = (int) $os['os_id'];

        $this->negociar($id, '2028-07-10', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Avisado do dia 10, sem resposta.',
        ]);
        $superada = (int) $this->service->compromissoAtivo($id)['id'];

        $this->negociar($id, '2028-07-24', [
            'motivo' => 'Atraso de fornecedor', 'tipo' => 'renegociacao', 'canal' => 'telefone',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Nova proposta: dia 24.',
        ]);
        $vigente = (int) $this->service->compromissoAtivo($id)['id'];
        $this->assertNotSame($superada, $vigente);

        // linha do tempo: a superada está marcada como substituída
        $negociacoes = $this->service->negociacoesDaOs($id);
        $this->assertSame($vigente, (int) $negociacoes[$superada]['substituida_por'], 'T14: superação identificada');
        $vigenteAntes = $this->service->compromissoAtivo($id);
        $trilhaAntes = $this->trilhaSql($id);

        $r = $this->atualizar($superada, [
            'situacao' => 'cliente_concordou', 'canal' => 'whatsapp',
            'declaracao' => 'Cliente respondeu dois dias depois dizendo que o dia 10 teria funcionado.',
        ]);
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertSame('negociacao_atualizada', $r['codigo']);

        // T16/T17: nada se move
        $vigenteDepois = $this->service->compromissoAtivo($id);
        $this->assertSame((string) $vigenteAntes['data_comprometida'], (string) $vigenteDepois['data_comprometida'], 'T16: data operacional preservada');
        $this->assertSame((int) $vigenteAntes['id'], (int) $vigenteDepois['id']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS n FROM os_compromissos WHERE os_id=' . $id . ' AND estado=\'ativo\'')->row()->n, 'T17: segue um único ativo');
        $this->assertSame(1, $this->service->disponibilidade('2028-07-24')['ocupacao'], 'T17: vaga da vigente intacta');
        $this->assertSame(0, $this->service->disponibilidade('2028-07-10')['ocupacao'], 'T17: vaga da superada continua livre');

        // T15: o acordo foi NA SUPERADA, e a vigente permanece pendente
        $negociacoes = $this->service->negociacoesDaOs($id);
        $this->assertSame('cliente_concordou', (string) $negociacoes[$superada]['situacao_atual']);
        $this->assertSame(1, (int) $negociacoes[$superada]['acordo_cliente']);
        $this->assertSame('aguardando_confirmacao', (string) $negociacoes[$vigente]['situacao_atual'], 'T15: não pode ser atribuída à proposta mais recente');
        $this->assertNotSame(1, (int) ($negociacoes[$vigente]['acordo_cliente'] ?? 0), 'T15: acordo da vigente não foi tocado');

        // T19: hora real do registro, não retroativa à alteração original
        $trilha = $this->trilhaSql($id);
        $confirmacao = array_values(array_filter($trilha, static fn (array $l): bool => (string) $l['evento'] === 'confirmacao_cliente'));
        $this->assertCount(1, $confirmacao);
        $this->assertSame($superada, (int) $confirmacao[0]['compromisso_id'], 'T15: a atualização aponta para a negociação original');
        $this->assertSame(self::HOJE . ' 12:00:00', (string) $confirmacao[0]['criado_em'], 'T19: instante real do registro');
        $this->assertSame('2028-07-10', (string) $confirmacao[0]['data_anterior']);
        $this->assertSame('2028-07-10', (string) $confirmacao[0]['data_nova'], 'T16: confirmação não move a data');
        $this->assertSame('whatsapp', (string) $confirmacao[0]['canal']);
        $this->assertSame(0, (int) $confirmacao[0]['visivel_cliente'], '§10: nada é publicado ao cliente automaticamente');

        // T14: a trilha anterior inteira permanece (acréscimo, não substituição)
        $depois = $this->trilhaSql($id);
        $this->assertCount(count($trilhaAntes) + 1, $depois, 'T14: atualização acrescenta, nunca sobrescreve');
        foreach ($trilhaAntes as $i => $linhaVelha) {
            $this->assertSame($linhaVelha, $depois[$i], 'T14: registros de origem preservados');
        }
    }

    // ---------------------------- T09/T10/T11 — recusa, complemento, correção --

    /** T09: recusa posterior é fato e não vira aceite; T10: complemento não move data. */
    public function testRecusaEComplementoPreservamPrazoEAuditoria(): void
    {
        $os = $this->criarOs('2028-08-01', true);
        $id = (int) $os['os_id'];
        $this->negociar($id, '2028-08-11', [
            'motivo' => 'Complexidade técnica adicional', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Propus 11/08, aguardando.',
        ]);
        $alvo = (int) $this->service->compromissoAtivo($id)['id'];
        $promessaAntes = (string) $this->service->compromissoAtivo($id)['data_comprometida'];
        $linhasAntes = count($this->service->compromissosDaOs($id));

        $recusa = $this->atualizar($alvo, [
            'situacao' => 'cliente_nao_concordou', 'canal' => 'telefone',
            'declaracao' => 'Cliente recusou 11/08 e pediu para ver outra semana.',
        ]);
        $this->assertTrue($recusa['ok'], (string) ($recusa['mensagem'] ?? ''));
        $trilha = $this->trilhaSql($id);
        $recusaLinha = array_values(array_filter($trilha, static fn (array $l): bool => (string) $l['evento'] === 'recusa_cliente'));
        $this->assertCount(1, $recusaLinha);
        $this->assertSame(0, (int) $recusaLinha[0]['acordo_cliente'], 'T09: recusa nunca vira aceite');
        $this->assertNotSame(1, (int) $this->service->compromissoAtivo($id)['acordo_cliente'], 'T09: sem crédito de acordo');
        $this->assertSame('cliente_nao_concordou', (string) $this->negociacaoDe($alvo)['situacao_atual']);

        // T10: complementar atendimento, sem tocar prazo nem criar linha
        $complemento = $this->atualizar($alvo, [
            'situacao' => 'cliente_nao_localizado', 'canal' => 'presencial',
            'declaracao' => 'Fui até a casa do cliente, não estava.',
        ]);
        $this->assertTrue($complemento['ok'], (string) ($complemento['mensagem'] ?? ''));
        $this->assertSame($promessaAntes, (string) $this->service->compromissoAtivo($id)['data_comprometida'], 'T10: prazo preservado');
        $this->assertSame($linhasAntes, count($this->service->compromissosDaOs($id)), 'T10: nenhuma negociação fictícia criada');
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS n FROM os_compromissos WHERE os_id=' . $id . ' AND estado=\'ativo\'')->row()->n);

        $negociacao = $this->negociacaoDe($alvo);
        $this->assertCount(2, (array) $negociacao['atualizacoes'], 'múltiplas atualizações na mesma negociação');
        $this->assertSame('cliente_nao_localizado', (string) $negociacao['situacao_atual'], 'estado atual = último fato');
        $this->assertSame('aguardando_confirmacao', (string) $negociacao['situacao_original'], '§6: situação original continua recuperável');
        $this->assertSame('whatsapp', (string) $negociacao['canal'], '§6: canal original continua recuperável');
        $this->assertSame('presencial', (string) $negociacao['canal_atual'], 'HOM-22: canal atual é a última atualização registrada');

        // T11: correção de preenchimento preserva a trilha e declara ser correção
        $antesDaCorrecao = $this->trilhaSql($id);
        $correction = $this->atualizar($alvo, [
            'situacao' => 'cliente_nao_localizado', 'canal' => 'telefone', 'corrigir' => true,
            'motivo' => 'Outro', 'declaracao' => 'Canal errado: foi por telefone, não presencial.',
        ]);
        $this->assertTrue($correction['ok'], (string) ($correction['mensagem'] ?? ''));
        $depoisDaCorrecao = $this->trilhaSql($id);
        $this->assertCount(count($antesDaCorrecao) + 1, $depoisDaCorrecao, 'T11: correção é um evento novo');
        for ($i = 0, $n = count($antesDaCorrecao); $i < $n; $i++) {
            $this->assertSame($antesDaCorrecao[$i], $depoisDaCorrecao[$i], 'T11: valores originais recuperáveis');
        }
        $nova = $depoisDaCorrecao[count($depoisDaCorrecao) - 1];
        $this->assertSame('correcao_de_fato', (string) $nova['evento']);
        $this->assertSame('correcao_administrativa', (string) $nova['tipo_alteracao']);
        $this->assertSame($promessaAntes, (string) $nova['data_nova'], 'T11: corrigir dado não move prazo');
        // o fato incorreto anterior continua lá (canal presencial), então a auditoria vê os dois
        $originais = array_values(array_filter($antesDaCorrecao, static fn (array $l): bool => (string) $l['evento'] === 'tentativa_contato'));
        $this->assertSame('presencial', (string) $originais[count($originais) - 1]['canal'], 'T11: o valor substituído permanece recuperável');

        // recusa/pendência não concedem crédito no radar
        $qualidade = Os_compromisso_qualidade::classificar($this->service->compromissoAtivo($id), self::HOJE);
        $this->assertFalse((bool) $qualidade['confiavel'], 'T18: recusa não vira renegociação acordada');
    }

    // --------------------------------------- T20 — posse da negociação --

    /** T20: atualizar negociação de OUTRA OS é recusado antes de qualquer escrita. */
    public function testAtualizacaoRecusaNegociacaoDeOutraOs(): void
    {
        $a = $this->criarOs('2029-01-08', true);
        $b = $this->criarOs('2029-01-15', true);
        $idA = (int) $a['os_id'];
        $idB = (int) $b['os_id'];

        $this->negociar($idA, '2029-01-22', [
            'motivo' => 'Solicitação do cliente', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'OS A: proposta 22/01.',
        ]);
        $negociacaoA = (int) $this->service->compromissoAtivo($idA)['id'];
        $trilhaB0 = $this->trilhaSql($idB);
        $trilhaA0 = $this->trilhaSql($idA);

        // POST forjado: negociação da OS A afirmada como da OS B
        $r = $this->service->atualizarNegociacao($negociacaoA, [
            'os_id' => $idB,
            'situacao' => 'cliente_concordou', 'canal' => 'whatsapp',
            'declaracao' => 'tentativa de atravessar OS', 'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertFalse($r['ok'], 'T20: posse divergente deve ser recusada');
        $this->assertSame('negociacao_os_divergente', $r['codigo']);
        $this->assertSame($trilhaA0, $this->trilhaSql($idA), 'T20: recusa não escreve na OS A');
        $this->assertSame($trilhaB0, $this->trilhaSql($idB), 'T20: recusa não escreve na OS B');
        $this->assertNotSame(1, (int) $this->service->compromissoAtivo($idA)['acordo_cliente']);

        // id que não existe
        $inexistente = $this->service->atualizarNegociacao(999999999, [
            'os_id' => $idB, 'situacao' => 'cliente_concordou', 'declaracao' => 'x', 'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertFalse($inexistente['ok']);
        $this->assertSame('negociacao_inexistente', $inexistente['codigo']);

        // situação/canal/autor inválidos são recusados sem efeito lateral
        foreach ([
            ['situacao' => 'inventada', 'declaracao' => 'x', 'usuarios_id' => $this->tecnicoId],
            ['situacao' => 'sem_contato', 'canal' => 'whatsapp', 'declaracao' => 'x', 'usuarios_id' => $this->tecnicoId],
            ['situacao' => 'cliente_concordou', 'declaracao' => '   ', 'usuarios_id' => $this->tecnicoId],
            ['situacao' => 'cliente_concordou', 'declaracao' => 'x', 'usuarios_id' => null],
            ['situacao' => 'cliente_concordou', 'canal' => 'telegrama', 'declaracao' => 'x', 'usuarios_id' => $this->tecnicoId],
        ] as $i => $entrada) {
            $ruim = $this->service->atualizarNegociacao($negociacaoA, $entrada + ['os_id' => $idA]);
            $this->assertFalse($ruim['ok'], 'entrada inválida #' . $i . ' foi aceita');
        }
        $this->assertSame($trilhaA0, $this->trilhaSql($idA), 'nenhuma recusa pode escrever');
        $this->assertSame('2029-01-22', (string) $this->service->compromissoAtivo($idA)['data_comprometida']);
    }

    // ----------------------- T18/T19 — radar e integridade temporal --

    /**
     * T18+T19: confirmação tardia NÃO transforma uma negociação atrasada em tempestiva.
     * O Radar avalia pelo FATO (resolvido_em da linha encerrada), e a correção de
     * formulário não tem poder de reescrever a temporalidade.
     */
    public function testConfirmacaoTardiaNaoFabricaCreditodeRenegociacaoTempestiva(): void
    {
        // A primeira promessa precisa ser futura no momento de sua criação. Para provar
        // uma renegociação tardia sem fabular esse passado, crio a promessa em 2027-12-20
        // enquanto HOJE=2027-12-27 é deliberadamente injetado no serviço: o serviço
        // corretamente rejeita isso. O cenário temporal usa uma OS antiga do fixture base
        // apenas no teste de fórmula, e aqui prova que atualização de negociação não
        // reescreve `resolvido_em`.
        $os = $this->criarOs('2028-01-05', true);
        $id = (int) $os['os_id'];
        $original = (int) $this->service->compromissoAtivo($id)['id'];

        // Atraso temporal comprovado: alteramos o relógio do serviço do teste para um
        // instante posterior à promessa original ANTES de registrar a substituição, sem
        // tocar o relógio do sistema nem o relógio da aplicação.
        $this->service = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable('2028-01-06 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $r = $this->negociar($id, '2028-02-15', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Promessa venceu em 05/01; propus 15/02 sem resposta.',
        ]);
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));

        $encerrada = $this->db->query('SELECT * FROM os_compromissos WHERE id=' . $original)->row();
        $antes = Os_compromisso_qualidade::classificar((array) $encerrada, self::HOJE);
        $this->assertSame('renegociado_tardio', (string) $antes['balde'], 'baseline: alteração depois do vencimento é tardia');
        $this->assertFalse((bool) $antes['confiavel']);

        // confirmação tardia: o cliente responde DEPOIS de a promessa ter vencido
        $conf = $this->atualizar($original, [
            'situacao' => 'cliente_concordou', 'canal' => 'whatsapp',
            'declaracao' => 'Cliente confirmou o novo prazo só agora.',
        ]);
        $this->assertTrue($conf['ok'], (string) ($conf['mensagem'] ?? ''));

        $depoisLinha = $this->db->query('SELECT * FROM os_compromissos WHERE id=' . $original)->row();
        $depois = Os_compromisso_qualidade::classificar((array) $depoisLinha, self::HOJE);
        // A tempestividade é medida contra resolvido_em (o fato), que a atualização não toca.
        $this->assertSame((string) $encerrada->resolvido_em, (string) $depoisLinha->resolvido_em, 'T19: o instante do fato não é reescrito');
        $this->assertSame('renegociado_tardio', (string) $depois['balde'], 'T18: acordo tardio não vira tempestivo');
        $this->assertSame('tardia', (string) $depois['tempestividade']);
        $this->assertFalse((bool) $depois['pontual'], 'T18: atraso já ocorrido não é apagado');

        // Caso crítico §9: uma renegociação tempestiva, mas ainda pendente ao salvar,
        // recebe confirmação real DEPOIS do vencimento. O histórico carimba a hora; o
        // Radar tem de continuar sem crédito tempestivo, sem retroagir o aceite.
        $tempestiva = $this->criarOs('2028-04-02', true);
        $idTempestiva = (int) $tempestiva['os_id'];
        $this->service = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable('2028-03-20 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $this->negociar($idTempestiva, '2028-04-16', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'email',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Promessa ainda vigente em 20/03; sem resposta.',
        ]);
        $vigenteTempestiva = $this->service->compromissoAtivo($idTempestiva);
        $paiTempestivo = (int) $vigenteTempestiva['parent_id'];
        $paiAntes = $this->db->query('SELECT * FROM os_compromissos WHERE id=' . $paiTempestivo)->row();
        $this->assertSame('vencido_sem_resposta', (string) Os_compromisso_qualidade::classificar((array) $paiAntes, '2028-04-03')['balde'], 'pendência tempestiva não concede crédito');

        $this->service = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable('2028-04-03 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $this->atualizar($paiTempestivo, [
            'situacao' => 'cliente_concordou', 'canal' => 'email',
            'declaracao' => 'Cliente confirmou depois do vencimento, em 03/04.',
        ]);
        $qualidadeCarregada = $this->service->qualidade(['detalhar' => true]);
        $demonstracaoPai = array_values(array_filter(
            $qualidadeCarregada['demonstracao'],
            static fn (array $l): bool => (int) ($l['id'] ?? 0) === $paiTempestivo
        ));
        $this->assertNotEmpty($demonstracaoPai);
        $this->assertSame('vencido_sem_resposta', (string) ($demonstracaoPai[0]['classificacao'] ?? ''), 'T18/T19: não concede crédito após o vencimento');
        $this->assertFalse((bool) $demonstracaoPai[0]['confiavel'], 'T18/T19: confirmação tardia não vira crédito de confiabilidade');
        $this->assertSame(1, (int) $this->db->query('SELECT acordo_cliente FROM os_compromissos WHERE id=' . $paiTempestivo)->row()->acordo_cliente,
            'o fato de concordância fica salvo, mas não altera o resultado temporal');

        // e o acordo real fica registrado como fato, não como crédito indevido
        $this->assertSame(1, (int) $depoisLinha->acordo_cliente, 'o aceite do cliente é um fato registrado');
        $confirmacoes = array_values(array_filter($this->trilhaSql($id), static fn (array $l): bool => (string) $l['evento'] === 'confirmacao_cliente'));
        $this->assertCount(1, $confirmacoes);
        $this->assertSame('2028-01-06 12:00:00', (string) $confirmacoes[0]['criado_em'], 'T19: confirmado na hora real (relógio do teste), não na data da alteração');

        // nenhuma linha nova de compromisso: atualização de contato não é compromisso
        $this->assertCount(2, $this->service->compromissosDaOs($id), 'T18: não duplica compromisso avaliável');
    }

    /** T18: atualizações de contato não viram compromissos avaliáveis nem duplicam. */
    public function testMultiplasAtualizacoesNaoDuplicamCompromissosAvaliaveis(): void
    {
        $os = $this->criarOs('2028-10-02', true);
        $id = (int) $os['os_id'];
        $this->negociar($id, '2028-10-16', [
            'motivo' => 'Atraso de fornecedor', 'tipo' => 'renegociacao', 'canal' => 'email',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Peça atrasada, propus 16/10.',
        ]);
        $alvo = (int) $this->service->compromissoAtivo($id)['id'];

        $linhasAntes = array_map(
            static fn (array $l): string => (string) $l['id'] . ':' . $l['estado'] . ':' . $l['data_comprometida'],
            $this->service->compromissosDaOs($id)
        );
        $qualidadeAntes = $this->service->qualidade();

        for ($i = 1; $i <= 3; $i++) {
            $r = $this->atualizar($alvo, [
                'situacao' => 'cliente_nao_localizado', 'canal' => 'telefone',
                'declaracao' => 'Tentativa ' . $i . ' sem resposta.',
            ]);
            $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        }

        $linhasDepois = array_map(
            static fn (array $l): string => (string) $l['id'] . ':' . $l['estado'] . ':' . $l['data_comprometida'],
            $this->service->compromissosDaOs($id)
        );
        $this->assertSame($linhasAntes, $linhasDepois, 'T18: tentativas não criam nem alteram compromissos');

        $qualidadeDepois = $this->service->qualidade();
        foreach (['avaliaveis', 'renegociacoes'] as $chave) {
            $this->assertSame($qualidadeAntes[$chave] ?? null, $qualidadeDepois[$chave] ?? null, "T18: o indicador '{$chave}' não pode mudar por tentativa de contato");
        }

        $negociacao = $this->negociacaoDe($alvo);
        $this->assertCount(3, (array) $negociacao['atualizacoes'], 'as 3 tentativas ficam auditáveis na negociação');
    }

    // --------------------------- T16/T17/T22 — preservação material --

    /**
     * T16+T17+T22: atualizar a negociação não move prazo, não mexe em vaga e NÃO toca o
     * equipamento nem os itens da OS — assert explícito que cobre a limitação R10 da
     * missão anterior (atômico por construção, mas sem leitura das tabelas).
     */
    public function testAtualizarNegociacaoPreservaPrazoVagasEquipamentoEItens(): void
    {
        $os = $this->criarOs('2028-11-01', true);
        $id = (int) $os['os_id'];
        $this->negociar($id, '2028-11-14', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Proposta 14/11 pendente.',
        ]);
        $alvo = (int) $this->service->compromissoAtivo($id)['id'];

        $this->marcarEquipamento($id, 'SERIAL_CHC_' . $id);
        $this->db->insert('produtos_os', [
            'os_id' => $id, 'produtos_id' => (int) ($this->db->query('SELECT idProdutos FROM produtos LIMIT 1')->row()->idProdutos ?? 1),
            'descricao' => 'fixture homologação', 'quantidade' => 1, 'preco' => '10.00', 'subTotal' => '10.00', 'desconto' => '0.00',
            'custo_unitario' => '0.00', 'custo_total' => '0.00',
        ]);
        $this->db->insert('servicos_os', [
            'os_id' => $id, 'servicos_id' => (int) ($this->db->query('SELECT idServicos FROM servicos LIMIT 1')->row()->idServicos ?? 1),
            'servico' => 'fixture homologação', 'quantidade' => 1, 'preco' => '20.00', 'subTotal' => '20.00', 'desconto' => '0.00',
        ]);

        $snapshot = fn (): array => [
            'os' => $this->db->query('SELECT idOs, dataInicial, dataFinal, dataEntrega, status, clientes_id, usuarios_id, valorTotal, faturado, urgente, garantia_modelo FROM os WHERE idOs=' . $id)->row_array(),
            'equipamentos' => $this->db->query('SELECT eo.os_id, eo.equipamentos_id, e.num_serie, e.descricao FROM equipamentos_os eo JOIN equipamentos e ON e.idEquipamentos=eo.equipamentos_id WHERE eo.os_id=' . $id)->result_array(),
            'produtos' => $this->db->query('SELECT idProdutos_os, os_id, produtos_id, quantidade, preco, subTotal, desconto FROM produtos_os WHERE os_id=' . $id . ' ORDER BY idProdutos_os')->result_array(),
            'servicos' => $this->db->query('SELECT idServicos_os, os_id, servicos_id, quantidade, preco, subTotal, desconto FROM servicos_os WHERE os_id=' . $id . ' ORDER BY idServicos_os')->result_array(),
            'compromissos' => $this->db->query('SELECT id, estado, data_comprometida, acordo_cliente, etapa, urgencia, sobre_reserva, parent_id, verificado FROM os_compromissos WHERE os_id=' . $id . ' ORDER BY id')->result_array(),
            'dias_14' => $this->service->disponibilidade('2028-11-14'),
            'dias_01' => $this->service->disponibilidade('2028-11-01'),
        ];
        $antes = $snapshot();
        $this->assertNotEmpty($antes['equipamentos'], 'fixture de equipamento precisa existir para a asserção T22 ter sentido');
        $this->assertSame(1, (int) $antes['dias_14']['ocupacao'], 'a proposta precisa ocupar a vaga antes');

        $r = $this->atualizar($alvo, [
            'situacao' => 'cliente_concordou', 'canal' => 'telefone',
            'declaracao' => 'Cliente confirmou por telefone no dia seguinte.',
        ]);
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $depois = $snapshot();

        // T22 — equipamento e itens intactos
        $this->assertSame($antes['equipamentos'], $depois['equipamentos'], 'T22: equipamento preservado após atualização');
        $this->assertSame($antes['produtos'], $depois['produtos'], 'T22: produtos da OS preservados');
        $this->assertSame($antes['servicos'], $depois['servicos'], 'T22: serviços da OS preservados');

        // T16 — apenas a coluna de acordo/verificado da própria negociação pode mudar
        $linhasAntes = (array) $antes['compromissos'];
        $linhasDepois = (array) $depois['compromissos'];
        $this->assertCount(count($linhasAntes), $linhasDepois, 'T16: nenhuma linha de compromisso nova');
        foreach ($linhasAntes as $i => $linha) {
            $nova = (array) $linhasDepois[$i];
            foreach (['id', 'data_comprometida', 'etapa', 'urgencia', 'sobre_reserva', 'parent_id', 'estado'] as $campo) {
                $this->assertSame((string) $linha[$campo], (string) $nova[$campo], "T16: campo '{$campo}' não pode mudar");
            }
        }
        // T17 — ocupação das vagas idêntica
        $this->assertSame((int) $antes['dias_14']['ocupacao'], (int) $depois['dias_14']['ocupacao'], 'T17: ocupação da vaga preservada');
        $this->assertSame((int) $antes['dias_01']['ocupacao'], (int) $depois['dias_01']['ocupacao'], 'T17: vaga antiga continua liberada');
        // OS — nada estrutural
        $this->assertSame((array) $antes['os'], (array) $depois['os'], 'T22: cabeçalho da OS intocado (dataEntrega inclusive)');
        $this->assertNull($depois['os']['dataEntrega'], '§: dataEntrega não ganha significado novo');
    }

    /** T23: registrar a resposta não reintroduz trava comercial — renegociar continua livre. */
    public function testAtualizacaoNaoReintroduzTravaComercial(): void
    {
        $os = $this->criarOs('2029-03-01', true);
        $id = (int) $os['os_id'];
        $this->negociar($id, '2029-03-08', [
            'motivo' => 'Solicitação do cliente', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'cliente_nao_concordou', 'declaracao' => 'Cliente não aprovou 08/03.',
        ]);
        $recusada = (int) $this->service->compromissoAtivo($id)['id'];
        $this->atualizar($recusada, [
            'situacao' => 'cliente_nao_concordou', 'canal' => 'telefone',
            'declaracao' => 'Confirmou a recusa por telefone.',
        ]);

        // depois de uma recusa documentada, mover a data operacional continua possível
        $livre = $this->negociar($id, '2029-03-22', [
            'motivo' => 'Reorganização da agenda', 'tipo' => 'renegociacao', 'canal' => 'whatsapp',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'Nova proposta interna, cliente ainda não respondeu.',
        ]);
        $this->assertTrue($livre['ok'], 'T23: recusa não pode bloquear a oficina: ' . ($livre['mensagem'] ?? ''));
        $nova = (int) $this->service->compromissoAtivo($id)['id'];
        $this->assertNotSame($recusada, $nova);
        $this->assertNotSame(1, (int) $this->service->compromissoAtivo($id)['acordo_cliente'], 'T23: sem aceite inventado');
    }

    /** T13: a situação persiste através de uma nova leitura (reload), sem cache. */
    public function testSituacaoPersisteEmNovaLeitura(): void
    {
        $os = $this->criarOs('2029-04-02', true);
        $id = (int) $os['os_id'];
        $this->negociar($id, '2029-04-16', [
            'motivo' => 'Necessidade de peça', 'tipo' => 'renegociacao', 'canal' => 'email',
            'situacao' => 'aguardando_confirmacao', 'declaracao' => 'E-mail enviado, sem resposta.',
        ]);
        $alvo = (int) $this->service->compromissoAtivo($id)['id'];
        $this->atualizar($alvo, [
            'situacao' => 'cliente_concordou', 'canal' => 'email', 'declaracao' => 'Cliente respondeu ao e-mail concordando.',
        ]);

        // serviço novo = "recarregar a página", sem estado em memória
        $releitura = new Os_compromisso_service(['db' => $this->db]);
        $negociacao = $releitura->negociacao($alvo);
        $this->assertNotNull($negociacao, 'T13: o registro precisa sobreviver ao reload');
        $this->assertSame('cliente_concordou', (string) $negociacao['situacao_atual']);
        $this->assertSame(1, (int) $negociacao['acordo_cliente']);
        $this->assertCount(1, (array) $negociacao['atualizacoes']);

        $eventos = $releitura->linhaDoTempo($id);
        $comPendencia = array_values(array_filter($eventos, static fn (array $e): bool => ! empty($e['pendencia'])));
        $this->assertSame([], $comPendencia, 'T13: negociação confirmada não pode permanecer pendente');
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS n FROM os_compromissos WHERE os_id=' . $id . ' AND estado=\'ativo\'')->row()->n);
    }

    /** §8: atualizar contato não confunde as naturezas de compromisso. */
    public function testAtualizacaoNaoConfundeEtapaComRenegociacao(): void
    {
        $os = $this->criarOs('2029-05-02', true);
        $id = (int) $os['os_id'];
        $diagnostico = (int) $this->service->compromissoAtivo($id)['id'];

        // cumpre a etapa de diagnóstico
        $cumprido = $this->fluxoEdicao(['2029-05-02'], $id, fn ($s) => $s->resolver($id, [
            'data' => '2029-05-02', 'etapa' => 'diagnostico', 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($cumprido['ok'], (string) ($cumprido['mensagem'] ?? ''));

        // nova etapa (conserto) — o compromisso anterior está cumprido, então a porta
        // correta é `criar()` (nova promessa) e não `negociar()` (que exige um ativo).
        $nova = $this->fluxoEdicao(['2029-05-20'], $id, fn ($s) => $s->criar($id, [
            'data' => '2029-05-20', 'etapa' => 'conserto', 'tipo' => 'nova_etapa', 'motivo' => 'Aprovação do orçamento / nova etapa',
            'canal' => 'whatsapp', 'situacao' => 'cliente_concordou', 'acordo_cliente' => 1,
            'declaracao' => 'Orçamento aprovado; conserto prometido para 20/05.', 'usuarios_id' => $this->tecnicoId,
        ]));
        $this->assertTrue($nova['ok'], (string) ($nova['mensagem'] ?? ''));
        $conserto = (int) $this->service->compromissoAtivo($id)['id'];

        $negociacoes = $this->service->negociacoesDaOs($id);
        $this->assertFalse((bool) $negociacoes[$diagnostico]['renegociacao'], '§8: promessa inicial não é renegociação');
        $this->assertSame('nova_etapa', (string) $negociacoes[$conserto]['tipo_alteracao'], '§8: etapa nova não é renegociação de prazo');
        $this->assertNull($negociacoes[$conserto]['promessa_anterior'], '§8: etapa nova não finge prazo anterior');
        $this->assertNull($negociacoes[$conserto]['substituida_por']);

        // tentativa de contato na etapa cumprida não a reabre
        $r = $this->atualizar($diagnostico, [
            'situacao' => 'cliente_nao_localizado', 'canal' => 'telefone', 'declaracao' => 'Ligação de rotina.',
        ]);
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $releitura = $this->db->query('SELECT estado, resolvido_em, data_efetiva FROM os_compromissos WHERE id=' . $diagnostico)->row();
        $this->assertSame('cumprido', (string) $releitura->estado, '§8: atualização de contato não reabre etapa cumprida');
        $this->assertSame((int) $conserto, (int) $this->service->compromissoAtivo($id)['id'], '§8: o ativo continua a etapa nova');
    }
}
