<?php

/**
 * INVENTÁRIO SOMENTE-LEITURA DOS STATUS INCOMPATÍVEIS COM OS SETE STATUS
 * OPERACIONAIS DEFINITIVOS — preparação da futura promoção ao LIVE.
 *
 * Missão KVM4_MAPOS_STAGING_FINAL_RESIDUAL_REMEDIATION, Unidade D.
 *
 * Uso:
 *   php scripts/inventario_status_legados_os.php [--env=STAGING|LIVE] [--saida=<arquivo.json>]
 *                                                [--csv=<arquivo.csv>] [--tsv=<arquivo.tsv>]
 *                                                [--ids=1,2,3] [--somente-incompativeis]
 *
 * Esta rotina é ESTREITAMENTE SOMENTE-LEITURA:
 *   - abre a conexão com `SET SESSION TRANSACTION READ ONLY` e só executa SELECT;
 *   - não possui nenhum modo de escrita, nenhum `--aplicar`, nenhum `--rollback`;
 *   - não altera status, não cria trilha, não grava nada no banco;
 *   - não envia e-mail nem mensagem externa;
 *   - pode ser executada no LIVE durante a futura promoção, porque só lê.
 *
 * Para que serve: o STAGING não tem OS com `Negociação` nem com `Aprovado`,
 * mas o LIVE tem (a OS 1360 está `Aprovado`). A ausência no STAGING não
 * representa a realidade do LIVE. Esta rotina roda sobre a base REAL do LIVE e
 * devolve, OS a OS, o diagnóstico e a proposta fundamentada — sem aplicar nada.
 *
 * A aplicação de qualquer classificação depende de autorização nominal
 * específica do proprietário, em missão própria de promoção.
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
require_once $raizAplicacao . '/application/helpers/status_helper.php';
require_once $raizAplicacao . '/application/libraries/Os_status_legado_compatibilidade.php';

use Dotenv\Dotenv;

$args = [];
foreach (array_slice($argv, 1) as $bruto) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $bruto, $m) === 1) {
        $args[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z-]+)$/', $bruto, $m) === 1) {
        $args[$m[1]] = true;
    }
}

foreach (array_keys($args) as $chave) {
    if (! in_array($chave, ['env', 'saida', 'csv', 'tsv', 'ids', 'somente-incompativeis', 'ajuda'], true)) {
        fwrite(STDERR, "Argumento desconhecido: --{$chave}. Esta rotina é somente-leitura e não aceita modos de escrita.\n");
        exit(1);
    }
}

if (isset($args['ajuda'])) {
    echo "Inventário SOMENTE-LEITURA de status de OS incompatíveis com os sete status operacionais.\n";
    echo "Opções: --env=STAGING|LIVE --saida=<json> --csv=<csv> --tsv=<tsv> --ids=1,2,3 --somente-incompativeis\n";
    echo "Não existe modo de escrita nesta rotina.\n";
    exit(0);
}

$envAlvo = strtoupper((string) ($args['env'] ?? ''));
$saida = isset($args['saida']) ? (string) $args['saida'] : null;
$csv = isset($args['csv']) ? (string) $args['csv'] : null;
$tsv = isset($args['tsv']) ? (string) $args['tsv'] : null;
$somenteIncompativeis = isset($args['somente-incompativeis']);
$ids = null;
if (isset($args['ids']) && is_string($args['ids']) && trim($args['ids']) !== '') {
    $ids = array_values(array_filter(array_map('intval', explode(',', $args['ids'])), static fn ($v) => $v > 0));
}

// --- bootstrap de ambiente -------------------------------------------------
$envFile = $raizAplicacao . '/application/.env';
if (is_file($envFile)) {
    Dotenv::createImmutable($raizAplicacao . '/application')->safeLoad();
}
$get = static fn (string $chave): string => (string) ($_ENV[$chave] ?? $_SERVER[$chave] ?? getenv($chave) ?: '');

$dbHost = $get('DB_HOSTNAME');
$dbUser = $get('DB_USERNAME');
$dbPass = $get('DB_PASSWORD');
$dbName = $get('DB_DATABASE');
$appUrl = $get('APP_BASEURL');
$appEnv = $get('APP_ENVIRONMENT');

if ($dbHost === '' || $dbName === '') {
    fwrite(STDERR, "Configuração de banco ausente (DB_HOSTNAME/DB_DATABASE).\n");
    exit(1);
}

$ehLive = (stripos($appUrl, '//os.mastertrend') !== false) || (stripos($appUrl, '://os.') !== false);
$ambienteDetectado = $ehLive ? 'LIVE' : 'STAGING';
if ($envAlvo === '') {
    $envAlvo = $ambienteDetectado;
}
if ($envAlvo !== $ambienteDetectado) {
    fwrite(STDERR, "GUARDA DE AMBIENTE: --env={$envAlvo} não corresponde ao ambiente detectado ({$ambienteDetectado}) a partir de APP_BASEURL.\n");
    exit(2);
}

// --- conexão explicitamente somente-leitura --------------------------------
$mysqli = @new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Falha de conexão com o banco: " . $mysqli->connect_error . "\n");
    exit(1);
}
$mysqli->set_charset('utf8mb4');
if (! $mysqli->query('SET SESSION TRANSACTION READ ONLY')) {
    fwrite(STDERR, "Não foi possível abrir a sessão em modo READ ONLY; a rotina aborta em vez de arriscar escrita.\n");
    exit(1);
}

$colunas = [];
$res = $mysqli->query('SHOW COLUMNS FROM os');
while ($linha = $res->fetch_assoc()) {
    $colunas[] = (string) $linha['Field'];
}
$tem = static fn (string $c): bool => in_array($c, $colunas, true);

$tabelas = [];
$res = $mysqli->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()");
while ($linha = $res->fetch_assoc()) {
    $tabelas[] = (string) $linha['t'];
}
$temTabela = static fn (string $t): bool => in_array($t, $tabelas, true);

// --- leitura das OS --------------------------------------------------------
$campos = ['idOs', 'status', 'dataInicial', 'dataFinal', 'dataEntrega', 'faturado', 'lancamento',
    'descricaoProduto', 'defeito', 'observacoes', 'laudoTecnico', 'valorTotal'];
foreach (['entregue_em', 'entrega_legado', 'entrega_origem', 'status_legado_original', 'revisao_status_pendente'] as $opcional) {
    if ($tem($opcional)) {
        $campos[] = $opcional;
    }
}
$sql = 'SELECT ' . implode(', ', array_map(static fn ($c) => '`' . $c . '`', $campos)) . ' FROM os';
if ($ids !== null && $ids !== []) {
    $sql .= ' WHERE idOs IN (' . implode(',', $ids) . ')';
}
$sql .= ' ORDER BY idOs ASC';

$osLista = [];
$res = $mysqli->query($sql);
while ($linha = $res->fetch_assoc()) {
    $osLista[] = $linha;
}

// --- fatos auxiliares, todos por SELECT ------------------------------------
$qtdItens = static function (int $osId) use ($mysqli, $temTabela): array {
    $produtos = 0;
    $servicos = 0;
    if ($temTabela('produtos_os')) {
        $r = $mysqli->query('SELECT COUNT(*) AS c FROM produtos_os WHERE os_id = ' . $osId);
        $produtos = (int) ($r->fetch_assoc()['c'] ?? 0);
    }
    if ($temTabela('servicos_os')) {
        $r = $mysqli->query('SELECT COUNT(*) AS c FROM servicos_os WHERE os_id = ' . $osId);
        $servicos = (int) ($r->fetch_assoc()['c'] ?? 0);
    }

    return ['produtos' => $produtos, 'servicos' => $servicos];
};

$valorFaturado = static function (int $osId) use ($mysqli, $temTabela): float {
    if (! $temTabela('lancamentos')) {
        return 0.0;
    }
    $soma = 0.0;
    if ($temTabela('os') && $temTabela('lancamentos')) {
        $r = $mysqli->query('SELECT lancamento FROM os WHERE idOs = ' . $osId);
        $lanc = $r->fetch_assoc();
        $lancId = (int) ($lanc['lancamento'] ?? 0);
        if ($lancId > 0) {
            $r2 = $mysqli->query("SELECT valor, tipo, baixado FROM lancamentos WHERE idLancamentos = " . $lancId);
            $l = $r2->fetch_assoc();
            if ($l !== null) {
                $tipo = strtolower((string) ($l['tipo'] ?? ''));
                $baixado = (int) ($l['baixado'] ?? 0);
                if (($tipo === 'receita' || $tipo === '') && $baixado === 1) {
                    $soma += (float) ($l['valor'] ?? 0);
                }
            }
        }
    }

    return $soma;
};

// --- avaliação -------------------------------------------------------------
$itens = [];
$porCategoria = [];
$porStatus = [];
$compativeis = 0;
$incompativeis = 0;

foreach ($osLista as $os) {
    $osId = (int) $os['idOs'];
    $status = (string) ($os['status'] ?? '');
    $qtd = $qtdItens($osId);
    $faturamento = $valorFaturado($osId);

    $fatos = [
        'os_id' => $osId,
        'status' => $status,
        'dataInicial' => $os['dataInicial'] ?? null,
        'dataFinal' => $os['dataFinal'] ?? null,
        'dataEntrega' => $os['dataEntrega'] ?? null,
        'entregue_em' => $os['entregue_em'] ?? null,
        'entrega_legado' => $os['entrega_legado'] ?? null,
        'entrega_origem' => $os['entrega_origem'] ?? null,
        'faturado' => $os['faturado'] ?? null,
        'lancamento' => $os['lancamento'] ?? null,
        'faturamento_real' => $faturamento,
        'descricaoProduto' => $os['descricaoProduto'] ?? '',
        'defeito' => $os['defeito'] ?? '',
        'observacoes' => $os['observacoes'] ?? '',
        'laudoTecnico' => $os['laudoTecnico'] ?? '',
        'qtd_produtos' => $qtd['produtos'],
        'qtd_servicos' => $qtd['servicos'],
        'qtd_itens' => $qtd['produtos'] + $qtd['servicos'],
    ];

    $avaliacao = Os_status_legado_compatibilidade::avaliar($fatos);

    if ($avaliacao['compativel']) {
        $compativeis++;
    } else {
        $incompativeis++;
    }
    $porCategoria[$avaliacao['categoria']] = ($porCategoria[$avaliacao['categoria']] ?? 0) + 1;
    $porStatus[$status] = ($porStatus[$status] ?? 0) + 1;

    if ($somenteIncompativeis && $avaliacao['compativel']) {
        continue;
    }

    $itens[] = [
        'OS_ID' => $osId,
        'STATUS_ATUAL' => $status,
        'COMPATIVEL_COM_SETE_STATUS' => $avaliacao['compativel'] ? 'SIM' : 'NAO',
        'CATEGORIA' => $avaliacao['categoria'],
        'STATUS_PROPOSTO' => $avaliacao['status_proposto'] ?? '',
        'CONFIANCA' => $avaliacao['confianca'],
        'REQUER_REVISAO_MANUAL' => $avaliacao['requer_revisao_manual'] ? 'SIM' : 'NAO',
        'ACAO_PROPOSTA' => $avaliacao['acao_proposta'],
        'PERMITE_EDICAO_NORMAL' => $avaliacao['permite_edicao_normal'] ? 'SIM' : 'NAO',
        'PRESERVAR_STATUS_ORIGINAL' => $avaliacao['preservar_status_original'] ? 'SIM' : 'NAO',
        'EVIDENCIA' => $avaliacao['evidencia'],
        'LAUDO_TECNICO' => trim((string) ($os['laudoTecnico'] ?? '')),
        'OBSERVACOES' => trim((string) ($os['observacoes'] ?? '')),
        'DEFEITO' => trim((string) ($os['defeito'] ?? '')),
        'QTD_PRODUTOS' => $qtd['produtos'],
        'QTD_SERVICOS' => $qtd['servicos'],
        'FATURAMENTO_REAL' => number_format($faturamento, 2, '.', ''),
        'DATA_ENTREGA' => (string) ($os['dataEntrega'] ?? ''),
        'ENTREGUE_EM' => (string) ($os['entregue_em'] ?? ''),
        'STATUS_LEGADO_ORIGINAL' => (string) ($os['status_legado_original'] ?? ''),
        'REVISAO_STATUS_PENDENTE' => (string) ($os['revisao_status_pendente'] ?? 'coluna_ausente'),
    ];
}

ksort($porCategoria);
arsort($porStatus);

$relatorio = [
    'gerado_em' => gmdate('c'),
    'rotina' => 'inventario_status_legados_os.php',
    'missao' => 'KVM4_MAPOS_STAGING_FINAL_RESIDUAL_REMEDIATION',
    'unidade' => 'D — compatibilidade futura com dados LIVE',
    'ambiente_detectado' => $ambienteDetectado,
    'ambiente_alvo' => $envAlvo,
    'app_environment' => $appEnv,
    'app_baseurl' => $appUrl,
    'banco' => $dbName,
    'somente_leitura' => true,
    'escritas_executadas' => 0,
    'os_analisadas' => count($osLista),
    'compativeis' => $compativeis,
    'incompativeis' => $incompativeis,
    'por_categoria' => $porCategoria,
    'por_status' => $porStatus,
    'sete_status_operacionais' => defined('OS_STATUS_OPERACIONAIS_ORDEM') ? OS_STATUS_OPERACIONAIS_ORDEM : [],
    'ressalva' => 'Nenhuma classificação foi aplicada. Toda proposta exige confirmação humana e autorização nominal específica antes de qualquer escrita.',
    'itens' => $itens,
];

// --- saídas ----------------------------------------------------------------
$json = json_encode($relatorio, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
if ($saida !== null) {
    file_put_contents($saida, $json . "\n");
    echo "INVENTARIO_JSON={$saida}\n";
}
$colunasSaida = ['OS_ID', 'STATUS_ATUAL', 'COMPATIVEL_COM_SETE_STATUS', 'CATEGORIA', 'STATUS_PROPOSTO',
    'CONFIANCA', 'REQUER_REVISAO_MANUAL', 'ACAO_PROPOSTA', 'PERMITE_EDICAO_NORMAL',
    'PRESERVAR_STATUS_ORIGINAL', 'EVIDENCIA', 'LAUDO_TECNICO', 'OBSERVACOES', 'DEFEITO',
    'QTD_PRODUTOS', 'QTD_SERVICOS', 'FATURAMENTO_REAL', 'DATA_ENTREGA', 'ENTREGUE_EM',
    'STATUS_LEGADO_ORIGINAL', 'REVISAO_STATUS_PENDENTE'];
$linhas = [implode("\t", $colunasSaida)];
foreach ($itens as $item) {
    $linha = [];
    foreach ($colunasSaida as $c) {
        $linha[] = str_replace(["\t", "\n", "\r"], ' ', (string) ($item[$c] ?? ''));
    }
    $linhas[] = implode("\t", $linha);
}
$conteudoTsv = implode("\n", $linhas) . "\n";
if ($tsv !== null) {
    file_put_contents($tsv, $conteudoTsv);
    echo "INVENTARIO_TSV={$tsv}\n";
}
if ($csv !== null) {
    // $escape explícito: no PHP 8.5 o padrão de fputcsv() muda e a omissão gera
    // depreciação. Vazio desativa o escape proprietário, que é o correto para CSV.
    $manip = fopen($csv, 'w');
    fputcsv($manip, $colunasSaida, ',', '"', '');
    foreach ($itens as $item) {
        $linha = [];
        foreach ($colunasSaida as $c) {
            $linha[] = (string) ($item[$c] ?? '');
        }
        fputcsv($manip, $linha, ',', '"', '');
    }
    fclose($manip);
    echo "INVENTARIO_CSV={$csv}\n";
}

// --- resumo no console -----------------------------------------------------
echo "\n=== INVENTÁRIO DE COMPATIBILIDADE DE STATUS (SOMENTE-LEITURA) ===\n";
echo "AMBIENTE={$ambienteDetectado} (alvo {$envAlvo})\n";
echo "BANCO={$dbName}\n";
echo "SOMENTE_LEITURA=SIM\n";
echo "ESCRITAS_EXECUTADAS=0\n";
echo "OS_ANALISADAS=" . count($osLista) . "\n";
echo "COMPATIVEIS={$compativeis}\n";
echo "INCOMPATIVEIS={$incompativeis}\n";
echo "\n--- por status atual ---\n";
foreach ($porStatus as $s => $t) {
    printf("%-20s %d\n", $s === '' ? '(vazio)' : $s, $t);
}
echo "\n--- por categoria ---\n";
foreach ($porCategoria as $c => $t) {
    printf("%-24s %d\n", $c, $t);
}
echo "\n--- OS incompatíveis (detalhe) ---\n";
$mostrou = 0;
foreach ($itens as $item) {
    if ($item['COMPATIVEL_COM_SETE_STATUS'] === 'SIM') {
        continue;
    }
    $mostrou++;
    printf("OS %-6s status=%-14s categoria=%-18s proposto=%-16s confianca=%-11s revisao=%s\n         %s\n",
        $item['OS_ID'], $item['STATUS_ATUAL'], $item['CATEGORIA'],
        $item['STATUS_PROPOSTO'] === '' ? '(nenhum)' : $item['STATUS_PROPOSTO'],
        $item['CONFIANCA'], $item['REQUER_REVISAO_MANUAL'], $item['EVIDENCIA']);
}
if ($mostrou === 0) {
    echo "Nenhuma OS com status incompatível nesta base.\n";
}
echo "\nNENHUMA CLASSIFICACAO FOI APLICADA.\n";
echo "FIM\n";
$mysqli->close();
exit(0);
