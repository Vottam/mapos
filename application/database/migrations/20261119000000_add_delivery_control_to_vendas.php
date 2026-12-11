<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Controle de entrega (independente do faturamento) para vendas, conforme
 * MAPOS_531_FINAL_STAGING_REPAIRS_BEFORE_LIVE_RELEASE.
 *
 * - Adiciona statusOperacionalEntrega (PENDENTE / ENTREGUE) e dataEntrega
 *   (data efetiva de entrega) na tabela vendas.
 * - Não backfilla vendas históricas: sem data de entrega não há início de
 *   contagem de garantia; statusOperacionalEntrega começa em Pendente.
 * - Idempotente (field_exists guard).
 * - Sem tocar faturamento, lançamentos, pagamentos, snapshots ou datas
 *   comerciais anteriores.
 */
class Migration_add_delivery_control_to_vendas extends CI_Migration
{
    public function up()
    {
        if (! $this->db->table_exists('vendas')) {
            throw new RuntimeException('Tabela esperada ausente na migration de entrega: vendas');
        }

        if (! $this->db->field_exists('dataEntrega', 'vendas')) {
            $this->dbforge->add_column('vendas', [
                'dataEntrega' => [
                    'type' => 'DATE',
                    'null' => true,
                    'default' => null,
                    'after' => 'garantia_modelo',
                ],
            ]);
        }

        if (! $this->db->field_exists('statusOperacionalEntrega', 'vendas')) {
            $this->dbforge->add_column('vendas', [
                'statusOperacionalEntrega' => [
                    'type' => 'VARCHAR',
                    'constraint' => 16,
                    'null' => false,
                    'default' => 'Pendente',
                    'after' => 'garantia_modelo',
                ],
            ]);
        }
    }

    public function down()
    {
        foreach (['statusOperacionalEntrega', 'dataEntrega'] as $coluna) {
            if ($this->db->table_exists('vendas') && $this->db->field_exists($coluna, 'vendas')) {
                $this->dbforge->drop_column('vendas', $coluna);
            }
        }
    }
}
