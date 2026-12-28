<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_calendario_operacional.php';
require_once APPPATH . 'libraries/Os_calendario_provedores.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';
require_once APPPATH . 'libraries/Os_compromisso_service.php';

/**
 * Modelo híbrido: classificação oficial x decisão operacional.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário com fixture (dias e coberturas injetados),
 * sem banco e sem rede — a mesma função de precedência que o serviço consulta em
 * produção. Os casos que precisam de gravação real (idempotência de importação,
 * concorrência pela última vaga, fechamento com promessa) estão em
 * `OsCalendarioInteligenteDbTest`, contra MySQL.
 */
final class OsCalendarioFuncionamentoTest extends TestCase
{
    /** @param array<string,array<string,mixed>> $dias */
    private function calendario(array $dias = []): Os_calendario_operacional
    {
        return new Os_calendario_operacional(['db' => null, 'dias' => $dias]);
    }

    private function servico(array $dias): Os_compromisso_service
    {
        return new Os_compromisso_service(['db' => null, 'modelo' => null, 'calendario' => $this->calendario($dias)]);
    }

    private function feriado(string $nome = 'Feriado', string $abrangencia = 'nacional', array $extra = []): array
    {
        // array_merge (não `+`): a união de array preservaria a chave da esquerda e
        // o override do fixture (tipo/abrangência) seria ignorado em silêncio.
        return array_merge(['tipo' => 'feriado_legal', 'nome' => $nome, 'abrangencia' => $abrangencia, 'impacta_agenda' => 1, 'referencia' => 'Lei de teste', 'origem' => 'lei'], $extra);
    }

    // -------------------------------------------------- C11 preservação oficial --

    /**
     * C11 — o feriado oficial permanece classificado quando a empresa decide
     * trabalhar: abrir 21/04 não apaga "feriado nacional" nem a referência legal.
     */
    public function testC11FeriadoAbertoPreservaClassificacaoOficial(): void
    {
        $linha = $this->feriado('Tiradentes', 'nacional', ['funcionamento' => 'aberto']);
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $linha);

        $this->assertTrue((bool) $s['util'], 'dia aberto por decisão recebe reserva normal');
        $this->assertSame('feriado_aberto', $s['motivo']);
        $this->assertSame('feriado_legal', $s['tipo'], 'a classificação oficial não muda com a decisão operacional');
        $this->assertSame('nacional', $s['abrangencia']);
        $this->assertSame('Lei de teste', $s['referencia']);
        $this->assertSame('Tiradentes', $s['nome']);
        $this->assertSame('aberto', $s['funcionamento']);
        $this->assertStringContainsString('aberto por decisão', $s['rotulo']);
    }

    /** Feriado fechado explicitamente continua indisponível para reserva normal. */
    public function testC11FeriadoFechadoExplicitoBloqueia(): void
    {
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-12-25', $this->feriado('Natal', 'nacional', ['funcionamento' => 'fechado']));
        $this->assertFalse((bool) $s['util']);
        $this->assertSame('feriado', $s['motivo']);
        $this->assertSame('feriado_legal', $s['tipo']);
    }

    /**
     * Sem decisão gravada (calendário anterior à migration ou fixture antigo) a
     * regra certificada vale exatamente como antes: nada muda por acidente.
     */
    public function testSemDecisaoAdministrativaAErmaAnteriorMantemValendo(): void
    {
        $antes = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $this->feriado('Tiradentes'));
        $this->assertFalse((bool) $antes['util']);
        $this->assertSame('feriado', $antes['motivo']);
        $this->assertNull($antes['funcionamento']);

        $util = Os_calendario_operacional::aplicaPrecedencia('2028-04-20', ['tipo' => 'feriado_legal', 'nome' => 'X', 'abrangencia' => 'nacional', 'impacta_agenda' => 0]);
        $this->assertTrue((bool) $util['util']);
    }

    /** Decisão mal escrita no banco não inverte nada: só aberto/fechado valem. */
    public function testFuncionamentoInvalidoEIgnoradoComSeguranca(): void
    {
        // Valores que NÃO dizem aberto/fechado não podem abrir um feriado legal.
        foreach (['', 'sim', '1', 'talvez', '0', 'abertoo', 'abert'] as $valor) {
            $s = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $this->feriado('Tiradentes', 'nacional', ['funcionamento' => $valor]));
            $this->assertFalse((bool) $s['util'], "valor «{$valor}» não pode abrir um feriado legal");
            $this->assertNull($s['funcionamento'], "valor «{$valor}» não é decisão reconhecida");
        }
        // Maiúscula/minúscula e espaço são a mesma decisão (a coluna vem de formulário).
        $esta = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $this->feriado('Tiradentes', 'nacional', ['funcionamento' => ' Aberto ']));
        $this->assertTrue((bool) $esta['util']);
        $fechado = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $this->feriado('Tiradentes', 'nacional', ['funcionamento' => 'FechadO']));
        $this->assertFalse((bool) $fechado['util']);
        $this->assertSame('fechado', $fechado['funcionamento']);
    }

    // ------------------------------------------------- C13/C14/C20 agendamento --

    /**
     * C13 — feriado em dia útil configurado ABERTO recebe OS normal e pode ser
     * sugerido: ele entra na sequência de dias úteis do calendário.
     */
    public function testC13FeriadoAbertoEntraNaSequenciaUtil(): void
    {
        $calendario = $this->calendario([
            '2028-04-20' => $this->feriado('Antes'),
            '2028-04-21' => $this->feriado('Tiradentes', 'nacional', ['funcionamento' => 'aberto']),
            '2028-04-24' => $this->feriado('Depois'),
        ]);
        $sequencia = $calendario->uteisEmSequencia('2028-04-19', 5, 30);

        $this->assertContains('2028-04-21', $sequencia['dias'], 'dia aberto por decisão é candidato normal');
        $this->assertNotContains('2028-04-24', $sequencia['dias'], 'feriado fechado sem decisão continua bloqueando');
        $this->assertNotContains('2028-04-22', $sequencia['dias'], 'sábado não entra na sequência');
        // Fixture: 20 e 24 são feriados bloqueantes, 21 está ABERTO por decisão,
        // 22/23 são fim de semana. Sequência correta: 19 qua, 21 sex, 25 ter, 26 qua, 27 qui.
        $this->assertSame(['2028-04-19', '2028-04-21', '2028-04-25', '2028-04-26', '2028-04-27'], $sequencia['dias']);
    }

    /** C14 — feriado FECHADO bloqueia a reserva normal com código nomeado. */
    public function testC14FeriadoFechadoBloqueiaReservaNormal(): void
    {
        $servico = $this->servico(['2028-04-21' => $this->feriado('Tiradentes', 'nacional', ['funcionamento' => 'fechado'])]);
        $validacao = $servico->validarData('2028-04-21');

        $this->assertFalse($validacao['ok']);
        $this->assertSame('dia_feriado', $validacao['codigo']);
        $this->assertStringContainsString('21/04/2028', $validacao['mensagem']);
        $this->assertStringContainsString('Tiradentes', $validacao['mensagem']);
    }

    /** Dia comum FECHADO (recesso/férias/manutenção) vira fechamento, não feriado. */
    public function testC20FechamentoExtraordinarioEmDiaComum(): void
    {
        $calendario = $this->calendario([
            '2028-07-10' => ['tipo' => 'fechamento_extraordinario', 'nome' => 'Recesso de julho', 'abrangencia' => 'empresa', 'impacta_agenda' => 1, 'funcionamento' => 'fechado', 'origem' => 'admin'],
        ]);
        $s = $calendario->situacao('2028-07-10');
        $this->assertFalse((bool) $s['util']);
        $this->assertSame('fechamento', $s['motivo']);
        $this->assertSame('empresa', $s['abrangencia']);

        $servico = $this->servico(['2028-07-10' => ['tipo' => 'fechamento_extraordinario', 'nome' => 'Manutenção', 'abrangencia' => 'empresa', 'impacta_agenda' => 1, 'funcionamento' => 'fechado']]);
        $this->assertSame('dia_fechado', $servico->validarData('2028-07-10')['codigo']);
    }

    /**
     * C20 — fechamento em SÁBADO/DOMINGO não precisa de feriado oficial: a data
     * existe pela decisão da empresa (abrangência `empresa`).
     */
    public function testFechamentoEmFimDeSemanaNaoExigeFeriado(): void
    {
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-07-15', [
            'tipo' => 'fechamento_extraordinario', 'nome' => 'Inventário', 'abrangencia' => 'empresa', 'impacta_agenda' => 1, 'funcionamento' => 'fechado',
        ]);
        $this->assertFalse((bool) $s['util']);
        $this->assertSame('fechamento', $s['motivo']);
    }

    /** Sábado ABERTO por decisão recebe OS normal (é assim que se trabalha num sábado). */
    public function testSabadoAbertoRecebeReservaNormal(): void
    {
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-07-15', [
            'tipo' => 'excecao_util', 'nome' => 'Sábado de mutirão', 'abrangencia' => 'empresa', 'impacta_agenda' => 0, 'funcionamento' => 'aberto',
        ]);
        $this->assertTrue((bool) $s['util']);
        $this->assertSame('excecao_util', $s['motivo'], 'a exceção declarada continua sendo o motivo nomeado');
    }

    // -------------------------------------------------- C17/C18 capacidade ------

    /** C17 — capacidade excepcional MENOR que a padrão vale só naquele dia. */
    public function testC17CapacidadeEspecificaNosobeOPadrao(): void
    {
        $f = new Os_calendario_funcionamento(['db' => null, 'config' => ['os_capacidade_diaria' => '3']]);
        $aberto = $this->feriado('Tiradentes', 'nacional', ['funcionamento' => 'aberto', 'capacidade' => 1]);
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $aberto);
        $efetiva = Os_compromisso_service::capacidadeDoDia($s, ['capacidade' => 3, 'valida' => true]);

        $this->assertSame(1, $efetiva['capacidade']);
        $this->assertSame('excepcional', $efetiva['origem']);
        $this->assertSame(3, $efetiva['padrao'], 'o global permanece 3: nada foi alterado');

        // Outro dia aberto, sem capacidade própria: volta ao padrão.
        $outro = Os_compromisso_service::capacidadeDoDia(Os_calendario_operacional::aplicaPrecedencia('2028-04-24', $this->feriado('Comum', 'nacional', ['funcionamento' => 'aberto'])), ['capacidade' => 3, 'valida' => true]);
        $this->assertSame(3, $outro['capacidade']);
        $this->assertSame('padrao', $outro['origem']);
    }

    /** C18 — capacidade excepcional MAIOR que a padrão também vale. */
    public function testC18CapacidadeMaiorQueOPadraoE(): void
    {
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-05-06', $this->feriado('Retomada', 'nacional', ['funcionamento' => 'aberto', 'capacidade' => 5]));
        $efetiva = Os_compromisso_service::capacidadeDoDia($s, ['capacidade' => 3, 'valida' => true]);
        $this->assertSame(5, $efetiva['capacidade']);
        $this->assertSame('excepcional', $efetiva['origem']);
    }

    /** Dia FECHADO não tem capacidade normal, mesmo com capacidade excepcional gravada. */
    public function testDiaFechadoNaoTemCapacidadeNormal(): void
    {
        $linha = $this->feriado('24/12', 'nacional', ['funcionamento' => 'fechado', 'capacidade' => 2]);
        $s = Os_calendario_operacional::aplicaPrecedencia('2028-12-24', $linha);
        $this->assertFalse((bool) $s['util']);
        $this->assertNull($s['capacidade'], 'capacidade de dia fechado não é exposta como vaga');

        $efetiva = Os_compromisso_service::capacidadeDoDia($s, ['capacidade' => 3, 'valida' => true]);
        $this->assertSame(3, $efetiva['capacidade'], 'sem dia útil, quem decide a recusa é a situação do dia, não o número');
        $this->assertSame('padrao', $efetiva['origem']);
    }

    /** Capacidade padrão ausente/inválida continua falhando fechado (regra certificada). */
    public function testCapacidadePadraoInvalidaNaoInventaNumero(): void
    {
        $f = new Os_calendario_funcionamento(['db' => null, 'config' => ['os_capacidade_diaria' => '0']]);
        $this->assertNull($f->capacidadePadrao(), 'zero não é capacidade configurada');
        $f2 = new Os_calendario_funcionamento(['db' => null, 'config' => []]);
        $this->assertNull($f2->capacidadePadrao());
        $f3 = new Os_calendario_funcionamento(['db' => null, 'config' => ['os_capacidade_diaria' => 'abc']]);
        $this->assertNull($f3->capacidadePadrao());
        $f4 = new Os_calendario_funcionamento(['db' => null, 'config' => ['os_capacidade_diaria' => '7']]);
        $this->assertSame(7, $f4->capacidadePadrao());
    }

    // --------------------------------------------------- C22/C23/C24/C25 ------

    /** C23 — virada de ano: o feriado de janeiro não contamina dezembro do ano anterior. */
    public function testC23ViradaDeAno(): void
    {
        $calendario = $this->calendario([
            '2027-12-24' => $this->feriado('Véspera de Natal', 'municipal', ['abrangencia' => 'municipal', 'impacta_agenda' => 0, 'tipo' => 'ponto_facultativo']),
            '2027-12-23' => $this->feriado('Recesso antecipado', 'empresa', ['abrangencia' => 'empresa', 'tipo' => 'fechamento_extraordinario', 'impacta_agenda' => 1, 'funcionamento' => 'fechado']),
            '2028-01-01' => $this->feriado('Confraternização', 'nacional', ['funcionamento' => 'fechado']),
        ]);
        $sequencia = $calendario->uteisEmSequencia('2027-12-22', 4, 20);
        $this->assertContains('2027-12-24', $sequencia['dias'], 'ponto facultativo sem decisão continua útil');
        $this->assertNotContains('2027-12-23', $sequencia['dias'], 'fechamento por decisão sai da sequência');
        $this->assertNotContains('2028-01-01', $sequencia['dias'], 'feriado fechado por decisão não é candidato');
        // 22 qua útil, 23 fechado por decisão, 24 sexta facultativa sem decisão útil,
        // 25/26 fim de semana, 27/28 úteis.
        $this->assertSame(['2027-12-22', '2027-12-24', '2027-12-27', '2027-12-28'], $sequencia['dias']);
    }

    /** C24 — ano futuro sem linhas: a ausência é reportada como sem cobertura. */
    public function testC24AnoFuturoSemCoberturaNaoEFalsaAusencia(): void
    {
        $calendario = new Os_calendario_operacional(['db' => null, 'dias' => [], 'coberturas' => [2028 => ['ano' => 2028, 'situacao' => 'validado']]]);
        $this->assertTrue($calendario->temCobertura(2028));
        $this->assertFalse($calendario->temCobertura(2031), 'sem registro de cobertura o ano é limitação informada');
        // Sem banco não há como AFIRMAR ausência conferida: o contrato é
        // 'desconhecida' (regra H20 já certificada). 'sem_cobertura' exige esquema.
        $this->assertSame('desconhecida', $calendario->cobertura(2031)['situacao']);
        $this->assertSame('validado', $calendario->cobertura(2028)['situacao']);

        // Com fixture vazio e sem banco o calendário não tem conhecimento próprio
        // (aplicável() falso): a sequência cai na regra de semana e não afirma
        // cobertura nenhuma — é o contrato H20, não uma regressão.
        $sequencia = $calendario->uteisEmSequencia('2031-01-01', 2, 20);
        $this->assertSame([], $sequencia['sem_cobertura'], 'sem conhecimento próprio nada é afirmado');
        $this->assertSame(['2031-01-01', '2031-01-02'], $sequencia['dias']);

        // Com calendário aplicável (fixture com dias) e cobertura cadastrada só para
        // 2028, atravessar 2031 tem de reportar 2031 como sem cobertura.
        $aplicavel = $this->calendario(
            ['2028-01-01' => ['tipo' => 'feriado_legal', 'nome' => 'X', 'abrangencia' => 'nacional', 'impacta_agenda' => 1]],
            [2028 => ['ano' => 2028, 'situacao' => 'validado']]
        );
        $cruzada = $aplicavel->uteisEmSequencia('2031-01-02', 2, 20);
        $this->assertSame([2031], $cruzada['sem_cobertura'], 'ano atravessado sem cobertura cadastrada precisa ser informado');
    }

    /** C25 — aviso de revisão anual: a partir de novembro, e só quando falta algo. */
    public function testC25AvisoDeRevisaoAnual(): void
    {
        $calendario = new Os_calendario_operacional(['db' => null, 'dias' => [], 'coberturas' => [2029 => ['ano' => 2029, 'situacao' => 'sem_cobertura']]]);
        // Sem banco, `temDiasRevisados` é falso: o aviso tem de depender disso.
        $f = new Os_calendario_funcionamento(['db' => null, 'calendario' => $calendario, 'relogio' => static fn (): string => '2028-11-05 09:00:00']);
        $aviso = $f->avisoRevisaoAnual();
        $this->assertTrue((bool) $aviso['mostrar']);
        $this->assertSame(2029, $aviso['ano']);
        // Sem banco não há datas registradas no ano: o motivo honesto é a ausência
        // de calendário, não a de cobertura (que só se afirma com schema real).
        $this->assertSame('sem_calendario', $aviso['motivo']);
        $this->assertStringContainsString('2029', (string) $aviso['mensagem']);
        $this->assertStringContainsString('Configurações', (string) $aviso['mensagem']);

        $antes = (new Os_calendario_funcionamento(['db' => null, 'calendario' => $calendario, 'relogio' => static fn (): string => '2028-10-31 23:59:59']))->avisoRevisaoAnual();
        $this->assertFalse((bool) $antes['mostrar'], 'em outubro ainda não se cobra o ano seguinte');

        $pronto = new Os_calendario_funcionamento([
            'db' => null, 'relogio' => static fn (): string => '2028-12-01 08:00:00',
            'calendario' => new Os_calendario_operacional(['db' => null, 'dias' => [], 'coberturas' => [2029 => ['ano' => 2029, 'situacao' => 'validado']]]),
        ]);
        // Cobertura validada sozinha não prova que o calendário tem datas: sem
        // banco não há dias registrados, então o aviso continua (falha fechado).
        $avisoPronto = $pronto->avisoRevisaoAnual();
        $this->assertTrue((bool) $avisoPronto['mostrar']);
        $this->assertSame('sem_calendario', (string) $avisoPronto['motivo']);

        $invalida = (new Os_calendario_funcionamento(['db' => null, 'calendario' => $calendario]))->avisoRevisaoAnual('ontem');
        $this->assertFalse((bool) $invalida['mostrar']);
    }

    /** C26/C27 — o motor afirma apenas a lei da localidade configurada. */
    public function testMotorLocalMudaComALocalizacaoConfigurada(): void
    {
        $f = new Os_calendario_funcionamento(['db' => null]);

        $poa = $f->feriadosLocais(2028, ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre']);
        $this->assertTrue((bool) $poa['tem_estadual'], 'RS tem fonte estadual conhecida');
        $this->assertTrue((bool) $poa['tem_municipal'], 'Porto Alegre tem fonte municipal conhecida');
        $datasPoa = array_column($poa['feriados'], 'data');
        $this->assertContains('2028-09-20', $datasPoa, 'Farroupilha entra para RS');
        $this->assertContains('2028-02-02', $datasPoa, 'Navegantes entra para Porto Alegre');
        $municipaisPoa = array_filter($poa['feriados'], static fn (array $l): bool => $l['abrangencia'] === 'municipal');
        $this->assertNotCount(0, $municipaisPoa);

        // Mesma estrutura, outra localidade: federal continua; estadual/municipal não
        // são inventados. (Requisito §4/§6: não hardcodar, não presumir cobertura.)
        $sp = $f->feriadosLocais(2028, ['pais' => 'Brasil', 'uf' => 'SP', 'municipio' => 'São Paulo']);
        $this->assertFalse((bool) $sp['tem_estadual'], 'SP não tem fonte estadual cadastrada neste motor');
        $this->assertFalse((bool) $sp['tem_municipal'], 'São Paulo não tem fonte municipal cadastrada neste motor');
        $datasSp = array_column($sp['feriados'], 'data');
        $this->assertNotContains('2028-09-20', $datasSp, 'feriado do RS não pode aparecer para SP');
        $this->assertNotContains('2028-02-02', $datasSp);
        $this->assertContains('2028-09-07', $datasSp, 'feriado federal independe da localidade');
        $this->assertContains('2028-04-21', $datasSp);
        $nacionalSp = array_filter($sp['feriados'], static fn (array $l): bool => $l['abrangencia'] === 'nacional');
        // 9 pela lei: 1/1, 21/4, 1/5, 7/9, 12/10, 2/11, 15/11, 20/11, 25/12. Páscoa não
        // está no art. 1º da Lei nº 662/1949, portanto não entra como nacional.
        $this->assertCount(9, $nacionalSp);

        // Cobertura honesta: sem fonte local, o motor não afirma municipal.
        $coberturaSp = Os_calendario_provedores::avaliarCobertura($sp['feriados'], 'SP', $sp);
        $this->assertNotSame('validado', (string) $coberturaSp['situacao']);
        $this->assertNotEmpty($coberturaSp['faltando']);
        $coberturaPoa = Os_calendario_provedores::avaliarCobertura($poa['feriados'], 'RS', $poa);
        $this->assertSame('validado', (string) $coberturaPoa['situacao']);
        $this->assertSame([], $coberturaPoa['faltando']);

        // Acento não quebra a comparação de topônimo.
        $comAcento = $f->feriadosLocais(2028, ['uf' => 'rs', 'municipio' => 'PORTO ALEGRE']);
        $this->assertTrue((bool) $comAcento['tem_municipal'], 'normalização casa sigla e caixa diferentes');
        $semAcento = $f->feriadosLocais(2028, ['uf' => 'RS', 'municipio' => 'Porto Alegre']);
        $this->assertSame(array_column($comAcento['feriados'], 'data'), array_column($semAcento['feriados'], 'data'));

        // Fuso operacional: a camada inteira opera em America/Sao_Paulo.
        $this->assertSame('America/Sao_Paulo', Os_calendario_operacional::FUSO);
        $relogio = new DateTimeImmutable('2028-04-21 23:30:00', new DateTimeZone('UTC'));
        $local = $relogio->setTimezone(new DateTimeZone(Os_calendario_operacional::FUSO));
        $this->assertSame('2028-04-21', $local->format('Y-m-d'), 'feriado não muda de dia pelo fuso');
        $madrugada = (new DateTimeImmutable('2028-04-22 02:00:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(Os_calendario_operacional::FUSO));
        $this->assertSame('2028-04-21', $madrugada->format('Y-m-d'), '02:00 UTC ainda é 21/04 em São Paulo (UTC-3)');
    }

    /** C27 — fuso operacional é configurável, validado e nunca quebra a request. */
    public function testFusoOperacionalConfiguravel(): void
    {
        $this->assertSame('America/Sao_Paulo', Os_compromisso_prazo::fuso(), 'default certificado antes de qualquer definição');

        $esteTeste = $this;
        try {
            $this->assertTrue(Os_compromisso_prazo::definirFuso('America/Manaus'), 'identificador válido é aceito');
            $this->assertSame('America/Manaus', Os_compromisso_prazo::fuso());
            $this->assertInstanceOf(DateTimeZone::class, Os_compromisso_prazo::zona());

            // Um identificador inválido não pode lançar: estouraria painel, OS e
            // calendário inteiros, não só a tela que salvou o valor.
            $this->assertFalse(Os_compromisso_prazo::definirFuso('Marte/Olimpo'));
            $this->assertSame('America/Manaus', Os_compromisso_prazo::fuso(), 'valor recusado não altera o estado');
            $this->assertFalse(Os_compromisso_prazo::definirFuso(''));
            $this->assertFalse(Os_compromisso_prazo::definirFuso(null));
            $this->assertSame('America/Sao_Paulo', Os_compromisso_prazo::fuso(), 'vazio volta ao default');

            // O dia da OS é numerado no fuso operacional.
            Os_compromisso_prazo::definirFuso('Pacific/Kiritimati');
            $esteTeste->assertSame('Pacific/Kiritimati', Os_compromisso_prazo::fuso());
            $noFuso = (new DateTimeImmutable('2028-04-21 23:30:00', new DateTimeZone('UTC')))->setTimezone(Os_compromisso_prazo::zona());
            $esteTeste->assertSame('2028-04-22', $noFuso->format('Y-m-d'), 'UTC+14 já virou o dia');
            Os_compromisso_prazo::definirFuso('America/Sao_Paulo');
            $noBrasil = (new DateTimeImmutable('2028-04-21 23:30:00', new DateTimeZone('UTC')))->setTimezone(Os_compromisso_prazo::zona());
            $esteTeste->assertSame('2028-04-21', $noBrasil->format('Y-m-d'), 'UTC-3 ainda é 21/04');
        } finally {
            Os_compromisso_prazo::restaurarFuso();
        }
        $this->assertSame('America/Sao_Paulo', Os_compromisso_prazo::fuso(), 'restaurarFuso devolve o default para a suíte seguinte');
    }

    /** C26 — localização não é fixa: a regra é genérica, o topônimo é dado. */
    public function testC26LocalizacaoNaoEstaFixaNasRegras(): void
    {
        // Proibido: comparar/ramificar pelo NOME do município dentro de uma regra.
        // O nome pode existir como CHAVE de tabela de dados (a lei é de um lugar);
        // o que não pode é uma condição `if ($municipio === 'X')` decidindo comportamento.
        $proibidas = ["=== 'Porto Alegre'", "== 'Porto Alegre'", "!== 'Porto Alegre'", "in_array('Porto Alegre'", "\$municipio === '", "\$municipio == '"];
        $arquivos = ['Os_calendario_operacional.php', 'Os_calendario_funcionamento.php', 'Os_calendario_provedores.php', 'Os_compromisso_service.php', 'Os_compromisso_prazo.php'];
        foreach ($arquivos as $arquivo) {
            $codigo = (string) file_get_contents(APPPATH . 'libraries/' . $arquivo);
            foreach ($proibidas as $padrao) {
                $this->assertStringNotContainsString($padrao, $codigo, $arquivo . ' não pode condicionar regra ao nome do município');
            }
        }

        // A ramificação real é por TABELA de fonte conhecida: UF/município fora dela
        // simplesmente não têm camada afirmada (cobertura parcial declarada).
        $catalogo = (string) file_get_contents(APPPATH . 'libraries/Os_calendario_provedores.php');
        $this->assertStringContainsString('LEIS_ESTADUAIS', $catalogo);
        $this->assertStringContainsString('LEIS_MUNICIPAIS', $catalogo);
        $funcionamento = (string) file_get_contents(APPPATH . 'libraries/Os_calendario_funcionamento.php');
        $this->assertStringContainsString('isset(Os_calendario_provedores::LEIS_ESTADUAIS[$ufLocal])', $funcionamento);
        $this->assertStringContainsString('isset(Os_calendario_provedores::LEIS_MUNICIPAIS[$chaveMunicipio])', $funcionamento);

        // O município mora em configuração/dado, com a tabela `configuracoes` como
        // autoridade (nunca get_config()).
        $codigo = (string) file_get_contents(APPPATH . 'libraries/Os_calendario_operacional.php');
        $this->assertStringContainsString("get_where('configuracoes', ['config' => \$chave])", $codigo);
        $this->assertStringContainsString('os_calendario_municipio', $codigo);
        $this->assertSame('RS', Os_calendario_operacional::LOCALIZACAO_PADRAO['uf']);

        // Comportamento: a MESMA regra de dia vale para qualquer localidade.
        $a = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $this->feriado('Feriado municipal', 'municipal'));
        $b = Os_calendario_operacional::aplicaPrecedencia('2028-04-21', $this->feriado('Feriado estadual', 'estadual'));
        $this->assertFalse((bool) $a['util']);
        $this->assertFalse((bool) $b['util']);
        $this->assertSame('municipal', $a['abrangencia']);
        $this->assertSame('estadual', $b['abrangencia']);
    }

    /** C27 — fuso operacional: todas as datas nascem em America/São Paulo. */
    public function testC27FusoOperacional(): void
    {
        $this->assertSame('America/Sao_Paulo', Os_calendario_operacional::FUSO);
        $this->assertSame('America/Sao_Paulo', Os_compromisso_prazo::FUSO);
        $calendario = $this->calendario(['2028-04-21' => $this->feriado('Tiradentes')]);
        $este = $calendario->situacao('2028-04-21');
        $this->assertFalse((bool) $este['util']);
        // Feriado não se desloca por fuso: a data é lida como calendário, não timestamp.
        $this->assertSame('2028-04-21', $este['data']);
        $esteDia = (new DateTimeImmutable('2028-04-21T23:30:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(Os_calendario_operacional::FUSO));
        $this->assertSame('2028-04-21', $esteDia->format('Y-m-d'), '23:30 UTC ainda é 21/04 em São Paulo');
    }

    // -------------------------------------------------------- C30 autonomia -----

    /**
     * C30 — o motor local produz o calendário de um ano inteiro sem nenhuma
     * chamada externa: é a garantia de que a oficina opera sem internet.
     */
    public function testC30MotorLocalFuncionaSemRede(): void
    {
        $chamadas = 0;
        $provedores = new Os_calendario_provedores(['transporte' => static function () use (&$chamadas): array {
            $chamadas++;

            return ['status' => 0, 'body' => '', 'erro' => 'sem internet'];
        }]);
        $f = new Os_calendario_funcionamento(['db' => null, 'provedores' => $provedores, 'config' => [
            'os_calendario_provedor' => 'brasilapi',
            'os_calendario_provedor_alternativo' => 'nager',
            'os_capacidade_diaria' => '3',
        ], 'calendario' => new Os_calendario_operacional(['db' => null])]);

        $locais = $f->feriadosLocais(2028)['feriados'];
        $this->assertSame(0, $chamadas, 'o motor local não consulta nada');
        $this->assertGreaterThanOrEqual(15, count($locais));
        $datas = array_column($locais, 'data');
        foreach (['2028-01-01', '2028-04-21', '2028-09-07', '2028-12-25', '2028-09-20', '2028-02-02'] as $esperada) {
            $this->assertContains($esperada, $datas, "feriado oficial ausente do motor local: {$esperada}");
        }
        // Carnaval 2028 deriva da Páscoa (16abr2028) e não de 16/17 de fevereiro.
        $moveis = Os_calendario_operacional::moveisDoAno(2028);
        $this->assertContains($moveis['carnaval_segunda'], $datas);
        $this->assertNotContains('2028-02-16', $datas, 'Carnaval fixo em fevereiro estaria errado em 2028');

        // Estado da central também é consultável offline.
        $estado = $f->estadoProvedores();
        $this->assertSame('brasilapi', $estado['principal']);
        $this->assertCount(3, $estado['provedores'], 'dois provedores homologados + motor local');
        $this->assertSame('motor_local', (string) $estado['provedores'][0]['id']);
        $this->assertTrue((bool) $estado['provedores'][0]['municipal']);
        $this->assertTrue($estado['seguranca']['https_obrigatorio']);
    }

    /** Provedor cai no teste de conexão: o defeito é nomeado, não engolido. */
    public function testTestarConexaoOfflineReportaDefeito(): void
    {
        $provedores = new Os_calendario_provedores(['transporte' => static fn (): array => ['status' => 0, 'body' => '', 'erro' => 'timeout']]);
        $f = new Os_calendario_funcionamento(['db' => null, 'provedores' => $provedores, 'calendario' => new Os_calendario_operacional(['db' => null])]);
        $r = $f->testarConexao('brasilapi', 2028);
        $this->assertFalse((bool) $r['ok']);
        $this->assertSame('sem_resposta', $r['defeito']);

        $local = $f->testarConexao('motor_local', 2028);
        $this->assertTrue((bool) $local['ok']);
        $this->assertContains('municipal', $local['abrangencias'] ?? array_values(array_unique(array_column($local['feriados'] ?? [], 'abrangencia'))), 'o motor local é o único com municipal comprovado');
    }

    // ------------------------------------------------- confronto local x provedor

    /** O que a lei federal não conhece não vira feriado legal por declaração de API. */
    public function testConfrontoNaoPromoveDataDesconhecidaAFeriadoLegal(): void
    {
        $f = new Os_calendario_funcionamento(['db' => null, 'calendario' => new Os_calendario_operacional(['db' => null])]);
        $entrantes = [
            ['data' => '2028-03-19', 'nome' => 'Dia de São José', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi', 'referencia' => 'provedor'],
            ['data' => '2028-10-31', 'nome' => 'Dia do Evangélico', 'abrangencia' => 'municipal', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi', 'referencia' => 'provedor'],
        ];
        $saidas = $f->confrontarComRegrasLocais($entrantes, 2028, 'RS', 'Porto Alegre');
        $porData = array_column($saidas, null, 'data');

        $this->assertSame('a_revisar', $porData['2028-03-19']['natureza'], 'feriado regional de outros estados não é feriado nacional');
        $this->assertSame('indeterminada', $porData['2028-10-31']['abrangencia'], 'municipal não comprovado perde a abrangência');
    }

    /** Data que só o motor local conhece entra na importação (RS/POA não vêm de API). */
    public function testConfrontoCompletaComOMotorLocal(): void
    {
        $f = new Os_calendario_funcionamento(['db' => null, 'calendario' => new Os_calendario_operacional(['db' => null])]);
        $saidas = $f->confrontarComRegrasLocais([
            ['data' => '2028-01-01', 'nome' => 'Confraternização mundial', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi'],
        ], 2028, 'RS', 'Porto Alegre');
        $datas = array_column($saidas, 'data');

        $this->assertContains('2028-09-20', $datas, 'Farroupilha (lei do RS) precisa entrar mesmo sem provedor que a conheça');
        $this->assertContains('2028-02-02', $datas, 'Nossa Senhora dos Navegantes é municipal');
        $this->assertCount(count($datas), array_unique($datas), 'a mesma data não pode aparecer duas vezes');
    }

    /** Natureza dos candidatos conhecidos: faculdade de expediente não é feriado. */
    public function testNaturezaDistingueFacultativoDeFeriadoLegal(): void
    {
        $p = new Os_calendario_provedores(['transporte' => static fn (): array => ['status' => 200, 'body' => '[]']]);
        $casos = [
            ['Tiradentes', '2028-04-21', 'feriado_legal'],
            ['Confraternização Universal', '2028-01-01', 'feriado_legal'],
            ['Natal', '2028-12-25', 'feriado_legal'],
            ['Sexta-feira da Paixão', '2028-04-14', 'feriado_legal'],
            ['Corpus Christi', '2028-06-15', 'feriado_legal'],
            ['Carnaval', '2028-02-22', 'ponto_facultativo'],
            ['Quarta-feira de Cinzas', '2028-02-23', 'ponto_facultativo'],
            ['Véspera de Natal', '2028-12-24', 'ponto_facultativo'],
            ['Dia do Servidor Público', '2028-10-28', 'ponto_facultativo'],
            ['Aniversário da cidade', '2028-03-19', 'a_revisar'],
        ];
        foreach ($casos as [$nome, $data, $esperada]) {
            $obtida = $p->naturezaDoRegistro('brasilapi', ['type' => 'national'], $data, $nome);
            $this->assertSame($esperada, $obtida, "natureza errada para {$nome} em {$data}");
        }
    }

    /**
     * Feriado legal permanente do Brasil: a lista que o confrontar usa como
     * referência normativa não pode encolher silenciosamente.
     */
    public function testListaDeFeriadosLegaisFixosEstaCompleta(): void
    {
        $esperados = ['01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '11-20', '12-25'];
        $this->assertSame($esperados, Os_calendario_provedores::LEGAIS_FIXOS);

        $avaliacao = Os_calendario_provedores::avaliarCobertura(array_map(
            static fn (string $md): array => ['data' => '2028-' . $md, 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'nome' => 'x'],
            $esperados
        ), 'RS');
        $this->assertSame([], $avaliacao['faltando'], 'todos os legais fixos presentes não podem gerar falta');
        $this->assertSame('parcial', $avaliacao['situacao'], 'sem municipal comprovado a situação máxima honesta é parcial');
    }
}
