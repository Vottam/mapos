<?php
/**
 * Teste real (SQL real, sem mocks) do schema e da regra de garantia por item.
 *
 * Referência: MAPOS_531 (item warranties) / KVM4_MAPOS_STAGING_533_BLOCKER_REMEDIATION.
 *
 * Uso:
 *   DB_HOST=... DB_USER=... DB_PASS=... DB_NAME=... [READ_ONLY=1] php garantia-real-test.php
 *
 * As quatro variáveis DB_* são obrigatórias e devem vir de fonte protegida
 * (nenhuma credencial é embutida aqui). READ_ONLY=1 pula as escritas sintéticas,
 * permitindo executar contra uma base operacional sem efeito colateral.
 *
 * Objetivo original preservado, com expectativas sustentáveis:
 *  1. efeitos estruturais da migration 20261115000000 verificados no
 *     information_schema (coluna, tipo, nullability, DEFAULT do catálogo);
 *  2. o ledger é lido com a SEMÂNTICA DO FRAMEWORK: CI_Migration::_get_version()
 *     lê uma única linha de `migrations` e _update_version() faz UPDATE sem
 *     WHERE — o ledger registra a versão efetiva, não histórico por versão.
 *     A asserção é sobre a versão efetiva, não "existe linha da versão X";
 *  3. snapshots históricos permanecem NULL e valores preenchidos são válidos;
 *  4. campos legados de garantia intactos;
 *  5. funções puras de validação/rótulo/aviso do helper;
 *  6. CRUD real com fixtures identificáveis (FIXTURE-533-) auto-limpas,
 *     inclusive em falha (finally);
 *  7. dados preexistentes preservados: contagens ANTES/DEPOIS dinâmicas
 *     (contagens históricas fixas de outro snapshot não são invariantes e
 *     causavam falsos FAIL — corrigido nesta missão).
 */

define('BASEPATH', __DIR__ . '/../../');
require_once BASEPATH . 'application/helpers/garantia_helper.php';

$dbHost = getenv('DB_HOST');
$dbUser = getenv('DB_USER');
$dbPass = getenv('DB_PASS');
$dbName = getenv('DB_NAME');
if ($dbHost === false || $dbUser === false || $dbPass === false || $dbName === false) {
    fwrite(STDERR, 'DB_HOST, DB_USER, DB_PASS e DB_NAME devem vir de uma fonte protegida.' . PHP_EOL);
    exit(2);
}
$readOnly = getenv('READ_ONLY') === '1';

$db = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($db->connect_errno) { fwrite(STDERR, 'CONNECT_FAIL ' . $db->connect_error . PHP_EOL); exit(2); }
$db->set_charset('utf8mb4');

$PASS = 0; $FAIL = 0; $falhas = [];
function chk($nome, $cond) { global $PASS, $FAIL, $falhas; if ($cond) { $PASS++; echo "PASS  $nome\n"; } else { $FAIL++; $falhas[] = $nome; echo "FAIL  $nome\n"; } }
function q($sql) { global $db; $r = $db->query($sql); if (!$r) { return null; } return $r->fetch_assoc() ?: null; }
function coluna($tabela, $coluna)
{
    global $db, $dbName;
    $s = $db->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $t = $tabela; $c = $coluna;
    $s->bind_param('sss', $dbName, $t, $c);
    $s->execute();
    $r = $s->get_result();
    return $r->num_rows ? $r->fetch_assoc() : null;
}

echo "== 1. SCHEMA EFETIVO DA MIGRATION 20261115000000 ==\n";
$esperadas = [
    ['produtos', 'garantia_dias', 'int', 'NO', '90'],
    ['servicos', 'garantia_dias', 'int', 'NO', '90'],
    ['itens_de_vendas', 'garantia_dias_snapshot', 'int', 'YES', null],
    ['produtos_os', 'garantia_dias_snapshot', 'int', 'YES', null],
    ['servicos_os', 'garantia_dias_snapshot', 'int', 'YES', null],
    ['vendas', 'garantia_modelo', 'varchar', 'YES', null],
    ['os', 'garantia_modelo', 'varchar', 'YES', null],
];
foreach ($esperadas as [$t, $c, $tipo, $nullable, $default]) {
    $info = coluna($t, $c);
    $ok = $info !== null
        && stripos($info['COLUMN_TYPE'], $tipo) === 0
        && strcasecmp($info['IS_NULLABLE'], $nullable) === 0
        && ($default === null ? $info['COLUMN_DEFAULT'] === null : (string) $info['COLUMN_DEFAULT'] === $default);
    chk("schema $t.$c", $ok);
}
$vm = coluna('vendas', 'garantia_modelo');
chk('vendas.garantia_modelo é varchar(16)', $vm !== null && (int) $vm['CHARACTER_MAXIMUM_LENGTH'] === 16);

echo "\n== 2. LEDGER COM A SEMÂNTICA DO FRAMEWORK (CI3) ==\n";
$linhas = [];
$r = $db->query('SELECT version FROM migrations');
if ($r) { while ($row = $r->fetch_assoc()) { $linhas[] = (int) $row['version']; } }
$efetiva = $linhas ? $linhas[0] : 0;
chk('versão efetiva do ledger >= 20261115000000', $efetiva >= 20261115000000);
chk('versão efetiva do ledger >= 20261119000000 (máxima local)', $efetiva >= 20261119000000);
chk('ledger com no máximo uma linha por versão efetiva após reconciliação', count($linhas) === 1);

echo "\n== 3. SNAPSHOT HISTÓRICO NÃO DESTRÓITIVO ==\n";
foreach (['itens_de_vendas', 'produtos_os', 'servicos_os'] as $t) {
    $total = (int) (q("SELECT COUNT(*) c FROM $t")['c'] ?? -1);
    $validos = (int) (q("SELECT COUNT(*) c FROM $t WHERE garantia_dias_snapshot BETWEEN 0 AND 4294967295")['c'] ?? -1);
    $nullCount = (int) (q("SELECT COUNT(*) c FROM $t WHERE garantia_dias_snapshot IS NULL")['c'] ?? -1);
    chk("$t: cada linha tem snapshot NULL ou valor válido", ($validos + $nullCount) === $total);
}
foreach (['vendas', 'os'] as $t) {
    $total = (int) (q("SELECT COUNT(*) c FROM $t")['c'] ?? -1);
    $comModelo = (int) (q("SELECT COUNT(*) c FROM $t WHERE garantia_modelo IS NOT NULL AND garantia_modelo <> ''")['c'] ?? -1);
    $semModelo = (int) (q("SELECT COUNT(*) c FROM $t WHERE garantia_modelo IS NULL")['c'] ?? -1);
    chk("$t: garantia_modelo é NULL ou texto não vazio", ($comModelo + $semModelo) === $total);
}

echo "\n== 4. CAMPOS LEGADOS INTACTOS ==\n";
chk('vendas.garantia existe', coluna('vendas', 'garantia') !== null);
chk('os.garantia existe', coluna('os', 'garantia') !== null);
chk('os.garantias_id existe', coluna('os', 'garantias_id') !== null);
chk('tabela garantias existe', q('SELECT COUNT(*) c FROM garantias') !== null);

echo "\n== 5. VALIDACAO DE ENTRADA (funções puras) ==\n";
chk('0 aceito', garantiaDiasValido('0') === true);
chk('30 aceito', garantiaDiasValido('30') === true);
chk('90 aceito', garantiaDiasValido('90') === true);
chk('180 aceito', garantiaDiasValido('180') === true);
chk('365 aceito', garantiaDiasValido('365') === true);
chk('1095 aceito', garantiaDiasValido('1095') === true);
chk('-1 rejeitado', garantiaDiasValido('-1') === false);
chk('30.5 rejeitado', garantiaDiasValido('30.5') === false);
chk('abc rejeitado', garantiaDiasValido('abc') === false);
chk('4294967296 rejeitado', garantiaDiasValido('4294967296') === false);
chk('4294967295 aceito', garantiaDiasValido('4294967295') === true);
chk('snapshot 0 = 0', garantiaSnapshotDoCatalogo((object) ['garantia_dias' => 0]) === ['garantia_dias_snapshot' => 0]);
chk('snapshot 365 = 365', garantiaSnapshotDoCatalogo((object) ['garantia_dias' => 365]) === ['garantia_dias_snapshot' => 365]);
chk('snapshot invalido null', garantiaSnapshotDoCatalogo((object) ['garantia_dias' => -1]) === null);
chk('rotulo 365 = 365 dias', garantiaRotuloItem((object) ['garantia_dias_snapshot' => 365]) === '365 dias');
chk('rotulo null = nao informado', garantiaRotuloItem((object) ['garantia_dias_snapshot' => null]) === 'Não informado');
chk('aviso zero objetivo', garantiaAvisoZero() === 'Prazo informado: 0 dias.');
chk('aviso legal removido por decisão do fork (7552f336)', !function_exists('garantiaAvisoLegal'));

if ($readOnly) {
    echo "\nREAD_ONLY=1: escritas sintéticas puladas.\n";
    echo "\nRESULTADO\n";
    printf("PASS=%d FAIL=%d\n", $PASS, $FAIL);
    foreach ($falhas as $f) { echo "FAILED: $f\n"; }
    exit($FAIL === 0 ? 0 : 1);
}

echo "\n== 6. CRUD REAL (fixtures FIXTURE-533-, auto-limpas) ==\n";
$baseline = [];
foreach (['produtos', 'servicos', 'vendas', 'os', 'itens_de_vendas', 'produtos_os', 'servicos_os', 'lancamentos', 'clientes'] as $t) {
    $baseline[$t] = (int) (q("SELECT COUNT(*) c FROM $t")['c'] ?? -1);
}

$prefixo = 'FIXTURE-533-';
$prodId = 0; $prodDefault = 0; $servId = 0; $itemId = 0;
try {
    $db->query("INSERT INTO produtos (codDeBarra, descricao, unidade, precoCompra, precoVenda, estoque, estoqueMinimo, saida, entrada, garantia_dias)
                VALUES ('{$prefixo}P1', 'Produto garantia 30', 'UN', 100, 150, 10, 0, 1, 1, 30)");
    $prodId = (int) $db->insert_id;
    chk('INSERT produto com prazo 30', $prodId > 0);
    chk('produto preserva prazo 30', (int) (q("SELECT garantia_dias d FROM produtos WHERE idProdutos = $prodId")['d'] ?? -1) === 30);

    $db->query("INSERT INTO produtos (codDeBarra, descricao, unidade, precoCompra, precoVenda, estoque, estoqueMinimo, saida, entrada)
                VALUES ('{$prefixo}P2', 'Produto sem prazo informado', 'UN', 10, 20, 5, 0, 1, 1)");
    $prodDefault = (int) $db->insert_id;
    chk('produto sem prazo herda DEFAULT 90 do catálogo',
        (int) (q("SELECT garantia_dias d FROM produtos WHERE idProdutos = $prodDefault")['d'] ?? -1) === 90);
    $db->query("UPDATE produtos SET garantia_dias = 0 WHERE idProdutos = $prodDefault");
    chk('UPDATE produto para 0', (int) (q("SELECT garantia_dias d FROM produtos WHERE idProdutos = $prodDefault")['d'] ?? -1) === 0);

    $db->query("INSERT INTO servicos (nome, preco, garantia_dias) VALUES ('{$prefixo}S1', 80, 90)");
    $servId = (int) $db->insert_id;
    chk('INSERT servico 90', $servId > 0);

    $venda = q('SELECT idVendas id FROM vendas ORDER BY idVendas ASC LIMIT 1');
    if ($venda !== null && $prodId > 0) {
        $idVenda = (int) $venda['id'];
        $db->query("INSERT INTO itens_de_vendas (vendas_id, produtos_id, quantidade, preco, desconto, garantia_dias_snapshot)
                    VALUES ($idVenda, $prodId, 1, 150.00, 0.00, NULL)");
        $itemId = (int) $db->insert_id;
        chk('item aceita snapshot NULL (compatibilidade histórica)', $itemId > 0);

        $itemId2 = 0;
        $db->query("INSERT INTO itens_de_vendas (vendas_id, produtos_id, quantidade, preco, desconto, garantia_dias_snapshot)
                    VALUES ($idVenda, $prodId, 1, 150.00, 0.00, 30)");
        $itemId2 = (int) $db->insert_id;
        $rec = $itemId2 > 0 ? q("SELECT garantia_dias_snapshot s FROM itens_de_vendas WHERE idItens = $itemId2") : null;
        chk('item persiste snapshot 30', $itemId2 > 0 && (int) ($rec['s'] ?? -1) === 30);
        if ($itemId2 > 0) { $db->query("DELETE FROM itens_de_vendas WHERE idItens = $itemId2"); }
    } else {
        chk('venda de referência existe para fixture de item', $venda !== null && $prodId > 0);
    }
} finally {
    if ($itemId > 0) { $db->query("DELETE FROM itens_de_vendas WHERE idItens = $itemId"); }
    if ($prodId > 0) { $db->query("DELETE FROM produtos WHERE idProdutos = $prodId"); }
    if ($prodDefault > 0) { $db->query("DELETE FROM produtos WHERE idProdutos = $prodDefault"); }
    if ($servId > 0) { $db->query("DELETE FROM servicos WHERE idServicos = $servId"); }
}
chk('nenhuma sobra de produtos fixture', (int) (q("SELECT COUNT(*) c FROM produtos WHERE codDeBarra LIKE '{$prefixo}%'")['c'] ?? -1) === 0);
chk('nenhuma sobra de servicos fixture', (int) (q("SELECT COUNT(*) c FROM servicos WHERE nome LIKE '{$prefixo}%'")['c'] ?? -1) === 0);
chk('nenhuma sobra de itens fixture', (int) (q("SELECT COUNT(*) c FROM itens_de_vendas WHERE produtos_id IN ($prodId, $prodDefault)")['c'] ?? -1) === 0);

echo "\n== 7. DADOS PREEXISTENTES PRESERVADOS ==\n";
foreach ($baseline as $t => $n) {
    $now = (int) (q("SELECT COUNT(*) c FROM $t")['c'] ?? -1);
    chk("$t contagem inalterada ($n)", $now === $n);
}

echo "\nRESULTADO\n";
printf("PASS=%d FAIL=%d\n", $PASS, $FAIL);
foreach ($falhas as $f) { echo "FAILED: $f\n"; }
exit($FAIL === 0 ? 0 : 1);
