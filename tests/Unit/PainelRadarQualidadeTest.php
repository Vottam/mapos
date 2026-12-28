<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_compromisso_qualidade.php';
require_once APPPATH . 'helpers/painel_helper.php';
require_once APPPATH . 'helpers/status_helper.php';

use PHPUnit\Framework\TestCase;

/**
 * Radar de Qualidade na camada de apresentação.
 *
 * `painelRadarQualidade()` não calcula nada: traduz o agregado canônico do
 * serviço. Os testes garantem exatamente isso — numerador, denominador e
 * percentual chegam intactos, e a ausência de amostra nunca vira percentual.
 */
final class PainelRadarQualidadeTest extends TestCase
{
    private function exemplo(): array
    {
        return [
            'referencia' => '2027-12-27',
            'compromissos' => 100,
            'avaliaveis' => 100,
            'sem_dados' => false,
            'rotulo_amostra' => '100 compromissos avaliáveis',
            'distribuicao' => [
                'adiantado' => 35, 'em_dia' => 55, 'renegociado_tempestivo' => 7,
                'atrasado' => 0, 'renegociado_tardio' => 0, 'vencido_sem_resposta' => 3,
                'cancelado' => 0, 'pendente_no_prazo' => 0, 'sem_prova' => 0,
            ],
            'excluidos' => ['sem_autor' => 2, 'pendente_no_prazo' => 0, 'cancelado' => 0, 'sem_prova' => 0, 'futuro' => 1],
            'urgencia' => ['urgentes' => 4, 'sobre_reserva' => 1],
            'pontualidade_tecnica' => ['numerador' => 90, 'denominador' => 100, 'percentual' => 90.0, 'formula' => '(adiantado + em_dia) / avaliaveis'],
            'confiabilidade_atendimento' => ['numerador' => 97, 'denominador' => 100, 'percentual' => 97.0, 'meta' => 100.0, 'formula' => '(adiantado + em_dia + renegociado_tempestivo) / avaliaveis'],
            'antecipacao_media_dias_uteis' => 1.5,
            'atraso_medio_dias_uteis' => null,
            'periodo' => ['de' => '2027-01-01', 'ate' => '2027-12-27'],
        ];
    }

    public function testNaoInventaNumerosEMantemOFormatoDoServico(): void
    {
        $r = painelRadarQualidade($this->exemplo());
        $this->assertIsArray($r);
        $this->assertSame(90, (int) $r['pontualidade']['numerador']);
        $this->assertSame(100, (int) $r['pontualidade']['denominador']);
        $this->assertSame(90.0, $r['pontualidade']['percentual']);
        $this->assertSame('90,0%', $r['pontualidade']['valorTexto']);
        $this->assertSame('97,0%', $r['confiabilidade']['valorTexto']);
        $this->assertSame(100.0, $r['confiabilidade']['meta']);
        $this->assertSame('(adiantado + em_dia) / avaliaveis', $r['pontualidade']['formula']);
    }

    public function testT48AmostraInsuficienteNuncaMostraPercentual(): void
    {
        $agregado = $this->exemplo();
        $agregado['sem_dados'] = true;
        $agregado['avaliaveis'] = 2;
        $agregado['rotulo_amostra'] = 'Sem dados suficientes (2 de 5 necessários)';
        $agregado['pontualidade_tecnica']['percentual'] = null;
        $agregado['confiabilidade_atendimento']['percentual'] = null;

        $r = painelRadarQualidade($agregado);
        $this->assertTrue($r['sem_dados']);
        $this->assertStringContainsString('Sem dados suficientes', $r['rotulo_amostra']);
        $this->assertSame('Sem dados suficientes', $r['pontualidade']['valorTexto']);
        $this->assertSame('Sem dados suficientes', $r['confiabilidade']['valorTexto']);
        $this->assertNull($r['pontualidade']['percentual']);
        $this->assertSame('neutral', $r['pontualidade']['variante'], 'sem dado não pode ganhar cor de sucesso');
    }

    public function testDistribuicaoSoApareceComContagem(): void
    {
        $r = painelRadarQualidade($this->exemplo());
        $chaves = array_column($r['distribuicao'], 'chave');
        $this->assertSame(['adiantado', 'em_dia', 'renegociado_tempestivo', 'vencido_sem_resposta'], $chaves);
        $this->assertCount(4, $r['distribuicao'], 'baldes zerados não viram poluição visual');
        $somada = array_sum(array_column($r['distribuicao'], 'total'));
        $this->assertSame(100, $somada, 'a soma exibida bate com os avaliáveis');
    }

    public function testCorNaoEONicoIndicador(): void
    {
        // cada fatia tem rótulo textual e o indicador tem valorTexto; acessibilidade
        $r = painelRadarQualidade($this->exemplo());
        foreach ($r['distribuicao'] as $fatia) {
            $this->assertNotSame('', $fatia['rotulo']);
            $this->assertGreaterThan(0, $fatia['total']);
        }
        $this->assertSame('success', $r['pontualidade']['variante']);
        $this->assertStringContainsString('%', $r['pontualidade']['valorTexto']);
    }

    public function testVariantesPorFaixa(): void
    {
        foreach ([[89.9, 'warning'], [69.9, 'danger'], [90.0, 'success'], [100.0, 'success']] as [$p, $esperada]) {
            $agregado = $this->exemplo();
            $agregado['pontualidade_tecnica']['percentual'] = $p;
            $r = painelRadarQualidade($agregado);
            $this->assertSame($esperada, $r['pontualidade']['variante'], 'percentual ' . $p);
        }
    }

    public function testExcluidosPreservamOMotivoDaExclusao(): void
    {
        $r = painelRadarQualidade($this->exemplo());
        $this->assertSame(2, $r['excluidos']['sem_autor']);
        $this->assertSame(1, $r['excluidos']['futuro']);
    }

    public function testAgregadoAusenteOuIncompletoNaoGeraSecao(): void
    {
        $this->assertNull(painelRadarQualidade(null));
        $this->assertNull(painelRadarQualidade([]));
        $incompleto = $this->exemplo();
        unset($incompleto['confiabilidade_atendimento']);
        $this->assertNull(painelRadarQualidade($incompleto), 'metade do radar não pode aparecer');
    }

    public function testUrgenciaEMediasAparecemComoDadosDoServico(): void
    {
        $r = painelRadarQualidade($this->exemplo());
        $this->assertSame(4, $r['urgentes']);
        $this->assertSame(1.5, $r['antecipacao_media']);
        $this->assertNull($r['atraso_medio'], 'sem atraso não se inventa média');
        $this->assertSame('2027-01-01', $r['periodo']['de']);
    }

    public function testT46CanceladoNaoContaminaoPercentualECategoriaSeparada(): void
    {
        $agregado = $this->exemplo();
        $agregado['distribuicao']['cancelado'] = 9;
        $r = painelRadarQualidade($agregado);
        $cancelado = array_values(array_filter($r['distribuicao'], static fn (array $x): bool => $x['chave'] === 'cancelado'));
        $this->assertCount(1, $cancelado);
        $this->assertSame(9, $cancelado[0]['total']);
        // a view não recalcula: o serviço já excluiu cancelamento dos avaliáveis
        $this->assertSame(90.0, $r['pontualidade']['percentual']);
        $this->assertSame(100, $r['pontualidade']['denominador']);
    }

    public function testT47FuturoESemProvaFicamForaSemAlterarODenominador(): void
    {
        $agregado = $this->exemplo();
        $agregado['excluidos']['futuro'] = 8;
        $agregado['excluidos']['sem_prova'] = 4;
        $r = painelRadarQualidade($agregado);
        $this->assertSame(8, $r['excluidos']['futuro']);
        $this->assertSame(4, $r['excluidos']['sem_prova']);
        $this->assertSame(90, $r['pontualidade']['numerador']);
        $this->assertSame(100, $r['pontualidade']['denominador']);
    }
}
