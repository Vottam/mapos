<?php

declare(strict_types=1);

/**
 * §17 — lacunas reais da matriz direcionada P01–P33.
 *
 * Esta retomada NÃO reescreve teste já certificado: P02/P04/P13/P14 (E1),
 * P15–P18/P20/P31 (MigracaoDataFinalDbTest), P22–P24 (OsSemConsertoDbTest),
 * P10–P12 (suíte JS), P03 (PainelAgendaCompromissoTest), P05/P06/T11 (OsCompromisso-
 * DbTest + race-service-test), P07 (OsCalendarioInteligenteDbTest), P21/P25–P29
 * (T20–T24 e OsParidadeFinanceiraDbTest), P30 (OsTelaTest + paridade financeira),
 * P33 (OsCompromissoDbTest + scripts/50_assepsia_lab.py).
 *
 * Faltavam três, todas com consequência operacional direta:
 *  P19 — OS encerrada não pode consumir vaga.
 *  P32 — editar uma OS cuja promessa venceu preserva o compromisso (o bloqueio de
 *        data passada §9 não pode apagar o passado do cliente).
 *  P08 — a escolha manual de uma data posterior é respeitada e não é substituída pela
 *        sugestão automática.
 *
 * CLASSE DE EVIDÊNCIA: integração MySQL 8.4 real no clone.
 */
require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'models/Os_compromisso_model.php';

use PHPUnit\Framework\TestCase;

final class OsPromessaDirecionadaDbTest extends TestCase
{
    private const HOJE = '2028-05-08'; // segunda-feira, fora do dataset do dump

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

    /** @return array<string,mixed> */
    private function criar(string $dia, array $extra = []): array
    {
        $r = $this->servico->criarOsComCompromisso(array_merge([
            'dataInicial' => self::HOJE, 'clientes_id' => $this->clienteId, 'usuarios_id' => $this->tecnicoId,
            'descricaoProduto' => 'TESTE_SCC_DIRECIONADO', 'defeito' => 'fixture', 'status' => 'Aberto',
            'faturado' => 0, 'garantia_modelo' => 'por_item', 'garantia_retorno' => 0,
        ], $extra), ['data' => $dia, 'usuarios_id' => $this->tecnicoId, 'etapa' => 'conserto']);
        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->osIds[] = (int) $r['os_id'];

        return $r;
    }

    /** P19 — OS encerrada por cada um dos quatro status não consome vaga. */
    public function testP19OsEncerradasNaoConsomemVagas(): void
    {
        $dia = '2028-05-15';
        $status = ['Finalizado', 'Sem Conserto', 'Cancelado', 'Entregue'];

        foreach ($status as $esta) {
            $r = $this->criar($dia);
            $id = (int) $r['os_id'];
            // Antes da transição, esta OS ocupa exatamente uma vaga do dia.
            $this->assertSame(1, $this->servico->disponibilidade($dia)['ocupacao'],
                "$esta: a OS recém-criada deveria ocupar 1 vaga antes de encerrar");

            $transicao = $this->servico->aplicarTransicaoDeStatus($id, 'Aberto', $esta, [
                'usuarios_id' => $this->tecnicoId,
                'motivo' => 'encerrada pelo teste P19',
                'data_entrega' => self::HOJE,
            ]);
            $this->assertTrue($transicao['ok'], $esta . ': ' . (string) ($transicao['mensagem'] ?? ''));

            // Depois de encerrar, a vaga volta a zero: cada um dos quatro status
            // §10 libera imediatamente, sem deixar reserva órfã.
            $this->assertSame(0, $this->servico->disponibilidade($dia)['ocupacao'],
                "$esta deveria ter liberado a vaga");
        }

        // Com as quatro liberadas, uma OS NOVA consegue promessa normal no mesmo dia
        // mesmo com capacidade 1: nenhuma OS encerrada continua bloqueando a agenda.
        // (Mover uma promessa já existente para cá seria renegociação e exigiria
        // acordo do cliente — regra F03 certificada em outra suíte.)
        $this->capacidade(1);
        $nova = $this->criar($dia);
        $this->assertSame(1, $this->servico->disponibilidade($dia)['ocupacao'],
            'a vaga liberada pelas OS encerradas voltou a ficar disponível');
        $esta = $this->servico->compromissoAtivo((int) $nova['os_id']);
        $this->assertSame($dia, (string) $esta['data_comprometida']);
    }

    /** P32 — editar OS com promessa vencida preserva a promessa e o outro campo salva. */
    public function testP32EdicaoDeOsVencidaPreservaCompromisso(): void
    {
        $vencida = '2028-05-01'; // passada em relação a HOJE
        // Cria em dia futuro (R20 não autoriza nova promessa normal no próprio dia) e
        // em seguida o fixture move a promessa para o passado direto no banco.
        $id = (int) $this->criar('2028-05-15')['os_id'];
        // Promessa no passado: o serviço não cria retroativo, então o fixture ajusta a
        // linha direto no banco (mesmo caminho usado no teste P24).
        $this->db->update('os_compromissos', ['data_comprometida' => $vencida], ['os_id' => $id]);

        $antes = $this->servico->compromissoAtivo($id);
        $this->assertSame($vencida, (string) $antes['data_comprometida']);

        // Editar SEM tocar na data (o caso real: corrigir uma observação, trocar
        // urgência, mudar etapa). garantirCompromisso recebe a própria data vigente.
        $r = $this->servico->garantirCompromisso($id, [
            'data' => $vencida, 'etapa' => 'conserto', 'usuarios_id' => $this->tecnicoId,
        ]);

        $this->assertTrue($r['ok'], 'salvar OS vencida não pode ser recusado: ' . (string) ($r['mensagem'] ?? ''));
        $this->assertContains($r['codigo'], ['preservado', 'atualizado']);
        $depois = $this->servico->compromissoAtivo($id);
        $this->assertSame($vencida, (string) $depois['data_comprometida'], '§9: promessa vencida preexistente não é deslocada');
        $this->assertSame($antes['id'], $depois['id'], 'não pode ter virado linha nova (perderia a corrente)');

        // E a consulta da data vencida continua disponível (não é bloqueada por §9).
        $disp = $this->servico->disponibilidade($vencida);
        $this->assertTrue($disp['ok'], 'consulta histórica de dia passado tem de responder');
        $this->assertTrue((bool) $disp['data_passada'], 'o payload sinaliza que é passado, sem recusar a leitura');
    }

    /** P08 — escolha manual posterior é respeitada, não substituída pela sugestão. */
    public function testP08EscolhaManualPosteriorEHPreservada(): void
    {
        $sugestao = $this->servico->sugerirData();
        $manual = '2028-06-26'; // muito depois da sugestão
        $this->assertNotSame($manual, $sugestao['data'], 'fixture precisa ser diferente da sugestão');

        $r = $this->criar($manual);
        $id = (int) $r['os_id'];
        $esta = $this->servico->compromissoAtivo($id);

        $this->assertSame($manual, (string) $esta['data_comprometida'],
            'o serviço não pode trocar a data escolhida pelo operador pela sugestão automática');
        $this->assertSame(1, $this->servico->disponibilidade($manual)['ocupacao'], 'a vaga manual foi consumida');
        $this->assertSame(0, $this->servico->disponibilidade((string) $sugestao['data'])['ocupacao'],
            'a sugestão não consumida não pode aparecer ocupada');
    }

    /** P01 — sem escolha manual, a promessa é persistida automaticamente. */
    public function testP01CriacaoSemEscolhaManualPersistePromessa(): void
    {
        $sugestao = $this->servico->sugerirData()['data'];
        $r = $this->criar((string) $sugestao);
        $id = (int) $r['os_id'];

        $esta = $this->servico->compromissoAtivo($id);
        $this->assertNotNull($esta, 'OS criada sem decisão manual não pode ficar sem prazo');
        $this->assertSame((string) $sugestao, (string) $esta['data_comprometida']);
        // §8: a vaga foi consumida e a projeção legada acompanhou, na mesma transação.
        $this->assertSame(1, $this->servico->disponibilidade((string) $sugestao)['ocupacao']);
        $os = $this->db->query('SELECT dataFinal FROM os WHERE idOs=' . $id)->row();
        $this->assertSame((string) $sugestao, (string) $os->dataFinal, 'a projeção legada segue a promessa');
    }
}
