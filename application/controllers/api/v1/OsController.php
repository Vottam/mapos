<?php

defined('BASEPATH') or exit('No direct script access allowed');

require APPPATH . '/libraries/REST_Controller.php';

class OsController extends REST_Controller
{
    public function __construct()
    {
        parent::__construct();

        require_once APPPATH . 'libraries/Email_queue_policy.php';
        $this->load->model('os_model');
        $this->load->model('Api_model');
        $this->load->helper('os');
    }

    public function index_get($id = '')
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'vOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Visualizar Ordens de Serviços',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $where_array = [];

        $pesquisa = trim($this->get('search', true));
        $status = $this->get('status', true);
        $de = $this->get('from', true);
        $ate = $this->get('to', true);

        if ($pesquisa) {
            $where_array['pesquisa'] = $pesquisa;
        }
        if ($status) {
            $where_array['status'] = $status;
        }
        if ($de) {
            $de = explode('/', $de);
            $de = $de[2] . '-' . $de[1] . '-' . $de[0];

            $where_array['de'] = $de;
        }
        if ($ate) {
            $ate = explode('/', $ate);
            $ate = $ate[2] . '-' . $ate[1] . '-' . $ate[0];

            $where_array['ate'] = $ate;
        }

        if (! $id) {
            $perPage = $this->get('perPage', true) ?: 20;
            $page = $this->get('page', true) ? ($this->get('page', true) * $perPage) : 0;
            $start = $page ? ($perPage * $page) : 0;

            $oss = $this->os_model->getOs(
                'os',
                'os.*,
                COALESCE((SELECT SUM(produtos_os.preco * produtos_os.quantidade ) FROM produtos_os WHERE produtos_os.os_id = os.idOs), 0) totalProdutos,
                COALESCE((SELECT SUM(servicos_os.preco * servicos_os.quantidade ) FROM servicos_os WHERE servicos_os.os_id = os.idOs), 0) totalServicos',
                $where_array,
                $perPage,
                $page
            );

            $this->response([
                'status' => true,
                'message' => 'Listando OSs',
                'result' => $oss,
            ], REST_Controller::HTTP_OK);
        }

        $os = $this->os_model->getById($id);
        if ($os !== null) {
            $this->os_model->enriquecerSituacoesIndependentes($os);
            $os->status_operacional = $os->status;
            $os->situacao_faturamento = osSituacaoFaturamento($os)['situacao'];
            $os->situacao_entrega_detalhe = osSituacaoEntrega($os);
        }
        $os->produtos = $this->os_model->getProdutos($id);
        $os->servicos = $this->os_model->getServicos($id);
        $os->anexos = $this->os_model->getAnexos($id);
        $os->anotacoes = $this->os_model->getAnotacoes($id);
        $os->calcTotal = $this->calcTotal($id);
        unset($os->senha);
        $os->totalProdutos = array_sum(array_map(fn ($p) => $p->preco * $p->quantidade, $os->produtos));
        $os->totalServicos = array_sum(array_map(fn ($p) => $p->preco * $p->quantidade, $os->servicos));

        // Montando texto para whatsapp
        if ($return = $this->os_model->valorTotalOS($id)) {
            $totalProdutos = $return['totalProdutos'];
            $totalServico = $return['totalServico'];
        }

        $os->textoWhatsApp = $this->criarTextoWhats($os, $totalProdutos, $totalServico);

        $this->response([
            'status' => true,
            'message' => 'Detalhes da OS',
            'result' => $os,
        ], REST_Controller::HTTP_OK);
    }

    public function index_post()
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'aOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Adicionar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $_POST = (array) json_decode(file_get_contents('php://input'), true);

        $this->load->library('form_validation');
        $this->load->helper(['os', 'status']);

        $statusPost = trim((string) $this->post('status', true));
        if ($this->form_validation->run('os') == false) {
            $this->response([
                'status' => false,
                'message' => validation_errors(),
            ], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
        if (! osStatusOperacionalValido($statusPost)) {
            $this->response([
                'status' => false,
                'message' => 'Status operacional inválido pela API. ' . osMensagemStatusNaoAtribuivel($statusPost),
            ], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }

        $dataInicial = osDataParaBanco($this->post('dataInicial', true));
        // §5/§7: `dataFinal` não é mais uma segunda fonte de prazo na API. Continua
        // aceito no payload (contrato legado) mas como ALIAS da promessa: quem manda
        // só dataFinal está pedindo um prazo, e esse prazo entra pelo caminho canônico
        // — com validação de dia útil, capacidade e histórico. Escrevê-lo direto na
        // coluna criaria duas verdades para o mesmo compromisso.
        $dataFinalAlias = osDataParaBanco($this->post('dataFinal', true));
        $promessaDaApi = osDataParaBanco($this->post('dataPrometida', true)) ?? $dataFinalAlias;
        if ($dataInicial === null || ($promessaDaApi !== null && $promessaDaApi < $dataInicial)) {
            $this->response([
                'status' => false,
                'message' => 'Informe datas válidas para a OS.',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }
        $termoGarantiaId = $this->post('termoGarantia', true);
        $termoGarantiaId = ($termoGarantiaId !== null && $termoGarantiaId !== '') ? $this->post('garantias_id', true) : null;

        $data = [
            'dataInicial' => $dataInicial,
            'clientes_id' => $this->post('clientes_id', true),
            'usuarios_id' => $this->post('usuarios_id', true),
            'garantia' => $this->post('garantia', true),
            'garantias_id' => $termoGarantiaId,
            'descricaoProduto' => $this->post('descricaoProduto', true),
            'defeito' => $this->post('defeito', true),
            'status' => $statusPost,
            'observacoes' => $this->post('observacoes', true),
            'laudoTecnico' => $this->post('laudoTecnico', true),
            'faturado' => 0,
            'garantia_modelo' => 'por_item',
        ];
        $data = $this->os_model->dadosDaTransicaoDeEntrega($data, (object) [
            'status' => null,
            'dataEntrega' => null,
        ]);

        $this->load->library('Os_compromisso_service');
        $compromissoService = new Os_compromisso_service(['db' => $this->db]);
        $prometidaRaw = $this->post('dataPrometida', true);
        $prometida = osDataParaBanco($prometidaRaw) ?? $dataFinalAlias;
        if ($prometidaRaw !== null && trim((string) $prometidaRaw) !== '' && osDataParaBanco($prometidaRaw) === null) {
            $this->response(['status'=>false,'message'=>'Data prometida inválida. Use AAAA-MM-DD.','code'=>'data_invalida'], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
        $prometida ??= ($compromissoService->sugerirData()['data'] ?? null);
        $resultadoCriacao = $compromissoService->criarOsComCompromisso($data, [
            'data' => $prometida,
            'etapa' => $this->post('etapaCompromisso', true) ?: 'diagnostico',
            'urgente' => $this->post('urgente', true) === '1',
            'usuarios_id' => (int) $this->post('usuarios_id', true),
        ]);
        if (! ($resultadoCriacao['ok'] ?? false)) {
            $this->response([
                'status' => false,
                'message' => (string) ($resultadoCriacao['mensagem'] ?? 'Não foi possível criar a OS e sua primeira promessa.'),
                'code' => $resultadoCriacao['codigo'] ?? 'os_commitment_create_failed',
                'sugestao' => $resultadoCriacao['sugestao'] ?? null,
            ], REST_Controller::HTTP_CONFLICT);
            return;
        }
        $id = (int) $resultadoCriacao['os_id'];
        if ($this->db->trans_status() === false) {
            $this->response(['status'=>false,'message'=>'Falha transacional ao criar OS e promessa.'], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }
        $this->log_app('Adicionou uma OS. ID: ' . $id);
        $this->response([
            'status' => true,
            'message' => 'OS adicionada com sucesso.',
            'result' => $this->os_model->getById($id),
            'compromisso' => $resultadoCriacao['compromisso'] ?? null,
        ], REST_Controller::HTTP_CREATED);
    }

    public function index_put($id)
    {
        $usuarioApi = $this->logged_user();
        if (! $this->permission->checkPermission($usuarioApi->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Adicionar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $os = $this->os_model->getById($id);

        if (! $os) {
            $this->response([
                'status' => false,
                'message' => 'Essa OS não existe',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $_POST = (array) json_decode(file_get_contents('php://input'), true);

        if (! isset($_POST['dataInicial']) ||
           ! isset($_POST['dataFinal']) ||
           ! isset($_POST['status']) ||
           ! isset($_POST['clientes_id']) ||
           ! isset($_POST['usuarios_id'])
        ) {
            $this->response([
                'status' => false,
                'message' => 'Preencha os campos obrigatórios',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $statusPut = trim((string) $this->put('status', true));
        $statusAtualOs = (string) ($os->status ?? '');
        // Mantém inalterado um valor legado/histórico já persistido (Faturado,
        // Entregue, Negociação ou Aprovado), sem permitir nova atribuição.
        $mantendoLegado = osStatusNaoAtribuivel($statusPut)
            && osStatusNaoAtribuivel($statusAtualOs)
            && mb_strtolower($statusPut, 'UTF-8') === mb_strtolower($statusAtualOs, 'UTF-8');
        if (! $mantendoLegado && ! osStatusOperacionalValido($statusPut)) {
            $this->response([
                'status' => false,
                'message' => 'Status operacional inválido pela API. ' . osMensagemStatusNaoAtribuivel($statusPut),
            ], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }

        $dataInicial = osDataParaBanco($this->put('dataInicial', true));
        // §5/§7/§9: no PUT, `dataFinal` NÃO pode mover o prazo por fora da renegociação.
        // Antes, um PUT com dataFinal regravava a coluna e a listagem mostrava um
        // compromisso novo sem acordo do cliente, sem histórico e sem validação de
        // capacidade — exatamente a segunda fonte que a missão elimina. O campo continua
        // aceito por contrato, mas é IGNORADO como fonte de prazo: para alterar a
        // promessa o cliente usa dataPrometida, que exige acordo_cliente + motivo (F03).
        if ($dataInicial === null) {
            $this->response([
                'status' => false,
                'message' => 'Informe uma data inicial válida (AAAA-MM-DD).',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }
        $termoGarantiaId = $this->put('termoGarantia', true);
        $termoGarantiaId = ($termoGarantiaId !== null && $termoGarantiaId !== '') ? $this->put('garantias_id') : null;

        $data = [
            'dataInicial' => $dataInicial,
            'clientes_id' => $this->put('clientes_id', true),
            'usuarios_id' => $this->put('usuarios_id', true),
            'garantia' => $this->put('garantia', true),
            'garantias_id' => $termoGarantiaId,
            'descricaoProduto' => $this->put('descricaoProduto', true),
            'defeito' => $this->put('defeito', true),
            'status' => $this->put('status', true),
            'observacoes' => $this->put('observacoes', true),
            'laudoTecnico' => $this->put('laudoTecnico', true),
            // Atualização de status não pode alterar dimensões financeiras nem de entrega.
            'faturado' => (int) $os->faturado,
            'lancamento' => $os->lancamento ?? null,
        ];
        $statusAnterior = (string) $os->status;
        $statusNovo = (string) $data['status'];
        $data = $this->os_model->dadosDaTransicaoDeEntrega($data, $os);

        // Promessa/urgência canônicas: dataFinal continua a previsão legada.
        $this->load->library('Os_compromisso_service');
        $this->load->library('Os_revisao_compromisso_status');
        $this->load->library('Os_encerramento_operacional');
        $compromissoService = new Os_compromisso_service(['db' => $this->db]);
        $promessaBruta = $this->put('dataPrometida', true);
        $promessaPostada = osDataParaBanco($promessaBruta);
        if ($promessaBruta !== null && trim((string) $promessaBruta) !== '' && $promessaPostada === null) {
            $this->response(['status' => false, 'message' => 'Data prometida inválida. Use AAAA-MM-DD.', 'code' => 'data_invalida'], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
        $compromissoAntes = $compromissoService->compromissoAtivo((int) $id);
        $ultimaPromessa = $compromissoService->ultimaPromessaRegistrada((int) $id);
        $persistida = is_array($compromissoAntes)
            ? (string) ($compromissoAntes['data_comprometida'] ?? '')
            : ($ultimaPromessa ?? (string) ($os->dataFinal ?? ''));
        $promessaAlteradaNoEnvio = Os_revisao_compromisso_status::promessaAlterada(
            $persistida !== '' ? $persistida : null,
            $promessaPostada
        );
        $statusTerminal = Os_encerramento_operacional::ehTerminal($statusNovo);
        if ($statusTerminal && $promessaAlteradaNoEnvio) {
            // Encerramento preserva a promessa original; não cria nem valida outra.
            $promessaPostada = null;
            $data['dataFinal'] = $os->dataFinal ?? null;
            $promessaAlteradaNoEnvio = false;
        } elseif (! is_array($compromissoAntes) && $persistida !== '' && ! $promessaAlteradaNoEnvio) {
            // Valor histórico idêntico no PUT não é primeira reserva.
            $promessaPostada = null;
        }
        $urgentePostada = $this->put('urgente', true) === '1';
        // `acordo_cliente` só é obrigatório ao substituir uma promessa JÁ EXISTENTE.
        // Registrar a primeira promessa de uma OS legada é regularização (F03).
        $renegociacao = is_array($compromissoAntes) && $promessaAlteradaNoEnvio;
        // A nova promessa operacional NÃO exige concordância prévia do cliente (missão
        // AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION, §6): a situação comercial
        // registra o fato real e o Radar separa aceite, pendência, recusa e sem contato.
        // Exigir `acordo_cliente=1` aqui bloquearia indevidamente a operação; o serviço
        // `garantirCompromisso()` confere a coerência da situação e nunca fabrica aceite.
        $situacaoApi = mb_strtolower(trim((string) $this->put('situacao_negociacao', true)), 'UTF-8');
        $canalApi = mb_strtolower(trim((string) $this->put('canal_negociacao', true)), 'UTF-8');
        $motivoApi = trim((string) $this->put('motivo', true));
        $justificativaApi = trim((string) $this->put('justificativa_renegociacao', true));
        $errosRenegociacaoApi = [];
        if ($renegociacao) {
            if (! in_array($situacaoApi, Os_compromisso_service::SITUACOES, true)) {
                $errosRenegociacaoApi[] = 'situacao_negociacao deve refletir o contato real (inclusive sem_contato).';
            }
            if ($motivoApi === '') {
                $errosRenegociacaoApi[] = 'motivo é obrigatório ao alterar a data prometida.';
            }
            if ($justificativaApi === '') {
                $errosRenegociacaoApi[] = 'justificativa_renegociacao é obrigatória ao alterar a data prometida.';
            }
            if ($situacaoApi !== '' && ! in_array($situacaoApi, Os_compromisso_service::SITUACOES_SEM_CANAL, true)
                && ! in_array($canalApi, Os_compromisso_service::CANAIS, true)) {
                $errosRenegociacaoApi[] = 'canal_negociacao deve identificar a comunicação realmente ocorrida.';
            }
        }
        if ($errosRenegociacaoApi !== []) {
            $this->response([
                'status' => false,
                'message' => 'Alterar a data prometida exige registrar a situação real do contato, o motivo e a justificativa; acordo prévio não é obrigatório.',
                'errors' => $errosRenegociacaoApi,
                'code' => 'trilha_negociacao_incompleta',
                'compromisso_atual' => is_array($compromissoAntes) ? $compromissoAntes['data_comprometida'] : null,
            ], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }
        // REVISÃO CONSCIENTE OBRIGATÓRIA — contrato equivalente da API (missão
        // AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION, §9/A23/A24): o ingresso
        // efetivo em Orçamento/Aguardando Peças exige decisão explícita
        // `revisao_compromisso` = manter | nova_data | sem_compromisso. Um PUT direto
        // sem decisão é recusado com 422 e o contexto da revisão — nunca gravado em
        // silêncio. Regularização legada (`revisao_status_pendente`) não é transição
        // operacional atual e fica fora do gate.
        require_once APPPATH . 'libraries/Os_revisao_compromisso_status.php';
        $regularizacaoStatusLegado = $this->db->field_exists('revisao_status_pendente', 'os')
            && (int) ($os->revisao_status_pendente ?? 0) === 1
            && osStatusOperacionalValido($statusPut);
        $revisaoExigida = Os_revisao_compromisso_status::exigeRevisao($statusAnterior, $statusNovo, $regularizacaoStatusLegado);
        $decisaoRevisao = Os_revisao_compromisso_status::normalizarDecisao($this->put('revisao_compromisso', true));
        if ($revisaoExigida && ! Os_revisao_compromisso_status::decisaoResolve($decisaoRevisao, $compromissoAntes, $promessaAlteradaNoEnvio)) {
            $this->response([
                'status' => false,
                'message' => 'A mudança de ' . trim($statusAnterior) . ' para ' . trim($statusNovo)
                    . ' exige revisão consciente da promessa: envie revisao_compromisso=manter, ou altere a dataPrometida (revisao_compromisso=nova_data). Nenhuma alteração foi gravada.',
                'code' => Os_revisao_compromisso_status::CODIGO_REVISAO_OBRIGATORIA,
                'revisao' => Os_revisao_compromisso_status::contexto($statusAnterior, $statusNovo, $compromissoAntes, $compromissoService->hoje()),
            ], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }
        $datasAgenda = [];
        if (is_array($compromissoAntes)) {
            $datasAgenda[] = (string) $compromissoAntes['data_comprometida'];
        }
        if ($promessaPostada !== null) {
            $datasAgenda[] = $promessaPostada;
        }
        $datasAgenda = array_values(array_unique($datasAgenda));
        $lockAgenda = false;
        if ($datasAgenda !== []) {
            $preparo = $compromissoService->prepararEdicaoOs($datasAgenda, (int) $id);
            $lockAgenda = (bool) ($preparo['ok'] ?? false);
            if (! $lockAgenda) {
                $this->response([
                    'status' => false,
                    'message' => (string) ($preparo['mensagem'] ?? 'A agenda está sendo alterada. Tente novamente.'),
                    'code' => $preparo['codigo'] ?? 'conflito_agenda',
                ], REST_Controller::HTTP_CONFLICT);
                return;
            }
        }

        $this->db->trans_begin();
        if ($lockAgenda && ! $compromissoService->bloquearEdicaoOs($datasAgenda)) {
            $this->db->trans_rollback();
            $compromissoService->encerrarEdicaoOs();

            $this->response([
                'status' => false,
                'message' => 'Não foi possível bloquear as datas da agenda; nenhuma alteração foi salva.',
                'code' => 'conflito_agenda',
            ], REST_Controller::HTTP_CONFLICT);
            return;
        }
        if (strtolower($this->put('status')) == 'cancelado' && strtolower($os->status) != 'cancelado') {
            $this->devolucaoEstoque($id);
        }
        if (strtolower($os->status) == 'cancelado' && strtolower($this->put('status')) != 'cancelado') {
            $this->debitarEstoque($id);
        }

        if ($this->os_model->edit('os', $data, 'idOs', $id)) {
            $usuarioId = isset($usuarioApi->usuario->idUsuarios) ? (int) $usuarioApi->usuario->idUsuarios : null;
            // Promessa e transição de status acontecem na MESMA transação da OS.
            $resultadoCompromisso = ['ok' => true];
            if ($promessaPostada !== null) {
                $resultadoCompromisso = $compromissoService->garantirCompromisso((int) $id, [
                    'data' => $promessaPostada,
                    'etapa' => $this->put('etapa', true) ?: (is_array($compromissoAntes) ? (string) $compromissoAntes['etapa'] : 'diagnostico'),
                    'urgente' => $urgentePostada,
                    'motivo' => $motivoApi,
                    'acordo_cliente' => $this->put('acordo_cliente', true),
                    'tipo' => $this->put('tipo_alteracao', true) ?: 'renegociacao',
                    'canal' => $canalApi,
                    'situacao' => $situacaoApi,
                    'proposta' => $situacaoApi === Os_compromisso_service::SITUACAO_PENDENCIA ? $promessaPostada : null,
                    'declaracao' => $justificativaApi,
                    'usuarios_id' => $usuarioId,
                ]);
            } elseif (is_array($compromissoAntes)) {
                // Sem data no payload: urgência pode mudar, mas a promessa fica.
                $resultadoCompromisso = $compromissoService->garantirCompromisso((int) $id, [
                    'data' => (string) $compromissoAntes['data_comprometida'],
                    'etapa' => (string) $compromissoAntes['etapa'],
                    'urgente' => $urgentePostada,
                    'usuarios_id' => $usuarioId,
                ]);
            }
            if (($resultadoCompromisso['ok'] ?? false) && trim($statusAnterior) !== trim($statusNovo)) {
                $resultadoCompromisso = $compromissoService->aplicarTransicaoDeStatus((int) $id, $statusAnterior, $statusNovo, [
                    'usuarios_id' => $usuarioId,
                    'data_entrega' => $data['dataEntrega'] ?? null,
                    'data_tecnica' => $this->put('dataTecnica', true) ?: null,
                    'revisao_compromisso' => $decisaoRevisao,
                    'revisao_motivo' => $this->put('revisao_motivo', true),
                    'revisao_motivo_chave' => $this->put('revisao_motivo_chave', true),
                    'promessa_alterada_na_edicao' => $promessaAlteradaNoEnvio,
                    'regularizacao_legado' => $regularizacaoStatusLegado,
                ]);
            }
            if (! ($resultadoCompromisso['ok'] ?? false)) {
                $this->db->trans_rollback();
                $compromissoService->encerrarEdicaoOs();

                $this->response([
                    'status' => false,
                    'message' => (string) ($resultadoCompromisso['mensagem'] ?? 'A promessa de prazo não foi atualizada; a OS também foi revertida.'),
                    'code' => $resultadoCompromisso['codigo'] ?? 'compromisso_recusado',
                    'sugestao' => $resultadoCompromisso['sugestao'] ?? null,
                ], REST_Controller::HTTP_CONFLICT);
                return;
            }
            $this->os_model->registrarStatus($id, $statusAnterior, $statusNovo, $usuarioId);
            if ($this->db->trans_status() === false) {
                $this->db->trans_rollback();
                $compromissoService->encerrarEdicaoOs();
                $this->response([
                    'status' => false,
                    'message' => 'Não foi possível concluir a transição da OS.',
                ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
            }
            $this->db->trans_commit();
            $compromissoService->encerrarEdicaoOs();
            $lockAgenda = false;

            require_once APPPATH . 'libraries/Email_queue_policy.php';
            $statusPersistido = $this->os_model->getById((int) $id);
            if ($statusPersistido && trim((string) $statusPersistido->status) === trim($statusNovo)
                && Email_queue_policy::automaticStatusAllowed(
                ['email_automatico' => $this->getConfig('email_automatico'), 'os_notification' => $this->getConfig('os_notification'), 'os_email_statuses' => $this->getConfig('os_email_statuses')],
                $statusAnterior,
                $statusNovo
            )) {
                $this->load->model('mapos_model');
                $this->load->model('usuarios_model');
                $osAtual = $this->os_model->getById($id);
                $emitenteAtual = $this->mapos_model->getEmitente();
                $tecnicoAtual = $this->usuarios_model->getById($osAtual->usuarios_id);
                $destinatarios = Email_queue_policy::recipients(
                    ['os_notification' => $this->getConfig('os_notification')],
                    $osAtual->email ?? null,
                    $tecnicoAtual->email ?? null,
                    $emitenteAtual->email ?? null
                );
                $this->load->library('email_delivery_service');
                $transitionIdentity = $this->email_delivery_service->latestStatusTransitionIdentity((int) $id, $statusNovo);
                $body = $this->load->view('os/emails/os', ['result'=>$osAtual,'produtos'=>$this->os_model->getProdutos($id),'servicos'=>$this->os_model->getServicos($id),'emitente'=>$emitenteAtual], true);
                foreach ($destinatarios as $recipient) {
                    $role = strcasecmp((string) $recipient, (string) ($osAtual->email ?? '')) === 0 ? 'cliente'
                        : (strcasecmp((string) $recipient, (string) ($tecnicoAtual->email ?? '')) === 0 ? 'tecnico' : 'emitente');
                    if ($role === 'cliente' && (! isset($osAtual->email) || ! filter_var((string) $osAtual->email, FILTER_VALIDATE_EMAIL))) continue;
                    if ($role === 'tecnico' && empty($tecnicoAtual->email)) continue;
                    if ($role === 'emitente' && empty($emitenteAtual->email)) continue;
                    $this->email_delivery_service->automaticStatus(
                        ['email_automatico'=>$this->getConfig('email_automatico'),'os_notification'=>$this->getConfig('os_notification'),'os_email_statuses'=>$this->getConfig('os_email_statuses')],
                        (int) $id, $statusAnterior, $statusNovo, (int) substr($transitionIdentity, strlen('transition:')),
                        $role, (string) $recipient, $body,
                        ['From'=>$emitenteAtual->email,'Subject'=>'Ordem de Serviço - Editada','Return-Path'=>'']
                    );
                }
            }

            $this->load->model('mapos_model');
            $this->load->model('usuarios_model');

            $idOs = $id;
            $os = $this->os_model->getById($idOs);
            $emitente = $this->mapos_model->getEmitente();
            $tecnico = $this->usuarios_model->getById($os->usuarios_id);

            // Criação de OS não é transição de status; avisos automáticos não se aplicam.

            $this->log_app('Alterou uma OS. ID: ' . $id);

            $this->response([
                'status' => true,
                'message' => 'OS editada com sucesso!',
                'result' => $os,
                'compromisso' => $compromissoService->compromissoAtivo((int) $id),
            ], REST_Controller::HTTP_OK);
        }

        $this->db->trans_rollback();
        if ($lockAgenda) {
            $compromissoService->encerrarEdicaoOs();
        }
        $this->response([
            'status' => false,
            'message' => 'Não foi possível editar a OS.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function index_delete($id)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'dOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Apagar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if (! $id) {
            $this->response([
                'status' => false,
                'message' => 'Informe o ID da OS!',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $os = $this->os_model->getByIdCobrancas($id);
        if ($os == null) {
            $os = $this->os_model->getById($id);
            if ($os == null) {
                $this->response([
                    'status' => false,
                    'message' => 'Erro ao tentar excluir OS!',
                ], REST_Controller::HTTP_BAD_REQUEST);
            }
        }

        if (isset($os->idCobranca) != null) {
            if ($os->status == 'canceled') {
                $this->os_model->delete('cobrancas', 'os_id', $id);
            } else {
                $this->response([
                    'status' => false,
                    'message' => 'Existe uma cobrança associada a esta OS, deve cancelar e/ou excluir a cobrança primeiro!',
                ], REST_Controller::HTTP_BAD_REQUEST);
            }
        }

        $osStockRefund = $this->os_model->getById($id);
        //Verifica para poder fazer a devolução do produto para o estoque caso OS seja excluida.
        if (strtolower($osStockRefund->status) != 'cancelado') {
            $this->devolucaoEstoque($id);
        }

        $this->os_model->delete('servicos_os', 'os_id', $id);
        $this->os_model->delete('produtos_os', 'os_id', $id);
        $this->os_model->delete('anexos', 'os_id', $id);

        if ((int) $os->faturado === 1) {
            $this->os_model->delete('lancamentos', 'descricao', "Fatura de OS - #{$id}");
        }

        if ($this->os_model->delete('os', 'idOs', $id)) {
            $this->log_app('Removeu uma OS ID' . $id);
            $this->response([
                'status' => true,
                'message' => 'OS excluída com sucesso!',
            ], REST_Controller::HTTP_OK);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível excluir a OS Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function desconto_post($id)
    {
        if (empty($this->post('desconto', true)) || empty($this->post('valor_desconto', true))) {
            $this->response([
                'status' => false,
                'message' => 'Campos Desconto e Valor com desconto obrigatórios',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $data = [
            'tipo_desconto' => $this->post('tipoDesconto', true) ?: 'real',
            'desconto' => $this->post('desconto', true),
            'valor_desconto' => $this->post('valor_desconto', true),
        ];

        $editavel = $this->isEditable($id);

        if (! $editavel) {
            $this->response([
                'status' => false,
                'message' => 'Desconto não pode ser adiciona. Os não ja Faturada/Cancelada',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if ($this->os_model->edit('os', $data, 'idOs', $id)) {
            $this->log_app('Adicionou um desconto na OS. ID: ' . $id);
            $this->response([
                'status' => true,
                'message' => 'Desconto adicionado com sucesso!',
            ], REST_Controller::HTTP_CREATED);
        }

        $this->response([
            'status' => false,
            'message' => 'Ocorreu um erro ao tentar adicionar desconto à OS.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function produtos_post($id)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $_POST = (array) json_decode(trim(file_get_contents('php://input')));
        $_POST['idOsProduto'] = $id;

        $this->load->library('form_validation');

        if ($this->form_validation->run('adicionar_produto_os') === false) {
            $this->response([
                'status' => false,
                'message' => validation_errors(),
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $data = [
            'produtos_id' => $this->post('idProduto', true),
            'preco' => $this->post('preco', true),
            'quantidade' => $this->post('quantidade', true),
            'subTotal' => $this->post('preco', true) * $this->post('quantidade', true),
            'os_id' => $id,
        ];

        $os = $this->os_model->getById($id);
        if ($os == null) {
            $this->response([
                'status' => false,
                'message' => 'Erro ao tentar inserir produto na OS. OS Não encontrada!',
            ], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
        if (($os->garantia_modelo ?? null) === 'por_item') {
            $this->load->model('produtos_model');
            $snapshotGarantia = garantiaSnapshotDoCatalogo($this->produtos_model->getById((int) $this->post('idProduto', true)), 'produto', null);
            if ($snapshotGarantia === null) {
                $this->response(['status' => false, 'message' => 'O prazo comercial do produto não está válido. Revise o cadastro antes de adicionar.'], REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            $data = array_merge($data, $snapshotGarantia);
        }

        if ($this->os_model->add('produtos_os', $data)) {
            $lastProdutoOs = $this->Api_model->lastRow('produtos_os', 'idProdutos_os');

            $this->load->model('produtos_model');

            $this->produtoEstoque($this->post('idProduto', true), $this->post('quantidade', true), '-');

            $this->db->set('desconto', 0.00);
            $this->db->set('valor_desconto', 0.00);
            $this->db->set('tipo_desconto', null);
            $this->db->where('idOs', $id);
            $this->db->update('os');

            $this->log_app('Adicionou produto a uma OS. ID (OS): ' . $id);

            $result = $lastProdutoOs;
            unset($result->descricao);
            $result->produto = $this->produtos_model->getById($this->post('idProduto', true));

            $this->response([
                'status' => true,
                'message' => 'Produto adicinado com sucesso!',
                'result' => $result,
            ], REST_Controller::HTTP_CREATED);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível adicionar o Produto. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function produtos_put($id, $idProdutos_os)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if (! $id || ! $idProdutos_os) {
            $this->response([
                'status' => false,
                'message' => 'Informe a OS e o Produto',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $ddAntigo = $this->Api_model->getRowById('produtos_os', 'idProdutos_os', $idProdutos_os);

        $subTotal = $this->put('preco', true) * $this->put('quantidade', true);

        $data = [
            'quantidade' => $this->put('quantidade', true),
            'preco' => $this->put('preco', true),
            'subTotal' => $subTotal,
        ];

        if ($this->os_model->edit('produtos_os', $data, 'idProdutos_os', $idProdutos_os)) {
            $operacao = $ddAntigo->quantidade > $this->put('quantidade', true) ? '+' : '-';
            $diferenca = $operacao == '+' ? $ddAntigo->quantidade - $this->put('quantidade', true) : $this->put('quantidade', true) - $ddAntigo->quantidade;

            if ($diferenca) {
                $this->produtoEstoque($ddAntigo->produtos_id, $diferenca, $operacao);
            }

            $this->log_app("Atualizou a quantidade do produto id <b>{$ddAntigo->produtos_id}</b> na OS id <b>{$id}</b> de <b>{$ddAntigo->quantidade}</b> para <b>{$this->put('quantidade', true)}</b>");

            $data['idProdutos_os'] = $idProdutos_os;

            $this->response([
                'status' => true,
                'message' => 'Produto da OS editado com sucesso!',
                'result' => $data,
            ], REST_Controller::HTTP_OK);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível editar o Produto da OS. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function produtos_delete($id, $idProdutos_os)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $os = $this->os_model->getById($id);
        if ($os == null) {
            $this->response([
                'status' => false,
                'message' => 'Não foi possível excluir o Produto da OS.',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $ddAntigo = $this->Api_model->getRowById('produtos_os', 'idProdutos_os', $idProdutos_os);

        if (! $ddAntigo) {
            $this->response([
                'status' => false,
                'message' => 'Não foi encontrado esse Produto na OS.',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        if ($this->os_model->delete('produtos_os', 'idProdutos_os', $idProdutos_os)) {
            $this->produtoEstoque($ddAntigo->produtos_id, $ddAntigo->quantidade, '+');

            $this->db->set('desconto', 0.00);
            $this->db->set('valor_desconto', 0.00);
            $this->db->set('tipo_desconto', null);
            $this->db->where('idOs', $id);
            $this->db->update('os');

            $this->log_app('Removeu produto de uma OS. ID (OS): ' . $id);

            $this->response([
                'status' => true,
                'message' => 'Produto da OS excluído com sucesso!',
            ], REST_Controller::HTTP_OK);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível excluir o Produto da OS. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function servicos_post($id)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $_POST = (array) json_decode(trim(file_get_contents('php://input')));
        $_POST['idOsServico'] = $id;

        $this->load->library('form_validation');

        if ($this->form_validation->run('adicionar_servico_os') === false) {
            $this->response([
                'status' => false,
                'message' => validation_errors(),
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $data = [
            'servicos_id' => $this->post('idServico', true),
            'quantidade' => $this->post('quantidade', true),
            'preco' => $this->post('preco', true),
            'subTotal' => $this->post('preco', true) * $this->post('quantidade', true),
            'os_id' => $id,
        ];

        $os = $this->os_model->getById((int) $id);
        if ($os === null) {
            $this->response(['status' => false, 'message' => 'OS não encontrada.'], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
        if (($os->garantia_modelo ?? null) === 'por_item') {
            $this->load->model('servicos_model');
            $snapshotGarantia = garantiaSnapshotDoCatalogo($this->servicos_model->getById((int) $this->post('idServico', true)), 'servico', null);
            if ($snapshotGarantia === null) {
                $this->response(['status' => false, 'message' => 'O prazo comercial do serviço não está válido. Revise o cadastro antes de adicionar.'], REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            $data = array_merge($data, $snapshotGarantia);
        }

        if ($this->os_model->add('servicos_os', $data)) {
            $lastServicoOs = $this->Api_model->lastRow('servicos_os', 'idServicos_os');

            $this->load->model('servicos_model');

            $this->db->set('desconto', 0.00);
            $this->db->set('valor_desconto', 0.00);
            $this->db->set('tipo_desconto', null);
            $this->db->where('idOs', $id);
            $this->db->update('os');

            $this->log_app('Adicionou serviço a uma OS. ID (OS): ' . $id);

            $result = $lastServicoOs;
            unset($result->servico);
            $result->servico = $this->servicos_model->getById($this->post('idServico', true));

            $this->response([
                'status' => true,
                'message' => 'Serviço adicinado com sucesso!',
                'result' => $result,
            ], REST_Controller::HTTP_CREATED);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível adicionar o Serviço. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function servicos_put($id, $idServicos_os)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if (! $id || ! $idServicos_os) {
            $this->response([
                'status' => false,
                'message' => 'Informe a OS e o Serviço',
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $ddAntigo = $this->Api_model->getRowById('servicos_os', 'idServicos_os', $idServicos_os);

        $subTotal = $this->put('preco', true) * $this->put('quantidade', true);

        $data = [
            'quantidade' => $this->put('quantidade', true),
            'preco' => $this->put('preco', true),
            'subTotal' => $subTotal,
        ];

        if ($this->os_model->edit('servicos_os', $data, 'idServicos_os', $idServicos_os)) {
            $this->log_app("Atualizou a quantidade do Serviço id <b>{$ddAntigo->servicos_id}</b> na OS id <b>{$id}</b> para <b>{$this->put('quantidade', true)}</b>");

            $data['idServicos_os'] = $idServicos_os;

            $this->response([
                'status' => true,
                'message' => 'Serviço da OS editado com sucesso!',
                'result' => $data,
            ], REST_Controller::HTTP_OK);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível editar o Serviço da OS. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function servicos_delete($id, $idServicos_os)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if ($this->os_model->delete('servicos_os', 'idServicos_os', $idServicos_os)) {
            $this->log_app('Removeu Serviço de uma OS. ID (OS): ' . $id);
            $this->CI = &get_instance();
            $this->CI->load->database();
            $this->db->set('desconto', 0.00);
            $this->db->set('valor_desconto', 0.00);
            $this->db->set('tipo_desconto', null);
            $this->db->where('idOs', $id);
            $this->db->update('os');

            $this->response([
                'status' => true,
                'message' => 'Serviço da OS excluído com sucesso!',
            ], REST_Controller::HTTP_OK);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível excluir o Serviço da OS. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function anotacoes_post($id)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $_POST = (array) json_decode(trim(file_get_contents('php://input')));
        $_POST['os_id'] = $id;

        $this->load->library('form_validation');

        if ($this->form_validation->run('anotacoes_os') == false) {
            $this->response([
                'status' => false,
                'message' => validation_errors(),
            ], REST_Controller::HTTP_BAD_REQUEST);
        }

        $data = [
            'anotacao' => "[{$this->logged_user()->usuario->nome}] " . $this->post('anotacao', true),
            'data_hora' => date('Y-m-d H:i:s'),
            'os_id' => $id,
        ];

        if ($this->os_model->add('anotacoes_os', $data)) {
            $lastAnotacao = $this->Api_model->lastRow('anotacoes_os', 'idAnotacoes');
            $this->log_app('Adicionou anotação a uma OS. ID (OS): ' . $id);

            $result = [
                'idAnotacoes' => $lastAnotacao->idAnotacoes,
                'anotacao' => $this->post('anotacao', true),
            ];

            $this->response([
                'status' => true,
                'message' => 'Anotação adicinada com sucesso!',
                'result' => $result,
            ], REST_Controller::HTTP_CREATED);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível adicionar Anotação. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function anotacoes_delete($id, $idAnotacao)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if ($this->os_model->delete('anotacoes_os', 'idAnotacoes', $idAnotacao)) {
            $this->log_app('Removeu anotação de uma OS. ID (OS): ' . $id);

            $this->response([
                'status' => true,
                'message' => 'Anotação excluída com sucesso!',
            ], REST_Controller::HTTP_OK);
        }

        $this->response([
            'status' => false,
            'message' => 'Não foi possível excluir a Anotação. Avise ao Administrador.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    public function anexos_post($id)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        $this->load->library('upload');
        $this->load->library('image_lib');

        $directory = FCPATH . 'assets' . DIRECTORY_SEPARATOR . 'anexos' . DIRECTORY_SEPARATOR . date('m-Y') . DIRECTORY_SEPARATOR . 'OS-' . $id;

        // If it exist, check if it's a directory
        if (! is_dir($directory . DIRECTORY_SEPARATOR . 'thumbs')) {
            // make directory for images and thumbs
            try {
                mkdir($directory . DIRECTORY_SEPARATOR . 'thumbs', 0755, true);
            } catch (Exception $e) {
                $this->response([
                    'status' => false,
                    'message' => 'Não foi anexar o arquivo.',
                ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
            }
        }

        $upload_conf = [
            'upload_path' => $directory,
            'allowed_types' => 'jpg|png|gif|jpeg|JPG|PNG|GIF|JPEG|pdf|PDF|cdr|CDR|docx|DOCX|txt', // formatos permitidos para anexos de os
            'max_size' => 0,
        ];

        $this->upload->initialize($upload_conf);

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
                $url = base_url('assets' . DIRECTORY_SEPARATOR . 'anexos' . DIRECTORY_SEPARATOR . date('m-Y') . DIRECTORY_SEPARATOR . 'OS-' . $id);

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
                        $result = $this->os_model->anexar($id, $new_file_name, $url, 'thumb_' . $new_file_name, $directory);
                        if (! $result) {
                            $error['db'][] = 'Erro ao inserir no banco de dados.';
                        }
                    }
                } else {
                    $success[] = $upload_data;

                    $result = $this->os_model->anexar($id, $new_file_name, $url, '', $directory);
                    if (! $result) {
                        $error['db'][] = 'Erro ao inserir no banco de dados.';
                    }
                }
            }
        }

        if (count($error) > 0) {
            $this->response([
                'status' => false,
                'message' => 'Ocorreu um erro ao processar o arquivo.',
                'result' => $error,
            ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
        }

        $anexo = $this->Api_model->lastRow('anexos', 'idAnexos');

        $retorno = [
            'idAnexos' => $anexo->idAnexos,
            'url' => $url,
            'anexo' => $new_file_name,
            'thumb' => 'thumb_' . $new_file_name,
        ];

        $this->log_app('Adicionou anexo(s) a uma OS. ID (OS): ' . $id);
        $this->response([
            'status' => true,
            'message' => 'Arquivo anexado com sucesso!',
            'result' => $retorno,
        ], REST_Controller::HTTP_CREATED);
    }

    public function anexos_delete($id, $idAnexo)
    {
        $this->logged_user();
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            $this->response([
                'status' => false,
                'message' => 'Você não está autorizado a Editar OS!',
            ], REST_Controller::HTTP_UNAUTHORIZED);
        }

        if ($idAnexo != null && is_numeric($idAnexo)) {
            $this->db->where('idAnexos', $idAnexo);
            $file = $this->db->get('anexos', 1)->row();

            if ($file->os_id == $id) {
                unlink($file->path . DIRECTORY_SEPARATOR . $file->anexo);

                if ($file->thumb != null) {
                    unlink($file->path . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . $file->thumb);
                }

                if ($this->os_model->delete('anexos', 'idAnexos', $idAnexo)) {
                    $this->log_app('Removeu anexo de uma OS. ID (OS): ' . $id);

                    $this->response([
                        'status' => true,
                        'message' => 'Anexo excluído com sucesso!',
                    ], REST_Controller::HTTP_OK);
                }
            }
        }

        $this->response([
            'status' => false,
            'message' => 'Erro ao tentar excluir anexo.',
        ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function calcTotal($id)
    {
        $ordem = $this->os_model->getById($id);
        $produtos = $this->os_model->getProdutos($ordem->idOs);
        $servicos = $this->os_model->getServicos($ordem->idOs);

        $totalProdutos = 0;
        $totalServicos = 0;

        foreach ($produtos as $p) {
            $totalProdutos = $totalProdutos + $p->subTotal;
        }

        foreach ($servicos as $s) {
            $preco = $s->preco ?: $s->precoVenda;
            $subtotal = $preco * ($s->quantidade ?: 1);
            $totalServicos = $totalServicos + $subtotal;
        }

        if ($totalProdutos != 0 || $totalServicos != 0) {
            return number_format(($ordem->valor_desconto != 0 ? $ordem->valor_desconto : ($totalProdutos + $totalServicos)), 2, '.');
        }

        return 0;
    }

    private function produtoEstoque($produtosId, $quantidade, $operacao)
    {
        $this->load->model('produtos_model');

        if ($this->getConfig('control_estoque')) {
            $this->produtos_model->updateEstoque($produtosId, $quantidade, $operacao);
        }
    }

    /**
     * Ação manual da API: um nonce de idempotência explícito por requisição,
     * aceito só para a mesma sessão do token e OS. O ledger deduplica retries
     * HTTP; não se oferece chave nova implicitamente em repetição.
     */
    public function enviar_email_post($idOs)
    {
        $usuarioApi = $this->logged_user();
        if (! $this->permission->checkPermission($usuarioApi->level, 'eOs')) {
            $this->response(['status'=>false,'message'=>'Você não está autorizado a enviar e-mail desta OS.'], REST_Controller::HTTP_UNAUTHORIZED);
            return;
        }
        $idOs = (int) $idOs;
        $os = $this->os_model->getById($idOs);
        if (! $os) {
            $this->response(['status'=>false,'message'=>'Essa OS não existe.'], REST_Controller::HTTP_NOT_FOUND);
            return;
        }
        $nonce = trim((string) $this->post('idempotency_key', true));
        if (strlen($nonce) < 32 || strlen($nonce) > 128 || ! ctype_xdigit($nonce)) {
            $this->response(['status'=>false,'message'=>'idempotency_key hexadecimal (32–128 caracteres) é obrigatório.'], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }
        require_once APPPATH . 'libraries/Email_queue_policy.php';
        $config = [];
        foreach ($this->db->get('configuracoes')->result() as $row) $config[(string) $row->config] = $row->valor;
        $notificationMode = (string) ($config['os_notification'] ?? 'nenhum');
        $tecnico = null;
        $this->load->model('usuarios_model');
        if (! empty($os->usuarios_id)) $tecnico = $this->usuarios_model->getById((int) $os->usuarios_id);
        $this->load->model('mapos_model');
        $emitente = $this->mapos_model->getEmitente();
        $remetentes = Email_queue_policy::recipients($config, $os->email ?? null, $tecnico->email ?? null, $emitente->email ?? null);
        $destinatarios = match ($notificationMode) {
            'cliente' => ['cliente'], 'tecnico' => ['tecnico'], 'emitente' => ['emitente'],
            'todos' => ['cliente','tecnico','emitente'], default => [],
        };
        $roleEmail = [
            'cliente' => (string) ($os->email ?? ''),
            'tecnico' => (string) ($tecnico->email ?? ''),
            'emitente' => (string) ($emitente->email ?? ''),
        ];
        $allowed = [];
        foreach ($destinatarios as $role) {
            if (filter_var($roleEmail[$role] ?? '', FILTER_VALIDATE_EMAIL)) $allowed[mb_strtolower($roleEmail[$role])] = $role;
        }
        foreach ($remetentes as $recipient) {
            if (! isset($allowed[mb_strtolower((string) $recipient)])) {
                $this->response(['status'=>false,'message'=>'Destinatário fora da configuração comercial da OS.'], REST_Controller::HTTP_FORBIDDEN);
                return;
            }
        }
        if ($remetentes === [] || ! $emitente || empty($emitente->email)) {
            $this->response(['status'=>false,'message'=>'Nenhum destinatário válido está habilitado na configuração comercial.'], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }
        $body = $this->load->view('os/emails/os', ['result'=>$os,'produtos'=>$this->os_model->getProdutos($idOs),'servicos'=>$this->os_model->getServicos($idOs),'emitente'=>$emitente], true);
        $this->load->library('email_delivery_service');
        require_once APPPATH . 'libraries/Email_delivery_service.php';
        if (! $this->email_delivery_service->bindManualNonceToIdentity($nonce, 'api:' . $idOs . ':' . (int) $usuarioApi->usuario->idUsuarios)) {
            $this->response(['status'=>false,'message'=>'idempotency_key já está vinculada a outra ação ou expirou.'], REST_Controller::HTTP_CONFLICT);
            return;
        }
        $results = [];
        foreach (array_values(array_unique($remetentes)) as $recipient) {
            $role = $allowed[mb_strtolower((string) $recipient)];
            $results[] = $this->email_delivery_service->manual($nonce, 'api:os:' . $idOs . ':' . $role, (string) $recipient, $body,
                ['From'=>$emitente->email,'Subject'=>'Ordem de Serviço #' . $idOs,'Return-Path'=>'']);
        }
        $desfecho = Email_delivery_service::aggregateOutcome($results);
        $this->response(['status'=>$desfecho['level']==='success','message'=>$desfecho['message'],'deliveries'=>$results], REST_Controller::HTTP_OK);
    }

    private function devolucaoEstoque($id)
    {
        if ($produtos = $this->os_model->getProdutos($id)) {
            $this->load->model('produtos_model');
            if ($this->getConfig('control_estoque')) {
                foreach ($produtos as $p) {
                    $this->produtos_model->updateEstoque($p->produtos_id, $p->quantidade, '+');
                    log_info('ESTOQUE: Produto id ' . $p->produtos_id . ' voltou ao estoque. Quantidade: ' . $p->quantidade . '. Motivo: Cancelamento/Exclusão');
                }
            }
        }
    }

    private function debitarEstoque($id)
    {
        if ($produtos = $this->os_model->getProdutos($id)) {
            $this->load->model('produtos_model');
            if ($this->getConfig('control_estoque')) {
                foreach ($produtos as $p) {
                    $this->produtos_model->updateEstoque($p->produtos_id, $p->quantidade, '-');
                    log_info('ESTOQUE: Produto id ' . $p->produtos_id . ' baixa do estoque. Quantidade: ' . $p->quantidade . '. Motivo: Mudou status que já estava Cancelado para outro');
                }
            }
        }
    }

    public function criarTextoWhats($os, $totalProdutos, $totalServico)
    {
        $this->load->model('mapos_model');
        $emitente = $this->mapos_model->getEmitente();

        $troca = [
            $os->nomeCliente,
            $os->idOs,
            $os->status,
            'R$ ' . ($os->desconto != 0 && $os->valor_desconto != 0 ? number_format($os->valor_desconto, 2, ',', '.') : number_format($totalProdutos + $totalServico, 2, ',', '.')),
            strip_tags($os->descricaoProduto),
            ($emitente ? $emitente->nome : ''),
            ($emitente ? $emitente->telefone : ''),
            strip_tags($os->observacoes),
            strip_tags($os->defeito),
            strip_tags($os->laudoTecnico),
            date(
                'd/m/Y',
                strtotime($os->dataFinal)
            ),
            date(
                'd/m/Y',
                strtotime($os->dataInicial)
            ),
            $os->garantia . ' dias',
        ];

        $textoBase = $this->getConfig('notifica_whats');

        $procura = ['{CLIENTE_NOME}', '{NUMERO_OS}', '{STATUS_OS}', '{VALOR_OS}', '{DESCRI_PRODUTOS}', '{EMITENTE}', '{TELEFONE_EMITENTE}', '{OBS_OS}', '{DEFEITO_OS}', '{LAUDO_OS}', '{DATA_FINAL}', '{DATA_INICIAL}', '{DATA_GARANTIA}'];
        $textoFinal = str_replace($procura, $troca, $textoBase);
        $textoFinal = strip_tags($textoFinal);

        return $textoFinal;
    }

    public function isEditable($id = null)
    {
        if (! $this->permission->checkPermission($this->logged_user()->level, 'eOs')) {
            return false;
        }

        if ($os = $this->os_model->getById($id)) {
            $osT = (int) ($os->status === 'Faturado' || $os->status === 'Entregue' || $os->status === 'Cancelado' || $os->status === 'Sem Conserto' || $os->faturado == 1);
            if ($osT) {
                return $this->getConfig('control_editos') == '1';
            }
        }

        return true;
    }
}
