<?php

declare(strict_types=1);

require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';
require_once APPPATH . 'helpers/js_helper.php';
require_once APPPATH . 'helpers/general_helper.php';
require_once APPPATH . 'helpers/status_helper.php';
require_once APPPATH . 'helpers/os_helper.php';
require_once APPPATH . 'libraries/Os_compromisso_prazo.php';

use PHPUnit\Framework\TestCase;

if (! function_exists('base_url')) {
    function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('site_url')) {
    function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('current_url')) {
    function current_url(): string { return 'https://mapos.test/index.php/os/adicionar'; }
}
/**
 * §7 — contrato de superfície da data prometida no formulário e na listagem.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário de view com a biblioteca REAL de componentes
 * (sem mock de `component()`), exercitando cadastrar e editar. Cobre P13 (campo
 * legacy ausente no formulário novo) e P14 (campo legacy ausente no de edição), além
 * da coluna renomeada da listagem.
 *
 * Por que render e não grep de arquivo: a exigência do requisito é que o operador não
 * veja DOIS campos editáveis para o mesmo compromisso. Um `grep dataFinal` no fonte
 * acharia inclusive comentários e o fallback legado, que é lido e não editável. Só o
 * HTML renderizado responde "existe um <input name=dataFinal>?".
 *
 * As views `os/adicionarOs.php` e `os/editarOs.php` não são servidas por nenhum
 * controller (o painel usa `os/formulario` para criar E editar), por isso o contrato é
 * aferido na view real — sem criar duplicata fictícia para "consertar" arquivo morto.
 */
final class OsFormularioPromessaViewTest extends TestCase
{
    /**
     * A view emite o token CSRF via `$this->security` (a superinstância do CI). Em
     * teste `$this` é o TestCase, então se fornece o mínimo do contrato usado pela
     * view — sem isso o include morre antes de chegar ao campo sob análise.
     */
    public $security;

    public $load;

    protected function setUp(): void
    {
        $this->security = new class {
            public function get_csrf_token_name(): string { return 'MAPOS_TOKEN'; }
            public function get_csrf_hash(): string { return 'csrf-de-teste'; }
        };
        // O harness já sabe incluir view do projeto (usado por outras suítes); só é
        // desligado da superinstância porque o include acontece com $this = TestCase.
        $this->load = maposTestLoader();
    }

    /** @param array<string,mixed> $extra */
    private function renderFormulario(array $extra = []): string
    {
        $iniciais = osValoresDoFormulario(null, null, [
            'cliente' => '', 'clientes_id' => '', 'tecnico' => 'Técnico', 'usuarios_id' => '3',
            'status' => 'Aberto', 'dataInicial' => '2028-03-06', 'dataPrometida' => '', 'urgente' => '0',
        ]);
        // ATENÇÃO (armadilha já registrada em missão anterior): `extract(..., EXTR_SKIP)`
        // NÃO sobrescreve variável já existente no escopo. Se esta função tivesse uma
        // local chamada `$valores`, o `valores` vindo de $extra seria ignorado em
        // silêncio e o teste leria o fixture antigo — falso negativo parecido com
        // defeito do produto. Por isso o nome local é $iniciais e o array final é único.
        $dados = array_merge([
            'os' => null,
            'valores' => $iniciais,
            'erros' => [],
            'formatados' => [],
            'pode' => ['ver_os' => true, 'cadastrar_cliente' => true],
            'equipamento' => null,
            'equipamento_valores' => ['id' => 0, 'equipamento' => '', 'marca' => '', 'modelo' => '', 'num_serie' => ''],
            'data_prometida_sugerida' => '2028-03-07',
            'hoje_operacional' => '2028-03-06',
            'promessa_vigente' => '',
            'finalizacao_tecnica' => null,
            'conflito_disponibilidade' => null,
        ], $extra);

        extract($dados, EXTR_SKIP);
        ob_start();
        try {
            include APPPATH . 'views/os/formulario.php';

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function osPersistida(): object
    {
        return (object) [
            'idOs' => 1291, 'nomeCliente' => 'Cliente', 'clientes_id' => 2, 'nome' => 'Técnico',
            'usuarios_id' => 3, 'status' => 'Aberto', 'dataInicial' => '2028-03-01',
            'dataFinal' => '2028-03-09', 'dataEntrega' => null, 'garantia' => '90',
            'refGarantia' => '', 'garantias_id' => null, 'garantia_retorno' => 0,
            'garantia_origem_os_id' => null, 'urgente' => 0, 'equipamento' => null,
            'descricaoProduto' => '', 'defeito' => '', 'observacoes' => '', 'laudoTecnico' => '',
        ];
    }

    /** P13 — cadastrar: nenhum input de data final prevista, exatamente uma promessa. */
    public function testFormularioDeCadastroNaoTemCampoLegacy(): void
    {
        $html = $this->renderFormulario();

        $this->assertStringNotContainsString('name="dataFinal"', $html,
            'o formulário de criação não pode apresentar a data final prevista como campo editável');
        $this->assertStringNotContainsString('Data final prevista', $html);
        $this->assertSame(1, substr_count($html, 'name="dataPrometida"'),
            'exatamente uma fonte editável de compromisso');
        $this->assertStringContainsString('Data prometida ao cliente', $html);
        // a sugestão automática continua pré-preenchida: operador não fica sem data
        $this->assertStringContainsString('value="2028-03-07"', $html);
        // §9: o mínimo do navegador vem do dia operacional do servidor
        $this->assertStringContainsString('data-hoje-operacional="2028-03-06"', $html);
        $this->assertStringContainsString('data-compromisso-date', $html);
        // os demais fatos permanecem separados e visíveis
        $this->assertStringContainsString('name="dataInicial"', $html);
        // O rótulo mudou de "Finalização técnica" para "Encerramento operacional" por
        // determinação expressa do proprietário (missão
        // TERMINAL_COMMITMENT_LIFECYCLE_FIX, §9): a seção antiga só olhava
        // `os_finalizacoes` e exibia "Equipamento ainda não finalizado" em OS
        // Cancelada e Sem Conserto, sugerindo que o compromisso seguia aberto à espera
        // do status Finalizado. O que esta asserção protege continua valendo — que os
        // fatos permanecem separados e visíveis — e agora é verificado com o rótulo
        // novo, mais a prova de que a mensagem enganosa não existe mais.
        $this->assertStringContainsString('Encerramento operacional', $html);
        $this->assertStringNotContainsString('Equipamento ainda não finalizado', $html,
            '§9: OS em estado terminal não pode exibir mensagem de equipamento não finalizado');
        $this->assertStringNotContainsString('Ao salvar a OS com status Finalizado', $html,
            '§9: OS em estado terminal não pode sugerir que o compromisso aguarda Finalizado');
        $this->assertStringContainsString('Data efetiva da entrega', $html);
    }

    /** P14 — editar: idem, e a promessa vigente aparece no campo canônico. */
    public function testFormularioDeEdicaoNaoTemCampoLegacyEPreservaAPromessa(): void
    {
        // Espelha exatamente o que Os::editar() publica: `valores['dataPrometida']` vem
        // do compromisso ativo (não de `dataFinal`), e `promessa_vigente` vai para o
        // dataset do módulo JS.
        $valoresDeEdicao = osValoresDoFormulario(null, $this->osPersistida());
        $valoresDeEdicao['dataPrometida'] = '2028-03-10';
        $html = $this->renderFormulario([
            'os' => $this->osPersistida(),
            'valores' => $valoresDeEdicao,
            'promessa_vigente' => '2028-03-10',
            'data_prometida_sugerida' => '2028-03-10',
        ]);

        $this->assertStringNotContainsString('name="dataFinal"', $html,
            'a edição também não pode reabrir a segunda fonte do mesmo compromisso');
        $this->assertStringNotContainsString('Data final prevista', $html);
        $this->assertSame(1, substr_count($html, 'name="dataPrometida"'));
        // a data que a OS já tem é o que o campo mostra — não a coluna legada
        // (2028-03-09), e não uma sugestão nova que deslocaria a promessa (§8)
        $this->assertStringContainsString('value="2028-03-10"', $html);
        $this->assertStringContainsString('data-promessa-vigente="2028-03-10"', $html,
            '§9: a OS em edição precisa poder ser salva com a própria promessa, ainda que vencida');
    }

    /** A data legada nunca volta como campo oculto disfarçado. */
    public function testNenhumInputOcultoReintroduzADataLegacy(): void
    {
        $comOs = osValoresDoFormulario(null, $this->osPersistida());
        // `dataPrometida` NÃO é coluna de `os`: osValoresDoFormulario() não o devolve,
        // e é o controller quem o injeta a partir do compromisso ativo. O cenário de
        // edição precisa publicar essa chave, senão a view lê array ausente.
        $comOs['dataPrometida'] = '2028-03-10';
        $vazio = osValoresDoFormulario(null, null);
        $vazio['dataPrometida'] = '';
        foreach ([['valores' => $vazio], ['os' => $this->osPersistida(), 'valores' => $comOs]] as $cenario) {
            $html = $this->renderFormulario($cenario);
            $this->assertDoesNotMatchRegularExpression('/<input[^>]+name=["\']dataFinal["\']/i', $html,
                'input hidden com o nome legado recriaria a segunda fonte');
            $this->assertDoesNotMatchRegularExpression('/<textarea[^>]+name=["\']dataFinal["\']/i', $html);
            $this->assertDoesNotMatchRegularExpression('/<select[^>]+name=["\']dataFinal["\']/i', $html);
        }
    }

    /** P02/§7 — a listagem chama a coluna de "Data Prometida" e usa a promessa canônica. */
    public function testListagemUsaRotuloEPromessaCanonicos(): void
    {
        $fonte = (string) file_get_contents(APPPATH . 'views/os/os.php');

        // Rótulo exigido pelo requisito.
        $this->assertStringContainsString("'label' => 'Data Prometida'", $fonte);
        $this->assertStringContainsString("'selector_label' => 'Data Prometida'", $fonte);
        // A fonte exibida é o compromisso canônico, não a coluna legada.
        $this->assertStringContainsString('compromisso_vigente', $fonte);
        $this->assertStringNotContainsString("'id' => 'data_final'", $fonte,
            'a coluna legada não pode continuar na listagem');
        // A data de entrega física continua lida da coluna própria (§16).
        $this->assertStringContainsString('dataEntrega', $fonte);
    }

    /**
     * §8 — a VISUALIZAÇÃO tem de mostrar a promessa canônica com o mesmo nome da
     * listagem. Descoberto no smoke autenticado do STAGING: os/visualizar/1000 exibia
     * 'Previsão de entrega' lendo `$os->dataFinal` — a mesma data, com outro nome,
     * exatamente a duplicidade de rótulos que a missão eliminou. Teste de fonte é o
     * contrato que impede a regressão: nenhuma view de OS pode reapresentar a coluna
     * legada como prazo com rótulo próprio.
     */
    public function testVisualizacaoEImpressaoUsamAPromessaCanonica(): void
    {
        $visualizar = (string) file_get_contents(APPPATH . 'views/os/visualizar.php');
        $this->assertStringContainsString('promessa_exibicao_rotulo', $visualizar,
            'a visualização deve consumir o rótulo canônico calculado pelo controller');
        $this->assertStringNotContainsString("'Previsão de entrega'", $visualizar);
        $this->assertStringNotContainsString("'Data final'", $visualizar);
        $this->assertDoesNotMatchRegularExpression('/dataBr\\(\\s*\\\$os->dataFinal\\s*\\)/', $visualizar,
            'ler a coluna legada direto na view recria a segunda fonte de prazo');
    }

    /**
     * §7 — um nome só para o mesmo compromisso em todas as superfícies.
     *
     * Defeito descoberto no smoke autenticado do STAGING: `os/visualizar/1000` exibia a
     * data como "Previsão de entrega" lendo `$os->dataFinal`, enquanto a listagem já
     * mostrava "Data Prometida". A duplicidade não era só de campo editável — era de
     * vocabulário, e fazia a mesma data parecer duas coisas diferentes para o operador.
     * O teste de fonte é o contrato que impede a volta.
     */
    public function testNenhumaSuperficieVivaReapresentaOApeidoLegado(): void
    {
        $superficies = [
            'visualização da OS' => 'views/os/visualizar.php',
            'listagem de OS' => 'views/os/os.php',
            'painel (aba de OS)' => 'views/mapos/partes/painel-os.php',
            'painel (seção de OS)' => 'views/mapos/painel.php',
            'ficha do cliente' => 'views/clientes/visualizar.php',
            'portal: lista de OS' => 'views/conecte/os.php',
            'portal: painel' => 'views/conecte/painel.php',
            'painel do sistema' => 'views/mapos/painel.php',
            'painel: bloco de OS' => 'views/mapos/partes/painel-os.php',
            'portal: detalhe da OS' => 'views/conecte/visualizar_os.php',
            'portal: impressão' => 'views/conecte/imprimirOs.php',
            'impressão do painel' => 'views/os/imprimirOs.php',
            'e-mail de OS' => 'views/os/emails/os.php',
        ];

        foreach ($superficies as $rotulo => $caminho) {
            $fonte = (string) file_get_contents(APPPATH . $caminho);
            // só o TEXTO do rótulo; `dataFinal` como variável/coluna continua legítimo
            $this->assertStringNotContainsString('Data Final', $fonte, "{$rotulo} ainda nomeia o prazo como legado");
            $this->assertStringNotContainsString('DATA FINAL', $fonte, "{$rotulo} (maiúsculo) ainda nomeia o prazo como legado");
            $this->assertStringNotContainsString('Previsão de entrega', $fonte, $rotulo);
        }
    }

    /**
     * Limite explícito do §7: a coluna física continua, e o relatório por período não é
     * promessa. Sem este teste, alguém "unifica" o nome do filtro de datas do relatório e
     * quebra um parâmetro que não tem nada a ver com compromisso.
     */
    public function testPeriodoDeRelatorioNaoEFoiRenomeado(): void
    {
        $topo = (string) file_get_contents(APPPATH . 'views/relatorios/imprimir/imprimirTopo.php');
        $this->assertStringContainsString('DATA FINAL', $topo,
            'aqui DATA FINAL é o fim do PERÍODO filtrado no relatório, não a promessa do cliente');
    }

    /** §16 — nenhuma dessas mudanças toca o cálculo de garantia. */
    public function testGarantiaContinuaNaRegraOriginalDoFork(): void
    {
        foreach (['views/conecte/imprimirOs.php', 'views/conecte/visualizar_os.php',
                  'views/conecte/painel.php', 'views/conecte/os.php', 'views/os/imprimirOs.php'] as $caminho) {
            $fonte = (string) file_get_contents(APPPATH . $caminho);
            if (! str_contains($fonte, 'osVencimentoGarantia')) {
                continue;
            }
            $this->assertMatchesRegularExpression(
                '/osVencimentoGarantia\(\s*\$?\w*->dataFinal\s*,\s*\$?\w*->garantia\s*,\s*\$?\w*->status\s*,\s*\$?\w*->dataEntrega/',
                $fonte,
                basename($caminho) . ': assinatura de osVencimentoGarantia mudou — §16 proíbe');
        }
    }

    /** "Sem data" é o rótulo de OS realmente sem promessa (regra D), não vazio. */
    public function testRotuloDeAusenciaDePromessa(): void
    {
        $this->assertSame('Sem data', osRotuloPromessa(null, (object) ['dataFinal' => null]));
        $this->assertSame('Sem data', osRotuloPromessa(null, (object) ['dataFinal' => '']));
        $this->assertSame('Sem data', osRotuloPromessa(['data_comprometida' => ''], (object) []));
        // lixo não vira data: uma string que não é data não produz rótulo inventado
        $this->assertSame('Sem data', osRotuloPromessa(null, (object) ['dataFinal' => '0000-00-00']));
        $this->assertSame('Sem data', osRotuloPromessa(null, (object) ['dataFinal' => 'amanha']));
    }

    /** P04 — a promessa canônica tem precedência sobre a coluna legada na exibição. */
    public function testPromessaVigenteTemPrecedenciaSobreLegado(): void
    {
        // OS com compromisso: exibe a promessa, mesmo com coluna legada diferente.
        $this->assertSame('15/03/2028', osRotuloPromessa(
            ['data_comprometida' => '2028-03-15'],
            (object) ['dataFinal' => '2028-03-09']
        ));
        // OS sem compromisso nenhum: cai na referência legado (história preservada).
        $this->assertSame('09/03/2028', osRotuloPromessa(null, (object) ['dataFinal' => '2028-03-09']));
        // Abreviado usado na listagem.
        $this->assertSame('15/03/28', osRotuloPromessa(['data_comprometida' => '2028-03-15'], (object) [], true));
    }

    /** §7 — o arbitrador de exibicao escolhe a última promessa da corrente. */
    public function testArbitradorDeExibicaoPegaUltimaPromessaHistorica(): void
    {
        // vigente tem precedência
        $esta = osPromessaParaExibicao(['data_comprometida' => '2028-03-15'], [
            ['data_comprometida' => '2028-03-01'], ['data_comprometida' => '2028-03-05'],
        ]);
        $this->assertSame('2028-03-15', (string) $esta['data_comprometida']);

        // sem vigente: a última com data (id maior = elo mais recente da corrente)
        $encerrada = osPromessaParaExibicao(null, [
            ['data_comprometida' => '2028-02-01'],
            ['data_comprometida' => '2028-02-08'],
            ['data_comprometida' => '2028-02-20'],
        ]);
        $this->assertSame('2028-02-20', (string) $encerrada['data_comprometida']);

        // linhas sem data não viram promessa
        $this->assertNull(osPromessaParaExibicao(null, [['data_comprometida' => ''], ['data_comprometida' => null]]));
        $this->assertNull(osPromessaParaExibicao(null, []));
    }
}
