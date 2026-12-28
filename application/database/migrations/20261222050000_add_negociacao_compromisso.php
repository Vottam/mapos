<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * HOM-16 §4 — trilha estruturada da negociação de compromisso.
 *
 * ADITIVA e idempotente. Não reescreve migration aplicada, não reescreve dado
 * histórico e não fabrica evento: as colunas novas nascem NULAS e nenhuma linha
 * existente é tocada.
 *
 * Por que colunas e não texto livre em `motivo`: o requisito manda registrar, para
 * cada alteração de promessa, o tipo de alteração, o motivo (categoria), a
 * justificativa (descrição), o canal de comunicação, a situação da negociação e a
 * responsabilidade — e ainda preparar a estrutura para aprovação digital futura do
 * cliente. Guardar isso dentro de uma frase em `motivo` deixaria a renegociação
 * tardia, a tentativa sem confirmação e a nova etapa indistinguíveis no banco, que
 * é justamente o que o Radar precisa separar. `motivo` continua com a categoria
 * canônica; a descrição vai em `justificativa`.
 *
 * `aprovacao_cliente_em` nasce sempre NULL: nesta versão a confirmação é
 * declaração responsável do operador, não prova digital do cliente. A coluna existe
 * para a integração futura não exigir nova migration nem reinterpretação do
 * histórico, e nada neste código a escreve.
 *
 * down() remove as colunas — a trilha antiga (evento, estados, datas, acordo,
 * motivo, autor) permanece intacta em qualquer direção.
 */
class Migration_add_negociacao_compromisso extends CI_Migration
{
    private const TABELA = 'os_compromisso_historico';

    /** @return array<string,string> coluna => definição */
    private function colunas(): array
    {
        return [
            'tipo_alteracao' => "VARCHAR(24) NULL",
            'canal' => "VARCHAR(16) NULL",
            'situacao_negociacao' => "VARCHAR(24) NULL",
            'justificativa' => "TEXT NULL",
            'aprovacao_cliente_em' => "DATETIME NULL",
            // §6 (preparação da futura visão do cliente): cada evento nasce interno.
            // Nada é publicado automaticamente; a coluna existe para a decisão
            // futura ser explícita por evento, e 0 é o default de toda linha nova.
            'visivel_cliente' => "TINYINT(1) NOT NULL DEFAULT 0",
        ];
    }

    public function up()
    {
        if (! $this->db->table_exists(self::TABELA)) {
            throw new RuntimeException('Tabela ' . self::TABELA . ' ausente; aplique 20261220120000 antes.');
        }

        foreach ($this->colunas() as $coluna => $definicao) {
            if (! $this->colunaExiste($coluna)) {
                $this->db->query('ALTER TABLE ' . self::TABELA . ' ADD COLUMN ' . $coluna . ' ' . $definicao);
            }
        }
    }

    public function down()
    {
        if (! $this->db->table_exists(self::TABELA)) {
            return;
        }
        foreach (array_keys($this->colunas()) as $coluna) {
            if ($this->colunaExiste($coluna)) {
                $this->db->query('ALTER TABLE ' . self::TABELA . ' DROP COLUMN ' . $coluna);
            }
        }
    }

    private function colunaExiste(string $coluna): bool
    {
        $linha = $this->db->query(
            'SELECT COUNT(*) AS n FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [self::TABELA, $coluna]
        )->row();

        return $linha !== null && (int) $linha->n > 0;
    }
}
