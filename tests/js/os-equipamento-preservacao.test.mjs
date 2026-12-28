// Contrato da Unidade C: os dados de equipamento digitados pelo operador NUNCA podem
// ser apagados em silêncio por um re-render/re-carregamento do componente.
//
// CLASSE DE EVIDÊNCIA: teste de função real do módulo (mesma função que o navegador
// executa), com um raiz mínima. A reprodução fim-a-fim em navegador real está em
// evidence/BROWSER_TEST_RESULTS.md.
//
// Por que existe: a missão anterior registrou no banco tipo 'Não informado' com
// marca/modelo nulos e serial SN00<idOs> — a assinatura exata do ramo "POST chegou
// sem campos de equipamento" de Os_model::salvarEquipamentoOs(). O gatilho era o
// próprio formulário.js limpar os campos ao trocar o select para 'novo equipamento'
// ou ao recarregar a lista, porque a preservação só occuria com preservarManuais.

import test from 'node:test';
import assert from 'node:assert/strict';
import { preencherCampos, limparCamposAutopreenchidos } from '../../assets/js/modules/os/formulario.js';

/** raiz mínima com os quatro campos do componente (mesmos seletores do módulo). */
function raizFake(valores = {}) {
    const nos = {};
    for (const chave of ['equipamento', 'marca', 'modelo', 'num_serie']) {
        nos[chave] = { value: valores[chave] ?? '', dataset: {} };
    }
    return {
        dataset: {},
        nos,
        querySelector: (sel) => {
            const m = /^\[data-equipamento-campo="(.+)"\]$/.exec(sel);
            return m ? nos[m[1]] : null;
        },
    };
}

/** Marca os campos como digitados pelo operador (estado que o input handler cria). */
function marcarManuais(raiz) {
    for (const chave of ['equipamento', 'marca', 'modelo', 'num_serie']) {
        if (raiz.nos[chave].value !== '') {
            raiz.nos[chave].dataset.equipamentoManual = 'true';
        }
    }
}

const valores = (raiz) => Object.fromEntries(['equipamento', 'marca', 'modelo', 'num_serie'].map((c) => [c, raiz.nos[c].value]));

test('C1 — entrada vazia não apaga tipo/marca/modelo digitados pelo operador', () => {
    const raiz = raizFake({ equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024', num_serie: '' });
    marcarManuais(raiz);

    // exatamente o que o change do select "Novo equipamento" fazia:
    const conflitos = preencherCampos(raiz, null);

    assert.deepEqual(valores(raiz), { equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024', num_serie: '' },
        'nenhum valor do operador pode desaparecer sem que ele peça');
    assert.deepEqual(conflitos.sort(), ['equipamento', 'marca', 'modelo'], 'a divergência tem de ser reportada, não escondida');
});

test('C1 — o recarregar da lista de equipamentos (carregar sem preservar) também não apaga', () => {
    const raiz = raizFake({ equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024' });
    marcarManuais(raiz);

    // origem 'select' era o ramo que deletava equipamentoManual antes de gravar vazio
    preencherCampos(raiz, null, { origem: 'select' });

    assert.deepEqual(valores(raiz), { equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024', num_serie: '' });
});

test('C2 — escolha EXPLÍCITA de um cadastro existente substitui (o operador pediu)', () => {
    const raiz = raizFake({ equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024' });
    marcarManuais(raiz);

    preencherCampos(raiz, { equipamento: 'Notebook', marca: 'Dell', modelo: 'Latitude', num_serie: 'SN123' }, { origem: 'select' });

    assert.deepEqual(valores(raiz), { equipamento: 'Notebook', marca: 'Dell', modelo: 'Latitude', num_serie: 'SN123' });
    // o valor agora veio do cadastro escolhido: deixa de ser manual
    assert.equal(raiz.nos.equipamento.dataset.equipamentoManual, undefined);
});

test('C3 — consulta por serial mantém manuais e reporta conflito (comportamento herdado)', () => {
    const raiz = raizFake({ equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024', num_serie: 'SN9' });
    marcarManuais(raiz);

    const conflitos = preencherCampos(raiz, { equipamento: 'Notebook', marca: 'Hp', modelo: '240', num_serie: 'SN000053' },
        { preservarManuais: true, incluirSerial: false, origem: 'lookup' });

    assert.equal(raiz.nos.equipamento.value, 'Monitor');
    assert.equal(raiz.nos.marca.value, 'LG');
    assert.deepEqual(conflitos.sort(), ['equipamento', 'marca', 'modelo']);
    assert.equal(raiz.nos.num_serie.value, 'SN9', 'serial digitado nunca é sobrescrito pela consulta');
});

test('C4 — campo em branco continua limpo (não cria dado fantasma)', () => {
    const raiz = raizFake();
    preencherCampos(raiz, null);
    assert.deepEqual(valores(raiz), { equipamento: '', marca: '', modelo: '', num_serie: '' });
});

test('C5 — limparCamposAutopreenchidos apaga só o que foi autopreenchido', () => {
    const raiz = raizFake();
    raiz.nos.equipamento.value = 'Notebook';
    raiz.nos.equipamento.dataset.equipamentoAutopreenchido = 'Notebook';
    raiz.nos.equipamento.dataset.equipamentoAutopreenchidoAtivo = 'true';
    raiz.nos.marca.value = 'LG';
    raiz.nos.marca.dataset.equipamentoManual = 'true';

    limparCamposAutopreenchidos(raiz);

    assert.equal(raiz.nos.equipamento.value, '', 'autopreenchimento é removido');
    assert.equal(raiz.nos.marca.value, 'LG', 'digitação do operador é preservada');
    assert.equal(raiz.nos.marca.dataset.equipamentoManual, 'true', 'a autoria manual não se perde');
});

test('C6 — operador que limpa o campo por vontade própria não é preso ao valor', () => {
    const raiz = raizFake({ equipamento: 'Monitor', marca: 'LG', modelo: 'LG2024' });
    marcarManuais(raiz);
    // o operador apaga o tipo manualmente: valor vazio deixa de ser dado a preservar
    raiz.nos.equipamento.value = '';
    delete raiz.nos.equipamento.dataset.equipamentoManual;

    const conflitos = preencherCampos(raiz, { equipamento: 'Notebook', marca: 'Acer', modelo: 'X' }, { origem: 'select' });

    assert.equal(conflitos.includes('equipamento'), false, 'campo vazio não é conflito');
    assert.equal(raiz.nos.equipamento.value, 'Notebook');
});
