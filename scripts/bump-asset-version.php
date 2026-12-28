<?php

/**
 * BUMP ATÔMICO DA VERSÃO DE ASSETS LOCAIS — TECH-01.
 *
 * Uso:
 *   php scripts/bump-asset-version.php --versao=<nova> [--seco] [--raiz=<dir>]
 *
 * Por que existe: a política de versionamento de assets do MapOS tem TRÊS pontos
 * que precisam subir juntos, e nenhum instrumento garantia isso. Na missão
 * KVM4_MAPOS_STAGING_FINAL_RESIDUAL_REMEDIATION o bump foi feito à mão apenas em
 * `layoutAssetVersion()`, e o resultado foi medido pela cerca
 * `tests/Unit/AssetsVersionamentoTest.php`: o shell passou a pedir
 * `app.css?v=<nova>` enquanto os 29 imports ES locais continuavam com o pin
 * anterior. Essa é exatamente a janela descrita na documentação da cerca — o
 * navegador combina HTML novo com módulo servido do cache.
 *
 * Este script faz o bump nos três pontos de uma vez e verifica o resultado:
 *   1. `layoutAssetVersion()` em application/helpers/layout_helper.php;
 *   2. todos os imports ES locais com `?v=<pin>` em assets/js;
 *   3. a constante VERSAO de tests/Unit/AssetsVersionamentoTest.php, que a
 *      própria documentação do teste manda mover junto:
 *      "Se a release subir de versão, o pin literal deste arquivo muda junto —
 *       e é isso que se quer ver no diff."
 *
 * `--seco` mostra o que seria alterado sem escrever nada.
 * A versão é validada contra o padrão já usado no projeto antes de qualquer escrita.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este script só pode ser executado pela linha de comando.\n");
    exit(1);
}

$args = [];
foreach (array_slice($argv, 1) as $bruto) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $bruto, $m) === 1) {
        $args[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z-]+)$/', $bruto, $m) === 1) {
        $args[$m[1]] = true;
    }
}

$seco = isset($args['seco']);
$raiz = isset($args['raiz']) ? rtrim((string) $args['raiz'], '/') : dirname(__DIR__);

if (! isset($args['versao']) || ! is_string($args['versao']) || trim($args['versao']) === '') {
    fwrite(STDERR, "Uso: php scripts/bump-asset-version.php --versao=<nova> [--seco] [--raiz=<dir>]\n");
    exit(1);
}
$nova = trim($args['versao']);

// Formato já consagrado no projeto: prefixo de release + data + revisão.
if (preg_match('/^[a-z0-9][a-z0-9-]{5,80}$/', $nova) !== 1) {
    fwrite(STDERR, "Versão fora do padrão aceito (minúsculas, dígitos e hífen, 6 a 81 caracteres): {$nova}\n");
    exit(1);
}

$helper = $raiz . '/application/helpers/layout_helper.php';
$teste = $raiz . '/tests/Unit/AssetsVersionamentoTest.php';
$dirJs = $raiz . '/assets/js';

foreach ([$helper, $teste] as $caminho) {
    if (! is_file($caminho)) {
        fwrite(STDERR, "Arquivo obrigatório ausente: {$caminho}\n");
        exit(1);
    }
}
if (! is_dir($dirJs)) {
    fwrite(STDERR, "Diretório de JavaScript ausente: {$dirJs}\n");
    exit(1);
}

// --- 1. descobrir a versão vigente no helper -------------------------------
$conteudoHelper = (string) file_get_contents($helper);
if (preg_match('/function layoutAssetVersion\(\): string\s*\{\s*return \'([^\']+)\';/', $conteudoHelper, $m) !== 1) {
    fwrite(STDERR, "Não foi possível localizar layoutAssetVersion() em {$helper}.\n");
    exit(1);
}
$versaoAtual = $m[1];

echo "RAIZ={$raiz}\n";
echo "VERSAO_ATUAL_SHELL={$versaoAtual}\n";
echo "VERSAO_NOVA={$nova}\n";
echo "MODO=" . ($seco ? 'SECO (nada será escrito)' : 'APLICAR') . "\n\n";

// --- 2. localizar os pins divergentes nos imports ES locais -----------------
$arquivosJs = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dirJs));
foreach ($it as $arquivo) {
    if ($arquivo->isFile() && $arquivo->getExtension() === 'js' && ! str_contains($arquivo->getPathname(), '/highchart')) {
        $arquivosJs[] = $arquivo->getPathname();
    }
}
sort($arquivosJs);

// O padrão é o MESMO que a cerca AssetsVersionamentoTest usa: só imports ES
// locais (`from '...?v=...'`). Uma versão anterior deste script casava qualquer
// `?v=` do arquivo e teria reescrito um COMENTÁRIO explicativo de icone.js que
// cita `?v=` em prosa — pego pelo modo seco antes de qualquer escrita.
const PADRAO_IMPORT = '/(from\s+[\'"][^\'"]*\?v=)([^\'"]+)([\'"])/';

$pinsEncontrados = [];
$arquivosParaAlterar = [];
foreach ($arquivosJs as $caminho) {
    $conteudo = (string) file_get_contents($caminho);
    if (preg_match_all(PADRAO_IMPORT, $conteudo, $ocorrencias, PREG_SET_ORDER) > 0) {
        $divergente = false;
        foreach ($ocorrencias as $ocorrencia) {
            $pin = $ocorrencia[2];
            $pinsEncontrados[$pin] = ($pinsEncontrados[$pin] ?? 0) + 1;
            if ($pin !== $nova) {
                $divergente = true;
            }
        }
        if ($divergente) {
            $arquivosParaAlterar[] = $caminho;
        }
    }
}

echo "PINS ENCONTRADOS NOS IMPORTS ES LOCAIS:\n";
foreach ($pinsEncontrados as $pin => $quantidade) {
    $marca = $pin === $nova ? ' (já na versão nova)' : ' <- DIVERGENTE, será atualizado';
    printf("  %-58s %3d ocorrência(s)%s\n", $pin, $quantidade, $marca);
}
echo "ARQUIVOS_JS_A_ALTERAR=" . count($arquivosParaAlterar) . "\n";

$conteudoTeste = (string) file_get_contents($teste);
if (preg_match("/private const VERSAO = '([^']+)';/", $conteudoTeste, $mt) !== 1) {
    fwrite(STDERR, "Não foi possível localizar a constante VERSAO em {$teste}.\n");
    exit(1);
}
$versaoTeste = $mt[1];
echo "VERSAO_ATUAL_TESTE={$versaoTeste}\n\n";

if ($seco) {
    echo "MODO SECO: nenhuma alteração foi escrita.\n";
    exit(0);
}

// --- 3. aplicar nos três pontos -------------------------------------------
$alterados = [];

$novoHelper = preg_replace(
    '/(function layoutAssetVersion\(\): string\s*\{\s*return \')[^\']+(\';)/',
    '${1}' . $nova . '${2}',
    $conteudoHelper,
    1,
    $contagem
);
if ($novoHelper === null || $contagem !== 1) {
    fwrite(STDERR, "Falha ao reescrever layoutAssetVersion(); nada foi alterado.\n");
    exit(1);
}
if ($novoHelper !== $conteudoHelper) {
    file_put_contents($helper, $novoHelper);
    $alterados[] = $helper;
}

foreach ($arquivosJs as $caminho) {
    $conteudo = (string) file_get_contents($caminho);
    $novo = preg_replace(PADRAO_IMPORT, '${1}' . $nova . '${3}', $conteudo);
    if ($novo !== null && $novo !== $conteudo) {
        file_put_contents($caminho, $novo);
        $alterados[] = $caminho;
    }
}

$novoTeste = preg_replace(
    "/(private const VERSAO = ')[^']+(';)/",
    '${1}' . $nova . '${2}',
    $conteudoTeste,
    1,
    $contagemTeste
);
if ($novoTeste === null || $contagemTeste !== 1) {
    fwrite(STDERR, "Falha ao reescrever a constante VERSAO do teste.\n");
    exit(1);
}
if ($novoTeste !== $conteudoTeste) {
    file_put_contents($teste, $novoTeste);
    $alterados[] = $teste;
}

echo "ARQUIVOS_ALTERADOS=" . count($alterados) . "\n";
foreach ($alterados as $caminho) {
    echo '  ' . str_replace($raiz . '/', '', $caminho) . "\n";
}

// --- 4. verificar o resultado ---------------------------------------------
$erros = [];
$helperDepois = (string) file_get_contents($helper);
if (preg_match('/function layoutAssetVersion\(\): string\s*\{\s*return \'([^\']+)\';/', $helperDepois, $v) !== 1 || $v[1] !== $nova) {
    $erros[] = 'layoutAssetVersion() não ficou na versão nova';
}
$testeDepois = (string) file_get_contents($teste);
if (preg_match("/private const VERSAO = '([^']+)';/", $testeDepois, $vt) !== 1 || $vt[1] !== $nova) {
    $erros[] = 'constante VERSAO do teste não ficou na versão nova';
}
$restantes = 0;
foreach ($arquivosJs as $caminho) {
    $conteudo = (string) file_get_contents($caminho);
    if (preg_match_all(PADRAO_IMPORT, $conteudo, $oc, PREG_SET_ORDER) > 0) {
        foreach ($oc as $item) {
            $pin = $item[2];
            if ($pin !== $nova) {
                $restantes++;
                $erros[] = 'pin divergente restante em ' . str_replace($raiz . '/', '', $caminho) . ': ' . $pin;
            }
        }
    }
}
$restantes += 0; // satisfação de análise estática

echo "\n=== VERIFICAÇÃO PÓS-BUMP ===\n";
echo "PIN_DIVERGENTE_RESTANTE={$restantes}\n";
if ($erros !== []) {
    foreach (array_slice($erros, 0, 20) as $erro) {
        echo "ERRO: {$erro}\n";
    }
    fwrite(STDERR, "BUMP INCOMPLETO.\n");
    exit(1);
}
echo "BUMP_ATOMICO=PASS\n";
echo "SHELL=IMPORTS_ES=CERCA_TESTE todos em {$nova}\n";
exit(0);
