<?php

/**
 * Serviço de RECUPERAÇÃO HISTÓRICA do status operacional das OS legadas.
 *
 * Rotina controlada, auditável e REUTILIZÁVEL, separada dos fluxos permanentes
 * de criação, edição, faturamento e entrega das OS. Prepara-se para ser
 * executada futuramente também sobre a base real do LIVE — sempre a partir de um
 * NOVO inventário sobre os dados reais do ambiente de destino, nunca copiando
 * IDs classificados ou valores de outro banco.
 *
 * Modos: inventario | dry-run | aplicar | rollback | relatorio
 *
 * GARANTIAS:
 *  - dry-run não executa NENHUMA escrita;
 *  - a aplicação é transacional, com SELECT ... FOR UPDATE e comparação contra o
 *    snapshot do dry-run: se a OS foi modificada por qualquer operador entre o
 *    dry-run e a aplicação, ela NÃO é sobrescrita silenciosamente;
 *  - idempotente: uma segunda execução não altera nada;
 *  - rollback certificado a partir do snapshot gravado na trilha de auditoria;
 *  - NÃO cria faturamento, pagamento ou lançamento; NÃO movimenta estoque; NÃO
 *    recalcula garantias; NÃO gera entrega; NÃO inventa data de finalização
 *    técnica; NÃO inventa acordo com cliente; NÃO altera compromissos; NÃO
 *    envia e-mail nem mensagem externa; NÃO consome a fila de notificações;
 *  - resolve revisao_status_pendente SOMENTE para as OS efetivamente recuperadas;
 *  - preserva revisao_faturamento_pendente e demais alertas independentes.
 */
require_once __DIR__ . '/Os_recuperacao_historica.php';

class Os_recuperacao_historica_service
{
    /** Identificador estável da trilha de auditoria desta recuperação histórica. */
    public const TRILHA_VERSAO = 'rec_hist_20261224';

    /** Origem registrada na trilha de entrega NÃO é usada: esta rotina não cria entrega. */
    public const ORIGEM = 'recuperacao_historica';

    /** Colunas do inventério exigidas pela missão. */
    public const COLUNAS_INVENTARIO = [
        'OS_ID', 'STATUS_LEGADO_ORIGINAL', 'STATUS_ATUAL', 'REVISAO_STATUS_PENDENTE',
        'ENTREGA_COMPROVADA', 'ORIGEM_ENTREGA', 'DATA_ENTREGA_EXISTENTE',
        'FATURAMENTO_REAL', 'VALOR_FATURADO', 'STATUS_PROPOSTO', 'REGRA_APLICADA',
        'EVIDENCIA_UTILIZADA', 'CONFIANCA_DA_CLASSIFICACAO', 'MOTIVO_DE_PENDENCIA', 'ACAO_PROPOSTA',
    ];

    /** Status operacionais definitivos aceitos como destino. */
    public const STATUS_VALIDOS_DESTINO = ['Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças', 'Finalizado', 'Cancelado', 'Sem Conserto'];

    /** @var mysqli */
    private $db;

    /** @var string */
    private $ambiente;

    public function __construct(mysqli $db, string $ambiente = 'STAGING')
    {
        $this->db = $db;
        $this->db->set_charset('utf8mb4');
        $this->ambiente = $ambiente;
    }

    /**
     * Fonte de verdade financeira — EXATAMENTE a mesma que sustenta a coluna
     * "Valor Faturado" da listagem de OS (Os_model::faturamentoRealDaOs e a
     * expressão vtFaturado de Os_model::listar). Nunca o valor total estimado,
     * nunca valor de orçamento, nunca o status legado isolado.
     */
    private function sqlFaturamentoReal(): string
    {
        $valor = 'COALESCE(l.valor_desconto, l.valor)';

        return "(CASE WHEN (o.lancamento IS NOT NULL AND o.lancamento > 0"
            . " AND EXISTS(SELECT 1 FROM lancamentos l WHERE l.idLancamentos = o.lancamento AND l.tipo = 'receita'))"
            . " THEN (SELECT COALESCE(SUM({$valor}), 0) FROM lancamentos l WHERE l.idLancamentos = o.lancamento AND l.tipo = 'receita'"
            . "       AND COALESCE(l.valor, 0) > 0)"
            . " ELSE (SELECT COALESCE(SUM({$valor}), 0) FROM lancamentos l WHERE l.tipo = 'receita'"
            . "       AND COALESCE(l.valor, 0) > 0"
            . "       AND (l.descricao = CONCAT('Fatura de OS Nº: ', o.idOs)"
            . "            OR l.descricao = CONCAT('Fatura de OS Nº: ', o.idOs, ' ')"
            . "            OR l.descricao = CONCAT('Fatura de OS - #', o.idOs))) END)";
    }

    /**
     * Uma OS tem entrega física comprovada?
     *
     * Reutiliza a semântica já implantada na missão anterior: dataEntrega
     * efetiva, ou entregue_em registrado, ou a indicação legada explícita
     * entrega_legado = 1 (entrega comprovada SEM data — a data permanece nula,
     * nunca se inventa data de entrega).
     */
    private function sqlEntregaComprovada(): string
    {
        return "((o.dataEntrega IS NOT NULL AND o.dataEntrega > '1000-01-01')"
            . " OR o.entregue_em IS NOT NULL"
            . " OR o.entrega_legado = 1)";
    }

    /**
     * Lançamento comprovadamente estornado ou anulado.
     */
    private function sqlFaturamentoEstornado(): string
    {
        return "EXISTS(SELECT 1 FROM lancamentos le WHERE le.tipo = 'receita'"
            . " AND (le.descricao = CONCAT('Fatura de OS Nº: ', o.idOs)"
            . "      OR le.descricao = CONCAT('Fatura de OS Nº: ', o.idOs, ' ')"
            . "      OR le.descricao = CONCAT('Fatura de OS - #', o.idOs))"
            . " AND (COALESCE(le.valor, 0) <= 0"
            . "      OR LOWER(COALESCE(le.descricao, '')) LIKE '%storno%'"
            . "      OR LOWER(COALESCE(le.observacoes, '')) LIKE '%storno%'"
            . "      OR LOWER(COALESCE(le.observacoes, '')) LIKE '%anulad%'))";
    }

    /**
     * Lê o estado atual das OS (snapshot consistente). Somente leitura.
     *
     * @param  list<int>|null  $somenteIds
     * @return list<array<string, mixed>>
     */
    public function lerOs(?array $somenteIds = null, bool $somentePendentes = false): array
    {
        $sql = "SELECT o.idOs, o.status, o.status_legado_original, o.revisao_status_pendente, o.revisao_status_motivo,
                       o.revisao_faturamento_pendente, o.status_migrado_evidencia,
                       o.faturado, o.lancamento, o.valorTotal, o.dataInicial, o.dataFinal, o.dataEntrega,
                       o.entrega_legado, o.entrega_origem, o.entregue_em, o.entrega_observacao,
                       o.garantia, o.garantia_modelo, o.usuarios_id, o.clientes_id, o.urgente,
                       o.descricaoProduto, o.defeito, o.observacoes, o.laudoTecnico,
                       " . $this->sqlFaturamentoReal() . " AS valor_faturado_real,
                       " . $this->sqlEntregaComprovada() . " AS entrega_comprovada,
                       " . $this->sqlFaturamentoEstornado() . " AS faturamento_estornado
                FROM os o WHERE 1=1";
        if ($somentePendentes) {
            $sql .= " AND o.revisao_status_pendente = 1";
        }
        if ($somenteIds !== null && $somenteIds !== []) {
            $ids = implode(',', array_map('intval', $somenteIds));
            $sql .= " AND o.idOs IN ({$ids})";
        }
        $sql .= " ORDER BY o.idOs";

        $res = $this->db->query($sql);
        if (! $res) {
            throw new RuntimeException('Falha ao ler as OS: ' . $this->db->error);
        }

        return $res->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Registros que sustentam a decisão de cada OS (trilha de evidências).
     *
     * @param  array<string, mixed>  $os
     * @return array<string, mixed>
     */
    public function registrosDeSuporte(array $os): array
    {
        $id = (int) $os['idOs'];
        $suporte = [
            'os' => $id,
            'lancamentos_receita' => [],
            'entrega_historico' => [],
            'os_historico' => [],
            'os_finalizacoes' => [],
            'os_compromissos' => [],
        ];

        $q = $this->db->prepare("SELECT idLancamentos, descricao, valor, valor_desconto, desconto, baixado, data_pagamento, tipo
                                 FROM lancamentos WHERE tipo = 'receita'
                                   AND (idLancamentos = ? OR descricao = ? OR descricao = ? OR descricao = ?)");
        $fat1 = 'Fatura de OS Nº: ' . $id;
        $fat2 = 'Fatura de OS Nº: ' . $id . ' ';
        $fat3 = 'Fatura de OS - #' . $id;
        $fk = (int) ($os['lancamento'] ?? 0);
        $q->bind_param('isss', $fk, $fat1, $fat2, $fat3);
        $q->execute();
        $suporte['lancamentos_receita'] = $q->get_result()->fetch_all(MYSQLI_ASSOC);
        $q->close();

        foreach ([
            'entrega_historico' => "SELECT id, evento, data_entrega, data_hora, status_operacional, origem FROM os_entrega_historico WHERE os_id = ? ORDER BY id",
            'os_historico' => "SELECT idHistorico, status_anterior, status_novo, usuarios_id, data_hora FROM os_historico WHERE os_id = ? ORDER BY data_hora, idHistorico",
            'os_finalizacoes' => "SELECT id, compromisso_id, finalizado_em, origem, status_anterior, verificado FROM os_finalizacoes WHERE os_id = ? ORDER BY id",
            'os_compromissos' => "SELECT id, etapa, estado, data_comprometida, data_efetiva, resolvido_em, acordo_cliente, origem, verificado FROM os_compromissos WHERE os_id = ? ORDER BY id",
        ] as $chave => $sqlSuporte) {
            $tabela = ['entrega_historico' => 'os_entrega_historico', 'os_historico' => 'os_historico', 'os_finalizacoes' => 'os_finalizacoes', 'os_compromissos' => 'os_compromissos'][$chave];
            $existe = $this->db->query("SHOW TABLES LIKE '" . $this->db->real_escape_string($tabela) . "'");
            if (! $existe || $existe->num_rows === 0) {
                continue;
            }
            $q = $this->db->prepare($sqlSuporte);
            if (! $q) {
                continue;
            }
            $q->bind_param('i', $id);
            $q->execute();
            $suporte[$chave] = $q->get_result()->fetch_all(MYSQLI_ASSOC);
            $q->close();
        }

        return $suporte;
    }

    /**
     * Monta os fatos e devolve a proposta do motor para uma linha de OS.
     *
     * @param  array<string, mixed>  $os
     * @return array<string, mixed>
     */
    public function propostaPara(array $os): array
    {
        $entregaComprovada = (int) $os['entrega_comprovada'] === 1;
        $valorFaturado = (float) $os['valor_faturado_real'];
        $flagFaturado = (int) $os['faturado'] === 1;

        $fatos = [
            'os_id' => (int) $os['idOs'],
            'status' => (string) $os['status'],
            'status_legado_original' => $os['status_legado_original'],
            'revisao_status_pendente' => (int) $os['revisao_status_pendente'] === 1,
            'entrega_comprovada' => $entregaComprovada,
            'entrega_origem' => $os['entrega_origem'],
            'data_entrega_existente' => $os['dataEntrega'],
            'faturamento_real' => $flagFaturado && $valorFaturado > 0.0,
            'valor_faturado' => $valorFaturado,
            // Indicação de faturamento SEM lançamento financeiro real: nunca serve
            // de evidência e é segregado.
            'falso_faturamento' => $flagFaturado && $valorFaturado <= 0.0,
            'faturamento_estornado' => (int) $os['faturamento_estornado'] === 1,
            'contradicoes' => [],
            'textos' => [
                'descricaoProduto' => (string) ($os['descricaoProduto'] ?? ''),
                'defeito' => (string) ($os['defeito'] ?? ''),
                'observacoes' => (string) ($os['observacoes'] ?? ''),
                'laudoTecnico' => (string) ($os['laudoTecnico'] ?? ''),
            ],
        ];

        return Os_recuperacao_historica::classificar($fatos);
    }

    /**
     * INVENTÁRIO completo (somente leitura).
     *
     * @param  list<int>|null  $somenteIds
     * @return array<string, mixed>
     */
    public function inventariar(?array $somenteIds = null): array
    {
        $linhas = $this->lerOs($somenteIds, false);
        $itens = [];
        $totais = [
            'os_total' => 0,
            'pendentes_antes' => 0,
            'entregues_legadas' => 0,
            'entregues_com_faturamento_real' => 0,
            'recuperado_finalizado' => 0,
            'recuperado_cancelado' => 0,
            'recuperado_sem_conserto' => 0,
            'recuperado_outro_status' => 0,
            'contraditorias' => 0,
            'inconclusivas' => 0,
            'preservadas' => 0,
            'pendentes_depois' => 0,
        ];

        foreach ($linhas as $os) {
            $p = $this->propostaPara($os);
            $pendente = (int) $os['revisao_status_pendente'] === 1;
            $entregaComprovada = (int) $os['entrega_comprovada'] === 1;
            $faturamentoReal = (int) $os['faturado'] === 1 && (float) $os['valor_faturado_real'] > 0.0;

            $totais['os_total']++;
            if ($pendente) {
                $totais['pendentes_antes']++;
                if ($entregaComprovada) {
                    $totais['entregues_legadas']++;
                }
                if ($entregaComprovada && $faturamentoReal) {
                    $totais['entregues_com_faturamento_real']++;
                }
            }

            if (! $pendente) {
                $totais['preservadas']++;
            } elseif ($p['regra_aplicada'] === Os_recuperacao_historica::R_CONTRADITORIA) {
                $totais['contraditorias']++;
            } elseif (! $p['conclusiva']) {
                $totais['inconclusivas']++;
            } elseif ($p['status_proposto'] === 'Finalizado') {
                $totais['recuperado_finalizado']++;
            } elseif ($p['status_proposto'] === 'Cancelado') {
                $totais['recuperado_cancelado']++;
            } elseif ($p['status_proposto'] === 'Sem Conserto') {
                $totais['recuperado_sem_conserto']++;
            } elseif ($p['status_proposto'] !== null) {
                $totais['recuperado_outro_status']++;
            }
            if ($pendente && ! ($p['conclusiva'] && $p['acao_proposta'] === Os_recuperacao_historica::ACAO_RECLASSIFICAR)) {
                $totais['pendentes_depois']++;
            }

            $itens[] = [
                'OS_ID' => (int) $os['idOs'],
                'STATUS_LEGADO_ORIGINAL' => $os['status_legado_original'],
                'STATUS_ATUAL' => $os['status'],
                'REVISAO_STATUS_PENDENTE' => $pendente ? 1 : 0,
                'ENTREGA_COMPROVADA' => $entregaComprovada ? 1 : 0,
                'ORIGEM_ENTREGA' => $os['entrega_origem'],
                'DATA_ENTREGA_EXISTENTE' => $os['dataEntrega'],
                'FATURAMENTO_REAL' => $faturamentoReal ? 1 : 0,
                'VALOR_FATURADO' => number_format((float) $os['valor_faturado_real'], 2, '.', ''),
                'STATUS_PROPOSTO' => $p['status_proposto'],
                'REGRA_APLICADA' => $p['regra_aplicada'],
                'EVIDENCIA_UTILIZADA' => $p['evidencia_utilizada'],
                'CONFIANCA_DA_CLASSIFICACAO' => $p['confianca'],
                'MOTIVO_DE_PENDENCIA' => $p['motivo_pendencia'],
                'ACAO_PROPOSTA' => $p['acao_proposta'],
                'CONCLUSIVA' => $p['conclusiva'] ? 1 : 0,
                'REVISAO_FATURAMENTO_PENDENTE' => (int) $os['revisao_faturamento_pendente'],
                'CAMPOS_COM_HISTORICO_ANTERIOR_IGNORADO' => implode(',', (array) ($p['campos_com_historico_anterior_ignorado'] ?? [])),
                'SNAPSHOT_HASH' => $this->hashSnapshot($os),
            ];
        }

        $totais['reducao_pendencias_percentual'] = $totais['pendentes_antes'] > 0
            ? round((($totais['pendentes_antes'] - $totais['pendentes_depois']) / $totais['pendentes_antes']) * 100, 2)
            : 0.0;

        return [
            'ambiente' => $this->ambiente,
            'gerado_em' => gmdate('Y-m-d\TH:i:s\Z'),
            'trilha_versao' => self::TRILHA_VERSAO,
            'totais' => $totais,
            'itens' => $itens,
        ];
    }

    /**
     * Impressão digital dos campos materiais da OS, usada para detectar
     * alteração concorrente entre o dry-run e a aplicação.
     *
     * @param  array<string, mixed>  $os
     */
    public function hashSnapshot(array $os): string
    {
        $campos = [
            'idOs' => (int) $os['idOs'],
            'status' => (string) $os['status'],
            'status_legado_original' => $os['status_legado_original'],
            'revisao_status_pendente' => (int) $os['revisao_status_pendente'],
            'revisao_faturamento_pendente' => (int) $os['revisao_faturamento_pendente'],
            'faturado' => (int) $os['faturado'],
            'lancamento' => $os['lancamento'] === null ? null : (int) $os['lancamento'],
            'valorTotal' => (string) $os['valorTotal'],
            'dataEntrega' => $os['dataEntrega'],
            'entrega_legado' => (int) $os['entrega_legado'],
            'entrega_origem' => $os['entrega_origem'],
            'entregue_em' => $os['entregue_em'],
            'descricaoProduto' => (string) ($os['descricaoProduto'] ?? ''),
            'defeito' => (string) ($os['defeito'] ?? ''),
            'observacoes' => (string) ($os['observacoes'] ?? ''),
            'laudoTecnico' => (string) ($os['laudoTecnico'] ?? ''),
            'valor_faturado_real' => number_format((float) ($os['valor_faturado_real'] ?? 0), 2, '.', ''),
        ];

        return hash('sha256', json_encode($campos, JSON_UNESCAPED_UNICODE));
    }

    /**
     * DRY-RUN: nenhuma escrita é executada. Devolve exatamente o que a aplicação
     * controlada faria, OS a OS.
     *
     * @param  list<int>|null  $somenteIds
     * @return array<string, mixed>
     */
    public function dryRun(?array $somenteIds = null): array
    {
        $inv = $this->inventariar($somenteIds);
        $planejadas = [];
        foreach ($inv['itens'] as $item) {
            if ((int) $item['REVISAO_STATUS_PENDENTE'] !== 1) {
                continue;
            }
            $planejadas[] = [
                'OS_ID' => $item['OS_ID'],
                'DE_STATUS' => $item['STATUS_ATUAL'],
                'PARA_STATUS' => $item['STATUS_PROPOSTO'],
                'REGRA_APLICADA' => $item['REGRA_APLICADA'],
                'ACAO_PROPOSTA' => $item['ACAO_PROPOSTA'],
                'CONCLUSIVA' => $item['CONCLUSIVA'],
                'EVIDENCIA_UTILIZADA' => $item['EVIDENCIA_UTILIZADA'],
                'SNAPSHOT_HASH' => $item['SNAPSHOT_HASH'],
                'ESCRITA_PREVISTA' => ((int) $item['CONCLUSIVA'] === 1 && $item['ACAO_PROPOSTA'] === Os_recuperacao_historica::ACAO_RECLASSIFICAR)
                    ? 'UPDATE os SET status, revisao_status_pendente=0, revisao_status_motivo, status_migrado_evidencia=1 WHERE idOs (sem tocar datas, financeiro, estoque, garantia ou entrega)'
                    : 'NENHUMA ESCRITA',
            ];
        }

        return [
            'modo' => 'dry-run',
            'escritas_executadas' => 0,
            'ambiente' => $this->ambiente,
            'gerado_em' => gmdate('Y-m-d\TH:i:s\Z'),
            'trilha_versao' => self::TRILHA_VERSAO,
            'totais' => $inv['totais'],
            'plano' => $planejadas,
            'inventario_completo' => $inv['itens'],
        ];
    }

    /**
     * APLICAÇÃO CONTROLADA das decisões conclusivas.
     *
     * @param  array<string, string>  $snapshotsEsperados  os_id => SNAPSHOT_HASH do dry-run
     * @param  list<int>|null         $somenteIds
     * @return array<string, mixed>
     */
    public function aplicar(array $snapshotsEsperados = [], ?array $somenteIds = null, ?int $usuarioId = null): array
    {
        $this->garantirTrilha();
        $linhas = $this->lerOs($somenteIds, true);
        $resultado = [
            'modo' => 'aplicar',
            'ambiente' => $this->ambiente,
            'executado_em' => gmdate('Y-m-d\TH:i:s\Z'),
            'trilha_versao' => self::TRILHA_VERSAO,
            'recuperadas' => [],
            'ignoradas_nao_conclusivas' => [],
            'ignoras_por_alteracao_concorrente' => [],
            'ignoradas_ja_recuperadas' => [],
            'erros' => [],
        ];

        foreach ($linhas as $os) {
            $id = (int) $os['idOs'];
            $snapshotAtual = $this->hashSnapshot($os);

            // --- idempotência: já recuperada nesta trilha ---------------------
            $jaFeita = $this->buscarTrilha($id);
            if ($jaFeita !== null && (int) $jaFeita['revisao_status_pendente'] === 0) {
                $resultado['ignoradas_ja_recuperadas'][] = ['OS_ID' => $id, 'motivo' => 'já recuperada nesta trilha de auditoria'];
                continue;
            }

            $proposta = $this->propostaPara($os);
            if (! $proposta['conclusiva'] || $proposta['acao_proposta'] !== Os_recuperacao_historica::ACAO_RECLASSIFICAR) {
                $resultado['ignoradas_nao_conclusivas'][] = [
                    'OS_ID' => $id,
                    'regra' => $proposta['regra_aplicada'],
                    'motivo' => $proposta['motivo_pendencia'],
                ];
                continue;
            }
            $destino = (string) $proposta['status_proposto'];
            if (! in_array($destino, self::STATUS_VALIDOS_DESTINO, true)) {
                $resultado['erros'][] = ['OS_ID' => $id, 'erro' => 'status de destino inválido: ' . $destino];
                continue;
            }

            // --- proteção contra alteração concorrente ------------------------
            // Se a OS mudou entre o dry-run e agora, NÃO sobrescrever.
            if ($snapshotsEsperados !== []) {
                $esperado = $snapshotsEsperados[$id] ?? ($snapshotsEsperados[(string) $id] ?? null);
                if ($esperado !== null && $esperado !== $snapshotAtual) {
                    $resultado['ignoras_por_alteracao_concorrente'][] = [
                        'OS_ID' => $id,
                        'motivo' => 'a OS foi modificada entre o dry-run e a aplicação; preservada sem sobrescrita',
                        'snapshot_esperado' => $esperado,
                        'snapshot_atual' => $snapshotAtual,
                    ];
                    continue;
                }
            }

            $r = $this->aplicarUma($os, $proposta, $usuarioId);
            if ($r['ok']) {
                $resultado['recuperadas'][] = $r;
            } elseif (($r['motivo'] ?? '') === 'alteracao_concorrente') {
                $resultado['ignoras_por_alteracao_concorrente'][] = ['OS_ID' => $id, 'motivo' => $r['mensagem']];
            } else {
                $resultado['erros'][] = ['OS_ID' => $id, 'erro' => $r['mensagem']];
            }
        }

        return $resultado;
    }

    /**
     * Aplica a recuperação de UMA OS, em transação própria e com lock de linha.
     *
     * Escreve exclusivamente: status, revisao_status_pendente, revisao_status_motivo
     * e status_migrado_evidencia. NÃO escreve datas, valores, estoque, garantia,
     * entrega, compromissos nem fila de e-mail.
     *
     * @param  array<string, mixed>  $os
     * @param  array<string, mixed>  $proposta
     * @return array<string, mixed>
     */
    private function aplicarUma(array $os, array $proposta, ?int $usuarioId): array
    {
        $id = (int) $os['idOs'];
        $destino = (string) $proposta['status_proposto'];
        $statusAnterior = (string) $os['status'];
        $legadoOriginal = $os['status_legado_original'];

        $this->db->begin_transaction();
        try {
            $q = $this->db->prepare('SELECT * FROM os WHERE idOs = ? FOR UPDATE');
            $q->bind_param('i', $id);
            $q->execute();
            $atual = $q->get_result()->fetch_assoc();
            $q->close();

            if (! $atual) {
                $this->db->rollback();
                return ['ok' => false, 'mensagem' => 'OS não encontrada'];
            }
            // Comparação otimista dentro da transação, sob lock.
            $snapshotLock = $this->hashSnapshot(array_merge($os, [
                'status' => $atual['status'],
                'revisao_status_pendente' => $atual['revisao_status_pendente'],
                'faturado' => $atual['faturado'],
                'lancamento' => $atual['lancamento'],
                'valorTotal' => $atual['valorTotal'],
                'dataEntrega' => $atual['dataEntrega'],
                'entrega_legado' => $atual['entrega_legado'],
                'entrega_origem' => $atual['entrega_origem'],
                'entregue_em' => $atual['entregue_em'],
                'revisao_faturamento_pendente' => $atual['revisao_faturamento_pendente'],
            ]));
            if ($snapshotLock !== $this->hashSnapshot($os)) {
                $this->db->rollback();
                return ['ok' => false, 'motivo' => 'alteracao_concorrente', 'mensagem' => 'OS alterada concorrentemente durante a aplicação; nada foi sobrescrito.'];
            }
            if ((int) $atual['revisao_status_pendente'] !== 1) {
                $this->db->rollback();
                return ['ok' => false, 'motivo' => 'ja_regularizada', 'mensagem' => 'A OS já não estava pendente; preservada.'];
            }

            $motivo = 'Status operacional recuperado por RECUPERAÇÃO HISTÓRICA em ' . date('d/m/Y H:i')
                . ' (regra ' . $proposta['regra_aplicada'] . '). Registro histórico preservado; não representa nova finalização técnica realizada hoje.';

            $upd = $this->db->prepare('UPDATE os SET status = ?, revisao_status_pendente = 0, revisao_status_motivo = ?, status_migrado_evidencia = 1 WHERE idOs = ? AND revisao_status_pendente = 1');
            if (! $upd) {
                throw new RuntimeException('prepare UPDATE falhou: ' . $this->db->error);
            }
            $upd->bind_param('ssi', $destino, $motivo, $id);
            if (! $upd->execute()) {
                throw new RuntimeException('UPDATE falhou: ' . $upd->error);
            }
            $afetadas = $upd->affected_rows;
            $upd->close();
            if ($afetadas !== 1) {
                throw new RuntimeException('esperava afetar exatamente 1 linha, afetou ' . $afetadas);
            }

            // --- trilha de auditoria identificada como recuperação histórica ---
            $reversao = [
                'antes' => [
                    'status' => $statusAnterior,
                    'revisao_status_pendente' => 1,
                    'revisao_status_motivo' => $os['revisao_status_motivo'],
                    'status_migrado_evidencia' => (int) $os['status_migrado_evidencia'],
                ],
                'depois' => [
                    'status' => $destino,
                    'revisao_status_pendente' => 0,
                    'revisao_status_motivo' => $motivo,
                    'status_migrado_evidencia' => 1,
                ],
                'preservados' => [
                    'status_legado_original' => $legadoOriginal,
                    'dataEntrega' => $os['dataEntrega'],
                    'entrega_legado' => (int) $os['entrega_legado'],
                    'entrega_origem' => $os['entrega_origem'],
                    'entregue_em' => $os['entregue_em'],
                    'faturado' => (int) $os['faturado'],
                    'lancamento' => $os['lancamento'],
                    'valorTotal' => (string) $os['valorTotal'],
                    'dataFinal' => $os['dataFinal'],
                    'dataInicial' => $os['dataInicial'],
                    'garantia' => $os['garantia'],
                    'revisao_faturamento_pendente' => (int) $os['revisao_faturamento_pendente'],
                ],
                'regra_aplicada' => $proposta['regra_aplicada'],
                'usuario_id' => $usuarioId,
            ];

            $resultadoTrilha = match ($destino) {
                'Finalizado' => 'recuperado_finalizado',
                'Cancelado' => 'recuperado_cancelado',
                'Sem Conserto' => 'recuperado_sem_conserto',
                default => 'recuperado_outro_status',
            };
            $evidencia = mb_substr('[' . self::ORIGEM . '] regra ' . $proposta['regra_aplicada'] . ' | ' . $proposta['evidencia_utilizada'], 0, 250, 'UTF-8');

            $ins = $this->db->prepare('INSERT INTO os_reconciliacao_status_log
                (migration_versao, os_id, status_anterior, status_posterior, status_legado_original, resultado, evidencia,
                 entrega_legado_antes, entrega_legado_depois, entrega_origem_antes, entrega_origem_depois,
                 data_entrega_preservada, faturado_preservado, lancamento_preservado, revisao_status_pendente, reversao_json, criado_em)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $versao = self::TRILHA_VERSAO;
            $el = (int) $os['entrega_legado'];
            $eo = $os['entrega_origem'];
            $de = $os['dataEntrega'];
            $fat = (int) $os['faturado'];
            $lanc = $os['lancamento'] === null ? null : (int) $os['lancamento'];
            $revJson = json_encode($reversao, JSON_UNESCAPED_UNICODE);
            $agora = date('Y-m-d H:i:s');
            $zero = 0;
            $ins->bind_param(
                'sisssssiissssiiss',
                $versao, $id, $statusAnterior, $destino, $legadoOriginal, $resultadoTrilha, $evidencia,
                $el, $el, $eo, $eo,
                $de, $fat, $lanc, $zero, $revJson, $agora
            );
            if (! $ins->execute()) {
                throw new RuntimeException('INSERT trilha falhou: ' . $ins->error);
            }
            $ins->close();

            $this->db->commit();

            return [
                'ok' => true,
                'OS_ID' => $id,
                'de_status' => $statusAnterior,
                'para_status' => $destino,
                'regra_aplicada' => $proposta['regra_aplicada'],
                'evidencia' => $evidencia,
                'trilha_resultado' => $resultadoTrilha,
                'data_final_tecnica_criada' => false,
                'data_entrega_criada' => false,
                'lancamento_criado' => false,
                'estoque_movimentado' => false,
                'email_enviado' => false,
            ];
        } catch (Throwable $e) {
            $this->db->rollback();
            return ['ok' => false, 'mensagem' => $e->getMessage()];
        }
    }

    /**
     * ROLLBACK: restaura exatamente o estado anterior das OS recuperadas por
     * esta trilha de auditoria. Transacional, idempotente e verificado.
     *
     * @param  list<int>|null  $somenteIds
     * @return array<string, mixed>
     */
    public function rollback(?array $somenteIds = null): array
    {
        $this->garantirTrilha();
        $sql = 'SELECT * FROM os_reconciliacao_status_log WHERE migration_versao = ? ORDER BY os_id';
        $q = $this->db->prepare($sql);
        $versao = self::TRILHA_VERSAO;
        $q->bind_param('s', $versao);
        $q->execute();
        $trilha = $q->get_result()->fetch_all(MYSQLI_ASSOC);
        $q->close();

        $out = ['modo' => 'rollback', 'ambiente' => $this->ambiente, 'executado_em' => gmdate('Y-m-d\TH:i:s\Z'), 'restauradas' => [], 'nao_aplicadas' => [], 'erros' => []];
        foreach ($trilha as $linha) {
            $id = (int) $linha['os_id'];
            if ($somenteIds !== null && $somenteIds !== [] && ! in_array($id, array_map('intval', $somenteIds), true)) {
                continue;
            }
            $rev = json_decode((string) $linha['reversao_json'], true);
            if (! is_array($rev) || ! isset($rev['antes'])) {
                $out['erros'][] = ['OS_ID' => $id, 'erro' => 'snapshot de reversão ausente ou inválido'];
                continue;
            }
            $antes = $rev['antes'];
            $this->db->begin_transaction();
            try {
                $q = $this->db->prepare('SELECT idOs, status, revisao_status_pendente FROM os WHERE idOs = ? FOR UPDATE');
                $q->bind_param('i', $id);
                $q->execute();
                $atual = $q->get_result()->fetch_assoc();
                $q->close();
                if (! $atual) {
                    throw new RuntimeException('OS não encontrada');
                }
                if ((int) $atual['revisao_status_pendente'] === 1 && (string) $atual['status'] === (string) $antes['status']) {
                    $this->db->rollback();
                    $out['nao_aplicadas'][] = ['OS_ID' => $id, 'motivo' => 'já estava no estado anterior (rollback idempotente)'];
                    continue;
                }
                $upd = $this->db->prepare('UPDATE os SET status = ?, revisao_status_pendente = ?, revisao_status_motivo = ?, status_migrado_evidencia = ? WHERE idOs = ?');
                $st = (string) $antes['status'];
                $rp = (int) $antes['revisao_status_pendente'];
                $rm = $antes['revisao_status_motivo'];
                $me = (int) $antes['status_migrado_evidencia'];
                $upd->bind_param('sisii', $st, $rp, $rm, $me, $id);
                if (! $upd->execute()) {
                    throw new RuntimeException('UPDATE rollback falhou: ' . $upd->error);
                }
                $upd->close();
                $del = $this->db->prepare('DELETE FROM os_reconciliacao_status_log WHERE migration_versao = ? AND os_id = ?');
                $del->bind_param('si', $versao, $id);
                $del->execute();
                $del->close();
                $this->db->commit();
                $out['restauradas'][] = ['OS_ID' => $id, 'status_restaurado' => $st, 'revisao_status_pendente_restaurado' => $rp];
            } catch (Throwable $e) {
                $this->db->rollback();
                $out['erros'][] = ['OS_ID' => $id, 'erro' => $e->getMessage()];
            }
        }

        return $out;
    }

    /** Cria a tabela de trilha se ainda não existir (idempotente, sem migration nova). */
    private function garantirTrilha(): void
    {
        $t = $this->db->query("SHOW TABLES LIKE 'os_reconciliacao_status_log'");
        if (! $t || $t->num_rows === 0) {
            throw new RuntimeException('A tabela os_reconciliacao_status_log não existe neste ambiente; aplique primeiro a migration 20261224010000_add_os_independent_states_and_delivery.');
        }
    }

    /** @return array<string, mixed>|null */
    private function buscarTrilha(int $osId): ?array
    {
        $q = $this->db->prepare('SELECT * FROM os_reconciliacao_status_log WHERE migration_versao = ? AND os_id = ? LIMIT 1');
        $v = self::TRILHA_VERSAO;
        $q->bind_param('si', $v, $osId);
        $q->execute();
        $r = $q->get_result()->fetch_assoc();
        $q->close();

        return $r ?: null;
    }

    /**
     * Efeitos colaterais proibidos: prova objetiva de que nada foi criado.
     *
     * @return array<string, mixed>
     */
    public function indicadoresProtegidos(): array
    {
        $um = function (string $sql): int {
            $r = $this->db->query($sql);
            if (! $r) {
                return -1;
            }
            $row = $r->fetch_row();

            return (int) ($row[0] ?? 0);
        };

        return [
            'lancamentos_total' => $um('SELECT COUNT(*) FROM lancamentos'),
            'lancamentos_soma_centavos' => $um('SELECT COALESCE(ROUND(SUM(valor)*100),0) FROM lancamentos'),
            'produtos_total' => $um('SELECT COUNT(*) FROM produtos'),
            'estoque_soma' => $um('SELECT COALESCE(SUM(estoque),0) FROM produtos'),
            'garantias_total' => $um('SELECT COUNT(*) FROM garantias'),
            'vendas_total' => $um('SELECT COUNT(*) FROM vendas'),
            'os_historico_total' => $um('SELECT COUNT(*) FROM os_historico'),
            'os_compromissos_total' => $um('SELECT COUNT(*) FROM os_compromissos'),
            'os_compromisso_historico_total' => $um('SELECT COUNT(*) FROM os_compromisso_historico'),
            'os_finalizacoes_total' => $um('SELECT COUNT(*) FROM os_finalizacoes'),
            'os_entrega_historico_total' => $um('SELECT COUNT(*) FROM os_entrega_historico'),
            'email_queue_total' => $um('SELECT COUNT(*) FROM email_queue'),
            'email_status_notice_ledger_total' => $um('SELECT COUNT(*) FROM email_status_notice_ledger'),
            'os_com_data_final_tecnica_nova' => $um("SELECT COUNT(*) FROM os WHERE dataFinal IS NOT NULL AND dataFinal > '1000-01-01'"),
            'os_com_data_entrega' => $um("SELECT COUNT(*) FROM os WHERE dataEntrega IS NOT NULL AND dataEntrega > '1000-01-01'"),
            'radar_qualidade_verificados' => $um('SELECT COALESCE(SUM(verificado),0) FROM os_compromissos'),
        ];
    }
}
