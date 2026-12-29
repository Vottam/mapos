<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Registro terminal auditavel da tentativa unica de entrega.
 *
 * classification separa as quatro classes que o estado comercial nao distingue:
 *   accepted                      (D) transporte confirmou aceitacao
 *   server_rejected               (C) servidor respondeu 4xx/5xx explicitamente
 *   pre_acceptance_failure        (A) falha comprovadamente antes da aceitacao
 *   post_acceptance_indeterminate (B) aceitacao nao pode ser descartada
 *   invalid_message                   recusada localmente, sem transporte
 *
 * smtp_code guarda o codigo de resposta observado (quando houver). Ambas sao
 * anulaveis e nao alteram nem reescrevem linhas historicas do ledger.
 */
class Migration_add_email_delivery_classification extends CI_Migration
{
    public function up()
    {
        if (! $this->db->table_exists('email_status_notice_ledger')) {
            throw new RuntimeException('Tabela email_status_notice_ledger ausente');
        }
        $fields = [
            'classification' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true, 'default' => null],
            'smtp_code' => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => true, 'default' => null],
        ];
        foreach ($fields as $name => $field) {
            if (! $this->db->field_exists($name, 'email_status_notice_ledger')) {
                $this->dbforge->add_column('email_status_notice_ledger', [$name => $field]);
            }
        }
    }

    public function down()
    {
        // Rollback somente em clone descartavel; nenhuma linha do ledger e apagada.
        foreach (['smtp_code', 'classification'] as $field) {
            if ($this->db->field_exists($field, 'email_status_notice_ledger')) {
                $this->dbforge->drop_column('email_status_notice_ledger', $field);
            }
        }
    }
}
