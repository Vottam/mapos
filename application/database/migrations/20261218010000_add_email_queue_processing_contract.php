<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** Add queue audit/identity fields without rewriting historical queue rows. */
class Migration_add_email_queue_processing_contract extends CI_Migration
{
    public function up()
    {
        if (! $this->db->table_exists('email_queue')) throw new RuntimeException('Tabela email_queue ausente');
        $fields = [
            'created_at' => ['type' => 'DATETIME', 'null' => true, 'default' => null],
            'message_id' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'default' => null],
            'attempts' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'null' => true, 'default' => null],
            'os_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true, 'default' => null],
            'event' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'default' => null],
            'idempotency_key' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true, 'default' => null],
            'source' => ['type' => 'VARCHAR', 'constraint' => 24, 'null' => false, 'default' => 'transactional'],
            'delivery_state' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => false, 'default' => 'legacy'],
            'generation_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true, 'default' => null],
            'retry_at' => ['type' => 'DATETIME', 'null' => true, 'default' => null],
        ];
        foreach ($fields as $name => $field) {
            if (! $this->db->field_exists($name, 'email_queue')) $this->dbforge->add_column('email_queue', [$name => $field]);
        }
        $exists = $this->db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='email_queue' AND index_name='uq_email_queue_idempotency' LIMIT 1")->num_rows() > 0;
        if (! $exists) $this->db->query('CREATE UNIQUE INDEX uq_email_queue_idempotency ON email_queue (idempotency_key)');

        if (! $this->db->table_exists('email_queue_attempts')) {
            $this->db->query("CREATE TABLE email_queue_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                queue_id INT NOT NULL,
                attempt_no INT UNSIGNED NOT NULL,
                started_at DATETIME NOT NULL,
                finished_at DATETIME NULL,
                outcome VARCHAR(32) NOT NULL,
                smtp_accepted TINYINT(1) NULL,
                response_class VARCHAR(24) NULL,
                detail_hash CHAR(64) NULL,
                PRIMARY KEY (id), UNIQUE KEY uq_email_attempt (queue_id,attempt_no), KEY ix_email_attempt_queue (queue_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (! $this->db->table_exists('email_queue_generations')) {
            $this->db->query("CREATE TABLE email_queue_generations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                activated_at DATETIME NOT NULL,
                activation_epoch BIGINT UNSIGNED NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                created_by VARCHAR(64) NOT NULL,
                PRIMARY KEY (id), KEY ix_email_generation_enabled (enabled,id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (! $this->db->table_exists('email_status_notice_ledger')) {
            $this->db->query("CREATE TABLE email_status_notice_ledger (
                idempotency_key CHAR(64) NOT NULL,
                message_id CHAR(255) NOT NULL,
                os_id INT UNSIGNED NOT NULL,
                status VARCHAR(100) NOT NULL,
                recipient_hash CHAR(64) NOT NULL,
                origin VARCHAR(16) NOT NULL,
                state VARCHAR(24) NOT NULL,
                created_at DATETIME NOT NULL,
                finished_at DATETIME NULL,
                PRIMARY KEY (idempotency_key), KEY ix_email_status_notice_os (os_id,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }

    public function down()
    {
        // Rollback only in a disposable clone. No historical queue rows are deleted.
        foreach (['email_status_notice_ledger', 'email_queue_generations', 'email_queue_attempts'] as $table) {
            if ($this->db->table_exists($table)) $this->dbforge->drop_table($table);
        }
        foreach (['retry_at','generation_id','delivery_state','source','idempotency_key','event','os_id','attempts','message_id','created_at'] as $field) {
            if ($this->db->field_exists($field, 'email_queue')) $this->dbforge->drop_column('email_queue', $field);
        }
    }
}
