// Contrato da Unidade A da missão KVM4_MAPOS_STAGING_BOOKING_INCREMENTAL_DEFECT_RESOLUTION:
// calendário de sete colunas reais, datas inelegíveis e mensagens por causa efetiva.
//
// CLASSE DE EVIDÊNCIA: teste de contrato JS (funções puras + DOM mínimo real).
// Não substitui o E2E no navegador: o que aqui é travado é a REGRA e a MARCAÇÃO que o
// navegador consume; a grade computada é medida em navegador real no evidência visual.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

import {
    montarMes,
    rotuloDoDia,
    podeEscolherNormal,
    dataPassada,
    ehHoje,
    motivoDeInelegibilidade,
    primeiraDisponivelDoMes,
} from '../../assets/js/modules/os/compromisso-conflito.js';
import {
    classificarDia,
    mensagemParaOperador,
    recusaPromessaPassada,
    recusaPromessaSemUrgencia,
    recusaDePromessa,
} from '../../assets/js/modules/os/compromisso.js';

const aqui = dirname(fileURLToPath(import.meta.url));
const raiz = resolve(aqui, '../..');

const dia = (iso, extra = {}) => ({
    data: iso, util: true, capacidade: 3, capacidade_valida: true, ocupacao: 1,
    vagas: 2, esgotado: false, excedido: false, registrados: 1, legado: 0,
    urgentes: 0, feriado: null, data_passada: false, e_hoje: false, ...extra,
});

// ------------------------------------------------------------------ sete colunas

test('A1 — a grade do calendário usa a classe escopada de sete colunas', () => {
    const modulo = readFileSync(resolve(raiz, 'assets/js/modules/os/compromisso-conflito.js'), 'utf8');
    assert.match(modulo, /calendario-conflito-grade grid grid-cols-7/,
        'a grade precisa da classe escopada E do utilitário: só o utilitário morre quando o bundle fica para trás');

    const css = readFileSync(resolve(raiz, 'assets/src/app.css'), 'utf8');
    assert.match(css, /\.calendario-conflito-grade\s*\{[^}]*grid-template-columns:\s*repeat\(7,/);

    const bundle = readFileSync(resolve(raiz, 'assets/dist/app.css'), 'utf8');
    assert.match(bundle, /\.calendario-conflito-grade/, 'o bundle commitado contém a regra escopada');
    assert.match(bundle, /\.grid-cols-7/, 'o bundle commitado contém o utilitário de sete colunas');
});

test('A1 — cabeçalho tem exatamente sete rótulos horizontais e células em linha de sete', () => {
    const m = montarMes({ ok: true, ano: 2028, mes: 1, dias: { '2028-01-10': dia('2028-01-10') } });
    assert.equal(m.cabecalho.length, 7);
    assert.deepEqual(m.cabecalho, ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb']);
    assert.equal(m.celulas.length % 7, 0);
});

// ------------------------------------------------------------------ datas inelegíveis

test('A2 — data passada nunca é escolha, com ou sem urgência', () => {
    const ontem = dia('2027-12-20', { data_passada: true, vagas: 2, esgotado: false });
    assert.equal(dataPassada(ontem), true);
    assert.equal(podeEscolherNormal(ontem, false), false);
    assert.equal(podeEscolherNormal(ontem, true), false, 'urgência não reabre o passado');
    assert.equal(motivoDeInelegibilidade(ontem, false).codigo, 'data_passada');
});

test('A2 — data passada não anuncia vaga em lugar nenhum', () => {
    const ontem = dia('2027-12-20', { data_passada: true, vagas: 2 });
    assert.equal(rotuloDoDia(ontem), 'no passado');
    assert.equal(motivoDeInelegibilidade(ontem).texto, 'A data informada está no passado.');
    assert.doesNotMatch(rotuloDoDia(ontem), /vaga/, 'rótulo não pode falar de vaga');
});

test('A3 — hoje recebe promessa nova somente mediante urgência', () => {
    const hoje = dia('2028-01-10', { e_hoje: true });
    assert.equal(ehHoje(hoje), true);
    assert.equal(podeEscolherNormal(hoje, false), false);
    assert.equal(motivoDeInelegibilidade(hoje, false).codigo, 'urgencia_necessaria');
    assert.equal(motivoDeInelegibilidade(hoje, false).texto, 'Esta data está disponível somente para serviços urgentes.');
    assert.equal(podeEscolherNormal(hoje, true), true, 'com urgência declarada o dia é escolha válida');
    assert.equal(rotuloDoDia(hoje), 'só com urgência');
});

test('A3 — sugestão automática nunca aponta para hoje sem urgência nem para o passado', () => {
    const payload = {
        ok: true,
        dias: {
            '2028-01-09': dia('2028-01-09', { data_passada: true }),
            '2028-01-10': dia('2028-01-10', { e_hoje: true }),
            '2028-01-11': dia('2028-01-11'),
        },
    };
    assert.equal(primeiraDisponivelDoMes(payload, '2028-01-08', false), '2028-01-11');
    // com urgência, hoje volta a ser elegível
    assert.equal(primeiraDisponivelDoMes(payload, '2028-01-08', true), '2028-01-10');
});

// ------------------------------------------------------------------ mensagens por causa

test('A4 — cada causa tem código e texto próprios; "vagas" só para capacidade', () => {
    const casos = [
        [dia('2028-01-10', { data_passada: true }), 'data_passada', 'A data informada está no passado.'],
        [dia('2028-01-10', { esgotado: true, ocupacao: 3, vagas: 0 }), 'capacidade_esgotada', 'As vagas deste dia foram preenchidas.'],
        [dia('2028-01-10', { util: false, feriado: { nome: 'Natal', abrangencia: 'nacional', tipo: 'feriado' } }), 'dia_feriado', 'Feriado: Natal.'],
        [dia('2028-01-10', { util: false, feriado: { nome: 'Inventário', tipo: 'fechamento' } }), 'dia_fechado', 'A oficina não terá funcionamento nesta data.'],
        [dia('2028-01-10', { util: false }), 'dia_nao_util', 'Sábado e domingo não recebem compromisso.'],
        [dia('2028-01-10', { capacidade_valida: false }), 'cobertura_insuficiente', 'Calendário operacional ainda não preparado para esta data.'],
    ];
    for (const [entrada, codigo, texto] of casos) {
        const motivo = motivoDeInelegibilidade(entrada, false);
        assert.equal(motivo.codigo, codigo);
        assert.equal(motivo.texto, texto);
    }
    // só a capacidade esgotada pode dizer "as vagas foram preenchidas"
    for (const [entrada] of casos.filter(([, codigo]) => codigo !== 'capacidade_esgotada')) {
        assert.doesNotMatch(motivoDeInelegibilidade(entrada, false).texto, /vagas deste dia/);
    }
});

test('A4 — dia válido devolve null (escolha permitida)', () => {
    assert.equal(motivoDeInelegibilidade(dia('2028-01-11'), false), null);
});

// ------------------------------------------------------------------ leitura do formulário

test('A5 — disponibilidade do servidor: passado deixa de aparecer como dia com vaga', () => {
    const payloadOk = {
        ok: true, data: '2027-12-20', dia_util: true, capacidade: 3, capacidade_valida: true,
        ocupacao: 1, registrados: 1, legado: 0, urgentes: 0, vagas: 2, disponivel: true,
        esgotado: false, sobre_capacidade: false, rotulo: '1 de 3 compromissos',
        data_passada: true, e_hoje: false,
    };
    const s = classificarDia(payloadOk);
    assert.equal(s.passado, true);
    assert.equal(s.vagas, 0, 'data passada não anuncia vaga');
    assert.equal(s.podeReservarNormal, false);
    assert.equal(s.esgotado, false, 'não é lotado: está no passado');
    assert.equal(s.rotulo, 'Data no passado');
    assert.match(mensagemParaOperador(s, false), /está no passado/);
    assert.doesNotMatch(mensagemParaOperador(s, false), /preenchidas|vagas/);
});

test('A5 — hoje sem urgência é pintado como urgência necessária, não como indisponível', () => {
    const payloadHoje = {
        ok: true, data: '2028-01-10', dia_util: true, capacidade: 3, capacidade_valida: true,
        ocupacao: 1, vagas: 2, disponivel: true, esgotado: false, sobre_capacidade: false,
        excedido: false, rotulo: '1 de 3 compromissos', data_passada: false, e_hoje: true,
    };
    const s = classificarDia(payloadHoje);
    assert.equal(s.hoje, true);
    assert.match(mensagemParaOperador(s, false), /somente para serviços urgentes/);
    assert.match(mensagemParaOperador(s, true), /1 de 3/, 'com urgência a vaga volta a ser a leitura');
});

test('A6 — guarda de envio: recusa passado sempre e hoje sem urgência', () => {
    assert.equal(recusaPromessaPassada('2026-12-21', '2026-12-21', ''), null, 'hoje não é passado');
    assert.notEqual(recusaPromessaPassada('2026-12-20', '2026-12-21', ''), null);
    assert.equal(recusaPromessaSemUrgencia('2026-12-21', '2026-12-21', '', true), null, 'urgência autoriza hoje');
    assert.match(recusaPromessaSemUrgencia('2026-12-21', '2026-12-21', '', false), /somente para serviços urgentes/);
    // manter a promessa vigente que já era de hoje não é criar promessa nova
    assert.equal(recusaPromessaSemUrgencia('2026-12-21', '2026-12-21', '2026-12-21', false), null);
    // e o passado continua recusado mesmo com urgência
    assert.notEqual(recusaDePromessa('2026-12-01', '2026-12-21', '', true), null);
    assert.equal(recusaDePromessa('2026-12-22', '2026-12-21', '', false), null);
});
