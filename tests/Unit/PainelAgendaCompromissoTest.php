<?php

declare(strict_types=1);

// O harness define APPPATH/BASEPATH; painel_helper depende de status_helper
// (dataBr, dinheiro) e os_helper (osStatusPill) já carregados pelo bootstrap do
// projeto. Classe de prazo vem por require direto: biblioteca CI não tem autoload.
require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_compromisso_qualidade.php';
require_once APPPATH . 'helpers/painel_helper.php';
require_once APPPATH . 'helpers/status_helper.php';

use PHPUnit\Framework\TestCase;

/**
 * Rótulos de prazo da agenda (F04/F05 na camada de apresentação).
 *
 * A função é pura: recebe a linha canônica e a data operacional, devolve estado e
 * texto. Testá-la isoladamente garante que a tela nunca chame "em dia" uma OS sem
 * compromisso nem invente conclusão técnica a partir de `dataFinal`.
 */
final class PainelAgendaCompromissoTest extends TestCase
{
    private const HOJE = '2027-12-27';

    public function testSemCompromissoNaoEInventadoComoEmDia(): void
    {
        $r = painelCompromissoDaOs(null, '2027-12-20', self::HOJE);
        $this->assertSame('sem_compromisso', $r['estado']);
        $this->assertSame('Sem compromisso definido', $r['rotulo']);
        $this->assertSame('previsao_legada', $r['origem'], 'dataFinal é previsto, não promessa');
        $this->assertNull($r['prometida']);
    }

    public function testSemCompromissoESemPrevisao(): void
    {
        $r = painelCompromissoDaOs(null, null, self::HOJE);
        $this->assertSame('sem_compromisso', $r['estado']);
        $this->assertSame('nenhuma', $r['origem']);
    }

    public function testEmDiaAnteriorAoPrazo(): void
    {
        $r = painelCompromissoDaOs(['data_comprometida' => '2028-01-03', 'urgencia' => 'normal', 'etapa' => 'diagnostico'], null, self::HOJE);
        $this->assertSame('em_dia', $r['estado']);
        $this->assertFalse($r['atrasado']);
        $this->assertFalse($r['venceHoje']);
        $this->assertSame('compromisso', $r['origem']);
        $this->assertSame('diagnostico', $r['etapa']);
    }

    public function testVenceHoje(): void
    {
        $r = painelCompromissoDaOs(['data_comprometida' => self::HOJE, 'urgencia' => 'normal'], null, self::HOJE);
        $this->assertSame('vence_hoje', $r['estado']);
        $this->assertTrue($r['venceHoje']);
        $this->assertFalse($r['atrasado']);
    }

    public function testAtrasadoUsaAPromessaNaoADataFinal(): void
    {
        // dataFinal no futuro não mascara atraso da promessa vigente.
        $r = painelCompromissoDaOs(['data_comprometida' => '2027-12-10', 'urgencia' => 'normal'], '2028-06-01', self::HOJE);
        $this->assertSame('atrasado', $r['estado']);
        $this->assertTrue($r['atrasado']);
        $this->assertSame('2027-12-10', $r['prometida']);
    }

    public function testUrgenteEAtrasadoSimultaneamente(): void
    {
        // T18: os dois rótulos precisam coexistir, um não apaga o outro.
        $r = painelCompromissoDaOs(['data_comprometida' => '2027-12-01', 'urgencia' => 'urgente'], null, self::HOJE);
        $this->assertTrue($r['urgente']);
        $this->assertTrue($r['atrasado']);
        $this->assertSame('Atrasado', $r['rotulo']);
    }

    public function testDataComprometidaInvalidaNaoViraPromessa(): void
    {
        $r = painelCompromissoDaOs(['data_comprometida' => 'ontem', 'urgencia' => 'urgente'], null, self::HOJE);
        $this->assertSame('sem_compromisso', $r['estado']);
        $this->assertFalse($r['urgente'], 'sem promessa válida não se marca urgência de prazo');
    }

    public function testEventoDaAgendaMostraUrgenciaMaisAtrasoNoTitulo(): void
    {
        $os = (object) [
            'idOs' => 42, 'nomeCliente' => 'Cliente Teste', 'status' => 'Em Andamento',
            'dataInicial' => '2027-12-01', 'dataFinal' => '2028-01-10', 'faturado' => 0,
            'totalProdutos' => 0, 'totalServicos' => 0, 'valor_desconto' => 0, 'urgente' => 0,
        ];
        $evento = painelEventoDaOs($os, '/os/visualizar/42', null, ['data_comprometida' => '2027-12-05', 'urgencia' => 'urgente', 'etapa' => 'conserto'], self::HOJE);
        $this->assertStringContainsString('URGENTE + ATRASADO', $evento['title']);
        $this->assertSame('atrasado', $evento['extendedProps']['compromisso']['estado']);
        $this->assertSame('2027-12-05', $evento['extendedProps']['compromisso']['prometida']);
        // Fonte canônica: com compromisso ativo o evento sai na data prometida,
        // e a previsão legada continua visível separada no modal (sem confusão).
        $this->assertSame('2027-12-05', $evento['start']);
        // o feed existente formata dataFinal em BR; a promessa crua fica em
        // extendedProps.compromisso.prometida, sem reformatar nada já consumido
        $this->assertSame('10/01/2028', $evento['extendedProps']['dataFinal']);
    }

    public function testEventoSemCompromissoMantemComportamentoAnterior(): void
    {
        $os = (object) [
            'idOs' => 7, 'nomeCliente' => 'X', 'status' => 'Aberto', 'dataInicial' => '2027-12-01',
            'dataFinal' => '2028-01-10', 'faturado' => 0, 'totalProdutos' => 0, 'totalServicos' => 0, 'valor_desconto' => 0,
        ];
        $antigo = painelEventoDaOs($os, '/os/visualizar/7', '/os/editar/7');
        // T60 não-regressão: sem compromisso, a agenda permanece na previsão legada.
        $this->assertSame('2028-01-10', $antigo['start']);
        $this->assertArrayNotHasKey('compromisso', $antigo['extendedProps'], 'sem dados de compromisso, o feed não ganha campos novos');

        $comHoje = painelEventoDaOs($os, '/os/visualizar/7', null, null, self::HOJE);
        $this->assertSame('sem_compromisso', $comHoje['extendedProps']['compromisso']['estado']);
        $this->assertSame('2028-01-10', $comHoje['start'], 'sem promessa não se move o evento');
        $this->assertStringNotContainsString('URGENTE', $comHoje['title']);
    }

    public function testUrgenteLegadoSemCompromissoContinuaVisivel(): void
    {
        $os = (object) [
            'idOs' => 8, 'nomeCliente' => 'Y', 'status' => 'Aberto', 'dataInicial' => '2027-12-01',
            'dataFinal' => '2028-01-10', 'faturado' => 0, 'totalProdutos' => 0, 'totalServicos' => 0,
            'valor_desconto' => 0, 'urgente' => 1,
        ];
        $e = painelEventoDaOs($os, '/os/visualizar/8', null, null, self::HOJE);
        $this->assertTrue($e['extendedProps']['compromisso']['urgente']);
        $this->assertStringContainsString('URGENTE', $e['title']);
    }
}
