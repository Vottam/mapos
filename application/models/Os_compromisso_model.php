<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Camada de dados dos compromissos de prazo da OS (capacidade e qualidade).
 *
 * Acesso a dados apenas; as regras vivem em `Os_compromisso_service`, a única
 * porta de entrada esperada. Nenhuma consulta daqui escreve fora de
 * `os_compromissos` / `os_compromisso_historico` / da coluna `os.urgente`, e
 * nada daqui dispara notificação de qualquer tipo.
 *
 * `os_compromisso_historico` é ACRESCENTÁVEL POR CONTRATO: só inserção e
 * leitura. Não existe update nem delete, então nenhuma chamada reescreve uma
 * transição já registrada.
 *
 * Antes da migration 20261220120000 não há schema. `esquemaPronto()` detecta e
 * as escritas devolvem falha explícita: a aplicação continua operando com o
 * schema legado, sem backfill e sem inventar promessa.
 */
class Os_compromisso_model extends CI_Model
{
    public const TABELA = 'os_compromissos';

    public const TABELA_HISTORICO = 'os_compromisso_historico';

    /**
     * Evento do histórico que ENCERRA uma promessa por renegociação. É a chave do
     * motivo canônico: `reservar()` grava aqui o motivo declarado pelo operador,
     * com o acordo do cliente.
     */
    public const EVENTO_RENEGOCIADO = 'renegociado';

    /** Linha de controle de concorrência por dia (ponto de bloqueio transacional). */
    public const TABELA_DIAS = 'os_compromisso_dias';

    /**
     * Eventos de finalização TÉCNICA da OS (migration 20261221130000). Fato
     * separado de `os.dataFinal` (previsão legada) e de `os.dataEntrega`
     * (retirada física).
     */
    public const TABELA_FINALIZACOES = 'os_finalizacoes';

    /** Chave da capacidade diária em `configuracoes` (20 caracteres < limite 64). */
    public const CHAVE_CAPACIDADE = 'os_capacidade_diaria';

    /** Valor inicial semeado pela migration; não é fallback da regra de negócio. */
    public const CAPACIDADE_PADRAO = 3;

    public const LIMITE_CHAVE = 64;

    public const TABELA_CONFIGURACOES = 'configuracoes';

    /** @var object|null Query Builder (CI_DB_query_builder) */
    public $db;

    private ?bool $esquemaPronto = null;

    private ?bool $tabelasFinalizacoes = null;

    /** @var array<string, array<string, bool>> */
    private array $colunas = [];

    /** @var array<string,true>|null nomes de coluna de `os_compromisso_historico` (memoizado) */
    private ?array $camposHistorico = null;

    /** @param array{db?: mixed}|null $opcoes Injeção para testes; no framework vem vazio. */
    public function __construct($opcoes = null)
    {
        if (method_exists(parent::class, '__construct')) {
            parent::__construct();
        }

        $opcoes = is_array($opcoes) ? $opcoes : [];
        if (array_key_exists('db', $opcoes)) {
            $this->db = $opcoes['db'];

            return;
        }

        $ci = function_exists('get_instance') ? get_instance() : null;
        $this->db = is_object($ci) ? ($ci->db ?? null) : null;
    }

    /** As duas tabelas próprias existem? Memoizado: checagem de schema por request. */
    public function esquemaPronto(): bool
    {
        if (! is_object($this->db)) {
            return false;
        }

        $this->carregarPrazo();

        return $this->esquemaPronto ??= ($this->db->table_exists(self::TABELA)
            && $this->db->table_exists(self::TABELA_HISTORICO)
            && $this->db->table_exists(self::TABELA_DIAS));
    }

    /**
     * A tabela de finalizações existe? Checagem SEPARADA de `esquemaPronto()`:
     * a migration 20261221130000 é posterior, e um banco que tenha só a primeira
     * precisa continuar gravando compromissos sem finalização canônica (degradação
     * controlada, nunca erro em cascata).
     */
    public function finalizacoesProntas(): bool
    {
        if (! is_object($this->db)) {
            return false;
        }

        return $this->tabelasFinalizacoes ??= $this->db->table_exists(self::TABELA_FINALIZACOES);
    }

    /** A camada usa as funções puras de data; não depende de quem a instanciou. */
    private function carregarPrazo(): void
    {
        if (class_exists('Os_compromisso_prazo', false)) {
            return;
        }
        $arquivo = defined('APPPATH') ? APPPATH . 'libraries/Os_compromisso_prazo.php' : __DIR__ . '/../libraries/Os_compromisso_prazo.php';
        if (is_file($arquivo)) {
            require_once $arquivo;
        }
    }

    /** Coluna existe na tabela (memoizado) — sustenta a degradação controlada. */
    public function colunaExiste(string $coluna, string $tabela): bool
    {
        if (! is_object($this->db) || $coluna === '' || $tabela === '') {
            return false;
        }

        if (! isset($this->colunas[$tabela])) {
            $this->colunas[$tabela] = [];
        }

        return $this->colunas[$tabela][$coluna] ??= (bool) $this->db->field_exists($coluna, $tabela);
    }

    // ------------------------------------------------------------ capacidade --

    /**
     * Capacidade diária dinâmica, lida de `configuracoes`. Ausente, vazio, não
     * inteiro ou não positivo cai no padrão com `configurada = false`: um dedo
     * errado não desliga o agendamento, e o valor continua sendo do admin.
     *
     * @return array{capacidade: int, configurada: bool}
     */
    public function capacidadeDiaria(): array
    {
        $lido = $this->inteiroConfigurado(self::CHAVE_CAPACIDADE, 0);

        return [
            'capacidade' => $lido['valor'],
            'configurada' => $lido['configurada'],
            'valida' => $lido['configurada'],
            'erro' => $lido['configurada'] ? null : 'Capacidade diária ausente ou inválida; revise Configurações > Ordens de serviço.',
        ];
    }

    /** @return array{valor: int, configurada: bool} */
    public function inteiroConfigurado(string $chave, int $padrao): array
    {
        if (! is_object($this->db) || $chave === '') {
            return ['valor' => $padrao, 'configurada' => false];
        }

        $linha = $this->db->get_where(self::TABELA_CONFIGURACOES, ['config' => $chave])->row();
        $texto = is_object($linha) && isset($linha->valor) ? trim((string) $linha->valor) : '';

        if (! preg_match('/^\d+$/', $texto)) {
            return ['valor' => $padrao, 'configurada' => false];
        }

        $valor = (int) $texto;

        return $valor >= 1
            ? ['valor' => $valor, 'configurada' => true]
            : ['valor' => $padrao, 'configurada' => false];
    }

    // ---------------------------------------------------------------- leitura --

    /** A OS como a camada precisa ver. `urgente` só quando a coluna existe. */
    public function os(int $idOs): ?object
    {
        if (! is_object($this->db)) {
            return null;
        }

        $campos = 'idOs, clientes_id, usuarios_id, status, dataInicial, dataFinal';
        if ($this->colunaExiste('dataEntrega', 'os')) {
            $campos .= ', dataEntrega';
        }
        if ($this->colunaExiste('urgente', 'os')) {
            $campos .= ', urgente';
        }

        $linha = $this->db->select($campos)->where('idOs', $idOs)->limit(1)->get('os')->row();

        return is_object($linha) ? $linha : null;
    }

    /** @return array<string, mixed>|null */
    public function compromissoAtivoPorOs(int $idOs): ?array
    {
        if (! $this->esquemaPronto()) {
            return null;
        }

        $linha = $this->db->select('*')->from(self::TABELA)
            ->where('os_id', $idOs)->where('estado', 'ativo')->limit(1)->get()->row();

        return is_object($linha) ? (array) $linha : null;
    }

    /** @return array<string, mixed>|null */
    public function compromisso(int $id): ?array
    {
        if (! $this->esquemaPronto() || $id < 1) {
            return null;
        }

        $linha = $this->db->select('*')->from(self::TABELA)->where('id', $id)->limit(1)->get()->row();

        return is_object($linha) ? (array) $linha : null;
    }

    /** @return list<array<string, mixed>> ordem estável (os_id, id): leitura reproduzível. */
    public function compromissosAtivosNaData(string $dataYmd): array
    {
        if (! $this->esquemaPronto()) {
            return [];
        }

        $linhas = $this->db->select('*')->from(self::TABELA)
            ->where('data_comprometida', $dataYmd)->where('estado', 'ativo')
            ->order_by('os_id', 'asc')->order_by('id', 'asc')
            ->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /**
     * Compromissos ativos que ainda competem por agenda: `ativo` inclui vencidos
     * aguardando resolução — eles continuam ocupando a promessa feita ao cliente.
     */
    public function contarAtivosNaData(string $dataYmd, ?int $excluirIdOs = null): int
    {
        if (! $this->esquemaPronto()) {
            return 0;
        }

        $consulta = $this->db->where('estado', 'ativo')->where('data_comprometida', $dataYmd);
        if ($excluirIdOs !== null) {
            $consulta = $consulta->where('os_id !=', $excluirIdOs);
        }

        return (int) $consulta->count_all_results(self::TABELA);
    }

    /**
     * Contagem agregada de compromissos estruturados por data, em uma única
     * consulta. Alimenta calendário e busca da próxima vaga sem N+1 por dia.
     *
     * @param  list<string>  $datas
     * @return array<string,int>
     */
    public function contarAtivosPorData(array $datas, ?int $excluirIdOs = null): array
    {
        $datas = array_values(array_unique($datas));
        $resultado = array_fill_keys($datas, 0);
        if ($datas === [] || ! $this->esquemaPronto()) {
            return $resultado;
        }

        $consulta = $this->db->select('data_comprometida, COUNT(*) AS quantidade')
            ->from(self::TABELA)->where('estado', 'ativo')->where_in('data_comprometida', $datas);
        if ($excluirIdOs !== null) {
            $consulta->where('os_id !=', $excluirIdOs);
        }
        foreach ($consulta->group_by('data_comprometida')->get()->result() as $linha) {
            $data = (string) $linha->data_comprometida;
            if (array_key_exists($data, $resultado)) {
                $resultado[$data] = (int) $linha->quantidade;
            }
        }

        return $resultado;
    }

    /**
     * Fallback legado COMPROVADO: OS ainda na oficina cuja previsão legada
     * (`dataFinal`) cai na data. O universo é a definição canônica do painel
     * (`PAINEL_OS_ANDAMENTO` + `PAINEL_OS_ORCAMENTO` de `painel_helper.php`),
     * não uma lista adivinhada; `Sem Conserto` ficou fora porque encerra a OS
     * sem trabalho prometido. Só para os dias pedidos, somente-leitura, sem
     * escrever compromisso nem backfill.
     *
     * Exclui a OS em análise e QUALQUER OS que já tenha compromisso estruturado
     * (ativo, cumprido, renegociado ou cancelado). A exclusão não pode ser só
     * do ativo: `dataFinal` passou a ser projeção da promessa canônica, então a
     * data espelhada de uma OS cujo compromisso já foi resolvido continuaria
     * aparecendo aqui e a mesma OS ocuparia a vaga uma segunda vez — exatamente
     * a dupla contagem que o requisito §6 proíbe. Quem tem cadastro no modelo
     * canônico é contado por ele, nunca pelo legado.
     *
     * @param  list<string>  $datas
     * @return array<string,int>
     */
    public function contarLegadoPorData(array $datas, ?int $excluirIdOs = null): array
    {
        $ocupacao = array_fill_keys(array_values(array_unique($datas)), 0);
        if ($ocupacao === [] || ! is_object($this->db) || ! $this->colunaExiste('dataFinal', 'os')) {
            return $ocupacao;
        }

        $statusLegado = $this->statusLegadosQueOcupam();
        if ($statusLegado === []) {
            return $ocupacao;
        }

        $consulta = $this->db->select('dataFinal, idOs')->from('os')
            ->where_in('dataFinal', array_keys($ocupacao))
            ->where_in('status', $statusLegado);

        if ($this->colunaExiste('dataEntrega', 'os')) {
            // Retirada física registrada = não está mais aguardando trabalho.
            $consulta = $consulta->where('dataEntrega IS NULL', null, false);
        }
        if ($this->colunaExiste('entrega_legado', 'os')) {
            $consulta = $consulta->where('entrega_legado', 0);
        }
        if ($this->colunaExiste('revisao_status_pendente', 'os')) {
            $consulta = $consulta->where('revisao_status_pendente', 0);
        }
        if ($excluirIdOs !== null) {
            $consulta = $consulta->where('idOs !=', $excluirIdOs);
        }
        if ($this->esquemaPronto()) {
            $consulta = $consulta->where('(NOT EXISTS (SELECT 1 FROM ' . self::TABELA
                . ' oc WHERE oc.os_id = os.idOs))', null, false);
        }

        $vistos = [];
        foreach ($consulta->get()->result() as $linha) {
            $data = is_object($linha) && isset($linha->dataFinal) ? trim((string) $linha->dataFinal) : '';
            $idOs = is_object($linha) && isset($linha->idOs) ? (int) $linha->idOs : 0;
            if (! isset($ocupacao[$data]) || $idOs < 1 || isset($vistos[$data][$idOs])) {
                continue;
            }
            $vistos[$data][$idOs] = true;
            $ocupacao[$data]++;
        }

        return $ocupacao;
    }

    /**
     * Status legados que consomem capacidade, lidos das constantes canônicas do
     * painel. Se o helper não estiver carregado (teste isolado sem helper), a
     * lista vazia degrada para "só compromissos estruturados contam", nunca para
     * uma allowlist inventada.
     *
     * @return list<string>
     */
    public function statusLegadosQueOcupam(): array
    {
        $grupos = [];
        if (defined('PAINEL_OS_ANDAMENTO')) {
            $grupos = array_merge($grupos, (array) PAINEL_OS_ANDAMENTO);
        }
        if (defined('PAINEL_OS_ORCAMENTO')) {
            $grupos = array_merge($grupos, (array) PAINEL_OS_ORCAMENTO);
        }

        return array_values(array_unique($grupos));
    }

    /** @return list<string> status que encerram o trabalho na oficina */
    public function statusTerminais(): array
    {
        return ['Finalizado', 'Faturado', 'Entregue', 'Cancelado', 'Sem Conserto'];
    }

    /**
     * Última transição de status registrada em `os_historico`. No baseline de
     * 274 OS a tabela tem 32 linhas — quando não há linha, devolve null e a
     * data operacional decide. Ausência de histórico nunca vira data inventada.
     */
    public function ultimaTransicaoParaStatus(int $idOs, string $status): ?string
    {
        if (! is_object($this->db) || ! $this->db->table_exists('os_historico')) {
            return null;
        }

        $linha = $this->db->select('data_hora')->from('os_historico')
            ->where('os_id', $idOs)->where('status_novo', $status)
            ->order_by('data_hora', 'desc')->order_by('idHistorico', 'desc')
            ->limit(1)->get()->row();

        if (! is_object($linha) || empty($linha->data_hora)) {
            return null;
        }

        return (string) $linha->data_hora;
    }

    // ---------------------------------------------------------------- escrita --

    /** Insere uma OS usando a conexão transacional compartilhada. */
    public function inserirOs(array $dados): bool
    {
        if (! is_object($this->db) || $dados === []) {
            return false;
        }

        return $this->db->insert('os', $dados) !== false;
    }

    /** ID da última OS inserida nesta conexão/transação. */
    public function ultimoIdInserido(): int
    {
        return is_object($this->db) ? (int) $this->db->insert_id() : 0;
    }

    /**
     * Garante a linha de controle do dia ANTES da transação. É autocommit
     * proposital: se a linha nascesse dentro da transação, duas conexões
     * competindo por um dia inédito entrariam no clássico `INSERT IGNORE` ->
     * S-lock -> `FOR UPDATE` -> X-lock e o InnoDB mataria uma delas por deadlock.
     * Com a linha já existente, o bloqueio seguinte é um X-lock direto e a espera
     * é limpa.
     */
    public function garantirLinhaDia(string $dataYmd): bool
    {
        if (! is_object($this->db) || ! $this->db->table_exists(self::TABELA_DIAS)) {
            return false;
        }

        $mysql = stripos((string) ($this->db->dbdriver ?? ''), 'mysql') !== false;
        $sql = $mysql
            ? 'INSERT IGNORE INTO ' . self::TABELA_DIAS . ' (data_agenda, atualizado_em) VALUES (?, NOW())'
            : 'INSERT OR IGNORE INTO ' . self::TABELA_DIAS . ' (data_agenda, atualizado_em) VALUES (?, datetime(\'now\'))';

        return $this->db->query($sql, [$dataYmd]) !== false;
    }

    /**
     * Bloqueia os dias de uma operação, em ordem crescente de data. A ordem única
     * é o que impede ciclo de deadlock quando uma renegociação move a OS entre
     * dois dias ao mesmo tempo em que outra operação move na direção contrária.
     * O lock de linha pertence à transação e só termina no COMMIT — é isso que o
     * lock advisory (`GET_LOCK`, liberado na mesma conexão antes do commit de
     * outro processo) sozinho não garante.
     *
     * @param  list<string>  $datas
     */
    public function bloquearDias(array $datas): bool
    {
        if (! is_object($this->db) || ! $this->db->table_exists(self::TABELA_DIAS)) {
            return false;
        }

        $datas = array_values(array_unique(array_filter(array_map(
            static fn ($d): ?string => Os_compromisso_prazo::normalizarData((string) $d),
            $datas
        ))));
        sort($datas);

        foreach ($datas as $data) {
            if ((int) $this->db->where('data_agenda', $data)->count_all_results(self::TABELA_DIAS) === 0) {
                $this->garantirLinhaDia($data);
            }
            $linha = $this->db->query('SELECT data_agenda FROM ' . self::TABELA_DIAS . ' WHERE data_agenda = ? FOR UPDATE', [$data])->row();
            if (! is_object($linha)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Insere o compromisso. A matriz vem pronta do serviço; aqui só se garante
     * que o schema existe e que a linha nasceu com id. A coluna gerada
     * `os_id_ativo` não é escrita: quem arbitra "um ativo por OS" é o banco.
     *
     * @param  array<string, mixed>  $dados
     * @return array{ok: bool, id?: int, criado?: array<string, mixed>, mensagem?: string, codigo?: string}
     */
    public function inserirCompromisso(array $dados): array
    {
        if (! $this->esquemaPronto()) {
            return ['ok' => false, 'mensagem' => 'Schema de compromissos indisponível; a migration 20261220120000 precisa ser aplicada.'];
        }

        if ($this->db->insert(self::TABELA, $dados)) {
            $id = (int) $this->db->insert_id();
            if ($id < 1) {
                return ['ok' => false, 'mensagem' => 'O compromisso foi gravado sem identificador.'];
            }
            $criado = $dados;
            $criado['id'] = $id;

            return ['ok' => true, 'id' => $id, 'criado' => $criado];
        }

        // Chave única violada = outro compromisso ativo venceu a corrida nesta OS.
        $erro = method_exists($this->db, 'error') ? ($this->db->error()['code'] ?? '') : '';
        if (str_contains((string) $erro, '1062')) {
            return ['ok' => false, 'codigo' => 'compromisso_existente', 'mensagem' => 'Esta OS já tem um compromisso ativo registrado.'];
        }

        return ['ok' => false, 'mensagem' => 'Não foi possível registrar o compromisso.'];
    }

    /**
     * Aplica a transição na linha. Campos imutáveis são blindados aqui: `id`,
     * `os_id`, `data_comprometida`, `criado_em`, `parent_id` e a coluna gerada.
     * Renegociar cria linha nova; nunca se regrava a data de uma promessa
     * passada — é isso que impede a manipulação retroativa dos indicadores.
     *
     * @param  array<string, mixed>  $mudanca
     */
    public function atualizarCompromisso(int $id, array $mudanca): bool
    {
        if (! $this->esquemaPronto() || $id < 1 || $mudanca === []) {
            return false;
        }

        $proibidos = ['id', 'os_id', 'data_comprometida', 'criado_em', 'parent_id', 'os_id_ativo'];
        $mudanca = array_diff_key($mudanca, array_flip($proibidos));
        if ($mudanca === []) {
            return false;
        }

        return $this->db->update(self::TABELA, $mudanca, ['id' => $id]) !== false;
    }

    /** @param array<string, mixed> $dados Somente inserção: transição é registro, não espelho. */
    public function inserirTransicao(array $dados): bool
    {
        if (! $this->esquemaPronto() || $dados === []) {
            return false;
        }

        // HOM-16: a trilha de negociação (canal, situação, tipo, justificativa,
        // aprovação futura) chega junto com o evento. Colunas que o banco ainda não
        // tem são descartadas aqui, e não no chamador: assim o código servido
        // funciona com ou sem a migration aplicada (a mesma degradação certificada
        // para `os_finalizacoes`), sem SQL dinâmico dentro do serviço.
        $campos = $this->camposHistorico();
        $dados = array_intersect_key($dados, $campos);
        if ($dados === []) {
            return false;
        }

        return $this->db->insert(self::TABELA_HISTORICO, $dados) !== false;
    }

    /** @return array<string,true> nomes de coluna de `os_compromisso_historico` */
    public function camposHistorico(): array
    {
        if ($this->camposHistorico === null) {
            $nomes = [];
            if (is_object($this->db) && method_exists($this->db, 'list_fields')) {
                try {
                    $nomes = array_map('strval', (array) $this->db->list_fields(self::TABELA_HISTORICO));
                } catch (Throwable $e) {
                    $nomes = [];
                }
            }
            $this->camposHistorico = array_fill_keys($nomes, true);
        }

        return $this->camposHistorico;
    }

    /** A trilha estruturada de negociação existe neste banco? (migration 20261222050000) */
    public function trilhaDeNegociacaoPronta(): bool
    {
        $campos = $this->camposHistorico();

        return isset($campos['canal']) && isset($campos['situacao_negociacao']) && isset($campos['tipo_alteracao']);
    }

    /**
     * Grava o indicador de urgência na OS. Pertence a esta camada porque o
     * serviço é o único caminho autorizado para urgência de compromisso; os
     * formulários repassam o valor através do serviço, nunca escrevem direto.
     */
    public function marcarUrgenciaOs(int $idOs, bool $urgente): bool
    {
        if (! is_object($this->db) || ! $this->colunaExiste('urgente', 'os')) {
            return false;
        }

        return $this->db->update('os', ['urgente' => $urgente ? 1 : 0], ['idOs' => $idOs]) !== false;
    }

    // ------------------------------------------------------------- consultas --

    /**
     * Pares (finalização técnica, retirada física) do período, para o tempo que o
     * equipamento ficou aguardando retirada. Vem do evento canônico
     * `os_finalizacoes.finalizado_em` e de `os.dataEntrega` — nunca de `dataFinal`
     * (previsão) nem da data de resolução de um compromisso de outra etapa.
     *
     * @return list<array{os_id:int,finalizado_em:string,data_entrega:?string,status:string,clientes_id:int|null,usuarios_id:int|null}>
     */
    public function temposRetirada(?string $de = null, ?string $ate = null, int $limite = 500, ?int $responsavel = null): array
    {
        if (! $this->finalizacoesProntas()) {
            return [];
        }
        // Um evento por OS: o ciclo corrente é o de maior id (a UNIQUE só admite um
        // aberto, e depois de reabertura o ciclo novo sempre tem id maior). Uma
        // subconsulta correlacionada por linha sairia cara num relatório mensal.
        $sql = 'SELECT f.os_id, f.finalizado_em, o.dataEntrega AS data_entrega, o.status, o.clientes_id, o.usuarios_id'
            . ' FROM os_finalizacoes f'
            . ' JOIN (SELECT os_id, MAX(id) AS id FROM os_finalizacoes GROUP BY os_id) atual ON atual.id = f.id'
            . ' JOIN os o ON o.idOs = f.os_id';
        $params = [];
        if ($de !== null) {
            $sql .= ' AND DATE(f.finalizado_em) >= ?';
            $params[] = $de;
        }
        if ($ate !== null) {
            $sql .= ' AND DATE(f.finalizado_em) <= ?';
            $params[] = $ate;
        }
        if ($responsavel !== null && $responsavel > 0) {
            $sql .= ' AND o.usuarios_id = ?';
            $params[] = $responsavel;
        }
        $sql .= ' ORDER BY f.finalizado_em ASC LIMIT ' . max(1, min($limite, 2000));
        $query = $this->db->query($sql, $params);

        return $query === false ? [] : array_map(static fn ($l): array => (array) $l, $query->result_array());
    }

    /** @return list<array<string,mixed>> mais antiga primeiro. */
    public function transicoes(int $compromissoId): array
    {
        if (! $this->esquemaPronto() || $compromissoId < 1) {
            return [];
        }

        $linhas = $this->db->select('*')->from(self::TABELA_HISTORICO)
            ->where('compromisso_id', $compromissoId)->order_by('id', 'asc')
            ->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /** @return list<array<string, mixed>> */
    public function transicoesPorOs(int $idOs): array
    {
        if (! $this->esquemaPronto() || $idOs < 1) {
            return [];
        }

        $linhas = $this->db->select('*')->from(self::TABELA_HISTORICO)
            ->where('os_id', $idOs)->order_by('id', 'asc')
            ->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /** @return list<array<string, mixed>> corrente de renegociações de um pai. */
    public function descendentes(int $compromissoId): array
    {
        if (! $this->esquemaPronto() || $compromissoId < 1) {
            return [];
        }

        $linhas = $this->db->select('*')->from(self::TABELA)
            ->where('parent_id', $compromissoId)->order_by('id', 'asc')
            ->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /**
     * Compromisso ativo de várias OS numa única consulta. A agenda do painel já
     * traz dezenas de OS; consultar uma a uma (N+1) deixaria a tela lenta e a
     * regra de exibição tenderia a ser duplicada em outro lugar.
     *
     * @param  list<int>  $idsOs
     * @return array<int,array<string,mixed>> chaveado por os_id
     */
    public function compromissosAtivosPorOsLote(array $idsOs): array
    {
        $idsOs = array_values(array_unique(array_filter(array_map('intval', $idsOs), static fn (int $id): bool => $id > 0)));
        if ($idsOs === [] || ! $this->esquemaPronto()) {
            return [];
        }

        $linhas = $this->db->select('*')->from(self::TABELA)
            ->where('estado', 'ativo')
            ->where_in('os_id', $idsOs)
            ->order_by('id', 'asc')
            ->get()->result();

        $mapa = [];
        foreach ($linhas as $linha) {
            $array = (array) $linha;
            // a coluna gerada única garante um por OS; a guarda vale para schema antigo
            $mapa[(int) $array['os_id']] ??= $array;
        }

        return $mapa;
    }

    /**
     * Promessa VIGENTE por OS em lote, sem N+1: o compromisso `ativo` quando existe;
     * sem ativo, a linha mais recente (maior `id`) da corrente da OS, que é a última
     * promessa histórica pertinente de uma OS encerrada.
     *
     * Este é o único ponto que decide "qual data o MapOS prometeu ao cliente". A
     * coluna legada `os.dataFinal` deixou de ser fonte operacional, então listagem,
     * visualização e agenda derivam daqui — inclusive as datas históricas migradas
     * pela migration 20261222020000, o que mantém o contrato legado (garantia) com o
     * mesmo valor sem recriar uma segunda verdade.
     *
     * `histórico` nunca é escolhido como vigente quando há ativo, e uma linha
     * histórica jamais reativa reserva: quem conta vaga filtra `estado='ativo'`.
     *
     * @param  list<int>  $idsOs
     * @return array<int,array<string,mixed>>
     */
    public function promessaVigentePorOsLote(array $idsOs): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsOs), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || ! $this->esquemaPronto()) {
            return [];
        }

        // Uma consulta só. Ordenar por (os_id, id) e sobrepor em PHP dá a última
        // linha por OS; o ativo é guardado à parte porque tem precedência.
        $linhas = $this->db->select('*')->from(self::TABELA)
            ->where_in('os_id', $ids)
            ->order_by('id', 'asc')
            ->get()->result();

        $ultima = [];
        $ativa = [];
        foreach ($linhas as $registro) {
            $linha = (array) $registro;
            $osId = (int) $linha['os_id'];
            // Linhas sem data não são promessa (regra D): não participam da derivação.
            if (trim((string) ($linha['data_comprometida'] ?? '')) === '') {
                continue;
            }
            $ultima[$osId] = $linha;
            if ((string) ($linha['estado'] ?? '') === 'ativo') {
                $ativa[$osId] = $linha;
            }
        }

        return $ativa + $ultima;
    }

    /** @return list<array<string, mixed>> histórico completo da OS (todas as linhas). */
    public function compromissosPorOs(int $idOs): array
    {
        if (! $this->esquemaPronto() || $idOs < 1) {
            return [];
        }

        $linhas = $this->db->select('*')->from(self::TABELA)
            ->where('os_id', $idOs)->order_by('id', 'asc')
            ->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /** Quantos compromissos foram cumpridos (data técnica efetiva) num dia. */
    public function contarCumpridosEm(string $dataYmd): int
    {
        if (! $this->esquemaPronto() || ! $this->colunaExiste('data_efetiva', self::TABELA)) {
            return 0;
        }

        return (int) $this->db->where('estado', 'cumprido')
            ->where('data_efetiva', $dataYmd)
            ->count_all_results(self::TABELA);
    }

    /**
     * Linhas de compromisso do período, SEM filtro de autoria. Quem decide o que
     * é avaliável é a fórmula pura (`Os_compromisso_qualidade::agregar`), que
     * precisa enxergar as linhas excluídas para reportar quantas ficaram fora e
     * por qual motivo. Filtrar aqui deixaria `sem_autor` sempre zero e o
     * relatório contaria menos falhas do que a agenda tem.
     *
     * HOM-11 — a janela de competência não é mais só a data prometida. A consulta
     * traz o SUPERSET das duas datas datáveis (promessa, data efetiva técnica,
     * instante de encerramento); a regra exata continua morando em
     * `Os_compromisso_qualidade::emJanela()`, que é pura e testada. Assim uma
     * promessa cumprida ANTES do dia prometido entra no indicador no dia em que o
     * fato aconteceu, em vez de esperar o calendário alcançar a data prometida —
     * e nenhuma linha entra duas vezes, porque o filtro é um predicado por linha,
     * não a soma de duas consultas.
     *
     * A capacidade diária do calendário não tem qualquer papel aqui: não há LIMIT
     * nem JOIN com `os_compromisso_dias`. Quantos compromissos existem na janela é
     * fato do banco, não do teto operacional.
     *
     * @return list<array<string,mixed>>
     */
    public function compromissosNoPeriodo(?string $de = null, ?string $ate = null): array
    {
        if (! $this->esquemaPronto()) {
            return [];
        }

        $consulta = $this->db->select('*')->from(self::TABELA);
        if ($de !== null || $ate !== null) {
            $limiteSuperior = static function (?string $data): ?string {
                return $data === null ? null : $data . ' 23:59:59';
            };
            $consulta = $consulta->group_start();
            // (1) promessa dentro da janela
            $consulta = $consulta->group_start();
            if ($de !== null) {
                $consulta = $consulta->where('data_comprometida >=', $de);
            }
            if ($ate !== null) {
                $consulta = $consulta->where('data_comprometida <=', $ate);
            }
            $consulta = $consulta->group_end();
            // (2) conclusão técnica dentro da janela
            $consulta = $consulta->or_group_start();
            if ($de !== null) {
                $consulta = $consulta->where('data_efetiva >=', $de);
            }
            if ($ate !== null) {
                $consulta = $consulta->where('data_efetiva <=', $ate);
            }
            $consulta = $consulta->group_end();
            // (3) encerramento do ciclo (renegociação, cancelamento, retirada)
            $consulta = $consulta->or_group_start();
            if ($de !== null) {
                $consulta = $consulta->where('resolvido_em >=', $de . ' 00:00:00');
            }
            if ($ate !== null) {
                $consulta = $consulta->where('resolvido_em <=', $limiteSuperior($ate));
            }
            $consulta = $consulta->group_end();
            $consulta = $consulta->group_end();
        }
        $consulta->order_by('data_comprometida', 'asc')->order_by('id', 'asc');

        return array_map(static fn ($linha): array => (array) $linha, $consulta->get()->result());
    }

    /**
     * Transições reais de status da OS (`os_historico`), na ordem cronológica.
     *
     * HOM-16 §6: a linha do tempo só mostra o que foi registrado. `os_historico` é a
     * tabela onde `Os_model::registrarStatus()` grava o fato, então ler daqui é
     * evidência; inferir a partir do status atual seria fabricar história.
     *
     * @return list<array<string,mixed>>
     */
    public function historicoDeStatus(int $idOs): array
    {
        if ($idOs < 1 || ! is_object($this->db) || ! $this->db->table_exists('os_historico')) {
            return [];
        }
        $linhas = $this->db->select('*')->from('os_historico')
            ->where('os_id', $idOs)->order_by('data_hora', 'asc')->order_by('idHistorico', 'asc')
            ->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /** Última linha de compromisso da OS (qualquer estado) — elo de uma nova etapa. */
    public function ultimaLinhaDaOs(int $idOs): ?array
    {
        if (! $this->esquemaPronto() || $idOs < 1) {
            return null;
        }
        $linha = $this->db->select('*')->from(self::TABELA)
            ->where('os_id', $idOs)->order_by('id', 'desc')->limit(1)->get()->row();

        return $linha === null ? null : (array) $linha;
    }

    /**
     * Linhas da OS em ordem cronológica de criação (corrente completa). Usado pela
     * aba de histórico e pelo contrato de tipo de alteração.
     *
     * @return list<array<string,mixed>>
     */
    public function linhasDaOs(int $idOs): array
    {
        if (! $this->esquemaPronto() || $idOs < 1) {
            return [];
        }
        $linhas = $this->db->select('*')->from(self::TABELA)
            ->where('os_id', $idOs)->order_by('id', 'asc')->get()->result();

        return array_map(static fn ($linha): array => (array) $linha, $linhas);
    }

    /**
     * Motivo registrado na transição que encerrou cada promessa renegociada.
     *
     * O histórico é a fonte canônica: `reservar()` grava o motivo na transição da
     * linha encerrada e a coluna `motivo` do compromisso descreve a promessa
     * CORRENTE (por que aquela data foi aceita), não a renegociação que a
     * substituiu. Ler só a linha de compromisso deixaria o relatório de motivos
     * vazio mesmo com renegociações reais. Uma consulta em lote: o relatório não
     * faz N+1 por compromisso.
     *
     * @param  list<int>  $compromissoIds
     * @return array<int,string> compromisso_id => motivo
     */
    public function motivosRenegociacao(array $compromissoIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $compromissoIds))));
        if ($ids === [] || ! $this->esquemaPronto()) {
            return [];
        }

        $motivos = [];
        $linhas = $this->db->select('compromisso_id, motivo')->from(self::TABELA_HISTORICO)
            ->where('evento', self::EVENTO_RENEGOCIADO)
            ->where_in('compromisso_id', $ids)
            ->order_by('id', 'asc')
            ->get()->result();
        foreach ($linhas as $linha) {
            $texto = trim((string) ($linha->motivo ?? ''));
            if ($texto !== '') {
                // Última transição do compromisso vence: é o encerramento efetivo.
                $motivos[(int) $linha->compromisso_id] = $texto;
            }
        }

        return $motivos;
    }

    /**
     * Instante efetivo do acordo comercial de cada compromisso renegociado.
     *
     * HOM-22/§9: `acordo_cliente` em `os_compromissos` é um retrato do estado atual e
     * não guarda quando o cliente respondeu depois. O fato auditável existe em
     * `os_compromisso_historico` (`confirmacao_cliente`, `recusa_cliente` ou
     * `correcao_de_fato`), vinculado ao id da negociação e com `criado_em` real.
     * A fórmula de qualidade consulta esse último fato decisivo para não reclassificar
     * uma confirmação tardia como tempestiva, e não depende de nova coluna/migration.
     *
     * `renegociado` é a resposta original, registrada no instante da mudança de prazo.
     * Uma atualização posterior só substitui essa resposta quando explicitamente é
     * confirmação, recusa ou correção factual; tentativas sem decisão não a apagam.
     * Se o último fato decisivo for recusa, o retorno não traz timestamp de acordo.
     *
     * @param list<int> $compromissoIds
     * @return array<int,string> commitment_id => YYYY-MM-DD HH:MM:SS (apenas aceite atual)
     */
    public function instantesAcordoCliente(array $compromissoIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $compromissoIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || ! $this->esquemaPronto()) {
            return [];
        }

        $linhas = $this->db->select('compromisso_id, evento, acordo_cliente, criado_em')
            ->from(self::TABELA_HISTORICO)
            ->where_in('compromisso_id', $ids)
            ->where_in('evento', [self::EVENTO_RENEGOCIADO, 'confirmacao_cliente', 'recusa_cliente', 'correcao_de_fato'])
            ->order_by('id', 'asc')
            ->get()->result();

        $estado = [];
        foreach ($linhas as $linha) {
            $id = (int) $linha->compromisso_id;
            $evento = (string) $linha->evento;
            $acordo = $linha->acordo_cliente;
            if ($evento === self::EVENTO_RENEGOCIADO) {
                // A confirmação original pertence ao instante em que o prazo foi
                // mudado. NULL não inventa aceite; 0 é uma recusa/pendência explícita.
                if ($acordo !== null) {
                    $estado[$id] = [
                        'decisao' => 'aceite',
                        'acordo' => (int) $acordo,
                        'quando' => (string) $linha->criado_em,
                    ];
                }
                continue;
            }
            // Só estes eventos mudam a resposta comercial depois do salvamento.
            // Tentativa/ocorrência não entra na seleção, portanto não apaga o aceite.
            if ($evento === 'confirmacao_cliente') {
                $estado[$id] = ['decisao' => 'aceite', 'acordo' => 1, 'quando' => (string) $linha->criado_em];
            } elseif ($evento === 'recusa_cliente') {
                $estado[$id] = ['decisao' => 'recusa', 'acordo' => 0, 'quando' => (string) $linha->criado_em];
            } elseif ($evento === 'correcao_de_fato' && $acordo !== null) {
                $estado[$id] = [
                    'decisao' => (int) $acordo === 1 ? 'aceite' : 'recusa',
                    'acordo' => (int) $acordo,
                    'quando' => (string) $linha->criado_em,
                ];
            }
        }

        $instantes = [];
        foreach ($estado as $id => $fato) {
            if (($fato['decisao'] ?? '') === 'aceite' && (int) ($fato['acordo'] ?? 0) === 1 && (string) $fato['quando'] !== '') {
                $instantes[(int) $id] = (string) $fato['quando'];
            }
        }

        return $instantes;
    }

    /** Quantas linhas ficaram fora da métrica por ausência de autor. */
    public function contarNaoVerificados(): int
    {
        if (! $this->esquemaPronto() || ! $this->colunaExiste('verificado', self::TABELA)) {
            return 0;
        }

        return (int) $this->db->where('verificado', 0)->count_all_results(self::TABELA);
    }

    // -------------------------------------------------------- finalizações ----

    /**
     * Registra o evento de finalização técnica. Retorna sempre a linha vigente:
     * `criado` quando este INSERT criou, `existente` quando a OS já tinha ciclo
     * aberto (idempotência de re-salvamento) e `falha` quando nada foi gravado.
     *
     * A idempotência tem DUAS barreiras de propósito: a leitura do ciclo aberto
     * (dentro da transação do chamador, que já mantém a OS sob `FOR UPDATE`) e a
     * UNIQUE sobre a coluna gerada `os_id_aberta`, que é o árbitro final se algum
     * caminho gravar sem bloquear a OS. `finalizado_em` de um evento existente
     * nunca é sobrescrito: re-salvar uma OS já finalizada não move a data.
     *
     * @param array{os_id:int,compromisso_id?:int|null,finalizado_em:string,origem?:string,status_anterior?:string|null,motivo?:string|null,usuarios_id?:int|null,verificado?:int} $dados
     * @return array{estado:string,linha?:array<string,mixed>,codigo?:string}
     */
    public function registrarFinalizacao(array $dados): array
    {
        if (! $this->finalizacoesProntas() || empty($dados['os_id']) || empty($dados['finalizado_em'])) {
            return ['estado' => 'indisponivel'];
        }
        $idOs = (int) $dados['os_id'];
        $aberta = $this->finalizacaoAberta($idOs);
        if ($aberta !== null) {
            return ['estado' => 'existente', 'linha' => $aberta];
        }

        // Relógio do chamador quando informado: o serviço conhece o instante
        // operacional da OS, e gravar hora de parede ao lado de um `finalizado_em`
        // simulado tornaria o evento ilegível em laboratório e em testes.
        $agora = (string) ($dados['criado_em'] ?? '') !== ''
            ? (string) $dados['criado_em']
            : (new DateTimeImmutable('now', Os_compromisso_prazo::zona()))->format('Y-m-d H:i:s');
        $linha = [
            'os_id' => $idOs,
            'compromisso_id' => isset($dados['compromisso_id']) && (int) $dados['compromisso_id'] > 0 ? (int) $dados['compromisso_id'] : null,
            'finalizado_em' => (string) $dados['finalizado_em'],
            'origem' => in_array((string) ($dados['origem'] ?? ''), ['status', 'api', 'portal', 'legado', 'admin'], true) ? (string) $dados['origem'] : 'status',
            'status_anterior' => isset($dados['status_anterior']) ? mb_substr((string) $dados['status_anterior'], 0, 32) : null,
            'motivo' => isset($dados['motivo']) ? mb_substr(trim((string) $dados['motivo']), 0, 255) : null,
            'usuarios_id' => isset($dados['usuarios_id']) && (int) $dados['usuarios_id'] > 0 ? (int) $dados['usuarios_id'] : null,
            // Autor identificado é o que dá valor probatório ao evento (mesma
            // semântica de `verificado` dos compromissos).
            'verificado' => isset($dados['verificado']) ? (int) $dados['verificado'] : (((int) ($dados['usuarios_id'] ?? 0)) > 0 ? 1 : 0),
            'criado_em' => $agora,
            'encerrado_em' => null,
        ];

        if ($this->db->insert(self::TABELA_FINALIZACOES, $linha) === false) {
            // Corrida: outra conexão abriu o ciclo primeiro. Reler é a resposta,
            // não um erro — o requisito é idempotência, não empilhamento.
            $releitura = $this->finalizacaoAberta($idOs);

            return $releitura !== null ? ['estado' => 'existente', 'linha' => $releitura] : ['estado' => 'falha', 'codigo' => 'falha_gravacao'];
        }
        $criada = $this->finalizacaoAberta($idOs);

        return ['estado' => 'criado', 'linha' => $criada ?? $linha];
    }

    /** Ciclo aberto (ainda não encerrado por reabertura) da OS, ou null. */
    public function finalizacaoAberta(int $idOs): ?array
    {
        if (! $this->finalizacoesProntas() || $idOs < 1) {
            return null;
        }
        $registro = $this->db->where('os_id', $idOs)->where('encerrado_em IS NULL', null, false)
            ->order_by('id', 'desc')->limit(1)->get(self::TABELA_FINALIZACOES)->row();

        return is_object($registro) ? array_map(static fn ($v): mixed => $v, (array) $registro) : null;
    }

    /** @return list<array<string,mixed>> todos os ciclos, do mais antigo ao mais recente. */
    public function finalizacoes(int $idOs, int $limite = 50): array
    {
        if (! $this->finalizacoesProntas() || $idOs < 1) {
            return [];
        }
        $linhas = $this->db->where('os_id', $idOs)->order_by('id', 'asc')
            ->limit(max(1, min($limite, 200)))->get(self::TABELA_FINALIZACOES)->result();

        return array_map(static fn ($l): array => (array) $l, $linhas);
    }

    /**
     * Encerra o ciclo aberto por reabertura legítima: a linha e seu timestamp
     * permanecem consultáveis e as métricas já consolidadas não são reescritas.
     */
    public function encerrarCicloFinalizacao(int $idOs, ?string $agora = null): bool
    {
        if (! $this->finalizacoesProntas() || $idOs < 1) {
            return false;
        }
        $agora = (string) ($agora ?? '') !== ''
            ? $agora
            : (new DateTimeImmutable('now', Os_compromisso_prazo::zona()))->format('Y-m-d H:i:s');

        return $this->db->where('os_id', $idOs)->where('encerrado_em IS NULL', null, false)
            ->update(self::TABELA_FINALIZACOES, ['encerrado_em' => $agora]) !== false;
    }

    /**
     * Finalização técnica em lote para a listagem/tela: a mais recente por OS
     * (ciclo aberto tem prioridade), sem N+1.
     *
     * @param list<int> $idsOs
     * @return array<int,array<string,mixed>>
     */
    public function finalizacoesPorOsLote(array $idsOs): array
    {
        $saida = [];
        if (! $this->finalizacoesProntas() || $idsOs === []) {
            return $saida;
        }
        $ids = array_values(array_filter(array_map('intval', $idsOs), static fn (int $v): bool => $v > 0));
        if ($ids === []) {
            return $saida;
        }
        $this->db->where_in('os_id', $ids)->order_by('id', 'asc');
        foreach ($this->db->get(self::TABELA_FINALIZACOES)->result() as $registro) {
            $linha = (array) $registro;
            // Ordem ascendente: o ciclo com maior id é o corrente. Isso é
            // suficiente porque a UNIQUE `uq_os_finalizacao_aberta` só admite um
            // ciclo aberto — depois de reabertura, o ciclo anterior fica com
            // `encerrado_em` e o novo sempre tem id maior.
            $saida[(int) $linha['os_id']] = $linha;
        }

        return $saida;
    }

    /**
     * OS finalizadas sem retirada física registrada: acompanhamento separado da
     * agenda técnica (não ocupam vaga; não penalizam o técnico).
     *
     * @return list<object>
     */
    public function aguardandoRetirada(int $limite = 50): array
    {
        if (! $this->esquemaPronto() || ! $this->colunaExiste('dataEntrega', 'os')) {
            return [];
        }

        $limit = max(1, min($limite, 200));

        // OPS-06 / T40: somente OS com conclusão técnica ('Finalizado') ainda não entregues
        // aguardam retirada. Um equipamento Finalizado e entregue mantém status Finalizado,
        // mas NÃO aparece aqui; uma OS Em Andamento faturada antecipadamente NÃO entra aqui.
        $selectCols = ['os.idOs', 'os.status', 'os.dataFinal', 'os.dataEntrega', 'os.urgente', 'clientes.nomeCliente'];
        if ($this->colunaExiste('status_legado_original', 'os')) {
            $selectCols[] = 'os.status_legado_original';
        }
        $consulta = $this->db->select(implode(', ', $selectCols))
            ->from('os')
            ->join('clientes', 'clientes.idClientes = os.clientes_id', 'left')
            ->where('os.status', 'Finalizado')
            ->where('os.dataEntrega IS NULL', null, false);
        if ($this->colunaExiste('entrega_legado', 'os')) {
            $consulta = $consulta->where('os.entrega_legado', 0);
        }
        if ($this->colunaExiste('revisao_status_pendente', 'os')) {
            $consulta = $consulta->where('os.revisao_status_pendente', 0);
        }

        return $consulta
            ->order_by('os.idOs', 'asc')
            ->limit($limit)
            ->get()->result();
    }
}
