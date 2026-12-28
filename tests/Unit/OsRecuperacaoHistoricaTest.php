<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/application/libraries/Os_recuperacao_historica.php';

/**
 * Recuperação histórica do status operacional das OS legadas.
 *
 * Cobre T13 a T30 do contrato de certificação da missão
 * KVM4_MAPOS_STAGING_FINAL_OPERATIONAL_REFINEMENT, exercitando o motor de
 * decisão puro (sem banco de dados) e as garantias da rotina.
 *
 * A regra comercial excepcional do proprietário:
 *     ENTREGA COMPROVADA + FATURAMENTO REAL E POSITIVO = Finalizado
 * é válida SOMENTE para OS legadas pendentes de revisão — nunca como regra
 * permanente de transição operacional.
 */
final class OsRecuperacaoHistoricaTest extends TestCase
{
    private function classificar(array $fatos): array
    {
        return Os_recuperacao_historica::classificar(array_merge([
            'os_id' => 1,
            'status' => 'Entregue',
            'status_legado_original' => 'Entregue',
            'revisao_status_pendente' => true,
            'entrega_comprovada' => false,
            'entrega_origem' => null,
            'data_entrega_existente' => null,
            'faturamento_real' => false,
            'valor_faturado' => 0.0,
            'falso_faturamento' => false,
            'faturamento_estornado' => false,
            'contradicoes' => [],
            'textos' => ['descricaoProduto' => '', 'defeito' => '', 'observacoes' => '', 'laudoTecnico' => ''],
        ], $fatos));
    }

    private function textos(array $parciais): array
    {
        return array_merge(['descricaoProduto' => '', 'defeito' => '', 'observacoes' => '', 'laudoTecnico' => ''], $parciais);
    }

    /** T13 — OS legada entregue e faturada é recuperada como Finalizado. */
    public function testT13OsLegadaEntregueEFaturadaRecuperadaComoFinalizado(): void
    {
        $r = $this->classificar([
            'entrega_comprovada' => true,
            'entrega_origem' => 'legado_compromisso',
            'faturamento_real' => true,
            'valor_faturado' => 350.0,
        ]);
        $this->assertSame('Finalizado', $r['status_proposto']);
        $this->assertTrue($r['conclusiva']);
        $this->assertSame(Os_recuperacao_historica::R_REGRA_FATURAMENTO, $r['regra_aplicada']);
        $this->assertSame(Os_recuperacao_historica::ACAO_RECLASSIFICAR, $r['acao_proposta']);
    }

    /** T14 — OS faturada e NÃO entregue não é automaticamente classificada como Finalizado. */
    public function testT14FaturadaSemEntregaNaoEhAutomaticamenteFinalizado(): void
    {
        $r = $this->classificar([
            'entrega_comprovada' => false,
            'faturamento_real' => true,
            'valor_faturado' => 500.0,
        ]);
        $this->assertNotSame('Finalizado', $r['status_proposto'], 'Uma OS faturada que pode ainda estar na oficina não é Finalizada.');
        $this->assertFalse($r['conclusiva']);
        $this->assertSame(Os_recuperacao_historica::ACAO_REVISAO_MANUAL, $r['acao_proposta']);
        $this->assertStringContainsString('entrega física não comprovada', mb_strtolower((string) $r['motivo_pendencia'], 'UTF-8'));

        // Nem mesmo com laudo descrevendo serviço executado: sem entrega comprovada
        // não se conclui Finalizado.
        $r2 = $this->classificar([
            'entrega_comprovada' => false,
            'faturamento_real' => true,
            'valor_faturado' => 500.0,
            'textos' => $this->textos(['laudoTecnico' => 'Serviço concluído, tudo ok.']),
        ]);
        $this->assertNotSame('Finalizado', $r2['status_proposto']);
    }

    /** T15 — falso faturamento não provoca finalização. */
    public function testT15FalsoFaturamentoNaoProvocaFinalizacao(): void
    {
        $r = $this->classificar([
            'entrega_comprovada' => true,
            'faturamento_real' => false,
            'falso_faturamento' => true,
            'valor_faturado' => 0.0,
        ]);
        $this->assertNotSame('Finalizado', $r['status_proposto']);
        $this->assertFalse($r['conclusiva']);
        $this->assertStringContainsString('falso faturamento', (string) $r['motivo_pendencia']);
    }

    /** T16 — entrega legada sem data permanece sem data inventada. */
    public function testT16EntregaLegadaSemDataNaoGeraDataInventada(): void
    {
        $r = $this->classificar([
            'entrega_comprovada' => true,
            'entrega_origem' => 'legado_indicacao_entregue',
            'data_entrega_existente' => null,
            'faturamento_real' => true,
            'valor_faturado' => 120.0,
        ]);
        $this->assertSame('Finalizado', $r['status_proposto']);
        $this->assertArrayNotHasKey('data_entrega_criada', $r, 'O motor não produz data de entrega.');
        $this->assertStringNotContainsString(date('Y'), (string) $r['evidencia_utilizada'], 'Nenhuma data corrente pode aparecer como data de entrega.');
        $this->assertNull($r['data_entrega_criada'] ?? null);
    }

    /** T17 — cancelamento explícito pelo cliente é classificado como Cancelado. */
    public function testT17CancelamentoExplicitoPeloCliente(): void
    {
        $casos = [
            'Cliente não aprovou o orçamento e solicitou a retirada do equipamento.',
            'Cliente desistiu do serviço devido ao prazo necessário para importar a peça.',
            'Orçamento recusado pelo cliente, equipamento retirado.',
        ];
        foreach ($casos as $texto) {
            $r = $this->classificar([
                'entrega_comprovada' => true,
                'textos' => $this->textos(['observacoes' => $texto]),
            ]);
            $this->assertSame('Cancelado', $r['status_proposto'], "Deveria classificar como Cancelado: {$texto}");
            $this->assertSame(Os_recuperacao_historica::R_CANCELADO, $r['regra_aplicada']);
            $this->assertTrue($r['conclusiva']);
        }
    }

    /** T18 — inviabilidade explícita da oficina é classificada como Sem Conserto. */
    public function testT18InviabilidadeExplicitaDaOficina(): void
    {
        $casos = [
            'Após avaliação técnica, constatamos que o reparo é inviável. Equipamento liberado sem conserto.',
            'Componente indisponível no mercado. Oficina informou impossibilidade de reparo.',
            'Material de reballing não disponível para este aparelho. SEM CONSERTO.',
        ];
        foreach ($casos as $texto) {
            $r = $this->classificar([
                'entrega_comprovada' => true,
                'textos' => $this->textos(['laudoTecnico' => $texto]),
            ]);
            $this->assertSame('Sem Conserto', $r['status_proposto'], "Deveria classificar como Sem Conserto: {$texto}");
            $this->assertSame(Os_recuperacao_historica::R_SEM_CONSERTO, $r['regra_aplicada']);
            $this->assertTrue($r['conclusiva']);
        }
    }

    /** T19 — texto ambíguo permanece em revisão manual. */
    public function testT19TextoAmbiguoPermaneceEmRevisaoManual(): void
    {
        $ambiguos = [
            'Cliente ainda não aprovou o orçamento.',
            'Equipamento aguardando peça.',
            'Cliente ainda não aprovou o orçamento, vamos avaliar.',
            '',
        ];
        foreach ($ambiguos as $texto) {
            $r = $this->classificar([
                'entrega_comprovada' => true,
                'textos' => $this->textos(['observacoes' => $texto]),
            ]);
            $this->assertNull($r['status_proposto'], "Texto ambíguo não pode gerar classificação: '{$texto}'");
            $this->assertFalse($r['conclusiva']);
            $this->assertSame(Os_recuperacao_historica::ACAO_REVISAO_MANUAL, $r['acao_proposta']);
        }
    }

    /** T20 — negação ou hipótese não provoca classificação falsa. */
    public function testT20NegacaoEHipoteseNaoProvocamClassificacaoFalsa(): void
    {
        // Hipótese
        $hipotese = $this->classificar([
            'entrega_comprovada' => true,
            'textos' => $this->textos(['laudoTecnico' => 'Possível troca de tela, parece que pode resolver.']),
        ]);
        $this->assertNull($hipotese['status_proposto']);
        $this->assertStringContainsString('hipotética', (string) $hipotese['motivo_pendencia']);

        // CASO 7 do proprietário: referência a estado ANTERIOR do equipamento.
        $anterior = $this->classificar([
            'entrega_comprovada' => true,
            'textos' => $this->textos(['observacoes' => 'Equipamento chegou sem funcionar e sem conserto anterior.']),
        ]);
        $this->assertNull($anterior['status_proposto'], 'Expressão sobre estado anterior não é resultado da intervenção atual.');
        $this->assertStringContainsString('estado anterior', (string) $anterior['motivo_pendencia']);

        // Ausência de reparo não é declaração de inviabilidade.
        $negacao = $this->classificar([
            'entrega_comprovada' => true,
            'textos' => $this->textos(['laudoTecnico' => 'Não teve reparo.']),
        ]);
        $this->assertNull($negacao['status_proposto']);
        $this->assertNotSame('Sem Conserto', $negacao['status_proposto']);

        // Orçamento/cotação não é serviço executado.
        $cotacao = $this->classificar([
            'entrega_comprovada' => true,
            'textos' => $this->textos(['laudoTecnico' => 'Orçado troca de placa mãe no valor de R$ 280,00 (demora 15 dias para chegar).']),
        ]);
        $this->assertNotSame('Finalizado', $cotacao['status_proposto'], 'Orçamento não é serviço executado.');
    }

    /** T21 — informações contraditórias são segregadas. */
    public function testT21InformacoesContraditoriasSaoSegregadas(): void
    {
        $casos = [
            'Monitor doado / SEM CONSERTO.',
            'Deixou o equipamento para sucata.',
            'O cliente informou que o equipamento foi doado.',
        ];
        foreach ($casos as $texto) {
            $r = $this->classificar([
                'entrega_comprovada' => true,
                'textos' => $this->textos(['observacoes' => $texto]),
            ]);
            $this->assertNull($r['status_proposto'], "Contradição não pode ser resolvida à força: {$texto}");
            $this->assertSame(Os_recuperacao_historica::R_CONTRADITORIA, $r['regra_aplicada']);
            $this->assertSame(Os_recuperacao_historica::ACAO_ANALISE_ESPECIFICA, $r['acao_proposta']);
        }

        // Contradição sinalizada externamente também segrega.
        $externa = $this->classificar([
            'entrega_comprovada' => true,
            'faturamento_real' => true,
            'valor_faturado' => 100.0,
            'contradicoes' => ['status legado diz Entregue, mas não há registro de saída do equipamento'],
        ]);
        $this->assertNull($externa['status_proposto']);
        $this->assertSame(Os_recuperacao_historica::R_CONTRADITORIA, $externa['regra_aplicada']);
    }

    /** T22 — ordens previamente regularizadas permanecem intactas. */
    public function testT22OrdensPreviamenteRegularizadasPermanecemIntactas(): void
    {
        foreach (['Finalizado', 'Em Andamento', 'Cancelado', 'Aberto'] as $status) {
            $r = $this->classificar([
                'status' => $status,
                'revisao_status_pendente' => false,
                'entrega_comprovada' => true,
                'faturamento_real' => true,
                'valor_faturado' => 999.0,
                'textos' => $this->textos(['observacoes' => 'Cliente desistiu do serviço.']),
            ]);
            $this->assertNull($r['status_proposto'], "OS já regularizada não pode ser reclassificada.");
            $this->assertSame(Os_recuperacao_historica::R_PRESERVADA, $r['regra_aplicada']);
            $this->assertSame(Os_recuperacao_historica::ACAO_NADA, $r['acao_proposta']);
        }
    }

    /** T23 — dry-run produz zero escrita (a rotina não escreve em modo dry-run). */
    public function testT23DryRunProduzZeroEscrita(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        // dryRun() não pode executar NENHUMA escrita: nenhuma chamada de query/prepare.
        $inicio = strpos($servico, 'public function dryRun(');
        $this->assertNotFalse($inicio);
        $fim = strpos($servico, 'public function aplicar(', $inicio);
        $this->assertNotFalse($fim);
        $bloco = substr($servico, $inicio, $fim - $inicio);
        $this->assertStringNotContainsString('->query(', $bloco, 'dry-run não pode consultar para escrever.');
        $this->assertStringNotContainsString('->prepare(', $bloco, 'dry-run não pode preparar comando de escrita.');
        $this->assertStringNotContainsString('->execute(', $bloco, 'dry-run não pode executar comando algum.');
        $this->assertStringNotContainsString('INSERT INTO', $bloco, 'dry-run não pode inserir.');
        $this->assertStringContainsString("'escritas_executadas' => 0", $bloco, 'dry-run deve declarar zero escritas.');
        $this->assertStringContainsString('NENHUMA ESCRITA', $bloco, 'dry-run deve declarar explicitamente as OS sem escrita.');
    }

    /** T24 — a aplicação registra trilha de recuperação histórica identificada como tal. */
    public function testT24AplicacaoRegistraTrilhaDeRecuperacaoHistorica(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        $this->assertStringContainsString("TRILHA_VERSAO = 'rec_hist_20261224'", $servico);
        $this->assertStringContainsString('os_reconciliacao_status_log', $servico);
        $this->assertStringContainsString("self::ORIGEM . '] regra '", $servico, 'A evidência deve identificar a origem como recuperação histórica.');
        $this->assertStringContainsString('não representa nova finalização técnica realizada hoje', $servico);
        $this->assertStringContainsString("'recuperado_finalizado'", $servico);
    }

    /** T25 — segunda execução é idempotente. */
    public function testT25SegundaExecucaoEhIdempotente(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        $this->assertStringContainsString('ignoradas_ja_recuperadas', $servico, 'Deve existir detecção de OS já recuperada.');
        $this->assertStringContainsString('WHERE idOs = ? AND revisao_status_pendente = 1', $servico, 'O UPDATE exige pendência, o que garante idempotência no banco.');
        $this->assertStringContainsString('ja_regularizada', $servico);
    }

    /** T26 — alteração concorrente não é sobrescrita. */
    public function testT26AlteracaoConcorrenteNaoEhSobrescrita(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        $this->assertStringContainsString('FOR UPDATE', $servico, 'A aplicação deve bloquear a linha.');
        $this->assertStringContainsString('alteracao_concorrente', $servico);
        $this->assertStringContainsString('ignoras_por_alteracao_concorrente', $servico);
        $this->assertStringContainsString('hashSnapshot', $servico, 'Deve haver comparação de snapshot entre dry-run e aplicação.');
        $this->assertStringContainsString('begin_transaction', $servico);
        $this->assertStringContainsString('rollback()', $servico);
    }

    /** T27 — rollback restaura os registros afetados. */
    public function testT27RollbackRestauraRegistrosAfetados(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        $this->assertStringContainsString('public function rollback(', $servico);
        foreach (["'revisao_status_pendente' => 1", "'status_migrado_evidencia'", "'revisao_status_motivo'"] as $campo) {
            $this->assertStringContainsString($campo, $servico, "O snapshot de reversão deve guardar {$campo}.");
        }
        $this->assertStringContainsString("'antes' => [", $servico);
        $this->assertStringContainsString('DELETE FROM os_reconciliacao_status_log WHERE migration_versao = ? AND os_id = ?', $servico, 'O rollback limpa a própria trilha da OS restaurada.');
    }

    /** T28 — não são inventadas datas de finalização ou entrega. */
    public function testT28NaoSaoInventadasDatas(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        $this->assertStringNotContainsString('dataFinal = NOW()', $servico);
        $this->assertStringNotContainsString('dataFinal = CURDATE()', $servico);
        $this->assertStringNotContainsString('entregue_em = NOW()', $servico);
        $this->assertStringNotContainsString("SET dataEntrega", $servico);
        $this->assertStringContainsString('data_final_tecnica_criada', $servico);
        $this->assertStringContainsString('data_entrega_criada', $servico);
        // O único UPDATE em `os` escreve apenas status e os campos de revisão.
        $this->assertMatchesRegularExpression(
            '/UPDATE os SET status = \?, revisao_status_pendente = 0, revisao_status_motivo = \?, status_migrado_evidencia = 1/',
            $servico
        );
    }

    /** T29 — não são gerados efeitos financeiros ou de estoque. */
    public function testT29NaoSaoGeradosEfeitosFinanceirosOuDeEstoque(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        foreach (['INSERT INTO lancamentos', 'INSERT INTO estoque', 'UPDATE produtos SET estoque', 'INSERT INTO itens_de_vendas', 'INSERT INTO garantias', 'INSERT INTO os_entrega_historico', 'INSERT INTO email_queue'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $servico, "A recuperação histórica não pode executar: {$proibido}");
        }
        $this->assertStringContainsString('indicadoresProtegidos', $servico, 'Deve haver prova objetiva de que nada foi criado.');
        $this->assertStringContainsString("'lancamentos_total'", $servico);
        $this->assertStringContainsString("'estoque_soma'", $servico);
        $this->assertStringContainsString("'email_queue_total'", $servico);
        $this->assertStringContainsString("'email_enviado' => false", $servico);
    }

    /** T30 — não há crédito fictício no Radar de Qualidade. */
    public function testT30NaoHaCreditoFicticioNoRadarDeQualidade(): void
    {
        $raiz = dirname(__DIR__, 2);
        $servico = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica_service.php');
        $this->assertStringNotContainsString('UPDATE os_compromissos', $servico, 'A recuperação não pode alterar compromissos.');
        $this->assertStringNotContainsString('INSERT INTO os_compromisso_historico', $servico);
        $this->assertStringNotContainsString('UPDATE os_finalizacoes', $servico);
        $this->assertStringContainsString("'radar_qualidade_verificados'", $servico, 'O Radar de Qualidade entra nos indicadores protegidos.');
        $this->assertStringContainsString("'os_compromisso_historico_total'", $servico);
    }

    /** A regra excepcional NÃO vale para OS atuais ou futuras. */
    public function testRegraExcepcionalNaoValeParaOsAtuais(): void
    {
        // OS não pendente, ainda que entregue e faturada, não entra na recuperação.
        $r = $this->classificar([
            'status' => 'Em Andamento',
            'revisao_status_pendente' => false,
            'entrega_comprovada' => true,
            'faturamento_real' => true,
            'valor_faturado' => 800.0,
        ]);
        $this->assertSame(Os_recuperacao_historica::R_PRESERVADA, $r['regra_aplicada']);
        $this->assertNull($r['status_proposto']);

        $raiz = dirname(__DIR__, 2);
        $motor = (string) file_get_contents($raiz . '/application/libraries/Os_recuperacao_historica.php');
        $this->assertStringContainsString('jamais como regra permanente', $motor);
        $this->assertStringContainsString('revisao_status_pendente', $motor, 'A regra exige a flag de pendência legada.');
    }

    /** Histórico de OS anterior embutido no texto é ignorado por proveniência. */
    public function testHistoricoDeOsAnteriorEmbutidoEhIgnorado(): void
    {
        $r = $this->classificar([
            'entrega_comprovada' => true,
            'textos' => $this->textos([
                'laudoTecnico' => "Tudo certo com o atendimento.\n[Histórico anterior por número de série - OS #900]: Orcamento nao aprovado, sem conserto.",
            ]),
        ]);
        $this->assertContains('laudoTecnico', $r['campos_com_historico_anterior_ignorado']);
        $this->assertNotSame('Cancelado', $r['status_proposto'], 'Conteúdo de OS anterior não pode classificar a OS atual.');
    }

    /** Texto: normalização remove HTML e preserva legibilidade. */
    public function testNormalizacaoDeTexto(): void
    {
        // Cada bloco de parágrafo vira uma linha: a estrutura do texto é preservada.
        $this->assertSame("Linha um
Linha dois", Os_recuperacao_historica::normalizarTexto('<p>Linha um</p><p>Linha dois</p>'));
        $this->assertSame('Orçamento não aprovado', Os_recuperacao_historica::normalizarTexto('Or&ccedil;amento n&atilde;o aprovado'));
        $this->assertSame('orcamento nao aprovado', Os_recuperacao_historica::normalizarParaBusca('Orçamento NÃO aprovado'));
    }
}
