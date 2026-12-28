<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Data e hora de finalização TÉCNICA da OS — fato próprio e persistente.
 *
 * ADITIVA e posterior à 20261221120000. Não reescreve nenhuma migration aplicada
 * e não preenche nada em massa: nenhuma OS legada recebe data inventada.
 *
 * Por que tabela de eventos e não uma coluna em `os`:
 * - `os` já tem três datas e nenhuma delas significa isto: `dataInicial` é a
 *   abertura, `dataFinal` é a PREVISÃO comercial legada e `dataEntrega` é a
 *   retirada física. Fundir finalização técnica em qualquer uma delas apagaria o
 *   fato que o proprietário exige consultável ("prometido dia 11, finalizado dia
 *   10 às 15:30, retirado dia 15 às 11:00").
 * - em reabertura legítima o requisito manda PRESERVAR o evento anterior e permitir
 *   um novo ciclo. Coluna única obrigaria sobrescrever ou apagar histórico.
 *
 * Invariante sustentada pelo banco: no máximo UMA finalização ABERTA por OS. A
 * coluna gerada `os_id_aberta` (VIRTUAL + UNIQUE, mesma técnica certificada em
 * `os_compromissos`, porque o MySQL 8.4 recusa STORED+UNIQUE+FK na mesma tabela)
 * faz do segundo INSERT simultâneo uma chave duplicada — é isso que torna o
 * salvamento idempotente mesmo com duas conexões disputando, sem depender de
 * checagem "leio-e-gravo" fora da transação.
 *
 * Reabertura não apaga nada: `encerrado_em` fecha o ciclo e a linha continua no
 * histórico, com as métricas já consolidadas intactas.
 */
class Migration_add_os_finalizacoes extends CI_Migration
{
    public function up()
    {
        if (! $this->db->table_exists('os')) {
            throw new RuntimeException('Tabela os ausente');
        }

        if (! $this->db->table_exists('os_finalizacoes')) {
            $this->db->query('CREATE TABLE os_finalizacoes (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                os_id INT NOT NULL,
                compromisso_id INT UNSIGNED NULL,
                finalizado_em DATETIME NOT NULL,
                origem VARCHAR(24) NOT NULL DEFAULT \'status\',
                status_anterior VARCHAR(32) NULL,
                motivo VARCHAR(255) NULL,
                usuarios_id INT NULL,
                verificado TINYINT(1) NOT NULL DEFAULT 0,
                encerrado_em DATETIME NULL,
                criado_em DATETIME NOT NULL,
                os_id_aberta INT GENERATED ALWAYS AS (IF(encerrado_em IS NULL, os_id, NULL)) VIRTUAL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_os_finalizacao_aberta (os_id_aberta),
                KEY ix_os_finalizacao_os (os_id, id),
                KEY ix_os_finalizacao_data (finalizado_em),
                CONSTRAINT fk_os_finalizacoes_os FOREIGN KEY (os_id) REFERENCES os (idOs) ON DELETE CASCADE,
                CONSTRAINT fk_os_finalizacoes_comp FOREIGN KEY (compromisso_id) REFERENCES os_compromissos (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    }

    public function down()
    {
        // Ensaio apenas em clone descartável: remove só esta tabela. Nenhuma linha
        // de `os`, `os_compromissos` ou `os_compromisso_historico` é tocada.
        if ($this->db->table_exists('os_finalizacoes')) {
            $this->dbforge->drop_table('os_finalizacoes');
        }
    }
}
