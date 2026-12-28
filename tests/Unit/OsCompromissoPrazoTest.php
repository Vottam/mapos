<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';

/**
 * Datas, dias úteis e janelas de compromisso — funções puras, sem banco.
 * Cobre T01, T02, T13 e as fronteiras de tempestividade (T32, T33).
 */
final class OsCompromissoPrazoTest extends TestCase
{
    public function testNormalizaSomenteIsoValida(): void
    {
        $this->assertSame('2026-12-21', Os_compromisso_prazo::normalizarData('2026-12-21'));
        $this->assertSame('2026-12-21', Os_compromisso_prazo::normalizarData(' 2026-12-21 00:00:00 '));
        $this->assertNull(Os_compromisso_prazo::normalizarData('21/12/2026'));
        $this->assertNull(Os_compromisso_prazo::normalizarData('2026-02-30'));
        $this->assertNull(Os_compromisso_prazo::normalizarData(''));
        $this->assertNull(Os_compromisso_prazo::normalizarData(null));
    }

    public function testDiaUtilExcluiSabadoEDomingo(): void
    {
        // 2026-12-21 é segunda; 2026-12-26 sábado; 2026-12-27 domingo.
        $uteis = ['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'];
        foreach ($uteis as $dia) {
            $this->assertTrue(Os_compromisso_prazo::diaUtil($dia), $dia . ' deveria ser dia útil');
        }
        foreach (['2026-12-26', '2026-12-27'] as $dia) {
            $this->assertFalse(Os_compromisso_prazo::diaUtil($dia), $dia . ' deveria ser fim de semana');
        }
        $this->assertFalse(Os_compromisso_prazo::diaUtil('data-invalida'));
    }

    public function testProximoDiaUtilPulaFimDeSemana(): void
    {
        // T01/T02: sexta -> segunda; segunda -> terça.
        $this->assertSame('2026-12-28', Os_compromisso_prazo::proximoDiaUtil('2026-12-25'));
        $this->assertSame('2026-12-22', Os_compromisso_prazo::proximoDiaUtil('2026-12-21'));
        $this->assertSame('2026-12-23', Os_compromisso_prazo::proximoDiaUtil('2026-12-22'));
    }

    public function testDiasUteisListaSoDiasUteis(): void
    {
        $dias = Os_compromisso_prazo::diasUteis('2026-12-21', 12);
        $this->assertCount(12, $dias);
        $this->assertSame('2026-12-21', $dias[0]);
        $this->assertSame('2027-01-01', $dias[9]); // pula dois fins de semana
        foreach ($dias as $dia) {
            $this->assertTrue(Os_compromisso_prazo::diaUtil($dia));
        }
        // Começando no sábado, a lista começa na segunda seguinte.
        $this->assertSame('2026-12-28', Os_compromisso_prazo::diasUteis('2026-12-26', 1)[0]);
        $this->assertSame([], Os_compromisso_prazo::diasUteis('2026-12-26', 0));
        $this->assertSame([], Os_compromisso_prazo::diasUteis('invalida', 3));
    }

    public function testSaoDiasUteisEmLote(): void
    {
        $mapa = Os_compromisso_prazo::saoDiasUteis(['2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28']);
        $this->assertSame([
            '2026-12-25' => true,
            '2026-12-26' => false,
            '2026-12-27' => false,
            '2026-12-28' => true,
        ], $mapa);
    }

    public function testDiasCorridosEUseis(): void
    {
        $this->assertSame(7, Os_compromisso_prazo::diasCorridos('2026-12-21', '2026-12-28'));
        $this->assertSame(-7, Os_compromisso_prazo::diasCorridos('2026-12-28', '2026-12-21'));
        $this->assertNull(Os_compromisso_prazo::diasCorridos(null, '2026-12-28'));
        // 21/12 (seg) a 28/12 (seg): 7 corridos, 5 úteis (sábado e domingo fora).
        $this->assertSame(5, Os_compromisso_prazo::diasUteisEntre('2026-12-21', '2026-12-28'));
    }

    public function testClassificarCumprimento(): void
    {
        $this->assertSame('adiantado', Os_compromisso_prazo::classificarCumprimento('2026-12-23', '2026-12-22'));
        $this->assertSame('em_dia', Os_compromisso_prazo::classificarCumprimento('2026-12-23', '2026-12-23'));
        $this->assertSame('atrasado', Os_compromisso_prazo::classificarCumprimento('2026-12-23', '2026-12-24'));
        $this->assertNull(Os_compromisso_prazo::classificarCumprimento('2026-12-23', null));
    }

    public function testTempestividadeDaRenegociacao(): void
    {
        // T32: antes do vencimento é tempestiva; no dia também (limite fechado).
        $this->assertTrue(Os_compromisso_prazo::renegociacaoTempestiva('2026-12-23', '2026-12-22'));
        $this->assertTrue(Os_compromisso_prazo::renegociacaoTempestiva('2026-12-23', '2026-12-23'));
        // T33: depois do vencimento é tardia — o atraso fica preservado.
        $this->assertFalse(Os_compromisso_prazo::renegociacaoTempestiva('2026-12-23', '2026-12-24'));
    }

    public function testVencidoSemResposta(): void
    {
        $this->assertTrue(Os_compromisso_prazo::vencidoSemResposta('2026-12-20', '2026-12-21'));
        $this->assertFalse(Os_compromisso_prazo::vencidoSemResposta('2026-12-21', '2026-12-21'));
        $this->assertFalse(Os_compromisso_prazo::vencidoSemResposta('2026-12-22', '2026-12-21'));
    }
}
