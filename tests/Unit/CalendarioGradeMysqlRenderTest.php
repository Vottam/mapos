<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';
require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';
require_once APPPATH . 'helpers/js_helper.php';

/** Render de view com dados do MySQL real do clone, sem requisição web. */
final class CalendarioGradeMysqlRenderTest extends TestCase
{
    private function conexao(): object
    {
        defined('VIEWPATH') or define('VIEWPATH', APPPATH . 'views/');
        require_once BASEPATH . 'database/DB.php';
        $db = &DB([
            'dsn' => '', 'hostname' => getenv('LAB_DB_HOSTNAME'), 'username' => getenv('LAB_DB_USERNAME'), 'password' => getenv('LAB_DB_PASSWORD'), 'database' => getenv('LAB_DB_DATABASE'),
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => true, 'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci', 'swap_pre' => '', 'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => true,
        ]);
        return $db;
    }

    public function testRenderGradeDoBanco(): void
    {
        if (getenv('MAPOS_LAB_DB') !== '1') $this->markTestSkipped('lab somente');
        if (! function_exists('site_url')) {
            function site_url($uri = ''): string { return 'https://mapos.test/index.php/' . ltrim((string) $uri, '/'); }
        }
        if (! function_exists('base_url')) {
            function base_url($uri = ''): string { return 'https://mapos.test/' . ltrim((string) $uri, '/'); }
        }
        if (! function_exists('listagemQuery')) {
            function listagemQuery(array $filtros = []): string { return $filtros === [] ? '' : '?' . http_build_query(array_filter($filtros, static fn ($v): bool => $v !== null && $v !== '')); }
        }

        $db = $this->conexao();
        // O clone é compartilhado: um teste anterior abortado pode ter deixado o ano
        // já importado, o que tornaria a asserção "antes da importação" falsa.
        foreach (['os_calendario_fontes', 'os_calendario_dias', 'os_calendario_importacoes', 'os_calendario_cobertura'] as $t) {
            $db->query('DELETE FROM ' . $t . ' WHERE ano = 2035');
        }
        $servico = new Os_compromisso_service(['db' => $db, 'relogio' => static fn (): DateTimeImmutable => new DateTimeImmutable('2035-01-05 12:00:00', new DateTimeZone('America/Sao_Paulo'))]);
        $operacao = $servico->funcionamento();
        $grade = $operacao->gradeAno(2035);
        $historico = $operacao->historicoImportacoes(10);

        $state = $operacao->estadoProvedores();
        $this->assertSame('brasilapi', $state['principal']);
        $this->assertSame('RS', $state['localizacao']['uf']);
        $this->assertSame('Porto Alegre', $state['localizacao']['municipio']);
        $this->assertGreaterThan(0, count($grade['datas']));

        $vars = [
            'titulo' => 'Calendário operacional inteligente',
            'estado' => $state,
            'grade' => $grade,
            'aviso_revisao' => $operacao->avisoRevisaoAnual('2034-11-01'),
            'ano' => 2035,
            'url_acao' => 'https://mapos.test/index.php/mapos/calendarioOperacionalAcao',
            'url_grade' => 'https://mapos.test/index.php/mapos/calendarioOperacional',
            'historico_importacoes' => $historico,
        ];
        extract($vars, EXTR_OVERWRITE);
        ob_start();
        include APPPATH . 'views/mapos/calendario_operacional.php';
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('BrasilAPI', $html);
        $this->assertStringContainsString('Nager.Date', $html);
        $this->assertStringContainsString('Motor local (sem internet)', $html);
        $this->assertStringContainsString('Nenhuma importação registrada', $html, 'histórico honesto antes da importação');
        $this->assertStringContainsString('Fechamento extraordinário', $html);
        $this->assertStringContainsString('data-cal-acao="importar"', $html);
        $this->assertStringContainsString('data-cal-acao="funcionamento"', $html);
        $this->assertStringNotContainsString('data-cal-acao="capacidade"', $html, 'dia fechado não expõe capacidade: só dias abertos podem receber capacidade excepcional');
        $this->assertStringNotContainsString('os_calendario_chave_', $html, 'nenhuma credencial aparece no HTML');
        $this->assertStringNotContainsString('DB_PASSWORD', $html);
        $this->assertStringNotContainsString('SCC_APP_PASSWORD', $html);

        // A grade mostra SOMENTE o que o backend usa (contrato §10: nenhuma
        // divergência calendário visual × reserva). Sem importação, o ano tem só
        // fins de semana; depois da importação do motor local, as datas oficiais
        // de Porto Alegre/RS aparecem no HTML renderizado.
        $import = $operacao->importar(2035, ['somente_motor_local' => true, 'usuarios_id' => 1]);
        $this->assertTrue((bool) ($import['ok'] ?? false), 'importação local: ' . json_encode($import, JSON_UNESCAPED_UNICODE));

        $gradeImportada = $operacao->gradeAno(2035);
        $vars['grade'] = $gradeImportada;
        $vars['historico_importacoes'] = $operacao->historicoImportacoes(10);
        extract($vars, EXTR_OVERWRITE);
        ob_start();
        include APPPATH . 'views/mapos/calendario_operacional.php';
        $depois = (string) ob_get_clean();

        $this->assertStringContainsString('20/09/2035', $depois, 'Data Magna do RS (Farroupilha) em 2035');
        $this->assertStringContainsString('Data Magna do Rio Grande do Sul', $depois);
        $this->assertStringContainsString('02/02/2035', $depois, 'Nossa Senhora dos Navegantes, municipal de Porto Alegre');
        $this->assertStringContainsString('Nossa Senhora dos Navegantes', $depois);
        $this->assertStringContainsString('municipal', $depois);
        $this->assertStringContainsString('Importações recentes', $depois);
        $this->assertStringNotContainsString('Nenhuma importação registrada', $depois);
        // Auditoria honesta: com motor local forçado, o histórico tem de registrar
        // `motor_local`, não o provedor configurado (brasilapi).
        $linhaImport = $db->query('SELECT provedor, provedores FROM os_calendario_importacoes WHERE ano = 2035 ORDER BY id DESC LIMIT 1')->row();
        $this->assertSame('motor_local', (string) $linhaImport->provedor, 'a fonte efetiva dos dados é o que o histórico registra');
        $cob = $db->get_where('os_calendario_cobertura', ['ano' => 2035])->row();
        $this->assertSame('motor_local', (string) $cob->provedor);

        // Decisão administrativa: abrir Farroupilha com capacidade excepcional. A
        // grade renderizada precisa refletir exatamente isso (mesmo dado do backend).
        $abriu = $operacao->definirFuncionamento(['data' => '2035-09-20', 'funcionamento' => 'aberto', 'capacidade' => 1, 'usuarios_id' => 1]);
        $this->assertTrue((bool) ($abriu['ok'] ?? false), json_encode($abriu, JSON_UNESCAPED_UNICODE));
        $gradeAberta = $operacao->gradeAno(2035);
        $vars['grade'] = $gradeAberta;
        extract($vars, EXTR_OVERWRITE);
        ob_start();
        include APPPATH . 'views/mapos/calendario_operacional.php';
        $aberta = (string) ob_get_clean();
        $this->assertStringContainsString('data-cal-acao="capacidade"', $aberta, 'dia aberto expõe capacidade excepcional');
        $this->assertStringContainsString('Aberto', $aberta);
        $this->assertStringContainsString('Feriado legal', $aberta, 'classificação oficial preservada apesar de aberto');
        $this->assertStringContainsString('feriado_legal', json_encode($db->get_where('os_calendario_dias', ['data' => '2035-09-20'])->row(), JSON_UNESCAPED_UNICODE), 'o tipo oficial no banco não mudou');

        // A reserva de OS consulta o MESMO dia e confirma capacidade 1.
        $disponivel = $servico->disponibilidade('2035-09-20');
        $this->assertTrue((bool) $disponivel['disponivel'], json_encode($disponivel, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, (int) $disponivel['capacidade'], 'capacidade excepcional do dia vence o padrão global');
        $this->assertSame('excepcional', (string) $disponivel['capacidade_origem']);
        $this->assertSame(3, (int) $disponivel['capacidade_padrao'], 'a configuração global continua 3');

        // O clone é compartilhado com as demais suítes: o que este teste importou sai.
        $db->query('DELETE FROM os_calendario_fontes WHERE ano = 2035');
        $db->query('DELETE FROM os_calendario_dias WHERE ano = 2035');
        $db->query('DELETE FROM os_calendario_importacoes WHERE ano = 2035');
        $db->query('DELETE FROM os_calendario_cobertura WHERE ano = 2035');
    }
}
