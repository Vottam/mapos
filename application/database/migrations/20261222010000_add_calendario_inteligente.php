<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Calendário operacional inteligente: separa a CLASSIFICAÇÃO OFICIAL de um dia
 * (feriado nacional/estadual/municipal, ponto facultativo, data especial) da
 * DECISÃO OPERACIONAL da empresa (aberto/fechado, capacidade do dia).
 *
 * ADITIVA e posterior a 20261221140000, que permanece intacta. Nenhuma linha de
 * `os_calendario_dias` existente é reescrita: a grade nasce com `funcionamento`
 * nulo (= herda a regra conservadora do tipo), então o comportamento já
 * certificado de H01–H20 não muda por causa desta migration.
 *
 * Colunas novas em `os_calendario_dias`:
 *   funcionamento  'aberto' | 'fechado' | NULL. É a palavra do proprietário.
 *                  Feriado nacional com funcionamento='aberto' continua
 *                  feriado nacional em `tipo`: abrir a oficina não apaga a lei.
 *   capacidade     teto daquele dia, quando diferente do padrão configurado.
 *                  NULL = usa `os_capacidade_diaria`. Nunca altera o global.
 *   revisado_em / revisado_por  data e autor da última decisão administrativa.
 *                  Servem para apontar dias ainda não revisados sem exigir que
 *                  o proprietário confirme de novo o que já decidiu.
 *   provedor / fonte_url / importado_em  procedência da classificação oficial
 *                  ('motor_local', 'brasilapi', 'nager', 'admin').
 *
 * Tabelas novas:
 *   os_calendario_fontes  origem bruta por (data, provedor). Permite
 *                  consolidar um dia vindo de duas fontes sem perder a
 *                  procedência e sem duplicar a data no calendário operacional
 *                  (a PK de `os_calendario_dias` continua sendo a data).
 *   os_calendario_importacoes  histórico de importações: o que foi consultado,
 *                  quanto entrou, quanto foi pulado por decisão administrativa,
 *                  e por que uma importação falhou. É a resposta para "consultar
 *                  última importação" e para auditar cobertura.
 *
 * `os_calendario_cobertura` ganha `provedor` e `importado_em` para dizer de onde
 * veio a validação do ano — ausência de linha continua significando "sem
 * cobertura", jamais "não há feriados".
 *
 * Configuração semeada SOMENTE quando a chave está ausente: provedor principal,
 * alternativa, importação automática e código IBGE do município (4314902 = Porto
 * Alegre, conferido na lista oficial do IBGE servida pela BrasilAPI).
 */
class Migration_add_calendario_inteligente extends CI_Migration
{
    /** Colunas novas de `os_calendario_dias` => DDL. */
    private const DIAS = [
        'funcionamento' => "ADD COLUMN funcionamento VARCHAR(8) NULL AFTER tipo",
        'capacidade' => "ADD COLUMN capacidade SMALLINT UNSIGNED NULL AFTER funcionamento",
        'provedor' => "ADD COLUMN provedor VARCHAR(32) NULL AFTER origem",
        'fonte_url' => "ADD COLUMN fonte_url VARCHAR(255) NULL AFTER provedor",
        'importado_em' => "ADD COLUMN importado_em DATETIME NULL AFTER fonte_url",
        'revisado_em' => "ADD COLUMN revisado_em DATETIME NULL AFTER importado_em",
        'revisado_por' => "ADD COLUMN revisado_por INT NULL AFTER revisado_em",
    ];

    /** Colunas novas de `os_calendario_cobertura` => DDL. */
    private const COBERTURA = [
        'provedor' => "ADD COLUMN provedor VARCHAR(32) NULL AFTER origem",
        'importado_em' => "ADD COLUMN importado_em DATETIME NULL AFTER atualizado_em",
    ];

    public function up()
    {
        if (! $this->db->table_exists('os_calendario_dias')) {
            throw new RuntimeException('Calendário operacional ausente: aplique a migration 20261221120000 antes.');
        }

        foreach (self::DIAS as $coluna => $ddl) {
            if (! $this->temColuna('os_calendario_dias', $coluna)) {
                $this->db->query('ALTER TABLE os_calendario_dias ' . $ddl);
            }
        }
        // DEFEITO REAL herdado da 20261221120000: `tipo VARCHAR(24)` truncava
        // silenciosamente 'fechamento_extraordinario' (25) para
        // 'fechamento_extraordinari' em sql_mode não-estrito — a descoberta de um
        // dia fechado não bate com o tipo lido, e a precedência perde o sentido.
        // Alargamento aditivo: nenhuma linha é reescrita, as truncadas são
        // regularizadas abaixo.
        $this->db->query('ALTER TABLE os_calendario_dias MODIFY COLUMN tipo VARCHAR(32) NOT NULL');
        $this->db->query("UPDATE os_calendario_dias SET tipo = 'fechamento_extraordinario' WHERE tipo = 'fechamento_extraordinari'");
        if (! $this->temIndice('os_calendario_dias', 'ix_calendario_funcionamento')) {
            $this->db->query('ALTER TABLE os_calendario_dias ADD KEY ix_calendario_funcionamento (ano, funcionamento, data)');
        }

        if (! $this->db->table_exists('os_calendario_cobertura')) {
            throw new RuntimeException('Tabela de cobertura do calendário ausente.');
        }
        foreach (self::COBERTURA as $coluna => $ddl) {
            if (! $this->temColuna('os_calendario_cobertura', $coluna)) {
                $this->db->query('ALTER TABLE os_calendario_cobertura ' . $ddl);
            }
        }

        // A lista de tabelas é memoizada pelo CI3 no primeiro table_exists() da
        // request: sem descartar o cache, o CREATE TABLE abaixo ficaria invisível
        // para as guardas seguintes e a migration criaria as tabelas duas vezes
        // (ou não semearia nada). Foi o defeito real da 20261221120000.
        unset($this->db->data_cache['table_names']);

        if (! $this->db->table_exists('os_calendario_fontes')) {
            $this->db->query('CREATE TABLE os_calendario_fontes (
                data DATE NOT NULL,
                provedor VARCHAR(32) NOT NULL,
                nome VARCHAR(120) NOT NULL,
                abrangencia VARCHAR(16) NOT NULL,
                natureza VARCHAR(24) NOT NULL,
                tipo_original VARCHAR(32) NULL,
                fonte_url VARCHAR(255) NULL,
                ano SMALLINT UNSIGNED NOT NULL,
                importado_em DATETIME NOT NULL,
                PRIMARY KEY (data, provedor),
                KEY ix_calendario_fontes_ano (ano, provedor, data)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        if (! $this->db->table_exists('os_calendario_importacoes')) {
            $this->db->query('CREATE TABLE os_calendario_importacoes (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                ano SMALLINT UNSIGNED NOT NULL,
                provedor VARCHAR(32) NOT NULL,
                provedores TEXT NULL,
                situacao VARCHAR(16) NOT NULL,
                encontrados INT NOT NULL DEFAULT 0,
                inseridos INT NOT NULL DEFAULT 0,
                atualizados INT NOT NULL DEFAULT 0,
                preservados INT NOT NULL DEFAULT 0,
                descartados INT NOT NULL DEFAULT 0,
                cobertos TEXT NULL,
                mensagem VARCHAR(255) NULL,
                usuarios_id INT NULL,
                criado_em DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY ix_calendario_import_ano (ano, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        // Invalida de novo, para o seed de configuração logo abaixo enxergar as
        // tabelas criadas nesta mesma request.
        unset($this->db->data_cache['table_names']);

        if (! $this->db->table_exists('configuracoes')) {
            throw new RuntimeException('Tabela configuracoes ausente');
        }
        $semeia = [
            'os_calendario_provedor' => 'brasilapi',
            'os_calendario_provedor_alternativo' => 'nager',
            'os_calendario_importacao_automatica' => '1',
            'os_calendario_ibge_municipio' => '4314902',
            'os_calendario_fuso' => 'America/Sao_Paulo',
        ];
        foreach ($semeia as $chave => $valor) {
            if (! is_object($this->db->get_where('configuracoes', ['config' => $chave])->row())) {
                $this->db->insert('configuracoes', ['config' => $chave, 'valor' => $valor]);
            }
        }
    }

    public function down()
    {
        // Ensaio apenas em clone descartável: remove só o que esta migration criou.
        foreach (['os_calendario_importacoes', 'os_calendario_fontes'] as $tabela) {
            if ($this->db->table_exists($tabela)) {
                $this->dbforge->drop_table($tabela);
            }
        }
        foreach (array_reverse(array_keys(self::DIAS), true) as $coluna) {
            if ($this->temColuna('os_calendario_dias', $coluna)) {
                $this->db->query('ALTER TABLE os_calendario_dias DROP COLUMN ' . $coluna);
            }
        }
        foreach (array_reverse(array_keys(self::COBERTURA), true) as $coluna) {
            if ($this->temColuna('os_calendario_cobertura', $coluna)) {
                $this->db->query('ALTER TABLE os_calendario_cobertura DROP COLUMN ' . $coluna);
            }
        }
        if ($this->db->table_exists('configuracoes')) {
            $this->db->where_in('config', ['os_calendario_provedor', 'os_calendario_provedor_alternativo',
                'os_calendario_importacao_automatica', 'os_calendario_ibge_municipio', 'os_calendario_fuso'])->delete('configuracoes');
        }
    }

    private function temColuna(string $tabela, string $coluna): bool
    {
        return is_object($this->db->query('SHOW COLUMNS FROM ' . $tabela . " LIKE '" . $coluna . "'")->row());
    }

    private function temIndice(string $tabela, string $indice): bool
    {
        return is_object($this->db->query('SHOW INDEX FROM ' . $tabela . " WHERE Key_name = '" . $indice . "'")->row());
    }
}
