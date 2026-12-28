<?php

use PHPUnit\Framework\TestCase;

/**
 * Independência entre Status Operacional, Faturamento real e Entrega física
 * (OPS-01, OPS-02, OPS-03) — com o conjunto operacional DEFINITIVO de SETE
 * estados (refinamento operacional de 2026-12-24).
 *
 * "Negociação" e "Aprovado" deixaram de ser status operacionais: passarão a
 * pertencer a um futuro módulo de orçamento, negociação comercial e aprovação
 * digital pelo cliente. Ocorrências HISTÓRICAS dessas palavras continuam
 * preservadas; apenas novas atribuições são recusadas.
 */
final class OsEstadosIndependentesTest extends TestCase
{
    protected function setUp(): void
    {
        $raiz = dirname(__DIR__, 2);
        foreach (['status', 'date', 'os', 'configuracoes'] as $helper) {
            require_once $raiz . '/application/helpers/' . $helper . '_helper.php';
        }
        require_once $raiz . '/application/libraries/Email_queue_policy.php';
    }

    /** T01 — existem exatamente sete status operacionais válidos. */
    public function testConjuntoExatoDosSeteStatusOperacionais(): void
    {
        $esperados = [
            'Aberto',
            'Orçamento', 'Em Andamento', 'Aguardando Peças',
            'Finalizado', 'Cancelado', 'Sem Conserto',
        ];
        $this->assertSame($esperados, OS_STATUS_OPERACIONAIS_IDS);
        $this->assertCount(7, osStatusOperacionaisOpcoes());
        $this->assertTrue(osStatusOperacionalValido('Aberto'));
        $this->assertTrue(osStatusOperacionalValido('Orçamento'));
        $this->assertTrue(osStatusOperacionalValido('Em Andamento'));
        $this->assertTrue(osStatusOperacionalValido('Aguardando Peças'));
        $this->assertTrue(osStatusOperacionalValido('Finalizado'));
        $this->assertTrue(osStatusOperacionalValido('Cancelado'));
        $this->assertTrue(osStatusOperacionalValido('Sem Conserto'));
        $this->assertFalse(osStatusOperacionalValido('Inválido'));
    }

    /** T02, T03, T04 — Negociação, Aprovado, Faturado e Entregue estão ausentes. */
    public function testStatusRemovidosNaoSaoOperacionais(): void
    {
        foreach (['Negociação', 'Negociacao', 'negociação', 'Aprovado', 'aprovado', 'Faturado', 'faturado', 'Entregue', 'entregue'] as $removido) {
            $this->assertFalse(osStatusOperacionalValido($removido), "Status '{$removido}' não pode ser operacional válido.");
            $this->assertNotContains($removido, OS_STATUS_OPERACIONAIS_IDS);
            $this->assertArrayHasKey('status', osStatusNaoAtribuivel($removido) ? ['status' => true] : [], "Status '{$removido}' deve ser reconhecido como não atribuível.");
        }
        $this->assertSame([], array_values(array_intersect(OS_STATUS_OPERACIONAIS_IDS, ['Negociação', 'Aprovado', 'Faturado', 'Entregue'])));
        $this->assertTrue(osStatusLegadoNaoOperacional('Faturado'));
        $this->assertTrue(osStatusLegadoNaoOperacional('Entregue'));
        $this->assertTrue(osStatusLegadoNaoOperacional('entregue'));
        $this->assertFalse(osStatusLegadoNaoOperacional('Finalizado'));
    }

    /** T05 — POST direto não permite atribuir status removido. */
    public function testPostDiretoRejeitaNegociacaoEAprovado(): void
    {
        $base = [
            'dataInicial' => '2026-12-24',
            'dataPrometida' => '2026-12-28',
            'clientes_id' => '1',
            'usuarios_id' => '2',
        ];
        foreach (['Negociação', 'Negociacao', 'negociação', 'Aprovado', 'aprovado'] as $removido) {
            [$dados, $erros] = osDadosDoFormulario($base + ['status' => $removido]);
            $this->assertArrayHasKey('status', $erros, "POST direto não pode atribuir '{$removido}'.");
            $this->assertSame(osMensagemStatusNaoAtribuivel($removido), $erros['status']);
        }
    }

    public function testValidacaoFormularioRejeitaFaturadoEEntregueEMasPermiteLegadoInalterado(): void
    {
        $base = [
            'dataInicial' => '2026-12-24',
            'dataPrometida' => '2026-12-28',
            'clientes_id' => '1',
            'usuarios_id' => '2',
        ];

        // POST direto ou criação tentando atribuir Faturado ou Entregue (T02 / T03)
        foreach (['Faturado', 'Entregue', 'faturado', 'entregue', 'QualquerCoisa'] as $invalido) {
            [$dados, $erros] = osDadosDoFormulario($base + ['status' => $invalido]);
            $this->assertArrayHasKey('status', $erros, "Status '{$invalido}' deveria ser rejeitado.");
        }

        // Todos os 7 operacionais são aceitos
        foreach (OS_STATUS_OPERACIONAIS_IDS as $valido) {
            [$dados, $erros] = osDadosDoFormulario($base + ['status' => $valido]);
            $this->assertArrayNotHasKey('status', $erros, "Status '{$valido}' deveria ser aceito.");
            $this->assertSame($valido, $dados['status']);
        }

        // Edição de OS legada mantendo o mesmo status legado inalterado é permitida (não bloqueia edição legítima)
        [$dadosLegado, $errosLegado] = osDadosDoFormulario($base + ['status' => 'Entregue'], 'Entregue');
        $this->assertArrayNotHasKey('status', $errosLegado);

        // Mas tentar mudar uma OS Aberto para Entregue continua bloqueado
        [$dadosHack, $errosHack] = osDadosDoFormulario($base + ['status' => 'Entregue'], 'Aberto');
        $this->assertArrayHasKey('status', $errosHack);
    }

    public function testFonteDeVerdadeDoFaturamentoERegistroRealNaoValorOuStatus(): void
    {
        // Caso real OS 1303 (pré-reconciliação): status='Faturado', faturado=0, lancamento=NULL, valorTotal=0
        $os1303 = (object) ['status' => 'Faturado', 'faturado' => 0, 'lancamento' => null, 'valorTotal' => 0.0];
        $this->assertFalse(osEstaFaturada($os1303), 'OS Faturado sem registro financeiro real NÃO é faturada.');

        // Caso real OS 1240: status='Entregue', faturado=0, lancamento=NULL, valorTotal=300.00
        $os1240 = (object) ['status' => 'Entregue', 'faturado' => 0, 'lancamento' => null, 'valorTotal' => 300.00];
        $this->assertFalse(osEstaFaturada($os1240), 'valorTotal > 0 isolado NÃO prova faturamento.');

        // Faturamento real de valor zero (T09)
        $osZeroFaturada = (object) ['status' => 'Finalizado', 'faturado' => 1, 'lancamento' => 999, 'valorTotal' => 0.0, 'faturado_real' => true, 'valor_faturado_real' => 0.0, 'faturamento_baixado' => false];
        $this->assertTrue(osEstaFaturada($osZeroFaturada));
        $sitZero = osSituacaoFaturamento($osZeroFaturada);
        $this->assertTrue($sitZero['faturado']);
        $this->assertSame(0.0, $sitZero['valor_faturado']);
        $this->assertFalse($sitZero['baixado'], 'Faturamento não equivale a pagamento (T08).');
        $this->assertSame('faturado_aberto', $sitZero['situacao']);

        // Faturado e pago (recebido)
        $osPaga = (object) ['status' => 'Finalizado', 'faturado' => 1, 'lancamento' => 100, 'faturado_real' => true, 'valor_faturado_real' => 150.0, 'faturamento_baixado' => true, 'faturamento_data_pagamento' => '2026-12-20'];
        $sitPaga = osSituacaoFaturamento($osPaga);
        $this->assertSame('faturado_recebido', $sitPaga['situacao']);
        $this->assertTrue($sitPaga['baixado']);
    }

    public function testFaturaDoFormularioSuportaValorZeroExplicitoERejeitaNegativo(): void
    {
        $os = (object) ['idOs' => 50, 'clientes_id' => 1, 'nomeCliente' => 'Cliente Teste'];
        $totaisZero = ['bruto' => 0.0, 'desconto' => 0.0, 'total' => 0.0];
        $totaisNeg = ['bruto' => -10.0, 'desconto' => 0.0, 'total' => -10.0];
        $postBase = ['descricao' => 'Fatura de OS Nº: 50', 'vencimento' => '2026-12-30', 'formaPgto' => 'Pix'];

        [$l1, $e1] = osFaturaDoFormulario($postBase, $os, $totaisZero, 1);
        $this->assertNotEmpty($e1);

        [$l2, $e2] = osFaturaDoFormulario($postBase + ['permitir_valor_zero' => '1'], $os, $totaisZero, 1);
        $this->assertSame([], $e2);
        $this->assertSame(0.0, $l2['valor']);
        $this->assertSame(0.0, $l2['valor_desconto']);

        [$l3, $e3] = osFaturaDoFormulario($postBase + ['permitir_valor_zero' => '1'], $os, $totaisNeg, 1);
        $this->assertNotEmpty($e3);
    }

    public function testSituacaoEntregaDistingueDataEfetivaDeLegadoSemDataENaoInventaData(): void
    {
        $entregueComData = (object) ['status' => 'Finalizado', 'dataEntrega' => '2026-12-22', 'entrega_legado' => 0];
        $sit1 = osSituacaoEntrega($entregueComData);
        $this->assertTrue($sit1['entregue']);
        $this->assertSame('entregue', $sit1['tipo']);
        $this->assertSame('2026-12-22', $sit1['data']);
        $this->assertFalse($sit1['legado_sem_data']);
        $this->assertSame('Entregue em 22/12/2026', $sit1['tooltip']);

        $entregueLegado = (object) ['status' => 'Entregue', 'dataEntrega' => null, 'entrega_legado' => 1];
        $sit2 = osSituacaoEntrega($entregueLegado);
        $this->assertTrue($sit2['entregue']);
        $this->assertSame('entregue_legado_sem_data', $sit2['tipo']);
        $this->assertNull($sit2['data']);
        $this->assertTrue($sit2['legado_sem_data']);

        $apenasFaturada = (object) ['status' => 'Em Andamento', 'faturado' => 1, 'lancamento' => 50, 'dataEntrega' => null, 'entrega_legado' => 0];
        $sit3 = osSituacaoEntrega($apenasFaturada);
        $this->assertFalse($sit3['entregue']);
        $this->assertSame('nao_entregue', $sit3['tipo']);
        $this->assertNull($sit3['data']);
    }

    public function testEdicaoDeOsFaturadaCanceladaELegadaPreservaRestricoesLegitimas(): void
    {
        $osFat = (object) ['status' => 'Em Andamento', 'faturado' => 1, 'lancamento' => 10, 'revisao_status_pendente' => 0];
        $this->assertFalse(osEditavel($osFat, true, false), 'Retirar Faturado do status não contorna bloqueio de edição de OS realmente faturada.');
        $this->assertTrue(osEditavel($osFat, true, true), 'Com control_editos=true, OS faturada pode ser editada.');

        $osCanc = (object) ['status' => 'Cancelado', 'faturado' => 0, 'lancamento' => null, 'revisao_status_pendente' => 0];
        $this->assertFalse(osEditavel($osCanc, true, false));

        $osLegadaRevisao = (object) ['status' => 'Entregue', 'faturado' => 1, 'lancamento' => 15, 'revisao_status_pendente' => 1];
        $this->assertTrue(osEditavel($osLegadaRevisao, true, false), 'OS legada pendente de revisão não pode ter edição legítima bloqueada.');
        $this->assertFalse(osEditavel($osLegadaRevisao, false, true), 'Sem permissão eOs continua bloqueado.');
    }

    public function testNotificacoesDeEventosIndependentesRespeitamPoliticaSemHardcode(): void
    {
        $this->assertFalse(Email_queue_policy::automaticEventAllowed(['email_automatico' => '0', 'os_notification' => 'todos', 'os_email_notificar_faturamento' => '1'], 'faturamento'));
        $this->assertFalse(Email_queue_policy::automaticEventAllowed(['email_automatico' => '1', 'os_notification' => 'nenhum', 'os_email_notificar_faturamento' => '1'], 'faturamento'));

        $cfgFat = ['email_automatico' => '1', 'os_notification' => 'cliente', 'os_email_notificar_faturamento' => '1', 'os_email_notificar_entrega' => '0'];
        $this->assertTrue(Email_queue_policy::automaticEventAllowed($cfgFat, 'faturamento'));
        $this->assertFalse(Email_queue_policy::automaticEventAllowed($cfgFat, 'entrega'));

        $cfgEnt = ['email_automatico' => '1', 'os_notification' => 'cliente', 'os_email_notificar_faturamento' => '0', 'os_email_notificar_entrega' => '1'];
        $this->assertFalse(Email_queue_policy::automaticEventAllowed($cfgEnt, 'faturamento'));
        $this->assertTrue(Email_queue_policy::automaticEventAllowed($cfgEnt, 'entrega'));
    }
}
