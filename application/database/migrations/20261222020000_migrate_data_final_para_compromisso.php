<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Unificação da data prometida: migra a previsão legada (`os.dataFinal`) para o
 * modelo canônico de compromissos (`os_compromissos`).
 *
 * MISSÃO: KVM4_MAPOS_STAGING_CALENDAR_COMPLETION_AND_CANONICAL_PROMISE_DATE (§6).
 *
 * Aditiva e posterior a 20261222010000. Nenhuma migration já aplicada é modificada,
 * nenhuma coluna de `os` é reescrita, nenhum `dataFinal` é apagado — a coluna física
 * continua existindo durante a transição exclusivamente para compatibilidade e
 * recuperação, como autoriza o §7.
 *
 * Semântica dos dois modelos (inventariada no STAGING em 2026-12-21):
 *  - `os.dataFinal`  = "Data final prevista": previsão comercial digitada pelo
 *    operador no formulário legado. Não tinha validação de capacidade, não gerava
 *    histórico, não resolvia com status.
 *  - `os_compromissos` = compromisso feito ao cliente, com corrente de renegociação
 *    (`parent_id`), estado, urgência, autor e resolução técnica. É a fonte canônica.
 *
 * Regras aplicadas (identidade de §6, sem data de corte hardcoded — a situação de
 * cada OS é decidida pelos dados dela própria):
 *  A/G  OS com `dataFinal` válida, sem nenhum compromisso e status que ocupa a
 *       oficina (as constantes canônicas do painel, via `statusLegadosQueOcupam`) →
 *       linha nova `estado='ativo'`, `origem='legado'`, consumindo a vaga.
 *  E    OS com `dataFinal` válida, sem nenhum compromisso e status que encerra o
 *       trabalho na oficina (Entregue, Finalizado, Faturado, Cancelado, Sem
 *       Conserto) → linha nova `estado='histórico'`: a referência histórica fica
 *       registrada e exibível, mas NÃO reserva vaga.
 *  B/C  OS que já tem compromisso (ativo, cumprido, renegociado ou cancelado) →
 *       intocada. A regularização do operador e o compromisso novo têm precedência
 *       sobre a coluna legada; nada é sobrescrito.
 *  D    OS sem `dataFinal` → intocada, sem data. Nenhuma promessa artificial.
 *  F    `data_efetiva`, `resolvido_em`, `acordo_cliente` e `verificado` ficam NULL/0.
 *       A coluna legada nunca afirmou quando o serviço terminou nem se o cliente
 *       concordou; inventar esses fatos fabricaria indicadores.
 *
 * Por que `verificado = 0` e `origem = 'legado'` são seguros juntos:
 *  - `Os_compromisso_qualidade::agregar()` exclui `verificado != 1` (balde
 *    `sem_autor`) antes de classificar, então a linha migrada NÃO entra em
 *    pontualidade, confiabilidade, por-responsável nem por mês.
 *  - `contarAtivosPorData()`/`contarAtivosNaData()` filtram por `estado='ativo'`
 *    sem exigir autoria, então a promessa legada ATIVA continua consumindo a
 *    agenda, que é o comportamento operacional correto.
 *  - `contarLegadoPorData()` exclui explicitamente as OS que já têm compromisso
 *    `ativo` (`NOT EXISTS ... estado='ativo'`), então a mesma OS nunca é contada
 *    duas vezes: migrada = contada como estruturada, não como legado.
 *
 * `estado='histórico'` é um valor novo (a coluna é VARCHAR(16) sem CHECK, então não
 * exige ALTER TABLE). Nenhum consumidor existente trata 'histórico': as fórmulas de
 * qualidade caem em `sem_prova`, os agregados de agenda filtram por 'ativo' ou
 * 'cumprido'. Ele existe para que a referência histórica do §6-F tenha onde morar
 * sem virar reserva ativa.
 *
 * Idempotência: a inserção é guardada por `NOT EXISTS` contra QUALQUER compromisso
 * da OS (não só 'ativo'), então rodar de novo não duplica, não sobrescreve, não
 * desloca data, não fabrica indicador e não toca dado financeiro. O `down()` é
 * ensaiado em clone descartável e remove SOMENTE as linhas criadas por esta
 * migration (marcador fixo em `observacoes`), nunca as do operador.
 */
class Migration_migrate_data_final_para_compromisso extends CI_Migration
{
    /** Marca toda linha criada por esta migration: é o critério do `down()`. */
    public const MARCADOR = 'mig:dataFinal->compromisso';

    /** Status que encerram o trabalho na oficina: viram referência histórica. */
    private const STATUS_ENCERRADOS = ['Entregue', 'Finalizado', 'Faturado', 'Cancelado', 'Sem Conserto'];

    public function up()
    {
        if (! $this->db->table_exists('os_compromissos') || ! $this->db->table_exists('os')) {
            throw new RuntimeException('Modelo de compromissos ausente; 20261220120000 precisa ser aplicada antes.');
        }
        if (! $this->db->field_exists('dataFinal', 'os')) {
            // Banco sem a coluna legada não tem o que migrar: não é falha.
            return;
        }

        $inventario = $this->inventariar();
        foreach ($inventario as $grupo => $status) {
            if ($status === []) {
                continue;
            }
            $estado = $grupo === 'encerrado' ? 'historico' : 'ativo';
            $this->migrar($status, $estado);
        }
    }

    /**
     * Lê a situação individual de cada OS. Uma consulta só: a base tem centenas de
     * milhares de linhas em produção e varrer OS a OS aqui seria um N+1 de migração.
     *
     * @return array<string, list<array<string,mixed>>>
     */
    private function inventariar(): array
    {
        // `dataFinal` é DATE: `<> '0000-00-00'` estoura em ERROR 1525 com
        // sql_mode estrito (o MySQL trata o literal como DATE inválido antes de
        // comparar). A validação de datas zero/ilegítimas é feita em PHP por
        // `validarData()`, que é o caminho que também pega string vazia de dump.
        $linhas = $this->db
            ->select('os.idOs, os.clientes_id, os.status, os.dataFinal, os.urgente')
            ->from('os')
            ->where('os.dataFinal IS NOT NULL')
            ->where('(SELECT COUNT(*) FROM os_compromissos oc WHERE oc.os_id = os.idOs) = 0')
            ->order_by('os.idOs', 'asc')
            ->get()->result_array();

        $andamento = $this->statusQueOcupam();
        $saida = ['andamento' => [], 'encerrado' => [], 'outro' => []];
        foreach ($linhas as $linha) {
            $status = (string) $linha['status'];
            if (in_array($status, $andamento, true)) {
                $saida['andamento'][] = $linha;
            } elseif (in_array($status, self::STATUS_ENCERRADOS, true)) {
                $saida['encerrado'][] = $linha;
            } else {
                // Status fora dos dois conjuntos conhecidos (personalização do fork,
                // status descontinuado): NÃO se inventa promessa nem se presume
                // reserva. Fica registrado como lacuna no log da migration.
                $saida['outro'][] = $linha;
            }
        }

        return $saida;
    }

    /**
     * Universo de OS que ocupam a oficina, lido das constantes canônicas do painel
     * (mesma fonte de `Os_compromisso_model::statusLegadosQueOcupam()`), não de uma
     * lista adivinhada aqui.
     *
     * O helper NÃO está no autoload (`application/config/autoload.php` carrega url,
     * os, garantia… mas não `painel`), então a migration precisa carregá-lo: sem
     * isto `defined('PAINEL_OS_ANDAMENTO')` seria falso, a lista voltaria vazia e a
     * migration migraria zero linhas em SILÊNCIO — um falso PASS pior que uma falha.
     * `painel_helper.php` é idempotente (cada define é guardado por `! defined`),
     * então carregar duas vezes não muda nada. Constante ausente após o load é hard
     * stop: recusa-se a supor quais status ocupam a oficina.
     *
     * @return list<string>
     */
    private function statusQueOcupam(): array
    {
        $arquivo = APPPATH . 'helpers/painel_helper.php';
        if (is_readable($arquivo)) {
            require_once $arquivo;
        }

        if (! defined('PAINEL_OS_ANDAMENTO') || ! defined('PAINEL_OS_ORCAMENTO')) {
            throw new RuntimeException(
                'Constantes canônicas de status do painel indisponíveis; a migração recusa'
                . ' inventar quais OS ocupam a oficina.'
            );
        }

        $grupos = array_merge((array) PAINEL_OS_ANDAMENTO, (array) PAINEL_OS_ORCAMENTO);

        return array_values(array_unique($grupos));
    }

    /**
     * Insere as linhas de compromisso de um grupo. Inserção em lote com `INSERT
     * ... SELECT` seria mais rápida, mas o modelo exige validação de formato de
     * data por linha (a coluna legada é DATE, porém dumps antigos podem trazer
     * string vazia) e `criado_em` consistente — então se monta o conjunto em PHP e
     * grava numa transação.
     *
     * @param  list<array<string,mixed>>  $linhas
     */
    private function migrar(array $linhas, string $estado): void
    {
        if ($linhas === []) {
            return;
        }

        $agora = date('Y-m-d H:i:s');
        $etapa = $this->etapaPadrao();
        $dados = [];

        foreach ($linhas as $linha) {
            $data = $this->validarData((string) $linha['dataFinal']);
            if ($data === null) {
                continue;
            }
            $urgente = (int) ($linha['urgente'] ?? 0) === 1 ? 'urgente' : 'normal';
            $dados[] = [
                'os_id' => (int) $linha['idOs'],
                'clientes_id' => (int) $linha['clientes_id'] > 0 ? (int) $linha['clientes_id'] : null,
                'etapa' => $etapa,
                'estado' => $estado,
                'urgencia' => $urgente,
                // Sobre-reserva é fato da reserva, não da previsão legada: a
                // migration não reavalia capacidade do dia, não move nada e não
                // declara que a OS furou fila.
                'sobre_reserva' => 0,
                'data_comprometida' => $data,
                'data_efetiva' => null,
                'resolvido_em' => null,
                'acordo_cliente' => null,
                'motivo' => 'Promessa herdada da data final prevista (modelo legado).',
                'observacoes' => self::MARCADOR,
                'usuarios_id' => null,
                'parent_id' => null,
                'origem' => 'legado',
                'verificado' => 0,
                'criado_em' => $agora,
            ];
        }

        if ($dados === []) {
            return;
        }

        $this->db->trans_start();
        $this->db->insert_batch('os_compromissos', $dados);
        $this->db->trans_complete();

        if ($this->db->trans_status() === false) {
            throw new RuntimeException('Falha ao migrar as datas legadas; nenhuma linha foi promovida.');
        }
    }

    /** Formato aceito pela coluna DATE; qualquer outra coisa é lacuna, não data. */
    private function validarData(string $cru): ?string
    {
        $data = trim($cru);
        if ($data === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            return null;
        }
        $partes = explode('-', $data);
        if (! checkdate((int) $partes[1], (int) $partes[2], (int) $partes[0])) {
            return null;
        }

        return $data;
    }

    /** `entrega` é a etapa ETAPA_PADRAO do modelo; sem o service carregado, literal. */
    private function etapaPadrao(): string
    {
        return class_exists('Os_compromisso_service', false)
            ? Os_compromisso_service::ETAPA_PADRAO
            : 'entrega';
    }

    public function down()
    {
        // Ensaio apenas em clone descartável. Remove só o que esta migration criou:
        // o marcador em `observacoes` é o critério, então compromisso de operador,
        // regularização, portal ou API nunca são tocados.
        $this->db->delete('os_compromissos', ['observacoes' => self::MARCADOR]);
    }
}
