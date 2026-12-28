<?php

declare(strict_types=1);

/**
 * Integração real dos compromissos contra MySQL 8.4 (laboratório descartável).
 *
 * Não é teste de mock: a conexão é mysqli real contra o clone (mesmo motor do
 * STAGING) e cada asserção lê o estado de volta do banco. Cobre F01 (releitura
 * sob bloqueio), F02 (reserva própria), F03 (acordo explícito), F04 (técnica x
 * retirada) e F05 (qualidade/legado) no nível do serviço.
 *
 * Requer MAPOS_LAB_DB=1 e as variáveis DB_HOSTNAME/DB_USERNAME/DB_PASSWORD/
 * DB_DATABASE do clone com a migration 20261220120000 aplicada; sem elas a
 * suíte inteira fica skipped, nunca PASS falso.
 *
 * Dado sintético: só datas em 2027-12/2028 (fora do dataset do dump), removido
 * no teardown; a OS usada no probe legado volta ao estado original no finally.
 */

require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'helpers/painel_helper.php';

use PHPUnit\Framework\TestCase;

final class OsCompromissoDbTest extends TestCase
{
    private const HOJE = '2027-12-27'; // segunda-feira, isolada do dataset

    private static ?object $conn = null;

    /** Valor de capacidade do clone antes do teste, devolvido no tearDown. */
    private ?string $capacidadeOriginal = null;

    /** @var object|null Query Builder mysqli real do laboratório */
    private $db;

    private Os_compromisso_service $servico;

    /** @var list<int> */
    private array $ids = [];

    /** @var array<int,array<string,mixed>> estado original das OS reais usadas */
    private array $osFotografadas = [];

    protected function setUp(): void
    {
        if (getenv('MAPOS_LAB_DB') !== '1') {
            $this->markTestSkipped('Teste de integração real requer MAPOS_LAB_DB=1 e o clone do laboratório.');
        }

        try {
            self::$conn ??= $this->conectar();
        } catch (Throwable $e) {
            $this->markTestSkipped('Sem conexão MySQL com o laboratório: ' . $e->getMessage());
        }
        $this->db = self::$conn;
        $this->servico = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);

        $modelo = new Os_compromisso_model(['db' => $this->db]);
        if (! $modelo->esquemaPronto()) {
            $this->markTestSkipped('Schema de compromissos ausente; aplique a migration 20261220120000 no clone.');
        }

        $linhas = $this->db->query('SELECT idOs FROM os ORDER BY idOs LIMIT 12')->result();
        $this->ids = array_map(static fn ($l): int => (int) $l->idOs, $linhas);
        $this->assertCount(12, $this->ids);

        // Esta suíte opera sobre OS REAIS do clone (homologação do proprietário, §2).
        // Desde que `dataFinal` passou a ser projeção da promessa, toda reserva aqui
        // pode tocar na coluna dessas OS. A fotografia permite ao teardown provar que
        // nada de valor do dono foi deslocado — sem isso, "os testes passaram" não
        // diria nada sobre a integridade dos dados de homologação.
        $this->osFotografadas = [];
        foreach ($this->db->query('SELECT idOs, dataFinal, status, faturado, garantia, dataEntrega FROM os WHERE idOs IN (' . implode(',', $this->ids) . ')')->result_array() as $l) {
            $this->osFotografadas[(int) $l['idOs']] = $l;
        }
        $this->assertCount(12, $this->osFotografadas);

        $cap = $this->db->query("SELECT valor FROM configuracoes WHERE config='os_capacidade_diaria'")->row();
        $this->capacidadeOriginal = is_object($cap) ? (string) $cap->valor : null;
        $this->limpar();
        $this->capacidade(3);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->limpar();
            // §2/P33 — prescrição da retomada: nenhuma OS real do clone (homologação
            // do proprietário) pode sair do teste com dado sintético. `dataFinal` é
            // agora projeção escrita pelo serviço, e uma OS real SEM previsão legada
            // receberia a data do teste. A fotografia devolve o estado exato; sem esta
            // linha o clone acumularia lixo nas primeiras OS e o fingerprint por CRC32
            // das que têm data não acusaria nada.
            foreach ($this->osFotografadas as $idOs => $original) {
                $this->db->update('os', [
                    'dataFinal' => $original['dataFinal'],
                    'status' => $original['status'],
                    'faturado' => $original['faturado'],
                    'garantia' => $original['garantia'],
                    'dataEntrega' => $original['dataEntrega'],
                ], ['idOs' => $idOs]);
            }
            // O clone volta exatamente ao valor de capacidade que tinha: um teste
            // não pode deixar a agenda do laboratório com teto diferente do real.
            if ($this->capacidadeOriginal === null) {
                $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
            } else {
                $this->db->update('configuracoes', ['valor' => $this->capacidadeOriginal], ['config' => 'os_capacidade_diaria']);
            }
        }
    }

    /**
     * Conexão real com o clone do laboratório.
     *
     * As variáveis têm prefixo LAB_: o `tests/bootstrap.php` do projeto fixa
     * `DB_*` vazias com putenv (harness SQLite em memória), então reutilizar esses
     * nomes apagaria a credencial antes de chegar aqui. `db_debug = true` é
     * obrigatório: erro SQL precisa estourar, não virar asserção falsa.
     */
    private function conectar(): object
    {
        // O DB.php do CI exige as constantes de path do framework; o harness de
        // testes define APPPATH/BASEPATH/FCPATH e o VIEWPATH aponta para a mesma
        // árvore de views real (nada é lido daqui, só precisa existir).
        defined('VIEWPATH') or define('VIEWPATH', APPPATH . 'views/');
        require_once BASEPATH . 'database/DB.php';
        $host = (string) (getenv('LAB_DB_HOSTNAME') ?: '');
        $user = (string) (getenv('LAB_DB_USERNAME') ?: '');
        $pass = (string) (getenv('LAB_DB_PASSWORD') ?: '');
        $name = (string) (getenv('LAB_DB_DATABASE') ?: '');
        if ($host === '' || $user === '' || $name === '') {
            throw new RuntimeException('LAB_DB_HOSTNAME/USERNAME/PASSWORD/DATABASE ausentes');
        }
        $db = &DB([
            'dsn' => '', 'hostname' => $host, 'username' => $user,
            'password' => $pass, 'database' => $name,
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => true,
            'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci',
            'swap_pre' => '', 'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => true,
        ]);
        if (! is_object($db) || ! isset($db->conn_id) || $db->conn_id === false) {
            throw new RuntimeException('conexão recusada por ' . $host);
        }

        return $db;
    }

    private function capacidade(int $valor): void
    {
        $atual = $this->db->where('config', 'os_capacidade_diaria')->get('configuracoes')->row();
        if (is_object($atual)) {
            $this->db->update('configuracoes', ['valor' => (string) $valor], ['config' => 'os_capacidade_diaria']);
        } else {
            $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => (string) $valor]);
        }
    }

    private function limpar(): void
    {
        if ($this->ids === []) {
            return;
        }
        $lista = implode(',', $this->ids);
        $this->db->query('DELETE FROM os_finalizacoes WHERE os_id IN (' . $lista . ')');
        $this->db->query('DELETE FROM os_compromisso_historico WHERE os_id IN (' . $lista . ')');
        // A corrente de renegociação é FK auto-referente (parent_id -> id), então é
        // preciso apagar das folhas para a raiz: uma única statement ainda vê o
        // filho apontando para o pai que está saindo e o InnoDB recusa (1451).
        // Cada passada remove só as linhas que ninguém mais referencia.
        for ($passada = 0; $passada < 12; $passada++) {
            $this->db->query('DELETE alvo FROM os_compromissos alvo
                LEFT JOIN os_compromissos filho ON filho.parent_id = alvo.id
                WHERE alvo.os_id IN (' . $lista . ') AND filho.id IS NULL');
            if ((int) $this->db->where_in('os_id', $this->ids)->count_all_results('os_compromissos') === 0) {
                break;
            }
        }
        $restrito = (int) $this->db->where_in('os_id', $this->ids)->count_all_results('os_compromissos');
        if ($restrito > 0) {
            throw new RuntimeException('teardown não conseguiu limpar ' . $restrito . ' compromissos de teste');
        }
        $this->db->query("DELETE FROM os_compromisso_dias WHERE data_agenda >= '2027-01-01'");
        $this->db->query('UPDATE os SET urgente = 0 WHERE idOs IN (' . $lista . ')');
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function criar(int $pos, string $data, array $extra = []): array
    {
        return $this->servico->criar($this->ids[$pos], $extra + ['data' => $data, 'usuarios_id' => 1, 'etapa' => 'conserto']);
    }

    /** @return array<string,mixed>|null */
    private function ativo(int $pos): ?array
    {
        return $this->servico->compromissoAtivo($this->ids[$pos]);
    }

    // ------------------------------------------------------------- capacidade --

    public function testSugerirPrimeiraVagaAPartirDoProximoDiaUtil(): void
    {
        // T01: hoje 2027-12-27 (seg), agenda vazia -> 2027-12-28 (ter).
        $sugestao = $this->servico->sugerirData();
        $this->assertSame('2027-12-28', $sugestao['data']);
        $this->assertTrue($sugestao['com_vaga']);

        // T02: a partir de sexta, o primeiro dia pesquisado é a segunda seguinte.
        $sexta = new DateTimeImmutable('2027-12-31 12:00:00', new DateTimeZone('America/Sao_Paulo'));
        $servicoSexta = new Os_compromisso_service(['db' => $this->db, 'relogio' => static fn (): DateTimeImmutable => $sexta]);
        $this->assertSame('2028-01-03', $servicoSexta->sugerirData()['data']);
    }

    public function testCapacidadeTresBloqueiaQuartaReservaNormal(): void
    {
        // T03/T04/T06/T12
        $dia = '2028-03-06'; // segunda
        for ($i = 0; $i < 3; $i++) {
            $r = $this->criar($i, $dia);
            $this->assertTrue($r['ok'], 'reserva ' . $i . ': ' . ($r['mensagem'] ?? ''));
        }
        $quarta = $this->criar(3, $dia);
        $this->assertFalse($quarta['ok']);
        $this->assertSame('sem_capacidade', $quarta['codigo']);
        $this->assertNull($this->ativo(3), 'recusa não pode ter gravado linha');

        $disp = $this->servico->disponibilidade($dia);
        $this->assertSame(3, $disp['capacidade']);
        $this->assertSame(3, $disp['ocupacao']);
        $this->assertSame(0, $disp['vagas']);
        $this->assertTrue($disp['esgotado']);
        $this->assertStringContainsString('Capacidade esgotada', $disp['rotulo']);

        // a busca por vaga pula o dia cheio (T04: quarta OS recebe outro dia)
        $p = $this->servico->ocupacao([$dia, '2028-03-07']);
        $this->assertTrue($p[$dia]['esgotado']);
        $this->assertFalse($p['2028-03-07']['esgotado']);
    }

    public function testFimDeSemanaRecusadoNoServico(): void
    {
        // T13
        foreach ([['pos' => 0, 'd' => '2028-03-04'], ['pos' => 1, 'd' => '2028-03-05']] as $caso) {
            $r = $this->criar($caso['pos'], $caso['d']);
            $this->assertFalse($r['ok']);
            $this->assertSame('dia_nao_util', $r['codigo']);
            $this->assertNull($this->ativo($caso['pos']));
        }
    }

    public function testEdicaoMesmaDataNaoContaDuasVezes(): void
    {
        // F02 / T10
        $dia = '2028-03-13';
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->criar($i, $dia)['ok']);
        }
        $re = $this->servico->garantirCompromisso($this->ids[0], ['data' => $dia, 'usuarios_id' => 1]);
        $this->assertTrue($re['ok'], $re['mensagem'] ?? '');
        $this->assertSame('preservado', $re['codigo']);
        $this->assertSame(3, $this->servico->disponibilidade($dia)['ocupacao']);
        $this->assertCount(1, $this->servico->compromissosDaOs($this->ids[0]));
    }

    public function testAlterarCapacidadePreservaReservas(): void
    {
        // T07/T08/T09
        $dia = '2028-03-20';
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->criar($i, $dia)['ok']);
        }
        $this->capacidade(2);
        $disp = $this->servico->disponibilidade($dia);
        $this->assertSame(3, $disp['ocupacao'], 'reduzir não desloca existing');
        $this->assertSame(2, $disp['capacidade']);
        $this->assertTrue($disp['esgotado']);
        $nova = $this->criar(3, $dia);
        $this->assertFalse($nova['ok']);
        $this->assertSame('sem_capacidade', $nova['codigo']);
        $urgente = $this->criar(4, $dia, ['urgente' => true]);
        $this->assertTrue($urgente['ok'], 'urgência continua possível em dia excedido');

        $this->capacidade(5);
        $this->assertTrue($this->criar(5, $dia)['ok'], 'com 5 cabe mais uma');
        $this->assertSame(5, $this->servico->disponibilidade($dia)['ocupacao']);
    }

    // ------------------------------------------------------------- urgência --

    public function testUrgenciaExcedeCapacidadeEMarcaOs(): void
    {
        // T14/T15/T17
        $dia = '2028-03-27';
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->criar($i, $dia)['ok']);
        }
        $u = $this->criar(6, $dia, ['urgente' => true]);
        $this->assertTrue($u['ok']);
        $this->assertTrue($u['sobre_reserva']);

        $depois = $this->servico->disponibilidade($dia);
        $this->assertSame(4, $depois['ocupacao']);
        $this->assertTrue($depois['excedido'] ?? $depois['sobre_capacidade']);
        $this->assertStringContainsString('capacidade excedida', $depois['rotulo']);
        $this->assertSame(1, $depois['urgentes']);
        // nenhuma das reservas anteriores foi deslocada (T17)
        foreach ([0, 1, 2] as $pos) {
            $ativo = $this->ativo($pos);
            $this->assertIsArray($ativo, 'reserva ' . $pos . ' desapareceu');
            $this->assertSame($dia, $ativo['data_comprometida']);
            $this->assertSame('ativo', $ativo['estado']);
        }
        $this->assertSame(0, (int) $this->db->where_in('os_id', [$this->ids[3], $this->ids[4], $this->ids[5]])->count_all_results('os_compromissos'));
        $os = $this->db->query('SELECT urgente FROM os WHERE idOs=' . $this->ids[6])->row();
        $this->assertSame('1', (string) $os->urgente);
    }

    public function testUrgenciaNoProprioDiaUtil(): void
    {
        // T16: hoje é segunda e é dia útil; reserva urgente no próprio dia.
        $r = $this->criar(7, self::HOJE, ['urgente' => true]);
        $this->assertTrue($r['ok'], $r['mensagem'] ?? '');
        $this->assertSame(self::HOJE, $this->ativo(7)['data_comprometida']);
    }

    public function testDesmarcarUrgenciaMantemReserva(): void
    {
        // T19: desmarcar não perde a reserva nem abre buraco de validação.
        $dia = '2028-04-10';
        $this->assertTrue($this->criar(8, $dia, ['urgente' => true])['ok']);
        $rem = $this->servico->garantirCompromisso($this->ids[8], ['data' => $dia, 'urgente' => false, 'usuarios_id' => 1]);
        $this->assertTrue($rem['ok']);
        $this->assertSame('atualizado', $rem['codigo']);
        $ativo = $this->ativo(8);
        $this->assertSame('ativo', $ativo['estado']);
        $this->assertSame('normal', $ativo['urgencia']);
        $this->assertSame($dia, $ativo['data_comprometida']);
        $os = $this->db->query('SELECT urgente FROM os WHERE idOs=' . $this->ids[8])->row();
        $this->assertSame('0', (string) $os->urgente);

        // desmarcar não cria vaga fantasma: o dia continua contando a OS
        $this->assertSame(1, $this->servico->disponibilidade($dia)['ocupacao']);
    }

    // --------------------------------------------------------- renegociação --

    public function testRenegociacaoExigeAcordoExplicito(): void
    {
        // F03 / T34 / T35
        $d1 = '2028-05-01';
        $d2 = '2028-05-08';
        $this->assertTrue($this->criar(0, $d1)['ok']);
        $antes = $this->ativo(0);

        foreach ([null, 0, 'não', '', 'nada'] as $i => $acordo) {
            $r = $this->servico->renegociar($this->ids[0], ['data' => $d2, 'motivo' => 'Aguardando peças', 'acordo_cliente' => $acordo]);
            $this->assertFalse($r['ok'], 'acaso ' . $i . ' sem acordo não pode passar');
            $this->assertSame('acordo_obrigatorio', $r['codigo']);
        }
        // motivação vazia também não passa quando há acordo
        $semMotivo = $this->servico->renegociar($this->ids[0], ['data' => $d2, 'acordo_cliente' => 1]);
        $this->assertFalse($semMotivo['ok']);
        $this->assertSame('motivo_obrigatorio', $semMotivo['codigo']);

        $depois = $this->ativo(0);
        $this->assertSame($antes['id'], $depois['id']);
        $this->assertSame($d1, $depois['data_comprometida']);
        $this->assertCount(1, $this->servico->compromissosDaOs($this->ids[0]));
        $this->assertSame(0, $this->servico->disponibilidade($d2)['ocupacao']);
    }

    public function testRenegociacaoConfirmadaSubstituiAtomicamente(): void
    {
        // T32/T37: corrente pai->filho, datas históricas preservadas, vaga liberada
        $d1 = '2028-05-15';
        $d2 = '2028-05-22';
        $d3 = '2028-05-29';
        $this->assertTrue($this->criar(1, $d1)['ok']);
        $r1 = $this->servico->renegociar($this->ids[1], ['data' => $d2, 'motivo' => 'Complexidade técnica', 'acordo_cliente' => 1, 'usuarios_id' => 1]);
        $this->assertTrue($r1['ok'], $r1['mensagem'] ?? '');
        $this->assertSame('renegociado', $r1['codigo']);
        $this->assertTrue($r1['renegociacao_tempestiva']);
        $r2 = $this->servico->renegociar($this->ids[1], ['data' => $d3, 'motivo' => 'Aguardando peças', 'acordo_cliente' => 'sim', 'usuarios_id' => 1]);
        $this->assertTrue($r2['ok']);

        $todas = $this->servico->compromissosDaOs($this->ids[1]);
        $this->assertCount(3, $todas);
        $this->assertSame('renegociado', $todas[0]['estado']);
        $this->assertSame($d1, $todas[0]['data_comprometida']);
        $this->assertSame('renegociado', $todas[1]['estado']);
        $this->assertSame($d2, $todas[1]['data_comprometida']);
        $this->assertSame('ativo', $todas[2]['estado']);
        $this->assertSame($d3, $todas[2]['data_comprometida']);
        $this->assertSame((int) $todas[0]['id'], (int) $todas[1]['parent_id']);
        $this->assertSame((int) $todas[1]['id'], (int) $todas[2]['parent_id']);
        $this->assertSame(1, (int) $this->db->where('os_id', $this->ids[1])->where('estado', 'ativo')->count_all_results('os_compromissos'));

        $this->assertSame(0, $this->servico->disponibilidade($d1)['ocupacao']);
        $this->assertSame(0, $this->servico->disponibilidade($d2)['ocupacao']);
        $this->assertSame(1, $this->servico->disponibilidade($d3)['ocupacao']);

        $eventos = array_column($this->servico->historico($this->ids[1]), 'evento');
        $this->assertSame(['ativo', 'renegociado', 'ativo', 'renegociado', 'ativo'], $eventos);
    }

    public function testRenegociacaoParaDiaCheioPreservaOriginal(): void
    {
        // T36 / F02: falha na reserva nova não pode tocar a linha anterior
        $d1 = '2028-06-05';
        $d2 = '2028-06-12';
        $this->assertTrue($this->criar(0, $d1)['ok']);
        for ($i = 1; $i <= 3; $i++) {
            $this->assertTrue($this->criar($i, $d2)['ok']);
        }
        $r = $this->servico->renegociar($this->ids[0], ['data' => $d2, 'motivo' => 'Sobrecarga excepcional da oficina', 'acordo_cliente' => 1]);
        $this->assertFalse($r['ok']);
        $this->assertSame('sem_capacidade', $r['codigo']);
        $ativo = $this->ativo(0);
        $this->assertSame('ativo', $ativo['estado']);
        $this->assertSame($d1, $ativo['data_comprometida']);
        $this->assertCount(1, $this->servico->compromissosDaOs($this->ids[0]));
        $this->assertSame(3, $this->servico->disponibilidade($d2)['ocupacao']);
    }

    public function testTentativaDeContatoPreservaPromessaEAtraso(): void
    {
        // F03 / T34: sem confirmação só o histórico se move e o atraso persiste
        $this->assertTrue($this->servico->regularizarLegado($this->ids[2], ['data' => '2027-12-20', 'usuarios_id' => 1])['ok']);
        $antes = $this->ativo(2);
        $r = $this->servico->registrarTentativaContato($this->ids[2], ['observacao' => 'Cliente não localizado', 'usuarios_id' => 1]);
        $this->assertTrue($r['ok'], $r['mensagem'] ?? '');
        $depois = $this->ativo(2);
        $this->assertSame($antes['id'], $depois['id']);
        $this->assertSame('ativo', $depois['estado']);
        $this->assertSame('2027-12-20', $depois['data_comprometida']);

        $transicoes = $this->servico->historico($this->ids[2]);
        $eventos = array_column($transicoes, 'evento');
        $this->assertContains('tentativa_contato', $eventos);
        $tentativa = $transicoes[array_search('tentativa_contato', $eventos, true)];
        $this->assertSame(0, (int) $tentativa['acordo_cliente']);

        $q = $this->servico->qualidade();
        $this->assertSame(1, $q['distribuicao']['vencido_sem_resposta']);
        $this->assertSame(0, $q['distribuicao']['renegociado_tempestivo']);
        $this->assertSame(0, $q['pontualidade_tecnica']['numerador']);
    }

    public function testDataPassadaRecusadaParaNovaPromessa(): void
    {
        // T39: nenhuma via aceita promessa/renegociação retroativa
        $r = $this->criar(3, '2027-12-20');
        $this->assertFalse($r['ok']);
        $this->assertSame('data_passada', $r['codigo']);
        $this->assertNull($this->ativo(3));

        $this->assertTrue($this->criar(4, '2028-01-10')['ok']);
        // segunda-feira já passada: dia útil ok, mas retroagir é recusado
        $this->assertSame('data_passada', $this->criar(3, '2027-12-20')['codigo']);
        $rn = $this->servico->renegociar($this->ids[4], ['data' => '2027-12-20', 'acordo_cliente' => 1, 'motivo' => 'tentativa de retroagir']);
        $this->assertFalse($rn['ok']);
        $this->assertSame('data_passada', $rn['codigo']);
        $this->assertSame('2028-01-10', $this->ativo(4)['data_comprometida']);
    }

    // ------------------------------------------------- ciclo e liberação --

    public function testResolucaoAntecipadaLiberaVagaFuturaSemTocarEntrega(): void
    {
        // F04 / T20 / T22 / T59: concluído hoje libera a promessa futura; dataEntrega intocada
        $prometida = '2028-01-10';
        $this->assertTrue($this->criar(5, $prometida)['ok']);
        $entregaAntes = $this->db->query('SELECT dataEntrega FROM os WHERE idOs=' . $this->ids[5])->row()->dataEntrega;

        $r = $this->servico->resolver($this->ids[5], ['data_efetiva' => self::HOJE, 'usuarios_id' => 1, 'motivo' => 'reparo concluído']);
        $this->assertTrue($r['ok'], $r['mensagem'] ?? '');
        $this->assertSame('adiantado', $r['classificacao']);
        $this->assertSame($prometida, $r['vaga_liberada']);
        $this->assertSame(0, $this->servico->disponibilidade($prometida)['ocupacao']);
        $this->assertNull($this->ativo(5));
        $entregaDepois = $this->db->query('SELECT dataEntrega FROM os WHERE idOs=' . $this->ids[5])->row()->dataEntrega;
        $this->assertSame($entregaAntes, $entregaDepois, 'resolver não escreve dataEntrega');

        $linha = $this->servico->compromissosDaOs($this->ids[5])[0];
        $this->assertSame('cumprido', $linha['estado']);
        $this->assertSame(self::HOJE, $linha['data_efetiva']);
        $this->assertSame($prometida, $linha['data_comprometida']);
        $this->assertSame(1, (int) $linha['verificado']);
    }

    public function testTransicoesFinalizadoEntregueFaturadoIntermediario(): void
    {
        // T21 (Finalizado resolve), T28 (intermediário não libera), retirada
        // separada da técnica, Faturado sem prova
        $dA = '2028-01-17';
        $dB = '2028-01-18';
        $dC = '2028-01-19';
        $this->assertTrue($this->criar(6, $dA)['ok']);
        $this->assertTrue($this->criar(7, $dB)['ok']);
        $this->assertTrue($this->criar(8, $dC)['ok']);

        $inter = $this->servico->aplicarTransicaoDeStatus($this->ids[6], 'Aberto', 'Aguardando Peças', ['usuarios_id' => 1]);
        $this->assertTrue($inter['ok']);
        $this->assertSame('preservado', $inter['codigo']);
        $this->assertSame(1, $this->servico->disponibilidade($dA)['ocupacao']);

        $fin = $this->servico->aplicarTransicaoDeStatus($this->ids[6], 'Aguardando Peças', 'Finalizado', ['usuarios_id' => 1]);
        $this->assertTrue($fin['ok'], $fin['mensagem'] ?? '');
        $this->assertSame('cumprido', $fin['codigo']);
        $this->assertSame(0, $this->servico->disponibilidade($dA)['ocupacao']);
        $linha = $this->servico->compromissosDaOs($this->ids[6])[0];
        $this->assertSame(self::HOJE, $linha['data_efetiva']);
        $this->assertSame(1, (int) $linha['verificado']);

        $fat = $this->servico->aplicarTransicaoDeStatus($this->ids[7], 'Finalizado', 'Faturado', ['usuarios_id' => 1]);
        $this->assertSame('preservado', $fat['codigo']);
        $this->assertSame('ativo', $this->ativo(7)['estado']);

        $ent = $this->servico->aplicarTransicaoDeStatus($this->ids[8], 'Orçamento', 'Entregue', ['usuarios_id' => 1, 'data_entrega' => self::HOJE]);
        $this->assertTrue($ent['ok'], $ent['mensagem'] ?? '');
        $this->assertFalse($ent['provou_qualidade']);
        $this->assertSame(0, $this->servico->disponibilidade($dC)['ocupacao']);
        $linhaE = $this->servico->compromissosDaOs($this->ids[8])[0];
        $this->assertSame('cumprido', $linhaE['estado']);
        $this->assertNull($linhaE['data_efetiva'], 'retirada não inventa data técnica');
        $this->assertSame(0, (int) $linhaE['verificado'], 'linha de retirada fora dos indicadores');

        // T22: a linha fechada por retirada (verificado=0) não pontua como
        // cumprimento técnico; só as resolvidas com autor entram no agregado.
        $q = $this->servico->qualidade();
        $this->assertArrayHasKey('sem_autor', $q['excluidos']);
        $this->assertGreaterThanOrEqual(1, $q['excluidos']['sem_autor']);
        $linhaE = $this->servico->compromissosDaOs($this->ids[8])[0];
        $this->assertSame(0, (int) $linhaE['verificado']);
    }

    public function testCancelamentoLiberaPreservaHistoricoESemSucessoFicticio(): void
    {
        // T23/T24/T46
        $dia = '2028-01-24';
        $this->assertTrue($this->criar(9, $dia)['ok']);
        $semMotivo = $this->servico->cancelar($this->ids[9], []);
        $this->assertFalse($semMotivo['ok']);
        $this->assertSame('motivo_obrigatorio', $semMotivo['codigo']);

        $ok = $this->servico->cancelar($this->ids[9], ['motivo' => 'Cliente desistiu', 'usuarios_id' => 1]);
        $this->assertTrue($ok['ok'], $ok['mensagem'] ?? '');
        $this->assertSame($dia, $ok['vaga_liberada']);
        $this->assertSame(0, $this->servico->disponibilidade($dia)['ocupacao']);

        $linhas = $this->servico->compromissosDaOs($this->ids[9]);
        $this->assertCount(1, $linhas);
        $this->assertSame('cancelado', $linhas[0]['estado']);
        $this->assertNull($linhas[0]['data_efetiva']);
        $hist = $this->servico->historico($this->ids[9]);
        $this->assertSame('cancelado', $hist[count($hist) - 1]['evento']);

        $q = $this->servico->qualidade();
        $this->assertSame(1, $q['distribuicao']['cancelado']);
        $this->assertSame(0, $q['avaliaveis']);
    }

    public function testReaberturaCriaNovoCompromissoSemReescreverHistorico(): void
    {
        // T26/T29: nova etapa após Finalizado mantém a anterior intacta
        $d1 = '2028-01-31';
        $d2 = '2028-02-07';
        $this->assertTrue($this->criar(10, $d1)['ok']);
        $this->assertTrue($this->servico->aplicarTransicaoDeStatus($this->ids[10], 'Em Andamento', 'Finalizado', ['usuarios_id' => 1])['ok']);
        // snapshot da linha já resolvida: nada nela pode mudar depois
        $antes = $this->servico->compromissosDaOs($this->ids[10])[0];
        $novo = $this->criar(10, $d2);
        $this->assertTrue($novo['ok'], $novo['mensagem'] ?? '');

        $linhas = $this->servico->compromissosDaOs($this->ids[10]);
        $this->assertCount(2, $linhas);
        $this->assertSame('ativo', $linhas[1]['estado']);
        $this->assertNull($linhas[1]['parent_id'], 'nova etapa não é renegociação');
        $this->assertSame('cumprido', $linhas[0]['estado']);
        $this->assertSame($antes['data_comprometida'], $linhas[0]['data_comprometida']);
        $this->assertSame($antes['data_efetiva'], $linhas[0]['data_efetiva']);
        $this->assertSame(1, (int) $this->db->where('os_id', $this->ids[10])->where('estado', 'ativo')->count_all_results('os_compromissos'));
    }

    public function testCompromissoNaoPodeSerReescritoRetroativamente(): void
    {
        // T39: blindagem das colunas imutáveis na camada de dados
        $dia = '2028-02-14';
        $this->assertTrue($this->criar(11, $dia)['ok']);
        $c = $this->ativo(11);
        $modelo = new Os_compromisso_model(['db' => $this->db]);
        $this->assertFalse($modelo->atualizarCompromisso((int) $c['id'], ['data_comprometida' => '2020-01-01', 'id' => 999, 'os_id' => 1]));
        $releitura = $this->ativo(11);
        $this->assertSame($dia, $releitura['data_comprometida']);
        $this->assertTrue($modelo->atualizarCompromisso((int) $c['id'], ['urgencia' => 'normal', 'data_comprometida' => '2020-01-01']));
        $releitura2 = $this->ativo(11);
        $this->assertSame($dia, $releitura2['data_comprometida'], 'data prometida é imutável mesmo em update válido');
    }

    // -------------------------------------------------- qualidade pelo banco --

    public function testQualidadeLeDoBancoComAutoria(): void
    {
        $casos = [
            ['p' => '2027-12-06', 'e' => '2027-12-03', 'os' => 0],
            ['p' => '2027-12-07', 'e' => '2027-12-03', 'os' => 1],
            ['p' => '2027-12-08', 'e' => '2027-12-08', 'os' => 2],
            ['p' => '2027-12-09', 'e' => '2027-12-09', 'os' => 3],
            ['p' => '2027-12-10', 'e' => '2027-12-13', 'os' => 4],
        ];
        foreach ($casos as $i => $caso) {
            $reg = $this->servico->regularizarLegado($this->ids[$caso['os']], ['data' => $caso['p'], 'usuarios_id' => 1]);
            $this->assertTrue($reg['ok'], 'regularizar ' . $i . ': ' . ($reg['mensagem'] ?? ''));
            $res = $this->servico->resolver($this->ids[$caso['os']], ['data_efetiva' => $caso['e'], 'usuarios_id' => 1]);
            $this->assertTrue($res['ok'], 'resolver ' . $i . ': ' . ($res['mensagem'] ?? ''));
        }

        $q = $this->servico->qualidade();
        $this->assertFalse($q['sem_dados']);
        $this->assertSame(5, $q['avaliaveis']);
        $this->assertSame(2, $q['distribuicao']['adiantado']);
        $this->assertSame(2, $q['distribuicao']['em_dia']);
        $this->assertSame(1, $q['distribuicao']['atrasado']);
        $this->assertSame(4, $q['pontualidade_tecnica']['numerador']);
        $this->assertSame(5, $q['pontualidade_tecnica']['denominador']);
        $this->assertSame(80.0, $q['pontualidade_tecnica']['percentual']);
        $this->assertSame(80.0, $q['confiabilidade_atendimento']['percentual']);
        $this->assertGreaterThan(0, $q['antecipacao_media_dias_uteis']);
        $this->assertGreaterThan(0, $q['atraso_medio_dias_uteis']);
    }

    public function testLegadoAtivoOCupaAgendaESemDuplicarAoRegularizar(): void
    {
        // F05: OS legada 'Aberto' com dataFinal futura conta como ocupação sem
        // escrever nada; ao regularizar, passa de legado para estruturado sem
        // nunca ocupar duas vagas (prova de não-duplicação).
        $idOs = $this->ids[0];
        $original = $this->db->query('SELECT status, dataFinal, dataEntrega FROM os WHERE idOs=' . $idOs)->row();
        $this->db->update('os', ['status' => 'Aberto', 'dataFinal' => '2028-02-21', 'dataEntrega' => null], ['idOs' => $idOs]);
        try {
            $disp = $this->servico->disponibilidade('2028-02-21');
            $this->assertSame(1, $disp['legado']);
            $this->assertSame(1, $disp['ocupacao']);

            $this->assertTrue($this->criar(1, '2028-02-21')['ok']);
            $this->assertTrue($this->criar(2, '2028-02-21')['ok']);
            $this->assertSame(3, $this->servico->disponibilidade('2028-02-21')['ocupacao'], '2 estruturados + 1 legado');

            // regulariza a própria OS legada: legado deixa de contá-la (NOT EXISTS)
            $reg = $this->servico->regularizarLegado($idOs, ['data' => '2028-02-21', 'usuarios_id' => 1]);
            $this->assertTrue($reg['ok'], $reg['mensagem'] ?? '');
            $depois = $this->servico->disponibilidade('2028-02-21');
            $this->assertSame(3, $depois['ocupacao'], 'ocupação não duplica: ' . json_encode($depois));
            $this->assertSame(0, $depois['legado']);
            $this->assertSame(3, $depois['registrados']);

            $quarta = $this->criar(3, '2028-02-21');
            $this->assertFalse($quarta['ok']);
            $this->assertSame('sem_capacidade', $quarta['codigo']);
        } finally {
            $this->db->update('os', ['status' => $original->status, 'dataFinal' => $original->dataFinal, 'dataEntrega' => $original->dataEntrega], ['idOs' => $idOs]);
            $reconferido = $this->db->query('SELECT status, dataFinal, dataEntrega FROM os WHERE idOs=' . $idOs)->row();
            $this->assertSame($original->status, $reconferido->status);
            $this->assertSame($original->dataFinal, $reconferido->dataFinal);
        }
    }

    public function testSemConfiguracaoValidaNaoHaReservaNemFallbackSilencioso(): void
    {
        // Capacidade ausente/inválida = bloqueio explícito (sem 3 embutido no código)
        $this->db->query("DELETE FROM configuracoes WHERE config='os_capacidade_diaria'");
        $r = $this->criar(1, '2028-02-28');
        $this->assertFalse($r['ok']);
        $this->assertSame('capacidade_invalida', $r['codigo']);
        $urg = $this->criar(2, '2028-02-28', ['urgente' => true]);
        $this->assertFalse($urg['ok']);
        $this->assertSame('capacidade_invalida', $urg['codigo']);
        $this->assertNull($this->ativo(1));

        $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => '0']);
        $zero = $this->criar(1, '2028-02-28');
        $this->assertFalse($zero['ok']);
        $this->assertSame('capacidade_invalida', $zero['codigo']);

        $this->capacidade(3);
        $this->assertTrue($this->criar(1, '2028-02-28')['ok']);
    }

    public function testAgendaDiariaCompiladaReal(): void
    {
        $hoje = self::HOJE;
        // R20: o próprio dia recebe NOVA promessa somente com urgência manual. Os dois
        // compromissos não urgentes de hoje entram pelo caminho de regularização
        // (fato já prometido, preservado), que não é uma promessa nova.
        $this->assertTrue($this->servico->regularizarLegado($this->ids[0], ['data' => $hoje, 'usuarios_id' => 1])['ok']);
        $this->assertTrue($this->criar(1, $hoje, ['urgente' => true])['ok']);
        $this->assertTrue($this->servico->regularizarLegado($this->ids[2], ['data' => '2027-12-20', 'usuarios_id' => 1])['ok']);
        $this->assertTrue($this->servico->regularizarLegado($this->ids[3], ['data' => $hoje, 'usuarios_id' => 1])['ok']);
        $this->assertTrue($this->servico->resolver($this->ids[3], ['data_efetiva' => $hoje, 'usuarios_id' => 1])['ok']);

        $agenda = $this->servico->agenda($hoje);
        $this->assertTrue($agenda['ok']);
        $this->assertSame(2, $agenda['resumo']['programado']);
        $this->assertSame(1, $agenda['resumo']['urgentes']);
        $this->assertSame(1, $agenda['resumo']['vencidos']);
        $this->assertSame(1, $agenda['resumo']['cumprido']);
        $this->assertSame(3, $agenda['resumo']['pendentes_resposta'], '2 do dia + 1 vencido aguardando resposta');

        // após resolver/cancelar o vencido, ele some da lista de pendentes
        $this->assertTrue($this->servico->cancelar($this->ids[2], ['motivo' => 'não localizado', 'usuarios_id' => 1])['ok']);
        $segunda = $this->servico->agenda($hoje);
        $this->assertSame(0, $segunda['resumo']['vencidos']);
        $this->assertSame(2, $segunda['resumo']['pendentes_resposta']);
    }

    public function testEstadoNoBancoSobBloqueioMesmaConexao(): void
    {
        // Complemento local da corrida multi-conexão (script race-service-test.php):
        // o estado lido do banco respeita o teto mesmo com releitura dentro da transação
        $dia = '2028-03-13';
        $this->capacidade(1);
        $this->assertTrue($this->criar(4, $dia)['ok']);
        $r = $this->criar(5, $dia);
        $this->assertFalse($r['ok']);
        $this->assertSame('sem_capacidade', $r['codigo']);
        $this->assertSame(1, (int) $this->db->where('data_comprometida', $dia)->where('estado', 'ativo')->count_all_results('os_compromissos'));
    }
}
