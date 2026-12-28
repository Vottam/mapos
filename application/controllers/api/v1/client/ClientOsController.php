<?php

/*
    Ivan Sarkozin
    https://github.com/sarkozin
*/

defined('BASEPATH') or exit('No direct script access allowed');

require APPPATH . '/libraries/REST_Controller.php';


class ClientOsController extends REST_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->model('Conecte_model');
        $this->load->library('Authorization_Token');
        $this->load->library('pagination');
        $this->load->library('format');
        $this->load->model('mapos_model');
        $this->load->model('os_model');
        $this->load->library('Os_compromisso_service');
    }

    public function Index_get()
    {
        $clientLogged = $this->logged_client();
        
        $data['os'] = $this->Conecte_model->getLastOs($this->logged_client()->usuario->idClientes);
        $data['compras'] = $this->Conecte_model->getLastCompras($this->logged_client()->usuario->idClientes);
        
        if (empty($data['os'])) {
            $this->response([
                'status' => true,
                'message' => 'Nenhuma ordem de serviço encontrada'
            ], REST_Controller::HTTP_OK);
        } else {
            $this->response([
                'status' => true,
                'message' => 'Listando resultados',
                'result' => [
                    'Os' => $data['os'],
                    'compras' => $data['compras']
                ],
            ], REST_Controller::HTTP_OK);
        }
    }

    public function os_get(int $id = null)
    {
        $clientLogged = $this->logged_client();
        if (! $id) {
            $config['per_page'] = $this->CI->db->get_where('configuracoes', ['config' => 'per_page'])->row_object()->valor;
            $this->pagination->initialize($config);
            $data['results'] = $this->Conecte_model->getOs('os', '*', '', $config['per_page'], $this->uri->segment(3), '', '', $this->logged_client()->usuario->idClientes);
        
            $this->response([
                'status' => true,
                'message' => 'Listando resultados',
                'result' => [
                    'Os' => $data['results'],
                ],
            ], REST_Controller::HTTP_OK);
        }
        
        $osId = (int) $id;

        $data['pix_key'] = $this->CI->db->get_where('configuracoes', ['config' => 'pix_key'])->row_object()->valor;
        $data['result'] = $this->os_model->getById($osId);
        if (empty($data['result'])) {
            $this->response([
                'status' => false,
                'message' => 'Ordem de serviço não encontrada'
            ], REST_Controller::HTTP_NOT_FOUND);
        }

        // A OS precisa pertencer ao cliente autenticado.
        if ((int) $data['result']->idClientes !== (int) $clientLogged->usuario->idClientes) {
            $this->response([
                'status' => false,
                'message' => 'Ordem de serviço não encontrada'
            ], REST_Controller::HTTP_NOT_FOUND);
        }

        $os = $data['result'];
        $produtos = $this->os_model->getProdutos($osId);
        $servicos = $this->os_model->getServicos($osId);
        $anexos = $this->os_model->getAnexos($osId);
        $emitente = $this->mapos_model->getEmitente();
        $qrCode = $this->os_model->getQrCode(
            $id,
            $data['pix_key'],
            $emitente
        );
        $chaveFormatada = $this->format->formatarChave($data['pix_key']);
        foreach ($produtos as $produto) {
            unset(
                $produto->precoCompra,
                $produto->estoque,
                $produto->estoqueMinimo,
                $produto->saida,
                $produto->entrada
            );
        }

        foreach ($anexos as $anexo) {
            unset($anexo->path);
        }

        unset($os->senha);

        $data = [
            'pix_key' => $data['pix_key'],
            'os' => $os,
            'produtos' => $produtos,
            'servicos' => $servicos,
            'anexos' => $anexos,
            'emitente' => $emitente,
            'qrCode' => $qrCode,
            'chaveFormatada' => $chaveFormatada,
        ];
        
        $this->response([
            'status' => true,
            'message' => 'Listando resultados',
            'result' => $data,
        ], REST_Controller::HTTP_OK);
    }

    public function os_post()
    {
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        
        $_POST = (array) json_decode(file_get_contents('php://input'), true);

        $clientLogged = $this->logged_client();

        $this->load->library('form_validation');
        $this->form_validation->set_rules('descricaoProduto', 'Descrição', 'required');
        $this->form_validation->set_rules('defeito', 'Defeito');
        $this->form_validation->set_rules('observacoes', 'Observações');
    
        if ($this->form_validation->run() === false) {
            $this->response([
                'status' => false,
                'message' => validation_errors() ?: 'Erro de validação.',
            ], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
    
        $usuario = $this->db->query('SELECT usuarios_id, count(*) as down FROM os GROUP BY usuarios_id ORDER BY down LIMIT 1')->row();

        if ($usuario == null) {
            $this->db->where('situacao', 1);
            $this->db->limit(1);
            $usuario = $this->db->get('usuarios')->row();
    
            if ($usuario->idUsuarios == null) {
                $this->response([
                    'status' => false,
                    'message' => 'Ocorreu um erro ao atribuir a ordem de serviço. Por favor, contate o administrador do sistema.',
                ], REST_Controller::HTTP_INTERNAL_SERVER_ERROR);
                return;
            }
        }

        $usuarioId = $usuario->usuarios_id ?? $usuario->idUsuarios;

        $statusEnviadoCliente = trim((string) $this->input->post('status', true));
        if ($statusEnviadoCliente !== '' && ! osStatusOperacionalValido($statusEnviadoCliente)) {
            $this->response([
                'status' => false,
                'message' => 'Status operacional inválido na abertura de OS. ' . osMensagemStatusNaoAtribuivel($statusEnviadoCliente),
            ], REST_Controller::HTTP_UNPROCESSABLE_ENTITY);
            return;
        }

        $data = [
            'dataInicial' => date('Y-m-d'),
            'clientes_id' => $this->logged_client()->usuario->idClientes,
            'usuarios_id' => $usuarioId,
            // §5/§7: mesma regra do portal — a API de cliente não inventa `dataFinal`;
            // o prazo entra pela promessa canônica e a coluna é projeção dela.
            'descricaoProduto' => $this->security->xss_clean($this->input->post('descricaoProduto')),
            'defeito' => $this->security->xss_clean($this->input->post('defeito')),
            'status' => $statusEnviadoCliente !== '' ? $statusEnviadoCliente : 'Aberto',
            'observacoes' => $this->security->xss_clean($this->input->post('observacoes')),
            'faturado' => 0,
            'garantia_modelo' => 'por_item',
        ];

        $compromissoService = new Os_compromisso_service(['db' => $this->db]);
        $prometidaRaw = $this->input->post('dataPrometida', true);
        $prometida = osDataParaBanco($prometidaRaw);
        if ($prometidaRaw !== null && trim((string) $prometidaRaw) !== '' && $prometida === null) {
            $this->response(['status'=>false,'message'=>'Data prometida inválida. Use AAAA-MM-DD.','code'=>'data_invalida'], REST_Controller::HTTP_BAD_REQUEST);
            return;
        }
        $prometida ??= ($compromissoService->sugerirData()['data'] ?? null);
        $criada = $compromissoService->criarOsComCompromisso($data, [
            'data' => $prometida,
            'etapa' => $this->input->post('etapaCompromisso', true) ?: 'diagnostico',
            'urgente' => $this->input->post('urgente', true) === '1',
            'usuarios_id' => (int) $usuarioId,
        ]);
        if (! ($criada['ok'] ?? false)) {
            $this->response([
                'status' => false,
                'message' => (string) ($criada['mensagem'] ?? 'Não foi possível criar OS e promessa.'),
                'code' => $criada['codigo'] ?? 'os_commitment_create_failed',
                'suggested_date' => $criada['sugestao']['data'] ?? null,
            ], REST_Controller::HTTP_CONFLICT);
            return;
        }
        $osId = (int) $criada['os_id'];
        $this->load->model('Audit_model');
        $this->Audit_model->add([
            'Usuario' => '[APP]',
            'tarefa' => 'Cliente ' . $this->logged_client()->usuario->nomeCliente . " Adicionou uma OS Nº {$osId} pelo APP",
            'data' => date('Y-m-d'),
            'hora' => date('H:i:s'),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]);
        $this->response([
            'status' => true,
            'message' => 'Ordem de serviço criada com promessa registrada.',
            'os_id' => $osId,
            'compromisso' => $criada['compromisso'] ?? null,
        ], REST_Controller::HTTP_CREATED);
    }
}
