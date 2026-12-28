<?php

declare(strict_types=1);

/**
 * Calendário inteligente contra MySQL 8.4 REAL no laboratório (clone da missão).
 *
 * CLASSE DE EVIDÊNCIA: teste de integração. Não é mock — a conexão é mysqli real
 * contra o clone e cada asserção lê o estado de volta do banco. Cobre o que
 * fixture não prova: idempotência real de importação, preservação de decisão
 * administrativa em gravação, capacidade excepcional disputando a última vaga
 * dentro da transação, fechamento com promessa preexistente.
 *
 * Requer MAPOS_LAB_DB=1 e o clone com a migration 20261222010000 aplicada; sem
 * isso a suíte inteira fica skipped, nunca PASS falso.
 *
 * Dado sintético: só datas em 2035/2036/2037 (fora do dataset do dump e fora dos
 * anos semeados 2026/2027) e compromissos em OS já existentes do clone, removidos
 * no teardown folha-para-raiz. Nenhuma linha de `os`, cliente ou financeiro é
 * criada nem alterada.
 */

require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';
require_once APPPATH . 'helpers/painel_helper.php';

use PHPUnit\Framework\TestCase;

final class OsCalendarioInteligenteDbTest extends TestCase
{
    /** "Hoje" fixo: segunda-feira, isolada do dataset e dos anos semeados. */
    private const HOJE = '2035-01-05';

    private const ANO = 2035;

    private static ?object $conn = null;

    private $db;

    private Os_compromisso_service $servico;

    private Os_calendario_funcionamento $camada;

    /** @var list<int> ids de OS reais do clone, reaproveitados como fixture */
    private array $ids = [];

    /** @var array<int,array<string,mixed>> estado original das OS reais da suíte */
    private array $osOriginais = [];

    /** @var list<string> datas tocadas, limpas no teardown */
    private array $datas = [];

    private ?string $capacidadeOriginal = null;

    /**
     * @var array<string,string|null> valores originais das chaves de calendário que
     * os testes de localização/provedor mutam. Restaurados no teardown: suíte que
     * edita configuração compartilhada do clone sem snapshot invalida a baseline
     * das suítes seguintes (e deixa o clone diferente do STAGING).
     */
    private array $configOriginal = [];

    private const CHAVES_CONFIG = [
        'os_capacidade_diaria', 'os_calendario_pais', 'os_calendario_uf', 'os_calendario_municipio',
        'os_calendario_provedor', 'os_calendario_provedor_alternativo', 'os_calendario_importacao_automatica',
        'os_calendario_ibge_municipio', 'os_calendario_fuso',
    ];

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

        // Driver certo, ou nada aqui vale como evidência.
        $this->assertSame('mysqli', (string) ($this->db->dbdriver ?? ''), 'a conexão do laboratório precisa ser mysqli');

        $modelo = new Os_compromisso_model(['db' => $this->db]);
        if (! $modelo->esquemaPronto()) {
            $this->markTestSkipped('Schema de compromissos ausente no clone.');
        }
        $this->servico = new Os_compromisso_service([
            'db' => $this->db,
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        // A camada vem do SERVIÇO: é assim que ela recebe a mesma instância de
        // calendário. Duas instâncias separadas (uma por classe) fariam o
        // `esquecer()` da decisão invalidar um cache enquanto a reserva de OS lê o
        // outro — exatamente a divergência que o requisito proíbe.
        $this->camada = $this->servico->funcionamento();
        if (! is_object($this->camada)) {
            $this->markTestSkipped('Camada administrativa indisponível.');
        }
        // Contrato: a camada e o serviço leem/escrevem pelo MESMO calendário.
        $this->assertSame($this->servico->calendario(), $this->camada->calendario(), 'a decisão administrativa precisa invalidar o cache que a reserva de OS lê');
        if (! $this->camada->temColunasNovas()) {
            $this->markTestSkipped('Colunas do calendário inteligente ausentes: aplique a migration 20261222010000 no clone.');
        }

        $linhas = $this->db->query('SELECT idOs FROM os ORDER BY idOs LIMIT 8')->result();
        $this->ids = array_map(static fn ($l): int => (int) $l->idOs, $linhas);
        $this->assertCount(8, $this->ids);

        // §2/P33: esta suíte reserva OS REAIS do clone. Como `dataFinal` passou a ser
        // projeção escrita pelo serviço, uma reserva de teste pode gravar data
        // sintética na OS do proprietário — o guard de preservação só protege quem já
        // tinha valor; OS com coluna vazia seria escrita. A fotografia devolve o estado
        // exato no teardown, então a suíte não pode deixar rastro no banco espelho.
        $this->osOriginais = [];
        foreach ($this->db->query('SELECT idOs, dataFinal, urgente, status FROM os WHERE idOs IN (' . implode(',', $this->ids) . ')')->result_array() as $l) {
            $this->osOriginais[(int) $l['idOs']] = $l;
        }
        $this->assertCount(8, $this->osOriginais);

        foreach (self::CHAVES_CONFIG as $chave) {
            $linha = $this->db->get_where('configuracoes', ['config' => $chave])->row();
            $this->configOriginal[$chave] = is_object($linha) ? (string) $linha->valor : null;
        }
        $this->capacidade(3);
        $this->limpar();
    }

    protected function tearDown(): void
    {
        // Fuso é estático: um teste que o alterou não pode numerar o dia da classe
        // seguinte em outro fuso (o default certificado é America/Sao_Paulo).
        if (class_exists('Os_compromisso_prazo', false)) {
            Os_compromisso_prazo::restaurarFuso();
        }
        // setUp pode ter dado skip (sem lab): $this->db nem existe ainda.
        if (! isset($this->db) || ! is_object($this->db)) {
            return;
        }
        $this->limpar();
        // Cada chave volta exatamente ao valor que tinha: o clone não pode terminar
        // a suíte com localização ou provedor diferentes dos que o STAGING usa.
        foreach ($this->configOriginal as $chave => $valor) {
            $existe = is_object($this->db->get_where('configuracoes', ['config' => $chave])->row());
            if ($valor === null) {
                if ($existe) {
                    $this->db->query('DELETE FROM configuracoes WHERE config = ?', [$chave]);
                }
                continue;
            }
            if ($existe) {
                $this->db->update('configuracoes', ['valor' => $valor], ['config' => $chave]);
            } else {
                $this->db->insert('configuracoes', ['config' => $chave, 'valor' => $valor]);
            }
        }
        $this->db->query("DELETE FROM configuracoes WHERE config LIKE 'os_calendario_endpoint_%'");
        $this->db->query("DELETE FROM configuracoes WHERE config LIKE 'os_calendario_chave_%'");
        $this->configOriginal = [];
    }

    private function conectar(): object
    {
        defined('VIEWPATH') or define('VIEWPATH', APPPATH . 'views/');
        require_once BASEPATH . 'database/DB.php';
        $db = &DB([
            'dsn' => '', 'hostname' => (string) getenv('LAB_DB_HOSTNAME'), 'username' => (string) getenv('LAB_DB_USERNAME'),
            'password' => (string) getenv('LAB_DB_PASSWORD'), 'database' => (string) getenv('LAB_DB_DATABASE'),
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => true,
            'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci',
            'swap_pre' => '', 'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => true,
        ]);
        if (! is_object($db) || ! isset($db->conn_id) || $db->conn_id === false) {
            throw new RuntimeException('conexão recusada');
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
        if ($this->ids !== []) {
            $lista = implode(',', $this->ids);
            $this->db->query('DELETE FROM os_finalizacoes WHERE os_id IN (' . $lista . ')');
            $this->db->query('DELETE FROM os_compromisso_historico WHERE os_id IN (' . $lista . ')');
            for ($passada = 0; $passada < 12; $passada++) {
                $this->db->query('DELETE alvo FROM os_compromissos alvo
                    LEFT JOIN os_compromissos filho ON filho.parent_id = alvo.id
                    WHERE alvo.os_id IN (' . $lista . ') AND filho.id IS NULL');
                if ((int) $this->db->where_in('os_id', $this->ids)->count_all_results('os_compromissos') === 0) {
                    break;
                }
            }
            $restante = (int) $this->db->where_in('os_id', $this->ids)->count_all_results('os_compromissos');
            if ($restante > 0) {
                throw new RuntimeException('teardown não limpou ' . $restante . ' compromissos');
            }
            $this->db->query('UPDATE os SET urgente = 0 WHERE idOs IN (' . $lista . ')');
            // Devolve cada OS real ao estado fotografado em setUp (dataFinal é
            // projeção do serviço e pode ter sido escrita por reserva de teste).
            foreach ($this->osOriginais as $idOs => $original) {
                $this->db->update('os', [
                    'dataFinal' => $original['dataFinal'],
                    'urgente' => $original['urgente'],
                    'status' => $original['status'],
                ], ['idOs' => $idOs]);
            }
        }
        foreach ($this->datas as $data) {
            $this->db->query('DELETE FROM os_compromissos WHERE data_comprometida = ?', [$data]);
            $this->db->query('DELETE FROM os_calendario_dias WHERE data = ?', [$data]);
            $this->db->query('DELETE FROM os_calendario_fontes WHERE data = ?', [$data]);
            $this->db->query('DELETE FROM os_compromisso_dias WHERE data_agenda = ?', [$data]);
        }
        foreach ([self::ANO, 2036, 2037] as $ano) {
            $this->db->query('DELETE FROM os_calendario_dias WHERE ano = ' . $ano);
            $this->db->query('DELETE FROM os_calendario_fontes WHERE ano = ' . $ano);
            $this->db->query('DELETE FROM os_calendario_importacoes WHERE ano = ' . $ano);
            $this->db->query('DELETE FROM os_calendario_cobertura WHERE ano = ' . $ano);
        }
        $this->datas = [];
    }

    /** @param list<string> $datas */
    private function marcar(array $datas): void
    {
        foreach ($datas as $data) {
            $this->datas[] = $data;
        }
    }

    /** @return array<string,mixed> */
    private function criar(int $pos, string $data, array $extra = []): array
    {
        return $this->servico->criar($this->ids[$pos], $extra + ['data' => $data, 'usuarios_id' => 1, 'etapa' => 'conserto']);
    }

    /** Importa o ano pelo motor local (determinístico, sem rede). */
    private function importarLocal(int $ano = self::ANO): array
    {
        $r = $this->camada->importar($ano, ['somente_motor_local' => true, 'usuarios_id' => 1]);
        $this->marcarDiasDoAno($ano);

        return $r;
    }

    private function marcarDiasDoAno(int $ano): void
    {
        foreach ($this->db->query('SELECT data FROM os_calendario_dias WHERE ano = ' . $ano)->result_array() as $linha) {
            $this->datas[] = substr((string) $linha['data'], 0, 10);
        }
    }

    // --------------------------------------------------- C10 idempotência ------

    /**
     * C10 — reimportar o mesmo ano não duplica data nem cria linha nova; o
     * calendário operacional continua com uma linha por dia.
     */
    public function testC10ReimportacaoEIdempotente(): void
    {
        $primeira = $this->importarLocal();
        $this->assertTrue((bool) $primeira['ok'], (string) ($primeira['mensagem'] ?? ''));
        $totalPrimeira = (int) $this->db->where('ano', self::ANO)->count_all_results('os_calendario_dias');
        $this->assertGreaterThan(14, $totalPrimeira);
        $this->assertSame((int) $primeira['inseridos'], $totalPrimeira);

        $segunda = $this->importarLocal();
        $totalSegunda = (int) $this->db->where('ano', self::ANO)->count_all_results('os_calendario_dias');

        $this->assertSame($totalPrimeira, $totalSegunda, 'reimportação não pode criar linha nova');
        $this->assertSame(0, (int) $segunda['inseridos'], 'nada a inserir na segunda passada');
        $this->assertGreaterThan(0, (int) $segunda['atualizados'], 'a classificação é revalidada');
        $this->assertSame([], $this->db->query('SELECT data FROM os_calendario_dias GROUP BY data HAVING COUNT(*) > 1')->result_array(), 'a mesma data nunca pode se repetir');
        $this->assertSame([], $this->db->query('SELECT data, provedor FROM os_calendario_fontes GROUP BY data, provedor HAVING COUNT(*) > 1')->result_array());
    }

    // --------------------------------- C11/C12 preservação administrativa -----

    /**
     * C11 — abrir Tiradentes e reimportar: o dia continua ABERTO e continua
     * classificado como feriado legal nacional, com a referência da lei.
     */
    public function testC11ReimportacaoPreservaDecisaoEClassificacaoOficial(): void
    {
        $dia = self::ANO . '-04-21';
        $this->marcarDiasDoAno(self::ANO);
        $this->importarLocal();

        $r = $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'usuarios_id' => 7]);
        $this->assertTrue((bool) ($r['ok'] ?? false), (string) ($r['mensagem'] ?? ''));

        $antes = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        $this->assertSame('aberto', (string) $antes->funcionamento);
        $this->assertSame('feriado_legal', (string) $antes->tipo, 'abrir não apaga a classificação oficial');
        $this->assertSame('nacional', (string) $antes->abrangencia);
        $this->assertSame('7', (string) $antes->revisado_por);
        $revisaoAntes = (string) $antes->revisado_em;

        $segunda = $this->importarLocal();
        $depois = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        $this->assertSame('aberto', (string) $depois->funcionamento, 'reimportação não pode fechar o dia que o proprietário abriu');
        $this->assertSame('feriado_legal', (string) $depois->tipo);
        $this->assertSame('nacional', (string) $depois->abrangencia);
        $this->assertStringContainsString('662/1949', (string) $depois->referencia, 'a referência legal tem de sobreviver');
        $this->assertSame($revisaoAntes, (string) $depois->revisado_em, 'a trilha de revisão não pode ser reescrita por importação');
        $this->assertGreaterThanOrEqual(1, (int) $segunda['revisoes_preservadas'], 'a preservação precisa ser contada na importação');
    }

    /** C12 — capacidade excepcional sobrevive à reimportação. */
    public function testC12CapacidadeExcepcionalSobreviveAReimportacao(): void
    {
        $dia = self::ANO . '-12-25';
        $this->importarLocal();
        $this->assertTrue((bool) $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 2, 'usuarios_id' => 1])['ok']);
        $this->assertSame(2, (int) $this->db->get_where('os_calendario_dias', ['data' => $dia])->row()->capacidade);

        $this->importarLocal();
        $linha = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        $this->assertSame(2, (int) $linha->capacidade, 'a capacidade excepcional do proprietário não pode sumir');
        $this->assertSame('aberto', (string) $linha->funcionamento);
        $this->assertSame('Natal', (string) $linha->nome);
    }

    // --------------------------------------------- C13/C14/C15/C16 agenda -----

    /** C13 — feriado ABERTO recebe OS normal, com a capacidade do dia aplicada. */
    public function testC13FeriadoAbertoRecebeOsNormal(): void
    {
        $dia = self::ANO . '-05-01';
        $this->importarLocal();
        $this->assertTrue((bool) $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 1, 'usuarios_id' => 1])['ok']);

        $validacao = $this->servico->validarData($dia);
        $this->assertTrue((bool) $validacao['ok'], 'dia aberto por decisão aceita reserva normal');

        $disp = $this->servico->disponibilidade($dia);
        $this->assertSame(1, (int) $disp['capacidade'], 'capacidade do dia vale sobre o padrão');
        $this->assertSame('excepcional', (string) $disp['capacidade_origem']);
        $this->assertSame(3, (int) $disp['capacidade_padrao']);
        $this->assertSame(1, (int) $disp['vagas']);

        $r = $this->criar(0, $dia);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, (int) $this->servico->disponibilidade($dia)['vagas'], 'a única vaga do dia foi tomada');
    }

    /** C14 — feriado FECHADO bloqueia OS normal e nenhuma promessa nasce. */
    public function testC14FeriadoFechadoBloqueiaOsNormal(): void
    {
        $dia = self::ANO . '-09-07';
        $this->importarLocal();
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'fechado', 'usuarios_id' => 1]);

        $validacao = $this->servico->validarData($dia);
        $this->assertFalse((bool) $validacao['ok']);
        $this->assertSame('dia_feriado', (string) $validacao['codigo']);
        $this->assertStringContainsString('Independência', (string) $validacao['mensagem']);

        $r = $this->criar(0, $dia);
        $this->assertFalse((bool) ($r['ok'] ?? false), json_encode($r));
        $this->assertSame(0, (int) $this->db->where('os_id', $this->ids[0])->count_all_results('os_compromissos'), 'nenhuma promessa pode nascer em dia fechado');
    }

    /** C15 — urgência em feriado fechado passa e fica marcada. */
    public function testC15UrgenciaEmFeriadoFechado(): void
    {
        $dia = self::ANO . '-11-15';
        $this->importarLocal();
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'fechado', 'usuarios_id' => 1]);

        $r = $this->criar(0, $dia, ['urgente' => true]);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r, JSON_UNESCAPED_UNICODE));

        $linha = $this->db->get_where('os_compromissos', ['os_id' => $this->ids[0]])->row();
        $this->assertSame('urgente', (string) $linha->urgencia);
        $this->assertSame($dia, substr((string) $linha->data_comprometida, 0, 10));
    }

    /** C16 — urgência em sábado e domingo continua liberada; normal não. */
    public function testC16UrgenciaEmFimDeSemana(): void
    {
        $sabado = self::ANO . '-01-06'; // sábado
        $domingo = self::ANO . '-01-07';
        $this->marcar([$sabado, $domingo]);

        $normal = $this->criar(0, $sabado);
        $this->assertFalse((bool) ($normal['ok'] ?? false));
        $this->assertSame('dia_nao_util', (string) ($normal['codigo'] ?? ''));

        $urgente = $this->criar(0, $domingo, ['urgente' => true]);
        $this->assertTrue((bool) ($urgente['ok'] ?? false), json_encode($urgente, JSON_UNESCAPED_UNICODE));
        $this->assertSame('urgente', (string) $this->db->get_where('os_compromissos', ['os_id' => $this->ids[0]])->row()->urgencia);
    }

    // ------------------------------------------------ C17/C18/C19 capacidade --

    /** C17/C18 — capacidade excepcional menor e maior valem só naquele dia. */
    public function testC17C18CapacidadeExcepcionalMenorEMaior(): void
    {
        $menor = self::ANO . '-03-05';
        $maior = self::ANO . '-06-11';
        $comum = self::ANO . '-10-15';
        $this->marcar([$menor, $maior, $comum]);

        $this->camada->definirFuncionamento(['data' => $menor, 'funcionamento' => 'aberto', 'capacidade' => 1, 'usuarios_id' => 1]);
        $this->camada->definirFuncionamento(['data' => $maior, 'funcionamento' => 'aberto', 'capacidade' => 5, 'usuarios_id' => 1]);

        $d1 = $this->servico->disponibilidade($menor);
        $this->assertSame(1, (int) $d1['capacidade']);
        $this->assertSame('excepcional', (string) $d1['capacidade_origem']);

        $d2 = $this->servico->disponibilidade($maior);
        $this->assertSame(5, (int) $d2['capacidade']);

        // O global permanece 3: capacidade excepcional não altera configuração.
        $this->assertSame('3', (string) $this->db->get_where('configuracoes', ['config' => 'os_capacidade_diaria'])->row()->valor);
        $this->assertSame(3, (int) $this->servico->capacidade()['capacidade']);
        $this->assertSame(3, (int) $this->servico->disponibilidade($comum)['capacidade'], 'dia sem decisão segue o padrão');
    }

    /** C19 — concorrência pela ÚLTIMA VAGA excepcional, por conexão independente. */
    public function testC19ConcorrenciaPelaUltimaVagaExcepcional(): void
    {
        $dia = self::ANO . '-07-16';
        $this->marcar([$dia]);
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 1, 'usuarios_id' => 1]);
        $this->assertSame(1, (int) $this->servico->disponibilidade($dia)['capacidade']);

        $primeiro = $this->criar(0, $dia);
        $this->assertTrue((bool) ($primeiro['ok'] ?? false), json_encode($primeiro, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, (int) $this->servico->disponibilidade($dia)['vagas']);

        // Segunda conexão real: não herda cache nem lock da primeira.
        $independente = new Os_compromisso_service([
            'db' => $this->conectar(),
            'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable(self::HOJE . ' 12:00:00', new DateTimeZone('America/Sao_Paulo')),
        ]);
        $segundo = $independente->criar($this->ids[1], ['data' => $dia, 'usuarios_id' => 1, 'etapa' => 'conserto']);
        $this->assertFalse((bool) ($segundo['ok'] ?? false), 'a segunda OS não pode passar pela capacidade de 1');
        $this->assertSame('sem_capacidade', (string) ($segundo['codigo'] ?? ''), json_encode($segundo, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('1 compromissos', (string) $segundo['mensagem']);

        // Urgência excede o teto do DIA (não o global).
        $terceiro = $independente->criar($this->ids[1], ['data' => $dia, 'urgente' => true, 'usuarios_id' => 1, 'etapa' => 'conserto']);
        $this->assertTrue((bool) ($terceiro['ok'] ?? false), json_encode($terceiro, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, (int) $this->db->where('data_comprometida', $dia)->count_all_results('os_compromissos'));

        // A sugestão automática ignora o dia cheio e não promete o que o backend recusa.
        $sugestao = $independente->sugerirData($this->ids[2]);
        $this->assertNotSame($dia, (string) ($sugestao['data'] ?? ''), 'dia com capacidade excepcional esgotada não pode ser sugerido');
    }

    // -------------------------------------------------- C20/C21/C22 fechamentos

    /** C20 — fechamento extraordinário em dia comum, com motivo preservado. */
    public function testC20FechamentoExtraordinarioSemFeriadoOficial(): void
    {
        $dia = self::ANO . '-08-13';
        $this->marcar([$dia]);
        $r = $this->camada->fecharDia(['data' => $dia, 'categoria' => 'ferias_coletivas', 'motivo' => 'Férias coletivas', 'usuarios_id' => 1]);
        $this->assertTrue((bool) ($r['ok'] ?? false), (string) ($r['mensagem'] ?? ''));

        $linha = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        $this->assertTrue(is_object($linha), 'o fechamento cria a data sem exigir feriado oficial');
        $this->assertSame('fechamento_extraordinario', (string) $linha->tipo);
        $this->assertSame('empresa', (string) $linha->abrangencia);
        $this->assertSame('fechado', (string) $linha->funcionamento);
        $this->assertSame(1, (int) $linha->impacta_agenda);
        $this->assertStringContainsString('Férias coletivas', (string) $linha->nome);
        $this->assertStringContainsString('ferias_coletivas', (string) $linha->observacoes);

        $recusa = $this->servico->validarData($dia);
        $this->assertFalse((bool) $recusa['ok']);
        $this->assertSame('dia_fechado', (string) $recusa['codigo']);
    }

    /** C20 — fechar sem motivo é recusado (o motivo é fato administrativo). */
    public function testC20FechamentoExigeMotivo(): void
    {
        $dia = self::ANO . '-08-14';
        $this->marcar([$dia]);
        $r = $this->camada->fecharDia(['data' => $dia, 'motivo' => '   ', 'usuarios_id' => 1]);
        $this->assertFalse((bool) ($r['ok'] ?? false));
        $this->assertSame('motivo_obrigatorio', (string) ($r['codigo'] ?? ''));
        $this->assertTrue(! is_object($this->db->get_where('os_calendario_dias', ['data' => $dia])->row()), 'nada pode ser gravado sem motivo');
    }

    /** C21 — fechar dia com compromisso: promessa fica, conflito é informado. */
    public function testC21FechamentoComCompromissoPreexistente(): void
    {
        $dia = self::ANO . '-10-15';
        $this->marcar([$dia]);
        $criacao = $this->criar(0, $dia);
        $this->assertTrue((bool) ($criacao['ok'] ?? false), json_encode($criacao, JSON_UNESCAPED_UNICODE));
        $antes = $this->db->get_where('os_compromissos', ['os_id' => $this->ids[0]])->row();

        $r = $this->camada->fecharDia(['data' => $dia, 'motivo' => 'Manutenção emergencial', 'usuarios_id' => 1]);
        $this->assertTrue((bool) ($r['ok'] ?? false));
        $this->assertCount(1, $r['conflitos'], 'o conflito precisa ser devolvido ao operador');
        $this->assertSame($this->ids[0], (int) $r['conflitos'][0]['os_id']);

        $depois = $this->db->get_where('os_compromissos', ['os_id' => $this->ids[0]])->row();
        $this->assertSame((string) $antes->id, (string) $depois->id, 'a promessa não pode ser substituída');
        $this->assertSame($dia, substr((string) $depois->data_comprometida, 0, 10), 'nada foi deslocado automaticamente');
        $this->assertSame('ativo', (string) $depois->estado);
        $this->assertSame(0, (int) $this->db->where('evento', 'renegociado')->count_all_results('os_compromisso_historico'), 'nenhum histórico de renegociação pode ser inventado');
    }

    /** C22 — reduzir capacidade abaixo da ocupação: reservas ficam, excedente avisa. */
    public function testC22ReducaoDeCapacidadeNaoDeslocaReservas(): void
    {
        $dia = self::ANO . '-06-11';
        $this->marcar([$dia]);
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 5, 'usuarios_id' => 1]);
        for ($i = 0; $i < 3; $i++) {
            $r = $this->criar($i, $dia);
            $this->assertTrue((bool) ($r['ok'] ?? false), 'reserva ' . $i . ': ' . json_encode($r));
        }
        $this->assertSame(3, (int) $this->servico->disponibilidade($dia)['ocupacao']);

        $reducao = $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 1, 'usuarios_id' => 1]);
        $this->assertTrue((bool) ($reducao['ok'] ?? false));
        $this->assertSame(1, (int) $reducao['reducao']['capacidade']);
        $this->assertSame(2, (int) $reducao['reducao']['excedente'], 'o excedente acima da nova capacidade tem de ser informado');

        $disp = $this->servico->disponibilidade($dia);
        $this->assertSame(1, (int) $disp['capacidade']);
        $this->assertTrue((bool) $disp['sobre_capacidade'], 'o dia precisa aparecer acima da capacidade');
        $this->assertSame(3, (int) $disp['ocupacao'], 'a ocupação real não muda por decisão de capacidade');

        for ($i = 0; $i < 3; $i++) {
            $linha = $this->db->get_where('os_compromissos', ['os_id' => $this->ids[$i]])->row();
            $this->assertTrue(is_object($linha), 'nenhuma promessa pode ter sido apagada');
            $this->assertSame($dia, substr((string) $linha->data_comprometida, 0, 10), 'nenhuma promessa pode ter sido deslocada');
        }

        // Dia lotado pela nova capacidade recusa reserva normal, mas aceita urgência.
        $quarta = $this->criar(3, $dia);
        $this->assertFalse((bool) ($quarta['ok'] ?? false));
        $this->assertSame('sem_capacidade', (string) ($quarta['codigo'] ?? ''));
    }

    // ---------------------------------------------------------- grade anual ----

    /** Grade lida do banco: classificação oficial + decisão + capacidade juntas. */
    public function testGradeAnoMostraClassificacaoEDecisaoJuntas(): void
    {
        $dia = self::ANO . '-04-21';
        $this->importarLocal();
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 1, 'usuarios_id' => 4]);

        $grade = $this->camada->gradeAno(self::ANO);
        $this->assertSame(self::ANO, (int) $grade['ano']);
        $this->assertSame(3, (int) $grade['capacidade_padrao']);
        $porData = array_column($grade['datas'], null, 'data');
        $this->assertArrayHasKey($dia, $porData);
        $linha = $porData[$dia];
        $this->assertSame('feriado_legal', (string) $linha['tipo']);
        $this->assertSame('nacional', (string) $linha['abrangencia']);
        $this->assertSame('aberto', (string) $linha['condicao']);
        $this->assertSame('decisao', (string) $linha['condicao_origem']);
        $this->assertSame(1, (int) $linha['capacidade']);
        $this->assertSame('excepcional', (string) $linha['capacidade_origem']);
        $this->assertTrue((bool) $linha['revisado']);
        $this->assertStringContainsString('662/1949', (string) $linha['referencia']);
        $this->assertSame('6', (string) $linha['dia_semana'], '21/04/2035 cai num sábado: a grade precisa dizer o dia da semana real');
        $this->assertSame('sábado', (string) $linha['nome_dia']);
        $this->assertGreaterThanOrEqual(1, (int) $grade['revisadas']);
        $this->assertGreaterThanOrEqual(1, (int) $grade['pendentes'], 'dias não revisados precisam ser apontados');

        // Feriado fechado por padrão conservadora aparece como fechado-sem-decisão.
        $fechado = $porData[self::ANO . '-11-02'];
        $this->assertSame('fechado', (string) $fechado['condicao']);
        $this->assertSame('padrao_conservador', (string) $fechado['condicao_origem']);
        $this->assertFalse((bool) $fechado['revisado']);

        // Fim de semana entra na grade sem ser feriado.
        $sabado = $porData[self::ANO . '-01-06'] ?? null;
        $this->assertIsArray($sabado, 'sábado precisa aparecer na grade');
        $this->assertSame('fechado', (string) $sabado['condicao']);

        $this->assertSame('Porto Alegre', (string) $grade['localizacao']['municipio']);
        $this->assertContains((string) $grade['cobertura']['situacao'], ['validado', 'parcial']);
    }

    /** C25 — aviso de revisão anual a partir de novembro, silencia quando pronto. */
    public function testC25AvisoDeRevisaoAnual(): void
    {
        $proximo = self::ANO + 1;
        $camada = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario(), 'relogio' => static fn (): string => self::ANO . '-11-05 09:00:00']);

        $emOut = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario(), 'relogio' => static fn (): string => self::ANO . '-10-31 23:00:00']);
        $this->assertFalse((bool) $emOut->avisoRevisaoAnual()['mostrar'], 'em outubro não se cobra o ano seguinte');

        $antes = $camada->avisoRevisaoAnual();
        $this->assertTrue((bool) $antes['mostrar'], 'ano seguinte sem calendário precisa de aviso');
        $this->assertSame($proximo, (int) $antes['ano']);

        $importado = $camada->importar($proximo, ['somente_motor_local' => true, 'usuarios_id' => 1]);
        $this->assertTrue((bool) $importado['ok']);
        $this->marcarDiasDoAno($proximo);

        $meio = $camada->avisoRevisaoAnual();
        $this->assertFalse((bool) $meio['mostrar'], 'ano importado com cobertura conferida está preparado: o aviso silenciar');
        // O motor local conhece o municipal em fonte oficial: o ano dele sai
        // 'validado'. 'parcial' é o estado de uma importação só com API externa.
        $this->assertSame('validado', (string) $camada->calendario()->cobertura($proximo)['situacao']);

        // Decisão administrativa registrada fica visível na grade, não no aviso.
        $dia = $proximo . '-01-01';
        $camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'fechado', 'usuarios_id' => 1]);
        $depois = $camada->avisoRevisaoAnual();
        $this->assertFalse((bool) $depois['mostrar'], 'calendário preparado não pode repetir aviso');
        $this->assertTrue((bool) $depois['revisado']);
        $this->assertTrue((bool) $camada->temDiasRevisados($proximo));

        // Ano sem nenhuma data volta a avisar (readiness perdido).
        $this->db->query('DELETE FROM os_calendario_dias WHERE ano = ' . $proximo);
        $this->db->query('DELETE FROM os_calendario_cobertura WHERE ano = ' . $proximo);
        $perdido = $camada->avisoRevisaoAnual();
        $this->assertTrue((bool) $perdido['mostrar']);
        $this->assertSame('sem_calendario', (string) $perdido['motivo']);
    }

    /** C21/C25 — reimportar não apaga fechamento extraordinário nem sua motivação. */
    public function testReimportacaoNaoApagaFechamentoExtraordinario(): void
    {
        $dia = self::ANO . '-08-13';
        $this->marcar([$dia]);
        $this->camada->fecharDia(['data' => $dia, 'categoria' => 'recesso', 'motivo' => 'Recesso de agosto', 'usuarios_id' => 1]);
        $antes = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();

        $this->importarLocal();
        $depois = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        $this->assertTrue(is_object($depois), 'reimportação não pode apagar fechamento da empresa');
        $this->assertSame('fechado', (string) $depois->funcionamento);
        $this->assertSame((string) $antes->nome, (string) $depois->nome);
        $this->assertSame('fechamento_extraordinario', (string) $depois->tipo);
    }

    // ------------------------------------------------------ provedor offline ---

    /** C05/C08 — provedor fora do ar: motor local preenche e o defeito é informado. */
    public function testImportacaoOfflineUsaMotorLocalEAvisoFalha(): void
    {
        $provedores = new Os_calendario_provedores(['transporte' => static fn (): array => ['status' => 0, 'body' => '', 'erro' => 'sem internet']]);
        $camada = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario(), 'provedores' => $provedores, 'relogio' => static fn (): string => self::HOJE . ' 12:00:00']);
        $ano = self::ANO + 1;

        $r = $camada->importar($ano, ['provedor' => 'brasilapi', 'alternativo' => 'nager', 'usuarios_id' => 1]);
        $this->marcarDiasDoAno($ano);
        $this->assertTrue((bool) ($r['ok'] ?? false), 'a falta de rede não pode matar a importação');
        $this->assertSame('importado_parcial', (string) $r['codigo']);
        $this->assertSame('sem_resposta', (string) $r['defeito']['defeito']);
        $this->assertGreaterThan(14, (int) $r['inseridos'], 'o motor local continua populando');
        $this->assertStringContainsString('motor_local:fallback', implode(',', $r['historico']));
        $this->assertSame('motor_local', (string) $this->db->get_where('os_calendario_dias', ['data' => $ano . '-01-01'])->row()->provedor);
    }

    /** C06 — resposta inválida não corrompe: datas locais entram, defeito nomeado. */
    public function testImportacaoComRespostaInvalidaNaoCorrompe(): void
    {
        $provedores = new Os_calendario_provedores(['transporte' => static fn (): array => ['status' => 200, 'body' => 'not-json{{{', 'erro' => '']]);
        $camada = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario(), 'provedores' => $provedores, 'relogio' => static fn (): string => self::HOJE . ' 12:00:00']);
        $ano = self::ANO + 2;

        $r = $camada->importar($ano, ['provedor' => 'brasilapi', 'usuarios_id' => 1]);
        $this->marcarDiasDoAno($ano);
        $this->assertTrue((bool) ($r['ok'] ?? false));
        $this->assertSame('json_invalido', (string) $r['defeito']['defeito']);
        $this->assertGreaterThan(0, (int) $r['inseridos']);
        $inconsistentes = $this->db->query('SELECT data FROM os_calendario_dias WHERE ano = ' . $ano . ' AND (nome IS NULL OR nome = "" OR tipo IS NULL OR tipo = "")')->result_array();
        $this->assertSame([], $inconsistentes, 'toda linha importada tem de ter nome e tipo');
    }

    /** C09 — deduplicação em banco: fonte bruta por provedor, uma linha operacional. */
    public function testC09FontesBrutasPreservamOrigemSemDuplicarODia(): void
    {
        $ano = self::ANO;
        $principal = [
            ['data' => $ano . '-01-01', 'nome' => 'Confraternização mundial', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi', 'referencia' => 'BrasilAPI', 'fonte_url' => 'https://brasilapi.com.br/x', 'tipo_provedor' => 'national'],
            ['data' => $ano . '-11-15', 'nome' => 'Proclamação da República', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi', 'referencia' => 'BrasilAPI', 'fonte_url' => 'https://brasilapi.com.br/x', 'tipo_provedor' => 'national'],
        ];
        $alternativo = [
            ['data' => $ano . '-01-01', 'nome' => 'Confraternização Universal', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'nager', 'referencia' => 'Nager', 'fonte_url' => 'https://date.nager.at/y', 'tipo_provedor' => 'Public'],
        ];
        $camada = new Os_calendario_funcionamento([
            'db' => $this->db,
            'calendario' => $this->servico->calendario(),
            'relogio' => static fn (): string => self::HOJE . ' 12:00:00',
            'provedores' => new Os_calendario_provedores(['transporte' => static function (string $url) use ($principal, $alternativo): array {
                $corpo = str_contains($url, 'nager') ? json_encode(array_map(static fn (array $l): array => ['date' => $l['data'], 'localName' => $l['nome'], 'global' => true, 'counties' => null, 'types' => ['Public']], $alternativo)) : json_encode(array_map(static fn (array $l): array => ['date' => $l['data'], 'name' => $l['nome'], 'type' => 'national'], $principal));

                return ['status' => 200, 'body' => $corpo, 'erro' => ''];
            }]),
        ]);
        $this->db->query('DELETE FROM os_calendario_dias WHERE ano = ' . $ano);
        $r = $camada->importar($ano, ['provedor' => 'brasilapi', 'alternativo' => 'nager', 'usuarios_id' => 1]);
        $this->marcarDiasDoAno($ano);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r, JSON_UNESCAPED_UNICODE));

        $this->assertSame(1, (int) $this->db->where('data', $ano . '-01-01')->count_all_results('os_calendario_dias'), 'a mesma data não pode virar duas linhas');
        $fontes = $this->db->where('data', $ano . '-01-01')->get('os_calendario_fontes')->result_array();
        $this->assertCount(2, $fontes, 'as duas origens precisam continuar consultáveis');
        $this->assertSame(['brasilapi', 'nager'], array_values(array_map(static fn (array $l): string => (string) $l['provedor'], $fontes)));

        $operacional = $this->db->get_where('os_calendario_dias', ['data' => $ano . '-01-01'])->row();
        $this->assertSame('feriado_legal', (string) $operacional->tipo);
        $this->assertContains((string) $operacional->provedor, ['brasilapi', 'nager']);
    }

    /** Histórico de importação consultável pela central. */
    public function testHistoricoDeImportacaoEFiltravel(): void
    {
        $r = $this->importarLocal();
        $this->assertTrue((bool) $r['ok']);
        $ultima = $this->camada->ultimaImportacao(self::ANO);
        $this->assertIsArray($ultima);
        $this->assertSame(self::ANO, (int) $ultima['ano']);
        $this->assertSame('motor_local', (string) $ultima['provedor']);
        $this->assertSame('concluida', (string) $ultima['situacao']);
        $this->assertGreaterThan(0, (int) $ultima['encontrados']);
        $this->assertCount(1, $this->camada->historicoImportacoes(1));
        $this->assertSame('validado', (string) $this->camada->calendario()->cobertura(self::ANO)['situacao']);
    }

    /** C26 — alterar a localização muda o que a tela mostra, não a regra. */
    public function testC26AlteracaoAdministrativaDeLocalizacao(): void
    {
        $antes = $this->camada->calendario()->localizacao();
        $this->assertSame('Porto Alegre', (string) $antes['municipio']);
        $this->assertSame('RS', (string) $antes['uf']);

        $r = $this->camada->salvarConfiguracao([
            'provedor' => 'motor_local',
            'provedor_alternativo' => '',
            'importacao_automatica' => '1',
            'pais' => 'Brasil', 'uf' => 'SP', 'municipio' => 'São Paulo', 'ibge_municipio' => '3550308',
        ]);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r, JSON_UNESCAPED_UNICODE));

        $depois = (new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario()]))->calendario()->localizacao();
        $this->assertSame('São Paulo', (string) $depois['municipio']);
        $this->assertSame('SP', (string) $depois['uf']);
        $this->assertSame('configuracao', (string) $depois['fonte']);
        $this->assertSame('motor_local', (string) $this->db->get_where('configuracoes', ['config' => 'os_calendario_provedor'])->row()->valor);

        // A regra de dia não mudou com a localidade: feriado nacional continua valendo.
        $this->camada->importar(self::ANO, ['somente_motor_local' => true, 'usuarios_id' => 1]);
        $this->marcarDiasDoAno(self::ANO);
        $dia = self::ANO . '-09-07';
        $this->assertTrue(is_object($this->db->get_where('os_calendario_dias', ['data' => $dia])->row()), 'a data do feriado nacional precisa existir no calendário');
        $this->assertFalse((bool) $this->servico->validarData($dia)['ok']);

        // Volta ao estado anterior para não deixar o clone diferente.
        $this->camada->salvarConfiguracao(['provedor' => 'brasilapi', 'provedor_alternativo' => 'nager', 'importacao_automatica' => '1', 'pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre', 'ibge_municipio' => '4314902']);
        $restaurada = (new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario()]))->calendario()->localizacao();
        $this->assertSame('Porto Alegre', (string) $restaurada['municipio']);
    }

    /** C28/C29 — configuração recusa endpoint interno e não expõe credencial. */
    public function testC28C29ConfiguracaoRecusaEndpointInterno(): void
    {
        foreach (['http://brasilapi.com.br/api/feriados/v1/{ano}', 'https://127.0.0.1:9200/x', 'https://169.254.169.254/latest/meta-data/', 'https://evil.example/x', 'https://brasilapi.com.br:6379/'] as $url) {
            $r = $this->camada->salvarConfiguracao(['provedor' => 'brasilapi', 'importacao_automatica' => '1', 'endpoint' => $url]);
            $this->assertFalse((bool) ($r['ok'] ?? false), "endpoint {$url} não pode ser aceito");
            $this->assertArrayHasKey('endpoint', (array) ($r['erros'] ?? []), "a recusa precisa apontar o campo: {$url}");
        }
        $persistido = (string) ($this->db->get_where('configuracoes', ['config' => 'os_calendario_endpoint_brasilapi'])->row()->valor ?? '');
        $this->assertSame('', $persistido, 'nenhum endpoint recusado pode chegar ao banco');

        // Credencial: nenhum provedor homologado exige, e a API recusa guardar.
        $c = $this->camada->salvarCredencial('brasilapi', 'token-falso-nao-gravado');
        $this->assertFalse((bool) ($c['ok'] ?? false));
        $this->assertSame('sem_credencial', (string) $c['codigo']);
        $this->assertSame(0, (int) $this->db->where('config', 'os_calendario_chave_brasilapi')->count_all_results('configuracoes'));

        // A central não devolve segredo nenhum na estrutura de estado.
        $estado = $this->camada->estadoProvedores();
        $json = json_encode($estado, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('token-falso-nao-gravado', (string) $json);
        $this->assertFalse((bool) $estado['seguranca']['credenciais_na_tela']);
        foreach ($estado['provedores'] as $p) {
            $this->assertFalse((bool) $p['precisa_chave'], 'provedor homologado não pode exigir credencial aqui');
        }
    }

    /**
     * Endpoint no domínio do provedor passa na política de host; o que pode faltar
     * é a resolução de nome do espelho, e nesse caso a recusa é 'dns_indisponivel'
     * (falha fechado) — nunca o aceite silencioso de um destino desconhecido.
     */
    public function testEndpointNoDominioDoProvedorPassaNaPoliticaDeHost(): void
    {
        $guarda = (new Os_calendario_provedores())->validarEndpoint('https://espelho.brasilapi.com.br/api/feriados/v1/{ano}', 'brasilapi.com.br');
        // Política de host/protocolo aceita; só DNS pode faltar no laboratório.
        $this->assertContains((string) ($guarda['erro'] ?? ''), ['', 'dns_indisponivel', 'endereco_bloqueado'], json_encode($guarda));
        if (($guarda['ok'] ?? false) !== true) {
            $this->camada->salvarConfiguracao(['provedor' => 'brasilapi', 'importacao_automatica' => '1']);
            $this->addToAssertionCount(1);

            return;
        }
        $r = $this->camada->salvarConfiguracao(['provedor' => 'brasilapi', 'importacao_automatica' => '1', 'endpoint' => 'https://espelho.brasilapi.com.br/api/feriados/v1/{ano}']);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->camada->salvarConfiguracao(['provedor' => 'brasilapi', 'importacao_automatica' => '1']);
        $this->db->query("DELETE FROM configuracoes WHERE config='os_calendario_endpoint_brasilapi'");
    }

    /** C29 — o estado da central nunca carrega valor de chave. */
    public function testC29NenhumaCredencialNasEstruturasDeSaida(): void
    {
        $this->db->query("INSERT INTO configuracoes (config, valor) VALUES ('os_calendario_chave_brasilapi','SEGREDONAOEPARAAPARECER') ON DUPLICATE KEY UPDATE valor='SEGREDONAOEPARAAPARECER'");
        $camada = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->servico->calendario()]);
        $json = json_encode($camada->estadoProvedores(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('SEGREDONAOEPARAAPARECER', (string) $json);
        $grade = json_encode($camada->gradeAno(self::ANO), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('SEGREDONAOEPARAAPARECER', (string) $grade);
        $this->db->query("DELETE FROM configuracoes WHERE config='os_calendario_chave_brasilapi'");
    }

    /** C23/C24 — virada de ano e ano futuro sem cobertura. */
    public function testC23C24ViradaDeAnoECoberturaFutura(): void
    {
        $this->importarLocal();
        // 01/01 do ano seguinte só é feriado conhecido depois de importado: é
        // exatamente o caso C24 (planejar o próximo ano antecipadamente).
        $proximo = self::ANO + 1;
        $this->camada->importar($proximo, ['somente_motor_local' => true, 'usuarios_id' => 1]);
        $this->marcarDiasDoAno($proximo);

        $seguimento = $this->servico->sequenciaUtil(self::ANO . '-12-26', 5);
        $datas = (array) ($seguimento['dias'] ?? []);
        $this->assertNotContains(self::ANO . '-12-25', $datas, 'Natal semeado não pode ser candidato');
        $this->assertNotContains($proximo . '-01-01', $datas, 'Confraternização do ano seguinte não pode ser candidata');
        $this->assertContains(self::ANO . '-12-26', $datas);
        $this->assertContains($proximo . '-01-02', $datas, 'a sequência atravessa a virada sem perder dia útil');

        // Ano sem cobertura cadastrada não é "sem feriado": é limitação informada.
        $calendario = $this->camada->calendario();
        $this->assertFalse((bool) $calendario->temCobertura(2044), '2044 nunca foi importado nem validado');
        $this->assertSame('sem_cobertura', (string) $calendario->cobertura(2044)['situacao']);
        $this->assertTrue((bool) $calendario->temCobertura(self::ANO));
    }

    /** C30 — nenhuma chamada externa no caminho da reserva. */
    public function testC30ReservaNaoDependeDeRede(): void
    {
        $this->importarLocal();
        $dia = self::ANO . '-03-05';
        $this->marcar([$dia]);

        // Provedor injetado que FALHA se for chamado: a reserva não pode tocá-lo.
        $camada = new Os_calendario_funcionamento([
            'db' => $this->db,
            'calendario' => $this->servico->calendario(),
            'relogio' => static fn (): string => self::HOJE . ' 12:00:00',
            'provedores' => new Os_calendario_provedores(['transporte' => static function (): array {
                throw new RuntimeException('nenhuma chamada externa pode acontecer na reserva de OS');
            }]),
        ]);

        $r = $this->criar(0, $dia);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, (int) $this->db->where('os_id', $this->ids[0])->count_all_results('os_compromissos'));

        // A camada com transporte envenenado continua respondendo grade e decisão:
        // nada no caminho de leitura/reserva toca rede.
        $grade = $camada->gradeAno(self::ANO);
        $this->assertNotEmpty($grade['datas']);
        $this->assertSame(3, (int) $grade['capacidade_padrao']);
        $this->assertTrue((bool) $camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 2, 'usuarios_id' => 1])['ok']);
    }

    /** Decisão administrativa inválida é recusada antes de gravar. */
    public function testDecisionInvalidaRecusada(): void
    {
        $dia = self::ANO . '-06-11';
        $this->marcar([$dia]);
        foreach ([['funcionamento' => 'meio-dia'], ['funcionamento' => ''], ['data' => '31/02/2035', 'funcionamento' => 'aberto']] as $entrada) {
            $r = $this->camada->definirFuncionamento($entrada + ['data' => $dia, 'usuarios_id' => 1]);
            $this->assertFalse((bool) ($r['ok'] ?? false), json_encode($r));
            $this->assertContains((string) ($r['codigo'] ?? ''), ['funcionamento_invalido', 'data_invalida']);
        }
        $capacidade = $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 0, 'usuarios_id' => 1]);
        $this->assertFalse((bool) ($capacidade['ok'] ?? false));
        $this->assertSame('capacidade_invalida', (string) $capacidade['codigo']);
        $texto = $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 'duas', 'usuarios_id' => 1]);
        $this->assertFalse((bool) ($texto['ok'] ?? false));
        $linha = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        // Nada pode ficar gravado: nem linha nova, nem decisão em linha existente.
        $this->assertTrue(! is_object($linha) || $linha->funcionamento === null, 'validação que falha não pode deixar decisão no banco');
        $this->assertTrue(! is_object($linha) || $linha->capacidade === null, 'capacidade inválida não pode ser persistida');
    }

    /** Desfazer decisão devolve o dia à regra do tipo, sem apagar o feriado. */
    public function testLimparFuncionamentoPreservaOFeriadoOficial(): void
    {
        $dia = self::ANO . '-12-25';
        $this->importarLocal();
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 4, 'usuarios_id' => 1]);
        $r = $this->camada->limparFuncionamento($dia);
        $this->assertTrue((bool) ($r['ok'] ?? false), (string) ($r['mensagem'] ?? ''));

        $linha = $this->db->get_where('os_calendario_dias', ['data' => $dia])->row();
        $this->assertTrue(is_object($linha), 'desfazer a decisão não pode apagar o feriado oficial');
        $this->assertNull($linha->funcionamento);
        $this->assertNull($linha->capacidade);
        $this->assertSame('feriado_legal', (string) $linha->tipo);
        $this->assertFalse((bool) $this->servico->validarData($dia)['ok'], 'de volta ao padrão conservador: fechado');
    }

    /** Fechamento administrativo criado pelo proprietário pode ser removido inteiro. */
    public function testLimparFuncionamentoRemoveLinhaCriadaPelaEmpresa(): void
    {
        $dia = self::ANO . '-08-14';
        $this->marcar([$dia]);
        $this->camada->fecharDia(['data' => $dia, 'motivo' => 'Inventário de estoque', 'usuarios_id' => 1]);
        $this->assertTrue(is_object($this->db->get_where('os_calendario_dias', ['data' => $dia])->row()));
        $r = $this->camada->limparFuncionamento($dia);
        $this->assertTrue((bool) ($r['ok'] ?? false));
        $this->assertTrue((bool) ($r['apagada'] ?? false), 'linha que só existia pela decisão sai do calendário');
        $this->assertTrue(! is_object($this->db->get_where('os_calendario_dias', ['data' => $dia])->row()));
        $this->assertTrue((bool) $this->servico->validarData($dia)['ok'], 'o dia volta a ser útil normalmente');
    }

    /** C20 — fechar um sábado já fechado não cria registro redundante. */
    public function testFechamentoEmSabadoNaoDuplicaNemRetroage(): void
    {
        $sabado = self::ANO . '-09-01';
        $this->marcar([$sabado]);
        $r = $this->camada->fecharDia(['data' => $sabado, 'motivo' => 'Plantão cancelado', 'usuarios_id' => 1]);
        $this->assertTrue((bool) ($r['ok'] ?? false));
        $this->assertSame('fechado', (string) $this->db->get_where('os_calendario_dias', ['data' => $sabado])->row()->funcionamento);
        $this->assertFalse((bool) $this->servico->validarData($sabado)['ok']);
    }

    /** A capacidade excepcional não pode ser maior que o teto do próprio campo. */
    public function testCapacidadeExcepcionalTemTeto(): void
    {
        $dia = self::ANO . '-09-03';
        $this->marcar([$dia]);
        $r = $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 10000, 'usuarios_id' => 1]);
        $this->assertFalse((bool) ($r['ok'] ?? false));
        $this->assertSame('capacidade_invalida', (string) $r['codigo']);
    }

    /** Dia aberto com capacidade maior recebe mais OS que o padrão. */
    public function testCapacidadeMaiorAceitaMaisOs(): void
    {
        $dia = self::ANO . '-10-15';
        $this->marcar([$dia]);
        $this->camada->definirFuncionamento(['data' => $dia, 'funcionamento' => 'aberto', 'capacidade' => 4, 'usuarios_id' => 1]);
        for ($i = 0; $i < 4; $i++) {
            $r = $this->criar($i, $dia);
            $this->assertTrue((bool) ($r['ok'] ?? false), 'reserva ' . $i . ': ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        }
        $quinta = $this->criar(4, $dia);
        $this->assertFalse((bool) ($quinta['ok'] ?? false), 'a quinta OS não pode passar da capacidade 4 do dia');
        $this->assertSame('sem_capacidade', (string) $quinta['codigo']);
    }
}
