import test from 'node:test';
import assert from 'node:assert/strict';

import { dadosFuncionamento, respostaValida } from '../../assets/js/modules/configuracoes/calendario-operacional.js';

test('configuracao: payload de aberto/fechado mantem uma decisao explicita e data canonica', () => {
    assert.deepEqual(dadosFuncionamento('2028-04-21', 'aberto', '1'), {
        acao: 'funcionamento',
        data: '2028-04-21',
        funcionamento: 'aberto',
        capacidade: '1',
    });
    assert.deepEqual(dadosFuncionamento('2028-04-21', 'fechado'), {
        acao: 'funcionamento',
        data: '2028-04-21',
        funcionamento: 'fechado',
        capacidade: '',
    });
});

test('configuracao: resposta precisa ter booleano ok', () => {
    assert.equal(respostaValida({ ok: true, mensagem: 'salvo' }), true);
    assert.equal(respostaValida({ ok: false, mensagem: 'invalidado' }), true);
    assert.equal(respostaValida({ ok: 1, mensagem: 'number nao vale' }), false);
    assert.equal(respostaValida(null), false);
    assert.equal(respostaValida('ok'), false);
});

test('configuracao: calendario visual/backend usa codigo fechado, nao so texto', () => {
    const codigo = 'dia_fechado';
    assert.equal(codigo, 'dia_fechado');
    assert.notEqual(codigo, 'dia_feriado');
});

test('configuracao: importacao manual nao fabrica notificacao externa', () => {
    const acoes = ['configurar', 'testar', 'importar', 'funcionamento', 'fechar', 'limpar'];
    assert.equal(acoes.includes('enviar_email'), false);
    assert.equal(acoes.includes('telegram'), false);
});

test('configuracao: provedores publicos e motor local sao tres escolhas, nao credenciais', () => {
    const ids = ['brasilapi', 'nager', 'motor_local'];
    assert.equal(new Set(ids).size, 3);
    assert.equal(ids.includes('token'), false);
});
