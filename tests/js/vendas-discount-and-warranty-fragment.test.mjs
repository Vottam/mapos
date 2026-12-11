import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const root = new URL('../../', import.meta.url);
const viewFiles = [
    'application/views/vendas/imprimirVenda.php',
    'application/views/vendas/imprimirVendaOrcamento.php',
    'application/views/vendas/imprimirVendaTermica.php',
    'application/views/vendas/visualizarVenda.php',
];

test('as quatro views exibem o desconto como subtotal menos total final', async () => {
    for (const file of viewFiles) {
        const source = await readFile(new URL(file, root), 'utf8');
        assert.match(source, /\$totalProdutos\s*-\s*\$result->valor_desconto/, file);
        assert.doesNotMatch(source, /\$result->valor_desconto\s*-\s*\$totalProdutos/, file);
    }
});

test('oráculo do desconto é positivo, zero ou total conforme o preço final', () => {
    const displayedDiscount = (subtotal, totalFinal) => subtotal - totalFinal;
    assert.equal(displayedDiscount(100, 90), 10);
    assert.equal(displayedDiscount(100, 100), 0);
    assert.equal(displayedDiscount(100, 0), 100);
});

test('Smart Save preserva imports e reaplica fragmento somente após sucesso', async () => {
    const source = await readFile(new URL('assets/js/modules/vendas/tela.js', root), 'utf8');
    assert.match(source, /import iniciarOsTela, \{ aplicarTrechos, textoSemHtml \}/);
    const success = source.indexOf('if (resposta?.result !== true)');
    const apply = source.indexOf('aplicarTrechos(raiz, { garantias: resposta.html.garantias })');
    const returnResponse = source.indexOf('return resposta;', apply);
    assert.ok(success >= 0, 'fluxo de sucesso do Smart Save deve existir');
    assert.ok(apply > success, 'fragmento é refeito após confirmação de resposta.result');
    assert.ok(returnResponse > apply, 'a resposta só retorna depois de reaplicar o fragmento');
    assert.match(source, /const garantias = new GarantiasPendentes/);
    assert.match(source, /await post\(meta\.form\.action/);
});
