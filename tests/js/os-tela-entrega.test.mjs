import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ACOES_COM_TRECHOS } from '../../assets/js/modules/os/tela.js';

test('ACOES_COM_TRECHOS inclui entrega explícita e correção de entrega legada (OPS-04)', () => {
    assert.ok(ACOES_COM_TRECHOS.includes('entregar'));
    assert.ok(ACOES_COM_TRECHOS.includes('corrigir-entrega-legada'));
});
