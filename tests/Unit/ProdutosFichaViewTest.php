<?php

declare(strict_types=1);

require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';
require_once APPPATH . 'helpers/js_helper.php';
require_once APPPATH . 'helpers/general_helper.php';
require_once APPPATH . 'helpers/status_helper.php';
require_once APPPATH . 'helpers/listagem_helper.php';
require_once APPPATH . 'helpers/produtos_helper.php';
require_once APPPATH . 'helpers/garantia_helper.php';

use PHPUnit\Framework\TestCase;

if (! function_exists('base_url')) {
    function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('site_url')) {
    function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
}

/**
 * HOM-17 — contrato da ficha do produto.
 *
 * CLASSE DE EVIDÊNCIA: render real da view com a biblioteca de componentes do
 * projeto. HTTP 200 e HTML presente não provam tela funcional — foi exatamente
 * assim que o defeito sobreviveu: a view LEGADA emitia `<div class="collapse in">`
 * e o Tailwind do shell v5 resolve `collapse` como `visibility: collapse`, ou
 * seja, o bloco de dados existia no HTML e estava invisível na tela.
 *
 * Este teste trava o contrato da correção: a ficha servida é a v5 (`$produto` +
 * `$pode`), não existe MAIS nenhum container com a classe `collapse`, e os dados
 * que o requisito manda preservar (identificação, código de barras, preço, estoque,
 * garantia, etiqueta 40x25) aparecem no HTML renderizado.
 */
final class ProdutosFichaViewTest extends TestCase
{
    public $security;

    public $load;

    protected function setUp(): void
    {
        $this->security = new class {
            public function get_csrf_token_name(): string { return 'MAPOS_TOKEN'; }
            public function get_csrf_hash(): string { return 'csrf-de-teste'; }
        };
        $this->load = maposTestLoader();
    }

    private function produto(array $extra = []): object
    {
        return (object) array_merge([
            'idProdutos' => 168,
            'codDeBarra' => '7890000000168',
            'descricao' => 'Conector HDMI DELL G15 5530',
            'unidade' => 'UN',
            'precoCompra' => '40.00',
            'precoVenda' => '90.00',
            'estoque' => 7,
            'estoqueMinimo' => 2,
            'entrada' => 1,
            'saida' => 1,
            'garantia_dias' => 90,
            'garantia_dias_custom' => 1,
            'supplier_warranty_days' => 365,
            'supplier_warranty_start_date' => date('Y-m-d'),
            'supplier_warranty_pass_through' => 1,
        ], $extra);
    }

    /** @param array<string,mixed> $extra */
    private function render(array $extra = []): string
    {
        $dados = array_merge([
            'produto' => $this->produto(),
            'pode' => ['editar' => true, 'excluir' => true],
        ], $extra);

        extract($dados, EXTR_SKIP);
        ob_start();
        try {
            include APPPATH . 'views/produtos/visualizar.php';

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function testFichaRenderizaDadosSemContainerInvisivel(): void
    {
        $html = $this->render();

        // A causa raiz: nenhuma classe `collapse` (Bootstrap 2) no shell v5.
        self::assertStringNotContainsString('class="collapse', $html, 'container colapsado voltaria invisível');
        self::assertStringNotContainsString('accordion', $html);

        foreach ([
            'Conector HDMI DELL G15 5530',
            '7890000000168',
            'R$ 90,00',
            'R$ 40,00',
            // base comercial e efetivo em novas OS são fatos diferentes quando o
            // repasse do fornecedor está ativo: a ficha mostra os dois.
            '90 dias (personalizado)',
            '365 dias (repasse ao cliente)',
            '7 UN',
        ] as $valor) {
            self::assertStringContainsString($valor, $html, 'falta ' . $valor . ' na ficha');
        }
    }

    public function testFichaTemEtiquetaEEstoqueAcoesReais(): void
    {
        $html = $this->render();
        self::assertStringContainsString('produtos/imprimirEtiqueta/168', $html, 'etiqueta 40x25 ausente');
        self::assertStringContainsString('produtos/atualizar_estoque', $html, 'entrada de estoque ausente');
        self::assertStringContainsString('name="quantidade"', $html, 'a ficha deve enviar QUANTIDADE (contrato do controller)');
        self::assertStringNotContainsString('name="estoqueAtual"', $html, 'valor absoluto do navegador não é mais fonte de verdade');
        self::assertStringContainsString('produtos/excluir', $html);
    }

    public function testFichaSemEstoqueMinimoMostraTracoSemFatal(): void
    {
        $html = $this->render(['produto' => $this->produto([
            'estoque' => 0, 'estoqueMinimo' => null, 'supplier_warranty_days' => null,
            'supplier_warranty_pass_through' => 0, 'garantia_dias_custom' => 0,
        ])]);
        self::assertStringContainsString('0 UN', $html);
        self::assertStringContainsString('Não informada', $html);
        self::assertStringNotContainsString('Undefined', $html);
    }

    public function testControllerServiuAFichaModerna(): void
    {
        // O controller não pode voltar à view legada: a lição HOM-17 é exatamente
        // "controller ligado a view de outro shell". Ligar por string do fonte é
        // suficiente aqui porque a view legada foi removida do runtime (o include
        // morreria em página vazia de novo, silenciosamente).
        $fonte = (string) file_get_contents(APPPATH . 'controllers/Produtos.php');
        self::assertStringContainsString("\$this->data['view'] = 'produtos/visualizar';", $fonte);
        self::assertStringNotContainsString("'produtos/visualizarProduto'", $fonte);
    }
}
