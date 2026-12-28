<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_calendario_operacional.php';
require_once APPPATH . 'libraries/Os_compromisso_service.php';

/**
 * Calendário operacional: regras puras (H01–H11, H18, H20 e os códigos de recusa).
 *
 * Estas suítes NÃO dependem de banco: o calendário recebe fixture por `dias` e
 * `coberturas`, então a mesma precedência usada em produção é exercitada sem
 * migration. A validação das datas OFICIAIS (2026/2027, fonte normativa) é o
 * grupo `testComputus*`/`testDatasOficiais*`, separado dos casos sintéticos — o
 * requisito §11 exige distinguir as duas coisas.
 */
final class OsCalendarioOperacionalTest extends TestCase
{
    /** @param array<string,array<string,mixed>> $dias @param array<int,array<string,mixed>> $coberturas */
    private function calendario(array $dias = [], array $coberturas = []): Os_calendario_operacional
    {
        return new Os_calendario_operacional(['db' => null, 'dias' => $dias, 'coberturas' => $coberturas]);
    }

    private function feriado(string $nome = 'Feriado teste', string $abrangencia = 'nacional', int $impacta = 1, string $tipo = 'feriado_legal'): array
    {
        return ['tipo' => $tipo, 'nome' => $nome, 'abrangencia' => $abrangencia, 'impacta_agenda' => $impacta, 'referencia' => 'Lei de teste'];
    }

    /** Serviço com calendário de fixture (mesma porta de entrada da produção). */
    private function servico(array $dias, array $coberturas = []): Os_compromisso_service
    {
        return new Os_compromisso_service([
            'db' => null,
            'modelo' => null,
            'calendario' => $this->calendario($dias, $coberturas),
        ]);
    }

    // -------------------------------------------------------- computus/oficial

    public function testComputusConfereComAsDatasOficiais(): void
    {
        $this->assertSame('2026-04-05', Os_calendario_operacional::computus(2026)->format('Y-m-d'));
        $this->assertSame('2027-03-28', Os_calendario_operacional::computus(2027)->format('Y-m-d'));
        $this->assertSame('2025-04-20', Os_calendario_operacional::computus(2025)->format('Y-m-d'));
        $this->assertSame('2024-03-31', Os_calendario_operacional::computus(2024)->format('Y-m-d'));

        $moveis2026 = Os_calendario_operacional::moveisDoAno(2026);
        $this->assertSame('2026-04-03', $moveis2026['sexta_paixao']);
        $this->assertSame('2026-06-04', $moveis2026['corpus_christi']);
        $this->assertSame('2026-02-16', $moveis2026['carnaval_segunda']);
        $this->assertSame('2026-02-17', $moveis2026['carnaval_terca']);

        // H09: 2027 tem Carnaval em fevereiro CEDO (8/9). Fixar 16/17 do ano
        // anterior fabricaria folga em dia errado.
        $moveis2027 = Os_calendario_operacional::moveisDoAno(2027);
        $this->assertSame('2027-03-26', $moveis2027['sexta_paixao']);
        $this->assertSame('2027-05-27', $moveis2027['corpus_christi']);
        $this->assertSame('2027-02-08', $moveis2027['carnaval_segunda']);
        $this->assertSame('2027-02-09', $moveis2027['carnaval_terca']);
    }

    public function testComputusENivelParaQualquerAno(): void
    {
        for ($ano = 2020; $ano <= 2045; $ano++) {
            $pascoa = Os_calendario_operacional::computus($ano);
            $this->assertSame('Sunday', $pascoa->format('l'), 'Páscoa de ' . $ano . ' precisa cair num domingo');
            // Comparamos a data, não o timestamp: o computus devolve meia-noite no
            // fuso operacional e `strtotime` usa o fuso do container.
            $this->assertGreaterThanOrEqual($ano . '-03-22', $pascoa->format('Y-m-d'));
            $this->assertLessThanOrEqual($ano . '-04-25', $pascoa->format('Y-m-d'));
        }
    }

    // ------------------------------------------------------ H01 a H11 (regra)

    public function testH01SextaSeguidaDeSegundaUtil(): void
    {
        $calendario = $this->calendario();
        $this->assertTrue($calendario->situacao('2028-03-03')['util']);
        $sextaParaSegunda = $calendario->situacao('2028-03-06');
        $this->assertTrue($sextaParaSegunda['util']);
        $this->assertSame('util', $sextaParaSegunda['motivo']);
    }

    public function testH02SegundaFeriadoNaoEUtil(): void
    {
        $calendario = $this->calendario(['2028-03-06' => $this->feriado()]);
        $situacao = $calendario->situacao('2028-03-06');
        $this->assertFalse($situacao['util']);
        $this->assertSame('feriado', $situacao['motivo']);
        $this->assertStringContainsString('Feriado teste', $situacao['rotulo']);
    }

    public function testH03H04H05DistinguemAbrangencia(): void
    {
        $casos = ['2028-03-06' => 'nacional', '2028-03-07' => 'estadual', '2028-03-08' => 'municipal'];
        $dias = [];
        foreach ($casos as $data => $abrangencia) {
            $dias[$data] = $this->feriado('Feriado ' . $abrangencia, $abrangencia);
        }
        $calendario = $this->calendario($dias);
        foreach ($casos as $data => $abrangencia) {
            $situacao = $calendario->situacao($data);
            $this->assertFalse($situacao['util'], $data);
            $this->assertSame($abrangencia, $situacao['abrangencia'], $data);
        }
    }

    public function testH06FeriadosConsecutivos(): void
    {
        $calendario = $this->calendario([
            '2028-03-06' => $this->feriado('A'),
            '2028-03-07' => $this->feriado('B'),
        ]);
        $this->assertSame(['2028-03-08', '2028-03-09', '2028-03-10'], $calendario->uteisEmSequencia('2028-03-06', 3, 20)['dias']);
    }

    public function testH07FeriadoSeguidoDeFimDeSemana(): void
    {
        $calendario = $this->calendario(['2028-03-03' => $this->feriado('Emenda de sexta')]);
        $this->assertSame(['2028-03-06'], $calendario->uteisEmSequencia('2028-03-03', 1, 10)['dias']);
        $this->assertSame('feriado', $calendario->situacao('2028-03-03')['motivo']);
        $this->assertFalse($calendario->situacao('2028-03-04')['util']);
        $this->assertSame('fim_de_semana', $calendario->situacao('2028-03-04')['motivo']);
    }

    public function testH08ViradaDeAno(): void
    {
        $calendario = $this->calendario(['2029-01-01' => $this->feriado('Confraternização')]);
        // 29/12/2028 sexta útil; 30-31 fim de semana; 01/01 feriado; 02/01 terça.
        $this->assertSame(
            ['2028-12-29', '2029-01-02', '2029-01-03'],
            $calendario->uteisEmSequencia('2028-12-29', 3, 20)['dias']
        );
    }

    public function testH10FechamentoExtraordinario(): void
    {
        $calendario = $this->calendario(['2028-03-08' => $this->feriado('Inventário da empresa', 'empresa', 1, 'fechamento_extraordinario')]);
        $situacao = $calendario->situacao('2028-03-08');
        $this->assertFalse($situacao['util']);
        $this->assertSame('fechamento', $situacao['motivo']);
        $this->assertStringContainsString('Inventário', $situacao['rotulo']);
    }

    public function testH11PontoFacultativoNaoEFolga(): void
    {
        $calendario = $this->calendario(['2028-03-06' => $this->feriado('Faculdade de expediente', 'municipal', 0, 'ponto_facultativo')]);
        $situacao = $calendario->situacao('2028-03-06');
        $this->assertTrue($situacao['util'], 'ponto facultativo não pode esconder a vaga de um dia de semana');
        $this->assertSame('ponto_facultativo_sem_efeito', $situacao['motivo']);
    }

    public function testFacultativoComFolgaDeclaradaBloqueia(): void
    {
        $calendario = $this->calendario(['2028-03-06' => $this->feriado('Folga da empresa', 'empresa', 1, 'ponto_facultativo')]);
        $this->assertSame('folga_declarada', $calendario->situacao('2028-03-06')['motivo']);
    }

    public function testExcecaoUtilMandaSobreOFimDeSemana(): void
    {
        $calendario = $this->calendario([
            '2028-03-04' => $this->feriado('Plantão de sábado', 'empresa', 0, 'excecao_util'),
            '2028-03-06' => $this->feriado('Feriado trabalhado', 'nacional', 1, 'excecao_util'),
        ]);
        $this->assertTrue($calendario->situacao('2028-03-04')['util']);
        // flag inconsistente não inverte o sentido da exceção declarada
        $this->assertTrue($calendario->situacao('2028-03-06')['util']);
    }

    // ------------------------------------------------- validação do serviço --

    public function testServicoRecusaFeriadoComCodigoEspecifico(): void
    {
        $servico = $this->servico([
            '2028-03-06' => $this->feriado('Revolução imaginária', 'municipal'),
            '2028-03-08' => $this->feriado('Inventário', 'empresa', 1, 'fechamento_extraordinario'),
            '2028-03-09' => $this->feriado('Folga declarada', 'empresa', 1, 'ponto_facultativo'),
        ]);
        $feriado = $servico->validarData('2028-03-06');
        $this->assertFalse($feriado['ok']);
        $this->assertSame('dia_feriado', $feriado['codigo']);
        $this->assertStringContainsString('Revolução imaginária', $feriado['mensagem']);
        $this->assertStringContainsString('06/03/2028', $feriado['mensagem']);

        $this->assertSame('dia_fechado', $servico->validarData('2028-03-08')['codigo']);
        $this->assertSame('dia_folga', $servico->validarData('2028-03-09')['codigo']);
        // fim de semana mantém o código histórico (contrato da UI)
        $this->assertSame('dia_nao_util', $servico->validarData('2028-03-04')['codigo']);
        // H17: validação backend permite exceção apenas quando autorizada
        $esta = $servico->validarData('2028-03-06', true);
        $this->assertTrue($esta['ok']);
        $this->assertSame('2028-03-06', $esta['data']);
        $this->assertTrue((bool) ($esta['excecao'] ?? false));
    }

    /** H16 — a sugestão automática nunca aterrissa em feriado nem fim de semana. */
    public function testH16SugestaoEvitaFeriadoEFimDeSemana(): void
    {
        $servico = $this->servico(
            ['2028-03-02' => $this->feriado('Feriado'), '2028-03-03' => $this->feriado('Emenda de sexta')],
            [2028 => ['ano' => 2028, 'situacao' => 'validado']]
        );
        // 01/03/2028 é quarta; 02 feriado; 03 feriado; 04-05 fds → primeira vaga 06.
        $dias = $servico->diasUteisJanela('2028-03-01', 3);
        $this->assertSame(['2028-03-01', '2028-03-06', '2028-03-07'], $dias);
        foreach ($dias as $dia) {
            $this->assertTrue($servico->diaUtil($dia), $dia);
        }
    }

    /** H02 no agendamento automático: feriado não é candidato do próximo dia útil. */
    public function testProximoDiaUtilPulaFeriado(): void
    {
        $servico = $this->servico(['2028-03-06' => $this->feriado(), '2028-03-07' => $this->feriado()]);
        $esta = (new DateTimeImmutable('2028-03-03 09:00:00', new DateTimeZone('America/Sao_Paulo')));
        $comRelogio = new Os_compromisso_service([
            'db' => null,
            'calendario' => $this->calendario(['2028-03-06' => $this->feriado(), '2028-03-07' => $this->feriado()]),
            'relogio' => static fn (): DateTimeImmutable => $esta,
        ]);
        $this->assertSame('2028-03-08', $comRelogio->proximoDiaUtil());
    }

    // ------------------------------------------------------------- H20/limite --

    public function testH20SemCoberturaNaoEFalsaAusenciaDeFeriados(): void
    {
        $calendario = $this->calendario();
        $cobertura = $calendario->cobertura(2035);
        $this->assertContains($cobertura['situacao'], ['sem_cobertura', 'desconhecida']);
        $this->assertFalse($calendario->temCobertura(2035));
        $this->assertTrue($this->calendario([], [2035 => ['ano' => 2035, 'situacao' => 'validado']])->temCobertura(2035));
    }

    public function testSequenciaInformaAnosSemCobertura(): void
    {
        $calendario = $this->calendario(
            ['2035-01-02' => $this->feriado('não bloqueia', 'empresa', 0, 'excecao_util')],
            []
        );
        $lida = $calendario->uteisEmSequencia('2035-01-02', 3, 20);
        $this->assertNotEmpty($lida['dias']);
        $this->assertSame([2035], $lida['sem_cobertura'], 'ano sem cobertura precisa aparecer como limitação');
    }

    // ------------------------------------------------------------ H18/locais --

    public function testH18LocalizacaoNaoEstaFixaNasRegrasDeData(): void
    {
        $padrao = Os_calendario_operacional::LOCALIZACAO_PADRAO;
        $this->assertSame('Brasil', $padrao['pais']);
        $this->assertSame('RS', $padrao['uf']);
        // Porto Alegre é o padrão inicial, não a regra: a biblioteca de prazos e o
        // serviço não podem carregar nome de cidade em regra de data.
        $prazo = (string) file_get_contents(APPPATH . 'libraries/Os_compromisso_prazo.php');
        $servico = (string) file_get_contents(APPPATH . 'libraries/Os_compromisso_service.php');
        $this->assertStringNotContainsString('Porto Alegre', $prazo);
        $this->assertStringNotContainsString('Porto Alegre', $servico);
        // a leitura é por método público, então configuracao/emitente mandam
        $this->assertTrue((new ReflectionMethod(Os_calendario_operacional::class, 'localizacao'))->isPublic());
    }

    public function testDataInvalidaNuncaEUtil(): void
    {
        foreach (['', '06/03/2028', '2028-13-01', '2028-02-30', '2028-00-10'] as $valor) {
            $situacao = Os_calendario_operacional::aplicaPrecedencia($valor, null);
            $this->assertFalse($situacao['util'], $valor);
            $this->assertSame('data_invalida', $situacao['motivo'], $valor);
        }
    }

    /** Dias em lote sem db: fixture responde e nada consulta. */
    public function testLeituraEmLoteUsaFixture(): void
    {
        $calendario = $this->calendario(['2028-03-06' => $this->feriado(), '2028-03-13' => $this->feriado()]);
        // 2028-12-25 é segunda SEM registro no fixture: a regra da semana manda, e
        // o feriado de Natal só bloqueia depois de cadastrado (é exatamente isso
        // que a tabela de cobertura informa). 2028-12-24 é domingo.
        $uteis = $calendario->saoUteis(['2028-03-06', '2028-03-07', '2028-03-13', '2028-12-25', '2028-12-24']);
        $this->assertSame([
            '2028-03-06' => false, '2028-03-07' => true, '2028-03-13' => false,
            '2028-12-25' => true, '2028-12-24' => false,
        ], $uteis);
    }
}
