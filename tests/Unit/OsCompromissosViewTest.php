<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_compromisso_qualidade.php';
require_once APPPATH . 'helpers/painel_helper.php';
require_once APPPATH . 'helpers/status_helper.php';

use PHPUnit\Framework\TestCase;

if (! function_exists('base_url')) {
    function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('site_url')) {
    function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
}

/**
 * Contratos de render da parte de compromissos da OS. O template é fonte de UI:
 * valida que a promessa não some, que urgência/atraso coexistem, e que só existe
 * um formulário de renegociação com acordo explícito (F03) mais a ação separada
 * de tentativa de contato (T34). Não confunde dataEntrega com data técnica.
 */
final class OsCompromissosViewTest extends TestCase

{
    /**
     * A parte de compromissos inclui o diálogo de negociação via `$this->load->view()`
     * (contrato do CI_Loader). Em teste `$this` é o TestCase, então se fornece o loader
     * do harness — o mesmo usado por OsFormularioPromessaViewTest — para o include não
     * morrer antes de chegar ao que está sob análise.
     */
    public $load;

    protected function setUp(): void
    {
        $this->load = maposTestLoader();
    }

    private function render(array $compromissos, bool $editar = true): string
    {
        $os = (object) ['idOs' => 77];
        $pode = ['editar' => $editar];
        $data = ['idOs' => 77];
        ob_start();
        include APPPATH . 'views/os/partes/compromissos.php';

        return (string) ob_get_clean();
    }

    public function testSchemaAusenteDegradaSemFatal(): void
    {
        $html = $this->render(['disponivel' => false, 'linhas' => [], 'transicoes' => [], 'vigente' => null]);
        self::assertStringContainsString('Compromissos ainda não disponíveis', $html);
        self::assertStringNotContainsString('data-os-acao="renegociar"', $html);
    }

    public function testVigenteMostraPrazoUrgenciaEAtrasoSimultaneamente(): void
    {
        $html = $this->render([
            'disponivel' => true,
            'hoje' => '2027-12-27',
            'vigente' => [
                'id' => 1, 'data_comprometida' => '2027-12-01', 'etapa' => 'conserto',
                'estado' => 'ativo', 'urgencia' => 'urgente', 'sobre_reserva' => 1,
                'criado_em' => '2027-11-20 10:00:00', 'motivo' => 'Aguardando peças',
            ],
            'linhas' => [], 'transicoes' => [],
        ]);
        self::assertStringContainsString('Prometido para', $html);
        self::assertStringContainsString('vencido', $html);
        self::assertStringContainsString('urgente', $html);
        self::assertStringContainsString('acima da capacidade', $html);
        self::assertStringContainsString('Aguardando peças', $html);
    }

    /** Recorta o `<form>` cujo `data-os-acao` é a ação pedida. */
    private function form(string $html, string $acao): string
    {
        $ini = strpos($html, 'data-os-acao="' . $acao . '"');
        self::assertIsInt($ini, 'formulário ' . $acao . ' ausente da tela');
        $inicio = strrpos(substr($html, 0, $ini), '<form');
        $fim = strpos($html, '</form>', $ini);

        return substr($html, $inicio, $fim - $inicio);
    }

    /**
     * HOM-16-R1: o aceite deixou de ser condição para mover o prazo. O contrato da
     * tela passa a ser: data/motivo/etapa presentes, situação real obrigatória
     * (inclusive "sem contato") e acordo como declaração OPCIONAL nunca pré-marcada.
     */
    public function testRenegociacaoTemSituacaoRealDataMotivoEtapaEAcordoOpcional(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2027-12-27',
            'vigente' => ['data_comprometida'=>'2028-01-03','etapa'=>'diagnostico','estado'=>'ativo','urgencia'=>'normal','sobre_reserva'=>0,'criado_em'=>'2027-12-01 10:00:00'],
            'linhas'=>[], 'transicoes'=>[],
        ]);
        $form = $this->form($html, 'renegociar');
        self::assertStringContainsString('data-os-acao="renegociar"', $html);
        self::assertStringContainsString('name="data" required', $form);
        self::assertStringContainsString('name="motivo"', $form);
        self::assertStringContainsString('name="etapa"', $form);
        // situação: obrigatória e com as cinco opções, inclusive a que faltava
        self::assertStringContainsString('name="situacao"', $form);
        foreach (['cliente_concordou', 'aguardando_confirmacao', 'cliente_nao_localizado', 'cliente_nao_concordou', 'sem_contato'] as $chave) {
            self::assertStringContainsString('name="situacao" value="' . $chave . '"', $form, 'situação ' . $chave . ' ausente');
        }
        // acordo NÃO pode ser required: exigir aceite é exatamente a regra rejeitada
        self::assertStringContainsString('name="acordo_cliente" value="1"', $form);
        self::assertStringNotContainsString('name="acordo_cliente" value="1" required', $form, 'acordo voltou a ser condição de salvamento');
        self::assertStringNotContainsString('name="acordo_cliente" value="1" checked', $form, 'acordo nunca pré-marcado');
    }

    public function testConfirmacaoPosteriorRegistraRespostaSemMudarPrazo(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2027-12-27',
            'vigente' => ['data_comprometida'=>'2028-01-03','etapa'=>'diagnostico','estado'=>'ativo','urgencia'=>'normal','sobre_reserva'=>0,'criado_em'=>'2027-12-01 10:00:00'],
            'linhas'=>[], 'transicoes'=>[],
        ]);
        $form = $this->form($html, 'confirmacao');
        // §6 (R1): confirmar depois não exige nova alteração de data — não há campo
        // `data` neste formulário, e a resposta entra com situação + descrição.
        self::assertStringNotContainsString('name="data"', $form);
        self::assertStringContainsString('os/confirmarNegociacao', $form);
        self::assertStringContainsString('name="situacao"', $form);
        self::assertStringContainsString('name="observacoes"', $form);
        self::assertStringContainsString('name="acordo_cliente" value="1"', $form);
    }

    public function testTentativaContatoNaoPedeAcordoEExplicaQuePrazoPermanece(): void
    {
        $html = $this->render([
            'disponivel'=>true, 'hoje'=>'2027-12-27',
            'vigente'=>['data_comprometida'=>'2028-01-03','etapa'=>'diagnostico','estado'=>'ativo','urgencia'=>'normal','sobre_reserva'=>0,'criado_em'=>'2027-12-01 10:00:00'],
            'linhas'=>[], 'transicoes'=>[],
        ]);
        self::assertStringContainsString('data-os-acao="tentativa"', $html);
        self::assertStringContainsString('Tentativa de contato (não muda o prazo)', $html);
        self::assertStringContainsString('preserva a promessa original', $html);
        // acordo existe APENAS onde ele é declaração: renegociar e confirmar resposta.
        self::assertSame(2, substr_count($html, 'name="acordo_cliente"'), 'acordo só nos formulários que declaram aceite');
        self::assertStringNotContainsString('name="acordo_cliente"', $this->form($html, 'tentativa'));
        self::assertStringNotContainsString('name="acordo_cliente"', $this->form($html, 'correcao'));
        self::assertStringNotContainsString('name="acordo_cliente"', $this->form($html, 'ocorrecao'));
    }

    public function testHistoricoNaoInventaDataTecnicaNaRetirada(): void
    {
        $html = $this->render([
            'disponivel'=>true, 'hoje'=>'2027-12-27', 'vigente'=>null,
            'linhas'=>[
                ['estado'=>'cumprido','data_comprometida'=>'2028-01-03','data_efetiva'=>null,'verificado'=>0,'urgencia'=>'normal','acordo_cliente'=>null,'motivo'=>'retirada física'],
            ],
            'transicoes'=>[],
        ]);
        self::assertStringContainsString('encerrado sem data técnica registrada', $html);
        self::assertStringContainsString('fora dos indicadores de qualidade', $html);
        self::assertStringNotContainsString('cumprido em 27/12/2027', $html);
    }

    public function testCancelamentoEImutabilidadeFicamVisiveis(): void
    {
        $html = $this->render([
            'disponivel'=>true, 'hoje'=>'2027-12-27', 'vigente'=>null,
            'linhas'=>[
                ['estado'=>'cancelado','data_comprometida'=>'2028-01-03','data_efetiva'=>null,'verificado'=>1,'urgencia'=>'normal','acordo_cliente'=>null,'motivo'=>'Cliente desistiu'],
            ],
            'transicoes'=>[
                ['criado_em'=>'2027-12-25 09:30:00','autor'=>'Técnico','evento'=>'cancelado','motivo'=>'Cliente desistiu'],
            ],
        ], false);
        self::assertStringContainsString('cancelado', $html);
        self::assertStringContainsString('Cliente desistiu', $html);
        self::assertStringContainsString('Trilha de alterações', $html);
        self::assertStringNotContainsString('data-os-acao="renegociar"', $html);
    }

    public function testCompromissoCumpridoMedeNaPromessaSemUsarEntrega(): void
    {
        $html = $this->render([
            'disponivel'=>true, 'hoje'=>'2027-12-27', 'vigente'=>null,
            'linhas'=>[
                ['estado'=>'cumprido','data_comprometida'=>'2028-01-03','data_efetiva'=>'2027-12-27','verificado'=>1,'urgencia'=>'normal','acordo_cliente'=>null,'motivo'=>'reparo concluído'],
            ], 'transicoes'=>[],
        ], false);
        self::assertStringContainsString('cumprido em', $html);
        self::assertStringContainsString('27/12/2027', $html);
        self::assertStringContainsString('antecipado', $html);
        // a data técnica vem de data_efetiva, nunca de dataEntrega
        self::assertStringNotContainsString('03/01/2028</span>', $html);
    }

    /**
     * HOM-20 — o defeito homologado: a linha do tempo mostrava apenas "Promessa
     * substituída por novo prazo" + "Data prometida ao cliente", duas entradas genéricas
     * e desconexas, embora canal, situação e justificativa já estivessem persistidos.
     * A cerca afirma que o MOVIMENTO aparece inteiro: data anterior, nova data, motivo,
     * justificativa, canal e situação comercial.
     */
    public function testLinhaDoTempoMostraOMovimentoCompletoDaNegociacao(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2026-12-22', 'vigente' => null,
            'linhas' => [], 'transicoes' => [],
            'negociacoes' => [],
            'linha_do_tempo' => [[
                'quando' => '2026-12-22 17:26:24', 'tipo' => 'renegociado',
                'rotulo' => 'Nova promessa: 29/12/2026 (em vez de 25/12/2026)',
                'detalhe' => 'diagnóstico · urgente · motivo: Outro',
                'origem' => 'novo_sistema', 'escopo' => 'comunicavel', 'autor' => 'Victor',
                'compromisso_id' => 285,
                'negociacao' => [
                    'id' => 285, 'os_id' => 1302, 'etapa' => 'diagnostico', 'estado' => 'renegociado',
                    'urgencia' => 'urgente', 'vigente' => false, 'renegociacao' => true,
                    'promessa_anterior' => '2026-12-25', 'promessa_atual' => '2026-12-29',
                    'tipo_alteracao' => 'renegociacao', 'motivo' => 'Outro',
                    'justificativa' => 'nao abriremos no feriado', 'canal' => 'whatsapp',
                    'situacao_original' => 'cliente_concordou', 'situacao_atual' => 'cliente_concordou',
                    'acordo_cliente' => 0, 'criado_em' => '2026-12-22 17:26:24', 'autor' => 'Victor',
                    'substituida_por' => 286, 'legado' => false, 'atualizacoes' => [],
                    'possui_pendencia' => false,
                ],
            ]],
        ]);

        self::assertStringContainsString('Nova promessa: 29/12/2026', $html);
        self::assertStringContainsString('em vez de 25/12/2026', $html);
        self::assertStringContainsString('nao abriremos no feriado', $html, 'justificativa integral deve aparecer na linha do tempo');
        self::assertStringContainsString('canal: WhatsApp', $html, 'canal deve aparecer');
        self::assertStringContainsString('motivo: Outro', $html, 'motivo deve aparecer');
        self::assertStringContainsString('acordo registrado', $html, 'situação comercial deve aparecer');
        self::assertStringContainsString('superada por nova proposta', $html, 'proposta substituída se distingue da vigente');
        self::assertStringContainsString('data-os-negociacao="285"', $html, 'o movimento carrega a identidade persistente');
        self::assertStringContainsString('data-os-ver-negociacao', $html, 'HOM-21: existe acesso explícito aos detalhes');
        self::assertStringContainsString('data-os-atualizar-negociacao', $html, 'HOM-22: existe ação de atualização');
    }

    /** §HOM-20: ausência de registro é dita como ausência, nunca como acordo. */
    public function testNegociacaoLegadaSemTrilhaNaoApareceComoAcordo(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2026-12-22', 'vigente' => null,
            'linhas' => [], 'transicoes' => [],
            'linha_do_tempo' => [[
                'quando' => '2026-12-22 03:41:20', 'tipo' => 'promessa',
                'rotulo' => 'Data prometida ao cliente: 25/12/2026', 'detalhe' => 'diagnóstico',
                'origem' => 'novo_sistema', 'escopo' => 'comunicavel', 'autor' => null, 'compromisso_id' => 284,
                'negociacao' => [
                    'id' => 284, 'os_id' => 1302, 'etapa' => 'diagnostico', 'estado' => 'renegociado',
                    'urgencia' => 'urgente', 'vigente' => false, 'renegociacao' => false,
                    'promessa_anterior' => null, 'promessa_atual' => '2026-12-25', 'tipo_alteracao' => null,
                    'motivo' => null, 'justificativa' => null, 'canal' => null,
                    'situacao_original' => null, 'situacao_atual' => null, 'acordo_cliente' => null,
                    'criado_em' => '2026-12-22 03:41:20', 'autor' => null, 'substituida_por' => null,
                    'legado' => false, 'atualizacoes' => [], 'possui_pendencia' => false,
                ],
            ]],
        ]);

        self::assertStringContainsString('sem informação de contato registrada', $html);
        self::assertStringContainsString('Data prometida ao cliente: 25/12/2026', $html, 'o que existe continua legível');
        self::assertStringNotContainsString('acordo registrado', $html);
        self::assertStringNotContainsString('prazo acordado com o cliente', $html);
        // Sem autor histórico não se inventa responsabilidade.
        self::assertStringNotContainsString('por </span>', $html);
    }

    /** §HOM-20: um registro importado/legado diz que é legado, sem fabular o contato. */
    public function testRegistroLegadoDeclaraQueEraLegado(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2026-12-22', 'vigente' => null,
            'linhas' => [], 'transicoes' => [],
            'linha_do_tempo' => [[
                'quando' => '2026-12-20 09:00:00', 'tipo' => 'promessa_importada',
                'rotulo' => 'Promessa registrada na regularização do histórico', 'detalhe' => 'diagnóstico',
                'origem' => 'importado', 'escopo' => 'interno', 'autor' => null, 'compromisso_id' => 900,
                'negociacao' => ['id' => 900, 'os_id' => 1302, 'legado' => true, 'atualizacoes' => [],
                    'promessa_atual' => '2026-12-30', 'promessa_anterior' => null, 'situacao_atual' => null,
                    'canal' => null, 'justificativa' => null, 'motivo' => null, 'urgencia' => 'normal',
                    'vigente' => true, 'renegociacao' => false],
            ]],
        ]);

        self::assertStringContainsString('dado histórico não registrado na época', $html);
        self::assertStringContainsString('registro importado', $html);
        self::assertStringNotContainsString('acordo registrado', $html);
    }

    /** §7: a pendência comercial aparece junto da promessa vigente, sem cor isolada. */
    public function testPromessaVigenteMostraSituacaoComercialEContagemDePendencias(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2026-12-22',
            'vigente' => ['id' => 286, 'data_comprometida' => '2026-12-30', 'etapa' => 'diagnostico',
                'estado' => 'ativo', 'urgencia' => 'normal', 'sobre_reserva' => 0,
                'criado_em' => '2026-12-22 18:52:15', 'motivo' => 'Reorganização da agenda'],
            'linhas' => [], 'transicoes' => [],
            'negociacoes' => [
                286 => ['id' => 286, 'os_id' => 1302, 'vigente' => true, 'situacao_atual' => 'aguardando_confirmacao',
                    'canal' => 'whatsapp', 'possui_pendencia' => true, 'atualizacoes' => []],
            ],
        ]);

        self::assertStringContainsString('aguardando o cliente', $html);
        self::assertStringContainsString('via WhatsApp', $html);
        self::assertStringContainsString('1 proposta(s) aguardando resposta', $html);
        self::assertStringNotContainsString('prazo acordado com o cliente', $html);
    }

    /** Sem permissão de edição a tela continua informativa, sem ações de escrita. */
    public function testSomenteLeituraNaoOfereceAtualizacaoDeNegociacao(): void
    {
        $html = $this->render([
            'disponivel' => true, 'hoje' => '2026-12-22', 'vigente' => null,
            'linhas' => [], 'transicoes' => [],
            'negociacoes' => [285 => ['id' => 285, 'os_id' => 1302, 'possui_pendencia' => true, 'atualizacoes' => []]],
            'linha_do_tempo' => [[
                'quando' => '2026-12-22 17:26:24', 'tipo' => 'renegociado', 'rotulo' => 'Nova promessa: 29/12/2026',
                'detalhe' => '', 'origem' => 'novo_sistema', 'escopo' => 'comunicavel', 'autor' => 'Victor',
                'compromisso_id' => 285,
                'negociacao' => ['id' => 285, 'os_id' => 1302, 'situacao_atual' => 'cliente_concordou',
                    'promessa_atual' => '2026-12-29', 'promessa_anterior' => '2026-12-25', 'justificativa' => 'x',
                    'canal' => 'whatsapp', 'atualizacoes' => [], 'legado' => false, 'vigente' => false],
            ]],
        ], false);

        self::assertStringContainsString('Nova promessa: 29/12/2026', $html, 'ler não depende de poder escrever');
        self::assertStringNotContainsString('data-os-ver-negociacao', $html);
        self::assertStringNotContainsString('data-os-atualizar-negociacao', $html);
    }
}
