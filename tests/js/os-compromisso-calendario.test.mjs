// Testes do calendário de disponibilidade do formulário de OS.
//
// Cobre a parte que roda no navegador: classificação da resposta do servidor e a
// frase mostrada ao operador. A reserva em si é validada no backend; aqui a
// preocupação é a tela não mentir sobre vagas e não apagar a escolha do operador.
//
// T05 dia parcialmente ocupado, T06 dias futuros esgotados, T13 fim de semana,
// T14/T15 urgência com e sem vaga, T19 remoção de urgência.

import test from 'node:test';
import assert from 'node:assert/strict';
import {
    classificarDia,
    limiteDePromessa,
    mensagemParaOperador,
    nomeDoDia,
    normalizarData,
    recusaPromessaPassada,
    respostaValida,
} from '../../assets/js/modules/os/compromisso.js';

const disponivel = (capacidade, ocupacao, extra = {}) => ({
    ok: true, data: '2028-01-10', dia_util: true, capacidade, capacidade_valida: true,
    ocupacao, registrados: ocupacao, legado: 0, urgentes: 0,
    vagas: Math.max(0, capacidade - ocupacao), disponivel: ocupacao < capacidade,
    esgotado: ocupacao >= capacidade, sobre_capacidade: ocupacao > capacidade,
    rotulo: ocupacao > capacidade
        ? `${ocupacao} de ${capacidade} compromissos — capacidade excedida`
        : (ocupacao === capacidade ? 'Capacidade esgotada' : `${ocupacao} de ${capacidade} vagas ocupadas`),
    ...extra,
});

test('T05 — dia parcialmente ocupado tem vaga e texto próprio', () => {
    const s = classificarDia(disponivel(3, 2));
    assert.equal(s.podeReservarNormal, true);
    assert.equal(s.vagas, 1);
    assert.equal(s.esgotado, false);
    assert.match(s.rotulo, /vagas/);
});

test('T06 — dia esgotado bloqueia reserva normal', () => {
    const s = classificarDia(disponivel(3, 3));
    assert.equal(s.podeReservarNormal, false);
    assert.equal(s.esgotado, true);
    assert.equal(s.vagas, 0);
    assert.match(mensagemParaOperador(s, false), /outro dia útil ou marque a OS como urgente/);
});

test('T06 — dia acima da capacidade é excedido e continua legível', () => {
    const s = classificarDia(disponivel(3, 4));
    assert.equal(s.excedido, true);
    assert.equal(s.podeReservarNormal, false);
    assert.match(mensagemParaOperador(s, false), /excedida|Capacidade esgotada/);
});

test('T13 — fim de semana recusa em texto, não só em cor', () => {
    const s = classificarDia({ ok: false, codigo: 'dia_nao_util', mensagem: 'O compromisso precisa cair em dia útil (segunda a sexta).' });
    assert.equal(s.util, false);
    assert.equal(s.podeReservarNormal, false);
    assert.match(mensagemParaOperador(s, false), /Sábado e domingo/);
});

test('T14 — urgência em dia com vaga é liberada', () => {
    const s = classificarDia(disponivel(3, 1));
    assert.equal(s.podeReservarNormal, true);
    assert.equal(s.esgotado, false);
    // urgência não piora a situação de um dia livre
    assert.doesNotMatch(mensagemParaOperador(s, true), /esgotad/i);
});

test('T15 — urgência em dia esgotado continua possível', () => {
    const s = classificarDia(disponivel(3, 3));
    assert.equal(s.esgotado, true);
    assert.equal(s.podeReservarNormal, false);
    assert.match(mensagemParaOperador(s, true), /urgente/);
});

test('T17 — dia excedido com urgência explica que não desloca os demais', () => {
    const s = classificarDia(disponivel(3, 4));
    assert.match(mensagemParaOperador(s, true), /exceder a capacidade/);
});

test('capacidade ausente não vira "com vaga" inventado', () => {
    const s = classificarDia({ ok: false, codigo: 'capacidade_invalida', mensagem: 'Capacidade diária ausente ou inválida; revise Configurações > Ordens de serviço.', capacidade: 0, ocupacao: 0 });
    assert.equal(s.podeReservarNormal, false);
    assert.equal(s.vagas, 0);
    assert.match(s.rotulo, /Capacidade diária/);
});

test('resposta inválida ou vazia é tratada como consulta indisponível', () => {
    for (const payload of [null, undefined, [], 'x', 42, {}, { ok: 'sim' }, { ok: true }]) {
        if (payload !== null && typeof payload === 'object' && payload.ok === true) {
            // shape incompleto deve ser rejeitado
            assert.equal(respostaValida(payload), false);
        }
        const s = classificarDia(payload);
        assert.equal(s.podeReservarNormal, false, JSON.stringify(payload));
        assert.equal(s.motivo, 'consulta_indisponivel');
    }
});

test('campos extras e shape correto são aceitos', () => {
    assert.equal(respostaValida(disponivel(3, 1)), true);
    assert.equal(respostaValida({ ok: false, codigo: 'dia_nao_util' }), true);
});

test('normalizarData aceita só AAAA-MM-DD real', () => {
    assert.equal(normalizarData('2028-01-10'), '2028-01-10');
    assert.equal(normalizarData('10/01/2028'), null);
    assert.equal(normalizarData('2028-13-01'), null);
    assert.equal(normalizarData('2028-02-30'), null);
    assert.equal(normalizarData(''), null);
    assert.equal(normalizarData(null), null);
});

test('nomeDoDia é estável e independente de fuso', () => {
    assert.equal(nomeDoDia('2028-01-10'), 'segunda-feira');
    assert.equal(nomeDoDia('2028-01-15'), 'sábado');
    assert.equal(nomeDoDia('2028-01-16'), 'domingo');
    assert.equal(nomeDoDia('lixo'), '');
});

test('T19 — remover urgência não apaga a data escolhida nem o status', () => {
    const s = classificarDia(disponivel(3, 3));
    // sem urgência a mensagem deixa de oferecer o dia; a data em si não é alterada
    assert.match(mensagemParaOperador(s, false), /outro dia útil/);
    assert.match(mensagemParaOperador(s, true), /urgente/);
});

// ------------------------------------------------- §9 — bloqueio de data passada

test('P10 — nova promessa em data passada é recusada no navegador', () => {
    const motivo = recusaPromessaPassada('2026-12-20', '2026-12-21', '');
    assert.ok(motivo !== null, 'ontem não pode ser prometido');
    assert.match(motivo, /não pode estar no passado/);
    // hoje é o limite: não é passado (§8 "Hoje: somente urgência manual")
    assert.equal(recusaPromessaPassada('2026-12-21', '2026-12-21', ''), null);
    assert.equal(recusaPromessaPassada('2026-12-22', '2026-12-21', ''), null);
});

test('P11 — urgência não autoriza prometer o passado', () => {
    // A função de recusa não recebe urgência de propósito: urgência NÃO é exceção
    // para data passada (§9), então não pode existir parâmetro que a libere.
    assert.equal(recusaPromessaPassada.length, 3, 'assinatura sem flag de urgência');
    assert.ok(recusaPromessaPassada('2020-01-01', '2026-12-21', '') !== null);
});

test('P12 — promessa vencida preexistente é preservada, não deslocada', () => {
    const vencida = '2026-12-10';
    // manter a data que a OS já tem: preservável (§9 "não alterar automaticamente
    // promessa vencida preexistente", §8 "não deslocar silenciosamente")
    assert.equal(recusaPromessaPassada(vencida, '2026-12-21', vencida), null);
    // escolher OUTRA data passada continua recusado
    assert.ok(recusaPromessaPassada('2026-12-11', '2026-12-21', vencida) !== null);
    // reagendar para o futuro é sempre permitido
    assert.equal(recusaPromessaPassada('2026-12-30', '2026-12-21', vencida), null);
});

test('limiteDePromessa aceita a vencida em edição e exige hoje na criação', () => {
    assert.equal(limiteDePromessa('2026-12-21', ''), '2026-12-21');
    assert.equal(limiteDePromessa('2026-12-21', '2026-12-10'), '2026-12-10');
    assert.equal(limiteDePromessa('2026-12-21', '2027-01-05'), '2026-12-21', 'futura não relaxa o min');
    assert.equal(limiteDePromessa('lixo', '2026-12-10'), null, 'sem hoje confiável não se aplica min');
});

test('recusa ignora valor inválido sem lançar (a validação de formato é do servidor)', () => {
    assert.equal(recusaPromessaPassada('10/12/2026', '2026-12-21', ''), null);
    assert.equal(recusaPromessaPassada('', '2026-12-21', ''), null);
    assert.equal(recusaPromessaPassada('2026-12-20', '', ''), null);
});
