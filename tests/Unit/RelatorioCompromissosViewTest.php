<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

if (! function_exists('base_url')) {
    function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('site_url')) {
    function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
}
if (! function_exists('e')) {
    function e($valor): string { return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8'); }
}
if (! function_exists('component')) {
    function component(string $nome, array $props = []): string
    {
        $label = e($props['label'] ?? '');
        $name = e($props['name'] ?? '');
        if ($nome === 'input') {
            $type = e($props['type'] ?? 'text');
            $value = e($props['value'] ?? '');
            return '<label>' . $label . '<input type="' . $type . '" name="' . $name . '" value="' . $value . '"></label>';
        }
        if ($nome === 'select') {
            $selected = (string) ($props['selected'] ?? '');
            $html = '<label>' . $label . '<select name="' . $name . '">';
            foreach (($props['options'] ?? []) as $value => $option) {
                $isSelected = (string) $value === $selected ? ' selected' : '';
                $html .= '<option value="' . e($value) . '"' . $isSelected . '>' . e($option) . '</option>';
            }
            return $html . '</select></label>';
        }
        if ($nome === 'button') {
            if (isset($props['href'])) {
                return '<a href="' . e($props['href']) . '">' . $label . '</a>';
            }
            return '<button type="' . e($props['type'] ?? 'button') . '">' . $label . '</button>';
        }
        throw new InvalidArgumentException('Componente não mapeado no harness: ' . $nome);
    }
}

final class RelatorioCompromissosViewTest extends TestCase
{
    private function relatorio(bool $vazio = false): array
    {
        return [
            'periodo' => ['de' => '2028-06-01', 'ate' => '2028-06-30', 'responsavel' => null],
            'classificacoes' => array_map(static fn ($rotulo, $codigo): array => ['codigo' => $codigo, 'rotulo' => $rotulo, 'total' => 0],
                ['Cumprimento antecipado','Cumprimento na data','Cumprimento tardio','Renegociação tempestiva','Renegociação tardia','Compromissos vencidos sem resposta','Cancelamentos'],
                ['adiantado','em_dia','atrasado','renegociado_tempestivo','renegociado_tardio','vencido_sem_resposta','cancelado']),
            'indicadores' => [
                'pontualidade_tecnica' => ['percentual' => $vazio ? null : 90.0, 'numerador' => $vazio ? 0 : 90, 'denominador' => $vazio ? 0 : 100, 'formula' => '(adiantado + em_dia) / avaliaveis'],
                'confiabilidade_atendimento' => ['percentual' => $vazio ? null : 97.0, 'numerador' => $vazio ? 0 : 97, 'denominador' => $vazio ? 0 : 100, 'formula' => '(adiantado + em_dia + renegociado_tempestivo) / avaliaveis'],
            ],
            'medias' => ['antecipacao_media_dias_uteis' => $vazio ? null : 2.4, 'atraso_medio_dias_uteis' => $vazio ? null : 3.1],
            'capacidade' => ['oferecidas' => 120, 'consumidas' => $vazio ? 0 : 30, 'dias_uteis' => 40, 'percentual' => $vazio ? null : 25.0, 'dias_esgotados' => 2],
            'urgencia' => ['urgentes' => $vazio ? 0 : 3, 'sobre_reserva' => $vazio ? 0 : 1],
            'retirada' => ['eventos' => 12, 'aguardando' => 4, 'media_dias_corridos' => $vazio ? null : 5.2, 'media_dias_uteis' => $vazio ? null : 3.0, 'max_dias_corridos' => 9],
            'motivos_renegociacao' => $vazio ? [] : [['motivo' => 'Aguardando peça', 'total' => 2]],
            'evolucao_mensal' => $vazio ? [] : [['mes' => '2028-06', 'avaliaveis' => 10, 'pontualidade' => 90.0, 'confiabilidade' => 100.0]],
            'por_responsavel' => $vazio ? [] : [['usuarios_id' => 7, 'nome' => 'Técnico de teste', 'avaliaveis' => 10, 'pontuais' => 9, 'confiaveis' => 10, 'pontualidade' => 90.0, 'confiabilidade' => 100.0]],
            'exclusoes' => ['sem_autor' => 0],
            'avaliaveis' => $vazio ? 0 : 100,
            'compromissos' => $vazio ? 0 : 100,
            'sem_dados' => $vazio,
            'rotulo_amostra' => $vazio ? 'Sem dados suficientes (0 de 5 necessários)' : '100 compromissos avaliáveis',
        ];
    }

    private function render(bool $vazio = false): string
    {
        $titulo = 'Compromissos, capacidade e qualidade';
        $filtros = ['de' => '2028-06-01', 'ate' => '2028-06-30', 'usuarios_id' => 7];
        $tecnicos = [(object) ['idUsuarios' => 7, 'nome' => 'Técnico de teste']];
        $relatorio = $this->relatorio($vazio);
        ob_start();
        include APPPATH . 'views/relatorios/compromissos.php';
        return (string) ob_get_clean();
    }

    public function testRenderizaTodosOsBaldesIndicadoresRelatoriosEOsFiltros(): void
    {
        $html = $this->render();
        foreach (['name="de"','name="ate"','name="usuarios_id"','Pontualidade técnica','Confiabilidade no atendimento','Cumprimento antecipado','Cumprimento na data','Cumprimento tardio','Renegociação tempestiva','Renegociação tardia','Compromissos vencidos sem resposta','Cancelamentos','Motivos de renegociação','Evolução mensal','Por técnico responsável','Aguardando retirada física','25,0%'] as $esperado) {
            self::assertStringContainsString($esperado, $html, $esperado);
        }
        self::assertSame(1, substr_count($html, '<form'), 'há somente o filtro GET (sem mutações)');
        self::assertStringContainsString('method="get"', $html);
    }

    public function testExclusoesSaoRenderizadasComoRotulosEaNaoComoJsonCru(): void
    {
        $html = $this->render();
        self::assertStringNotContainsString('{"sem_autor"', $html, 'exclusões não podem aparecer como payload técnico');
        self::assertStringContainsString('sem autor responsável: 0', $html);
    }

    public function testAmostraVaziaNaoRenderizaPercentualZeroOuCem(): void
    {
        $html = $this->render(true);
        self::assertStringContainsString('Sem dados suficientes', $html);
        self::assertStringNotContainsString('0,0%', $html);
        self::assertStringNotContainsString('100,0%', $html);
    }

    public function testMapaProtegeControllerNovoComPermissaoDeLeituraDeOs(): void
    {
        $config = [];
        require APPPATH . 'config/permissions_map.php';
        self::assertSame('rOs', $config['permissions_map']['Relatorios']['compromissos']);
        self::assertStringContainsString("'compromissos' => 'rOs'", file_get_contents(APPPATH . 'config/permissions_map.php'));
        self::assertStringContainsString("'label' => 'Compromissos, capacidade e qualidade'", file_get_contents(APPPATH . 'helpers/layout_helper.php'));
    }

    public function testControllerValidaPeriodoEConsomeServicoSemRecalcular(): void
    {
        $codigo = file_get_contents(APPPATH . 'controllers/Relatorios.php');
        self::assertStringContainsString("public function compromissos()", $codigo);
        self::assertStringContainsString("load->library('Os_compromisso_service')", $codigo);
        self::assertStringContainsString('$this->os_compromisso_service->relatorioGerencial($filtro)', $codigo);
        self::assertStringContainsString('data inicial não pode ser posterior', $codigo);
    }
}
