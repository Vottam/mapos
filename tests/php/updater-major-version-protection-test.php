<?php

declare(strict_types=1);

define('BASEPATH', __DIR__);
require_once __DIR__ . '/../../application/libraries/Github_updater.php';

$falhas = 0;
$casos = 0;
function verificar(string $nome, bool $resultado): void
{
    global $falhas, $casos;
    $casos++;
    printf("%s %s\n", $resultado ? 'PASS' : 'FAIL', $nome);
    if (! $resultado) {
        $falhas++;
    }
}

$raiz = sys_get_temp_dir() . '/mapos-updater-major-' . bin2hex(random_bytes(5));
foreach (['application/cache', 'application/config', 'application/controllers', 'assets'] as $dir) {
    mkdir($raiz . '/' . $dir, 0755, true);
}
file_put_contents($raiz . '/index.php', "<?php // fixture\n");
$chamadas = [];
$baseRelease = 'https://github.com/RamonSilva20/mapos/releases/download/v6.0.0/';
$releases = [[
    'tag_name' => 'v6.0.0',
    'name' => 'Map-OS v6',
    'body' => 'Major release fixture',
    'draft' => false,
    'prerelease' => false,
    'published_at' => '2026-12-01T00:00:00Z',
    'assets' => [
        ['name' => 'v6.0.0-release.zip', 'browser_download_url' => $baseRelease . 'v6.0.0-release.zip'],
        ['name' => 'v6.0.0-release.zip.sha256', 'browser_download_url' => $baseRelease . 'v6.0.0-release.zip.sha256'],
    ],
]];
$http = static function (string $url, ?string $destino = null) use (&$chamadas, $releases): string {
    $chamadas[] = ['url' => $url, 'download' => $destino !== null];
    if ($destino !== null || ! str_contains($url, '/releases?per_page=20')) {
        throw new RuntimeException('Download externo inesperado no teste.');
    }

    return json_encode($releases, JSON_THROW_ON_ERROR);
};
$updater = new Github_updater([
    'raiz' => $raiz,
    'usuario' => 'RamonSilva20',
    'repositorio' => 'mapos',
    'versao_atual' => '5.3.3',
    'prereleases' => false,
    'ignorados' => [],
    'http' => $http,
]);

verificar('v5.3.3 -> v6.0.0 reconhece major upgrade', $updater->mudaVersaoPrincipal($updater->ultimaRelease()));
verificar('v6.0.0-beta.1 é major 6', Github_updater::versaoPrincipal('v6.0.0-beta.1') === 6);
verificar('v5.4.0 continua na major 5', Github_updater::versaoPrincipal('v5.4.0') === 5);
verificar('guia aponta à tag da release e ao salto 5x-para-6', $updater->guiaDaVersaoPrincipal(['tag' => 'v6.0.0', 'versao' => '6.0.0']) === 'https://github.com/RamonSilva20/mapos/blob/v6.0.0/docs/migracao-5x-para-6.md');

$falhaMajor = false;
try {
    $updater->atualizar('v6.0.0');
} catch (RuntimeException $e) {
    $falhaMajor = str_contains($e->getMessage(), 'nova versão principal');
}
verificar('6.x sem confirmação é bloqueada antes de baixar zip', $falhaMajor && count(array_filter($chamadas, static fn (array $c): bool => $c['download'])) === 0);

$mesmaMajor = new Github_updater([
    'raiz' => $raiz,
    'usuario' => 'RamonSilva20',
    'repositorio' => 'mapos',
    'versao_atual' => '5.3.3',
    'prereleases' => false,
    'ignorados' => [],
    'http' => static fn (string $url, ?string $destino = null): string => '[]',
]);
verificar('release v5.4.0 não requer confirmação de major', ! $mesmaMajor->mudaVersaoPrincipal(['tag' => 'v5.4.0', 'versao' => '5.4.0']));

$controller = (string) file_get_contents(__DIR__ . '/../../application/controllers/Mapos.php');
$view = (string) file_get_contents(__DIR__ . '/../../application/views/mapos/atualizacao.php');
$configurar = (string) file_get_contents(__DIR__ . '/../../application/views/mapos/configurar.php');
verificar('controller transmite confirmação explícita ao updater', str_contains($controller, "confirmar_versao_principal') === '1'"));
verificar('UI de atualização exibe checkbox vinculado ao POST', str_contains($view, "'name' => 'confirmar_versao_principal'") && str_contains($view, "'form' => 'form-atualizar-mapos'"));
verificar('configuração API apresenta URL base e ação de copiar', str_contains($configurar, "'value' => site_url('api/v1')") && str_contains($configurar, "'label' => 'Copiar URL'"));

Github_updater::apagarPasta($raiz);
printf("CASES=%d FAILURES=%d\n", $casos, $falhas);
exit($falhas === 0 ? 0 : 1);
