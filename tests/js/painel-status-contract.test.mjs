import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const read = (path) => fs.readFile(resolve(root, path), 'utf8');

test('dashboard unifica cartões, gráfico e abas no universo de OS operacionais, sem janela mensal', async () => {
    const helper = await read('application/helpers/painel_helper.php');
    const controller = await read('application/controllers/Mapos.php');
    const model = await read('application/models/Mapos_model.php');
    assert.match(helper, /define\('PAINEL_OS_ABAS', PAINEL_OS_ANDAMENTO\)/);
    assert.match(controller, /osResumoPorStatus\(null, null, PAINEL_OS_ANDAMENTO\)/);
    assert.match(controller, /osParaPainel\(\[\$status\], 8\)/);
    assert.match(model, /where_in\('os\.status', \$statusAtivos\)/);
    assert.match(model, /order_by\('os\.dataFinal IS NULL'/);
});

test('endpoint de gráfico aplica o mesmo contrato e carrega o helper', async () => {
    const controller = await read('application/controllers/Mapos.php');
    const start = controller.indexOf('public function painelGraficoOs()');
    const end = controller.indexOf('\n    /**', start + 20);
    const method = controller.slice(start, end > start ? end : undefined);
    assert.match(method, /load->helper\('painel'\)/);
    assert.match(method, /osResumoPorStatus\(null, null, PAINEL_OS_ANDAMENTO\)/);
});

test('vendas detalhadas representam os status pendentes do cartão sem estados finais', async () => {
    const helper = await read('application/helpers/painel_helper.php');
    const controller = await read('application/controllers/Mapos.php');
    assert.match(helper, /define\('PAINEL_VENDAS_ABAS', PAINEL_VENDAS_ABERTAS\)/);
    assert.match(helper, /define\('PAINEL_VENDAS_ABERTAS', \['Orçamento', 'Negociação', 'Aberto', 'Aprovado', 'Em Andamento', 'Aguardando Peças'\]\)/);
    assert.match(controller, /vendasParaPainel\(\[\$status\], 8\)/);
    assert.doesNotMatch(helper.match(/define\('PAINEL_VENDAS_ABERTAS'.*?\);/s)?.[0] ?? '', /Finalizado|Faturado|Cancelado/);
});

test('widgets históricos permanecem separados do filtro operacional', async () => {
    const controller = await read('application/controllers/Mapos.php');
    const model = await read('application/models/Mapos_model.php');
    assert.match(controller, /painelBalanco\(\$this->financeiro_model->balancoAnual/);
    assert.match(controller, /dataFinal/);
    assert.match(controller, /produtosEstoqueBaixo\(8\)/);
    assert.match(model, /function calendario\(\$start, \$end/);
    assert.match(model, /function produtosEstoqueBaixo\(int \$limite\)/);
});
