<?php

/**
 * ROTINA CONTROLADA DE RECUPERAÇÃO HISTÓRICA DO STATUS OPERACIONAL DAS OS.
 *
 * Uso:
 *   php scripts/recuperacao_historica_os.php inventario  [--saida=<arquivo>] [--env=STAGING|LIVE] [--ids=1,2,3]
 *   php scripts/recuperacao_historica_os.php dry-run     [--saida=<arquivo>] [--env=...] [--ids=...]
 *   php scripts/recuperacao_historica_os.php aplicar     --confirmo=<TOKEN> [--snapshots=<dry-run.json>] [--env=...] [--ids=...]
 *   php scripts/recuperacao_historica_os.php rollback    --confirmo=<TOKEN> [--env=...] [--ids=...]
 *   php scripts/recuperacao_historica_os.php relatorio   --entrada=<inventario.json> [--csv=<arquivo>]
 *
 * A rotina é SEPARADA dos fluxos permanentes de criação, edição, faturamento e
 * entrega. Ela:
 *   - nunca escreve em `dry-run` nem em `inventario`;
 *   - exige confirmação nominal explícita para escrever;
 *   - exige que `--env` corresponda ao APP_ENVIRONMENT/APP_BASEURL carregados,
 *     para impedir aplicação acidental no ambiente errado;
 *   - NÃO cria faturamento, pagamento, lançamento, entrega, data de finalização
 *     técnica nem acordo com cliente; NÃO movimenta estoque; NÃO recalcula
 *     garantias; NÃO envia e-mail nem mensagem externa.
 *
 * Para uso futuro no LIVE: execute `inventario` e `dry-run` sobre o banco REAL do
 * LIVE, revise o relatório individual por OS e só então aplique com confirmação
 * nominal. NUNCA copie IDs classificados ou valores de outro banco.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Esta rotina só pode ser executada pela linha de comando.\n");
    exit(1);
}

$raizAplicacao = dirname(__DIR__);
$autoload = $raizAplicacao . '/application/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "Autoload não encontrado em {$autoload}\n");
    exit(1);
}
require_once $autoload;
require_once $raizAplicacao . '/application/libraries/Os_recuperacao_historica.php';
require_once $raizAplicacao . '/application/libraries/Os_recuperacao_historica_service.php';

use Dotenv\Dotenv;

// --- argumentos -------------------------------------------------------------
$modo = $argv[1] ?? '';
$args = [];
foreach (array_slice($argv, 2) as $bruto) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $bruto, $m) === 1) {
        $args[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z-]+)$/', $bruto, $m) === 1) {
        $args[$m[1]] = true;
    }
}

$modosValidos = ['inventario', 'dry-run', 'aplicar', 'rollback', 'relatorio'];
if (! in_array($modo, $modosValidos, true)) {
    fwrite(STDERR, "Modo inválido. Use: " . implode(' | ', $modosValidos) . "\n");
    exit(1);
}

$confirmacaoToken = 'RECUPERACAO-HISTORICA-OS';
$envAlvo = strtoupper((string) ($args['env'] ?? ''));
$saida = isset($args['saida']) ? (string) $args['saida'] : null;
$csv = isset($args['csv']) ? (string) $args['csv'] : null;
$entrada = isset($args['entrada']) ? (string) $args['entrada'] : null;
$ids = null;
if (isset($args['ids']) && is_string($args['ids']) && trim($args['ids']) !== '') {
    $ids = array_values(array_filter(array_map('intval', explode(',', $args['ids'])), static fn ($v) => $v > 0));
}

// --- relatório a partir de um inventário já gerado (não toca no banco) ------
if ($modo === 'relatorio') {
    if ($entrada === null || ! is_file($entrada)) {
        fwrite(STDERR, "Informe --entrada=<inventario.json existente>\n");
        exit(1);
    }
    $dados = json_decode((string) file_get_contents($entrada), true);
    if (! is_array($dados) || ! isset($dados['inventario_completo']) && ! isset($dados['itens'])) {
        fwrite(STDERR, "Arquivo de inventário inválido.\n");
        exit(1);
    }
    $itens = $dados['inventario_completo'] ?? $dados['itens'];
    $colunas = Os_recuperacao_historica_service::COLUNAS_INVENTARIO;
    $linhas = [implode("\t", $colunas)];
    foreach ($itens as $item) {
        $linha = [];
        foreach ($colunas as $c) {
            $v = $item[$c] ?? '';
            $linha[] = str_replace(["\t", "\n", "\r"], ' ', (string) ($v === null ? '' : $v));
        }
        $linhas[] = implode("\t", $linha);
    }
    $tsv = implode("\n", $linhas) . "\n";
    if ($saida !== null) {
        file_put_contents($saida, $tsv);
        echo "RELATORIO_TSV={$saida}\n";
    } else {
        echo $tsv;
    }
    exit(0);
}

// --- bootstrap de ambiente --------------------------------------------------
// O Dotenv é imutável: variáveis já presentes no ambiente do processo mandam.
$envFile = $raizAplicacao . '/application/.env';
if (is_file($envFile)) {
    Dotenv::createImmutable($raizAplicacao . '/application')->safeLoad();
}
$get = static fn (string $chave): string => (string) ($_ENV[$chave] ?? $_SERVER[$chave] ?? getenv($chave) ?: '');

$dbHost = $get('DB_HOSTNAME');
$dbUser = $get('DB_USERNAME');
$dbPass = $get('DB_PASSWORD');
$dbName = $get('DB_DATABASE');
$appEnv = $get('APP_ENVIRONMENT');
$appUrl = $get('APP_BASEURL');

if ($dbHost === '' || $dbName === '') {
    fwrite(STDERR, "Configuração de banco ausente (DB_HOSTNAME/DB_DATABASE).\n");
    exit(1);
}

// --- guarda de ambiente: impede aplicar no ambiente errado ------------------
$ehLive = (stripos($appUrl, '//os.mastertrend') !== false) || (stripos($appUrl, '://os.') !== false);
$ambienteDetectado = $ehLive ? 'LIVE' : 'STAGING';
if ($envAlvo === '') {
    $envAlvo = $ambienteDetectado;
}
if ($envAlvo !== $ambienteDetectado) {
    fwrite(STDERR, "GUARDA DE AMBIENTE: --env={$envAlvo} não corresponde ao ambiente detectado ({$ambienteDetectado}) a partir de APP_BASEURL.\n");
    exit(2);
}
if ($modo === 'aplicar' || $modo === 'rollback') {
    $conf = (string) ($args['confirmo'] ?? '');
    if ($conf !== $confirmacaoToken) {
        fwrite(STDERR, "Confirmação nominal ausente ou incorreta. Use --confirmo={$confirmacaoToken}\n");
        exit(2);
    }
    if ($envAlvo === 'LIVE' && $modo === 'aplicar') {
        fwrite(STDERR, "Esta rotina não aplica recuperação histórica no LIVE sem autorização nominal específica do proprietário e inventário/dry-run prévios sobre a base real do LIVE. Operação recusada.\n");
        exit(2);
    }
}

// --- conexão ---------------------------------------------------------------
$mysqli = @new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Falha de conexão com o banco: " . $mysqli->connect_error . "\n");
    exit(1);
}

$servico = new Os_recuperacao_historica_service($mysqli, $envAlvo);
$antes = $servico->indicadoresProtegidos();

switch ($modo) {
    case 'inventario':
        $inv = $servico->inventariar($ids);
        $inv['indicadores_protegidos_antes'] = $antes;
        if ($saida !== null) {
            file_put_contents($saida, json_encode($inv, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            echo "INVENTARIO_JSON={$saida}\n";
        }
        if ($csv !== null) {
            $colunas = Os_recuperacao_historica_service::COLUNAS_INVENTARIO;
            $linhas = [implode(',', $colunas)];
            foreach ($inv['itens'] as $item) {
                $linha = [];
                foreach ($colunas as $c) {
                    $v = (string) ($item[$c] ?? '');
                    $linha[] = '"' . str_replace('"', '""', $v) . '"';
                }
                $linhas[] = implode(',', $linha);
            }
            file_put_contents($csv, implode("\n", $linhas) . "\n");
            echo "INVENTARIO_CSV={$csv}\n";
        }
        echo "AMBIENTE={$inv['ambiente']}\n";
        foreach ($inv['totais'] as $k => $v) {
            echo strtoupper($k) . "={$v}\n";
        }
        break;

    case 'dry-run':
        $dry = $servico->dryRun($ids);
        $dry['indicadores_protegidos_antes'] = $antes;
        $depois = $servico->indicadoresProtegidos();
        $dry['indicadores_protegidos_depois'] = $depois;
        $dry['dry_run_sem_escrita'] = ($antes === $depois);
        if ($saida !== null) {
            file_put_contents($saida, json_encode($dry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            echo "DRYRUN_JSON={$saida}\n";
        }
        echo "MODO=dry-run\nESCRITAS_EXECUTADAS={$dry['escritas_executadas']}\n";
        echo "DRY_RUN_SEM_ESCRITA=" . ($dry['dry_run_sem_escrita'] ? 'SIM' : 'NAO') . "\n";
        foreach ($dry['totais'] as $k => $v) {
            echo strtoupper($k) . "={$v}\n";
        }
        if (! $dry['dry_run_sem_escrita']) {
            fwrite(STDERR, "ALERTA: o dry-run alterou indicadores protegidos. Isto é um defeito da rotina.\n");
            exit(3);
        }
        break;

    case 'aplicar':
        $snapshots = [];
        if (isset($args['snapshots']) && is_string($args['snapshots'])) {
            if (! is_file($args['snapshots'])) {
                fwrite(STDERR, "Arquivo de snapshots do dry-run não encontrado.\n");
                exit(1);
            }
            $dry = json_decode((string) file_get_contents($args['snapshots']), true);
            foreach (($dry['plano'] ?? []) as $linha) {
                if (isset($linha['OS_ID'], $linha['SNAPSHOT_HASH'])) {
                    $snapshots[(int) $linha['OS_ID']] = (string) $linha['SNAPSHOT_HASH'];
                }
            }
        }
        $r = $servico->aplicar($snapshots, $ids, null);
        $depois = $servico->indicadoresProtegidos();
        $r['indicadores_protegidos_antes'] = $antes;
        $r['indicadores_protegidos_depois'] = $depois;
        $r['indicadores_inalterados'] = ($antes === $depois);
        if ($saida !== null) {
            file_put_contents($saida, json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            echo "APLICACAO_JSON={$saida}\n";
        }
        echo "MODO=aplicar\nAMBIENTE={$r['ambiente']}\n";
        echo "RECUPERADAS=" . count($r['recuperadas']) . "\n";
        echo "IGNORADAS_NAO_CONCLUSIVAS=" . count($r['ignoradas_nao_conclusivas']) . "\n";
        echo "IGNORADAS_ALTERACAO_CONCORRENTE=" . count($r['ignoras_por_alteracao_concorrente']) . "\n";
        echo "IGNORADAS_JA_RECUPERADAS=" . count($r['ignoradas_ja_recuperadas']) . "\n";
        echo "ERROS=" . count($r['erros']) . "\n";
        echo "INDICADORES_PROTEGIDOS_INALTERADOS=" . ($r['indicadores_inalterados'] ? 'SIM' : 'NAO') . "\n";
        break;

    case 'rollback':
        $r = $servico->rollback($ids);
        $depois = $servico->indicadoresProtegidos();
        $r['indicadores_protegidos_antes'] = $antes;
        $r['indicadores_protegidos_depois'] = $depois;
        $r['indicadores_inalterados'] = ($antes === $depois);
        if ($saida !== null) {
            file_put_contents($saida, json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            echo "ROLLBACK_JSON={$saida}\n";
        }
        echo "MODO=rollback\nAMBIENTE={$r['ambiente']}\n";
        echo "RESTAURADAS=" . count($r['restauradas']) . "\n";
        echo "NAO_APLICADAS=" . count($r['nao_aplicadas']) . "\n";
        echo "ERROS=" . count($r['erros']) . "\n";
        echo "INDICADORES_PROTEGIDOS_INALTERADOS=" . ($r['indicadores_inalterados'] ? 'SIM' : 'NAO') . "\n";
        break;
}

$mysqli->close();
exit(0);
