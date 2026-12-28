<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Migration aditiva, auditável, idempotente e reversível (OPS-05):
 * Independência entre Status Operacional (9 estados), Faturamento real e Entrega física.
 *
 * - Adiciona colunas aditivas em `os` e tabelas `os_entrega_historico`,
 *   `os_reconciliacao_status_log` e `os_reconciliacao_config_log`.
 * - Reconcilia OS legadas (`Faturado` / `Entregue`) preservando evidências confiáveis
 *   quando existirem (`os_historico` / `os_finalizacoes`) e mantendo estados indeterminados
 *   preservados com `revisao_status_pendente = 1`, sem presumir `Finalizado` nem `Cancelado`.
 * - Não fabrica lançamentos financeiros, não fabrica datas de entrega, não altera pagamentos,
 *   não mexe em estoque, não altera garantias históricas, não notifica clientes e não apaga histórico.
 */
class Migration_add_os_independent_states_and_delivery extends CI_Migration
{
    private const VERSAO = '20261224010000';

    private const STATUS_OPERACIONAIS = [
        'Orçamento',
        'Negociação',
        'Aberto',
        'Aprovado',
        'Em Andamento',
        'Aguardando Peças',
        'Finalizado',
        'Cancelado',
        'Sem Conserto',
    ];

    private const STATUS_LEGADOS = ['Faturado', 'Entregue'];

    private const COLUNAS_OS = [
        'entregue_em' => 'DATETIME NULL DEFAULT NULL',
        'entregue_por' => 'INT NULL DEFAULT NULL',
        'entrega_origem' => 'VARCHAR(32) NULL DEFAULT NULL',
        'entrega_legado' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'entrega_observacao' => 'VARCHAR(255) NULL DEFAULT NULL',
        'status_legado_original' => 'VARCHAR(45) NULL DEFAULT NULL',
        'revisao_status_pendente' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'revisao_status_motivo' => 'VARCHAR(255) NULL DEFAULT NULL',
        'status_migrado_evidencia' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'revisao_faturamento_pendente' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];

    public function up(): void
    {
        $this->garantirSchemaAditivo();
        $this->reconciliarOsLegadas();
        $this->atualizarConfigOsStatusList();
    }

    public function down(): void
    {
        // 1. Reverte exatamente cada OS registrada no log desta versão usando reversao_json.
        if ($this->db->table_exists('os_reconciliacao_status_log') && $this->db->field_exists('reversao_json', 'os_reconciliacao_status_log')) {
            $logs = $this->db
                ->where('migration_versao', self::VERSAO)
                ->order_by('id', 'desc')
                ->get('os_reconciliacao_status_log')
                ->result();

            foreach ($logs as $log) {
                $osId = (int) ($log->os_id ?? 0);
                if ($osId <= 0) {
                    continue;
                }
                $snap = json_decode((string) ($log->reversao_json ?? ''), true);
                if (! is_array($snap)) {
                    $snap = [];
                }
                $restore = [];
                foreach ([
                    'status',
                    'entrega_legado',
                    'entrega_origem',
                    'status_legado_original',
                    'revisao_status_pendente',
                    'revisao_status_motivo',
                    'status_migrado_evidencia',
                    'revisao_faturamento_pendente',
                ] as $col) {
                    if (array_key_exists($col, $snap) && $this->db->field_exists($col, 'os')) {
                        $restore[$col] = $snap[$col];
                    }
                }
                if ($restore !== []) {
                    $this->db->where('idOs', $osId)->update('os', $restore);
                }
            }
        }

        // 2. Restaura configuracoes.os_status_list a partir do snapshot auditável.
        if ($this->db->table_exists('os_reconciliacao_config_log')) {
            $logsCfg = $this->db
                ->where('migration_versao', self::VERSAO)
                ->get('os_reconciliacao_config_log')
                ->result();
            foreach ($logsCfg as $cfg) {
                if ($this->db->table_exists('configuracoes')) {
                    $existe = $this->db->where('config', (string) $cfg->chave)->count_all_results('configuracoes') > 0;
                    if ($existe) {
                        $this->db->where('config', (string) $cfg->chave)->update('configuracoes', ['valor' => $cfg->valor_anterior]);
                    }
                }
            }
            $this->db->query('DROP TABLE IF EXISTS `os_reconciliacao_config_log`');
        }

        // 3. Remove eventos legados criados pela migration e dropa tabelas aditivas.
        if ($this->db->table_exists('os_entrega_historico')) {
            $this->db->where('evento', 'legado_reconciliado')->delete('os_entrega_historico');
            $this->db->query('DROP TABLE IF EXISTS `os_entrega_historico`');
        }
        if ($this->db->table_exists('os_reconciliacao_status_log')) {
            $this->db->query('DROP TABLE IF EXISTS `os_reconciliacao_status_log`');
        }

        // 4. Remove as colunas aditivas de `os`.
        foreach (array_keys(self::COLUNAS_OS) as $col) {
            if ($this->db->field_exists($col, 'os')) {
                $this->db->query('ALTER TABLE `os` DROP COLUMN `' . $col . '`');
            }
        }
        unset($this->db->data_cache['field_names'], $this->db->data_cache['table_names']);
    }

    private function garantirSchemaAditivo(): void
    {
        foreach (self::COLUNAS_OS as $col => $def) {
            if (! $this->db->field_exists($col, 'os')) {
                $this->db->query('ALTER TABLE `os` ADD COLUMN `' . $col . '` ' . $def);
            }
        }
        unset($this->db->data_cache['field_names']['os']);

        if (! $this->db->table_exists('os_entrega_historico')) {
            $this->db->query(
                'CREATE TABLE `os_entrega_historico` ('
                . ' `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `os_id` INT NOT NULL,'
                . ' `evento` VARCHAR(32) NOT NULL,'
                . ' `data_entrega` DATE NULL DEFAULT NULL,'
                . ' `data_hora` DATETIME NOT NULL,'
                . ' `usuarios_id` INT NULL DEFAULT NULL,'
                . ' `status_operacional` VARCHAR(45) NULL DEFAULT NULL,'
                . ' `origem` VARCHAR(32) NOT NULL DEFAULT \'operador\','
                . ' `observacao` VARCHAR(255) NULL DEFAULT NULL,'
                . ' `criado_em` DATETIME NOT NULL,'
                . ' PRIMARY KEY (`id`),'
                . ' KEY `ix_os_entrega_hist_os` (`os_id`, `id`),'
                . ' KEY `ix_os_entrega_hist_data` (`data_entrega`),'
                . ' CONSTRAINT `fk_os_entrega_hist_os` FOREIGN KEY (`os_id`) REFERENCES `os` (`idOs`) ON DELETE CASCADE'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
            );
        }

        if (! $this->db->table_exists('os_reconciliacao_status_log')) {
            $this->db->query(
                'CREATE TABLE `os_reconciliacao_status_log` ('
                . ' `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `migration_versao` VARCHAR(20) NOT NULL,'
                . ' `os_id` INT NOT NULL,'
                . ' `status_anterior` VARCHAR(45) NULL DEFAULT NULL,'
                . ' `status_posterior` VARCHAR(45) NULL DEFAULT NULL,'
                . ' `status_legado_original` VARCHAR(45) NULL DEFAULT NULL,'
                . ' `resultado` VARCHAR(32) NOT NULL,'
                . ' `evidencia` VARCHAR(255) NOT NULL,'
                . ' `entrega_legado_antes` TINYINT(1) NOT NULL DEFAULT 0,'
                . ' `entrega_legado_depois` TINYINT(1) NOT NULL DEFAULT 0,'
                . ' `entrega_origem_antes` VARCHAR(32) NULL DEFAULT NULL,'
                . ' `entrega_origem_depois` VARCHAR(32) NULL DEFAULT NULL,'
                . ' `data_entrega_preservada` DATE NULL DEFAULT NULL,'
                . ' `faturado_preservado` TINYINT(1) NULL DEFAULT NULL,'
                . ' `lancamento_preservado` INT NULL DEFAULT NULL,'
                . ' `revisao_status_pendente` TINYINT(1) NOT NULL DEFAULT 0,'
                . ' `reversao_json` TEXT NULL DEFAULT NULL,'
                . ' `criado_em` DATETIME NOT NULL,'
                . ' PRIMARY KEY (`id`),'
                . ' UNIQUE KEY `uq_os_reconciliacao_versao_os` (`migration_versao`, `os_id`),'
                . ' KEY `ix_os_reconciliacao_resultado` (`resultado`),'
                . ' CONSTRAINT `fk_os_reconciliacao_os` FOREIGN KEY (`os_id`) REFERENCES `os` (`idOs`) ON DELETE CASCADE'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
            );
        }

        if (! $this->db->table_exists('os_reconciliacao_config_log')) {
            $this->db->query(
                'CREATE TABLE `os_reconciliacao_config_log` ('
                . ' `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `migration_versao` VARCHAR(20) NOT NULL,'
                . ' `chave` VARCHAR(64) NOT NULL,'
                . ' `valor_anterior` TEXT NULL DEFAULT NULL,'
                . ' `valor_posterior` TEXT NULL DEFAULT NULL,'
                . ' `criado_em` DATETIME NOT NULL,'
                . ' PRIMARY KEY (`id`),'
                . ' UNIQUE KEY `uq_os_reconciliacao_cfg_versao_chave` (`migration_versao`, `chave`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
            );
        }

        unset($this->db->data_cache['table_names']);
    }

    private function reconciliarOsLegadas(): void
    {
        $jaProcessadas = [];
        $logs = $this->db
            ->select('os_id')
            ->where('migration_versao', self::VERSAO)
            ->get('os_reconciliacao_status_log')
            ->result();
        foreach ($logs as $l) {
            $jaProcessadas[(int) $l->os_id] = true;
        }

        $osLegadas = $this->db
            ->where_in('status', self::STATUS_LEGADOS)
            ->order_by('idOs', 'asc')
            ->get('os')
            ->result();

        if ($osLegadas === []) {
            return;
        }

        // Pré-carrega evidências de os_historico, os_finalizacoes e lancamentos (read-only).
        $histPorOs = [];
        if ($this->db->table_exists('os_historico')) {
            foreach ($this->db->order_by('data_hora', 'asc')->order_by('idHistorico', 'asc')->get('os_historico')->result() as $h) {
                $histPorOs[(int) $h->os_id][] = $h;
            }
        }
        $finPorOs = [];
        if ($this->db->table_exists('os_finalizacoes')) {
            foreach ($this->db->order_by('id', 'asc')->get('os_finalizacoes')->result() as $f) {
                $finPorOs[(int) $f->os_id][] = $f;
            }
        }
        $lancPorId = [];
        $lancPorDesc = [];
        if ($this->db->table_exists('lancamentos')) {
            $this->db->where('tipo', 'receita');
            if ($this->db->field_exists('descricao', 'lancamentos')) {
                foreach ($this->db->get('lancamentos')->result() as $l) {
                    $lancPorId[(int) $l->idLancamentos] = $l;
                    $desc = (string) ($l->descricao ?? '');
                    if ($desc !== '') {
                        $lancPorDesc[$desc][] = $l;
                    }
                }
            }
        }

        $agora = date('Y-m-d H:i:s');

        foreach ($osLegadas as $osRow) {
            $idOs = (int) $osRow->idOs;
            if (isset($jaProcessadas[$idOs])) {
                continue;
            }

            $statusOriginal = (string) $osRow->status;
            $dataEntregaBruta = trim((string) ($osRow->dataEntrega ?? ''));
            $dataEntregaValida = ($dataEntregaBruta !== '' && ! str_starts_with($dataEntregaBruta, '0000-00-00'))
                ? substr($dataEntregaBruta, 0, 10)
                : null;
            $faturadoFlag = (int) ($osRow->faturado ?? 0) === 1;
            $lancamentoId = ! empty($osRow->lancamento) && (int) $osRow->lancamento > 0 ? (int) $osRow->lancamento : null;
            $valorTotal = (float) ($osRow->valorTotal ?? 0);

            // Snapshot exato para reversibilidade fiel (down()).
            $reversao = [
                'status' => $osRow->status,
                'entrega_legado' => (int) ($osRow->entrega_legado ?? 0),
                'entrega_origem' => $osRow->entrega_origem ?? null,
                'status_legado_original' => $osRow->status_legado_original ?? null,
                'revisao_status_pendente' => (int) ($osRow->revisao_status_pendente ?? 0),
                'revisao_status_motivo' => $osRow->revisao_status_motivo ?? null,
                'status_migrado_evidencia' => (int) ($osRow->status_migrado_evidencia ?? 0),
                'revisao_faturamento_pendente' => (int) ($osRow->revisao_faturamento_pendente ?? 0),
            ];

            // Verifica existência de faturamento real (nunca fabrica lançamentos).
            $temLancamentoReal = false;
            if ($faturadoFlag) {
                if ($lancamentoId !== null && isset($lancPorId[$lancamentoId])) {
                    $temLancamentoReal = true;
                } else {
                    $candidatosDesc = [
                        'Fatura de OS Nº: ' . $idOs,
                        'Fatura de OS Nº: ' . $idOs . ' ',
                        'Fatura de OS - #' . $idOs,
                    ];
                    foreach ($candidatosDesc as $desc) {
                        if (! empty($lancPorDesc[$desc])) {
                            $temLancamentoReal = true;
                            break;
                        }
                    }
                }
            }
            $falsoFaturamento = ($statusOriginal === 'Faturado' && ! $temLancamentoReal)
                || ($statusOriginal === 'Entregue' && ! $temLancamentoReal && ! $faturadoFlag && $valorTotal > 0);

            // Analisa evidência confiável de status operacional anterior.
            [$statusRecuperado, $evidencia, $ambiguidade] = $this->identificarEvidenciaOperacional(
                $histPorOs[$idOs] ?? [],
                $finPorOs[$idOs] ?? []
            );

            $novoStatus = $statusOriginal;
            $resultado = 'indeterminado_revisao';
            $revisaoPendente = 1;
            $statusMigradoEvidencia = 0;
            $revisaoMotivo = null;

            if ($statusRecuperado !== null && $ambiguidade === null) {
                $novoStatus = $statusRecuperado;
                $resultado = 'recuperado_evidencia';
                $revisaoPendente = 0;
                $statusMigradoEvidencia = 1;
                $revisaoMotivo = 'Status operacional recuperado com evidência documental: ' . mb_substr($evidencia, 0, 180, 'UTF-8');
            } else {
                $motivoBase = $ambiguidade !== null
                    ? ('Divergência histórica preservada para revisão manual: ' . $ambiguidade)
                    : ('Status legado "' . $statusOriginal . '" sem histórico conclusivo de transição operacional; preservado para revisão manual.');
                $revisaoMotivo = mb_substr($motivoBase, 0, 255, 'UTF-8');
            }

            $entregaLegadoAntes = (int) ($osRow->entrega_legado ?? 0);
            $entregaOrigemAntes = $osRow->entrega_origem ?? null;
            $entregaLegadoDepois = $entregaLegadoAntes;
            $entregaOrigemDepois = $entregaOrigemAntes;

            if ($dataEntregaValida !== null) {
                // Preserva dataEntrega original sem modificar nem fabricar data.
                $entregaLegadoDepois = 0;
                $entregaOrigemDepois = $entregaOrigemAntes ?: 'legado_data_confirmada';
            } elseif ($statusOriginal === 'Entregue') {
                // Entrega legada sem data comprovada: NÃO fabrica dataEntrega.
                $entregaLegadoDepois = 1;
                $entregaOrigemDepois = $entregaOrigemAntes ?: 'legado_sem_data';
            }

            $updateOs = [
                'status' => $novoStatus,
                'status_legado_original' => $osRow->status_legado_original ?: $statusOriginal,
                'revisao_status_pendente' => $revisaoPendente,
                'revisao_status_motivo' => $revisaoMotivo,
                'status_migrado_evidencia' => $statusMigradoEvidencia,
                'revisao_faturamento_pendente' => $falsoFaturamento ? 1 : (int) ($osRow->revisao_faturamento_pendente ?? 0),
                'entrega_legado' => $entregaLegadoDepois,
                'entrega_origem' => $entregaOrigemDepois,
                // dataEntrega, faturado, lancamento, valorTotal, desconto e valor_desconto permanecem 100% intocados!
            ];
            $this->db->where('idOs', $idOs)->update('os', $updateOs);

            // Registra indicação histórica em os_entrega_historico de forma idempotente (sem inventar data!).
            if ($statusOriginal === 'Entregue') {
                $jaTemHistEntrega = $this->db
                    ->where('os_id', $idOs)
                    ->where('evento', 'legado_reconciliado')
                    ->count_all_results('os_entrega_historico') > 0;
                if (! $jaTemHistEntrega) {
                    $this->db->insert('os_entrega_historico', [
                        'os_id' => $idOs,
                        'evento' => 'legado_reconciliado',
                        'data_entrega' => $dataEntregaValida,
                        'data_hora' => $agora,
                        'usuarios_id' => null,
                        'status_operacional' => $novoStatus,
                        'origem' => $entregaOrigemDepois ?: 'legado_sem_data',
                        'observacao' => $dataEntregaValida !== null
                            ? 'Entrega histórica legada com data existente preservada na reconciliação.'
                            : 'Indicação histórica de entrega (status legado Entregue) sem data efetiva comprovada; dataEntrega mantida nula.',
                        'criado_em' => $agora,
                    ]);
                }
            }

            $this->db->insert('os_reconciliacao_status_log', [
                'migration_versao' => self::VERSAO,
                'os_id' => $idOs,
                'status_anterior' => $statusOriginal,
                'status_posterior' => $novoStatus,
                'status_legado_original' => $statusOriginal,
                'resultado' => $resultado,
                'evidencia' => mb_substr((string) ($evidencia ?: ($ambiguidade ?: 'Sem histórico de transição operacional anterior')), 0, 255, 'UTF-8'),
                'entrega_legado_antes' => $entregaLegadoAntes,
                'entrega_legado_depois' => $entregaLegadoDepois,
                'entrega_origem_antes' => $entregaOrigemAntes,
                'entrega_origem_depois' => $entregaOrigemDepois,
                'data_entrega_preservada' => $dataEntregaValida,
                'faturado_preservado' => (int) ($osRow->faturado ?? 0),
                'lancamento_preservado' => $lancamentoId,
                'revisao_status_pendente' => $revisaoPendente,
                'reversao_json' => json_encode($reversao, JSON_UNESCAPED_UNICODE),
                'criado_em' => $agora,
            ]);
        }
    }

    /**
     * @param list<object> $historico
     * @param list<object> $finalizacoes
     * @return array{0: ?string, 1: ?string, 2: ?string} [status_operacional, evidencia, ambiguidade]
     */
    private function identificarEvidenciaOperacional(array $historico, array $finalizacoes): array
    {
        $candidato = null;
        $evidencia = null;

        foreach ($historico as $h) {
            $ant = isset($h->status_anterior) ? trim((string) $h->status_anterior) : null;
            $novo = isset($h->status_novo) ? trim((string) $h->status_novo) : null;
            $ant = $ant === '' ? null : $ant;
            $novo = $novo === '' ? null : $novo;
            $hid = (int) ($h->idHistorico ?? 0);
            $dh = (string) ($h->data_hora ?? '');

            if ($ant !== null && in_array($ant, self::STATUS_OPERACIONAIS, true)
                && $novo !== null && in_array($novo, self::STATUS_LEGADOS, true)) {
                $candidato = $ant;
                $evidencia = "os_historico #{$hid}: {$ant} -> {$novo}" . ($dh !== '' ? " ({$dh})" : '');
            } elseif ($novo !== null && in_array($novo, self::STATUS_OPERACIONAIS, true)) {
                $candidato = $novo;
                $evidencia = "os_historico #{$hid}: " . ($ant ?? 'inicio') . " -> {$novo}" . ($dh !== '' ? " ({$dh})" : '');
            }
        }

        $ambiguidade = null;
        if ($finalizacoes !== []) {
            $f0 = $finalizacoes[0];
            $fid = (int) ($f0->id ?? 0);
            $fdata = (string) ($f0->finalizado_em ?? '');
            if ($candidato === null) {
                $candidato = 'Finalizado';
                $evidencia = "os_finalizacoes #{$fid}: finalizado_em={$fdata}";
            } elseif ($candidato !== 'Finalizado') {
                $ambiguidade = "os_historico indica '{$candidato}' mas os_finalizacoes #{$fid} registra conclusão técnica ({$fdata})";
            }
        }

        return [$candidato, $evidencia, $ambiguidade];
    }

    private function atualizarConfigOsStatusList(): void
    {
        if (! $this->db->table_exists('configuracoes')) {
            return;
        }
        $cfg = $this->db->where('config', 'os_status_list')->get('configuracoes')->row();
        if (! $cfg) {
            return;
        }
        $anterior = (string) ($cfg->valor ?? '');
        $lista = json_decode($anterior, true);
        if (! is_array($lista)) {
            return;
        }
        $filtrada = array_values(array_filter(
            $lista,
            static fn ($s) => is_string($s) && in_array($s, self::STATUS_OPERACIONAIS, true)
        ));
        if ($filtrada === $lista || $filtrada === []) {
            return;
        }

        $posterior = json_encode($filtrada, JSON_UNESCAPED_UNICODE);
        $this->db->where('config', 'os_status_list')->update('configuracoes', ['valor' => $posterior]);

        $existeLog = $this->db
            ->where('migration_versao', self::VERSAO)
            ->where('chave', 'os_status_list')
            ->count_all_results('os_reconciliacao_config_log') > 0;
        if (! $existeLog) {
            $this->db->insert('os_reconciliacao_config_log', [
                'migration_versao' => self::VERSAO,
                'chave' => 'os_status_list',
                'valor_anterior' => $anterior,
                'valor_posterior' => $posterior,
                'criado_em' => date('Y-m-d H:i:s'),
            ]);
        }
    }
}
