<?php if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}
class Mapos extends MY_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->helper(['os', 'clientes']);
        $this->load->model('mapos_model');
    }

    /**
     * Painel inicial (#2847), com os componentes da v5: cards de resumo,
     * agenda das entregas de OS (FullCalendar 6), balanço do ano e OS por
     * status (Chart.js 4) e as listas do que pede atenção. Cada bloco só
     * aparece com a permissão de ver o módulo dele (na v4 as listas de OS e
     * de lançamentos apareciam para todos).
     */
    public function index()
    {
        $this->load->helper(['os', 'painel']);

        $hoje = date('Y-m-d');
        $anoAtual = (int) date('Y');
        $pode = [
            'os' => $this->permite('vOs'),
            'vendas' => $this->permite('vVenda'),
            'lancamentos' => $this->permite('vLancamento'),
            'balanco' => $this->permite('rFinanceiro'),
            'produtos' => $this->permite('vProduto'),
        ];

        // Instalador esquecido no servidor (#2874): só quem administra o sistema vê o aviso.
        $painel = ['hoje' => $hoje, 'pode' => $pode, 'instalador_no_servidor' => $this->permite('cSistema') && is_dir(FCPATH . 'install')];

        // Migrations pendentes e .env antigo (#2858): também só para quem administra o sistema.
        $this->load->helper('manutencao');
        $painel['avisos_sistema'] = $this->permite('cSistema')
            ? manutencaoAvisos($this->db, $_ENV, ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            : [];

        if ($pode['os']) {
            // Contagem total por status (os cards de resumo não dependem do mês).
            $painel['os_por_status'] = $this->mapos_model->contarPorStatus('os');
            // Resumo operacional: OS ativas de qualquer data, consistente entre cartões, gráfico e abas.
            $osResumo = $this->mapos_model->osResumoPorStatus(null, null, PAINEL_OS_ANDAMENTO);
            $painel['os_grafico'] = painelOsGrafico($osResumo);
            // A seção operacional inclui todas as OS ativas, sem corte por data.
            $painel['os_abas_contagem'] = array_map(static fn ($r) => (int) ($r['qtd'] ?? 0), $osResumo);
            $painel['os_status_ativo'] = painelStatusAtivo(painelAbasStatus(PAINEL_OS_ANDAMENTO), $painel['os_abas_contagem'], $this->input->get('os_tab'));
            $painel['os_lista'] = $this->mapos_model->osParaPainel([$painel['os_status_ativo']], 8);
            $painel['acoes_os'] = ['ver' => $this->permite('vOs'), 'editar' => $this->permite('eOs'), 'imprimir' => $this->permite('vOs')];

            // Compromissos de hoje na agenda existente (mesma regra do serviço; sem
            // contagem reimplementada na view). Degrada para vazio sem schema.
            try {
                require_once APPPATH . 'libraries/Os_compromisso_service.php';
                $compromissos = new Os_compromisso_service(['db' => $this->db]);
                $painel['agenda_hoje'] = $compromissos->resumoDoDia($hoje);
            } catch (Throwable $e) {
                log_message('error', 'painel agenda_hoje: ' . $e->getMessage());
                $painel['agenda_hoje'] = null;
            }

            // Radar de Qualidade (compromissos): a janela vem do MESMO parser do
            // Radar de Rentabilidade, então os dois relatórios falam do mesmo
            // período. Os números vêm do serviço canônico; a view não reimplementa
            // fórmula. Sem schema ou sem amostra, aparece "Sem dados suficientes"
            // (nunca 100% fictício).
            $qualidadeJanela = (string) $this->input->get('radar_periodo');
            $qualidadeMes = (string) $this->input->get('radar_mes');
            $qualidadeAno = (int) $this->input->get('radar_ano');
            [$qualidadeDe, $qualidadeAte] = $this->periodoRadarDetalhado(
                in_array($qualidadeJanela, ['civil', 'mes', '3m'], true) ? $qualidadeJanela : '12m',
                $qualidadeAno > 1900 ? $qualidadeAno : $anoAtual,
                preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $qualidadeMes) ? $qualidadeMes : null,
                $hoje
            );
            try {
                require_once APPPATH . 'libraries/Os_compromisso_service.php';
                $servicoQualidade = new Os_compromisso_service(['db' => $this->db]);
                $responsavelFiltro = (int) $this->input->get('responsavel');
                $painel['qualidade'] = painelRadarQualidade($servicoQualidade->qualidade([
                    'de' => $qualidadeDe,
                    'ate' => $qualidadeAte,
                    'usuarios_id' => $responsavelFiltro > 0 ? $responsavelFiltro : null,
                ]));
                $painel['qualidade_responsavel'] = $responsavelFiltro;
            } catch (Throwable $e) {
                log_message('error', 'painel radar qualidade: ' . $e->getMessage());
                $painel['qualidade'] = null;
                $painel['qualidade_responsavel'] = 0;
            }
        }

        if ($pode['vendas']) {
            $vendasPorStatus = $this->mapos_model->contarPorStatus('vendas');
            $painel['vendas_por_status'] = $vendasPorStatus;
            $painel['vendas_status_ativo'] = painelStatusAtivo(painelAbasVendas($vendasPorStatus), $vendasPorStatus, $this->input->get('vendas_tab'));
            $painel['vendas_lista'] = $this->mapos_model->vendasParaPainel([$painel['vendas_status_ativo']], 8);
            $painel['acoes_vendas'] = ['ver' => $this->permite('vVenda'), 'editar' => $this->permite('eVenda'), 'imprimir' => $this->permite('vVenda')];
        }

        if ($pode['lancamentos'] || $pode['balanco']) {
            $this->load->model('financeiro_model');
        }

        if ($pode['lancamentos']) {
            $mesAtual = painelBalanco($this->financeiro_model->balancoAnual($anoAtual), $anoAtual);
            $indice = (int) date('n') - 1;
            $painel['mes'] = ['receitas' => $mesAtual['receitas'][$indice], 'despesas' => $mesAtual['despesas'][$indice], 'saldo' => $mesAtual['saldo'][$indice]];
            $painel['visao_geral'] = $this->financeiro_model->visaoGeral();
            $painel['lancamentos_lista'] = $this->financeiro_model->proximosPendentes(8);
        }

        if ($pode['balanco']) {
            $ano = painelAno($this->input->get('ano'), $anoAtual);
            $painel['ano'] = $ano;
            $painel['anos'] = range($anoAtual + 1, max(2000, $anoAtual - 5));
            $painel['balanco'] = painelBalanco($this->financeiro_model->balancoAnual($ano), $ano);
        }

        if ($pode['produtos']) {
            $painel['estoque_lista'] = $this->mapos_model->produtosEstoqueBaixo(8);
        }

        // Radar de Rentabilidade — Inteligência de Tickets (STAGING only).
        // Somente leitura; não altera dados. Exige visualização de OS e financeira.
        if (($pode['os'] ?? false) && ($pode['balanco'] ?? false)) {
            $this->load->model('financeiro_model');
            $radarPeriodo = (string) $this->input->get('radar_periodo');
            $radarMes = (string) $this->input->get('radar_mes');
            $radarAno = (int) $this->input->get('radar_ano');
            $mesSelecionado = preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $radarMes) ? $radarMes : date('Y-m');
            if ($radarPeriodo === 'mes') {
                $radarDe = $mesSelecionado . '-01';
                $radarAte = (new DateTimeImmutable($radarDe))->modify('last day of this month')->format('Y-m-d');
            } elseif ($radarPeriodo === '3m') {
                $radarDe = date('Y-m-01', strtotime('-2 months', strtotime($hoje)));
                $radarAte = $hoje;
            } else {
                $radarPeriodo = '12m';
                $radarDe = date('Y-m-01', strtotime('-11 months', strtotime($hoje)));
                $radarAte = $hoje;
            }
            $painel['radar'] = $this->financeiro_model->radarRentabilidade($radarDe, $radarAte);
            $painel['radar_periodo'] = $radarPeriodo;
            $painel['radar_mes'] = $mesSelecionado;
        }

        $this->data = array_merge($this->data, $painel);

        if ($this->permite('aOs')) {
            $this->data['topbar_acao'] = ['label' => 'Nova OS', 'icon' => 'plus', 'href' => site_url('os/adicionar')];
        } elseif ($this->permite('aVenda')) {
            $this->data['topbar_acao'] = ['label' => 'Nova venda', 'icon' => 'plus', 'href' => site_url('vendas/adicionar')];
        }

        $this->data['menuPainel'] = 'Painel';
        $this->data['view'] = 'mapos/painel';

        return $this->layout();
    }

    /**
     * Lista de OS de um status para a seção do painel (#3036), em JSON
     * { result, html }. As abas por status trocam a lista sem recarregar.
     */
    public function painelOs()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['result' => false, 'message' => 'Você não tem permissão para visualizar O.S.']));
        }

        $this->load->helper(['os', 'painel']);
        $status = listagemFiltros(['status' => PAINEL_OS_ANDAMENTO], $this->input->get())['status'] ?? null;

        if ($status === null) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(422)
                ->set_output(json_encode(['result' => false, 'message' => 'Status inválido.']));
        }

        // Lista operacional sem limite temporal; mantém status, permissões e limite de linhas.
        $html = $this->load->view('mapos/partes/painel-os', [
            'os_lista' => $this->mapos_model->osParaPainel([$status], 8),
            'hoje' => date('Y-m-d'),
            'acoes_os' => ['ver' => $this->permite('vOs'), 'editar' => $this->permite('eOs'), 'imprimir' => $this->permite('vOs')],
        ], true);

        return $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode(['result' => true, 'html' => $html]));
    }

    /**
     * Lista de vendas de um status para a seção do painel (#3036), em JSON
     * { result, html }.
     */
    public function painelVendas()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vVenda')) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['result' => false, 'message' => 'Você não tem permissão para visualizar vendas.']));
        }

        $this->load->helper(['os', 'painel']);
        $status = listagemFiltros(['status' => PAINEL_VENDAS_ABAS], $this->input->get())['status'] ?? null;

        if ($status === null) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(422)
                ->set_output(json_encode(['result' => false, 'message' => 'Status inválido.']));
        }

        $html = $this->load->view('mapos/partes/painel-vendas', [
            'vendas_lista' => $this->mapos_model->vendasParaPainel([$status], 8),
            'acoes_vendas' => ['ver' => $this->permite('vVenda'), 'editar' => $this->permite('eVenda'), 'imprimir' => $this->permite('vVenda')],
        ], true);

        return $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode(['result' => true, 'html' => $html]));
    }

    /**
     * Série operacional de OS ativas para o gráfico do painel, sem corte por
     * data de abertura. A agenda continua filtrada pela data de entrega.
     */
    public function painelGraficoOs()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['result' => false, 'message' => 'Você não tem permissão para visualizar O.S.']));
        }

        $this->load->helper('painel');
        $fatias = painelOsGrafico($this->mapos_model->osResumoPorStatus(null, null, PAINEL_OS_ANDAMENTO));
        $html = $this->load->view('mapos/partes/painel-os-tabela', ['os_grafico' => $fatias], true);

        return $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode(['result' => true, 'fatias' => $fatias, 'html' => $html]));
    }

    /**
     * Minha conta (#2855): dados do usuário, foto e troca de senha, com os
     * componentes da v5.
     */
    public function minhaConta()
    {
        return $this->telaDaConta([]);
    }

    /**
     * @param  array<string, string>  $erros  Por campo da troca de senha
     */
    private function telaDaConta(array $erros)
    {
        $usuario = $this->mapos_model->getById($this->session->userdata('id_admin'));

        $this->data['usuario'] = $usuario;
        $this->data['avatar'] = layoutAvatarUrl($usuario->url_image_user ?? null, FCPATH . 'assets/userImage', base_url());
        $this->data['tem_foto'] = $this->data['avatar'] !== base_url() . 'assets/img/User.png';
        $this->data['pode_foto'] = $this->permite('cUsuario');
        $this->data['dois_fatores_ativo'] = (bool) ($usuario->totp_ativado_em ?? null);
        $this->data['erros'] = $erros;
        $this->data['view'] = 'mapos/minhaConta';

        return $this->layout();
    }

    /**
     * Grava o modo de cor do usuário logado (#2854): POST {modo}, chamado pela
     * topbar quando a pessoa troca claro, escuro ou sistema. Responde JSON.
     */
    public function salvarTemaModo()
    {
        $modo = strtolower(trim((string) $this->input->post('modo')));
        $this->load->helper('tema');
        $valido = $this->input->method() === 'post' && in_array($modo, TEMA_MODOS, true);
        $salvou = $valido && $this->mapos_model->salvarTemaModo((int) $this->session->userdata('id_admin'), $modo);

        if ($salvou) {
            $this->session->set_userdata('tema_modo_admin', $modo);
        }

        return $this->output
            ->set_status_header($valido ? 200 : 422)
            ->set_content_type('application/json', 'utf-8')
            ->set_output(json_encode(['result' => $salvou, 'modo' => $valido ? $modo : null]));
    }

    public function salvarTemaCor()
    {
        $cor = strtolower(trim((string) $this->input->post('cor')));
        $this->load->helper('tema');
        $valido = $this->input->method() === 'post' && in_array($cor, TEMA_CORES, true);
        $salvou = $valido && $this->mapos_model->salvarTemaCor((int) $this->session->userdata('id_admin'), $cor);

        if ($salvou) {
            $this->session->set_userdata('tema_cor_admin', $cor);
        }

        return $this->output
            ->set_status_header($valido ? 200 : 422)
            ->set_content_type('application/json', 'utf-8')
            ->set_output(json_encode(['result' => $salvou, 'cor' => $valido ? $cor : null]));
    }

    /**
     * Autenticação em dois fatores da própria conta (#2876): ativar (QR code e
     * código de confirmação), ver os códigos de recuperação uma vez, gerar
     * novos e desativar (os dois pedem a senha). Um grupo que exige o 2FA não
     * permite desativar.
     */
    public function doisFatores()
    {
        return $this->telaDoisFatores();
    }

    public function ativarDoisFatores()
    {
        $this->load->library('Totp');
        $usuario = $this->usuarioDoDoisFatores();
        $segredo = $this->session->userdata('totp_pendente');

        if ($this->input->method() !== 'post' || $usuario->totp_ativado_em || ! is_string($segredo) || $segredo === '') {
            return redirect('mapos/doisFatores');
        }

        // A senha também na ativação (#2879): num grupo que exige o 2FA, quem tem só a
        // senha de outra pessoa não pode cadastrar o próprio autenticador e trancá-la fora.
        if (! password_verify((string) $this->input->post('senha'), $usuario->senha)) {
            return $this->telaDoisFatores(['senha_ativar' => 'A senha não confere.']);
        }

        $passo = $this->totp->verificar($segredo, (string) $this->input->post('codigo'));
        if ($passo === null) {
            return $this->telaDoisFatores(['codigo' => 'Código incorreto. Confira o aplicativo e tente de novo.']);
        }

        $codigos = $this->totp->gerarCodigosDeRecuperacao();
        $salvou = $this->mapos_model->ativarTotp((int) $usuario->idUsuarios, $this->totp->cifrar($segredo), array_map([Totp::class, 'hashDoCodigo'], $codigos), $passo);

        if (! $salvou) {
            return $this->telaDoisFatores(['_geral' => 'Não foi possível ativar. Tente de novo.']);
        }

        $this->session->unset_userdata(['totp_pendente', 'exigir_2fa_cadastro']);
        log_info('Ativou a autenticação em dois fatores.');

        return $this->telaDoisFatores([], $codigos);
    }

    public function novosCodigosDoisFatores()
    {
        $this->load->library('Totp');
        $usuario = $this->usuarioDoDoisFatores();

        if ($this->input->method() !== 'post' || ! $usuario->totp_ativado_em) {
            return redirect('mapos/doisFatores');
        }
        if ($erro = $this->confirmarSenhaDoUsuario($usuario, (string) $this->input->post('senha'))) {
            return $this->telaDoisFatores(['senha_codigos' => $erro]);
        }

        $codigos = $this->totp->gerarCodigosDeRecuperacao();
        $this->mapos_model->substituirCodigosDeRecuperacao((int) $usuario->idUsuarios, array_map([Totp::class, 'hashDoCodigo'], $codigos));
        log_info('Gerou novos códigos de recuperação do 2FA.');

        return $this->telaDoisFatores([], $codigos);
    }

    public function desativarDoisFatores()
    {
        $usuario = $this->usuarioDoDoisFatores();

        if ($this->input->method() !== 'post' || ! $usuario->totp_ativado_em) {
            return redirect('mapos/doisFatores');
        }
        if ($this->mapos_model->grupoExige2fa((int) $usuario->permissoes_id)) {
            return $this->telaDoisFatores(['_geral' => 'O seu grupo de permissão exige o 2FA: não é possível desativar.']);
        }
        if ($erro = $this->confirmarSenhaDoUsuario($usuario, (string) $this->input->post('senha'))) {
            return $this->telaDoisFatores(['senha_desativar' => $erro]);
        }

        $this->mapos_model->desativarTotp((int) $usuario->idUsuarios);
        log_info('Desativou a autenticação em dois fatores.');
        $this->session->set_flashdata('success', 'Autenticação em dois fatores desativada.');

        return redirect('mapos/doisFatores');
    }

    /**
     * Confere a senha de quem já está logado antes de uma ação sensível, com o
     * limite de tentativas do login (#2879): quem tem uma sessão roubada não
     * pode adivinhar a senha sem limite. Devolve a mensagem de erro, ou null
     * se a senha confere.
     */
    private function confirmarSenhaDoUsuario(object $usuario, string $senha, string $mensagemErro = 'A senha não confere.'): ?string
    {
        $this->load->library('Limite_login');
        $resultado = $this->limite_login->confirmarSenha((string) $usuario->email, $this->input->ip_address(), $senha, (string) $usuario->senha);

        return match ($resultado) {
            Limite_login::SENHA_OK => null,
            Limite_login::SENHA_BLOQUEADA => Limite_login::MENSAGEM,
            default => $mensagemErro,
        };
    }

    private function usuarioDoDoisFatores(): object
    {
        $usuario = $this->mapos_model->usuarioParaLoginPorId((int) $this->session->userdata('id_admin'));
        if (! $usuario) {
            redirect('login/sair');
        }

        return $usuario;
    }

    /**
     * @param  array<string, string>  $erros
     * @param  list<string>|null      $codigos  Códigos de recuperação recém-gerados (mostrados só agora)
     */
    private function telaDoisFatores(array $erros = [], ?array $codigos = null)
    {
        $this->load->library('Totp');
        $usuario = $this->usuarioDoDoisFatores();
        $ativo = (bool) $usuario->totp_ativado_em;

        $this->data['ativo'] = $ativo;
        $this->data['exigido'] = $this->mapos_model->grupoExige2fa((int) $usuario->permissoes_id);
        $this->data['restantes'] = $ativo ? $this->mapos_model->codigosDeRecuperacaoRestantes((int) $usuario->idUsuarios) : 0;
        $this->data['codigos'] = $codigos;
        $this->data['erros'] = $erros;
        $this->data['qr'] = null;
        $this->data['segredo'] = null;

        if (! $ativo && $codigos === null) {
            // O segredo só vai para o banco depois que o usuário prova que o aplicativo o leu.
            $segredo = $this->session->userdata('totp_pendente');
            if (! is_string($segredo) || $segredo === '') {
                $segredo = $this->totp->criarSegredo();
                $this->session->set_userdata('totp_pendente', $segredo);
            }
            $this->data['qr'] = $this->totp->qrCodeDataUri((string) $usuario->email, $segredo);
            $this->data['segredo'] = Totp::formatarSegredo($segredo);
        }

        $this->data['view'] = 'mapos/doisFatores';

        return $this->layout();
    }

    /**
     * Troca a senha do próprio usuário. Os erros aparecem no campo; a senha
     * atual precisa conferir, e a nova tem de ter ao menos 8 caracteres e ser
     * repetida igual (antes a confirmação só era conferida no navegador).
     */
    public function alterarSenha()
    {
        // Só POST confere a senha: um GET (link, imagem de terceiros) não pode
        // gastar as tentativas de quem está logado (#2879).
        if ($this->input->method() !== 'post') {
            return redirect('mapos/minhaConta');
        }

        $current_user = $this->mapos_model->getById($this->session->userdata('id_admin'));

        if (! $current_user) {
            $this->session->set_flashdata('error', 'Ocorreu um erro ao pesquisar usuário!');
            redirect('mapos/minhaConta');
        }

        $erros = $this->validarFormulario('alterar_senha');

        if ($erros === [] && ($erro = $this->confirmarSenhaDoUsuario($current_user, (string) $this->input->post('oldSenha'), 'A senha atual não confere.'))) {
            $erros['oldSenha'] = $erro;
        }

        if ($erros !== []) {
            return $this->telaDaConta($erros);
        }

        if ($this->mapos_model->alterarSenha($this->input->post('novaSenha'))) {
            log_info('Alterou a própria senha.');
            $this->session->set_flashdata('success', 'Senha alterada com sucesso!');
        } else {
            $this->session->set_flashdata('error', 'Ocorreu um erro ao tentar alterar a senha!');
        }

        redirect('mapos/minhaConta');
    }

    /**
     * Busca geral (#2855), a da topbar: clientes, OS, produtos e serviços. Cada
     * grupo só aparece para quem pode visualizá-lo; sem termo, a tela só pede
     * o que buscar.
     */
    public function pesquisar()
    {
        $termo = mb_substr(trim((string) $this->input->get('termo')), 0, 100);
        $pode = [
            'clientes' => $this->permite('vCliente'),
            'os' => $this->permite('vOs'),
            'produtos' => $this->permite('vProduto'),
            'servicos' => $this->permite('vServico'),
        ];
        $resultados = $termo === '' ? [] : $this->mapos_model->pesquisar($termo);

        $this->data['termo'] = $termo;
        $this->data['pode'] = $pode + [
            'editar_cliente' => $this->permite('eCliente'),
            'editar_os' => $this->permite('eOs'),
            'editar_produto' => $this->permite('eProduto'),
            'editar_servico' => $this->permite('eServico'),
        ];
        foreach ($pode as $grupo => $permitido) {
            $this->data[$grupo] = $permitido ? ($resultados[$grupo] ?? []) : [];
        }
        $this->data['view'] = 'mapos/pesquisa';

        return $this->layout();
    }

    /**
     * Resultados da paleta Ctrl+K, em JSON (#2850). Mesmas permissões da
     * busca completa: um grupo que o usuário não pode ver nem é consultado.
     */
    public function buscaRapida()
    {
        $termo = mb_substr(trim((string) $this->input->get('termo')), 0, 100);
        $grupos = [];

        if (mb_strlen($termo) >= 2) {
            $this->load->helper('os');
            $r = $this->mapos_model->buscaRapida($termo);

            if ($this->permite('vCliente')) {
                $grupos[] = ['chave' => 'clientes', 'titulo' => 'Clientes e fornecedores', 'itens' => array_map(static fn ($c) => [
                    'titulo' => (string) $c->nomeCliente,
                    'detalhe' => trim(implode(' · ', array_filter([(string) $c->documento, (string) ($c->celular ?: $c->telefone)]))),
                    'url' => site_url('clientes/visualizar/' . (int) $c->idClientes),
                ], $r['clientes'])];
            }
            if ($this->permite('vOs')) {
                $grupos[] = ['chave' => 'os', 'titulo' => 'Ordens de serviço', 'itens' => array_map(static fn ($o) => [
                    'titulo' => 'OS #' . (int) $o->idOs,
                    'detalhe' => trim(implode(' · ', array_filter([(string) $o->nomeCliente, (string) $o->status]))),
                    'url' => site_url('os/visualizar/' . (int) $o->idOs),
                ], $r['os'])];
            }
            if ($this->permite('vProduto')) {
                $grupos[] = ['chave' => 'produtos', 'titulo' => 'Produtos', 'itens' => array_map(static fn ($p) => [
                    'titulo' => (string) $p->descricao,
                    'detalhe' => dinheiro($p->precoVenda) . ' · estoque ' . (float) $p->estoque,
                    'url' => site_url('produtos/visualizar/' . (int) $p->idProdutos),
                ], $r['produtos'])];
            }
            if ($this->permite('vServico')) {
                $grupos[] = ['chave' => 'servicos', 'titulo' => 'Serviços', 'itens' => array_map(static fn ($s) => [
                    'titulo' => (string) $s->nome,
                    'detalhe' => dinheiro($s->preco),
                    // Serviço não tem tela de visualização: abre a listagem (vServico) já filtrada.
                    'url' => site_url('servicos') . '?pesquisa=' . rawurlencode((string) $s->nome),
                ], $r['servicos'])];
            }
        }

        return $this->output
            ->set_content_type('application/json', 'utf-8')
            ->set_header('Cache-Control: private, no-store')
            ->set_output(json_encode([
                'termo' => $termo,
                'grupos' => array_values(array_filter($grupos, static fn ($g) => $g['itens'] !== [])),
                'todos' => site_url('mapos/pesquisar') . '?termo=' . rawurlencode($termo),
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));
    }

    public function backup()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cBackup')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para efetuar backup.');
            redirect(base_url());
        }

        $this->load->dbutil();
        $prefs = [
            'format' => 'zip',
            'foreign_key_checks' => false,
            'filename' => 'backup' . date('d-m-Y') . '.sql',
            // Segredos temporários que um backup nunca deve levar (#2879): o id da
            // linha de ci_sessions é o próprio cookie de sessão de quem está logado.
            'ignore' => ['ci_sessions', 'login_attempts', 'api_refresh_tokens', 'api_rate_limit', 'resets_de_senha'],
        ];

        $backup = $this->dbutil->backup($prefs);

        // O backup só é entregue como download. Antes ele também era "gravado"
        // em base_url() . 'backup/backup.zip': uma URL, então a gravação falhava
        // sempre; e, se funcionasse, deixaria o dump do banco numa pasta
        // pública (#2856).
        log_info('Efetuou backup do banco de dados.');

        $this->load->helper('download');
        force_download(backupNomeArquivo(time()), $backup);
    }

    /**
     * Emitente (#2846): dados da empresa nas impressões, nos e-mails e no PIX,
     * num formulário só (cadastra quando ainda não há, senão edita o que
     * existe; o id nunca vem do POST). O logo é opcional e troca só o arquivo
     * dele (na v4 trocar o logo apagava a pasta de uploads inteira).
     */
    public function emitente()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cEmitente')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para configurar emitente.');
            redirect(base_url());
        }

        $this->load->helper('configuracoes');
        $emitente = $this->mapos_model->getEmitente();
        $erros = [];

        if ($this->input->method() === 'post') {
            [$dados, $erros] = emitenteDadosDoFormulario($this->input->post());

            $enviouLogo = isset($_FILES['userfile']) && ($_FILES['userfile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if ($erros === [] && $enviouLogo) {
                [$arquivo, $erroLogo] = $this->enviarImagem(FCPATH . 'assets/uploads');
                if ($arquivo === null) {
                    $erros['userfile'] = $erroLogo;
                } else {
                    $anterior = $emitente ? emitenteArquivoDoLogo($emitente->url_logo, FCPATH . 'assets/uploads') : null;
                    $dados['url_logo'] = base_url('assets/uploads/' . $arquivo);
                }
            } elseif ($erros === [] && ! $emitente) {
                $dados['url_logo'] = '';
            }

            if ($erros === []) {
                $salvou = $emitente
                    ? $this->mapos_model->edit('emitente', $dados, 'id', (int) $emitente->id)
                    : $this->mapos_model->add('emitente', $dados);

                if ($salvou) {
                    if (! empty($anterior)) {
                        @unlink($anterior);
                    }
                    log_info($emitente ? 'Alterou informações de emitente.' : 'Adicionou informações de emitente.');
                    $this->session->set_flashdata('success', 'Dados do emitente salvos.');

                    return redirect('mapos/emitente');
                }

                $erros['_geral'] = 'Não foi possível salvar. Tente de novo.';
            }
        }

        $post = $this->input->method() === 'post' ? $this->input->post() : null;
        $campos = ['nome', 'cnpj', 'ie', 'cep', 'rua', 'numero', 'bairro', 'cidade', 'estado', 'telefone', 'email'];
        $valores = [];
        foreach ($campos as $campo) {
            $valores[$campo] = $post !== null
                ? (is_scalar($post[$campo] ?? null) ? trim((string) $post[$campo]) : '')
                : (string) ($emitente->{$campo === 'estado' ? 'uf' : $campo} ?? '');
        }

        $this->data['menuConfiguracoes'] = 'Configuracoes';
        $this->data['emitente'] = $emitente;
        $this->data['valores'] = $valores;
        $this->data['erros'] = $erros;
        $this->data['view'] = 'mapos/emitente';

        return $this->layout();
    }

    /**
     * Grava a imagem enviada em userfile (png, jpg, bmp até 2 MB, nome
     * aleatório) e devolve [nome do arquivo, null] ou [null, mensagem]. Na
     * v4 o erro de upload aparecia cru na tela e a página parava.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function enviarImagem(string $pasta): array
    {
        if (!is_dir($pasta) && !@mkdir($pasta, DIR_WRITE_MODE, true)) {
            return [null, 'Não foi possível criar a pasta de uploads no servidor.'];
        }

        // Acima do limite do PHP o arquivo nem chega: a mensagem do CI fala em
        // "configuração do PHP", que não ajuda quem está enviando.
        if (in_array($_FILES['userfile']['error'] ?? UPLOAD_ERR_OK, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return [null, 'A imagem passa de 2 MB. Reduza o tamanho e envie de novo.'];
        }

        armazenamentoProtegerPastaPublica($pasta);

        $this->load->library('upload');

        $this->upload->initialize([
            // SVG fora da lista: é um documento XML que pode carregar script e
            // seria servido a partir da própria origem da aplicação.
            'upload_path' => $pasta,
            'allowed_types' => 'png|jpg|jpeg|bmp',
            'max_size' => 2048,
            'remove_space' => true,
            'encrypt_name' => true,
        ]);

        // Mensagens do upload em português: o idioma global é english, e a
        // biblioteca carrega o arquivo de idioma ao registrar cada erro (como
        // em validarFormulario()).
        $idioma = $this->config->item('language');
        $this->config->set_item('language', 'pt-br');
        try {
            $enviou = $this->upload->do_upload('userfile');
            $erro = $enviou ? null : (trim(strip_tags($this->upload->display_errors('', ''))) ?: 'Não foi possível enviar a imagem.');
        } finally {
            $this->config->set_item('language', $idioma);
        }

        if (! $enviou) {
            return [null, $erro];
        }

        // O conteúdo precisa ser mesmo uma imagem da extensão e ter um número
        // razoável de pixels (a logo vai para PDFs, que descompactam a imagem).
        if (($erroConteudo = armazenamentoValidarEnvio($this->upload->data())) !== null) {
            return [null, $erroConteudo];
        }

        return [$this->upload->data('file_name'), null];
    }

    public function uploadUserImage()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cUsuario')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para mudar a foto.');
            redirect(base_url());
        }

        $id = $this->session->userdata('id_admin');
        if ($id == null || !is_numeric($id)) {
            $this->session->set_flashdata('error', 'Ocorreu um erro ao tentar alterar sua foto.');
            redirect('mapos/minhaConta');
        }

        $usuario = $this->mapos_model->getById($id);

        [$image, $erroUpload] = $this->enviarImagem(FCPATH . 'assets/userImage');
        if ($image === null) {
            $this->session->set_flashdata('error', $erroUpload);
            redirect('mapos/minhaConta');
        }

        // A foto antiga sai só depois que a nova foi gravada.
        $antiga = FCPATH . 'assets/userImage/' . basename((string) $usuario->url_image_user);
        if ((string) $usuario->url_image_user !== '' && is_file($antiga)) {
            unlink($antiga);
        }
        $imageUserPath = $image;
        $retorno = $this->mapos_model->editImageUser($id, $imageUserPath);

        if ($retorno) {
            // A chave que o layout lê (a mesma do login): sem ela o avatar da topbar
            // só mudava no login seguinte.
            $this->session->set_userdata('url_image_user_admin', $imageUserPath);
            $this->session->set_flashdata('success', 'Foto alterada com sucesso.');
            log_info('Alterou a Imagem do Usuario.');
        } else {
            $this->session->set_flashdata('error', 'Ocorreu um erro ao tentar alterar sua foto.');
        }
        redirect('mapos/minhaConta');
    }

    /**
     * Fila de e-mails (#2846), no padrão das listagens (#2852): filtro de
     * situação na URL e exclusão em modal-confirm.
     */
    public function emails()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cEmail')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar fila de e-mails');
            redirect(base_url());
        }

        $this->load->helper('configuracoes');
        $this->load->model('email_model');

        $filtros = listagemFiltros(['status' => ['pending', 'sending', 'sent', 'failed']], $this->input->get());
        $offset = (int) $this->uri->segment(3);
        $total = $this->email_model->contar($filtros);

        $this->data['menuConfiguracoes'] = 'Email';
        $this->data['filtros'] = $filtros;
        $this->data['total'] = $total;
        $this->data['results'] = $this->email_model->listar($filtros, (int) $this->data['configuration']['per_page'], $offset);
        $this->data['paginacao'] = $this->paginacao(site_url('mapos/emails'), $total, $offset, null, $filtros);
        $this->data['view'] = 'emails/emails';

        return $this->layout();
    }

    public function excluirEmail()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cEmail')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para excluir e-mail da fila.');
            redirect(base_url());
        }

        $id = (int) $this->input->post('id');
        $voltar = 'mapos/emails' . listagemQuery(listagemFiltros(['status' => ['pending', 'sending', 'sent', 'failed']], $this->input->get()));

        $this->load->model('email_model');
        if ($id <= 0 || !$this->email_model->getById($id)) {
            $this->session->set_flashdata('error', 'E-mail não encontrado na fila.');
            redirect($voltar);
        }

        $this->email_model->delete('email_queue', 'id', $id);
        log_info('Removeu um e-mail da fila de envio. ID: ' . $id);

        $this->session->set_flashdata('success', 'E-mail removido da fila.');
        redirect($voltar);
    }

    /**
     * Central de provedores e grade anual do calendário operacional inteligente.
     * Escopo cSistema: somente leitura GET; toda gravação é POST com CSRF, e a
     * camada administrativa preserva compromissos/promessas e decisões existentes.
     */
    public function calendarioOperacional()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'cSistema')) {
            return redirect(base_url());
        }
        $this->load->helper(['url', 'os']);
        // `libraries/` do CI3 não tem autoload de classe, e a ordem importa: o
        // require interno de dependências acontece no construtor de
        // Os_calendario_funcionamento, mas nós instanciamos Os_calendario_operacional
        // ANTES dele. Carregar só o funcionamento dava 500 em produção
        // ("Class Os_calendario_operacional not found") mesmo com os testes verdes,
        // porque o bootstrap dos testes já tinha carregado as duas classes.
        require_once APPPATH . 'libraries/Os_calendario_operacional.php';
        require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';
        $cal = new Os_calendario_operacional(['db' => $this->db]);
        $operacao = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $cal]);
        $ano = (int) $this->input->get('ano', true);
        if ($ano < 1900 || $ano > 2199) {
            $ano = (int) date('Y');
        }
        $this->data['titulo'] = 'Calendário operacional inteligente';
        $this->data['estado'] = $operacao->estadoProvedores();
        $this->data['grade'] = $operacao->gradeAno($ano);
        $this->data['aviso_revisao'] = $operacao->avisoRevisaoAnual();
        $this->data['historico_importacoes'] = $operacao->historicoImportacoes(10);
        $this->data['ano'] = $ano;
        $this->data['url_acao'] = site_url('mapos/calendarioOperacionalAcao');
        $this->data['url_grade'] = site_url('mapos/calendarioOperacional');
        $this->data['view'] = 'mapos/calendario_operacional';

        return $this->layout();
    }

    /** Ações administrativas do calendário (XHR JSON, CSRF, cSistema). */
    public function calendarioOperacionalAcao()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'cSistema')) {
            return $this->output->set_content_type('application/json')->set_status_header(403)->set_output(json_encode(['ok' => false, 'message' => 'Acesso não autorizado.']));
        }
        if ($this->input->method() !== 'post') {
            return $this->output->set_content_type('application/json')->set_status_header(405)->set_output(json_encode(['ok' => false, 'message' => 'Use POST.']));
        }
                require_once APPPATH . 'libraries/Os_calendario_operacional.php';
        require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';
        $cal = new Os_calendario_operacional(['db' => $this->db]);
        $operacao = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $cal]);
        $acao = trim((string) $this->input->post('acao', true));
        $resultado = match ($acao) {
            'configurar' => $operacao->salvarConfiguracao($this->input->post() ?: []),
            'testar' => $operacao->testarConexao((string) $this->input->post('provedor', true), (int) $this->input->post('ano')),
            'importar' => $operacao->importar((int) $this->input->post('ano'), ['usuarios_id' => (int) $this->session->userdata('id_admin')]),
            'funcionamento' => $operacao->definirFuncionamento($this->input->post() + ['usuarios_id' => (int) $this->session->userdata('id_admin')]),
            'fechar' => $operacao->fecharDia($this->input->post() + ['usuarios_id' => (int) $this->session->userdata('id_admin')]),
            'limpar' => $operacao->limparFuncionamento((string) $this->input->post('data', true)),
            default => ['ok' => false, 'codigo' => 'acao_invalida', 'mensagem' => 'Ação de calendário desconhecida.'],
        };
        $status = ($resultado['ok'] ?? false) ? 200 : 422;
        if ($status === 200) {
            log_info('Atualizou o calendário operacional: ' . $acao . '.');
        }

        return $this->output->set_content_type('application/json')->set_status_header($status)->set_output(json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Configurações do sistema (#2846), em abas por link (?aba=). Cada aba é
     * um formulário que grava só os campos dela, na tabela configuracoes ou
     * no .env (configuracaoCampos()). Segredos do .env não voltam para a tela
     * e, em branco, ficam como estão.
     */
    public function configurar()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cSistema')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para configurar o sistema');
            redirect(base_url());
        }

        $this->load->helper(['configuracoes', 'os']);
        $aba = listagemFiltros(['aba' => array_keys(CONFIG_ABAS)], $this->input->get())['aba'] ?? 'geral';
        $erros = [];

        if ($this->input->method() === 'post' && $aba !== 'sistema') {
            [$config, $env, $erros] = configuracaoDadosDoFormulario($aba, $this->input->post());

            if ($erros === [] && $env !== [] && !$this->gravarEnv($env)) {
                $erros['_geral'] = 'Não foi possível gravar o arquivo application/.env. Confira a permissão de escrita.';
            }

            if ($erros === [] && ($config === [] || $this->mapos_model->saveConfiguracao($config))) {
                log_info('Alterou as configurações do sistema (' . CONFIG_ABAS[$aba] . ').');
                $this->session->set_flashdata('success', 'Configurações salvas.');

                if ($aba === 'seguranca' && function_exists('sessaoIdlePoliticaGravarCache')) {
                    sessaoIdlePoliticaGravarCache();
                }

                return redirect('mapos/configurar' . ($aba === 'geral' ? '' : listagemQuery(['aba' => $aba])));
            }

            $erros['_geral'] ??= 'Não foi possível salvar. Tente de novo.';
        }

        $this->data['menuConfiguracoes'] = 'Sistema';
        $this->data['aba'] = $aba;
        $this->data['campos'] = configuracaoCampos($aba);
        $this->data['valores'] = configuracaoValores($aba, $this->input->method() === 'post' ? $this->input->post() : null, $this->data['configuration'], $_ENV);
        $this->data['erros'] = $erros;
        $this->data['tema_pessoal'] = configuracaoTemaPessoal($this->data['configuration']);
        $this->data['pode_backup'] = $this->permite('cBackup');
        $this->data['view'] = 'mapos/configurar';

        return $this->layout();
    }

    /** Grava as chaves no application/.env (configuracaoEnvAtualizado()). */
    private function gravarEnv(array $valores): bool
    {
        $arquivo = dirname(__FILE__, 2) . DIRECTORY_SEPARATOR . '.env';
        $conteudo = is_readable($arquivo) ? (string) file_get_contents($arquivo) : '';

        return is_writable($arquivo) && file_put_contents($arquivo, configuracaoEnvAtualizado($conteudo, $valores)) !== false;
    }

    public function atualizarBanco()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'cSistema')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para configurar o sistema');
            redirect(base_url());
        }

        // Só por POST (com o token CSRF): na v4 bastava abrir o link.
        if ($this->input->method() !== 'post') {
            return redirect('mapos/configurar?aba=sistema');
        }

        $this->load->library('migration');

        try {
            $resultado = $this->migration->latest();
        } catch (Throwable $erro) {
            // Uma migration que não consegue terminar (p. ex. STORAGE_PATH sem permissão) para aqui
            // com a causa; a versão do banco fica na última que concluiu e a próxima tentativa continua dela.
            log_message('error', 'Atualizar banco: ' . $erro->getMessage());
            $this->session->set_flashdata('error', 'A atualização do banco parou: ' . $erro->getMessage());

            return redirect('mapos/configurar?aba=sistema');
        }

        if ($resultado === false) {
            $this->session->set_flashdata('error', $this->migration->error_string());
        } else {
            $this->session->set_flashdata('success', 'Banco de dados atualizado com sucesso!');

            return redirect(base_url());
        }

        return redirect('mapos/configurar?aba=sistema');
    }

    /**
     * Tela da atualização do Map-OS (#2871): consulta a última release do
     * GitHub e mostra a versão, o changelog e o botão de aplicar. Nada é
     * baixado aqui.
     */
    public function atualizacao()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'cSistema')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para configurar o sistema');

            return redirect(base_url());
        }

        $this->load->library('github_updater');

        $release = null;
        $erro = null;
        try {
            $release = $this->github_updater->ultimaRelease();
        } catch (Throwable $e) {
            log_message('error', 'Atualização do Map-OS: ' . $e->getMessage());
            $erro = 'Não foi possível consultar as releases no GitHub agora. Tente de novo em alguns minutos.';
        }

        $this->data['versao_atual'] = $this->github_updater->versaoAtual();
        $this->data['release'] = $release;
        $this->data['tem_atualizacao'] = $this->github_updater->temAtualizacao($release);
        $this->data['versao_principal'] = $this->github_updater->mudaVersaoPrincipal($release);
        $this->data['guia_versao_principal'] = $this->data['versao_principal'] ? $this->github_updater->guiaDaVersaoPrincipal($release) : null;
        $this->data['exige_confirmacao'] = $this->github_updater->exigeConfirmacao($release);
        $this->data['ultimo_uso_api'] = $this->data['versao_principal'] ? $this->github_updater->ultimoUsoDaApiAntiga() : null;
        $this->data['problemas'] = $this->github_updater->problemasDoAmbiente();
        $this->data['erro'] = $erro;
        $this->data['view'] = 'mapos/atualizacao';

        return $this->layout();
    }

    /**
     * Aplica a atualização escolhida na tela (POST com CSRF e a tag). O
     * download só vem da release com tag e é conferido pelo SHA256; ver
     * Github_updater::atualizar().
     */
    public function atualizarMapos()
    {
        if (! $this->permission->checkPermission($this->session->userdata('permissao'), 'cSistema')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para configurar o sistema');

            return redirect(base_url());
        }

        if ($this->input->method() !== 'post') {
            return redirect('mapos/atualizacao');
        }

        $this->load->library('github_updater');

        try {
            $resultado = $this->github_updater->atualizar((string) $this->input->post('versao'), $this->input->post('confirmar_versao_principal') === '1');
            log_info('Atualizou o Map-OS para a versão ' . $resultado['versao'] . '.');
            $this->session->set_flashdata('success', 'Map-OS atualizado para a versão ' . $resultado['versao'] . '. Agora clique em "Atualizar banco de dados" para aplicar as mudanças das tabelas.');

            return redirect('mapos/configurar?aba=sistema');
        } catch (Throwable $e) {
            log_message('error', 'Atualização do Map-OS: ' . $e->getMessage());
            $this->session->set_flashdata('error', $e instanceof RuntimeException ? $e->getMessage() : 'Erro ao atualizar o Map-OS. Veja o log da aplicação.');

            return redirect('mapos/atualizacao');
        }
    }

    public function calendario()
    {
        if (!$this->permission->checkPermission($this->session->userdata('permissao'), 'vOs')) {
            $this->session->set_flashdata('error', 'Você não tem permissão para visualizar O.S.');
            redirect(base_url());
        }
        $this->load->model('os_model');
        $this->load->helper('status');
        // Status fora da lista é ignorado (mostra todos). A agenda trabalha com
        // os 7 status operacionais definitivos e, enquanto existirem OS legadas
        // ainda não regularizadas, também com Faturado/Entregue — leitura de
        // histórico, nunca atribuição. Negociação e Aprovado foram removidos da
        // lista operacional definitiva.
        $statusCalendario = array_merge(OS_STATUS_OPERACIONAIS_IDS, OS_STATUS_LEGADOS_NAO_OPERACIONAIS);
        $status = listagemFiltros(['status' => $statusCalendario], $this->input->get())['status'] ?? null;
        // O FullCalendar manda start/end em ISO 8601; sem eles (ou com lixo) a
        // consulta virava `dataFinal >= NULL` e quebrava com erro 500 (#2901).
        $start = dataIsoParaYmd($this->input->get('start'));
        $end = dataIsoParaYmd($this->input->get('end'));

        if ($start === null || $end === null || $start > $end) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'Informe start e end válidos (AAAA-MM-DD).']));
        }

        $allOs = $this->mapos_model->calendario(
            $start,
            $end,
            $status
        );
        // Só texto e URLs (painelEventoDaOs()); o painel monta o modal.
        $this->load->helper(['os', 'painel']);
        require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
        require_once APPPATH . 'models/Os_compromisso_model.php';
        $podeEditar = $this->permite('eOs');
        $hoje = (new DateTimeImmutable('now', Os_compromisso_prazo::zona()))->format('Y-m-d');
        // Compromissos vigentes em lote: a agenda é uma tela grande, um SELECT por
        // OS deixaria o feed lento e a regra de prazo acabaria duplicada na view.
        $modelo = new Os_compromisso_model(['db' => $this->db]);
        $ativos = $modelo->esquemaPronto()
            ? $modelo->compromissosAtivosPorOsLote(array_map(static fn ($os): int => (int) $os->idOs, $allOs))
            : [];
        $events = array_map(fn ($os) => painelEventoDaOs(
            $os,
            site_url('os/visualizar/' . (int) $os->idOs),
            $podeEditar && $this->os_model->isEditable($os->idOs) ? site_url('os/editar/' . (int) $os->idOs) : null,
            $ativos[(int) $os->idOs] ?? null,
            $hoje
        ), $allOs);

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(200)
            ->set_output(json_encode($events));
    }

    /**
     * Resumo operacional de um dia para a agenda: capacidade, vagas, vencidos,
     * urgências e equipamentos aguardando retirada. Somente leitura; usa a MESMA
     * regra do serviço (nenhuma contagem reimplementada na view) e a agenda
     * existente do painel como consumidora.
     */
    public function agendaCompromissos()
    {
        if (! $this->permite('vOs')) {
            return $this->output->set_content_type('application/json')->set_status_header(403)->set_output(json_encode(['ok' => false, 'message' => 'Acesso não autorizado.']));
        }
        $data = osDataParaBanco($this->input->get('data', true));
        if ($data === null) {
            return $this->output->set_content_type('application/json')->set_status_header(400)->set_output(json_encode(['ok' => false, 'message' => 'Informe data válida (AAAA-MM-DD).']));
        }
        $this->load->library('Os_compromisso_service');
        $service = new Os_compromisso_service(['db' => $this->db]);
        $agenda = $service->agenda($data);

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(($agenda['ok'] ?? false) ? 200 : 400)
            ->set_output(json_encode($agenda));
    }

    /** Leitura da capacidade para o formulário de promessa; não grava nem reserva. */
    public function compromissoDisponibilidade()
    {
        if (! $this->permite('vOs')) {
            return $this->output->set_content_type('application/json')->set_status_header(403)->set_output(json_encode(['ok'=>false,'message'=>'Acesso não autorizado.']));
        }
        $data = osDataParaBanco($this->input->get('data', true));
        if ($data === null) {
            return $this->output->set_content_type('application/json')->set_status_header(400)->set_output(json_encode(['ok'=>false,'message'=>'Data inválida.']));
        }
        // `os` desconta a própria reserva: editar uma OS não pode fazê-la competir
        // com a vaga que já é dela.
        $excluir = is_numeric($this->input->get('os')) ? max(0, (int) $this->input->get('os')) : null;
        $this->load->library('Os_compromisso_service');
        $service = new Os_compromisso_service(['db' => $this->db]);

        return $this->output->set_content_type('application/json')->set_status_header(200)->set_output(json_encode($service->disponibilidade($data, $excluir)));
    }

    /**
     * Calendário mensal de disponibilidade: ocupação, capacidade, feriados e
     * cobertura do ano, para o modal de conflito escolher outra data com o
     * quadro real na tela. É somente leitura e usa o MESMO serviço (nenhuma regra
     * de capacidade ou de calendário reimplementada aqui).
     *
     * `mes` = AAAA-MM; sem ele, o mês corrente. `os` desconta a própria reserva.
     */
    public function calendarioDisponibilidade()
    {
        if (! $this->permite('vOs')) {
            return $this->output->set_content_type('application/json')->set_status_header(403)->set_output(json_encode(['ok' => false, 'message' => 'Acesso não autorizado.']));
        }
        $mes = (string) $this->input->get('mes', true);
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $mes, $p) !== 1) {
            $agora = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
            $p = [$agora->format('Y-m'), $agora->format('Y'), $agora->format('m')];
        }
        $excluir = is_numeric($this->input->get('os')) ? max(0, (int) $this->input->get('os')) : null;
        $this->load->library('Os_compromisso_service');
        $service = new Os_compromisso_service(['db' => $this->db]);
        $calendario = $service->calendario();
        $ano = (int) $p[1];
        $mesNum = (int) $p[2];
        $inicioMes = sprintf('%04d-%02d-01', $ano, $mesNum);
        $fimMes = (new DateTimeImmutable($inicioMes))->modify('last day of this month')->format('Y-m-d');
        // Chamado em loop por dia: um SELECT por data seriam 31 consultas por mês
        // navegado. O calendário pré-carrega o mês inteiro de uma vez.
        if ($calendario !== null && $calendario->esquemaDisponivel()) {
            $calendario->cobrirIntervalo($inicioMes, $fimMes);
        }

        $datas = [];
        $cursor = new DateTimeImmutable($inicioMes);
        $fim = $cursor->modify('last day of this month');
        while ($cursor <= $fim) {
            $datas[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }
        $ocupacao = $service->ocupacao($datas, $excluir);
        $saida = [];
        foreach ($datas as $data) {
            $linha = $ocupacao[$data] ?? [];
            $situacao = null;
            if ($calendario !== null && $calendario->esquemaDisponivel()) {
                $situacao = $calendario->situacao($data);
            }
            $saida[$data] = [
                'data' => $data,
                'util' => $situacao !== null ? (bool) $situacao['util'] : (bool) ($linha['util'] ?? true),
                'feriado' => $situacao !== null && in_array((string) ($situacao['motivo'] ?? ''), ['feriado', 'fechamento', 'folga_declarada'], true)
                    ? ['nome' => $situacao['nome'] ?? null, 'abrangencia' => $situacao['abrangencia'] ?? null, 'tipo' => $situacao['motivo']]
                    : null,
                'capacidade' => (int) ($linha['capacidade'] ?? 0),
                'capacidade_valida' => (bool) ($linha['capacidade_valida'] ?? false),
                'ocupacao' => (int) ($linha['ocupacao'] ?? 0),
                'vagas' => (int) ($linha['vagas'] ?? 0),
                'esgotado' => (bool) ($linha['esgotado'] ?? false),
                'excedido' => (bool) ($linha['excedido'] ?? false),
                'rotulo' => (string) ($linha['rotulo'] ?? ''),
                // Fatos do dia operacional: sem eles a tela não consegue distinguir
                // "dia passado" de "dia sem vaga", e anunciava vaga verde em data que
                // o serviço recusaria no salvamento (requisito §9/§10 da homologação).
                'data_passada' => (bool) ($linha['data_passada'] ?? false),
                'e_hoje' => (bool) ($linha['e_hoje'] ?? false),
                'dia_operacional' => (string) ($linha['dia_operacional'] ?? ''),
            ];
            // Data passada nunca mostra vaga disponível: não é dia em que se possa
            // prometer, com ou sem urgência. A consulta histórica continua 200.
            if ($saida[$data]['data_passada']) {
                $saida[$data]['vagas'] = 0;
                $saida[$data]['disponivel_normal'] = false;
            }
            // O dia não útil não tem vaga normal, mesmo que a capacidade sobre.
            if (! $saida[$data]['util']) {
                $saida[$data]['vagas'] = 0;
                $saida[$data]['disponivel_normal'] = false;
            } else {
                $saida[$data]['disponivel_normal'] = (bool) ($linha['disponivel'] ?? false);
            }
        }

        return $this->output->set_content_type('application/json')->set_status_header(200)->set_output(json_encode([
            'ok' => true,
            'ano' => $ano,
            'mes' => $mesNum,
            'dias' => $saida,
            'cobertura' => $calendario !== null ? $calendario->cobertura($ano) : ['ano' => $ano, 'situacao' => 'desconhecida'],
            'localizacao' => $calendario !== null ? $calendario->localizacao() : null,
            'sugestao' => $service->sugerirData($excluir),
        ]));
    }

    /** Normaliza as janelas temporais do Radar sem manter estado ou cache. */
    private function periodoRadarDetalhado(?string $janela, int $ano, ?string $mes, string $hoje): array
    {
        $janela = (string) $janela;
        $mes = (string) $mes;
        if ($janela === 'civil' && $ano > 1900) {
            return [sprintf('%s-01-01', $ano), sprintf('%s-12-31', $ano), 'civil', $ano, sprintf('%s-01', $ano)];
        }
        if ($janela === 'mes' && preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
            $de = $mes . '-01';
            return [$de, (new DateTimeImmutable($de))->modify('last day of this month')->format('Y-m-d'), 'mes', (int) substr($mes, 0, 4), $mes];
        }
        if ($janela === '3m') {
            return [date('Y-m-01', strtotime('-2 months', strtotime($hoje))), $hoje, '3m', (int) date('Y', strtotime($hoje)), date('Y-m', strtotime($hoje))];
        }
        return [date('Y-m-01', strtotime('-11 months', strtotime($hoje))), $hoje, '12m', (int) date('Y', strtotime($hoje)), date('Y-m', strtotime($hoje))];
    }

    /**
     * Radar de Rentabilidade — dados para o bloco do Painel e para a página
     * detalhada "Inteligência de Tickets". Somente leitura.
     *
     * GET mapos/radarDados?de=AAAA-MM-DD&ate=AAAA-MM-DD
     */
    public function radarDados()
    {
        if (! $this->permite('rFinanceiro') || ! $this->permite('vOs')) {
            return $this->output
                ->set_status_header(403)
                ->set_content_type('application/json')
                ->set_output(json_encode(['success' => false, 'message' => 'Sem permissão para acessar os indicadores financeiros.']));
        }

        $this->load->model('financeiro_model');
        $de = $this->input->get('de');
        $ate = $this->input->get('ate');
        if ($de === null) {
            $de = date('Y-m-01', strtotime('-11 months'));
        }
        if ($ate === null) {
            $ate = date('Y-m-d');
        }

        return $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'success' => true,
                'radar' => $this->financeiro_model->radarRentabilidade($de, $ate),
            ]));
    }

    /**
     * Página detalhada "Inteligência de Tickets" (grupo Financeiro do menu).
     *
     * GET mapos/inteligenciaTickets?janela=12m|3m|mes|civil&ano=AAAA&mes=AAAA-MM
     */
    public function inteligenciaTickets()
    {
        if (! $this->permite('rFinanceiro') || ! $this->permite('vOs')) {
            return show_error('Sem permissão para acessar a Inteligência de Tickets.', 403);
        }

        $this->load->model('financeiro_model');
        $janela = (string) $this->input->get('janela');
        $ano = (int) $this->input->get('ano');
        $mes = (string) $this->input->get('mes');
        $hoje = date('Y-m-d');
        [$de, $ate, $janela, $ano, $mesSelecionado] = $this->periodoRadarDetalhado($janela, $ano, $mes, $hoje);

        $this->data['radar'] = $this->financeiro_model->radarRentabilidade($de, $ate);
        $this->data['janela'] = $janela;
        $this->data['ano'] = $ano;
        $this->data['mes'] = $mesSelecionado;
        $this->data['hoje'] = $hoje;
        $this->data['view'] = 'mapos/inteligencia_tickets';

        return $this->layout();
    }

    /**
     * Dados JSON da página detalhada (atualização da página sem recarregar).
     *
     * GET mapos/inteligenciaTicketsDados?janela=12m|3m|mes|civil&ano=AAAA&mes=AAAA-MM
     */
    public function inteligenciaTicketsDados()
    {
        if (! $this->permite('rFinanceiro') || ! $this->permite('vOs')) {
            return $this->output
                ->set_status_header(403)
                ->set_content_type('application/json')
                ->set_output(json_encode(['success' => false, 'message' => 'Sem permissão para acessar os indicadores financeiros.']));
        }

        $this->load->model('financeiro_model');
        $janela = (string) $this->input->get('janela');
        $ano = (int) $this->input->get('ano');
        $mes = (string) $this->input->get('mes');
        $hoje = date('Y-m-d');
        [$de, $ate, $janela, $ano, $mesSelecionado] = $this->periodoRadarDetalhado($janela, $ano, $mes, $hoje);

        return $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'success' => true,
                'janela' => $janela,
                'ano' => $ano,
                'mes' => $mesSelecionado,
                'radar' => $this->financeiro_model->radarRentabilidade($de, $ate),
            ]));
    }
}
