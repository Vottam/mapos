<?php

use PHPUnit\Framework\TestCase;

/**
 * Refinamento operacional definitivo — conjunto de SETE status operacionais e
 * independência entre situação operacional, faturamento real e entrega física.
 *
 * Cobre T01 a T12 do contrato de certificação da missão
 * KVM4_MAPOS_STAGING_FINAL_OPERATIONAL_REFINEMENT.
 */
final class OsRefinamentoOperacionalSeteStatusTest extends TestCase
{
    private const DEFINITIVOS = ['Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças', 'Finalizado', 'Cancelado', 'Sem Conserto'];

    private const BASE_FORM = [
        'dataInicial' => '2026-12-24',
        'dataPrometida' => '2026-12-28',
        'clientes_id' => '1',
        'usuarios_id' => '2',
    ];

    protected function setUp(): void
    {
        $raiz = dirname(__DIR__, 2);
        foreach (['status', 'date', 'os', 'configuracoes', 'painel'] as $helper) {
            $caminho = $raiz . '/application/helpers/' . $helper . '_helper.php';
            if (is_file($caminho)) {
                require_once $caminho;
            }
        }
    }

    /** T01 — existem exatamente sete status operacionais válidos, nesta ordem. */
    public function testT01ExistemExatamenteSeteStatusOperacionaisValidos(): void
    {
        $this->assertSame(self::DEFINITIVOS, OS_STATUS_OPERACIONAIS_IDS);
        $this->assertCount(7, OS_STATUS_OPERACIONAIS_IDS);
        $opcoes = osStatusOperacionaisOpcoes();
        $this->assertCount(7, $opcoes);
        $this->assertSame(self::DEFINITIVOS, array_values($opcoes), 'A ordem definitiva é etapa inicial, intermediária e final.');
        $this->assertSame(self::DEFINITIVOS, array_keys($opcoes), 'As chaves são os próprios rótulos canônicos.');
        foreach (self::DEFINITIVOS as $status) {
            $this->assertTrue(osStatusOperacionalValido($status), "'{$status}' deve ser válido.");
        }
        // Etapas declaradas pelo proprietário.
        $this->assertSame('Aberto', OS_STATUS_OPERACIONAIS_IDS[0]);
        $this->assertSame(['Orçamento', 'Em Andamento', 'Aguardando Peças'], array_slice(OS_STATUS_OPERACIONAIS_IDS, 1, 3));
        $this->assertSame(['Finalizado', 'Cancelado', 'Sem Conserto'], array_slice(OS_STATUS_OPERACIONAIS_IDS, 4, 3));
    }

    /** T02 — Negociação não pode ser atribuído a uma nova OS. */
    public function testT02NegociacaoNaoPodeSerAtribuido(): void
    {
        foreach (['Negociação', 'Negociacao', 'negociação', 'NEGOCIAÇÃO'] as $forma) {
            $this->assertFalse(osStatusOperacionalValido($forma));
            [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + ['status' => $forma]);
            $this->assertArrayHasKey('status', $erros, "'{$forma}' não pode ser aceito.");
        }
    }

    /** T03 — Aprovado não pode ser atribuído a uma nova OS. */
    public function testT03AprovadoNaoPodeSerAtribuido(): void
    {
        foreach (['Aprovado', 'aprovado', 'APROVADO'] as $forma) {
            $this->assertFalse(osStatusOperacionalValido($forma));
            [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + ['status' => $forma]);
            $this->assertArrayHasKey('status', $erros, "'{$forma}' não pode ser aceito.");
        }
    }

    /** T04 — Faturado e Entregue continuam ausentes da lista. */
    public function testT04FaturadoEEntregueContinuamAusentes(): void
    {
        $this->assertNotContains('Faturado', OS_STATUS_OPERACIONAIS_IDS);
        $this->assertNotContains('Entregue', OS_STATUS_OPERACIONAIS_IDS);
        $this->assertFalse(osStatusOperacionalValido('Faturado'));
        $this->assertFalse(osStatusOperacionalValido('Entregue'));
        $this->assertTrue(osStatusLegadoNaoOperacional('Faturado'));
        $this->assertTrue(osStatusLegadoNaoOperacional('Entregue'));
    }

    /** T05 — POST direto não permite atribuir status removido. */
    public function testT05PostDiretoRejeitaStatusRemovido(): void
    {
        foreach (['Negociação', 'Aprovado', 'Faturado', 'Entregue', 'qualquer'] as $removido) {
            [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + ['status' => $removido]);
            $this->assertArrayHasKey('status', $erros, "POST direto atribuindo '{$removido}' deve falhar.");
            $this->assertNotSame($removido, $dados['status'] ?? null, "'{$removido}' não pode sobreviver na normalização.");
            $this->assertSame('', $dados['status'], "O valor recusado '{$removido}' deve ser esvaziado na saída normalizada.");
        }
    }

    /** T06 — a API respeita o mesmo contrato do núcleo. */
    public function testT06ApiRespeitaOMesmoContrato(): void
    {
        $raiz = dirname(__DIR__, 2);
        $api = $raiz . '/application/controllers/api/v1/OsController.php';
        $portal = $raiz . '/application/controllers/api/v1/client/ClientOsController.php';
        $this->assertFileExists($api);
        $this->assertFileExists($portal);
        $fonteApi = (string) file_get_contents($api);
        $fontePortal = (string) file_get_contents($portal);

        // A API não mantém lista paralela: usa a MESMA validação canônica do núcleo.
        foreach ([$fonteApi, $fontePortal] as $fonte) {
            $this->assertStringContainsString('osStatusOperacionalValido', $fonte);
            $this->assertStringContainsString('osMensagemStatusNaoAtribuivel', $fonte);
        }

        // Nenhuma ATRIBUIÇÃO literal de status removido: os textos 'Negociação' /
        // 'Aprovado' só podem existir em comentário, nunca em comparação ou escrita.
        foreach ([$fonteApi, $fontePortal] as $fonte) {
            $semComentarios = (string) preg_replace('#//[^\n]*#', '', $fonte);
            $semComentarios = (string) preg_replace('#/\*.*?\*/#s', '', $semComentarios);
            foreach (["=== 'Negociação'", "=== 'Aprovado'", "'status' => 'Negociação'", "'status' => 'Aprovado'"] as $proibido) {
                $this->assertStringNotContainsString($proibido, $semComentarios, "A API não pode atribuir {$proibido}.");
            }
        }

        // O portal do cliente continua aceitando abertura de OS, mas só com status válido.
        $this->assertStringContainsString("'Aberto'", $fontePortal, 'O portal do cliente abre OS como Aberto por padrão.');

        // E o núcleo recusa exatamente o que a API deve recusar.
        foreach (['Negociação', 'Negociacao', 'Aprovado', 'Faturado', 'Entregue'] as $removido) {
            $this->assertFalse(osStatusOperacionalValido($removido), "A API herda a recusa de {$removido}.");
            $this->assertNotSame('', osMensagemStatusNaoAtribuivel($removido), "A API devolve mensagem específica para {$removido}.");
        }
    }

    /** T07 — filtros e relatórios respeitam a lista definitiva. */
    public function testT07FiltrosERelatoriosRespeitamAListaDefinitiva(): void
    {
        $raiz = dirname(__DIR__, 2);
        $formulario = (string) file_get_contents($raiz . '/application/views/os/formulario.php');
        $this->assertStringNotContainsString("'Negociação'", $formulario, 'O formulário de OS não pode oferecer Negociação.');
        $this->assertStringNotContainsString("'Aprovado'", $formulario, 'O formulário de OS não pode oferecer Aprovado.');

        $relatorio = (string) file_get_contents($raiz . '/application/views/relatorios/rel_os.php');
        $this->assertStringNotContainsString("'Negociação'", $relatorio, 'O relatório de OS não pode oferecer Negociação.');
        $this->assertStringNotContainsString("'Aprovado'", $relatorio, 'O relatório de OS não pode oferecer Aprovado.');

        $painel = (string) file_get_contents($raiz . '/application/views/mapos/painel.php');
        $this->assertStringNotContainsString("'Negociação'", $painel, 'O painel não pode oferecer Negociação.');
        $this->assertStringNotContainsString("'Aprovado'", $painel, 'O painel não pode oferecer Aprovado.');

        // O helper de painel não pode contar status removido como operacional.
        if (function_exists('painelStatusOperacionais')) {
            $this->assertSame(self::DEFINITIVOS, painelStatusOperacionais());
        }
    }

    /** T08 — históricos antigos permanecem intactos: a leitura de status preserva valor legado. */
    public function testT08HistoricosAntigosPermanecemIntactos(): void
    {
        // A existência das funções de exibição histórica prova que a palavra
        // continua legível; apenas a ATRIBUIÇÃO nova é proibida.
        $this->assertTrue(function_exists('osStatusExibicaoHistorica'), 'Deve existir exibição histórica para status removido.');
        $this->assertTrue(function_exists('osStatusNaoAtribuivel'));
        foreach (['Negociação', 'Aprovado', 'Faturado', 'Entregue'] as $historico) {
            $this->assertNotSame('', osStatusExibicaoHistorica($historico), "O registro histórico '{$historico}' deve continuar legível.");
            $this->assertTrue(osStatusNaoAtribuivel($historico), "Mas '{$historico}' não pode ser atribuível novamente.");
        }
        // Status legado puro continua distinguido do status operacional.
        $this->assertFalse(osStatusLegadoNaoOperacional('Negociação'), 'Negociação não é status legado de faturamento/entrega: é status operacional removido.');
        $this->assertFalse(osStatusLegadoNaoOperacional('Aprovado'));
    }

    /** T09 — renegociação de promessa permanece funcional e independente da lista de status. */
    public function testT09RenegociacaoDePromessaPermaneceFuncional(): void
    {
        $raiz = dirname(__DIR__, 2);
        // As superfícies de negociação de prazo NÃO foram tocadas por esta missão.
        $this->assertFileExists($raiz . '/assets/js/modules/os/negociacao-promessa.js', 'A negociação de data prometida deve permanecer.');
        $this->assertFileExists($raiz . '/assets/js/modules/os/negociacao-detalhes.js', 'Os detalhes de negociação devem permanecer.');

        // A palavra "Negociação" continua existindo no vocabulário de compromisso.
        $helper = (string) file_get_contents($raiz . '/application/helpers/os_helper.php');
        $this->assertStringContainsString('acordo_cliente', $helper, 'O acordo com o cliente deve permanecer no domínio de compromissos.');

        // E a lista de status operacionais não contém Negociação: são domínios separados.
        $this->assertNotContains('Negociação', OS_STATUS_OPERACIONAIS_IDS);
    }

    /** T10 — faturamento antecipado preserva status intermediário. */
    public function testT10FaturamentoAntecipadoPreservaStatusIntermediario(): void
    {
        // O status operacional é validado sem qualquer referência a faturamento.
        foreach (['Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças'] as $intermediario) {
            [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + ['status' => $intermediario]);
            $this->assertArrayNotHasKey('status', $erros);
            $this->assertSame($intermediario, $dados['status'], "Faturamento antecipado não pode alterar '{$intermediario}'.");
        }
        $raiz = dirname(__DIR__, 2);
        $helper = (string) file_get_contents($raiz . '/application/helpers/os_helper.php');
        $this->assertStringNotContainsString("if (\$faturado) \$status", $helper, 'Não pode existir derivação de status a partir de faturamento.');
    }

    /** T11 — finalização técnica sem entrega continua possível. */
    public function testT11FinalizacaoTecnicaSemEntregaContinuaPossivel(): void
    {
        [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + ['status' => 'Finalizado']);
        $this->assertArrayNotHasKey('status', $erros, 'Finalizado não depende de entrega física.');
        $this->assertSame('Finalizado', $dados['status']);
        [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + ['status' => 'Finalizado', 'dataEntrega' => '']);
        $this->assertArrayNotHasKey('status', $erros, 'Finalizado com data de entrega vazia continua válido.');
    }

    /** T12 — entrega física preserva o resultado operacional. */
    public function testT12EntregaFisicaPreservaResultadoOperacional(): void
    {
        foreach (['Finalizado', 'Cancelado', 'Sem Conserto', 'Em Andamento'] as $status) {
            [$dados, $erros] = osDadosDoFormulario(self::BASE_FORM + [
                'status' => $status,
                'dataEntrega' => '2026-12-24',
                'entrega_legado' => '1',
            ]);
            $this->assertArrayNotHasKey('status', $erros, "Entrega não pode invalidar '{$status}'.");
            $this->assertSame($status, $dados['status'], "Entrega física não pode sobrescrever '{$status}'.");
        }
    }
}
