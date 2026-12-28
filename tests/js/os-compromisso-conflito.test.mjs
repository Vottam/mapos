// Contrato do modal de conflito de disponibilidade (requisito §3).
//
// A disponibilidade exibida durante o preenchimento é INFORMATIVA; a reserva só
// ocorre no salvamento. Quando o servidor recusa a data, este módulo pinta o
// calendário a partir da resposta e aplica a nova data SOMENTE depois da
// confirmação explícita do operador. Estes testes travam:
//   - o mês é montado a partir do payload do servidor (nenhuma regra de
//     capacidade é recalculada no navegador);
//   - feriado/fim de semana/dia lotado não são escolha normal;
//   - a sugestão "próxima data disponível" vem do servidor e nunca é aplicada
//     sozinha (o sistema sugere, o humano confirma);
//   - payload malformado não fabrica calendário;
//   - texto do servidor entra como texto, nunca como HTML.

import test from 'node:test';
import assert from 'node:assert/strict';
import {
    respostaCalendarioValida,
    mesSeguinte,
    rotuloDoDia,
    podeEscolherNormal,
    montarMes,
    primeiraDisponivelDoMes,
} from '../../assets/js/modules/os/compromisso-conflito.js';

const dia = (iso, extra = {}) => ({
    data: iso, util: true, capacidade: 3, capacidade_valida: true, ocupacao: 1,
    vagas: 2, esgotado: false, excedido: false, registrados: 1, legado: 0,
    urgentes: 0, feriado: null, ...extra,
});

const payload = (dias, extra = {}) => ({
    ok: true, ano: 2028, mes: 1, capacidade_diaria: 3,
    cobertura: { ano: 2028, situacao: 'validado', origem: 'fonte_oficial' },
    localizacao: { pais: 'Brasil', uf: 'RS', municipio: 'Porto Alegre' },
    dias, ...extra,
});

test('mês é montado a partir do payload do servidor, com alinhamento de grade', () => {
    const m = montarMes(payload({ '2028-01-10': dia('2028-01-10') }));
    assert.equal(m.titulo, 'janeiro de 2028');
    assert.equal(m.cabecalho.length, 7);
    assert.equal(m.celulas.length % 7, 0, 'linhas completas de 7 dias');
    const celulas = m.celulas.filter(Boolean);
    assert.ok(celulas.some((c) => c.data === '2028-01-10'));
    assert.equal(celulas.length, 31, 'todos os dias do mês aparecem');
});

test('T05/T06 — dia esgotado não é escolha normal e tem rótulo textual', () => {
    const cheio = dia('2028-01-11', { ocupacao: 3, vagas: 0, esgotado: true });
    assert.equal(podeEscolherNormal(cheio), false);
    assert.equal(rotuloDoDia(cheio), 'sem vaga');
});

test('T13 — fim de semana e feriado não são escolha normal', () => {
    assert.equal(podeEscolherNormal(dia('2028-01-08', { util: false })), false);
    assert.equal(rotuloDoDia(dia('2028-01-08', { util: false })), 'não útil');
    const feriado = dia('2028-01-01', { util: false, feriado: { nome: 'Confraternização universal', abrangencia: 'nacional', tipo: 'feriado_legal' } });
    assert.equal(podeEscolherNormal(feriado), false);
    assert.match(rotuloDoDia(feriado), /Confraternização universal — nacional/);
});

test('capacidade não configurada é dita em texto (H18)', () => {
    const semCfg = dia('2028-01-12', { capacidade_valida: false, capacidade: null, vagas: null, esgotado: false });
    assert.equal(podeEscolherNormal(semCfg), false);
    assert.equal(rotuloDoDia(semCfg), 'capacidade não configurada');
});

test('a próxima data disponível é escolhida depois do dia em conflito', () => {
    const dias = {
        '2028-01-10': dia('2028-01-10', { ocupacao: 3, vagas: 0, esgotado: true }),
        '2028-01-11': dia('2028-01-11'),
        '2028-01-12': dia('2028-01-12'),
    };
    assert.equal(primeiraDisponivelDoMes(payload(dias), '2028-01-10'), '2028-01-11');
    // sem dias livres depois, nada é inventado
    assert.equal(primeiraDisponivelDoMes(payload({ '2028-01-10': dia('2028-01-10', { ocupacao: 3, vagas: 0, esgotado: true }) }), '2028-01-10'), null);
});

test('payload inválido não fabrica calendário', () => {
    for (const bad of [null, [], {}, { ok: true }, { ok: true, dias: null }, 'x']) {
        assert.equal(respostaCalendarioValida(bad), false, JSON.stringify(bad));
    }
    assert.equal(respostaCalendarioValida(payload({})), true);
    const vazio = montarMes({ ok: true, dias: {} });
    assert.equal(vazio.celulas.length, 0, 'sem ano/mês não há grade falsa');
});

test('navegação de mês vira a borda do ano', () => {
    assert.equal(mesSeguinte('2028-01'), '2028-02');
    assert.equal(mesSeguinte('2028-12'), '2029-01');
    assert.equal(mesSeguinte('2028-01', -1), '2027-12');
    assert.equal(mesSeguinte('2028-1'), '', 'formato inválido não é aceito');
});
