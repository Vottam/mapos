<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_compromisso_qualidade.php';

/**
 * Fórmulas verificáveis do radar (F05) e o exemplo aprovado na especificação.
 * Funções puras: nenhuma dependência de banco, nenhum dado inventado em runtime.
 */
final class OsCompromissoQualidadeTest extends TestCase
{
    private function linha(array $extra): array
    {
        return $extra + [
            'id' => 1,
            'os_id' => 1,
            'estado' => 'ativo',
            'etapa' => 'conserto',
            'urgencia' => 'normal',
            'sobre_reserva' => 0,
            'data_comprometida' => '2026-01-05',
            'data_efetiva' => null,
            'resolvido_em' => null,
            'acordo_cliente' => null,
            'motivo' => null,
            'usuarios_id' => 1,
            'verificado' => 1,
        ];
    }

    public function testClassificacoesBasicas(): void
    {
        $hoje = '2026-01-05';
        $adiantado = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'cumprido', 'data_efetiva' => '2026-01-02', 'resolvido_em' => '2026-01-02 10:00:00',
        ]), $hoje);
        $this->assertSame('adiantado', $adiantado['balde']);
        $this->assertTrue($adiantado['pontual']);
        $this->assertTrue($adiantado['confiavel']);

        $emDia = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'cumprido', 'data_efetiva' => '2026-01-05', 'resolvido_em' => '2026-01-05 10:00:00',
        ]), $hoje);
        $this->assertSame('em_dia', $emDia['balde']);

        $atrasado = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'cumprido', 'data_efetiva' => '2026-01-09', 'resolvido_em' => '2026-01-09 10:00:00',
        ]), $hoje);
        $this->assertSame('atrasado', $atrasado['balde']);
        $this->assertFalse($atrasado['pontual']);
        $this->assertFalse($atrasado['confiavel']);

        // T42 com natureza sem data efetiva não é "no prazo": é ausência de prova.
        $semProva = Os_compromisso_qualidade::classificar($this->linha(['estado' => 'cumprido']), $hoje);
        $this->assertSame('sem_prova', $semProva['balde']);
        $this->assertFalse($semProva['avaliavel']);
    }

    public function testRenegociacaoTempestivaEConfiabilidade(): void
    {
        // T43: renegociou antes de vencer, com acordo -> confiável, não pontual.
        $tempestiva = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'renegociado',
            'resolvido_em' => '2026-01-02 09:00:00',
            'acordo_cliente' => 1,
        ]), '2026-01-05');
        $this->assertSame('renegociado_tempestivo', $tempestiva['balde']);
        $this->assertFalse($tempestiva['pontual'], 'renegociação não pode inflar pontualidade técnica');
        $this->assertTrue($tempestiva['confiavel']);

        // T44: renegociação depois do vencimento não apaga o atraso ocorrido.
        $tardia = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'renegociado',
            'resolvido_em' => '2026-01-09 09:00:00',
            'acordo_cliente' => 1,
        ]), '2026-01-05');
        $this->assertSame('renegociado_tardio', $tardia['balde']);
        $this->assertFalse($tardia['confiavel']);

        // Renegociou cedo mas sem acordo do cliente: não é atendimento confiável.
        $semAcordo = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'renegociado',
            'resolvido_em' => '2026-01-02 09:00:00',
            'acordo_cliente' => null,
        ]), '2026-01-05');
        $this->assertSame('vencido_sem_resposta', $semAcordo['balde']);
        $this->assertFalse($semAcordo['confiavel']);

        // HOM-22/§9: a concordância pode chegar DEPOIS da renegociação e DEPOIS do
        // vencimento da promessa original. O retrato `acordo_cliente=1` não pode
        // retroagir o fato: `acordo_confirmado_em` posterior a `resolvido_em` mantém o
        // balde sem crédito e a falha já ocorrida permanece avaliável.
        $confirmadaTarde = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'renegociado',
            'resolvido_em' => '2026-01-02 09:00:00',
            'acordo_cliente' => 1,
            'acordo_confirmado_em' => '2026-01-09 14:30:00',
        ]), '2026-01-12');
        $this->assertSame('vencido_sem_resposta', $confirmadaTarde['balde']);
        $this->assertSame('tempestiva_sem_acordo', $confirmadaTarde['tempestividade']);
        $this->assertFalse($confirmadaTarde['confiavel'], 'confirmação tardia não concede crédito retrospectivo');

        // Mesmo dia: aceite registrado na data do movimento ainda é tempestivo.
        $confirmadaNoDia = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'renegociado', 'resolvido_em' => '2026-01-02 09:00:00',
            'acordo_cliente' => 1, 'acordo_confirmado_em' => '2026-01-02 15:00:00',
        ]), '2026-01-05');
        $this->assertSame('renegociado_tempestivo', $confirmadaNoDia['balde']);
        $this->assertTrue($confirmadaNoDia['confiavel']);
    }

    public function testVencidoSemRespostaEntraNoDenominador(): void
    {
        // T45: ativo e vencido é falha de atendimento medida, não "pendente".
        $vencido = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'ativo', 'data_comprometida' => '2025-12-20',
        ]), '2026-01-05');
        $this->assertSame('vencido_sem_resposta', $vencido['balde']);
        $this->assertTrue($vencido['avaliavel']);
        $this->assertFalse($vencido['confiavel']);

        // T47: futuro não avaliável.
        $futuro = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'ativo', 'data_comprometida' => '2026-01-20',
        ]), '2026-01-05');
        $this->assertFalse($futuro['avaliavel']);
        $this->assertSame('pendente_no_prazo', $futuro['balde']);
    }

    public function testCancelamentoNAOVPretendeSucessoTecnico(): void
    {
        // T46: cancelado antes de vencer sai do denominador, sem sucesso fictício.
        $agendado = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'cancelado', 'resolvido_em' => '2026-01-02 09:00:00', 'acordo_cliente' => null,
        ]), '2026-01-05');
        $this->assertSame('cancelado', $agendado['balde']);
        $this->assertFalse($agendado['avaliavel']);

        // Cancelou só depois de dever a resposta: a falha anterior permanece.
        $aposVencer = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'cancelado', 'resolvido_em' => '2026-01-09 09:00:00', 'acordo_cliente' => null,
        ]), '2026-01-05');
        $this->assertSame('vencido_sem_resposta', $aposVencer['balde']);
        $this->assertTrue($aposVencer['avaliavel']);
        $this->assertFalse($aposVencer['confiavel']);
    }

    public function testT49ExemploDaEspecificacao90e97(): void
    {
        $resultado = Os_compromisso_qualidade::validarFixture();

        $this->assertSame(100, $resultado['avaliaveis']);
        $this->assertSame(90.0, $resultado['pontualidade']);
        $this->assertSame(97.0, $resultado['confiabilidade']);
        $this->assertSame(35, $resultado['distribuicao']['adiantado']);
        $this->assertSame(55, $resultado['distribuicao']['em_dia']);
        $this->assertSame(7, $resultado['distribuicao']['renegociado_tempestivo']);
        $this->assertSame(3, $resultado['distribuicao']['vencido_sem_resposta']);
        // Categorias mutuamente exclusivas: soma sem dupla contagem.
        $soma = array_sum($resultado['distribuicao']);
        $this->assertGreaterThanOrEqual(100, $soma);
    }

    /**
     * HOM-13 (substitui o portão de amostra antigo).
     *
     * O contrato anterior ocultava o percentual abaixo de 5 compromissos avaliáveis. A
     * homologação mostrou que isso escondia do proprietário um resultado real e útil
     * ("3 de 5 necessários" enquanto 3 compromissos já tinham desfecho comprovado).
     * Agora: com 1+ avaliável o percentual REAL é publicado, com aviso explícito de
     * amostra reduzida; `sem_dados` passa a significar exclusivamente zero avaliáveis,
     * que é o único caso em que 0% e 100% seriam fictícios.
     */
    public function testT48AmostraReduzidaPublicaPercentualRealComAviso(): void
    {
        $poucos = [
            $this->linha(['id' => 1, 'estado' => 'cumprido', 'data_efetiva' => '2026-01-05', 'resolvido_em' => '2026-01-05 10:00:00']),
            $this->linha(['id' => 2, 'estado' => 'cumprido', 'data_efetiva' => '2026-01-05', 'resolvido_em' => '2026-01-05 10:00:00']),
        ];
        $agregado = Os_compromisso_qualidade::agregar($poucos, '2026-01-05');

        $this->assertSame(2, $agregado['avaliaveis']);
        $this->assertFalse($agregado['sem_dados'], 'dois avaliáveis são dados, não ausência de dados');
        $this->assertTrue($agregado['amostra_reduzida']);
        $this->assertSame(5, $agregado['amostra_minima']);
        $this->assertSame(100.0, $agregado['pontualidade_tecnica']['percentual']);
        $this->assertSame(100.0, $agregado['confiabilidade_atendimento']['percentual']);
        $this->assertStringContainsString('amostra reduzida', $agregado['rotulo_amostra']);
        $this->assertStringNotContainsString('Sem dados', $agregado['rotulo_amostra']);

        // Zero avaliáveis continua sendo o único caso de ausência de dados.
        $vazio = Os_compromisso_qualidade::agregar([], '2026-01-05');
        $this->assertNull($vazio['pontualidade_tecnica']['percentual']);
        $this->assertNull($vazio['confiabilidade_atendimento']['percentual']);
        $this->assertTrue($vazio['sem_dados']);
        $this->assertSame(0, $vazio['avaliaveis']);
        $this->assertStringContainsString('Sem dados suficientes', $vazio['rotulo_amostra']);
    }

    public function testT52LegadoSemAutorFicaForaEContado(): void
    {
        $linhas = [];
        for ($i = 1; $i <= 8; $i++) {
            $linhas[] = $this->linha([
                'id' => $i,
                'estado' => 'cumprido',
                'data_efetiva' => '2026-01-05',
                'resolvido_em' => '2026-01-05 10:00:00',
                'verificado' => $i <= 5 ? 1 : 0,
            ]);
        }
        $agregado = Os_compromisso_qualidade::agregar($linhas, '2026-01-05');

        $this->assertSame(5, $agregado['avaliaveis']);
        $this->assertSame(3, $agregado['excluidos']['sem_autor']);
        $this->assertSame(100.0, $agregado['pontualidade_tecnica']['percentual']);
    }

    public function testNumeradorDenominadorEPeriodo(): void
    {
        $agregado = Os_compromisso_qualidade::agregar(Os_compromisso_qualidade::fixture_referencia(), '2025-12-01');

        $this->assertSame(90, $agregado['pontualidade_tecnica']['numerador']);
        $this->assertSame(100, $agregado['pontualidade_tecnica']['denominador']);
        $this->assertSame(97, $agregado['confiabilidade_atendimento']['numerador']);
        $this->assertSame('(adiantado + em_dia) / avaliaveis', $agregado['pontualidade_tecnica']['formula']);
        $this->assertSame(100.0, $agregado['confiabilidade_atendimento']['meta']);
    }

    public function testAgregadoDeterministico(): void
    {
        $linhas = Os_compromisso_qualidade::fixture_referencia();
        $embaralhado = $linhas;
        shuffle($embaralhado);

        $a = Os_compromisso_qualidade::agregar($linhas, '2025-12-01');
        $b = Os_compromisso_qualidade::agregar($embaralhado, '2025-12-01');

        $this->assertSame($a['distribuicao'], $b['distribuicao']);
        $this->assertSame($a['pontualidade_tecnica']['percentual'], $b['pontualidade_tecnica']['percentual']);
        $this->assertSame($a['evolucao_mensal'], $b['evolucao_mensal']);
    }

    public function testT51FiltroPorResponsavelEvolucaoMensal(): void
    {
        $linhas = Os_compromisso_qualidade::fixture_referencia();
        foreach ($linhas as $i => &$linha) {
            $linha['usuarios_id'] = $i % 2 === 0 ? 7 : 9;
        }
        unset($linha);
        $agregado = Os_compromisso_qualidade::agregar($linhas, '2025-12-01');

        $this->assertArrayHasKey(7, $agregado['por_responsavel']);
        $this->assertArrayHasKey(9, $agregado['por_responsavel']);
        $this->assertNotEmpty($agregado['evolucao_mensal']);
        foreach ($agregado['evolucao_mensal'] as $mes => $serie) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $mes);
            $this->assertLessThanOrEqual($serie['avaliaveis'], $serie['confiaveis']);
        }
    }

    public function testT50RetiradaTardiaNAOPenalizaOTecnico(): void
    {
        // Cinco compromissos cumpridos na data prometida; a retirada física do
        // primeiro ocorre 10 dias depois. A medição é técnica: se `data_efetiva`
        // estivesse acoplada à retirada, este agregado cairia para 80%.
        $linhas = [];
        for ($i = 0; $i < 5; $i++) {
            $linhas[] = $this->linha([
                'id' => $i + 1,
                'estado' => 'cumprido',
                'data_comprometida' => '2026-01-0' . ($i + 1),
                'data_efetiva' => '2026-01-0' . ($i + 1),
                'resolvido_em' => '2026-01-0' . ($i + 1) . ' 10:00:00',
            ]);
        }
        $agregado = Os_compromisso_qualidade::agregar($linhas, '2026-01-20');

        $this->assertSame(5, $agregado['avaliaveis']);
        $this->assertSame(100.0, $agregado['pontualidade_tecnica']['percentual']);
        $this->assertSame(100.0, $agregado['confiabilidade_atendimento']['percentual']);
        // Sem atrasos, não existe média de atraso: null, nunca zero inventado.
        $this->assertNull($agregado['atraso_medio_dias_uteis']);
    }

    public function testT50bRetiradaPosteriorNAOMudaClassificacaoTecnica(): void
    {
        // Retirada física em 2026-01-20 contra promessa e conclusão em 2026-01-05.
        $classificacao = Os_compromisso_qualidade::classificar($this->linha([
            'estado' => 'cumprido',
            'data_comprometida' => '2026-01-05',
            'data_efetiva' => '2026-01-05',
            'resolvido_em' => '2026-01-05 10:00:00',
        ]), '2026-01-20');

        $this->assertSame('em_dia', $classificacao['balde']);
        $this->assertTrue($classificacao['pontual']);
        $this->assertSame(0, $classificacao['dias']);
    }

    public function testAmostraComUmCompromissoPublicaPercentualReal(): void
    {
        $agregado = Os_compromisso_qualidade::agregar([$this->linha([
            'estado' => 'cumprido',
            'data_comprometida' => '2026-01-05',
            'data_efetiva' => '2026-01-05',
            'resolvido_em' => '2026-01-05 10:00:00',
        ])], '2026-01-20');

        $this->assertSame(1, $agregado['avaliaveis']);
        // HOM-13: um compromisso cumprido no prazo É dado. Ocultar virava 0% inventado.
        $this->assertFalse($agregado['sem_dados']);
        $this->assertTrue($agregado['amostra_reduzida']);
        $this->assertSame(100.0, $agregado['pontualidade_tecnica']['percentual']);
        $this->assertStringContainsString('1 compromisso', $agregado['rotulo_amostra']);
    }

    public function testRenegociacoesMotivosEUrgencia(): void
    {
        $linhas = [
            $this->linha(['id' => 1, 'estado' => 'renegociado', 'resolvido_em' => '2026-01-02 09:00:00', 'acordo_cliente' => 1, 'motivo' => 'Aguardando peças']),
            $this->linha(['id' => 2, 'estado' => 'renegociado', 'resolvido_em' => '2026-01-02 09:00:00', 'acordo_cliente' => 1, 'motivo' => 'Aguardando peças']),
            $this->linha(['id' => 3, 'estado' => 'renegociado', 'resolvido_em' => '2026-01-02 09:00:00', 'acordo_cliente' => 1, 'motivo' => 'Sobrecarga excepcional da oficina']),
            $this->linha(['id' => 4, 'estado' => 'cumprido', 'data_efetiva' => '2026-01-05', 'resolvido_em' => '2026-01-05 10:00:00', 'urgencia' => 'urgente', 'sobre_reserva' => 1]),
            $this->linha(['id' => 5, 'estado' => 'cumprido', 'data_efetiva' => '2026-01-05', 'resolvido_em' => '2026-01-05 10:00:00']),
            $this->linha(['id' => 6, 'estado' => 'cumprido', 'data_efetiva' => '2026-01-05', 'resolvido_em' => '2026-01-05 10:00:00']),
        ];
        $agregado = Os_compromisso_qualidade::agregar($linhas, '2026-01-05');

        $this->assertSame(6, $agregado['avaliaveis']);
        $this->assertSame(3, $agregado['renegociacoes']['tempestivas']);
        $this->assertSame(2, $agregado['renegociacoes']['motivos']['Aguardando peças']);
        $this->assertSame(1, $agregado['renegociacoes']['motivos']['Sobrecarga excepcional da oficina']);
        $this->assertSame(1, $agregado['urgencia']['urgentes']);
        $this->assertSame(1, $agregado['urgencia']['sobre_reserva']);
        // pontualidade: 3 em_dia / 6 = 50%; confiabilidade: 3 em_dia + 3 tempestivas = 100%
        $this->assertSame(50.0, $agregado['pontualidade_tecnica']['percentual']);
        $this->assertSame(100.0, $agregado['confiabilidade_atendimento']['percentual']);
    }
}
