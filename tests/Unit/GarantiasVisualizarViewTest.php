<?php

declare(strict_types=1);

require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';
require_once APPPATH . 'helpers/js_helper.php';
require_once APPPATH . 'helpers/general_helper.php';
require_once APPPATH . 'helpers/status_helper.php';
require_once APPPATH . 'helpers/garantia_helper.php';
require_once APPPATH . 'controllers/Garantias.php';

use PHPUnit\Framework\TestCase;

if (! function_exists('base_url')) {
    function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('site_url')) {
    function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('html_escape')) {
    function html_escape($var, $double_encode = true): string { return htmlspecialchars((string) $var, ENT_QUOTES, 'UTF-8', $double_encode); }
}

/**
 * HOM-19 — contrato de render + controller da ficha de termos de garantia.
 *
 * A view moderna `garantias/visualizar.php` já existia mas a rota servia
 * `visualizarGarantia.php` (Bootstrap antigo) e fatalizava quando `getById()` devolvia
 * null. O controller agora deve ligar a ficha atual, conservar Editar/Imprimir e tratar
 * inexistente com redirect/flashdata antes de a view tocar nos dados.
 */
final class GarantiasVisualizarViewTest extends TestCase
{
    public $load;

    public $permission;

    public $session;

    public $uri;

    public $garantias_model;

    public $data = [];

    protected function setUp(): void
    {
        $this->load = maposTestLoader();
        $this->permission = new class {
            public function checkPermission($p, $c): bool { return true; }
        };
        $this->session = new class {
            public array $flash = [];
            public function userdata($k) { return $k === 'permissao' ? [] : null; }
            public function set_flashdata($k, $v): void { $this->flash[$k] = $v; }
        };
        $this->uri = new class {
            public function segment($n) { return $n === 3 ? 42 : null; }
        };
    }

    private function renderTermo(?object $result = null, array $pode = ['editar' => true, 'excluir' => true]): string
    {
        $result ??= (object) [
            'idGarantias' => 42,
            'refGarantia' => 'Termo sintético de bancada',
            'dataGarantia' => '2026-12-22',
            'nome' => 'Operador sintético',
            'telefone' => '0000000000',
            'email' => 'garantia@example.invalid',
            'textoGarantia' => '<p>Garantia sintética: cobre defeito de fabricação.</p>',
        ];
        ob_start();
        include APPPATH . 'views/garantias/visualizar.php';

        return (string) ob_get_clean();
    }

    public function testFichaV5RenderizaDadosAcoesEConteudoRealDoTermo(): void
    {
        $html = $this->renderTermo();
        self::assertStringContainsString('Termo sintético de bancada', $html);
        self::assertStringContainsString('22/12/2026', $html);
        self::assertStringContainsString('Operador sintético', $html);
        self::assertStringContainsString('garantia@example.invalid', $html);
        self::assertStringContainsString('Garantia sintética: cobre defeito de fabricação.', $html);
        self::assertStringContainsString('garantias/imprimir/42', $html, 'impressão permanece disponível');
        self::assertStringNotContainsString('class="collapse', $html, 'a view v5 não usa o accordion Bootstrap legado');
    }

    public function testViewEscapaMetadadosEConteudoContinuaSanitizado(): void
    {
        $html = $this->renderTermo((object) [
            'idGarantias' => 42, 'refGarantia' => '<script>alert(1)</script>', 'dataGarantia' => '2026-12-22',
            'nome' => 'Pessoa <b>Operador</b>', 'telefone' => '', 'email' => '', 'textoGarantia' => '<script>alert("x")</script><p>Termo seguro.</p>',
        ]);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringNotContainsString('<script>alert("x")</script>', $html);
        self::assertStringContainsString('Termo seguro.', $html);
    }

    public function testControllerApontaParaFichaModernaEProtegeIdInexistente(): void
    {
        $fonte = (string) file_get_contents(APPPATH . 'controllers/Garantias.php');
        $metodo = substr($fonte, strpos($fonte, 'public function visualizar()'), 1800);

        self::assertStringContainsString('$this->garantias_model->getById($idGarantia)', $metodo);
        self::assertStringContainsString('if (! $garantia)', $metodo, 'o 404 lógico precisa ser resolvido antes da view');
        self::assertStringContainsString("set_flashdata('error', 'Termo de garantia não encontrado.')", $metodo);
        self::assertStringContainsString("redirect(site_url('garantias/gerenciar'))", $metodo);
        self::assertStringNotContainsString('$this->data[\'result\']->idGarantias', $metodo, 'não deve dereferenciar null');
    }

    public function testControllerUsaGetByIdEFichaV5ComTopbarEditar(): void
    {
        $fonte = (string) file_get_contents(APPPATH . 'controllers/Garantias.php');
        $metodo = substr($fonte, strpos($fonte, 'public function visualizar()'), 1800);

        self::assertStringContainsString('$this->data[\'view\'] = \'garantias/visualizar\'', $metodo);
        self::assertStringContainsString('$this->data[\'result\'] = $garantia', $metodo);
        self::assertStringContainsString('$this->data[\'topbar_acao\']', $metodo);
        self::assertStringContainsString('site_url(\'garantias/editar/\' . $idGarantia)', $metodo);
        self::assertStringContainsString('\'editar\' => $this->permite(\'eGarantia\')', $metodo);
    }
}
