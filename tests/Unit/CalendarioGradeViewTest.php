<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';
require_once APPPATH . 'helpers/js_helper.php';
require_once APPPATH . 'helpers/configuracoes_helper.php';
require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_calendario_operacional.php';
require_once APPPATH . 'libraries/Os_calendario_provedores.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';

/**
 * Contrato real das views do Calendário Operacional Inteligente.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário de view com a biblioteca REAL de
 * componentes e sprite Lucide — sem mock de `component()`. Exercita props,
 * escape, `dialog`/links, tokens e o wiring `data-module`, não só PHP `-l`.
 */
final class CalendarioGradeViewTest extends TestCase
{
    /** @param array<string,mixed> $vars */
    private function render(string $arquivo, array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include APPPATH . 'views/' . $arquivo;

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function estado(): array
    {
        return [
            'principal' => 'brasilapi', 'alternativo' => 'nager', 'automatica' => true,
            'localizacao' => ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre', 'ibge' => '4314902'],
            'provedores' => [
                ['id' => 'brasilapi', 'rotulo' => 'BrasilAPI', 'abrangencias' => ['nacional', 'estadual'], 'municipal' => false, 'custo' => 'gratuita', 'precisa_chave' => false, 'observacao' => 'Não entrega municipal.', 'selecionado' => true, 'alternativo' => false],
                ['id' => 'nager', 'rotulo' => 'Nager.Date', 'abrangencias' => ['nacional'], 'municipal' => false, 'custo' => 'gratuita', 'precisa_chave' => false, 'observacao' => 'Não lista RS.', 'selecionado' => false, 'alternativo' => true],
                ['id' => 'motor_local', 'rotulo' => 'Motor local (sem internet)', 'abrangencias' => ['nacional', 'estadual', 'municipal'], 'municipal' => true, 'custo' => 'gratuita', 'precisa_chave' => false, 'observacao' => 'Fonte oficial local.', 'selecionado' => false, 'alternativo' => false],
            ],
            'ultima_importacao' => null,
        ];
    }

    /** A view é funcional com o componente real: links/props/data-module presentes. */
    public function testPaginaCentralRenderizaContratoDeProvedoresEGrade(): void
    {
        $this->loadFixtureHelpers();
        $grade = [
            'ano' => 2028, 'capacidade_padrao' => 3,
            'localizacao' => ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre'],
            'cobertura' => ['situacao' => 'parcial'], 'revisadas' => 0, 'pendentes' => 2,
            'integridade' => [],
            'datas' => [
                [
                    'data' => '2028-04-21', 'dia_semana' => 5, 'nome_dia' => 'sexta-feira', 'nome' => 'Tiradentes',
                    'tipo' => 'feriado_legal', 'classificacao' => 'Feriado legal', 'abrangencia' => 'nacional',
                    'referencia' => 'Lei federal 662/1949', 'fonte' => 'motor_local', 'condicao' => 'aberto',
                    'condicao_rotulo' => 'Aberto', 'condicao_origem' => 'decisao', 'capacidade' => 1,
                    'capacidade_origem' => 'excepcional', 'revisado' => true, 'especial' => true,
                ],
                [
                    'data' => '2028-04-22', 'dia_semana' => 6, 'nome_dia' => 'sábado', 'nome' => 'Fim de semana',
                    'tipo' => 'fim_de_semana', 'classificacao' => 'Sábado/domingo', 'abrangencia' => 'empresa',
                    'referencia' => '', 'fonte' => 'motor_local', 'condicao' => 'fechado', 'condicao_rotulo' => 'Fechado',
                    'condicao_origem' => 'padrao_conservador', 'capacidade' => 0, 'capacidade_origem' => 'fechado',
                    'revisado' => false, 'especial' => false,
                ],
            ],
        ];
        $html = $this->render('mapos/calendario_operacional.php', [
            'titulo' => 'Calendário operacional inteligente', 'estado' => $this->estado(), 'grade' => $grade,
            'ano' => 2028, 'url_acao' => 'https://mapos.test/index.php/mapos/calendarioOperacionalAcao',
            'url_grade' => 'https://mapos.test/index.php/mapos/calendarioOperacional', 'historico_importacoes' => [],
            'aviso_revisao' => ['mostrar' => false],
        ]);

        $this->assertStringContainsString('data-module="configuracoes/calendario-operacional"', $html);
        $this->assertStringContainsString('data-url-acao=', $html);
        $this->assertStringContainsString('Provedores de feriados', $html);
        $this->assertStringContainsString('BrasilAPI', $html);
        $this->assertStringContainsString('Nager.Date', $html);
        $this->assertStringContainsString('Motor local (sem internet)', $html);
        $this->assertStringContainsString('não comprovada', $html);
        $this->assertStringContainsString('Tiradentes', $html);
        $this->assertStringContainsString('feriado legal', strtolower($html));
        $this->assertStringContainsString('aberto', strtolower($html));
        $this->assertStringContainsString('excepcional', $html);
        $this->assertStringContainsString('data-cal-acao="funcionamento"', $html);
        $this->assertStringContainsString('data-cal-acao="capacidade"', $html);
        $this->assertStringContainsString('data-cal-fechar', $html);
        $this->assertStringContainsString('Fechamento extraordinário', $html);
        $this->assertStringContainsString('21/04/2028', $html);
        $this->assertStringNotContainsString('name="chave"', $html, 'nenhum campo de credencial aparece; provedores são públicos');
        $this->assertStringNotContainsString('data-calendario-permissao=7', $html);
    }

    /** Sem aviso de revisão em duplicata quando o servidor informa calendário pronto. */
    public function testAvisoAnualDiscretoApareceUmaVezQuandoFaltaAno(): void
    {
        $this->loadFixtureHelpers();
        $grade = ['ano' => 2028, 'capacidade_padrao' => 3, 'localizacao' => ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre'], 'cobertura' => ['situacao' => 'sem_cobertura'], 'revisadas' => 0, 'pendentes' => 0, 'integridade' => [], 'datas' => []];
        $vars = [
            'titulo' => 'Calendário operacional inteligente', 'estado' => $this->estado(), 'grade' => $grade,
            'ano' => 2028, 'url_acao' => 'https://mapos.test/index.php/mapos/calendarioOperacionalAcao',
            'url_grade' => 'https://mapos.test/index.php/mapos/calendarioOperacional',
        ];
        $vars['aviso_revisao'] = ['mostrar' => true, 'mensagem' => 'O calendário de 2029 ainda não tem datas importadas.'];
        $visivel = $this->render('mapos/calendario_operacional.php', $vars);
        $this->assertSame(1, substr_count($visivel, 'Planejamento do próximo ano'));
        $this->assertStringContainsString('2029', $visivel);

        $vars['aviso_revisao'] = ['mostrar' => false, 'mensagem' => null];
        $pronto = $this->render('mapos/calendario_operacional.php', $vars);
        $this->assertStringNotContainsString('Planejamento do próximo ano', $pronto);
    }

    /** Configurações > OS exibe o atalho e preserva a capacidade diária existente. */
    public function testAbaConfiguracoesOSTemAtalhoSemDuplicarConfiguracao(): void
    {
        $this->loadFixtureHelpers();
        $campos = configuracaoCampos('os');
        $this->assertArrayHasKey('os_capacidade_diaria', $campos, 'a capacidade já existente continua sendo o controle global');
        $this->assertArrayHasKey('os_calendario_central_atalho', $campos, 'o botão é apenas atalho, não configuração duplicada');
        $this->assertSame('acao', $campos['os_calendario_central_atalho']['tipo']);
        $this->assertStringNotContainsString('os_calendario_funcionamento', json_encode($campos, JSON_UNESCAPED_UNICODE));
    }

    /** Harness: helpers loaded real and constants from the app. */
    private function loadFixtureHelpers(): void
    {
        if (! function_exists('base_url')) {
            function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
        }
        if (! function_exists('site_url')) {
            function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
        }
        if (! function_exists('listagemQuery')) {
            function listagemQuery(array $filtros = []): string
            {
                return $filtros === [] ? '' : '?' . http_build_query(array_filter($filtros, static fn ($v): bool => $v !== null && $v !== ''));
            }
        }
    }
}
