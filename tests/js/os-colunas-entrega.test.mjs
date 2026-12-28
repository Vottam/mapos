import { test } from 'node:test';
import assert from 'node:assert/strict';
import iniciar, { DEFAULT_VISIBLE, normalizarSelecao } from '../../assets/js/modules/os/colunas.js';

function criarAmbienteStorage(inicial = {}) {
    const store = new Map(Object.entries(inicial));
    globalThis.localStorage = {
        getItem: (k) => (store.has(k) ? store.get(k) : null),
        setItem: (k, v) => store.set(k, String(v)),
        removeItem: (k) => store.delete(k),
    };
    return store;
}

function criarRaizFake({ ids, padrao, novas, chave }) {
    const classes = new Set();
    const statusEl = { textContent: '' };
    const toggleAttrs = new Map();
    const checkboxes = ids.map((id) => ({
        id: `os-coluna-${id}`,
        disabled: id === 'idOs' || id === 'acoes',
        dataset: { osColuna: id },
        checked: padrao.includes(id),
    }));
    const raiz = {
        dataset: {
            osColunaIds: JSON.stringify(ids),
            osColunasPadrao: JSON.stringify(padrao),
            osColunasNovas: JSON.stringify(novas),
            osStorageKey: chave,
        },
        querySelector(sel) {
            if (sel === '.os-listagem-tabela table') return { rows: [{ cells: ids.map(() => ({})) }], tHead: { rows: [{ cells: ids.map(() => ({})) }] }, tBodies: [{ rows: [{ cells: ids.map(() => ({})) }] }] };
            if (sel === '[data-os-colunas]') return seletorEl;
            if (sel === '[data-os-colunas-status]') return statusEl;
            if (sel === '[data-os-restaurar]') return null;
            return null;
        },
        querySelectorAll(sel) {
            if (sel === 'input[data-os-coluna]') return checkboxes;
            return [];
        },
        classList: {
            toggle(c, v) { if (v) classes.add(c); else classes.delete(c); }
        }
    };
    const seletorEl = {
        addEventListener() {},
        querySelector(sel) {
            if (sel === '[data-os-colunas-toggle]') return {
                addEventListener() {},
                setAttribute(k, v) { toggleAttrs.set(k, v); },
                querySelector() { return null; },
            };
            if (sel === '.os-colunas-painel') return { hidden: true };
            return null;
        },
    };
    return { raiz, checkboxes };
}

test('T33: DEFAULT_VISIBLE inclui entrega imediatamente antes de acoes', () => {
    const idxStatus = DEFAULT_VISIBLE.indexOf('status');
    const idxEntrega = DEFAULT_VISIBLE.indexOf('entrega');
    const idxAcoes = DEFAULT_VISIBLE.indexOf('acoes');
    assert.ok(idxStatus >= 0 && idxEntrega === idxStatus + 1 && idxAcoes === idxEntrega + 1);
});

test('T34: preferência prévia do usuário é preservada e nova coluna entrega é ativada sem zerar personalização', () => {
    const ids = ['idOs', 'cliente', 'tipo', 'marca', 'modelo', 'data_inicial', 'data_prometida', 'vencimento_garantia', 'valor_total', 'vt_faturado', 'valor_liquido', 'status', 'entrega', 'acoes'];
    const padrao = ['idOs', 'cliente', 'tipo', 'marca', 'modelo', 'data_inicial', 'data_prometida', 'vencimento_garantia', 'valor_total', 'vt_faturado', 'valor_liquido', 'status', 'entrega', 'acoes'];
    const chave = 'mapos:v5:os:listagem:colunas:v2';
    // Usuário já havia personalizado antes: ocultou 'marca' e exibiu 'valor_com_desconto' (ou ocultou 'tipo')
    criarAmbienteStorage({ [chave]: JSON.stringify(['idOs', 'cliente', 'modelo', 'status', 'acoes']) });
    const { raiz, checkboxes } = criarRaizFake({ ids, padrao, novas: ['entrega'], chave });
    const docFake = { addEventListener() {} };
    globalThis.document = docFake;
    iniciar(raiz);

    const marcadas = checkboxes.filter((c) => c.checked).map((c) => c.dataset.osColuna);
    assert.deepEqual(marcadas, ['idOs', 'cliente', 'modelo', 'status', 'entrega', 'acoes']);
    assert.equal(marcadas.includes('tipo'), false, 'Preferência prévia do usuário (ocultar tipo) foi preservada');
    assert.equal(marcadas.includes('entrega'), true, 'Nova coluna entrega foi ativada por padrão');
});
