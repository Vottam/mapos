<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Regulariza a cobertura do calendário operacional (adição à 20261221120000).
 *
 * Por que esta migration existe em vez de editar a anterior:
 * A migration 20261221120000 cria `os_calendario_cobertura` com
 * `CREATE TABLE`, e logo depois protege o seed com
 * `$this->db->table_exists('os_calendario_cobertura')`. O CodeIgniter 3
 * memoiza a lista de tabelas na primeira chamada de `table_exists()` e só a
 * invalida explicitamente; como a guarda de `os` já tinha corrido antes do
 * CREATE TABLE, a tabela recém-criada era invisível para ela e o seed não
 * executava. O efeito foi observado na promoção do STAGING (e reproduzido no
 * laboratório): 40 dias semeados, `os_calendario_cobertura` com zero linhas —
 * ou seja, o sistema passaria a reportar "sem cobertura" justamente para os
 * anos que foram validados em fonte oficial, invertendo a intenção do
 * requisito H20.
 *
 * Migrations aplicadas são imutáveis, então a correção é aditiva e posterior.
 *
 * O que esta migration faz:
 *  - garante que a tabela de cobertura exista (idempotente);
 *  - insere a linha de cobertura "validado/fonte_oficial" de cada ano que já
 *    tenha dias semeados nesta tabela e ainda não tenha registro de cobertura;
 *  - NÃO reescreve cobertura já existente (o administrador pode ter marcado um
 *    ano como `sem_cobertura` de propósito);
 *  - NÃO toca em `os`, `os_compromissos`, `os_finalizacoes` nem em chaves de
 *    configuração já definidas.
 *
 * Referência normativa registrada é a mesma da 20261221120000; mantê-la aqui é
 * intencional, porque a linha de cobertura é o artefato que prova de onde veio
 * o feriado.
 */
class Migration_regulariza_cobertura_calendario extends CI_Migration
{
    private const REFERENCIA = 'Leis federais 662/1949, 10.607/2002, 6.802/1980, 9.093/1995 e 14.759/2023; Constituição do RS art. 6º §1º e Decreto 36.180/1995; Leis municipais de Porto Alegre 3.033/1967, 4.453/1978 e 13.591/2023; Decreto municipal 10.149/1991; página oficial da Prefeitura de Porto Alegre sobre feriados municipais';

    /**
     * Descarta a lista memoizada de tabelas do driver.
     *
     * `table_exists()` consulta `list_tables()`, que guarda o resultado em
     * `$this->db->data_cache['table_names']` e nunca o reconstrói na mesma
     * request. `cache_delete_all()` NÃO resolve: ele limpa apenas o cache de
     * resultados de query (DB_cache), não o `data_cache` do driver. A
     * visibilidade é pública no DB_driver do framework, então o unset direto é
     * o mecanismo correto — sem ele, qualquer tabela criada dentro de uma
     * migration fica invisível para as guardas seguintes.
     */
    private function recarregarListaDeTabelas(): void
    {
        unset($this->db->data_cache['table_names']);
    }

    public function up()
    {
        if (! $this->db->table_exists('os_calendario_dias')) {
            // Ambiente sem calendário: nada a regularizar, e criar tabela aqui
            // duplicaria a responsabilidade da 20261221120000.
            return;
        }

        $this->recarregarListaDeTabelas();
        $criar = ! $this->db->table_exists('os_calendario_cobertura');
        if ($criar) {
            $this->db->query('CREATE TABLE IF NOT EXISTS os_calendario_cobertura (
                ano SMALLINT UNSIGNED NOT NULL,
                situacao VARCHAR(16) NOT NULL,
                origem VARCHAR(24) NOT NULL,
                referencia VARCHAR(255) NULL,
                usuarios_id INT NULL,
                criado_em DATETIME NOT NULL,
                atualizado_em DATETIME NULL,
                PRIMARY KEY (ano)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            // A lista memoizada precisa ser descartada AGORA: a mesma armadilha
            // que motivou esta migration é evitada aqui por reconstrução
            // explícita, não por sorte de ordem de chamada.
            $this->recarregarListaDeTabelas();
        }
        if (! $this->db->table_exists('os_calendario_cobertura')) {
            throw new RuntimeException('Tabela os_calendario_cobertura indisponível após criação');
        }

        $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $anos = $this->db->distinct()->select('ano')->order_by('ano', 'asc')->get('os_calendario_dias')->result_array();

        $inserir = 0;
        foreach ($anos as $linha) {
            $ano = (int) $linha['ano'];
            if ($ano <= 0) {
                continue;
            }
            if (is_object($this->db->get_where('os_calendario_cobertura', ['ano' => $ano])->row())) {
                continue;
            }
            $this->db->insert('os_calendario_cobertura', [
                'ano' => $ano,
                'situacao' => 'validado',
                'origem' => 'fonte_oficial',
                'referencia' => self::REFERENCIA,
                'usuarios_id' => null,
                'criado_em' => $agora,
            ]);
            $inserir++;
        }

        $this->recarregarListaDeTabelas();
        log_message('info', 'MAPOS-SCC calendário: cobertura regularizada para ' . $inserir . ' ano(s).');
    }

    public function down()
    {
        // Ensaio somente em clone descartável: remove exatamente as linhas que
        // este seed inseriu (validado/fonte_oficial sem autor), preservando
        // qualquer cobertura declarada pelo administrador.
        if (! $this->db->table_exists('os_calendario_cobertura')) {
            return;
        }
        $this->db->delete('os_calendario_cobertura', [
            'situacao' => 'validado',
            'origem' => 'fonte_oficial',
            'usuarios_id IS NULL' => null,
        ]);
        $this->recarregarListaDeTabelas();
    }
}
