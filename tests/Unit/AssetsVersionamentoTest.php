<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * TECH-01 — política de versionamento de assets locais (lição do sprite obsoleto).
 *
 * Na retomada r2 ficou provado que o runtime tinha o sprite Lucide novo, mas a origem
 * pública ainda entregava a cópia de 12/12: o único recurso referenciado SEM
 * invalidação era justamente o sprite. A correção foi `iconeSpriteHref()` (PHP) e a
 * lição registrada foi "todo recurso estático sai versionado".
 *
 * Este teste é a CERCA dessa política, não um retrato do estado:
 *  - o PHP nunca monta href de sprite sem `layoutAssetVersion()`;
 *  - o `URL_SPRITE` do JavaScript derivou a MESMA versão do shell (não existe
 *    mecanismo paralelo);
 *  - os imports ES locais nunca ficam com pin anterior ao da release: pin velho é
 *    exatamente a janela em que o navegador combina HTML novo com módulo em cache.
 *
 * Se a release subir de versão, o pin literal deste arquivo muda junto — e é isso que
 * se quer ver no diff.
 */
final class AssetsVersionamentoTest extends TestCase
{
    private const VERSAO = 'mapos-534-terminal-closure-lifecycle-20261224-r4';

    private function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return list<string> */
    private function arquivosJs(): array
    {
        $lista = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->raiz() . '/assets/js'));
        foreach ($it as $arquivo) {
            if ($arquivo->isFile() && $arquivo->getExtension() === 'js' && ! str_contains($arquivo->getPathname(), '/highchart')) {
                $lista[] = $arquivo->getPathname();
            }
        }
        sort($lista);

        return $lista;
    }

    public function testVersaoDaReleaseUnica(): void
    {
        $helper = (string) file_get_contents($this->raiz() . '/application/helpers/layout_helper.php');
        self::assertMatchesRegularExpression(
            '/function layoutAssetVersion\(\): string\s*\{\s*return \'' . preg_quote(self::VERSAO, '/') . '\';/',
            $helper,
            'layoutAssetVersion() precisa devolver a versão desta release'
        );
    }

    public function testImportsLocaisUsamSomenteAPinDaRelease(): void
    {
        $pins = [];
        foreach ($this->arquivosJs() as $caminho) {
            if (preg_match_all('/from\s+[\'"](\.[^\'"]+\?v=([^\'"]+))[\'"]/', (string) file_get_contents($caminho), $m, PREG_SET_ORDER)) {
                foreach ($m as $match) {
                    $pins[$match[2]][] = str_replace($this->raiz() . '/', '', $caminho);
                }
            }
        }

        self::assertNotSame([], $pins, 'esperava imports ES locais versionados');
        foreach ($pins as $versao => $arquivos) {
            self::assertSame(
                self::VERSAO,
                $versao,
                'pin divergente em: ' . implode(', ', array_slice($arquivos, 0, 6))
            );
        }
    }

    public function testSpriteJsDerivaAVersionDoShell(): void
    {
        $icone = (string) file_get_contents($this->raiz() . '/assets/js/lib/icone.js');
        self::assertStringContainsString('export const URL_SPRITE', $icone);
        // nada de URL crua sem versão: a lição r2
        self::assertStringNotContainsString(
            "export const URL_SPRITE = new URL('../../vendor/lucide/sprite.svg', import.meta.url).href;",
            $icone,
            'URL_SPRITE voltou a ser montada sem invalidação'
        );
        self::assertStringContainsString("script[src*=\"assets/js/app.js\"]", $icone, 'a versão deve vir do shell (app.js?v=)');
        self::assertStringContainsString("url.searchParams.set('v', versao)", $icone);
    }

    public function testNenhumHrefDeSpriteSaiSemVersao(): void
    {
        // ICONE_SPRITE é a origem canônica do caminho, definida em icone_helper.php e
        // consumida SEMPRE por iconeSpriteHref(). A cerca vale para o resto do código:
        // nenhum outro arquivo pode montar href de sprite por conta própria.
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->raiz() . '/application'));
        $cru = [];
        foreach ($it as $arquivo) {
            if (! $arquivo->isFile() || $arquivo->getExtension() !== 'php') {
                continue;
            }
            $relativo = str_replace($this->raiz() . '/', '', $arquivo->getPathname());
            if ($relativo === 'application/helpers/icone_helper.php') {
                continue;
            }
            $conteudo = (string) file_get_contents($arquivo->getPathname());
            if (str_contains($conteudo, 'vendor/lucide/sprite.svg') && ! str_contains($conteudo, 'iconeSpriteHref')) {
                $cru[] = $relativo;
            }
        }

        self::assertSame([], $cru, 'href de sprite cru (sem iconeSpriteHref) reapareceu em: ' . implode(', ', $cru));
    }
}
