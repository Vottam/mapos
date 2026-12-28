<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'models/Os_compromisso_model.php';

use PHPUnit\Framework\TestCase;

/**
 * Relatório gerencial de compromissos (B6) contra MySQL 8.4 real do laboratório.
 *
 * Cobre o que a fórmula pura não cobre: a ocupação lida do banco em DIAS ÚTEIS
 * OPERACIONAIS, o tempo de espera pela retirada vindo do evento canônico
 * (`os_finalizacoes.finalizado_em` + `os.dataEntrega`) e a promessa central do
 * relatório — nenhum número recomputado: os indicadores do relatório são os
 * MESMOS objetos que `qualidade()` devolve.
 *
 * Requer MAPOS_LAB_DB=1; sem isso fica skipped (nunca PASS falso). As asserções
 * são relativas ao próprio fixture (as suítes compartilham o clone) e todo dado
 * sintético vive em 2028, apagado no tearDown.
 */
final class OsRelatorioCompromissoDbTest extends TestCase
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
        $modelo = new Os_compromisso_model(['db' => $this->db]);
        if (! $modelo->esquemaPronto() || ! $modelo->finalizacoesProntas()) {
            $this->markTestSkipped('Clone sem as migrations 20261220120000/20261221130000.');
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
        // Dias de 2028 sem compromisso ativo são exclusively deste fixture; o limite
        // protege qualquer linha legítima do dataset.
        $this->db->query("DELETE FROM os_compromisso_dias WHERE data_agenda >= '2028-01-01' AND NOT EXISTS (SELECT 1 FROM os_compromissos WHERE data_comprometida = os_compromisso_dias.data_agenda)");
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
        // CI_DB_driver::escape_identifiers() memoiza o caractere de escape num
        // `static $preg_ec` do método (DB_driver.php:1417): se qualquer SQLite do
        // harness chamou primeiro no MESMO processo, um mysqli posterior passaria a
        // emitir aspas duplas (1064). As suítes de banco real rodam em processo
        // próprio por isso; o pin abaixo cobre a primeira chamada desta classe.
        $escape = new ReflectionProperty(CI_DB_driver::class, '_escape_char');
        $escape->setValue($db, '`');
        $db->protect_identifiers('os');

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

    /** @return array<string,mixed> */
    private function criarOs(string $prometida, array $extra = []): array
    {
        $this->diasUsados[] = $prometida;
        $r = $this->servico->criarOsComCompromisso(array_merge([
            'clientes_id' => $this->clienteId,
            'usuarios_id' => $this->tecnicoId,
            'dataInicial' => self::HOJE,
            'status' => 'Aberto',
            'faturado' => 0,
            'garantia_modelo' => 'por_item',
        ], $extra), array_merge(['data' => $prometida, 'etapa' => 'conserto', 'usuarios_id' => $this->tecnicoId], $extra['compromisso'] ?? []));
        if (($r['ok'] ?? false) && ! empty($r['os_id'])) {
            $this->osIds[] = (int) $r['os_id'];
        }

        return $r;
    }

    /** Dia de 2028 sem ocupação legada: o fixture precisa de denominador limpo. */
    private function diaLivre(string $inicio, string $fim): string
    {
        $cursor = new DateTimeImmutable($inicio, new DateTimeZone('America/Sao_Paulo'));
        $limite = new DateTimeImmutable($fim, new DateTimeZone('America/Sao_Paulo'));
        while ($cursor <= $limite) {
            $dia = $cursor->format('Y-m-d');
            $disp = $this->servico->disponibilidade($dia);
            if ((bool) ($disp['dia_util'] ?? false) && (int) ($disp['legado'] ?? 0) === 0 && (int) ($disp['ocupacao'] ?? 1) === 0) {
                return $dia;
            }
            $cursor = $cursor->modify('+1 day');
        }
        throw new RuntimeException('sem dia livre na janela ' . $inicio . '..' . $fim);
    }

    // ------------------------------------------------------------ capacidade --

    public function testOcupacaoDoPeriodoContaDiasUteisComCapacidadeConfigurada(): void
    {
        $dia = $this->diaLivre('2028-03-06', '2028-03-24');
        for ($i = 0; $i < 3; $i++) {
            $r = $this->criarOs($dia);
            $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        }

        $inicio = $dia;
        $fim = (new DateTimeImmutable($dia, new DateTimeZone('America/Sao_Paulo')))->modify('+4 day')->format('Y-m-d');
        $oc = $this->servico->ocupacaoDoPeriodo($inicio, $fim);

        // Oferta = dias ÚTEIS × capacidade, nunca dias corridos.
        $uteisEsperados = 0;
        $cursor = new DateTimeImmutable($inicio, new DateTimeZone('America/Sao_Paulo'));
        while ($cursor->format('Y-m-d') <= $fim) {
            if ($this->servico->diaUtil($cursor->format('Y-m-d'))) {
                $uteisEsperados++;
            }
            $cursor = $cursor->modify('+1 day');
        }
        $this->assertSame($uteisEsperados, $oc['dias_uteis'], 'oferta usa dias úteis operacionais');
        $this->assertSame($uteisEsperados * 3, $oc['oferecidas']);
        $this->assertSame(3, $oc['consumidas'], 'as três reservas do fixture');
        $this->assertSame(1, $oc['dias_esgotados'], 'o dia cheio aparece como esgotado');
        $this->assertSame(round(3 / $oc['oferecidas'] * 100, 1), $oc['percentual']);

        // `por_dia` só contém dias úteis (dia não útil não tem oferta).
        foreach (array_keys($oc['por_dia']) as $d) {
            $this->assertTrue($this->servico->diaUtil($d), $d . ' não é dia útil e não pode entrar na oferta');
        }
        $this->assertSame(3, $oc['por_dia'][$dia]['ocupacao']);
    }

    public function testOcupacaoDoPeriodoInvalidoNaoInventaNumero(): void
    {
        $invertido = $this->servico->ocupacaoDoPeriodo('2028-03-10', '2028-03-06');
        $this->assertSame(0, $invertido['oferecidas']);
        $this->assertNull($invertido['percentual'], 'intervalo invertido não produz percentual');

        $lixo = $this->servico->ocupacaoDoPeriodo('10/03/2028', '2028-03-10');
        $this->assertSame(0, $lixo['dias_uteis']);
        $this->assertNull($lixo['percentual']);
    }

    // ------------------------------------------------------------- retirada --

    public function testTempoAguardandoRetiradaUsaEventoCanonicoEDiasUteis(): void
    {
        $dia = $this->diaLivre('2028-04-03', '2028-04-21');
        $criada = $this->criarOs($dia);
        $this->assertTrue($criada['ok']);
        $idOs = (int) $criada['os_id'];
        $modelo = new Os_compromisso_model(['db' => $this->db]);

        // conclusão técnica 2ªfeira 2028-04-03 10:00, retirada 4ªfeira 2028-04-05.
        $modelo->registrarFinalizacao(['os_id' => $idOs, 'finalizado_em' => '2028-04-05 10:00:00', 'usuarios_id' => $this->tecnicoId]);
        $this->db->update('os', ['dataEntrega' => '2028-04-07'], ['idOs' => $idOs]);

        $ret = $this->servico->tempoAguardandoRetirada('2028-04-01', '2028-04-30', 100, $this->tecnicoId);
        $this->assertGreaterThanOrEqual(1, $ret['eventos']);
        $this->assertSame(2.0, $ret['media_dias_corridos'], '05/04 -> 07/04 = 2 dias corridos');
        $this->assertSame(2.0, $ret['media_dias_uteis'], 'ambos os dias são úteis: 2 dias úteis');
        $this->assertSame(2, $ret['max_dias_corridos']);

        // dataFinal (previsão) não pode entrar na conta: mover ONLY dataFinal não
        // altera nada, porque a fórmula lê dataEntrega.
        $this->db->update('os', ['dataFinal' => '2028-05-30'], ['idOs' => $idOs]);
        $depois = $this->servico->tempoAguardandoRetirada('2028-04-01', '2028-04-30', 100, $this->tecnicoId);
        $this->assertSame($ret['media_dias_corridos'], $depois['media_dias_corridos'], 'dataFinal é previsão, não retirada');
    }

    public function testEquipamentoAguardandoRetiradaContaComoAbertoAteOHoje(): void
    {
        $dia = $this->diaLivre('2028-05-01', '2028-05-26');
        $criada = $this->criarOs($dia);
        $idOs = (int) $criada['os_id'];
        $modelo = new Os_compromisso_model(['db' => $this->db]);
        $modelo->registrarFinalizacao(['os_id' => $idOs, 'finalizado_em' => '2028-05-08 09:00:00', 'usuarios_id' => $this->tecnicoId]);
        $this->db->query('UPDATE os SET dataEntrega = NULL WHERE idOs = ' . $idOs);

        $ret = $this->servico->tempoAguardandoRetirada('2028-05-01', '2028-05-31', 100, $this->tecnicoId);
        $this->assertGreaterThanOrEqual(1, $ret['aguardando'], 'sem dataEntrega o equipamento está aguardando');
        $this->assertNotNull($ret['media_dias_corridos']);
    }

    // ------------------------------------------------------ relatório gerencial --

    public function testRelatorioNaoRecomputaNenhumNumero(): void
    {
        $dia = $this->diaLivre('2028-06-05', '2028-06-30');
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->criarOs($dia)['ok']);
        }
        $filtro = ['de' => '2028-06-01', 'ate' => '2028-06-30', 'usuarios_id' => $this->tecnicoId];

        $rel = $this->servico->relatorioGerencial($filtro);
        $qual = $this->servico->qualidade($filtro);

        // Mesmo objeto, mesma fórmula: nenhum número é recalculado no relatório.
        $this->assertSame($qual['pontualidade_tecnica'], $rel['indicadores']['pontualidade_tecnica']);
        $this->assertSame($qual['confiabilidade_atendimento'], $rel['indicadores']['confiabilidade_atendimento']);
        $this->assertSame($qual['avaliaveis'], $rel['avaliaveis']);
        $this->assertSame($qual['compromissos'], $rel['compromissos']);
        $this->assertSame($qual['rotulo_amostra'], $rel['rotulo_amostra']);
        $this->assertSame($filtro['de'], $rel['periodo']['de']);
        $this->assertSame('2028-06-30', $rel['periodo']['ate']);
        $this->assertSame($this->tecnicoId, $rel['periodo']['responsavel']);
        $porTecnico = $qual['por_responsavel'][$this->tecnicoId] ?? ['avaliaveis' => 0, 'confiaveis' => 0];
        $this->assertSame((int) $porTecnico['avaliaveis'], (int) ($rel['por_responsavel'][0]['avaliaveis'] ?? 0));
        $this->assertSame((int) $porTecnico['confiaveis'], (int) ($rel['por_responsavel'][0]['confiaveis'] ?? 0));
        $this->assertGreaterThan(0, $rel['capacidade']['oferecidas']);
        $this->assertIsString($rel['gerado_em']);

        // as sete classificações aprovadas na especificação, sempre presentes
        $codigos = array_column($rel['classificacoes'], 'codigo');
        $this->assertSame(['adiantado', 'em_dia', 'atrasado', 'renegociado_tempestivo', 'renegociado_tardio', 'vencido_sem_resposta', 'cancelado'], $codigos);
        $distribuicao = (array) ($qual['distribuicao'] ?? []);
        foreach ($rel['classificacoes'] as $c) {
            $this->assertSame((int) ($distribuicao[$c['codigo']] ?? 0), $c['total'], $c['codigo'] . ' vem da fórmula, não de recontagem');
        }
    }

    public function testRelatorioOrdenaResponsaveisPorAmostraEOMotivoMaisFrequente(): void
    {
        $dia = $this->diaLivre('2028-07-03', '2028-07-28');
        $criada = $this->criarOs($dia);
        $idOs = (int) $criada['os_id'];
        $raiz = (int) $this->db->query('SELECT id FROM os_compromissos WHERE os_id = ' . $idOs . ' ORDER BY id ASC')->row()->id;

        // um acordo registrado com motivo vira estatística de renegociação
        $reneg = $this->servico->renegociar($idOs, [
            'data' => $this->diaLivre('2028-08-07', '2028-08-31'),
            'acordo_cliente' => 1,
            'motivo' => 'Aguardando peça importada.',
            'usuarios_id' => $this->tecnicoId,
        ]);
        $this->assertTrue($reneg['ok'], (string) ($reneg['mensagem'] ?? ''));

        // O acordo é fato da RENEGOCIAÇÃO (a linha que foi substituída). Se ele só
        // existir no histórico, a fórmula lê a linha encerrada sem acordo e empurra
        // o evento para `vencido_sem_resposta` — a oficina é penalizada por ter
        // avisado o cliente a tempo. Esta é a asserção que prende esse contrato.
        $encerrada = $this->db->query('SELECT estado, acordo_cliente, resolvido_em FROM os_compromissos WHERE id = ' . $raiz)->row();
        $this->assertSame('renegociado', (string) $encerrada->estado);
        $this->assertSame(1, (int) $encerrada->acordo_cliente, 'o acordo precisa estar na linha encerrada, que é o que a fórmula avalia');

        $rel = $this->servico->relatorioGerencial(['de' => '2028-07-01', 'ate' => '2028-08-31']);
        $balde = array_column($rel['classificacoes'], 'total', 'codigo');
        $this->assertSame(1, $balde['renegociado_tempestivo'], 'renegociação tempestiva com acordo conta como atendimento confiável');
        $this->assertSame(0, $balde['vencido_sem_resposta'], 'não pode virar "sem resposta"');

        $motivos = $rel['motivos_renegociacao'];
        $this->assertNotEmpty($motivos, 'a renegociação do fixture aparece no relatório');
        $totais = array_column($motivos, 'total');
        $ordenado = $totais;
        rsort($ordenado);
        $this->assertSame($ordenado, $totais, 'motivos vêm do mais frequente para o menos frequente');
        $this->assertSame('Aguardando peça importada.', $motivos[0]['motivo']);

        $porResp = $rel['por_responsavel'];
        $this->assertNotEmpty($porResp);
        $avaliaveis = array_column($porResp, 'avaliaveis');
        $desc = $avaliaveis;
        rsort($desc);
        $this->assertSame($desc, $avaliaveis, 'responsáveis ordenados por amostra');
        $this->assertArrayHasKey('nome', $porResp[0]);
    }

    public function testRelatorioSemInicioUsaNoventaDiasRelativosAoFimEPeriodosLongosNaoTruncam(): void
    {
        $rel = $this->servico->relatorioGerencial(['ate' => '2028-12-31']);
        $esperadoDe = (new DateTimeImmutable('2028-12-31', new DateTimeZone('America/Sao_Paulo')))->modify('-90 day')->format('Y-m-d');
        $this->assertSame($esperadoDe, $rel['periodo']['de'], '90 dias contam para trás do fim filtrado');
        $this->assertSame('2028-12-31', $rel['periodo']['ate']);

        $longo = $this->servico->ocupacaoDoPeriodo('2027-01-01', '2028-12-31');
        $this->assertSame(731, $longo['dias_corridos'], 'o contrato inclui o intervalo inteiro, sem teto de 370 dias');
        $this->assertGreaterThan(500, $longo['dias_uteis']);
    }

    public function testRelatorioVazioNaoSimulaTaxa(): void
    {
        // Janela sem nenhum compromisso: ausência de dados é declarada, 0% é mentira.
        $rel = $this->servico->relatorioGerencial(['de' => '2031-01-01', 'ate' => '2031-01-31']);
        $this->assertSame(0, $rel['avaliaveis']);
        $this->assertTrue($rel['sem_dados']);
        // O contrato do indicador é o objeto da fórmula: percentual null (nunca
        // 0% ou 100% inventados) e denominador zero explícito.
        $this->assertNull($rel['indicadores']['pontualidade_tecnica']['percentual']);
        $this->assertSame(0, $rel['indicadores']['pontualidade_tecnica']['denominador']);
        $this->assertNull($rel['indicadores']['confiabilidade_atendimento']['percentual']);
        $this->assertSame(0, $rel['indicadores']['confiabilidade_atendimento']['denominador']);
        $this->assertNull($rel['retirada']['media_dias_corridos']);
        $this->assertSame([], $rel['motivos_renegociacao']);
        $this->assertSame(0, $rel['capacidade']['consumidas']);
    }
}
