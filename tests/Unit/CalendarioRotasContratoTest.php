<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Contrato do mapa de permissões para as rotas do calendário operacional.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário estático (lê o mapa e o controlador reais).
 *
 * Por que existe: em `permissions_map.php` um método ausente é NEGADO em runtime,
 * mas a omissão silenciosa também impede o uso legítimo. A missão anterior não
 * tinha verificador declarando isso, então a rota nova podia ser publicada sem
 * mapeamento e só falhar na mão do proprietário. Este teste fecha essa lacuna.
 */
final class CalendarioRotasContratoTest extends TestCase
{
    /** @return array<string,mixed> */
    private function mapa(): array
    {
        $config = [];
        require APPPATH . 'config/permissions_map.php';

        return (array) $config['permissions_map'];
    }

    /**
     * Nomes de todo método público de um controlador, por leitura do arquivo.
     *
     * @return list<string>
     */
    private function acoesPublicas(string $arquivo): array
    {
        $codigo = (string) file_get_contents(APPPATH . 'controllers/' . $arquivo);
        preg_match_all('/^[ \t]*public\s+function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/m', $codigo, $m);

        return array_values(array_unique(array_diff($m[1] ?? [], ['__construct'])));
    }

    public function testRotasDoCalendarioExigemAdministracaoDoSistema(): void
    {
        $mapa = $this->mapa();
        $this->assertSame('cSistema', $mapa['Mapos']['calendarioOperacional'] ?? null, 'a tela é administrativa, não de operador de OS');
        $this->assertSame('cSistema', $mapa['Mapos']['calendarioOperacionalAcao'] ?? null, 'a escrita precisa da mesma autorização da tela');
    }

    /** Nenhuma ação pública do controlador pode ficar fora do mapa (negação silenciosa). */
    public function testTodaAcaoPublicaDeMaposEstaMapeada(): void
    {
        $mapa = $this->mapa();
        $semMapa = array_values(array_diff($this->acoesPublicas('Mapos.php'), array_keys((array) ($mapa['Mapos'] ?? []))));
        $this->assertSame([], $semMapa, 'ação sem entrada no mapa fica negada em runtime: declare a permissão');
    }

    /** A ação administrativa só aceita POST, o que o contrato da própria classe garante. */
    public function testEscritaDoCalendarioEAPosNaoGet(): void
    {
        $codigo = (string) file_get_contents(APPPATH . 'controllers/Mapos.php');
        $inicio = strpos($codigo, 'public function calendarioOperacionalAcao');
        $this->assertIsInt($inicio, 'a ação administrativa precisa existir');
        $corpo = substr($codigo, (int) $inicio, 2600);
        $this->assertStringContainsString("\$this->input->method() !== 'post'", $corpo, 'escrita não pode ser disparada por GET/prefetch');
        $this->assertStringContainsString("checkPermission(\$this->session->userdata('permissao'), 'cSistema')", $corpo);
        // CSRF é global (config.php): a rota nova não pode virar exceção de hash.
        $config = (string) file_get_contents(APPPATH . 'config/config.php');
        $this->assertStringContainsString("\$config['csrf_protection']", $config, 'a proteção CSRF precisa continuar configurável/ativa');
        $this->assertStringNotContainsString('calendarioOperacional', $config, 'rota administrativa não pode ser excluída do CSRF');
        $this->assertMatchesRegularExpression("/\\\$config\\['csrf_exclude_uris'\\]\s*=\s*\[[^\]]*\]/", $config);
        preg_match("/\\\$config\\['csrf_exclude_uris'\\]\s*=\s*(\[[^;]*?\]);/s", $config, $m);
        $excluidas = (string) ($m[1] ?? '');
        $this->assertStringNotContainsString('calendario', strtolower($excluidas), 'nenhuma rota de calendário fora do CSRF');
    }

    /** O atalho em Configurações > OS é navegação, não uma segunda configuração duplicada. */
    public function testAtalhoNaoDuplicaNemSobreEscreveConfiguracoes(): void
    {
        $helper = (string) file_get_contents(APPPATH . 'helpers/configuracoes_helper.php');
        $this->assertStringContainsString("'os_calendario_central_atalho' => ['destino' => 'config'", $helper);
        $this->assertMatchesRegularExpression(
            "/'os_calendario_central_atalho' => \[[^\]]*'destino' => 'config'/",
            $helper,
            'o atalho é entrada de UI; nunca pode escrever em .env'
        );
        // Reuso declarado: capacidade global continua a chave única já existente.
        $this->assertStringContainsString("'os_capacidade_diaria' =>", $helper);
        $this->assertStringNotContainsString("'os_calendario_capacidade_padrao'", $helper, 'não existe chave paralela de capacidade');
    }
}
