<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Refinamento operacional definitivo (2026-12-24) — Unidade A.
 *
 * Remove "Negociação" e "Aprovado" da configuração `os_status_list`, que define
 * quais status a listagem de OS exibe sem filtro. Esses dois valores deixaram
 * de ser status operacionais da OS e passarão a pertencer a um futuro módulo de
 * orçamento, negociação comercial e aprovação digital pelo cliente.
 *
 * O QUE ESTA MIGRATION FAZ:
 *  - lê `configuracoes.os_status_list`;
 *  - remove APENAS "Negociação" e "Aprovado", preservando integralmente as demais
 *    escolhas já feitas pelo administrador;
 *  - grava o valor anterior em `os_reconciliacao_config_log` para rollback exato;
 *  - é idempotente (segunda execução não altera nada);
 *  - nunca deixa a lista vazia: se a filtragem zeraria a lista, grava os 7
 *    status operacionais definitivos.
 *
 * O QUE ESTA MIGRATION NÃO FAZ:
 *  - NÃO altera nenhuma linha da tabela `os` (nenhuma OS usa esses dois status,
 *    confirmado por consulta read-only antes da aplicação);
 *  - NÃO altera `vendas.status` nem a lista de status do módulo de Vendas, que é
 *    outra entidade e permanece intacta;
 *  - NÃO altera históricos, textos livres, compromissos, financeiro, estoque,
 *    garantias ou entregas;
 *  - NÃO remove ocorrências históricas legítimas dessas palavras em `os_historico`,
 *    `observacoes`, `laudoTecnico` ou qualquer outro registro documental.
 */
class Migration_remove_negociacao_aprovado_from_os_status_list extends CI_Migration
{
    public const VERSAO = '20261224020000';

    /** Status operacionais definitivos da OS. */
    private const STATUS_DEFINITIVOS = ['Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças', 'Finalizado', 'Cancelado', 'Sem Conserto'];

    /** Status operacionais removidos da lista definitiva. */
    private const STATUS_REMOVIDOS = ['Negociação', 'Aprovado'];

    public function up()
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
            static fn ($s) => is_string($s) && ! in_array($s, self::STATUS_REMOVIDOS, true)
        ));

        if ($filtrada === $lista) {
            // Já normalizada: idempotência, nada a fazer.
            return;
        }
        if ($filtrada === []) {
            // A escolha do usuário só continha os dois status removidos; nesse
            // caso a lista passa a ser a dos 7 status operacionais definitivos,
            // para não deixar a listagem de OS sem nenhum status visível.
            $filtrada = self::STATUS_DEFINITIVOS;
        }

        $posterior = json_encode($filtrada, JSON_UNESCAPED_UNICODE);
        $this->registrarTrilha($anterior, $posterior);
        $this->db->where('config', 'os_status_list')->update('configuracoes', ['valor' => $posterior]);
    }

    public function down()
    {
        if (! $this->db->table_exists('configuracoes')) {
            return;
        }
        if (! $this->db->table_exists('os_reconciliacao_config_log')) {
            return;
        }
        $log = $this->db
            ->where('migration_versao', self::VERSAO)
            ->where('chave', 'os_status_list')
            ->get('os_reconciliacao_config_log')
            ->row();
        if (! $log) {
            return;
        }
        $this->db->where('config', 'os_status_list')->update('configuracoes', ['valor' => $log->valor_anterior]);
        $this->db->where('migration_versao', self::VERSAO)
            ->where('chave', 'os_status_list')
            ->delete('os_reconciliacao_config_log');
    }

    private function registrarTrilha(string $anterior, string $posterior): void
    {
        if (! $this->db->table_exists('os_reconciliacao_config_log')) {
            return;
        }
        $existe = $this->db
            ->where('migration_versao', self::VERSAO)
            ->where('chave', 'os_status_list')
            ->count_all_results('os_reconciliacao_config_log') > 0;
        if ($existe) {
            return;
        }
        $this->db->insert('os_reconciliacao_config_log', [
            'migration_versao' => self::VERSAO,
            'chave' => 'os_status_list',
            'valor_anterior' => $anterior,
            'valor_posterior' => $posterior,
            'criado_em' => date('Y-m-d H:i:s'),
        ]);
    }
}
