<?php

if (! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

class Os extends MY_Controller
{
    /**
     * Filtros da listagem, na query string (listagemFiltros()).
     *
     * `status` aceita os atalhos de grupo (andamento, orcamento, revisao) e os
     * 7 status operacionais definitivos. Faturado e Entregue continuam aceitos
     * apenas como LEITURA de histórico, enquanto existirem OS legadas ainda não
     * regularizadas — nunca como atribuição. Negociação e Aprovado foram
     * removidos da lista operacional definitiva e não são aceitos aqui.
     */
    public const FILTROS = [
        'pesquisa' => 'texto',
        'status' => ['andamento', 'orcamento', 'revisao', 'Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças', 'Finalizado', 'Cancelado', 'Sem Conserto', 'Faturado', 'Entregue'],
        'entrega' => ['entregues', 'nao_entregues'],
        'faturamento' => ['faturados', 'sem_faturamento'],
        'de' => 'texto',
        'ate' => 'texto',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->load->helper(['form', 'os', 'clientes', 'painel', 'status']);
        $this->load->model('os_model');
        $this->load->model('equipamentos_model');
        $this->load->library('email');
        require_once APPPATH . 'libraries/Email_queue_policy.php';
        $this->data['menuOs'] = 'OS';
    }

    /**
     * No GET o CI_Input::post() devolve um array vazio. Para a tela de edição,
     * array vazio não é POST inválido: é ausência de POST e deve hidratar a OS.
     */
    private function postDoFormulario(): ?array
    {
        return osPostParaFormulario($this->input->post());
    }

    /**
     * Um valor de ?status= pode ser usado como FILTRO (leitura) da listagem de OS?
     *
     * Aceita os 7 status operacionais definitivos e, enquanto existirem OS
     * legadas ainda não regularizadas, também Faturado/Entregue — puramente
     * como leitura de histórico, nunca como atribuição. Um status operacional
     * removido (Negociação/Aprovado) só é aceito como filtro se REALMENTE
     * existir registro com esse status no banco, para que nenhuma OS real fique
     * inalcançável por filtro; hoje não há nenhum registro assim, então esses
     * valores são simplesmente ignorados.
     */
    private function statusAceitoComoFiltro(string $status): bool
    {
        if (osStatusOperacionalValido($status) || osStatusLegadoNaoOperacional($status)) {
            return true;
        }
        if (! osStatusRemovidoNaoAtribuivel($status)) {
            return false;
        }

        return $this->db->where('status', $status)->count_all_results('os') > 0;
    }

    /**
     * Causa efetiva do conflito, num vocabulário que a view sabe nomear. Antes
     * deste mapeamento o `motivo` vinha do calendário (`fim_de_semana`, vazio) e a
     * view caía no rótulo de capacidade: o screenshot do proprietário mostrava
     * "As vagas deste dia foram preenchidas" para uma recusa que era, na verdade,
     * data passada/fim de semana. Nunca inventar motivo: cada código tem frase própria.
     *
     * @param array<string,mixed>|null $situacao
     */
    private function motivoDoConflito(string $codigo, ?array $situacao): string
    {
        $motivoCalendario = (string) ($situacao['motivo'] ?? '');
        if ($codigo === 'data_passada') {
            return 'data_passada';
        }
        if ($codigo === 'sem_capacidade') {
            return 'sem_capacidade';
        }
        if ($codigo === 'capacidade_invalida') {
            return 'cobertura_insuficiente';
        }
        if (in_array($codigo, ['dia_feriado', 'dia_fechado', 'dia_folga', 'dia_nao_util'], true)) {
            return $codigo;
        }
        if (in_array($motivoCalendario, ['feriado', 'fechamento', 'folga_declarada', 'fim_de_semana', 'nao_util'], true)) {
            return 'dia_nao_util';
        }

        return $motivoCalendario !== '' ? $motivoCalendario : 'sem_capacidade';
    }

    /**
     * Conflito de disponibilidade vindo do serviço (a vaga do dia se esgotou ou o
     * dia deixou de ser útil durante o preenchimento). Guarda o essencial para a
     * view abrir o modal com o calendário do mês certo: a data recusada, o motivo
     * e a sugestão calculada no MESMO serviço. Não reserva nada, não muda data e
     * não limpa POST — a preservação dos dados vem do re-render comum do
     * formulário, e o próximo envio revalida no servidor.
     *
     * @param array<string,mixed> $resultado saída de criarOsComCompromisso/garantirCompromisso/renegociar
     */
    private function registrarConflitoDeAgenda(array $resultado, ?string $dataTentada): void
    {
        $codigo = (string) ($resultado['codigo'] ?? '');
        if (! in_array($codigo, ['sem_capacidade', 'dia_feriado', 'dia_fechado', 'dia_folga', 'dia_nao_util', 'conflito_agenda', 'data_passada', 'urgencia_necessaria', 'capacidade_invalida'], true)) {
            return;
        }
        $situacao = is_array($resultado['situacao'] ?? null) ? $resultado['situacao'] : (is_array($resultado['disponibilidade']['situacao'] ?? null) ? $resultado['disponibilidade']['situacao'] : null);
        $sugestao = is_array($resultado['sugestao'] ?? null) ? $resultado['sugestao'] : (is_array($resultado['disponibilidade']['sugestao'] ?? null) ? $resultado['disponibilidade']['sugestao'] : null);

        $this->data['conflito_disponibilidade'] = [
            'codigo' => $codigo,
            'data' => $dataTentada ?: (string) ($resultado['disponibilidade']['data'] ?? ''),
            'mensagem' => (string) ($resultado['mensagem'] ?? ''),
            'motivo' => $this->motivoDoConflito($codigo, $situacao),
            'feriado_nome' => $situacao['nome'] ?? null,
            'sugestao' => (string) ($sugestao['data'] ?? ''),
            'sugestao_com_vaga' => (bool) ($sugestao['com_vaga'] ?? false),
            'disponibilidade' => is_array($resultado['disponibilidade'] ?? null) ? $resultado['disponibilidade'] : null,
            'url_calendario' => site_url('mapos/calendarioDisponibilidade'),
        ];
    }

    /**
     * O formulário v5 usa input type=date (AAAA-MM-DD). A conversão antiga
     * esperava barras e podia gravar uma data corrompida ao editar.
     *
     * `dataFinal` deixou de ser campo do operador: a fonte do compromisso é a
     * promessa canônica (`os_compromissos.data_comprometida`). Por isso a data
     * legada NÃO é mais lida do POST nem regravada pelo formulário — continuar
     * escrevendo-a a partir de um campo ausente zeraria a referência histórica de
     * toda OS editada. O que o formulário decide hoje é apenas a data inicial.
     */
    private function datasDoFormulario(): ?array
    {
        $dataInicial = osDataParaBanco($this->input->post('dataInicial'));
        if ($dataInicial === null) {
            return null;
        }

        return ['dataInicial' => $dataInicial, 'dataFinal' => null];
    }

    /** Data prometida vem de um campo próprio; dataFinal continua sendo previsão comercial legada. */
    private function normalizarDataPrometidaPost(): ?string
    {
        $valor = $this->input->post('dataPrometida');
        if (! is_scalar($valor) || trim((string) $valor) === '') {
            return null;
        }

        return osDataParaBanco((string) $valor);
    }

    private function gerarTokenCriacaoOs()
    {
        $token = bin2hex(random_bytes(16));
        $this->session->set_userdata('os_create_token', $token);

        return $token;
    }

    private function obterTokenCriacaoOs()
    {
        $token = (string) $this->session->userdata('os_create_token');

        if ($token === '') {
            return $this->gerarTokenCriacaoOs();
        }

        return $token;
    }

    private function validarTokenCriacaoOs($tokenRecebido)
    {
        $tokenSessao = (string) $this->session->userdata('os_create_token');

        if ($tokenSessao === '' || $tokenRecebido === '') {
            return false;
        }

        return hash_equals($tokenSessao, $tokenRecebido);
    }

    private function consumirTokenCriacaoOs()
    {
        $this->session->unset_userdata('os_create_token');
    }

    private function equipamentoFromPost()
    {
        $tipo = $this->input->post('equipamento_tipo');
        if ($tipo === null) {
            $tipo = $this->input->post('equipamento');
        }

        return [
            'equipamento' => trim((string) $tipo),
            'marca' => trim((string) $this->input->post('equipamento_marca')),
            'modelo' => trim((string) $this->input->post('equipamento_modelo')),
            'num_serie' => trim((string) $this->input->post('equipamento_num_serie')),
        ];
    }

    private function equipamentoValoresDoFormulario($equipamento = null)
    {
        if ($this->input->method(true) === 'POST') {
            $dados = $this->equipamentoFromPost();

            return [
                'id' => is_numeric($this->input->post('equipamento_id')) ? (int) $this->input->post('equipamento_id') : 0,
                'equipamento' => $dados['equipamento'],
                'marca' => $dados['marca'],
                'modelo' => $dados['modelo'],
                'num_serie' => $dados['num_serie'],
            ];
        }

        return [
            'id' => (int) ($equipamento->idEquipamentos ?? 0),
            'equipamento' => (string) ($equipamento->equipamento ?? ''),
            'marca' => (string) ($equipamento->marca_nome ?? ''),
            'modelo' => (string) ($equipamento->modelo ?? ''),
            'num_serie' => (string) ($equipamento->num_serie ?? ''),
        ];
    }

    private function equipamentoSelecionadoFromPost()
    {
        $equipamentoId = $this->input->post('equipamento_id');

        return is_numeric($equipamentoId) ? (int) $equipamentoId : null;
    }

    private function equipamentoDadosBatemSelecionado(array $equipamentoData, $equipamentoSelecionado)
    {
        if (! $equipamentoSelecionado) {
            return false;
        }

        $postNormalizado = $this->os_model->normalizarEquipamentoDados($equipamentoData);
        $selecionadoNormalizado = $this->os_model->normalizarEquipamentoDados([
            'equipamento' => $equipamentoSelecionado->equipamento ?? '',
            'marca' => $equipamentoSelecionado->marca_nome ?? '',
            'modelo' => $equipamentoSelecionado->modelo ?? '',
            'num_serie' => $equipamentoSelecionado->num_serie ?? '',
        ]);

        return $postNormalizado == $selecionadoNormalizado;
    }

    private function salvarOuVincularEquipamentoOs($osId, $clienteId, array $equipamentoData, $equipamentoSelecionado = null, $equipamentoAtual = null, $serialInternoSugerido = false)
    {
        if ($equipamentoSelecionado) {
            if ($this->equipamentoDadosBatemSelecionado($equipamentoData, $equipamentoSelecionado)) {
                return $this->os_model->vincularEquipamentoOsExistente($osId, $equipamentoSelecionado->idEquipamentos);
            }

            return $this->os_model->salvarEquipamentoOs($osId, $clienteId, $equipamentoData, $equipamentoSelecionado, $serialInternoSugerido);
        }

        if ($this->hasEquipamentoData($equipamentoData) || ! $equipamentoAtual) {
            return $this->os_model->salvarEquipamentoOs($osId, $clienteId, $equipamentoData, $equipamentoAtual, $serialInternoSugerido);
        }

        if ($equipamentoAtual) {
            return $this->os_model->removerEquipamentoOs($osId);
        }

        return true;
    }

    private function hasEquipamentoData(array $dados)
    {
        foreach ($dados as $valor) {
            if (trim((string) $valor) !== '') {
                return true;
            }
        }

        return false;
    }

    private function resumirTextoHistorico($texto, $limite = 140)
    {
        $texto = trim(preg_replace('/\s+/', ' ', strip_tags((string) $texto)));

        if ($texto === '') {
            return '-';
        }

        if (function_exists('mb_strlen') && mb_strlen($texto, 'UTF-8') > $limite) {
            return mb_substr($texto, 0, $limite, 'UTF-8') . '...';
        }

        if (strlen($texto) > $limite) {
            return substr($texto, 0, $limite) . '...';
        }

        return $texto;
    }

    private function formatarHistoricoSerialItem($row)
    {
        $equipamento = trim(implode(' ', array_filter([
            $row->tipo ?? '',
            $row->marca ?? '',
            $row->modelo ?? '',
        ])));

        return [
            'idOs' => (int) ($row->idOs ?? 0),
            'cliente' => $row->cliente ?? '',
            'dataInicial' => ! empty($row->dataInicial) ? date('d/m/Y', strtotime($row->dataInicial)) : '',
            'dataFinal' => ! empty($row->dataFinal) ? date('d/m/Y', strtotime($row->dataFinal)) : '',
            'status' => $row->status ?? '',
            'garantia' => isset($row->garantia) ? (int) $row->garantia : 0,
            'garantiaDias' => isset($row->garantia) ? (int) $row->garantia : 0,
            'vencimentoGarantia' => $row->vencimento_garantia ?? null,
            'vencimentoGarantiaGeral' => isset($row->vencimentoGarantiaGeral) ? (string) $row->vencimentoGarantiaGeral : null,
            'vencimentoGarantiaGeralBr' => isset($row->vencimentoGarantiaGeral) ? date('d/m/Y', strtotime((string) $row->vencimentoGarantiaGeral)) : null,
            'situacaoGarantia' => $row->situacao_garantia ?? 'Indefinido',
            'garantiaStatus' => $row->garantia_status ?? null,
            'garantiaModelo' => (string) ($row->garantia_modelo ?? ''),
            'itensGarantia' => isset($row->itensGarantia) && is_array($row->itensGarantia) ? array_values($row->itensGarantia) : [],
            'descricaoProduto' => $this->resumirTextoHistorico($row->descricaoProduto ?? '', 140),
            'defeito' => $this->resumirTextoHistorico($row->defeito ?? '', 140),
            'laudoTecnico' => $this->resumirTextoHistorico($row->laudoTecnico ?? '', 140),
            'observacoes' => $this->resumirTextoHistorico($row->observacoes ?? '', 140),
            'equipamento' => $equipamento !== '' ? $equipamento : 'Não informado',
            'marca' => $row->marca ?? '',
            'modelo' => $row->modelo ?? '',
            'num_serie' => $row->num_serie ?? '',
            'urlVisualizarOs' => site_url('os/visualizar/' . (int) ($row->idOs ?? 0)),
        ];
    }

    public function equipamentosCliente($idCliente = null)
    {
        $this->output->set_content_type('application/json');

        if ($idCliente === null || ! is_numeric($idCliente)) {
            echo json_encode(['equipamentos' => []]);
            return;
        }

        $equipamentos = $this->os_model->getEquipamentosCliente((int) $idCliente);
        echo json_encode(['equipamentos' => $equipamentos]);
    }

    public function index()
    {
        $this->gerenciar();
    }

    public function gerenciar()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        $normalizarData = static function ($valor): ?string {
            $valor = trim((string) $valor);
            if ($valor === '') {
                return null;
            }

            $iso = dataIsoParaYmd($valor);
            if ($iso !== null) {
                return $iso;
            }

            $data = DateTime::createFromFormat('d/m/Y', $valor);

            return $data instanceof DateTime ? $data->format('Y-m-d') : null;
        };

        $pesquisa = is_scalar($this->input->get('pesquisa')) ? trim((string) $this->input->get('pesquisa')) : '';
        $status = is_scalar($this->input->get('status')) ? trim((string) $this->input->get('status')) : '';
        $entrega = is_scalar($this->input->get('entrega')) ? trim((string) $this->input->get('entrega')) : '';
        $faturamento = is_scalar($this->input->get('faturamento')) ? trim((string) $this->input->get('faturamento')) : '';
        $revisao = is_scalar($this->input->get('revisao')) ? trim((string) $this->input->get('revisao')) : '';
        $de = $normalizarData($this->input->get('de') ?: $this->input->get('data'));
        $ate = $normalizarData($this->input->get('ate') ?: $this->input->get('data2'));
        $filtros = [];
        $where_array = [];

        if ($pesquisa !== '') {
            $filtros['pesquisa'] = $pesquisa;
            $where_array['pesquisa'] = $pesquisa;
        }
        if ($status !== '' && $this->statusAceitoComoFiltro($status)) {
            $filtros['status'] = $status;
            $where_array['status'] = [$status];
        }
        if (in_array($entrega, ['entregues', 'nao_entregues'], true)) {
            $filtros['entrega'] = $entrega;
            $where_array['entrega'] = $entrega;
        }
        if (in_array($faturamento, ['faturados', 'sem_faturamento'], true)) {
            $filtros['faturamento'] = $faturamento;
            $where_array['faturamento'] = $faturamento;
        }
        if ($revisao === 'pendente' || $status === 'revisao') {
            $filtros['revisao'] = 'pendente';
            $where_array['revisao_pendente'] = true;
            if ($status === 'revisao') {
                unset($filtros['status'], $where_array['status']);
            }
        }
        if ($de !== null) {
            $filtros['de'] = $de;
            $where_array['de'] = $de;
        }
        if ($ate !== null) {
            $filtros['ate'] = $ate;
            $where_array['ate'] = $ate;
        }

        $statusVisiveis = osStatusVisiveis($this->data['configuration']['os_status_list'] ?? null);
        $semFiltroDeStatus = $pesquisa === '' && $status === '' && $revisao === '' && $entrega === '' && $faturamento === '';
        if ($semFiltroDeStatus && $statusVisiveis !== null) {
            // OS legadas indeterminadas em revisão continuam visíveis na listagem geral (OPS-05).
            if ($this->db->field_exists('revisao_status_pendente', 'os')) {
                $where_array['status_ou_revisao'] = $statusVisiveis;
            } else {
                $where_array['status'] = $statusVisiveis;
            }
        }

        $total = $this->os_model->countOs($where_array);
        $offset = max(0, (int) $this->uri->segment(3));
        $this->data['configuration']['total_rows'] = $total;
        $this->data['results'] = $this->os_model->getOs(
            'os',
            'os.*,
            COALESCE((SELECT SUM(produtos_os.preco * produtos_os.quantidade ) FROM produtos_os WHERE produtos_os.os_id = os.idOs), 0) totalProdutos,
            COALESCE((SELECT SUM(servicos_os.preco * servicos_os.quantidade ) FROM servicos_os WHERE servicos_os.os_id = os.idOs), 0) totalServicos,
            COALESCE((SELECT SUM(CAST(produtos_os.custo_total AS DECIMAL(20,4))) FROM produtos_os WHERE produtos_os.os_id = os.idOs), 0) custo_componentes,
            (SELECT equipamentos.equipamento FROM equipamentos_os JOIN equipamentos ON equipamentos.idEquipamentos = equipamentos_os.equipamentos_id WHERE equipamentos_os.os_id = os.idOs LIMIT 1) equipamento_tipo,
            (SELECT equipamentos.modelo FROM equipamentos_os JOIN equipamentos ON equipamentos.idEquipamentos = equipamentos_os.equipamentos_id WHERE equipamentos_os.os_id = os.idOs LIMIT 1) equipamento_modelo,
            (SELECT marcas.marca FROM equipamentos_os JOIN equipamentos ON equipamentos.idEquipamentos = equipamentos_os.equipamentos_id JOIN marcas ON marcas.idMarcas = equipamentos.marcas_id WHERE equipamentos_os.os_id = os.idOs LIMIT 1) equipamento_marca,
            COALESCE((SELECT SUM(IF(l.valor_desconto = 0, l.valor, l.valor_desconto)) FROM lancamentos l WHERE l.tipo = \'receita\' AND l.descricao = CONCAT(\'Fatura de OS Nº: \', os.idOs)), 0) valor_faturado_real,
            (SELECT MAX(DATE_ADD(os.dataEntrega, INTERVAL p.garantia_dias_snapshot DAY)) FROM produtos_os p WHERE p.os_id = os.idOs AND p.garantia_dias_snapshot > 0 AND os.dataEntrega IS NOT NULL) vencimento_produtos,
            (SELECT MAX(DATE_ADD(os.dataEntrega, INTERVAL s.garantia_dias_snapshot DAY)) FROM servicos_os s WHERE s.os_id = os.idOs AND s.garantia_dias_snapshot > 0 AND os.dataEntrega IS NOT NULL) vencimento_servicos',
            $where_array,
            (int) $this->data['configuration']['per_page'],
            $offset
        );

        // Calcula em centavos para evitar erros binários de ponto flutuante.
        $paraCentavos = static function ($valor) {
            return (int) round((float) $valor * 100, 0, PHP_ROUND_HALF_UP);
        };

        // Promessa canônica em lote (uma consulta, não um SELECT por OS): a coluna
        // "Data prometida" da listagem vem de `os_compromissos`, não de `dataFinal`.
        // Sem schema de compromissos o mapa fica vazio e a view cai na referência
        // legado — degradação explícita, nunca 500.
        $promessas = [];
        if ($this->data['results'] !== []) {
            require_once APPPATH . 'models/Os_compromisso_model.php';
            $modeloCompromisso = new Os_compromisso_model(['db' => $this->db]);
            $promessas = $modeloCompromisso->promessaVigentePorOsLote(
                array_map(static fn ($os): int => (int) $os->idOs, $this->data['results'])
            );
        }

        foreach ($this->data['results'] as $resultado) {
            $valorBrutoCentavos = $paraCentavos($resultado->totalProdutos) + $paraCentavos($resultado->totalServicos);
            $valorFinalRegistradoCentavos = $paraCentavos($resultado->valor_desconto);
            $descontoAplicadoCentavos = $paraCentavos($resultado->desconto);
            $valorBaseCentavos = $descontoAplicadoCentavos > 0 ? $valorFinalRegistradoCentavos : $valorBrutoCentavos;
            $custoComponentesCentavos = $paraCentavos($resultado->custo_componentes);
            $resultado->total = (float) $resultado->totalProdutos + (float) $resultado->totalServicos;
            $resultado->valorLiquido = ($valorBaseCentavos - $custoComponentesCentavos) / 100;
            $resultado->vtFaturado = (float) ($resultado->valor_faturado_real ?? 0);
            // Promessa canônica da linha: a view lê `compromisso_vigente` e deriva a
            // data exibida. `dataFinal` continua no objeto apenas como referência
            // legado de compatibilidade (garantia histórica), não como fonte.
            $resultado->compromisso_vigente = $promessas[(int) $resultado->idOs] ?? null;

            // vencimento geral por item para listagem
            $vencP = ($resultado->vencimento_produtos ?? null);
            $vencS = ($resultado->vencimento_servicos ?? null);
            $resultado->vencimento_geral = garantiaMaiorData($vencP !== null ? substr((string) $vencP, 0, 10) : null, $vencS !== null ? substr((string) $vencS, 0, 10) : null);
        }

        // HOM-15: a listagem precisa da data operacional do servidor para distinguir
        // urgência de atraso na célula "Data Prometida". O relógio do navegador não
        // serve: fuso diferente faria "hoje" significar duas coisas na mesma tela.
        require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
        $this->data['hoje'] = (new DateTimeImmutable('now', Os_compromisso_prazo::zona()))->format('Y-m-d');
        $this->data['filtros'] = $filtros;
        $this->data['total'] = $total;
        $this->data['status_ocultos'] = $semFiltroDeStatus && $statusVisiveis !== null
            && array_diff(OS_STATUS_OPERACIONAIS_IDS, $statusVisiveis) !== [];
        $this->data['pendentes_revisao_status'] = $this->os_model->countPendentesRevisaoStatus();
        $paginaBase = (string) (parse_url(site_url('os/gerenciar'), PHP_URL_PATH) ?: '/index.php/os/gerenciar');
        $this->data['paginacao'] = $this->paginacao($paginaBase, $total, $offset, null, $filtros);
        $this->data['pode'] = [
            'adicionar' => $this->permite('aOs'),
            'editar' => $this->permite('eOs'),
            'excluir' => $this->permite('dOs'),
        ];
        $this->data['controle_editos'] = ($this->data['configuration']['control_editos'] ?? '0') === '1';
        if ($this->data['pode']['adicionar']) {
            $this->data['topbar_acao'] = ['label' => 'Nova OS', 'icon' => 'plus', 'href' => site_url('os/adicionar')];
        }

        $this->data['texto_de_notificacao'] = $this->data['configuration']['notifica_whats'];
        $this->load->model('mapos_model');
        $this->data['emitente'] = $this->mapos_model->getEmitente();
        $this->data['view'] = 'os/os';

        return $this->layout();
    }

    public function adicionar()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'aOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para adicionar O.S.');
            redirect(base_url());
        }

        $this->load->library('form_validation');
        $this->data['custom_error'] = '';
        $this->data['equipamento'] = null;
        $this->data['serialInternoSugerido'] = $this->os_model->getProximoSerialInternoEstimado();
        $this->load->library('Os_compromisso_service');
        $compromissoService = new Os_compromisso_service(['db' => $this->db]);
        $sugestaoPromessa = $compromissoService->sugerirData();
        $this->data['data_prometida_sugerida'] = $sugestaoPromessa['data'] ?? null;
        $this->data['os_create_token'] = $this->obterTokenCriacaoOs();

        if ($this->input->method(true) === 'POST') {
            $tokenRecebido = (string) $this->input->post('os_create_token');

            if (! $this->validarTokenCriacaoOs($tokenRecebido)) {
                $this->consumirTokenCriacaoOs();
                $this->session->set_flashdata('error', 'A solicitação da OS já foi processada ou expirou. Reabra a tela para criar uma nova OS.');
                redirect(site_url('os/adicionar'));
            }
        }

        $statusAdicionarPostado = trim((string) $this->input->post('status'));
        $statusAdicionarInvalido = $this->input->post('status') !== null && ! osStatusOperacionalValido($statusAdicionarPostado);
        $postFormulario = $this->postDoFormulario();
        $datasPostadas = $postFormulario !== null ? $this->datasDoFormulario() : null;
        $datasInvalidas = $postFormulario !== null && $datasPostadas === null;
        if ($postFormulario === null || $this->form_validation->run('os') == false || $datasInvalidas || $statusAdicionarInvalido) {
            $errosValidacao = (string) validation_errors();
            $erroStatusAdd = $statusAdicionarInvalido
                ? '<p>' . osMensagemStatusNaoAtribuivel($statusAdicionarPostado) . '</p>'
                : '';
            $this->data['custom_error'] = ($errosValidacao !== '' || $erroStatusAdd !== '')
                ? '<div class="form_error">' . $errosValidacao . $erroStatusAdd . '</div>'
                : ($datasInvalidas ? '<div class="form_error"><p>Informe um intervalo de datas válido para a OS.</p></div>' : false);
            if ($statusAdicionarInvalido) {
                $this->data['erros']['status'] = 'Escolha um dos 7 status operacionais válidos da lista.';
            }
        } else {
            $dataInicial = $datasPostadas['dataInicial'];
            $dataFinal = $datasPostadas['dataFinal'];
            $termoGarantiaId = $this->input->post('garantias_id') ?: null;
            $equipamentoData = $this->equipamentoFromPost();
            $clienteId = $this->input->post('clientes_id');
            $equipamentoSelecionadoId = $this->equipamentoSelecionadoFromPost();
            $equipamentoSelecionado = $equipamentoSelecionadoId ? $this->os_model->getEquipamentoByIdAndCliente($equipamentoSelecionadoId, $clienteId) : null;
            $serialInternoSugerido = $this->input->post('serial_interno_sugerido') === '1';

            // Seleção inconsistente é erro dito ao operador, não situação para silenciar:
            // o POST trouxe equipamento_id que não pertence ao cliente informado. A
            // leitura antiga simplesmente descartava a seleção e a OS nascia sem
            // equipamento — o efeito que o proprietário viu na listagem.
            if ($equipamentoSelecionadoId !== null && $equipamentoSelecionadoId > 0 && $equipamentoSelecionado === null) {
                $this->data['custom_error'] = '<div class="form_error"><p>' . html_escape('O equipamento selecionado não pertence a este cliente (ou foi removido). Reescolha o equipamento ou informe os dados de um novo; nada foi salvo.') . '</p></div>';
            }

            $data = [
                'dataInicial' => $dataInicial,
                'clientes_id' => $clienteId,
                'usuarios_id' => $this->input->post('usuarios_id'),
                'dataPrometida' => $this->normalizarDataPrometidaPost(),
                'urgente' => $this->input->post('urgente') ? 1 : 0,
                'garantia' => set_value('garantia'),
                'garantias_id' => $termoGarantiaId,
                'descricaoProduto' => $this->input->post('descricaoProduto'),
                'defeito' => $this->input->post('defeito'),
                'status' => set_value('status'),
                'observacoes' => $this->input->post('observacoes'),
                'laudoTecnico' => $this->input->post('laudoTecnico'),
                'faturado' => 0,
                'garantia_modelo' => 'por_item',
                'garantia_retorno' => $this->input->post('garantia_retorno') ? 1 : 0,
                'garantia_origem_os_id' => is_numeric($this->input->post('garantia_origem_os_id')) ? (int) $this->input->post('garantia_origem_os_id') : null,
            ];
            $data = $this->os_model->dadosDaTransicaoDeEntrega($data, (object) [
                'status' => null,
                'dataEntrega' => null,
            ]);

            $this->load->library('Os_compromisso_service');
            $compromissoService = new Os_compromisso_service(['db' => $this->db]);
            $promessaPostada = $this->normalizarDataPrometidaPost();
            $promessaBruta = $this->input->post('dataPrometida');
            if ($promessaBruta !== null && trim((string) $promessaBruta) !== '' && $promessaPostada === null) {
                $this->data['custom_error'] = '<div class="form_error"><p>A data prometida está inválida. Use o seletor de data (AAAA-MM-DD).</p></div>';
            }
            $sugestaoPromessa = $compromissoService->sugerirData();
            $dataPrometida = $promessaPostada ?? ($sugestaoPromessa['data'] ?? null);
            if ($this->data['custom_error'] !== '') {
                $dataPrometida = null;
            }
            if ($this->data['custom_error'] === '' && $dataPrometida !== null) {
                // Unidade C: o equipamento passa a ser gravado dentro da MESMA transação
                // de OS+promessa. Antes ele vinha depois do commit, então uma falha nessa
                // etapa deixava OS e vaga persistidas sem equipamento (ou com o default
                // 'Não informado' + serial interno) — o padrão das OS 1293/1295.
                // criarOsComCompromisso() já aceita $posInsercao exatamente para isso, e o
                // CI3 aninha transações por contador: trans_start/trans_complete internos
                // não confirmam nada por conta própria.
                $erroEquipamento = null;
                $criada = $compromissoService->criarOsComCompromisso($data, [
                    'data' => $dataPrometida,
                    'etapa' => 'diagnostico',
                    'urgente' => (int) ($data['urgente'] ?? 0) === 1,
                    'usuarios_id' => (int) $data['usuarios_id'],
                ], function (int $idOs) use ($clienteId, $equipamentoData, $equipamentoSelecionado, $serialInternoSugerido, &$erroEquipamento): bool {
                    $resultado = $this->salvarOuVincularEquipamentoOs($idOs, $clienteId, $equipamentoData, $equipamentoSelecionado, null, $serialInternoSugerido);
                    if ($resultado === false) {
                        $erroEquipamento = 'Não foi possível salvar o equipamento da OS. Nada foi gravado: confira os dados do equipamento e salve novamente.';

                        return false;
                    }

                    return true;
                });
                if (! ($criada['ok'] ?? false)) {
                    $mensagemRecusa = $erroEquipamento ?: (string) ($criada['mensagem'] ?? 'Não foi possível reservar a data prometida.');
                    $this->data['custom_error'] = '<div class="form_error"><p>' . html_escape($mensagemRecusa) . '</p></div>';
                    // Conflito de agenda abre o calendário com a causa; falha de
                    // gravação do equipamento não abre: seria motivo inventado.
                    $this->registrarConflitoDeAgenda($criada, $dataPrometida);
                }
            } elseif ($this->data['custom_error'] === '') {
                $this->data['custom_error'] = '<div class="form_error"><p>Não foi possível calcular a primeira data prometida. Revise a capacidade diária.</p></div>';
            }

            if (isset($criada) && ($criada['ok'] ?? false) && is_numeric($id = $criada['os_id'] ?? null)) {
                // Vínculo do equipamento já persistido dentro da transação da criação
                // (callback acima). Repeti-lo aqui regravaria o cadastro e reabriria a
                // janela de inconsistência que a Unidade C fecha.
                $this->consumirTokenCriacaoOs();

                // Criação inicial não é uma mudança de status já persistida: sem aviso automático.
                $this->session->set_flashdata('success', 'OS adicionada com sucesso; promessa técnica inicial registrada.');
                log_info('Adicionou uma OS. ID: ' . $id);
                redirect(site_url('os/editar/') . $id);
            } else {
                $this->data['custom_error'] = $this->data['custom_error'] ?: '<div class="alert">Ocorreu um erro.</div>';
            }
        }

        $this->data['os'] = null;
        $this->data['conflito_disponibilidade'] = $this->data['conflito_disponibilidade'] ?? null;
        // §9 no navegador: o input precisa do dia operacional do servidor (não do
        // relógio do cliente) e da promessa vigente, para aplicar o `min` correto e
        // permitir salvar uma OS cuja promessa já venceu sem deslocá-la.
        $this->data['hoje_operacional'] = $compromissoService->hoje();
        $this->data['promessa_vigente'] = null;
        $this->data['valores'] = osValoresDoFormulario(
            $this->postDoFormulario(),
            null,
            [
                'tecnico' => (string) $this->session->userdata('nome_admin'),
                'usuarios_id' => (string) $this->session->userdata('id_admin'),
                'status' => 'Aberto',
                'dataInicial' => date('Y-m-d'),
            ]
        );
        $this->data['erros'] = $this->form_validation->error_array();
        if ($this->data['custom_error'] && empty($this->data['erros'])) {
            $this->data['erros']['_geral'] = strip_tags($this->data['custom_error']);
        }
        $this->data['pode'] = [
            'ver_os' => $this->permite('vOs'),
            'cadastrar_cliente' => $this->permite('aCliente'),
        ];
        $this->data['equipamento_valores'] = $this->equipamentoValoresDoFormulario(null);
        $this->data['formatados'] = [];
        $this->data['view'] = 'os/formulario';

        return $this->layout();
    }

    public function editar()
    {
        if (! $this->uri->segment(3) || ! is_numeric($this->uri->segment(3)) || ! $this->os_model->getById($this->uri->segment(3))) {
            $this->session->set_flashdata('error', 'OS não encontrada ou parâmetro inválido.');
            redirect('os/gerenciar');
        }

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para editar O.S.');
            redirect(base_url());
        }

        $this->load->library('form_validation');
        $this->data['custom_error'] = '';
        // HOM-14: veredito transacional declarado UMA única vez, no topo. Todo
        // caminho (validação recusada, renegociação sem acordo, lock ocupado,
        // conflito de capacidade, erro de persistência, rollback) termina com
        // valor explícito; nada depende de uma variável que só existe dentro do
        // ramo de sucesso. A notificação pós-commit só é alcançada quando o
        // commit foi confirmado pelo driver (linha 859 já não lê indefinida).
        $transacaoOk = false;
        $this->load->library('Os_compromisso_service');
        $compromissoService = new Os_compromisso_service(['db' => $this->db]);
        $this->data['compromisso_ativo'] = $compromissoService->compromissoAtivo((int) $this->uri->segment(3));
        // Finalização técnica canônica (evento próprio, não é dataFinal nem
        // dataEntrega); nula quando o equipamento ainda não ficou pronto — e nula
        // por definição nas OS Canceladas e Sem Conserto, que NÃO recebem
        // finalização técnica (não se fabricar reparo bem-sucedido).
        $this->data['finalizacao_tecnica'] = $compromissoService->finalizacaoTecnica((int) $this->uri->segment(3));
        $this->data['data_prometida_sugerida'] = $this->data['compromisso_ativo']['data_comprometida'] ?? $compromissoService->sugerirData((int) $this->uri->segment(3))['data'];

        // CORREÇÃO (missão TERMINAL_COMMITMENT_LIFECYCLE_FIX): a listagem exibia a
        // última promessa HISTÓRICA e o formulário exibia a promessa ATIVA. Numa OS
        // encerrada não há promessa ativa, então o campo aparecia VAZIO na edição
        // enquanto a listagem mostrava a data — divergência real apontada pelo
        // proprietário na OS 1296. Aqui as duas telas passam a ler a MESMA fonte,
        // `promessaParaExibicao()`, e o formulário ainda fica sabendo se a promessa
        // está encerrada, para não apresentá-la como promessa ativa.
        $idOsTela = (int) $this->uri->segment(3);
        $this->data['compromisso_exibicao'] = $this->data['compromisso_ativo'];
        if (! is_array($this->data['compromisso_exibicao']) && $idOsTela > 0) {
            $correnteCompromissos = $this->compromissosDaOsParaTela($idOsTela);
            $this->data['compromisso_exibicao'] = osPromessaParaExibicao(
                $correnteCompromissos['vigente'] ?? null,
                (array) ($correnteCompromissos['linhas'] ?? [])
            );
        }
        $this->data['promessa_encerrada'] = ! is_array($this->data['compromisso_ativo'])
            && is_array($this->data['compromisso_exibicao']);

        // Encerramento operacional: fonte canônica única para a tela da OS (§9).
        $osParaEncerramento = $idOsTela > 0 ? $this->os_model->getById($idOsTela) : null;
        $this->data['encerramento_operacional'] = $this->apurarEncerramentoOperacional(
            is_object($osParaEncerramento) ? $osParaEncerramento : (object) [],
            $this->data['compromisso_exibicao'],
            $this->data['finalizacao_tecnica']
        );
        $this->data['texto_de_notificacao'] = $this->data['configuration']['notifica_whats'];
        $this->data['equipamento'] = $this->os_model->getEquipamentoOs($this->uri->segment(3));

        $idOsEdicao = (int) ($this->input->post('idOs') ?: $this->uri->segment(3));
        $osParaEdicao = $this->os_model->getById($idOsEdicao);
        $this->data['editavel'] = $this->os_model->isEditable($idOsEdicao);
        $statusPostado = trim((string) $this->input->post('status'));
        if (! $this->data['editavel']) {
            $this->session->set_flashdata('error', 'Esta OS já está faturada ou cancelada e sua edição está bloqueada pela política de controle de edições.');

            redirect(site_url('os'));
        }

        $statusAtualLegado = ($osParaEdicao !== null && osStatusNaoAtribuivel((string) ($osParaEdicao->status ?? '')))
            ? (string) $osParaEdicao->status
            : null;
        $mantendoLegadoInalterado = $statusAtualLegado !== null
            && osStatusNaoAtribuivel($statusPostado)
            && mb_strtolower($statusPostado, 'UTF-8') === mb_strtolower($statusAtualLegado, 'UTF-8');
        $statusInvalidoOperacional = $this->input->post('status') !== null
            && ! $mantendoLegadoInalterado
            && ! osStatusOperacionalValido($statusPostado);

        $postFormulario = $this->postDoFormulario();
        $datasPostadas = $postFormulario !== null ? $this->datasDoFormulario() : null;
        $datasInvalidas = $postFormulario !== null && $datasPostadas === null;
        if ($postFormulario === null || $this->form_validation->run('os') == false || $datasInvalidas || $statusInvalidoOperacional) {
            $errosValidacao = (string) validation_errors();
            $erroStatusMsg = $statusInvalidoOperacional
                ? '<p>' . osMensagemStatusNaoAtribuivel($statusPostado) . '</p>'
                : '';
            $this->data['custom_error'] = ($errosValidacao !== '' || $erroStatusMsg !== '')
                ? '<div class="form_error">' . $errosValidacao . $erroStatusMsg . '</div>'
                : ($datasInvalidas ? '<div class="form_error"><p>Informe um intervalo de datas válido para a OS.</p></div>' : false);
            if ($statusInvalidoOperacional) {
                $this->data['erros']['status'] = osMensagemStatusNaoAtribuivel($statusPostado);
            }
        } else {
            $dataInicial = $datasPostadas['dataInicial'];
            $dataFinal = $datasPostadas['dataFinal'];
            $termoGarantiaId = $this->input->post('garantias_id') ?: null;
            $equipamentoData = $this->equipamentoFromPost();
            $clienteId = $this->input->post('clientes_id');
            $equipamentoSelecionadoId = $this->equipamentoSelecionadoFromPost();
            $equipamentoSelecionado = $equipamentoSelecionadoId ? $this->os_model->getEquipamentoByIdAndCliente($equipamentoSelecionadoId, $clienteId) : null;
            $serialInternoSugerido = $this->input->post('serial_interno_sugerido') === '1';

            $data = [
                'dataInicial' => $dataInicial,
                'urgente' => $this->input->post('urgente') ? 1 : 0,
                'descricaoProduto' => $this->input->post('descricaoProduto'),
                'defeito' => $this->input->post('defeito'),
                'status' => $this->input->post('status'),
                'observacoes' => $this->input->post('observacoes'),
                'laudoTecnico' => $this->input->post('laudoTecnico'),
                'usuarios_id' => $this->input->post('usuarios_id'),
                'clientes_id' => $clienteId,
                'garantia_retorno' => $this->input->post('garantia_retorno') ? 1 : 0,
                'garantia_origem_os_id' => is_numeric($this->input->post('garantia_origem_os_id')) ? (int) $this->input->post('garantia_origem_os_id') : null,
            ];
            if ($this->input->post('garantia') !== null) {
                $data['garantia'] = $this->input->post('garantia');
            }
            if ($this->input->post('garantias_id') !== null) {
                $data['garantias_id'] = $termoGarantiaId;
            }
            $os = $this->os_model->getById($this->input->post('idOs'));
            $statusAnterior = $os->status;
            $statusNovo = $this->input->post('status');
            $statusObservadoAntesPersistencia = (string) $os->status;
            // Em proposta pendente, `dataFinal` deve preservar somente a previsão legada anterior.
            $dataPrometidaPostada = $this->normalizarDataPrometidaPost();
            $ehPropostaSemAceite = mb_strtolower(trim((string) $this->input->post('situacao_negociacao')), 'UTF-8') === Os_compromisso_service::SITUACAO_PENDENCIA
                && $this->input->post('acordo_cliente') !== '1';
            if ($ehPropostaSemAceite) {
                // A proposta segue em dataPrometida para o serviço; dataFinal preserva a projeção anterior.
                $data['dataFinal'] = $os->dataFinal ?? null;
            }
            $entregaSomenteStatus = false;
            // Preserva sempre as dimensões independentes (faturamento e entrega física) na edição.
            $data['faturado'] = (int) ($os->faturado ?? 0);
            $data['lancamento'] = $os->lancamento ?? null;
            if ($this->db->field_exists('entrega_legado', 'os')) {
                $data['entrega_legado'] = (int) ($os->entrega_legado ?? 0);
            }
            // Regularização de OS legada pendente de revisão: ao definir um dos 7 status operacionais definitivos,
            // encerra a pendência de revisão preservando status_legado_original e trilha de auditoria (OPS-05).
            if ($this->db->field_exists('revisao_status_pendente', 'os')
                && (int) ($os->revisao_status_pendente ?? 0) === 1
                && osStatusOperacionalValido((string) $statusNovo)
            ) {
                $data['revisao_status_pendente'] = 0;
                $data['status_migrado_evidencia'] = 1;
                $data['revisao_status_motivo'] = 'Status operacional regularizado manualmente pelo operador em ' . date('d/m/Y H:i') . '.';
            }
            $data = $this->os_model->dadosDaTransicaoDeEntrega($data, $os);

            // Campos canônicos do compromisso: a data só é nova quando difere do banco.
            $this->load->library('Os_compromisso_service');
            require_once APPPATH . 'libraries/Os_revisao_compromisso_status.php';
            require_once APPPATH . 'libraries/Os_encerramento_operacional.php';
            $compromissoService = new Os_compromisso_service(['db' => $this->db]);
            $promessaBruta = $this->input->post('dataPrometida');
            if ($promessaBruta !== null && trim((string) $promessaBruta) !== '' && $dataPrometidaPostada === null && ! $ehPropostaSemAceite) {
                $this->data['custom_error'] = '<div class="form_error"><p>Data prometida inválida. Use AAAA-MM-DD.</p></div>';
            }
            $dataPrometidaPostada = $this->normalizarDataPrometidaPost();
            $compromissoAntes = $compromissoService->compromissoAtivo((int) $this->input->post('idOs'));
            $ultimaPromessa = $compromissoService->ultimaPromessaRegistrada((int) $this->input->post('idOs'));
            $persistida = is_array($compromissoAntes)
                ? (string) ($compromissoAntes['data_comprometida'] ?? '')
                : ($ultimaPromessa ?? (string) ($os->dataFinal ?? ''));
            $promessaAlteradaNoEnvio = Os_revisao_compromisso_status::promessaAlterada(
                $persistida !== '' ? $persistida : null,
                $dataPrometidaPostada
            );
            $statusTerminal = Os_encerramento_operacional::ehTerminal((string) $statusNovo);
            $alteracaoDataIgnoradaNoEncerramento = $statusTerminal && $promessaAlteradaNoEnvio;
            if ($alteracaoDataIgnoradaNoEncerramento) {
                $dataPrometidaPostada = null;
                $promessaAlteradaNoEnvio = false;
            } elseif (! $promessaAlteradaNoEnvio && $persistida !== '') {
                $dataPrometidaPostada = null;
            }
            $urgenteAntes = (int) ($os->urgente ?? 0) === 1;
            $urgentePostada = (int) ($data['urgente'] ?? 0) === 1;
            // Regularização de OS legada pendente: declarada ANTES da revisão de etapa,
            // porque corrigir o registro histórico NÃO é transição operacional atual e
            // não pode abrir modal retroativo (§9 da missão de revisão automática).
            $regularizacaoStatusLegado = $this->db->field_exists('revisao_status_pendente', 'os')
                && (int) ($os->revisao_status_pendente ?? 0) === 1
                && osStatusOperacionalValido((string) $statusNovo);
            // Acordo do cliente só é exigido quando JÁ existia uma promessa e ela
            // muda: criar a primeira promessa de uma OS legada é regularização,
            // não renegociação (F03).
            $situacaoPostada = mb_strtolower(trim((string) $this->input->post('situacao_negociacao')), 'UTF-8');
            $renegociacao = is_array($compromissoAntes) && $promessaAlteradaNoEnvio;
            $ehPropostaSemAceite = $renegociacao
                && $situacaoPostada === Os_compromisso_service::SITUACAO_PENDENCIA
                && $this->input->post('acordo_cliente') !== '1';
            if ($renegociacao && ! $ehPropostaSemAceite) {
                $faltam = [];
                if ($situacaoPostada === '') {
                    $faltam[] = 'a situação real do contato com o cliente';
                }
                if (trim((string) $this->input->post('motivo_renegociacao')) === '') {
                    $faltam[] = 'o motivo da alteração';
                }
                if (trim((string) $this->input->post('justificativa_renegociacao')) === '') {
                    $faltam[] = 'a descrição/justificativa da alteração';
                }
                // Canal é fato da comunicação: com "sem_contato realizado" não existe
                // canal a declarar, e exigir um empurraria o operador para a mentira.
                if ($situacaoPostada !== '' && ! in_array($situacaoPostada, Os_compromisso_service::SITUACOES_SEM_CANAL, true)
                    && trim((string) $this->input->post('canal_negociacao')) === '') {
                    $faltam[] = 'o canal de comunicação com o cliente';
                }
                if ($faltam !== []) {
                    $this->data['custom_error'] = '<div class="form_error"><p>Alterar a data prometida exige ' . e(implode(', ', $faltam)) . '. A promessa vigente foi mantida e nada foi gravado.</p></div>';
                    $this->data['data_prometida_atual'] = $compromissoAntes['data_comprometida'] ?? null;
                    $this->data['renegociacao_incompleta'] = true;
                    $this->data['negociacao_erro'] = 'Faltam informações na trilha: ' . implode(', ', $faltam) . '.';
                    $this->data['negociacao_data_recusada'] = $dataPrometidaPostada ?? '';
                }
            }
            // REVISÃO CONSCIENTE OBRIGATÓRIA (missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION):
            // ingresso efetivo em Orçamento/Aguardando Peças exige decisão explícita sobre
            // a promessa. O gate é do SERVIDOR: um POST direto sem decisão é recusado e o
            // formulário reabre o modal automaticamente — nunca grava em silêncio (§9).
            require_once APPPATH . 'libraries/Os_revisao_compromisso_status.php';
            $revisaoExigida = Os_revisao_compromisso_status::exigeRevisao(
                (string) $statusAnterior,
                (string) $statusNovo,
                $regularizacaoStatusLegado
            );
            $decisaoRevisao = Os_revisao_compromisso_status::normalizarDecisao(
                $this->input->post('revisao_compromisso_status')
            );
            // Fluxo Único (§8/A25): se a promessa JÁ muda neste mesmo envio (renegociação
            // ou primeira promessa), a decisão consciente é o próprio fluxo de negociação —
            // nenhum segundo modal, nenhum segundo registro.
            $promessaAlteradaNoEnvio = $promessaAlteradaNoEnvio && empty($this->data['renegociacao_incompleta']);
            $revisaoResolvida = ! $revisaoExigida
                || Os_revisao_compromisso_status::decisaoResolve(
                    $decisaoRevisao,
                    $compromissoAntes,
                    $promessaAlteradaNoEnvio && $decisaoRevisao === Os_revisao_compromisso_status::DECISAO_NOVA_DATA
                );
            if (! $revisaoResolvida && $this->data['custom_error'] === '') {
                $contextoRevisao = Os_revisao_compromisso_status::contexto(
                    (string) $statusAnterior,
                    (string) $statusNovo,
                    $compromissoAntes,
                    $compromissoService->hoje()
                );
                // HOM-24 — `nova_data` sem data nova é decisão vazia: a data enviada é
                // igual à promessa vigente (ou não veio). Recusar com a causa específica
                // evita o laço "confirma → recusa → reabre" que o proprietário relatou.
                $decisaoNovaDataSemMudanca = $decisaoRevisao === Os_revisao_compromisso_status::DECISAO_NOVA_DATA
                    && ! $promessaAlteradaNoEnvio;
                $mensagemRevisao = $decisaoNovaDataSemMudanca
                    ? 'A nova data informada é igual à promessa vigente'
                        . (is_array($compromissoAntes) && ! empty($compromissoAntes['data_comprometida'])
                            ? ' (' . dataBr((string) $compromissoAntes['data_comprometida']) . ')' : '')
                        . '. Escolha uma data diferente ou confirme manter a data atual. Nenhuma alteração foi gravada.'
                    : 'A mudança de ' . trim((string) $statusAnterior) . ' para ' . trim((string) $statusNovo)
                        . ' exige revisão consciente da promessa: estabeleça uma nova data prometida ou confirme manter a atual. Nenhuma alteração foi gravada.';
                $this->data['custom_error'] = '<div class="form_error"><p>' . e($mensagemRevisao) . '</p></div>';
                $this->data['revisao_status_pendente'] = true;
                $this->data['revisao_status_contexto'] = $contextoRevisao;
                $this->data['negociacao_erro'] = $decisaoNovaDataSemMudanca
                    ? 'A nova data é igual à promessa vigente: escolha outra data ou confirme manter a data atual.'
                    : 'Revisão de compromisso obrigatória: decida entre manter a data vigente ou informar uma nova data.';
            }
            // Todo dia envolvido precisa de lock ANTES da transação da OS: o dia da
            // promessa vigente, o dia novo e o dia tocado por urgência.
            $datasAgenda = [];
            if (is_array($compromissoAntes)) {
                $datasAgenda[] = (string) $compromissoAntes['data_comprometida'];
            }
            if ($dataPrometidaPostada !== null) {
                $datasAgenda[] = $dataPrometidaPostada;
            }
            $datasAgenda = array_values(array_unique($datasAgenda));
            $lockAgendaPreparado = false;
            if ($this->data['custom_error'] === '' && $datasAgenda !== []) {
                $preparo = $compromissoService->prepararEdicaoOs($datasAgenda, (int) $this->input->post('idOs'));
                $lockAgendaPreparado = (bool) ($preparo['ok'] ?? false);
                if (! $lockAgendaPreparado) {
                    $this->data['custom_error'] = '<div class="form_error"><p>' . html_escape((string) ($preparo['mensagem'] ?? 'A agenda está sendo alterada. Tente novamente.')) . '</p></div>';
                }
            }

            // Verifica para poder fazer a devolução do produto para o estoque caso OS seja cancelada.

            // HOM-14 — um único portador do resultado transacional. Antes, o
            // veredito vivia dentro de cinco ninhos de `if` e os caminhos de
            // rejeição (lock, estoque, edit(), equipamento) saíam dele: a
            // leitura de `$transacaoOk` logo abaixo encontrava a variável
            // indefinida (E_WARNING → ErrorException no ambiente de
            // desenvolvimento) e, mesmo sem o warning, "sem commit" e
            // "commit feito" não se distinguiam. Agora: a transação é aberta
            // só quando há direito de abri-la, todo ramo que não chega ao
            // commit passa por `desfazerEdicaoOs()`, o commit é confirmado
            // pelo driver, e os locks da agenda saem num `finally`.
            $transacaoAberta = false;
            if (empty($this->data['custom_error']) && ($datasAgenda === [] || $lockAgendaPreparado)) {
                $transacaoAberta = $this->db->trans_begin();
                if (! $transacaoAberta) {
                    $this->data['custom_error'] = '<div class="form_error"><p>Não foi possível iniciar a gravação da OS; nenhuma alteração foi salva.</p></div>';
                }
            }

            if ($transacaoAberta) {
                try {
                    $agendaBloqueada = ! $lockAgendaPreparado || $compromissoService->bloquearEdicaoOs($datasAgenda);
                    if (! $agendaBloqueada) {
                        $this->desfazerEdicaoOs('Não foi possível bloquear as datas da agenda; nenhuma alteração foi salva.');
                    } else {
                        $this->persistirEdicaoOs(
                            $compromissoService,
                            $data,
                            $entregaSomenteStatus,
                            $clienteId,
                            $equipamentoData,
                            $equipamentoSelecionado,
                            $serialInternoSugerido,
                            $dataPrometidaPostada,
                            $compromissoAntes,
                            $urgenteAntes,
                            $urgentePostada,
                            $statusNovo,
                            $transacaoOk,
                            $statusAnterior,
                            $statusObservadoAntesPersistencia,
                            [
                                'revisao_exigida' => $revisaoExigida,
                                'revisao_decisao' => $decisaoRevisao,
                                'promessa_alterada_no_envio' => $promessaAlteradaNoEnvio,
                                'alteracao_data_ignorada_no_encerramento' => $alteracaoDataIgnoradaNoEncerramento,
                                'regularizacao_legado' => $regularizacaoStatusLegado,
                                'revisao_motivo' => (string) $this->input->post('revisao_compromisso_motivo'),
                                'revisao_motivo_chave' => (string) $this->input->post('revisao_compromisso_motivo_chave'),
                            ]
                        );
                    }
                } catch (Throwable $erro) {
                    // Falha inesperada no meio da gravação: nada fica meio
                    // aplicado e o operador recebe a causa, não uma tela em
                    // branco. O rollback explícito não depende do fechamento
                    // da conexão.
                    $this->db->trans_rollback();
                    $transacaoOk = false;
                    log_message('error', 'Os::editar: transação revertida por falha — ' . $erro->getMessage());
                    $this->data['custom_error'] = '<div class="form_error"><p>Não foi possível salvar a OS; nenhuma alteração foi gravada.</p></div>';
                }
            }

            if ($lockAgendaPreparado) {
                $compromissoService->encerrarEdicaoOs();
            }

            if ($transacaoOk) {
                // HOM-16-R1: não existe mais "tentativa pendente" escondida neste
                // salvamento. A situação do contato viaja NA TRILHA da própria
                // renegociação (tipo/canal/situação/justificativa), gravada pela
                // transação acima; registrar contato sem mudar prazo continua sendo
                // função própria da aba Compromissos (`os/registrarTentativaContato`,
                // `os/registrarOcorrecao`), que é o caminho §6 do proprietário.
                $this->load->model('mapos_model');
                $this->load->model('usuarios_model');

                $idOs = $this->input->post('idOs');

                $os = $this->os_model->getById($idOs);
                $emitente = $this->mapos_model->getEmitente();
                $tecnico = $this->usuarios_model->getById($os->usuarios_id);

                // Verificar configuração de notificação e whitelist de status
                $statusPersistido = $this->os_model->getById($idOs);
                if ($statusPersistido && (string) $statusPersistido->status === (string) $statusNovo
                    && (string) $statusObservadoAntesPersistencia === (string) $statusAnterior
                    && Email_queue_policy::automaticStatusAllowed($this->data['configuration'], (string) $statusAnterior, (string) $statusNovo)
                ) {
                    $remetentes = Email_queue_policy::recipients(
                        $this->data['configuration'],
                        $os->email ?? null,
                        $tecnico->email ?? null,
                        $emitente->email ?? null
                    );
                    $this->load->library('email_delivery_service');
                    $transitionIdentity = $this->email_delivery_service->latestStatusTransitionIdentity((int) $idOs, (string) $statusNovo);
                    $body = $this->load->view('os/emails/os', ['result'=>$os,'produtos'=>$this->os_model->getProdutos($idOs),'servicos'=>$this->os_model->getServicos($idOs),'emitente'=>$emitente], true);
                    foreach ($remetentes as $recipient) {
                        $role = strcasecmp((string) $recipient, (string) ($os->email ?? '')) === 0 ? 'cliente'
                            : (strcasecmp((string) $recipient, (string) ($tecnico->email ?? '')) === 0 ? 'tecnico' : 'emitente');
                        if ($role === 'cliente' && (! isset($os->email) || ! filter_var((string) $os->email, FILTER_VALIDATE_EMAIL))) continue;
                        if ($role === 'tecnico' && empty($tecnico->email)) continue;
                        if ($role === 'emitente' && empty($emitente->email)) continue;
                        $transitionId = (int) substr($transitionIdentity, strlen('transition:'));
                        $this->email_delivery_service->automaticStatus(
                            $this->data['configuration'], (int) $idOs, (string) $statusAnterior, (string) $statusNovo,
                            $transitionId, $role, (string) $recipient, $body,
                            ['From'=>$emitente->email,'Subject'=>'Ordem de Serviço - Editada','Return-Path'=>'']
                        );
                    }
                }

                $mensagemSucesso = 'Os editada com sucesso!';
                if (! empty($this->data['alteracao_data_ignorada_no_encerramento'])) {
                    $mensagemSucesso .= ' A promessa original foi preservada; a nova data não foi aplicada ao encerramento.';
                }
                $this->session->set_flashdata('success', $mensagemSucesso);
                log_info('Alterou uma OS. ID: ' . $this->input->post('idOs'));
                redirect(site_url('os/editar/') . $this->input->post('idOs'));
            } else {
                if (! $this->data['custom_error']) {
                    $this->data['custom_error'] = '<div class="form_error"><p>Ocorreu um erro</p></div>';
                }
            }
        }

        $os = $this->os_model->getById($this->uri->segment(3));
        $this->data['result'] = $os;
        $this->data['os'] = $os;
        $this->data['valores'] = osValoresDoFormulario($this->postDoFormulario(), $os);
        // A data exibida no campo vem da MESMA fonte que a listagem usa
        // (`compromisso_exibicao`), e não mais apenas da promessa ativa: numa OS
        // encerrada o campo aparecia vazio enquanto a listagem mostrava a data.
        // `promessa_encerrada` avisa a view de que NÃO é promessa ativa, para que
        // ela não seja apresentada como se fosse — não se cria falsa promessa ativa
        // só para preencher o formulário.
        $this->data['valores']['dataPrometida'] = $this->postDoFormulario() !== null
            ? (string) ($this->input->post('dataPrometida') ?? '')
            : (string) (($this->data['compromisso_exibicao']['data_comprometida'] ?? '')
                ?: ($this->data['compromisso_ativo']['data_comprometida'] ?? ''));
        $this->data['valores']['urgente'] = $this->postDoFormulario() !== null
            ? ((string) $this->input->post('urgente') === '1' ? '1' : '0')
            : ((int) ($os->urgente ?? 0) === 1 ? '1' : '0');
        // §9: `promessa_vigente` é a data que a OS JÁ tem. Ela permite que uma OS com
        // compromisso vencido seja aberta e salva sem que o `min` do input invalide o
        // campo (§9 proíbe impedir edição de OS vencida) — ao mesmo tempo em que
        // escolher OUTRA data no passado continua recusado.
        $this->data['hoje_operacional'] = $compromissoService->hoje();
        $this->data['promessa_vigente'] = (string) (($this->data['compromisso_exibicao']['data_comprometida'] ?? '')
            ?: ($this->data['compromisso_ativo']['data_comprometida'] ?? ''));
        // HOM-16 §4: vocabulário do modal de renegociação. Vem do serviço, para que
        // tela e servidor aceitem exatamente as mesmas opções (nunca duas listas).
        $this->data['opcoes_negociacao'] = Os_compromisso_service::vocabularioNegociacao();
        $this->data['itensGarantia'] = $this->os_model->getItensGarantiaDaOs((int) $this->uri->segment(3));
        $this->data['itensGarantiaNormalizados'] = garantiaItensNormalizados($this->data['itensGarantia'], $os->dataEntrega ?? null);
        $this->data['erros'] = $this->form_validation->error_array();
        if ($this->data['custom_error'] && empty($this->data['erros'])) {
            $this->data['erros']['_geral'] = strip_tags($this->data['custom_error']);
        }
        $this->data['pode'] = [
            'ver_os' => $this->permite('vOs'),
            'cadastrar_cliente' => $this->permite('aCliente'),
        ];
        $this->data['equipamento_valores'] = $this->equipamentoValoresDoFormulario($this->data['equipamento']);
        $this->data['formatados'] = [];
        $this->data['view'] = 'os/formulario';

        return $this->layout();
    }

    /**
     * Reverte a transação da edição e devolve a mensagem da causa. Existe para que
     * nenhum caminho de rejeição precise repetir `trans_rollback()` e, sobretudo,
     * para que "não salvou" nunca dependa de uma variável que ficou de fora do ramo.
     */
    private function desfazerEdicaoOs(string $mensagem): void
    {
        $this->db->trans_rollback();
        $this->data['custom_error'] = '<div class="form_error"><p>' . html_escape($mensagem) . '</p></div>';
    }

    /**
     * Corpo da gravação da OS, executado DENTRO de uma transação já aberta e com a
     * agenda já bloqueada. Devolve o resultado por referência em `$transacaoOk`,
     * que só é verdadeiro depois de `trans_commit()` confirmado pelo driver —
     * "sem commit" nunca é lido como "commit feito".
     *
     * `$statusAnterior` e `$statusObservadoAntesPersistencia` saem da linha sob
     * `FOR UPDATE`: a notificação automática posterior ao commit só dispara quando
     * o estado observado antes da transação é o mesmo que ela de fato alterou, ou
     * seja, quando não houve escrita concorrente no meio.
     *
     * @param bool                          $transacaoOk        veredito do commit (por referência)
     * @param object|null                   $equipamentoSelecionado
     * @param array<string,mixed>           $data
     * @param array<string,mixed>|null      $compromissoAntes
     * @param string|null                   $statusAnterior
     * @param string|null                   $statusObservadoAntesPersistencia
     * @param array<string,mixed>           $revisaoEtapa       decisão da revisão consciente de etapa
     */
    private function persistirEdicaoOs(
        Os_compromisso_service $compromissoService,
        array $data,
        bool $entregaSomenteStatus,
        $clienteId,
        array $equipamentoData,
        $equipamentoSelecionado,
        bool $serialInternoSugerido,
        ?string $dataPrometidaPostada,
        ?array $compromissoAntes,
        bool $urgenteAntes,
        bool $urgentePostada,
        $statusNovo,
        &$transacaoOk,
        &$statusAnterior,
        &$statusObservadoAntesPersistencia,
        array $revisaoEtapa = []
    ): void {
        $idOsEditada = (int) $this->input->post('idOs');

        // A OS é relida sob lock: entre a primeira leitura e aqui outra sessão
        // pode ter mudado status ou promessa, e a notificação posterior precisa
        // saber se o que ela anuncia foi realmente alterado por esta transação.
        $osBloqueada = $this->db->query('SELECT * FROM os WHERE idOs = ? FOR UPDATE', [$idOsEditada])->row();
        $osTransacaoValida = $osBloqueada !== null;
        if ($osTransacaoValida) {
            $statusAnterior = $osBloqueada->status;
            $statusObservadoAntesPersistencia = (string) $osBloqueada->status;
        }

        $estoqueTransacaoOk = $osTransacaoValida;
        if ($estoqueTransacaoOk && strtolower((string) $this->input->post('status')) == 'cancelado'
            && strtolower((string) $osBloqueada->status) != 'cancelado') {
            $estoqueTransacaoOk = $this->devolucaoEstoque($idOsEditada);
        }
        if ($estoqueTransacaoOk && strtolower((string) $osBloqueada->status) == 'cancelado'
            && strtolower((string) $this->input->post('status')) != 'cancelado') {
            $estoqueTransacaoOk = $this->debitarEstoque($idOsEditada);
        }
        if (! $estoqueTransacaoOk) {
            $this->desfazerEdicaoOs($osTransacaoValida
                ? 'Não há estoque suficiente para reabrir a OS. A transação foi revertida.'
                : 'A OS não está mais disponível. A transação foi revertida.');

            return;
        }

        if ($this->os_model->edit('os', $data, 'idOs', $idOsEditada) != true) {
            // Insucesso de persistência não tem mensagem própria no fluxo legado;
            // ele também não pode terminar em "erro" genérico sem rastro.
            $this->desfazerEdicaoOs('Não foi possível gravar a OS. Nenhuma alteração foi mantida.');
            log_message('error', 'Os::editar: edit() recusou a gravação da OS ' . $idOsEditada . '.');

            return;
        }

        if (! $entregaSomenteStatus) {
            $equipamentoResultado = $this->salvarOuVincularEquipamentoOs(
                $idOsEditada,
                $clienteId,
                $equipamentoData,
                $equipamentoSelecionado,
                $this->data['equipamento'],
                $serialInternoSugerido
            );
            if ($equipamentoResultado === false) {
                $this->desfazerEdicaoOs('Não foi possível salvar os dados do equipamento. A OS não foi confirmada.');

                return;
            }
        }

        $usuarioEdicao = (int) $this->session->userdata('id_admin') ?: null;
        $compromissoResultado = ['ok' => true, 'codigo' => 'preservado'];
        $precisaCompromisso = (bool) ($revisaoEtapa['promessa_alterada_no_envio'] ?? false)
            || (is_array($compromissoAntes) && $urgenteAntes !== $urgentePostada);
        if ($precisaCompromisso) {
            $compromissoResultado = $compromissoService->garantirCompromisso($idOsEditada, [
                'data' => $dataPrometidaPostada ?? (is_array($compromissoAntes) ? (string) $compromissoAntes['data_comprometida'] : null),
                'etapa' => (string) ($compromissoAntes['etapa'] ?? 'diagnostico'),
                'urgente' => $urgentePostada,
                'motivo' => (string) $this->input->post('motivo_renegociacao'),
                'acordo_cliente' => $this->input->post('acordo_cliente'),
                'canal' => $this->input->post('canal_negociacao'),
                'situacao' => $this->input->post('situacao_negociacao'),
                'proposta' => mb_strtolower(trim((string) $this->input->post('situacao_negociacao')), 'UTF-8') === Os_compromisso_service::SITUACAO_PENDENCIA
                    && $this->input->post('acordo_cliente') !== '1' ? $dataPrometidaPostada : null,
                'tipo' => $this->input->post('tipo_alteracao'),
                'declaracao' => $this->input->post('justificativa_renegociacao'),
                'usuarios_id' => $usuarioEdicao,
            ]);
        }
        if (($compromissoResultado['ok'] ?? false) && trim((string) $statusAnterior) !== trim((string) $statusNovo)) {
            $compromissoResultado = $compromissoService->aplicarTransicaoDeStatus($idOsEditada, (string) $statusAnterior, (string) $statusNovo, [
                'usuarios_id' => $usuarioEdicao,
                'data_entrega' => $data['dataEntrega'] ?? null,
                'revisao_compromisso' => $revisaoEtapa['revisao_decisao'] ?? null,
                'revisao_motivo' => $revisaoEtapa['revisao_motivo'] ?? null,
                'revisao_motivo_chave' => $revisaoEtapa['revisao_motivo_chave'] ?? null,
                'promessa_alterada_na_edicao' => (bool) ($revisaoEtapa['promessa_alterada_no_envio'] ?? false),
                'regularizacao_legado' => (bool) ($revisaoEtapa['regularizacao_legado'] ?? false),
            ]);
        }
        if (! ($compromissoResultado['ok'] ?? false)) {
            $mensagem = (string) ($compromissoResultado['mensagem'] ?? 'A promessa de prazo não foi atualizada; a OS também foi revertida.');
            $this->db->trans_rollback();
            $this->data['custom_error'] = '<div class="form_error"><p>' . html_escape($mensagem) . '</p></div>';
            $antesDoConflito = $this->data['conflito_disponibilidade'] ?? null;
            $this->registrarConflitoDeAgenda($compromissoResultado, $dataPrometidaPostada);
            // HOM-16-R1 (trava de reentrada da OS 1302): recusa que NÃO é conflito de
            // agenda (tipo/acordo/situação inconsistentes, dados da trilha) não tinha
            // caminho de volta nenhum — o re-render vinha com o modal FECHADO, a
            // crítica na tela, e o clique seguinte reenviava o mesmo payload recusado
            // pelo curto-circuito `trilhaPronta()` do módulo. Aqui a recusa devolve o
            // modal de negociação aberto, com a mensagem dentro e a trilha preservada,
            // para o operador corrigir (data, tipo, situação) sem redigitar nada.
            $codigoRecusa = (string) ($compromissoResultado['codigo'] ?? '');
            if ($codigoRecusa !== '' && ($this->data['conflito_disponibilidade'] ?? null) === $antesDoConflito) {
                $this->data['renegociacao_incompleta'] = true;
                $this->data['negociacao_erro'] = $mensagem;
                $this->data['negociacao_data_recusada'] = $dataPrometidaPostada ?? '';
                $this->data['data_prometida_atual'] = $compromissoAntes['data_comprometida'] ?? null;
            }
            // Revisão consciente de etapa recusada DENTRO da transação (corrida: o status
            // mudou entre a validação e o lock): o rollback já devolveu tudo; o modal
            // reabre em modo de revisão com o contexto real da OS, sem estado
            // intermediário inconsistente entre interface e banco (§5/§8).
            require_once APPPATH . 'libraries/Os_revisao_compromisso_status.php';
            if ($codigoRecusa === Os_revisao_compromisso_status::CODIGO_REVISAO_OBRIGATORIA) {
                $this->data['revisao_status_pendente'] = true;
                $this->data['revisao_status_contexto'] = is_array($compromissoResultado['revisao'] ?? null)
                    ? $compromissoResultado['revisao']
                    : Os_revisao_compromisso_status::contexto(
                        (string) $statusAnterior,
                        (string) $statusNovo,
                        $compromissoAntes,
                        $compromissoService->hoje()
                    );
                $this->data['negociacao_erro'] = $mensagem;
            }

            return;
        }

        $this->os_model->registrarStatus(
            $idOsEditada,
            $statusAnterior,
            (string) $statusNovo,
            (int) $this->session->userdata('id_admin') ?: null
        );

        if ($this->db->trans_status() === false) {
            $this->desfazerEdicaoOs('Ocorreu um erro transacional ao salvar a OS; nenhuma alteração foi mantida.');

            return;
        }
        // O veredito é o SIM do driver, não a ausência de exceção: se o COMMIT
        // falhar, a promessa e a OS continuam reversíveis e o operador vê a causa.
        if (! $this->db->trans_commit()) {
            $this->desfazerEdicaoOs('O banco não confirmou a gravação da OS; nenhuma alteração foi mantida.');
            log_message('error', 'Os::editar: trans_commit() falhou para a OS ' . $idOsEditada . '.');

            return;
        }

        $transacaoOk = true;
    }

    /**
     * Reúne os fatos de encerramento operacional e devolve a interpretação
     * canônica (§9). Não escreve nada e não fabrica data: quando a data exata do
     * encerramento não é comprovada, ela permanece nula e a tela diz isso.
     *
     * @param array<string,mixed>|null $compromisso
     * @param array<string,mixed>|null $finalizacaoTecnica
     * @return array<string,mixed>
     */
    private function apurarEncerramentoOperacional(object $os, $compromisso, $finalizacaoTecnica): array
    {
        require_once APPPATH . 'libraries/Os_encerramento_operacional.php';

        $status = (string) ($os->status ?? '');
        $encerradoEmHistorico = null;
        $motivoEncerramento = '';
        $idOs = (int) ($os->idOs ?? 0);

        if ($idOs > 0 && $this->db->table_exists('os_historico')) {
            $linha = $this->db->select('data_hora')->from('os_historico')
                ->where('os_id', $idOs)->where('status_novo', $status)
                ->order_by('data_hora', 'desc')->order_by('idHistorico', 'desc')
                ->limit(1)->get()->row();
            if (is_object($linha)) {
                $encerradoEmHistorico = (string) ($linha->data_hora ?? '');
            }
        }

        if ($idOs > 0 && $this->db->table_exists('os_compromisso_historico')) {
            require_once APPPATH . 'models/Os_compromisso_model.php';
            $evento = $this->db->select('motivo')->from('os_compromisso_historico')
                ->where('os_id', $idOs)->where_in('estado_novo', ['cumprido', 'cancelado'])
                ->order_by('id', 'desc')->limit(1)->get()->row();
            if (is_object($evento)) {
                $motivoEncerramento = trim((string) ($evento->motivo ?? ''));
            }
        }

        return Os_encerramento_operacional::interpretarEncerramento([
            'status' => $status,
            'finalizado_em' => is_array($finalizacaoTecnica) ? ($finalizacaoTecnica['finalizado_em'] ?? null) : null,
            'tem_finalizacao_tecnica' => is_array($finalizacaoTecnica) && ! empty($finalizacaoTecnica['finalizado_em']),
            'compromisso' => is_array($compromisso) ? $compromisso : null,
            'encerrado_em_historico' => $encerradoEmHistorico,
            'motivo_encerramento' => $motivoEncerramento,
            'entrega_efetiva' => $os->dataEntrega ?? null,
        ]);
    }

    public function visualizar()
    {
        if (! $this->uri->segment(3) || ! is_numeric($this->uri->segment(3))) {
            $this->session->set_flashdata('error', 'Item não pode ser encontrado, parâmetro não foi passado corretamente.');
            redirect('mapos');
        }

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        $this->data['result'] = $this->os_model->getById((int) $this->uri->segment(3));

        if (! $this->data['result']) {
            $this->session->set_flashdata('error', 'OS não encontrada ou parâmetro inválido.');
            redirect('os/gerenciar');
        }

        $aba = listagemFiltros(['aba' => OS_ABAS], $this->input->get())['aba'] ?? 'resumo';
        $this->data = array_merge($this->data, $this->dadosDaTela($this->data['result'], $aba));

        if ($this->data['pode']['editar']) {
            $this->data['topbar_acao'] = ['label' => 'Editar OS', 'icon' => 'pencil', 'href' => site_url('os/editar/' . (int) $this->data['result']->idOs)];
        }

        $this->data['gateways'] = [];
        if ($this->data['pode']['cobrar']) {
            $this->load->config('payment_gateways');
            $this->data['gateways'] = osOpcoesDeCobranca($this->config->item('payment_gateways'));
        }

        $this->load->library('email_delivery_service');
        $this->data['email_manual_nonce'] = $this->email_delivery_service->issueManualNonce('os:' . (int) $this->data['result']->idOs);

        $this->data['view'] = 'os/visualizar';

        return $this->layout();
    }

    /** Dados usados pela tela moderna da OS e pelos seus componentes. */
    private function dadosDaTela(object $os, string $aba): array
    {
        $idOs = (int) $os->idOs;
        $this->load->model('mapos_model');
        $emitente = $this->mapos_model->getEmitente();
        $configuracao = $this->data['configuration'];

        $totais = $this->os_model->totais($os);
        $this->os_model->enriquecerSituacoesIndependentes($os);
        $faturamentoSituacao = osSituacaoFaturamento($os);
        $entregaSituacao = osSituacaoEntrega($os);
        $editavel = $this->os_model->isEditable($idOs);
        $cobrancas = $this->os_model->getCobrancas($idOs);
        $produtos = $this->os_model->getProdutos($idOs);
        $servicos = $this->os_model->getServicos($idOs);
        $anexos = $this->os_model->getAnexos($idOs);
        $anotacoes = $this->os_model->getAnotacoes($idOs);
        $historico = $this->os_model->getHistorico($idOs);
        $entregaHistorico = method_exists($this->os_model, 'historicoEntregaOs')
            ? $this->os_model->historicoEntregaOs($idOs)
            : [];
        $ultimaEntregaRegistrada = $entregaHistorico[0] ?? null;

        $pixPayload = $this->os_model->getPixPayload($idOs, $configuracao['pix_key'] ?? null, $emitente);
        $telefone = osTelefoneWhatsApp($os->celular_cliente ?: $os->telefone_cliente);
        // Lido uma única vez: alimenta os marcadores de template e a aba de
        // compromissos. Duas chamadas criariam duas instâncias de serviço e a
        // segunda poderia ver a agenda com cache diferente da primeira.
        $compromissos = $this->compromissosDaOsParaTela($idOs);
        $promessaTela = osPromessaParaExibicao(
            $compromissos['vigente'] ?? null,
            (array) ($compromissos['linhas'] ?? [])
        );
        $troca = [
            '{CLIENTE_NOME}' => (string) $os->nomeCliente,
            '{NUMERO_OS}' => (string) $idOs,
            '{STATUS_OS}' => (string) $os->status,
            '{VALOR_OS}' => dinheiro($totais['total']),
            '{DESCRI_PRODUTOS}' => (string) $os->descricaoProduto,
            '{EMITENTE}' => (string) ($emitente->nome ?? ''),
            '{TELEFONE_EMITENTE}' => (string) ($emitente->telefone ?? ''),
            '{OBS_OS}' => (string) $os->observacoes,
            '{DEFEITO_OS}' => (string) $os->defeito,
            '{LAUDO_OS}' => (string) $os->laudoTecnico,
            // '{DATA_FINAL}' é marcador de template legado (WhatsApp, impressão).
            // Passa a ser DERIVADO da promessa canônica pela mesma função que a
            // listagem usa: o contrato do marcador continua, mas deixa de existir uma
            // segunda fonte de prazo. Com espelho, o valor é igual ao da coluna; para
            // OS sem compromisso, o fallback legado preserva o comportamento antigo.
            '{DATA_FINAL}' => osRotuloPromessa($promessaTela, $os),
            '{DATA_INICIAL}' => dataBr($os->dataInicial),
            '{DATA_GARANTIA}' => (string) $os->garantia . ' dias',
        ];

        return [
            'os' => $os,
            'aba' => $aba,
            'totais' => $totais,
            'produtos' => $produtos,
            'servicos' => $servicos,
            'anexos' => $anexos,
            'anotacoes' => $anotacoes,
            'historico' => $historico,
            'entrega_historico' => $entregaHistorico,
            'ultima_entrega_registrada' => $ultimaEntregaRegistrada,
            'compromissos' => $compromissos,
            // HOM-20/21: o diálogo de atualização da negociação vive na aba
            // Compromissos da TELA DE VISUALIZAÇÃO (não só no formulário de edição),
            // então o vocabulário precisa sair daqui. Mesma função do serviço, mesmo
            // conjunto de opções — nunca uma segunda lista.
            'opcoes_negociacao' => Os_compromisso_service::vocabularioNegociacao(),
            'promessa_exibicao' => $promessaTela,
            'promessa_exibicao_rotulo' => osRotuloPromessa($promessaTela, $os),
            'equipamento' => $this->equipamentos_model->getByOs($idOs),
            'equipamentosDaOs' => $this->equipamentos_model->listarPorOs($idOs),
            'historico_disponivel' => $this->os_model->historicoDisponivel(),
            'cobranca' => $cobrancas[0] ?? null,
            'emitente' => $emitente,
            'controle_estoque' => (bool) ($configuracao['control_estoque'] ?? false),
            'pix' => $pixPayload === null ? null : [
                'payload' => $pixPayload,
                'qr' => $this->os_model->getQrCode($idOs, $configuracao['pix_key'] ?? null, $emitente),
                'chave' => $this->formatarChave($configuracao['pix_key'] ?? null),
            ],
            'whatsapp' => $telefone === null ? null : [
                'telefone' => $telefone,
                'texto' => osTextoWhatsApp($configuracao['notifica_whats'] ?? '', $troca),
            ],
            'garantia_ate' => ($os->garantia_modelo ?? null) === 'por_item' ? null : osVencimentoGarantia($os->dataFinal, $os->garantia, $os->status, $os->dataEntrega ?? null, $os->status_legado_original ?? null),
            'itensGarantia' => $this->os_model->getItensGarantiaDaOs((int) ($os->idOs ?? 0)),
            'faturamento_situacao' => $faturamentoSituacao,
            'entrega_situacao' => $entregaSituacao,
            'revisao_status' => [
                'pendente' => (int) ($os->revisao_status_pendente ?? 0) === 1,
                'motivo' => (string) ($os->revisao_status_motivo ?? ''),
                'status_legado_original' => (string) ($os->status_legado_original ?? ''),
                'revisao_faturamento_pendente' => (int) ($os->revisao_faturamento_pendente ?? 0) === 1,
            ],
            'pode' => [
                'editar' => $editavel,
                'garantia_item' => $this->permite('eOs') && $editavel && $os->status !== 'Cancelado' && ($os->garantia_modelo ?? null) === 'por_item',
                'faturar' => $this->permite('eOs') && ! $faturamentoSituacao['faturado'] && $os->status !== 'Cancelado',
                'entregar' => $this->permite('eOs') && ! $entregaSituacao['entregue'],
                'corrigir_entrega_legada' => $this->permite('eOs') && $entregaSituacao['entregue'] && $entregaSituacao['legado_sem_data'],
                'excluir' => $editavel && $this->permite('dOs'),
                'cobrar' => $this->permite('aCobranca') && ! $cobrancas && $totais['total'] > 0,
                'ver_cobranca' => $this->permite('vCobranca'),
                'ver_cliente' => $this->permite('vCliente'),
            ],
        ];
    }

    /**
     * Trechos da tela renderizados de novo depois de uma mutação confirmada.
     * O cliente (assets/js/modules/os/tela.js) troca os que existem na página
     * e ignora o resto. Nunca lança exceção: em falha de render, loga e
     * devolve as partes que saíram.
     */
    private function trechosDaOs(int $idOs, ?string $aba = null): array
    {
        $os = $this->os_model->getById($idOs);
        if ($os === null) {
            return [];
        }

        $aba = is_string($aba) && $aba !== '' ? $aba : 'resumo';
        $dados = array_merge($this->data, $this->dadosDaTela($os, $aba));
        $trechos = [];
        foreach (['produtos', 'servicos', 'anexos', 'anotacoes', 'historico', 'abas', 'totais', 'desconto', 'pix', 'compromissos', 'entrega'] as $parte) {
            try {
                $trechos[$parte] = $this->load->view('os/partes/' . $parte, $dados, true);
            } catch (\Throwable $e) {
                log_message('error', 'trechosDaOs: falha ao renderizar a parte ' . $parte . ': ' . $e->getMessage());
            }
        }

        return $trechos;
    }

    /** Resposta JSON com cabeçalho e unicode livres das partes renderizadas. */
    private function responderOsJson(int $status, array $corpo): void
    {
        $this->output
            ->set_content_type('application/json')
            ->set_status_header($status)
            ->set_output(json_encode($corpo, JSON_UNESCAPED_UNICODE));
    }

    public function validarCPF($cpf)
    {
        $cpf = preg_replace('/[^0-9]/', '', $cpf);
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1+$/', $cpf)) {
            return false;
        }
        $soma1 = 0;
        for ($i = 0; $i < 9; $i++) {
            $soma1 += $cpf[$i] * (10 - $i);
        }
        $resto1 = $soma1 % 11;
        $dv1 = ($resto1 < 2) ? 0 : 11 - $resto1;
        if ($dv1 != $cpf[9]) {
            return false;
        }
        $soma2 = 0;
        for ($i = 0; $i < 10; $i++) {
            $soma2 += $cpf[$i] * (11 - $i);
        }
        $resto2 = $soma2 % 11;
        $dv2 = ($resto2 < 2) ? 0 : 11 - $resto2;

        return $dv2 == $cpf[10];
    }

    public function validarCNPJ($cnpj)
    {
        $cnpj = preg_replace('/[^0-9]/', '', $cnpj);
        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1+$/', $cnpj)) {
            return false;
        }
        $soma1 = 0;
        for ($i = 0, $pos = 5; $i < 12; $i++, $pos--) {
            $pos = ($pos < 2) ? 9 : $pos;
            $soma1 += $cnpj[$i] * $pos;
        }
        $dv1 = ($soma1 % 11 < 2) ? 0 : 11 - ($soma1 % 11);
        if ($dv1 != $cnpj[12]) {
            return false;
        }
        $soma2 = 0;
        for ($i = 0, $pos = 6; $i < 13; $i++, $pos--) {
            $pos = ($pos < 2) ? 9 : $pos;
            $soma2 += $cnpj[$i] * $pos;
        }
        $dv2 = ($soma2 % 11 < 2) ? 0 : 11 - ($soma2 % 11);

        return $dv2 == $cnpj[13];
    }

    public function formatarChave($chave)
    {
        if ($this->validarCPF($chave)) {
            return substr($chave, 0, 3) . '.' . substr($chave, 3, 3) . '.' . substr($chave, 6, 3) . '-' . substr($chave, 9);
        } elseif ($this->validarCNPJ($chave)) {
            return substr($chave, 0, 2) . '.' . substr($chave, 2, 3) . '.' . substr($chave, 5, 3) . '/' . substr($chave, 8, 4) . '-' . substr($chave, 12);
        } elseif (strlen($chave) === 11) {
            return '(' . substr($chave, 0, 2) . ') ' . substr($chave, 2, 5) . '-' . substr($chave, 7);
        }

        return $chave;
    }

    public function imprimir()
    {
        if (! $this->uri->segment(3) || ! is_numeric($this->uri->segment(3))) {
            $this->session->set_flashdata('error', 'Item não pode ser encontrado, parâmetro não foi passado corretamente.');
            redirect('mapos');
        }

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        $this->data['custom_error'] = '';
        $this->load->model('mapos_model');

        // Id inexistente: a view leria property de null (500 com stack trace).
        // Segue o mesmo contrato de impressão de etiqueta: flashdata + redirect.
        if (! $this->os_model->getById((int) $this->uri->segment(3))) {
            $this->session->set_flashdata('error', 'Ordem de serviço não encontrada.');
            redirect('os');
        }

        $this->data['equipamento'] = $this->os_model->getEquipamentoOs($this->uri->segment(3));
        $this->data['result'] = $this->os_model->getById($this->uri->segment(3));
        $this->data['produtos'] = $this->os_model->getProdutos($this->uri->segment(3));
        $this->data['servicos'] = $this->os_model->getServicos($this->uri->segment(3));
        $this->data['anexos'] = $this->os_model->getAnexos($this->uri->segment(3));
        $this->data['emitente'] = $this->mapos_model->getEmitente();
        if ($this->data['configuration']['pix_key']) {
            $this->data['qrCode'] = $this->os_model->getQrCode(
                $this->uri->segment(3),
                $this->data['configuration']['pix_key'],
                $this->data['emitente']
            );
            $this->data['chaveFormatada'] = $this->formatarChave($this->data['configuration']['pix_key']);
        }
        
        $this->data['imprimirAnexo'] = isset($_ENV['IMPRIMIR_ANEXOS']) ? (filter_var($_ENV['IMPRIMIR_ANEXOS'] ?? false, FILTER_VALIDATE_BOOLEAN)) : false;

        $this->load->helper('mpdf');
        $dataPdf = $this->data;
        $dataPdf['configuration']['control_2vias'] = false;
        $dataPdf['imprimirAnexo'] = false;
        $html = $this->load->view('os/imprimirOs', $dataPdf, true);
        $html = str_replace(['<footer>', '</footer>'], ['<div class="pdf-os-footer">', '</div>'], $html);
        $pdfCss = '<style>html,body{width:auto;height:auto;margin:0;padding:0;background:#fff}.main-page{display:block;width:auto;min-height:0;margin:0;padding:0;background:#fff;border:0;border-radius:0;box-shadow:none;page-break-after:avoid}.sub-page{display:block;position:static;min-height:0;page-break-after:avoid}.pdf-os-footer{margin-top:12pt;page-break-before:auto;page-break-after:avoid;page-break-inside:auto}.pdf-os-footer .assinaturas{margin-top:30pt}</style>';
        $html = preg_replace('/<\/head>/i', $pdfCss . '</head>', $html, 1) ?? $html;
        pdf_create($html, 'os_' . (int) $this->uri->segment(3), true);
    }

    /**
     * Etiqueta 40x25mm da OS (Code128 "MT-OS-{id}").
     *
     * Geração server-side pelo mPDF, sem CDN ou acesso à rede, preservando o
     * payload usado pelos leitores existentes.
     */
    public function imprimirEtiqueta()
    {
        $id = $this->uri->segment(3);
        if (! is_numeric($id) || (int) $id <= 0) {
            $this->session->set_flashdata('error', 'Item não pode ser encontrado, parâmetro não foi passado corretamente.');
            redirect('mapos');
        }

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        $os = $this->os_model->getById((int) $id);
        if (! $os) {
            $this->session->set_flashdata('error', 'Ordem de serviço não encontrada.');
            redirect('os');
        }

        $this->load->helper('etiquetas');
        etiquetaGerarPdf(etiquetaHtmlOs($os), 'etiqueta_os_' . (int) $os->idOs);
    }

    /**
     * Etiqueta 40x25mm do número de série do equipamento ligado à OS.
     * Exige vínculo inequívoco quando a OS tem mais de um equipamento.
     */
    public function imprimirEtiquetaSerial()
    {
        $id = $this->uri->segment(3);
        if (! is_numeric($id) || (int) $id <= 0) {
            $this->session->set_flashdata('error', 'Item não pode ser encontrado, parâmetro não foi passado corretamente.');
            redirect('mapos');
        }

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        $os = $this->os_model->getById((int) $id);
        if (! $os) {
            $this->session->set_flashdata('error', 'Ordem de serviço não encontrada.');
            redirect('os');
        }

        $equipamento = $this->equipamentoDaOs((int) $os->idOs);
        $serial = $equipamento ? trim((string) $equipamento->num_serie) : '';
        if (! $equipamento || $serial === '') {
            $this->session->set_flashdata('error', 'Esta OS não possui equipamento vinculado com número de série salvo.');
            redirect('os/visualizar/' . (int) $os->idOs);
        }

        $this->load->helper('etiquetas');
        etiquetaGerarPdf(
            etiquetaHtmlSerial(
                $serial,
                (int) $os->idOs,
                'Equipamento #' . (int) $equipamento->idEquipamentos
            ),
            'etiqueta_serial_' . (int) $os->idOs . '_' . (int) $equipamento->idEquipamentos
        );
    }

    /** Equipamento vinculado à OS, sem escolher um vínculo ambíguo em silêncio. */
    private function equipamentoDaOs(int $osId): ?object
    {
        $vinculos = $this->equipamentos_model->listarPorOs($osId);
        if (! $vinculos) {
            return null;
        }

        $pedido = $this->input->get('equipamento');
        if ($pedido !== null) {
            if (! is_numeric($pedido)) {
                return null;
            }

            foreach ($vinculos as $vinculo) {
                if ((int) $vinculo->idEquipamentos === (int) $pedido) {
                    return $vinculo;
                }
            }

            return null;
        }

        return count($vinculos) === 1 ? $vinculos[0] : null;
    }

    public function imprimirTermica()
    {
        if (! $this->uri->segment(3) || ! is_numeric($this->uri->segment(3))) {
            $this->session->set_flashdata('error', 'Item não pode ser encontrado, parâmetro não foi passado corretamente.');
            redirect('mapos');
        }

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        $this->data['custom_error'] = '';
        $this->load->model('mapos_model');
        $this->data['result'] = $this->os_model->getById($this->uri->segment(3));
        $this->data['produtos'] = $this->os_model->getProdutos($this->uri->segment(3));
        $this->data['servicos'] = $this->os_model->getServicos($this->uri->segment(3));
        $this->data['emitente'] = $this->mapos_model->getEmitente();
        $this->data['qrCode'] = $this->os_model->getQrCode(
            $this->uri->segment(3),
            $this->data['configuration']['pix_key'],
            $this->data['emitente']
        );
        $this->data['chaveFormatada'] = $this->formatarChave($this->data['configuration']['pix_key']);

        $this->load->view('os/imprimirOsTermica', $this->data);
    }

    public function enviar_email()
    {
        // Envia e-mail e grava log: só por POST (com CSRF), nunca por um link.
        if ($this->input->method() !== 'post') {
            redirect('os');
        }

        if (! $this->uri->segment(3) || ! is_numeric($this->uri->segment(3))) {
            $this->session->set_flashdata('error', 'Item não pode ser encontrado, parâmetro não foi passado corretamente.');
            redirect('mapos');
        }

        // A primeira barreira já é 'eOs' no permissions_map.php; esta segunda
        // checagem tem de conferir a mesma capacidade, senão a flag de
        // visualização da OS passa a autorizar disparo de e-mail ao cliente (M-4).
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para enviar O.S. por e-mail.');
            redirect(base_url());
        }

        $this->load->model('mapos_model');
        $this->load->model('usuarios_model');
        $this->data['result'] = $this->os_model->getById($this->uri->segment(3));
        if (! isset($this->data['result']->email)) {
            $this->session->set_flashdata('error', 'O cliente não tem e-mail cadastrado.');
            redirect(site_url('os'));
        }

        $this->data['produtos'] = $this->os_model->getProdutos($this->uri->segment(3));
        $this->data['servicos'] = $this->os_model->getServicos($this->uri->segment(3));
        $this->data['emitente'] = $this->mapos_model->getEmitente();

        if (! isset($this->data['emitente']->email)) {
            $this->session->set_flashdata('error', 'Efetue o cadastro dos dados de emitente');
            redirect(site_url('os'));
        }

        $idOs = (int) $this->uri->segment(3);

        $emitente = $this->data['emitente'];
        $tecnico = $this->usuarios_model->getById($this->data['result']->usuarios_id);

        // Manual sends are bound to the rendered action nonce. A double click
        // reuses the same nonce (ledger deduplicates); a deliberate retry
        // requires reopening the OS, which issues a fresh nonce.
        $this->load->library('email_delivery_service');
        $manualNonce = (string) $this->input->post('email_manual_nonce');
        if (! $this->email_delivery_service->manualNonceValid($manualNonce, 'os:' . $idOs)) {
            $this->session->set_flashdata('error', 'Ação de e-mail expirada ou inválida. Reabra a OS e tente novamente.');
            redirect(site_url('os/visualizar/' . $idOs));
        }

        // Verificar configuração de notificação
        $ValidarEmail = false;
        if ($this->data['configuration']['os_notification'] != 'nenhum') {
            $remetentes = [];
            switch ($this->data['configuration']['os_notification']) {
                case 'todos':
                    array_push($remetentes, $this->data['result']->email);
                    array_push($remetentes, $tecnico->email);
                    array_push($remetentes, $emitente->email);
                    $ValidarEmail = true;
                    break;
                case 'cliente':
                    array_push($remetentes, $this->data['result']->email);
                    $ValidarEmail = true;
                    break;
                case 'tecnico':
                    array_push($remetentes, $tecnico->email);
                    break;
                case 'emitente':
                    array_push($remetentes, $emitente->email);
                    break;
                default:
                    array_push($remetentes, $this->data['result']->email);
                    $ValidarEmail = true;
                    break;
            }

            if ($ValidarEmail) {
                if (empty($this->data['result']->email) || ! filter_var($this->data['result']->email, FILTER_VALIDATE_EMAIL)) {
                    $this->session->set_flashdata('error', 'Por favor preencha o email do cliente');
                    redirect(site_url('os/visualizar/') . $this->uri->segment(3));
                }
            }

            $enviouEmail = $this->enviarOsPorEmail($idOs, $remetentes, 'Ordem de Serviço', $manualNonce);

            if ($enviouEmail) {
                $this->session->set_flashdata('success', 'O e-mail foi aceito pelo transporte.');
                log_info('Enviou e-mail para o cliente: ' . $this->data['result']->nomeCliente . '. E-mail: ' . $this->data['result']->email);
                redirect(site_url('os'));
            } else {
                $this->session->set_flashdata('error', 'Ocorreu um erro ao enviar e-mail.');
                redirect(site_url('os'));
            }
        }

        $this->session->set_flashdata('success', 'O sistema está com uma configuração ativada para não notificar. Entre em contato com o administrador.');
        redirect(site_url('os'));
    }

    private function devolucaoEstoque($id): bool
    {
        if (! $this->data['configuration']['control_estoque']) {
            return true;
        }

        $produtos = $this->db->query(
            'SELECT po.produtos_id, SUM(po.quantidade) AS quantidade
             FROM produtos_os po
             INNER JOIN produtos p ON p.idProdutos = po.produtos_id
             WHERE po.os_id = ?
             GROUP BY po.produtos_id
             ORDER BY po.produtos_id
             FOR UPDATE',
            [$id]
        )->result();

        foreach ($produtos as $p) {
            $dbDebug = $this->db->db_debug;
            $this->db->db_debug = false;
            $atualizado = $this->db->query(
                'UPDATE produtos SET estoque = estoque + ? WHERE idProdutos = ?',
                [(float) $p->quantidade, (int) $p->produtos_id]
            );
            $this->db->db_debug = $dbDebug;
            if ($atualizado === false || $this->db->affected_rows() !== 1) {
                return false;
            }
            log_info('ESTOQUE: Produto id ' . $p->produtos_id . ' voltou ao estoque. Quantidade: ' . $p->quantidade . '. Motivo: Cancelamento/Exclusão');
        }

        return true;
    }

    private function debitarEstoque($id): bool
    {
        if (! $this->data['configuration']['control_estoque']) {
            return true;
        }

        $produtos = $this->db->query(
            'SELECT po.produtos_id, p.estoque, SUM(po.quantidade) AS quantidade
             FROM produtos_os po
             INNER JOIN produtos p ON p.idProdutos = po.produtos_id
             WHERE po.os_id = ?
             GROUP BY po.produtos_id, p.estoque
             ORDER BY po.produtos_id
             FOR UPDATE',
            [$id]
        )->result();

        foreach ($produtos as $p) {
            $dbDebug = $this->db->db_debug;
            $this->db->db_debug = false;
            $atualizado = $this->db->query(
                'UPDATE produtos
                 SET estoque = estoque - ?
                 WHERE idProdutos = ? AND estoque >= ?',
                [(float) $p->quantidade, (int) $p->produtos_id, (float) $p->quantidade]
            );
            $this->db->db_debug = $dbDebug;
            if ($atualizado === false || $this->db->affected_rows() !== 1) {
                return false;
            }
            log_info('ESTOQUE: Produto id ' . $p->produtos_id . ' baixa do estoque. Quantidade: ' . $p->quantidade . '. Motivo: Mudou status que já estava Cancelado para outro');
        }

        return true;
    }

    public function excluir()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'dOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para excluir O.S.');
            redirect(base_url());
        }

        $id = $this->input->post('id');
        $os = $this->os_model->getByIdCobrancas($id);
        if ($os == null) {
            $os = $this->os_model->getById($id);
            if ($os == null) {
                $this->session->set_flashdata('error', 'Erro ao tentar excluir OS.');
                redirect(base_url() . 'index.php/os/gerenciar/');
            }
        }

        if (isset($os->idCobranca) != null) {
            if ($os->status == 'canceled') {
                $this->os_model->delete('cobrancas', 'os_id', $id);
            } else {
                $this->session->set_flashdata('error', 'Existe uma cobrança associada a esta OS, deve cancelar e/ou excluir a cobrança primeiro!');
                redirect(site_url('os/gerenciar/'));
            }
        }

        $osStockRefund = $this->os_model->getById($id);
        $anexos = $this->os_model->getAnexos($id);
        $this->db->trans_begin();
        $osStockRefund = $this->db->query(
            'SELECT * FROM os WHERE idOs = ? FOR UPDATE',
            [(int) $id]
        )->row();
        if ($osStockRefund === null) {
            $this->db->trans_rollback();
            $this->session->set_flashdata('error', 'A OS não está mais disponível para exclusão.');
            redirect(site_url('os/gerenciar/'));
        }

        //Verifica para poder fazer a devolução do produto para o estoque caso OS seja excluida.
        if (strtolower($osStockRefund->status) != 'cancelado' && ! $this->devolucaoEstoque($id)) {
            $this->db->trans_rollback();
            $this->session->set_flashdata('error', 'Não foi possível devolver o estoque da OS. A exclusão foi revertida.');
            redirect(site_url('os/gerenciar/'));
        }

        $this->os_model->delete('servicos_os', 'os_id', $id);
        $this->os_model->delete('produtos_os', 'os_id', $id);
        $this->os_model->delete('anexos', 'os_id', $id);
        $this->os_model->delete('anotacoes_os', 'os_id', $id);
        if ($this->os_model->historicoDisponivel()) {
            $this->os_model->delete('os_historico', 'os_id', $id);
        }
        // A OS pode ter um equipamento vinculado; a FK impede excluir os antes deste vínculo.
        // O cadastro mestre em equipamentos permanece preservado.
        $this->os_model->delete('equipamentos_os', 'os_id', $id);
        $this->os_model->delete('os', 'idOs', $id);
        if ((int) $os->faturado === 1) {
            $this->db->where('descricao', "Fatura de OS Nº: {$id}");
            $this->db->delete('lancamentos');
        }

        if ($this->db->trans_status() === false) {
            $this->db->trans_rollback();
            $this->session->set_flashdata('error', 'Não foi possível excluir a OS porque existem vínculos que não puderam ser removidos.');
            redirect(site_url('os/gerenciar/'));
        }

        $this->db->trans_commit();
        foreach (osArquivosDosAnexos($anexos, FCPATH . 'assets' . DIRECTORY_SEPARATOR . 'anexos') as $arquivo) {
            @unlink($arquivo);
        }
        log_info('Removeu uma OS. ID: ' . $id);
        $this->session->set_flashdata('success', 'OS excluída com sucesso!');
        redirect(site_url('os/gerenciar/'));
    }

    public function autoCompleteProduto()
    {
        $q = strtolower((string) $this->input->get('term', true));
        $resultado = $this->os_model->autoCompleteProduto($q);

        $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode($resultado, JSON_UNESCAPED_UNICODE));
    }

    public function autoCompleteProdutoSaida()
    {
        $q = strtolower((string) $this->input->get('term', true));
        $resultado = $this->os_model->autoCompleteProdutoSaida($q);

        $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode($resultado, JSON_UNESCAPED_UNICODE));
    }

    public function autoCompleteCliente()
    {
        $this->output->set_content_type('application/json');
        if (isset($_GET['term'])) {
            $q = strtolower($_GET['term']);
            return $this->output->set_output(json_encode($this->os_model->autoCompleteCliente($q)));
        }

        return $this->output->set_output('[]');
    }

    public function autoCompleteUsuario()
    {
        $this->output->set_content_type('application/json');
        if (isset($_GET['term'])) {
            $q = strtolower($_GET['term']);
            return $this->output->set_output(json_encode($this->os_model->autoCompleteUsuario($q)));
        }

        return $this->output->set_output('[]');
    }

    public function autoCompleteTermoGarantia()
    {
        $this->output->set_content_type('application/json');
        if (isset($_GET['term'])) {
            $q = strtolower($_GET['term']);
            return $this->output->set_output(json_encode($this->os_model->autoCompleteTermoGarantia($q)));
        }

        return $this->output->set_output('[]');
    }

    public function historicoSerial()
    {
        $this->output->set_content_type('application/json');

        $serial = trim((string) $this->input->get_post('serial', true));
        $idOsAtual = $this->input->get_post('idOs', true);
        $idOsAtual = is_numeric($idOsAtual) ? (int) $idOsAtual : null;

        if ($serial === '') {
            return $this->output->set_output(json_encode([
                'found' => false,
                'serial' => '',
                'total' => 0,
                'historico' => [],
            ]));
        }

        $historico = $this->os_model->getHistoricoPorSerial($serial, $idOsAtual, 5);
        $payload = [];

        foreach ($historico as $row) {
            $payload[] = $this->formatarHistoricoSerialItem($row);
        }

        $garantiaCritica = ! empty($historico)
            ? $this->os_model->calcularCriticaGarantiaSerial($historico[0])
            : null;

        return $this->output->set_output(json_encode([
            'found' => ! empty($payload),
            'serial' => $serial,
            'total' => count($payload),
            'historico' => $payload,
            'garantiaCritica' => $garantiaCritica,
        ]));
    }

    public function autoCompleteServico()
    {
        $q = strtolower((string) $this->input->get('term', true));
        $resultado = $this->os_model->autoCompleteServico($q);

        $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode($resultado, JSON_UNESCAPED_UNICODE));
    }

    public function alterarGarantiaItem()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $idOs = (int) $this->input->post('idOs');
        $idItem = (int) $this->input->post('idItem');
        $tipo = (string) $this->input->post('tipo');
        $dias = garantiaNormalizarDias($this->input->post('dias'));
        if ($idOs <= 0 || $idItem <= 0 || ! in_array($tipo, ['produto', 'servico'], true)) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Item da OS inválido.']);
        }
        if ($dias === null || ! garantiaDiasValido($dias)) {
            $mensagem = 'Informe zero ou um número inteiro de dias.';
            return $this->responderOsJson(422, ['result' => false, 'message' => $mensagem, 'erros' => ['dias' => $mensagem]]);
        }

        $resultado = $this->os_model->atualizarGarantiaDoItem($tipo, $idOs, $idItem, $dias);
        if (! $resultado['ok']) {
            return $this->responderOsJson((int) $resultado['status'], ['result' => false, 'message' => $resultado['message']]);
        }

        log_info('Alterou o snapshot de garantia de um item da OS. ID (OS): ' . $idOs . ', vínculo: ' . $idItem);
        return $this->responderOsJson(200, [
            'result' => true,
            'message' => $resultado['message'],
            'html' => $this->trechosDaOs($idOs, $this->input->post('aba')),
        ]);
    }

    public function adicionarProduto()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        // Política comercial de OS: novos descontos por item não são aceitos.
        // Apenas a remoção explícita de um desconto já existente (valor 0) é permitida,
        // para migrar a operação para o desconto geral.
        $descontoItem = trim((string) ($this->input->post('descontoItem') ?? ''));
        if ($descontoItem !== '') {
            $descontoItemValor = valorDecimal($descontoItem);
            if ($descontoItemValor === null || abs((float) $descontoItemValor) > 0.0) {
                $mensagem = 'O desconto por item não é mais aplicado a OS. Use o desconto geral da OS.';
                return $this->responderOsJson(422, ['result' => false, 'message' => $mensagem, 'erros' => ['descontoItem' => $mensagem]]);
            }
        }

        $idOs = (int) $this->input->post('idOsProduto');
        if ($idOs <= 0) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'OS inválida.']);
        }
        if (! $this->os_model->isEditable($idOs)) {
            return $this->responderOsJson(409, ['result' => false, 'message' => 'Esta OS não pode mais ser alterada.']);
        }

        $this->load->library('form_validation');
        $preco = trim((string) ($this->input->post('preco') ?? ''));
        if (strpos($preco, ',') !== false) {
            $preco = str_replace(',', '.', str_replace('.', '', $preco));
            $_POST['preco'] = $preco;
        }

        if ($this->form_validation->run('adicionar_produto_os') === false) {
            $erros = array_map('strip_tags', $this->form_validation->error_array());

            return $this->responderOsJson(422, ['result' => false, 'erros' => $erros, 'message' => 'Verifique os campos destacados.']);
        }

        $preco = $this->input->post('preco');
        $quantidadeRaw = trim((string) $this->input->post('quantidade'));
        if (! preg_match('/^[1-9][0-9]*$/', $quantidadeRaw)) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Quantidade inválida.']);
        }
        $quantidade = (int) $quantidadeRaw;
        $precoNumero = valorDecimal($preco);
        if ($precoNumero === null || (float) $precoNumero < 0) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Preço inválido.']);
        }
        $precoNumero = round((float) $precoNumero, 2);
        [$descontoItem, $errosDesconto] = osDescontoDoItem(
            round($precoNumero * $quantidade, 2),
            $this->input->post('tipoDescontoItem'),
            $this->input->post('descontoItem')
        );
        if ($errosDesconto !== []) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Confira os campos destacados.', 'erros' => $errosDesconto]);
        }

        $produto = $this->input->post('idProduto');
        $this->load->model('produtos_model');
        $produtoData = $this->produtos_model->getById($produto);
        if ($produtoData === null) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Produto não encontrado.']);
        }

        $custoUnitario = isset($produtoData->precoCompra) ? (float) $produtoData->precoCompra : 0.0;
        $data = [
            'quantidade' => $quantidade,
            'subTotal' => $descontoItem['subTotal'],
            'produtos_id' => $produto,
            'preco' => $precoNumero,
            'custo_unitario' => $custoUnitario,
            'custo_total' => round($custoUnitario * $quantidade, 2),
            'os_id' => $idOs,
        ];
        if ($descontoItem['desconto'] > 0) {
            $data['desconto'] = $descontoItem['desconto'];
            $data['tipo_desconto'] = $descontoItem['tipo_desconto'];
        }

        $os = $this->os_model->getById($idOs);
        if ($os === null) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'OS não encontrada.']);
        }

        $resultado = $this->os_model->adicionarProdutoAOs(
            $data,
            $idOs,
            (int) $produto,
            $quantidade,
            (bool) $this->data['configuration']['control_estoque'],
            $this->input->post('tipoDescontoItem'),
            $this->input->post('descontoItem')
        );

        if (! $resultado['ok']) {
            return $this->responderOsJson((int) $resultado['status'], [
                'result' => false,
                'message' => $resultado['message'],
                'erros' => $resultado['erros'] ?? [],
            ]);
        }

        log_info('Adicionou produto a uma OS. ID (OS): ' . $idOs);

        return $this->responderOsJson(200, ['result' => true, 'message' => 'Produto adicionado à OS.', 'html' => $this->trechosDaOs($idOs, $this->input->post('aba'))]);
    }

    public function descontoProduto()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $this->descontoDoItem('produto');
    }

    public function descontoServico()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $this->descontoDoItem('servico');
    }

    private function osParaDescontoDoItem(): ?object
    {
        $idOs = (int) $this->input->post('idOs');
        if ($idOs <= 0) {
            $this->responderOsJson(422, ['result' => false, 'message' => 'OS inválida.']);
            return null;
        }

        $os = $this->os_model->getById($idOs);
        if ($os === null) {
            $this->responderOsJson(404, ['result' => false, 'message' => 'OS não encontrada.']);
            return null;
        }
        if (! $this->os_model->isEditable($idOs)) {
            $this->responderOsJson(409, ['result' => false, 'message' => 'Esta OS não pode mais ser alterada.']);
            return null;
        }

        return $os;
    }

    private function descontoDoItem(string $tipo): void
    {
        $os = $this->osParaDescontoDoItem();
        if ($os === null) {
            return;
        }

        $valor = $this->input->post('descontoItem');
        if (! is_scalar($valor) || trim((string) $valor) === '') {
            $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Confira os campos destacados.',
                'erros' => ['descontoItem' => 'Informe o desconto, ou 0 para tirar.'],
            ]);
            return;
        }

        // Política comercial: novos descontos por item não são aceitos nas OS.
        // Apenas a remoção explícita de um desconto já existente (valor 0) é
        // permitida, para migrar a operação para o desconto geral.
        $descontoValor = valorDecimal($valor);
        if ($descontoValor !== null && abs((float) $descontoValor) > 0.0) {
            $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Novos descontos por item não são aceitos. Use o desconto geral da OS.',
                'erros' => ['descontoItem' => 'Novos descontos por item não são aceitos. Use o desconto geral da OS.'],
            ]);
            return;
        }

        $resultado = $this->os_model->atualizarDescontoDoItem(
            $tipo,
            (int) $os->idOs,
            (int) $this->input->post('idItem'),
            $this->input->post('tipoDescontoItem'),
            $valor
        );
        if (! $resultado['ok']) {
            $this->responderOsJson((int) $resultado['status'], [
                'result' => false,
                'message' => $resultado['message'],
                'erros' => $resultado['erros'] ?? [],
            ]);
            return;
        }

        $mensagem = (float) ($resultado['desconto']['desconto'] ?? 0) > 0
            ? 'Desconto do item aplicado.'
            : 'Desconto do item removido.';
        $this->responderOsJson(200, [
            'result' => true,
            'message' => $mensagem,
            'html' => $this->trechosDaOs((int) $os->idOs, $this->input->post('aba')),
            'totais' => $this->os_model->totais($this->os_model->getById((int) $os->idOs)),
        ]);
    }

    public function excluirProduto()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['result' => false, 'message' => 'Você não tem permissão para editar O.S.']));
        }

        $idOs = (int) $this->input->post('idOs');
        $idItem = (int) $this->input->post('idItem');
        if ($idOs <= 0 || $idItem <= 0) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(422)
                ->set_output(json_encode(['result' => false, 'message' => 'Produto da OS inválido.']));
        }

        $os = $this->os_model->getById($idOs);
        if ($os === null) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(404)
                ->set_output(json_encode(['result' => false, 'message' => 'OS não encontrada.']));
        }

        if (! $this->os_model->isEditable($idOs)) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(409)
                ->set_output(json_encode(['result' => false, 'message' => 'Esta OS não pode mais ser alterada.']));
        }

        $resultado = $this->os_model->excluirProdutoDaOs(
            $idOs,
            $idItem,
            (bool) $this->data['configuration']['control_estoque']
        );

        if (! $resultado['ok']) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header((int) $resultado['status'])
                ->set_output(json_encode(['result' => false, 'message' => $resultado['message']]));
        }

        log_info('Removeu produto de uma OS. ID (OS): ' . $idOs . ', vínculo: ' . $idItem);

        return $this->responderOsJson(200, ['result' => true, 'message' => $resultado['message'], 'html' => $this->trechosDaOs($idOs, $this->input->post('aba'))]);
    }

    public function adicionarServico()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        // Política comercial de OS: novos descontos por item não são aceitos.
        $descontoItem = trim((string) ($this->input->post('descontoItem') ?? ''));
        if ($descontoItem !== '') {
            $descontoItemValor = valorDecimal($descontoItem);
            if ($descontoItemValor === null || abs((float) $descontoItemValor) > 0.0) {
                $mensagem = 'O desconto por item não é mais aplicado a OS. Use o desconto geral da OS.';
                return $this->responderOsJson(422, ['result' => false, 'message' => $mensagem, 'erros' => ['descontoItem' => $mensagem]]);
            }
        }

        $idOsServico = (int) $this->input->post('idOsServico');
        if ($idOsServico <= 0) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'OS inválida.']);
        }
        if (! $this->os_model->isEditable($idOsServico)) {
            return $this->responderOsJson(409, ['result' => false, 'message' => 'Esta OS não pode mais ser alterada.']);
        }

        $this->load->library('form_validation');
        $preco = trim((string) ($this->input->post('preco') ?? ''));
        if (strpos($preco, ',') !== false) {
            $preco = str_replace(',', '.', str_replace('.', '', $preco));
            $_POST['preco'] = $preco;
        }

        if ($this->form_validation->run('adicionar_servico_os') === false) {
            $erros = array_map('strip_tags', $this->form_validation->error_array());

            return $this->responderOsJson(422, ['result' => false, 'erros' => $erros, 'message' => 'Verifique os campos destacados.']);
        }

        $preco = $this->input->post('preco');
        $quantidade = osNumero($this->input->post('quantidade'));
        $precoNumero = valorDecimal($preco);
        if ($quantidade === null || $quantidade <= 0 || $precoNumero === null || (float) $precoNumero < 0) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Quantidade ou preço inválido.']);
        }
        $quantidade = (float) $quantidade;
        $precoNumero = round((float) $precoNumero, 2);
        [$descontoItem, $errosDesconto] = osDescontoDoItem(
            round($precoNumero * $quantidade, 2),
            $this->input->post('tipoDescontoItem'),
            $this->input->post('descontoItem')
        );
        if ($errosDesconto !== []) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Confira os campos destacados.', 'erros' => $errosDesconto]);
        }

        $this->load->model('servicos_model');
        $servicoId = $this->input->post('idServico');
        $servicoData = $this->servicos_model->getById($servicoId);
        if ($servicoData === null) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Serviço não encontrado.']);
        }

        $os = $this->os_model->getById($idOsServico);
        if ($os === null) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'OS não encontrada.']);
        }

        $data = [
            'servicos_id' => $servicoId,
            'quantidade' => $quantidade,
            'preco' => $precoNumero,
            'os_id' => $idOsServico,
            'subTotal' => $descontoItem['subTotal'],
        ];
        if ($descontoItem['desconto'] > 0) {
            $data['desconto'] = $descontoItem['desconto'];
            $data['tipo_desconto'] = $descontoItem['tipo_desconto'];
        }

        $resultado = $this->os_model->adicionarServicoAOs(
            $data,
            $idOsServico,
            (int) $servicoId,
            $quantidade,
            $this->input->post('tipoDescontoItem'),
            $this->input->post('descontoItem')
        );

        if (! $resultado['ok']) {
            return $this->responderOsJson((int) $resultado['status'], [
                'result' => false,
                'message' => $resultado['message'],
                'erros' => $resultado['erros'] ?? [],
            ]);
        }

        log_info('Adicionou serviço a uma OS. ID (OS): ' . $idOsServico);

        return $this->responderOsJson(200, ['result' => true, 'message' => 'Serviço adicionado à OS.', 'html' => $this->trechosDaOs($idOsServico, $this->input->post('aba'))]);
    }

    public function excluirServico()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['result' => false, 'message' => 'Você não tem permissão para editar O.S.']));
        }

        $idOs = (int) $this->input->post('idOs');
        $idItem = (int) $this->input->post('idItem');
        if ($idOs <= 0 || $idItem <= 0) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(422)
                ->set_output(json_encode(['result' => false, 'message' => 'Serviço da OS inválido.']));
        }

        $os = $this->os_model->getById($idOs);
        if ($os === null) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(404)
                ->set_output(json_encode(['result' => false, 'message' => 'OS não encontrada.']));
        }

        if (! $this->os_model->isEditable($idOs)) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(409)
                ->set_output(json_encode(['result' => false, 'message' => 'Esta OS não pode mais ser alterada.']));
        }

        $resultado = $this->os_model->excluirServicoDaOs($idOs, $idItem);
        if (! $resultado['ok']) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header((int) $resultado['status'])
                ->set_output(json_encode(['result' => false, 'message' => $resultado['message']]));
        }

        log_info('Removeu serviço de uma OS. ID (OS): ' . $idOs . ', vínculo: ' . $idItem);

        return $this->responderOsJson(200, ['result' => true, 'message' => $resultado['message'], 'html' => $this->trechosDaOs($idOs, $this->input->post('aba'))]);
    }

    public function anexar()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $this->load->library('upload');
        $this->load->library('image_lib');

        // idOsServico compõe o caminho do diretório: sem a normalização para
        // inteiro, "../.." escaparia de assets/anexos.
        $idOsServico = (int) $this->input->post('idOsServico');

        if ($idOsServico <= 0 || ! $this->os_model->getById($idOsServico)) {
            $this->responderOsJson(404, ['result' => false, 'message' => 'OS não encontrada.']);
            exit();
        }

        $directory = FCPATH . 'assets' . DIRECTORY_SEPARATOR . 'anexos' . DIRECTORY_SEPARATOR . date('m-Y') . DIRECTORY_SEPARATOR . 'OS-' . $idOsServico;

        // If it exist, check if it's a directory
        if (! is_dir($directory . DIRECTORY_SEPARATOR . 'thumbs')) {
            // make directory for images and thumbs
            try {
                mkdir($directory . DIRECTORY_SEPARATOR . 'thumbs', 0755, true);
            } catch (Exception $e) {
                $this->responderOsJson(500, ['result' => false, 'message' => 'Não foi possível preparar o diretório de anexos.']);
                exit();
            }
        }

        $upload_conf = [
            'upload_path' => $directory,
            'allowed_types' => 'jpg|png|gif|jpeg|JPG|PNG|GIF|JPEG|pdf|PDF|cdr|CDR|docx|DOCX|txt', // formatos permitidos para anexos de os
            'max_size' => 0,
        ];

        $this->upload->initialize($upload_conf);

        foreach ($_FILES['userfile'] as $key => $val) {
            $i = 1;
            foreach ($val as $v) {
                $field_name = 'file_' . $i;
                $_FILES[$field_name][$key] = $v;
                $i++;
            }
        }
        unset($_FILES['userfile']);

        $error = [];
        $success = [];

        foreach ($_FILES as $field_name => $file) {
            if (! $this->upload->do_upload($field_name)) {
                $error['upload'][] = $this->upload->display_errors();
            } else {
                $upload_data = $this->upload->data();

                // Gera um nome de arquivo aleatório mantendo a extensão original
                $new_file_name = uniqid() . '.' . pathinfo($upload_data['file_name'], PATHINFO_EXTENSION);
                $new_file_path = $upload_data['file_path'] . $new_file_name;

                rename($upload_data['full_path'], $new_file_path);

                if ($upload_data['is_image'] == 1) {
                    $resize_conf = [
                        'source_image' => $new_file_path,
                        'new_image' => $upload_data['file_path'] . 'thumbs' . DIRECTORY_SEPARATOR . 'thumb_' . $new_file_name,
                        'width' => 200,
                        'height' => 125,
                    ];

                    $this->image_lib->initialize($resize_conf);

                    if (! $this->image_lib->resize()) {
                        $error['resize'][] = $this->image_lib->display_errors();
                    } else {
                        $success[] = $upload_data;
                        $this->load->model('Os_model');
                        $result = $this->Os_model->anexar($idOsServico, $new_file_name, base_url('assets' . DIRECTORY_SEPARATOR . 'anexos' . DIRECTORY_SEPARATOR . date('m-Y') . DIRECTORY_SEPARATOR . 'OS-' . $idOsServico), 'thumb_' . $new_file_name, $directory);
                        if (! $result) {
                            $error['db'][] = 'Erro ao inserir no banco de dados.';
                        }
                    }
                } else {
                    $success[] = $upload_data;

                    $this->load->model('Os_model');

                    $result = $this->Os_model->anexar($idOsServico, $new_file_name, base_url('assets' . DIRECTORY_SEPARATOR . 'anexos' . DIRECTORY_SEPARATOR . date('m-Y') . DIRECTORY_SEPARATOR . 'OS-' . $idOsServico), '', $directory);
                    if (! $result) {
                        $error['db'][] = 'Erro ao inserir no banco de dados.';
                    }
                }
            }
        }

        if (count($error) > 0) {
            $this->responderOsJson(422, ['result' => false, 'message' => 'Ocorreu um erro ao processar os arquivos.', 'erros' => $error]);
        } else {
            log_info('Adicionou anexo(s) a uma OS. ID (OS): ' . $idOsServico);
            $this->responderOsJson(200, ['result' => true, 'message' => 'Arquivo(s) anexado(s) com sucesso.', 'html' => $this->trechosDaOs((int) $idOsServico, $this->input->post('aba'))]);
        }
    }

    public function excluirAnexo($id = null)
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $anexoId = is_numeric($id) ? (int) $id : (int) $this->input->post('idItem');
        $idOs = (int) $this->input->post('idOs');

        if ($anexoId <= 0) {
            $this->responderOsJson(422, ['result' => false, 'message' => 'Anexo inválido.']);
            return;
        }

        $file = $this->db->where('idAnexos', $anexoId)->get('anexos', 1)->row();
        if ($file === null) {
            $this->responderOsJson(404, ['result' => false, 'message' => 'Anexo não encontrado.']);
            return;
        }

        if (is_file($file->path . DIRECTORY_SEPARATOR . $file->anexo)) {
            @unlink($file->path . DIRECTORY_SEPARATOR . $file->anexo);
        } else {
            log_message('warning', 'excluirAnexo: arquivo ausente no disco para o anexo ' . $anexoId);
        }

        if ($file->thumb != null && is_file($file->path . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . $file->thumb)) {
            @unlink($file->path . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . $file->thumb);
        }

        if ($this->os_model->delete('anexos', 'idAnexos', $anexoId) == true) {
            log_info('Removeu anexo de uma OS. ID (OS): ' . $idOs);
            $this->responderOsJson(200, ['result' => true, 'message' => 'Anexo excluído com sucesso.', 'html' => $this->trechosDaOs($idOs, $this->input->post('aba'))]);
        } else {
            $this->responderOsJson(500, ['result' => false, 'message' => 'Erro ao tentar excluir anexo.']);
        }
    }

    public function downloadanexo($id = null)
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }

        if ($id != null && is_numeric($id)) {
            $this->db->where('idAnexos', $id);
            $file = $this->db->get('anexos', 1)->row();

            $this->load->library('zip');
            $path = $file->path;
            $this->zip->read_file($path . '/' . $file->anexo);
            $this->zip->download('file' . date('d-m-Y-H.i.s') . '.zip');
        }
    }

    public function adicionarDesconto()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $idOs = filter_var($this->input->post('idOs'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($idOs === false) {
            return $this->responderOsJson(422, ['result' => false, 'erros' => ['idOs' => 'Informe uma OS válida.'], 'message' => 'Informe uma OS válida.']);
        }

        $os = $this->os_model->getById($idOs);
        if ($os === null) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'OS não encontrada.']);
        }

        if (! $this->os_model->isEditable($idOs)) {
            return $this->responderOsJson(409, ['result' => false, 'message' => 'Esta OS não pode mais ser alterada.', 'erros' => ['_geral' => 'Esta OS não pode mais ser alterada.']]);
        }

        // O total é sempre calculado no servidor a partir dos itens da OS:
        // o campo "resultado" enviado pelo navegador é ignorado, para que um
        // desconto não possa ser maior que o bruto nem calculado errado.
        $totais = $this->os_model->totais($os);
        [$data, $erros] = osCalcularDesconto((float) $totais['bruto'], $this->input->post('tipoDesconto'), $this->input->post('desconto'));
        if ($erros !== []) {
            return $this->responderOsJson(422, ['result' => false, 'erros' => $erros, 'message' => (string) reset($erros)]);
        }

        if ($this->os_model->edit('os', $data, 'idOs', $idOs) == true) {
            log_info('Adicionou um desconto na OS. ID: ' . $idOs);

            return $this->responderOsJson(200, ['result' => true, 'message' => 'Desconto aplicado.', 'html' => $this->trechosDaOs($idOs, $this->input->post('aba'))]);
        }

        log_info('Ocorreu um erro ao tentar adicionar desconto a OS: ' . $idOs);

        return $this->responderOsJson(500, ['result' => false, 'message' => 'Não foi possível salvar o desconto.']);
    }

    public function faturar()
    {
        $responder = function (array $corpo, int $status = 200) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header($status)
                ->set_output(json_encode($corpo, JSON_UNESCAPED_UNICODE));
        };

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $responder([
                'result' => false,
                'message' => 'Você não tem permissão para faturar O.S.',
                'erros' => ['_geral' => 'Você não tem permissão para faturar O.S.'],
            ], 403);
        }

        $post = (array) $this->input->post();
        $osId = filter_var($post['os_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($osId === false) {
            return $responder([
                'result' => false,
                'message' => 'Informe uma OS válida.',
                'erros' => ['os_id' => 'Informe uma OS válida.'],
            ], 422);
        }

        if (! $this->db->trans_begin()) {
            return $responder([
                'result' => false,
                'message' => 'Não foi possível iniciar o faturamento.',
                'erros' => ['_geral' => 'Não foi possível iniciar o faturamento.'],
            ], 500);
        }

        try {
            // Serializa faturamentos concorrentes da mesma OS antes de inserir a receita.
            $osBloqueada = $this->db->query('SELECT * FROM os WHERE idOs = ? FOR UPDATE', [$osId])->row();
            if (! $osBloqueada) {
                $this->db->trans_rollback();
                return $responder([
                    'result' => false,
                    'message' => 'OS não encontrada.',
                    'erros' => ['_geral' => 'OS não encontrada.'],
                ], 404);
            }

            if ($this->os_model->faturamentoRealDaOs($osBloqueada)['faturado_real']) {
                $this->db->trans_rollback();
                return $responder([
                    'result' => false,
                    'message' => 'Esta OS já está faturada.',
                    'erros' => ['_geral' => 'Esta OS já está faturada.'],
                ], 409);
            }
            if ((string) $osBloqueada->status === 'Cancelado') {
                $this->db->trans_rollback();
                return $responder([
                    'result' => false,
                    'message' => 'Não é possível faturar uma OS cancelada.',
                    'erros' => ['_geral' => 'Não é possível faturar uma OS cancelada.'],
                ], 422);
            }

            $os = $this->os_model->getById($osId);
            if (! $os) {
                $this->db->trans_rollback();
                return $responder([
                    'result' => false,
                    'message' => 'OS não encontrada.',
                    'erros' => ['_geral' => 'OS não encontrada.'],
                ], 404);
            }

            $totais = $this->os_model->totais($os);
            [$lancamento, $erros] = osFaturaDoFormulario(
                $post,
                $os,
                $totais,
                (int) $this->session->userdata('id_admin')
            );
            if ($erros !== []) {
                $this->db->trans_rollback();
                return $responder([
                    'result' => false,
                    'message' => 'Revise os dados do faturamento.',
                    'erros' => $erros,
                ], 422);
            }

            if (! $this->db->insert('lancamentos', $lancamento)) {
                throw new RuntimeException('Falha ao inserir o lançamento da OS.');
            }
            $idLancamento = (int) $this->db->insert_id();
            if ($idLancamento < 1) {
                throw new RuntimeException('O lançamento da OS não recebeu identificador.');
            }

            // OPS-03: faturamento registra a operação financeira real e PRESERVA o status
            // operacional anterior, sem alterar dataEntrega, sem concluir compromisso técnico
            // e sem escrever transição de status fictícia em os_historico.
            $atualizacao = [
                'faturado' => 1,
                'lancamento' => $idLancamento,
                'valorTotal' => max(0.0, (float) $totais['bruto']),
                'desconto' => max(0.0, (float) $totais['desconto']),
                'valor_desconto' => max(0.0, (float) $totais['total']),
            ];
            if ($this->db->field_exists('revisao_faturamento_pendente', 'os')) {
                $atualizacao['revisao_faturamento_pendente'] = 0;
            }
            if (! $this->db->where('idOs', $osId)->update('os', $atualizacao)) {
                throw new RuntimeException('Falha ao atualizar a OS após inserir o lançamento.');
            }

            if (! $this->db->trans_status()) {
                throw new RuntimeException('Falha ao confirmar o faturamento da OS.');
            }

            $this->db->trans_commit();
            if (Email_queue_policy::automaticEventAllowed($this->data['configuration'], 'faturamento')) {
                $osFatAtualizada = $this->os_model->getById((int) $osId);
                if ($osFatAtualizada) $this->dispararNotificacaoEventoOs($osFatAtualizada, 'faturamento', $idLancamento);
            }
            $this->session->set_flashdata('success', 'OS faturada com sucesso!');

            return $responder([
                'result' => true,
                'message' => 'OS faturada com sucesso!',
                'redirecionar' => site_url('os/visualizar/' . $osId),
            ]);
        } catch (Throwable $e) {
            $this->db->trans_rollback();
            log_message('error', 'Falha transacional ao faturar OS ' . (int) $osId . ': ' . $e->getMessage());

            return $responder([
                'result' => false,
                'message' => 'Não foi possível concluir o faturamento. Nenhuma alteração foi mantida.',
                'erros' => ['_geral' => 'Não foi possível concluir o faturamento. Nenhuma alteração foi mantida.'],
            ], 500);
        }
    }

    /**
     * Registra explicitamente a entrega física real do equipamento da OS (OPS-04).
     * Operação autorizada (eOs), transacional (FOR UPDATE), protegida por CSRF,
     * idempotente e independente do status operacional e do faturamento.
     */
    public function confirmarEntrega()
    {
        $this->executarEntregaOs(false);
    }

    /**
     * Regulariza a data efetiva de uma OS com indicação legada de entrega sem data comprovada.
     * Nunca sobrescreve data efetiva já registrada nem altera o status operacional.
     */
    public function corrigirEntregaLegada()
    {
        $this->executarEntregaOs(true);
    }

    private function executarEntregaOs(bool $correcaoLegado): void
    {
        $responder = function (array $corpo, int $status = 200) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header($status)
                ->set_output(json_encode($corpo, JSON_UNESCAPED_UNICODE));
        };

        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            $responder([
                'result' => false,
                'message' => 'Você não tem permissão para registrar a entrega desta OS.',
                'erros' => ['_geral' => 'Você não tem permissão para registrar a entrega desta OS.'],
            ], 403);
            return;
        }

        $post = (array) $this->input->post();
        $osId = filter_var($post['idOs'] ?? ($post['os_id'] ?? null), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($osId === false) {
            $responder([
                'result' => false,
                'message' => 'Informe uma OS válida.',
                'erros' => ['idOs' => 'Informe uma OS válida.'],
            ], 422);
            return;
        }

        $observacao = is_scalar($post['entrega_observacao'] ?? null) ? trim((string) $post['entrega_observacao']) : null;
        if ($observacao === '') {
            $observacao = null;
        }

        $operadorId = (int) $this->session->userdata('id_admin') ?: null;
        $resultado = $this->os_model->registrarEntregaFisica((int) $osId, $operadorId, $observacao, $correcaoLegado);
        if (! ($resultado['ok'] ?? false)) {
            $responder([
                'result' => false,
                'message' => (string) ($resultado['message'] ?? 'Não foi possível registrar a entrega.'),
                'erros' => ['_geral' => (string) ($resultado['message'] ?? 'Não foi possível registrar a entrega.')],
            ], (int) ($resultado['status'] ?? 500));
            return;
        }

        $jaEntregue = (bool) ($resultado['ja_entregue'] ?? false);
        $eventRecordId = (int) ($resultado['id_entrega'] ?? $resultado['id'] ?? 0);
        if (! $jaEntregue) {
            $prefixoLog = $correcaoLegado ? 'ENTREGA_LEGADA_DATA' : 'ENTREGA';
            log_info($prefixoLog . ': OS #' . (int) $osId . ' entregue fisicamente em ' . (string) $resultado['dataEntrega'] . ' pelo usuário #' . (int) ($operadorId ?? 0));

            // Seção 14: notificação somente após entrega efetivamente concluída e se configurada pelo admin (fail-closed).
            if (Email_queue_policy::automaticEventAllowed($this->data['configuration'], 'entrega')) {
                $osAtualizada = $this->os_model->getById((int) $osId);
                if ($osAtualizada) {
                    $this->dispararNotificacaoEventoOs($osAtualizada, 'entrega', $eventRecordId > 0 ? $eventRecordId : (int) $osId);
                }
            }
        }

        $aba = is_scalar($post['aba'] ?? null) ? (string) $post['aba'] : 'resumo';
        $responder([
            'result' => true,
            'ja_entregue' => $jaEntregue,
            'message' => (string) $resultado['message'],
            'entrega' => $resultado,
            'recarregar' => true,
            'html' => $this->trechosDaOs((int) $osId, $aba),
        ], 200);
    }

    private function dispararNotificacaoEventoOs(object $os, string $evento, ?int $eventRecordId = null): void
    {
        $this->load->model('usuarios_model');
        $tecnico = ! empty($os->usuarios_id) ? $this->usuarios_model->getById($os->usuarios_id) : null;
        $emitente = $this->mapos_model->getEmitente();
        $config = $this->data['configuration'];
        $recipients = Email_queue_policy::recipients($config, $os->email ?? null, $tecnico->email ?? null, $emitente->email ?? null);
        if ($recipients === [] || ! isset($emitente->email) || ! $eventRecordId) return;
        $body = $this->load->view('os/emails/os', ['result'=>$os,'produtos'=>$this->os_model->getProdutos((int)$os->idOs),'servicos'=>$this->os_model->getServicos((int)$os->idOs),'emitente'=>$emitente], true);
        $this->load->library('email_delivery_service');
        $identity = $evento === 'faturamento'
            ? 'payment:' . $eventRecordId . ':' . (string) ($os->lancamento ?? $eventRecordId)
            : 'delivery:' . $eventRecordId . ':' . (string) ($os->dataEntrega ?? 'confirmed');
        foreach ($recipients as $recipient) {
            $role = strcasecmp((string) $recipient, (string) ($os->email ?? '')) === 0 ? 'cliente'
                : (strcasecmp((string) $recipient, (string) ($tecnico->email ?? '')) === 0 ? 'tecnico' : 'emitente');
            $this->email_delivery_service->automaticEvent($config, (int) $os->idOs, $evento, $identity, $role, (string) $recipient, $body,
                ['From'=>$emitente->email,'Subject'=>($evento === 'entrega' ? 'Entrega' : 'Faturamento') . ' da Ordem de Serviço #' . (int) $os->idOs,'Return-Path'=>'']);
        }
    }

    /**
     * Payload das ações de compromisso. A validação vive em
     * `osEntradaDeCompromissoDoPost()` (helper puro) para que web, API e testes
     * confiram exatamente as mesmas regras; aqui só entra o autor da sessão, que o
     * helper não pode conhecer.
     *
     * @return array{entrada:array<string,mixed>, os_id:?int, erros:array<string,string>}
     */
    private function entradaDeCompromisso(array $post, bool|string $exigeAcordo): array
    {
        // A classe precisa estar carregada antes de ler a constante: bibliotecas do
        // CodeIgniter não têm autoload de classe e `Os_compromisso_service::ETAPAS`
        // aqui sem require fataliza em 500 (reproduzido no smoke autenticado).
        require_once APPPATH . 'libraries/Os_compromisso_service.php';
        $resultado = osEntradaDeCompromissoDoPost(
            $post,
            $exigeAcordo,
            Os_compromisso_service::ETAPAS,
            Os_compromisso_service::SITUACOES
        );
        $resultado['entrada']['usuarios_id'] = (int) $this->session->userdata('id_admin') ?: null;

        return $resultado;
    }

    /**
     * POST os/renegociarPrazo — substitui a promessa vigente por outra.
     *
     * HOM-16-R1: o aceite do cliente deixou de ser condição para MOVER o prazo
     * operacional. O que continua obrigatório é a fidelidade: a situação real do
     * contato (concordou, aguardando, não localizado, não concordou, ainda não
     * contatado) e o motivo. `acordo_cliente` marca o ciclo como acordado quando o
     * operador afirma isso de fato; vazio significa "mudei a data sem aceite", e é
     * assim que o Radar continua lendo (sem crédito fictício). A data antiga fica
     * preservada no histórico como linha `renegociado`; se a nova reserva falhar,
     * nada é gravado.
     */
    public function renegociarPrazo()
    {
        if (! $this->permite('eOs') || ! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para renegociar prazos.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }
        $pedido = $this->entradaDeCompromisso((array) $this->input->post(), 'situacao');
        $entrada = $pedido['entrada'];
        $osId = $pedido['os_id'];
        $erros = $pedido['erros'];
        if ($erros !== [] || $osId === null) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Revise os campos da renegociação.', 'erros' => $erros]);
        }
        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);
        $resultado = $servico->negociar($osId, $entrada);
        if (! ($resultado['ok'] ?? false)) {
            $codigoConflito = (string) ($resultado['codigo'] ?? '');
            $ehConflito = in_array($codigoConflito, ['conflito_agenda', 'sem_capacidade', 'dia_feriado', 'dia_fechado', 'dia_folga', 'dia_nao_util', 'data_passada', 'urgencia_necessaria', 'capacidade_invalida'], true);

            return $this->responderOsJson($ehConflito ? 409 : 422, [
                'result' => false,
                'message' => (string) ($resultado['mensagem'] ?? 'Não foi possível renegociar o prazo.'),
                'erros' => ['_geral' => (string) ($resultado['mensagem'] ?? 'Renegociação recusada.')],
                'codigo' => $codigoConflito ?: null,
                'sugestao' => $resultado['sugestao'] ?? null,
                // Contrato de conflito estruturado: a UI abre o modal com o mês,
                // a data indisponível e a sugestão, sem perder o que foi digitado.
                'conflito' => $ehConflito ? [
                    'data' => (string) ($resultado['disponibilidade']['data'] ?? ($entrada['data'] ?? '')),
                    'motivo' => $this->motivoDoConflito($codigoConflito, is_array($resultado['situacao'] ?? null) ? $resultado['situacao'] : null),
                    'feriado' => $resultado['situacao']['nome'] ?? null,
                    'url_calendario' => site_url('mapos/calendarioDisponibilidade'),
                    'os_id' => $osId,
                ] : null,
            ]);
        }
        log_info('Renegociou prazo da OS ' . $osId . '.');

        return $this->responderOsJson(200, [
            'result' => true,
            'message' => (string) ($resultado['mensagem'] ?? 'Novo prazo registrado com o acordo do cliente.'),
            'html' => $this->trechosDaOs($osId, 'historico'),
            'tempestiva' => (bool) ($resultado['renegociacao_tempestiva'] ?? false),
            'compromisso' => $resultado['compromisso'] ?? null,
        ]);
    }

    /**
     * POST os/corrigirCompromisso — correção ADMINISTRATIVA de uma promessa
     * registrada errada (uma quarta categoria, distinta de renegociação, de novo
     * compromisso por etapa técnica e de regularização de legado). Exige
     * justificativa e autor; NÃO declara concordância do cliente e NÃO apaga a
     * linha anterior. Por isso não conta como renegociação tempestiva na
     * qualidade: corrigir o próprio erro não pode melhorar o indicador (§4).
     */
    public function corrigirCompromisso()
    {
        if (! $this->permite('eOs') || ! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para corrigir compromissos.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }
        $post = (array) $this->input->post();
        $pedido = $this->entradaDeCompromisso($post, false);
        $osId = $pedido['os_id'];
        if ($osId === null) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Informe uma OS válida.', 'erros' => ['os_id' => 'Informe uma OS válida.']]);
        }
        $motivo = trim((string) ($post['motivo'] ?? ''));
        if ($motivo === '' || trim((string) ($post['data'] ?? '')) === '') {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Correção administrativa exige a nova data e a justificativa do erro.',
                'erros' => ['motivo' => 'Descreva o erro que está sendo corrigido.', 'data' => 'Informe a data correta.'],
            ]);
        }
        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);
        // O autor é sempre o da sessão: o POST não pode escolher quem corrigiu.
        $resultado = $servico->corrigirCompromisso($osId, [
            'data' => $post['data'],
            'motivo' => $motivo,
            'etapa' => $pedido['entrada']['etapa'] ?? null,
            'usuarios_id' => (int) $this->session->userdata('id_admin') ?: null,
        ]);
        if (! ($resultado['ok'] ?? false)) {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => (string) ($resultado['mensagem'] ?? 'Nada foi corrigido.'),
                'erros' => ['_geral' => (string) ($resultado['mensagem'] ?? 'Correção recusada.')],
                'codigo' => $resultado['codigo'] ?? null,
            ]);
        }
        log_info('Corrigiu administrativamente o compromisso da OS ' . $osId . '.');

        return $this->responderOsJson(200, [
            'result' => true,
            'message' => (string) ($resultado['mensagem'] ?? 'Correção administrativa registrada com justificativa.'),
            'html' => $this->trechosDaOs($osId, 'historico'),
            'compromisso' => $resultado['compromisso'] ?? null,
            'renegociacao_tempestiva' => false,
        ]);
    }

    /**
     * POST os/confirmarNegociacao — HOM-16-R1 §6: registrar a resposta do cliente
     * DEPOIS de a data operacional já ter sido movida, sem exigir nenhuma nova
     * alteração de prazo. A confirmação (ou a recusa) entra no histórico com a data e
     * a hora REAIS do registro — nunca retroativas — e só escreve `acordo_cliente`
     * quando o operador afirma que o cliente concordou.
     */
    public function confirmarNegociacao()
    {
        if (! $this->permite('eOs') || ! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para registrar a resposta do cliente.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }
        $post = (array) $this->input->post();
        $pedido = $this->entradaDeCompromisso($post, false);
        $osId = $pedido['os_id'];
        if ($osId === null) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Informe uma OS válida.', 'erros' => ['os_id' => 'Informe uma OS válida.']]);
        }
        $texto = trim((string) ($post['observacoes'] ?? ''));
        if ($texto === '') {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Descreva o que o cliente respondeu.',
                'erros' => ['observacoes' => 'Descreva a resposta do cliente.'],
            ]);
        }
        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);
        $resultado = $servico->confirmarNegociacao($osId, [
            'acordo_cliente' => $post['acordo_cliente'] ?? null,
            'proposta' => $post['proposta'] ?? null,
            'situacao' => $post['situacao'] ?? null,
            'canal' => $post['canal'] ?? null,
            'declaracao' => $texto,
            'usuarios_id' => (int) $this->session->userdata('id_admin') ?: null,
        ]);
        if (! ($resultado['ok'] ?? false)) {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => (string) ($resultado['mensagem'] ?? 'Não foi possível registrar a resposta.'),
                'erros' => ['_geral' => (string) ($resultado['mensagem'] ?? 'Registro recusado.')],
                'codigo' => $resultado['codigo'] ?? null,
            ]);
        }
        log_info('Registrou a resposta do cliente na OS ' . $osId . ' sem alterar prazo.');

        return $this->responderOsJson(200, [
            'result' => true,
            'message' => (string) ($resultado['mensagem'] ?? 'Resposta do cliente registrada.'),
            'html' => $this->trechosDaOs($osId, 'historico'),
            'compromisso' => $resultado['compromisso'] ?? null,
        ]);
    }

    /**
     * POST os/registrarTentativaContato — grava apenas no histórico: a promessa e a
     * data originais continuam valendo e o atraso segue refletido na qualidade
     * (T34). Não é renegociação e não melhora indicador nenhum.
     */
    public function registrarTentativaContato()
    {
        if (! $this->permite('eOs') || ! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para registrar tentativas.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }
        $post = (array) $this->input->post();
        $osId = filter_var($post['os_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($osId === false) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Informe uma OS válida.', 'erros' => ['os_id' => 'Informe uma OS válida.']]);
        }
        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);
        $resultado = $servico->registrarTentativaContato($osId, [
            'observacao' => trim((string) ($post['observacoes'] ?? '')) ?: 'Cliente não localizado.',
            'usuarios_id' => (int) $this->session->userdata('id_admin') ?: null,
        ]);
        if (! ($resultado['ok'] ?? false)) {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => (string) ($resultado['mensagem'] ?? 'Não foi possível registrar a tentativa.'),
                'erros' => ['_geral' => (string) ($resultado['mensagem'] ?? 'Registro recusado.')],
            ]);
        }

        return $this->responderOsJson(200, [
            'result' => true,
            'message' => (string) ($resultado['mensagem'] ?? 'Tentativa registrada; o compromisso original permanece.'),
            'html' => $this->trechosDaOs($osId, 'historico'),
        ]);
    }

    /**
     * POST os/registrarOcorrecao — HOM-16 §6: ocorrência do atendimento no histórico,
     * SEM alterar a promessa. Reaproveita a trilha de histórico do compromisso, então
     * não há tabela paralela nem segunda regra de auditoria. Exige texto e autor da
     * sessão; não toca data, vaga, estoque, financeiro nem notificação.
     */
    public function registrarOcorrecao()
    {
        if (! $this->permite('eOs') || ! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para registrar ocorrências.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }
        $post = (array) $this->input->post();
        $osId = filter_var($post['os_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($osId === false) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Informe uma OS válida.', 'erros' => ['os_id' => 'Informe uma OS válida.']]);
        }
        if (trim((string) ($post['observacoes'] ?? '')) === '') {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Descreva a ocorrência antes de registrar.',
                'erros' => ['observacoes' => 'A ocorrência precisa de uma descrição.'],
            ]);
        }
        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);
        $resultado = $servico->registrarOcorrecao($osId, [
            'observacao' => trim((string) $post['observacoes']),
            'canal' => $post['canal'] ?? null,
            'usuarios_id' => (int) $this->session->userdata('id_admin') ?: null,
        ]);
        if (! ($resultado['ok'] ?? false)) {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => (string) ($resultado['mensagem'] ?? 'Não foi possível registrar a ocorrência.'),
                'erros' => ['_geral' => (string) ($resultado['mensagem'] ?? 'Registro recusado.')],
            ]);
        }

        return $this->responderOsJson(200, [
            'result' => true,
            'message' => (string) ($resultado['mensagem'] ?? 'Ocorrência registrada no histórico.'),
            'html' => $this->trechosDaOs($osId, 'compromissos'),
        ]);
    }

    /**
     * GET os/negociacao/{id} — HOM-21: consultar UMA negociação salva da OS.
     *
     * Somente leitura por construção: não abre transação, não carimba instante, não
     * reserva nem libera dia, não altera `os_compromissos` nem `os_compromisso_historico`.
     * A T20 exige que nada disso aconteça, e o teste de posse é anterior a qualquer
     * leitura — uma negociação de outra OS é recusada com 404, sem dizer que existe.
     */
    public function negociacao()
    {
        $idNegociacao = (int) $this->uri->segment(3);
        if ($idNegociacao < 1) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Informe uma negociação válida.', 'erros' => ['_geral' => 'Informe uma negociação válida.']]);
        }
        if (! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para visualizar as negociações da OS.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }

        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);
        $negociacao = $servico->negociacao($idNegociacao);
        if ($negociacao === null) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'Negociação não encontrada.', 'erros' => ['_geral' => 'Negociação não encontrada.']]);
        }

        $idOs = (int) $negociacao['os_id'];
        $os = $this->os_model->getById($idOs);
        if (! $os || (int) $os->idOs !== $idOs) {
            // Mesma resposta do id inexistente: a tela não tem como distinguir, e um
            // atacante também não aprende se a negociação existe noutra OS.
            return $this->responderOsJson(404, ['result' => false, 'message' => 'Negociação não encontrada.', 'erros' => ['_geral' => 'Negociação não encontrada.']]);
        }

        $publica = [
            'id' => (int) $negociacao['id'],
            'os_id' => (int) $negociacao['os_id'],
            'etapa' => $negociacao['etapa'] ?? '',
            'estado' => $negociacao['estado'] ?? '',
            'urgencia' => $negociacao['urgencia'] ?? '',
            'promessa_anterior' => $negociacao['promessa_anterior'] ?? null,
            'promessa_atual' => $negociacao['promessa_atual'] ?? null,
            'tipo_alteracao' => $negociacao['tipo_alteracao'] ?? null,
            'motivo' => $negociacao['motivo'] ?? null,
            'justificativa' => $negociacao['justificativa'] ?? null,
            'canal' => $negociacao['canal'] ?? null,
            'canal_atual' => $negociacao['canal_atual'] ?? ($negociacao['canal'] ?? null),
            'situacao_original' => $negociacao['situacao_original'] ?? null,
            'situacao_atual' => $negociacao['situacao_atual'] ?? null,
            'acordo_cliente' => $negociacao['acordo_cliente'] ?? null,
            'criado_em' => $negociacao['criado_em'] ?? '',
            'autor' => $negociacao['autor'] ?? null,
            'vigente' => (bool) ($negociacao['vigente'] ?? false),
            'substituida_por' => $negociacao['substituida_por'] ?? null,
            'atualizacoes' => (array) ($negociacao['atualizacoes'] ?? []),
        ];

        return $this->responderOsJson(200, [
            'result' => true,
            'os_id' => $idOs,
            'negociacao' => $publica,
        ]);
    }

    /**
     * POST os/atualizarNegociacao — HOM-22: registrar a resposta do cliente, uma nova
     * tentativa, outro canal, um complemento ou a correção de um dado DEPOIS do
     * salvamento, sem exigir nova data e sem mexer na agenda.
     *
     * A gravação é sempre um evento NOVO na trilha da negociação indicada por
     * `compromisso_id` (nunca um UPDATE), com autor da sessão e hora reais. Isso é o
     * que preserva o registro original e a auditoria: os valores anteriores continuam
     * recuperáveis, e uma correção legítima aparece como correção — não como se o
     * cliente tivesse concordado na data da primeira alteração.
     */
    public function atualizarNegociacao()
    {
        if (! $this->permite('eOs') || ! $this->permite('vOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para atualizar negociações.', 'erros' => ['_geral' => 'Sem permissão.']]);
        }
        $post = (array) $this->input->post();
        $idNegociacao = filter_var($post['compromisso_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($idNegociacao === false) {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Selecione a negociação que deseja atualizar.',
                'erros' => ['compromisso_id' => 'Selecione a negociação correspondente.'],
            ]);
        }
        if (trim((string) ($post['declaracao'] ?? '')) === '') {
            return $this->responderOsJson(422, [
                'result' => false,
                'message' => 'Descreva o que está sendo registrado ou corrigido.',
                'erros' => ['declaracao' => 'Descreva o que está sendo registrado ou corrigido.'],
            ]);
        }

        $this->load->library('Os_compromisso_service');
        $servico = new Os_compromisso_service(['db' => $this->db]);

        // Posse: o `os_id` vindo do formulário é uma AFIRMAÇÃO do cliente. Se a
        // negociação pertence a outra OS, o serviço recusa; se a OS afirmada não é
        // legível para este usuário, nem a consultamos.
        $osAfirmada = filter_var($post['os_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $negociacao = $servico->negociacao($idNegociacao);
        if ($negociacao === null) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'Negociação não encontrada.', 'erros' => ['_geral' => 'Negociação não encontrada.']]);
        }
        $idOs = (int) $negociacao['os_id'];
        if ($osAfirmada !== false && $osAfirmada !== $idOs) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'Negociação não encontrada.', 'erros' => ['_geral' => 'Negociação não encontrada.']]);
        }
        $os = $this->os_model->getById($idOs);
        if (! $os || (int) $os->idOs !== $idOs) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'Negociação não encontrada.', 'erros' => ['_geral' => 'Negociação não encontrada.']]);
        }

        $resultado = $servico->atualizarNegociacao($idNegociacao, [
            'os_id' => $idOs,
            'situacao' => $post['situacao'] ?? null,
            'canal' => $post['canal'] ?? null,
            'motivo' => $post['motivo'] ?? null,
            'declaracao' => $post['declaracao'] ?? null,
            'corrigir' => ! empty($post['corrigir']),
            // O autor é sempre o da sessão: o POST não pode escolher quem registrou.
            'usuarios_id' => (int) $this->session->userdata('id_admin') ?: null,
        ]);
        if (! ($resultado['ok'] ?? false)) {
            $codigo = (string) ($resultado['codigo'] ?? '');
            $status = $codigo === 'negociacao_inexistente' ? 404 : 422;

            return $this->responderOsJson($status, [
                'result' => false,
                'message' => (string) ($resultado['mensagem'] ?? 'Não foi possível atualizar a negociação.'),
                'erros' => ['_geral' => (string) ($resultado['mensagem'] ?? 'Registro recusado.')],
                'codigo' => $codigo !== '' ? $codigo : null,
            ]);
        }
        log_info('Atualizou a negociação ' . $idNegociacao . ' da OS ' . $idOs . ' sem alterar prazo.');

        return $this->responderOsJson(200, [
            'result' => true,
            'message' => (string) ($resultado['mensagem'] ?? 'Negociação atualizada.'),
            'codigo' => $resultado['codigo'] ?? 'negociacao_atualizada',
            'html' => $this->trechosDaOs($idOs, 'compromissos'),
            'negociacao' => $resultado['negociacao'] ?? null,
        ]);
    }

    /**
     * Compromissos da OS para a tela (histórico + vigentes + retirada). Degrada
     * para vazio quando o schema ainda não existe, para a tela da OS continuar
     * funcionando antes da migration.
     *
     * @return array<string,mixed>
     */
    private function compromissosDaOsParaTela(int $idOs): array
    {
        try {
            $this->load->library('Os_compromisso_service');
            $servico = new Os_compromisso_service(['db' => $this->db]);
            $vigente = $servico->compromissoAtivo($idOs);

            $finalizacoes = method_exists($servico, 'finalizacoesDaOs') ? $servico->finalizacoesDaOs($idOs) : [];

            return [
                'disponivel' => true,
                'linhas' => $servico->compromissosDaOs($idOs),
                'transicoes' => $servico->historico($idOs),
                // HOM-16 §6: linha do tempo única, montada pelo serviço (a view não
                // junta tabelas nem inventa evento).
                'linha_do_tempo' => method_exists($servico, 'linhaDoTempo') ? $servico->linhaDoTempo($idOs) : [],
                // HOM-21/22: as negociações com identidade persistente, para os botões
                // "Ver detalhes"/"Atualizar negociação" existirem sem adivinhação.
                'negociacoes' => method_exists($servico, 'negociacoesDaOs') ? $servico->negociacoesDaOs($idOs) : [],
                'vigente' => $vigente,
                'hoje' => $servico->hoje(),
                'finalizacoes' => $finalizacoes,
                'servico' => $servico,
            ];
        } catch (Throwable $e) {
            log_message('error', 'compromissosDaOsParaTela: ' . $e->getMessage());

            return ['disponivel' => false, 'linhas' => [], 'transicoes' => [], 'linha_do_tempo' => [], 'negociacoes' => [], 'vigente' => null, 'hoje' => '', 'finalizacoes' => [], 'servico' => null];
        }
    }

    private function obterListaStatusEmailAutomatico(): array
    {
        return Email_queue_policy::selectedStatuses(
            $this->data['configuration']['os_email_statuses']
                ?? $this->data['configuration']['os_status_email_notify_list']
                ?? null
        );
    }

    private function statusPermiteEmailAutomatico($status): bool
    {
        return is_string($status) && in_array(trim($status), $this->obterListaStatusEmailAutomatico(), true);
    }

    private function deveEnviarEmailAutomaticoPorStatus($statusAnterior, $statusNovo): bool
    {
        return Email_queue_policy::automaticStatusAllowed(
            $this->data['configuration'] ?? [],
            $statusAnterior === null ? null : (string) $statusAnterior,
            (string) $statusNovo
        );
    }

    /**
     * Called only after the OS transaction commits. This synchronous attempt
     * writes a terminal audit claim first and never uses email_queue.
     */
    private function notificarStatusOSUmaVez(int $osId, string $status, array $remetentes, string $eventId, $emitente): void
    {
        if (! isset($emitente->email)) return;
        $this->load->model('usuarios_model');
        $os = $this->os_model->getById($osId);
        $tecnico = $this->usuarios_model->getById($os->usuarios_id);
        $config = $this->data['configuration'] ?? [];
        $identity = $this->email_delivery_service->latestStatusTransitionIdentity($osId, $status);
        $transitionId = (int) substr($identity, strlen('transition:'));
        $body = $this->load->view('os/emails/os', ['result'=>$os,'produtos'=>$this->os_model->getProdutos($osId),'servicos'=>$this->os_model->getServicos($osId),'emitente'=>$emitente], true);
        foreach ($remetentes as $recipient) {
            if (strcasecmp((string) $recipient, (string) ($os->email ?? '')) === 0) $role = 'cliente';
            elseif (strcasecmp((string) $recipient, (string) ($tecnico->email ?? '')) === 0) $role = 'tecnico';
            else $role = 'emitente';
            $this->email_delivery_service->automaticStatus($config, $osId, null, $status, $transitionId, $role, (string) $recipient, $body,
                ['From'=>$emitente->email,'Subject'=>'Ordem de Serviço - Editada','Return-Path'=>'']);
        }
    }

    private function enviarOsPorEmail($idOs, $remetentes, $assunto, ?string $manualNonce = null)
    {
        $data['result'] = $this->os_model->getById($idOs);
        if (! isset($data['result']->email)) return false;
        $data['produtos'] = $this->os_model->getProdutos($idOs);
        $data['servicos'] = $this->os_model->getServicos($idOs);
        $data['emitente'] = $this->mapos_model->getEmitente();
        $issuer = $data['emitente'];
        if (! isset($issuer->email)) return false;
        $body = $this->load->view('os/emails/os', $data, true);
        $this->load->library('email_delivery_service');
        $manualNonce = $manualNonce !== null && $manualNonce !== ''
            ? $manualNonce
            : $this->email_delivery_service->createActionNonce();
        $allAccepted = true;
        foreach (array_values(array_unique($remetentes)) as $recipient) {
            if (! filter_var((string) $recipient, FILTER_VALIDATE_EMAIL)) continue;
            $result = $this->email_delivery_service->manual($manualNonce, 'os:' . (int) $idOs, (string) $recipient, $body, ['From'=>$issuer->email,'Subject'=>$assunto,'Return-Path'=>'']);
            if (($result['state'] ?? '') !== 'accepted') $allAccepted = false;
        }
        return $allAccepted;
    }

    public function adicionarAnotacao()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        $this->load->library('form_validation');
        // O formulário da tela posta "idOs"; a regra histórica da OS chama o
        // campo de "os_id". Normaliza antes de validar para o contrato POST
        // único funcionar nos dois formatos.
        $_POST['os_id'] = $_POST['os_id'] ?? $this->input->post('idOs');

        if ($this->form_validation->run('anotacoes_os') === false) {
            $erros = array_map('strip_tags', $this->form_validation->error_array());

            return $this->responderOsJson(422, ['result' => false, 'erros' => $erros, 'message' => 'Verifique os campos destacados.']);
        }

        $data = [
            'anotacao' => '[' . $this->session->userdata('nome_admin') . '] ' . $this->input->post('anotacao'),
            'data_hora' => date('Y-m-d H:i:s'),
            'os_id' => $this->input->post('os_id'),
        ];

        if ($this->os_model->add('anotacoes_os', $data) == true) {
            log_info('Adicionou anotação a uma OS. ID (OS): ' . $this->input->post('os_id'));

            return $this->responderOsJson(200, ['result' => true, 'message' => 'Anotação adicionada.', 'html' => $this->trechosDaOs((int) $this->input->post('os_id'), $this->input->post('aba'))]);
        }

        return $this->responderOsJson(500, ['result' => false, 'message' => 'Não foi possível salvar a anotação.']);
    }

    public function excluirAnotacao()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'eOs')) {
            return $this->responderOsJson(403, ['result' => false, 'message' => 'Você não tem permissão para editar O.S.']);
        }

        // O formulário da tela posta "idItem"; o campo histórico é "idAnotacao".
        $id = (int) ($this->input->post('idItem') ?: $this->input->post('idAnotacao'));
        $idOs = (int) $this->input->post('idOs');

        if ($id <= 0 || $idOs <= 0) {
            return $this->responderOsJson(422, ['result' => false, 'message' => 'Anotação inválida.']);
        }

        // A anotação precisa pertencer à OS informada: sem isso, um idOs de
        // outra OS editável permitia apagar anotação alheia (IDOR).
        if ($this->os_model->getAnotacaoDaOs($idOs, $id) === null) {
            return $this->responderOsJson(404, ['result' => false, 'message' => 'Anotação não encontrada nesta OS.']);
        }

        if ($this->os_model->delete('anotacoes_os', 'idAnotacoes', $id) == true) {
            log_info('Removeu anotação de uma OS. ID (OS): ' . $idOs);

            return $this->responderOsJson(200, ['result' => true, 'message' => 'Anotação excluída.', 'html' => $this->trechosDaOs($idOs, $this->input->post('aba'))]);
        }

        return $this->responderOsJson(500, ['result' => false, 'message' => 'Não foi possível excluir a anotação.']);
    }
}
