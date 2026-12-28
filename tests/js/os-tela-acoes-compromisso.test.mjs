// Contrato das ações AJAX da tela da OS.
//
// Renegociar prazo e registrar tentativa respondem com trechos HTML. Se a lista
// de ações que esperam trechos perder uma delas, a tela mostraria sucesso sem
// atualizar o prazo (ou recarregaria indevidamente). Este teste trava o contrato.

import test from 'node:test';
import assert from 'node:assert/strict';
import { ACOES_COM_TRECHOS } from '../../assets/js/modules/os/tela.js';

test('ações de compromisso esperam trechos do servidor', () => {
    assert.ok(Array.isArray(ACOES_COM_TRECHOS));
    assert.ok(ACOES_COM_TRECHOS.includes('renegociar'));
    assert.ok(ACOES_COM_TRECHOS.includes('tentativa'));
    // correção administrativa devolve o histórico novo; sem esta entrada a tela
    // fecharia o modal sem recarregar quando o trecho não se aplica à aba atual
    assert.ok(ACOES_COM_TRECHOS.includes('correcao'));
});

test('ações antigas permanecem no contrato (não-regressão)', () => {
    for (const acao of ['produto', 'servico', 'anexo', 'anotacao', 'desconto', 'desconto-item']) {
        assert.ok(ACOES_COM_TRECHOS.includes(acao), acao);
    }
});
