<?php

use PHPUnit\Framework\TestCase;

/**
 * Unidade 4 — UX-01 (Ações simplificadas), UX-02/03 (Redimensionamento + Fix OS 1296),
 * UX-04 (Coluna Entrega + seletor + preferências) e OPS-07 (Filtros independentes e relatórios).
 */
final class OsListaSimplificadaFiltrosTest extends TestCase
{
    public function testColunaAcoesTemApenasVisualizarEEditarEColunaEntregaFicaEntreStatusEAcoes(): void
    {
        $raiz = dirname(__DIR__, 2);
        $view = file_get_contents($raiz . '/application/views/os/os.php');

        $posStatus = strpos($view, "['id' => 'status'");
        $posEntrega = strpos($view, "['id' => 'entrega'");
        $posAcoes = strpos($view, "['id' => 'acoes'");

        $this->assertIsInt($posStatus);
        $this->assertIsInt($posEntrega);
        $this->assertIsInt($posAcoes);
        $this->assertTrue($posStatus < $posEntrega && $posEntrega < $posAcoes, 'Coluna Entrega deve ficar imediatamente após Status e antes de Ações (UX-04).');

        // UX-01: somente Visualizar e Editar na tabela geral
        $this->assertStringContainsString("icon' => 'eye'", $view);
        $this->assertStringContainsString("icon' => 'pencil'", $view);
        $this->assertStringNotContainsString("icon' => 'printer'", $view);
        $this->assertStringNotContainsString("icon' => 'receipt'", $view);
        $this->assertStringNotContainsString("icon' => 'barcode'", $view);
        $this->assertStringNotContainsString("icon' => 'trash-2'", $view);

        // UX-04: coluna participa do seletor de colunas e é ativada por padrão preservando preferências
        $this->assertStringContainsString("'default_visible' => true", $view);
        $this->assertStringContainsString("data-os-colunas-novas=", $view);
        $this->assertStringContainsString('data-os-storage-key="mapos:v5:os:listagem:colunas:v2"', $view);
    }

    public function testUrgenciaOs1296EhContidaNaCelulaSemSobreporGarantiaNoCssFonteECompilado(): void
    {
        $raiz = dirname(__DIR__, 2);
        $appCss = file_get_contents($raiz . '/assets/src/app.css');
        $listCss = file_get_contents($raiz . '/assets/src/os-listagem.css');
        $distCss = file_get_contents($raiz . '/assets/dist/app.css');
        $osHelper = file_get_contents($raiz . '/application/helpers/os_helper.php');
        $garantiaHelper = file_get_contents($raiz . '/application/helpers/garantia_helper.php');

        $this->assertStringContainsString('os-data-prometida-wrap', $appCss);
        $this->assertStringContainsString('max-width: 100%', $appCss);
        $this->assertStringContainsString('flex-wrap: wrap', $appCss);
        $this->assertStringContainsString('overflow: hidden !important', $listCss);
        $this->assertStringContainsString('.os-col-data-prometida', $listCss);
        $this->assertStringContainsString('.os-col-garantia', $listCss);
        $this->assertStringContainsString('.os-col-entrega', $listCss);
        $this->assertStringContainsString('os-data-prometida-wrap', $distCss);
        $this->assertStringContainsString('os-data-prometida-wrap', $osHelper);
        $this->assertStringContainsString('.os-entrega-indicador--entregue', $distCss);
    }

    public function testFiltrosIndependentesDeEntregaEFaturamentoPresentesNaListagemENosRelatorios(): void
    {
        $raiz = dirname(__DIR__, 2);
        $viewOs = file_get_contents($raiz . '/application/views/os/os.php');
        $relHelper = file_get_contents($raiz . '/application/helpers/relatorios_helper.php');
        $relModel = file_get_contents($raiz . '/application/models/Relatorios_model.php');
        $relCtrl = file_get_contents($raiz . '/application/controllers/Relatorios.php');

        $this->assertStringContainsString("name' => 'entrega'", $viewOs);
        $this->assertStringContainsString("name' => 'faturamento'", $viewOs);
        $this->assertStringContainsString('osStatusOperacionaisOpcoes()', $viewOs);

        $this->assertStringContainsString("name' => 'entrega'", $relHelper);
        $this->assertStringContainsString("name' => 'faturamento'", $relHelper);
        $this->assertStringContainsString('$whereEntrega', $relModel);
        $this->assertStringContainsString('$whereFaturamento', $relModel);
        $this->assertStringContainsString("\$this->input->get('entrega')", $relCtrl);
        $this->assertStringContainsString("\$this->input->get('faturamento')", $relCtrl);
    }
}
