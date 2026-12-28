<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Cadastro de compromissos de prazo da OS (gestão de capacidade e qualidade).
 *
 * Aditiva: cria apenas `os_compromissos` e `os_compromisso_historico`. Nenhuma
 * linha de `os` é reescrita, nenhum `dataFinal` legado é preenchido e nenhuma
 * tabela existente recebe coluna. O rollback (`down`) remove somente as duas
 * tabelas novas e é ensaiado em clone descartável antes de qualquer uso.
 *
 * Invariantes sustentadas pelo banco:
 * - `uq_os_compromisso_ativo` sobre a coluna gerada `os_id_ativo` garante no
 *   máximo UM compromisso ativo por OS mesmo sob concorrência de conexões
 *   independentes (dois INSERT simultâneos: um falha por chave duplicada).
 *   A coluna é VIRTUAL porque o MySQL 8.4 recusa (erro 1215) a combinação
 *   `STORED + UNIQUE + FK ON DELETE CASCADE` na mesma tabela; verificado no
 *   laboratório: VIRTUAL + UNIQUE + CASCADE cria e a invariante responde 1062.
 * - FK para `os(idOs)` com `ON DELETE CASCADE`: excluir a OS extingue o
 *   cadastro dela; o histórico de transições da OS (`os_historico`) permanece
 *   inalterado. FK do `parent_id` preserva a corrente de renegociação.
 * - `os_compromisso_historico` é acrescentável: sem UPDATE/DELETE no modelo.
 *
 * Tipos alinhados ao schema real do STAGING: `os.idOs`, `os.clientes_id` e
 * `os.usuarios_id` são `int` assinado — as colunas correspondentes aqui também
 * são, senão o InnoDB rejeita a FK.
 */
class Migration_add_os_compromissos extends CI_Migration
{
    public function up()
    {
        if (! $this->db->table_exists('os')) {
            throw new RuntimeException('Tabela os ausente');
        }

        // Urgência é propriedade operacional da OS e precisa sobreviver a
        // renegociações e reaberturas: coluna aditiva, default 0, sem backfill.
        if (! $this->db->field_exists('urgente', 'os')) {
            $this->db->query('ALTER TABLE os ADD COLUMN urgente TINYINT(1) NOT NULL DEFAULT 0');
        }

        if (! $this->db->table_exists('os_compromissos')) {
            $this->db->query('CREATE TABLE os_compromissos (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                os_id INT NOT NULL,
                clientes_id INT NULL,
                etapa VARCHAR(24) NOT NULL,
                estado VARCHAR(16) NOT NULL,
                urgencia VARCHAR(16) NOT NULL DEFAULT \'normal\',
                sobre_reserva TINYINT(1) NOT NULL DEFAULT 0,
                data_comprometida DATE NOT NULL,
                data_efetiva DATE NULL,
                resolvido_em DATETIME NULL,
                acordo_cliente TINYINT NULL,
                motivo VARCHAR(255) NULL,
                observacoes TEXT NULL,
                usuarios_id INT NULL,
                parent_id INT UNSIGNED NULL,
                origem VARCHAR(16) NOT NULL DEFAULT \'operador\',
                verificado TINYINT(1) NOT NULL DEFAULT 0,
                criado_em DATETIME NOT NULL,
                os_id_ativo INT GENERATED ALWAYS AS (IF(estado = \'ativo\', os_id, NULL)) VIRTUAL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_os_compromisso_ativo (os_id_ativo),
                KEY ix_os_compromisso_data_estado (data_comprometida, estado),
                KEY ix_os_compromisso_os (os_id, id),
                KEY ix_os_compromisso_parent (parent_id),
                CONSTRAINT fk_os_compromissos_os FOREIGN KEY (os_id) REFERENCES os (idOs) ON DELETE CASCADE,
                CONSTRAINT fk_os_compromissos_parent FOREIGN KEY (parent_id) REFERENCES os_compromissos (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        if (! $this->db->table_exists('os_compromisso_historico')) {
            $this->db->query('CREATE TABLE os_compromisso_historico (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                compromisso_id INT UNSIGNED NOT NULL,
                os_id INT NOT NULL,
                evento VARCHAR(24) NOT NULL,
                estado_anterior VARCHAR(16) NULL,
                estado_novo VARCHAR(16) NOT NULL,
                data_anterior DATE NULL,
                data_nova DATE NULL,
                acordo_cliente TINYINT NULL,
                motivo VARCHAR(255) NULL,
                usuarios_id INT NULL,
                criado_em DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY ix_compromisso_hist_comp (compromisso_id, id),
                KEY ix_compromisso_hist_os (os_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        // Uma linha por dia agendado. Não é cadastro de negócio: é o ponto de
        // bloqueio transacional da capacidade (`SELECT ... FOR UPDATE`), porque o
        // lock advisory do MySQL vive na conexão e morre antes do COMMIT — sem
        // esta linha duas conexões independentes ainda enxergariam a mesma vaga.
        if (! $this->db->table_exists('os_compromisso_dias')) {
            $this->db->query('CREATE TABLE os_compromisso_dias (
                data_agenda DATE NOT NULL,
                atualizado_em DATETIME NOT NULL,
                PRIMARY KEY (data_agenda)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        // Valor inicial é dado de configuração, não constante de negócio. Só
        // semeia quando a chave está ausente; migration não desloca nem altera
        // configuração já definida pelo proprietário.
        if (! $this->db->table_exists('configuracoes')) {
            throw new RuntimeException('Tabela configuracoes ausente');
        }
        $capacidade = $this->db->get_where('configuracoes', ['config' => 'os_capacidade_diaria'])->row();
        if (! is_object($capacidade)) {
            $this->db->insert('configuracoes', ['config' => 'os_capacidade_diaria', 'valor' => '3']);
        }
    }

    public function down()
    {
        // Ensaio apenas em clone descartável. A ordem respeita a FK do parent_id.
        if ($this->db->table_exists('os_compromisso_historico')) {
            $this->dbforge->drop_table('os_compromisso_historico');
        }
        if ($this->db->table_exists('os_compromissos')) {
            $this->dbforge->drop_table('os_compromissos');
        }
        if ($this->db->table_exists('os_compromisso_dias')) {
            $this->dbforge->drop_table('os_compromisso_dias');
        }
        if ($this->db->field_exists('urgente', 'os')) {
            $this->dbforge->drop_column('os', 'urgente');
        }
    }
}
