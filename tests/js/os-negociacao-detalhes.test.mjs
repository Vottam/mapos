// HOM-21/HOM-22 — cercas do módulo de consulta e atualização de negociação.
//
// O defeito homologado foi operacional: a confirmação posterior existia no backend, mas
// o proprietário não encontrava o caminho na tela. Estas asserções travam a superfície:
//  - o registro exibido é o do id clicado, nunca "a mais recente" para todos;
//  - consultar não escreve: o módulo abre diálogo e preenche, sem nenhum POST;
//  - atualização pré-preenche com os dados persistidos e não exige nova data;
//  - ausência de dado nunca vira acordo positivo (§HOM-20);
//  - a confirmação tardia aparece na hora em que ocorreu, não retroagida (§HOM-22).
//
// Harness DOM falso, transporte controlado = BROWSER_DOM_MOCK: prova ordenação de
// eventos e estado da UI. Não certifica autorização/CSRF nem SQL — essas portas são o
// OsCompromissoNegociacaoDbTest (clone) e o E2E autenticado do laboratório.

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    dataBr,
    idDoGatilho,
    lerPayload,
    mensagemInexistente,
    momento,
    modoDoGatilho,
    negociacaoDoPayload,
    normalizarNegociacao,
    preencherDialogo,
    registroVazia,
    rotuloDe,
    textoOuFonte,
} from '../../assets/js/modules/os/negociacao-detalhes.js';

const MAPAS = {
    situacoes: {
        cliente_concordou: 'Cliente concordou',
        aguardando_confirmacao: 'Aguardando confirmação',
        cliente_nao_localizado: 'Cliente não localizado',
        cliente_nao_concordou: 'Cliente não concordou',
        sem_contato: 'Ainda não contatado',
    },
    canais: { whatsapp: 'WhatsApp', telefone: 'Telefone', email: 'E-mail', presencial: 'Presencial', outro: 'Outro' },
    tipos: { renegociacao: 'Renegociar a promessa vigente', nova_etapa: 'Novo compromisso de outra etapa' },
    etapas: { diagnostico: 'Diagnóstico', conserto: 'Conserto', entrega: 'Entrega' },
    estados: { ativo: 'Vigente', renegociado: 'Renegociado' },
    eventos: { confirmacao_cliente: 'cliente confirmou', recusa_cliente: 'cliente recusou' },
    fonte: { registro: 'dado registrado na época', ausente: 'não registrado na época' },
};

// Fatos reais da OS 1302 do proprietário (lidos em SQL, somente-leitura): a segunda
// proposta (29/12, acordada) e a vigente (30/12, aguardando). São os dois registros que
// o modal precisa distinguir — o bug seria os dois botões abrirem o mesmo conteúdo.
const NEG_285 = {
    id: 285, os: 1302, etapa: 'diagnostico', estado: 'renegociado',
    anterior: '2026-12-25', promessa: '2026-12-29', tipo: 'renegociacao',
    motivo: 'Outro', justificativa: 'nao abriremos no feriado', canal: 'whatsapp',
    situacaoOriginal: 'cliente_concordou', situacao: 'cliente_concordou', acordo: 0,
    quando: '2026-12-22 17:26:24', autor: 'Victor', urgencia: 'urgente',
    vigente: false, substituida: true, substituidaPor: 286, legado: false,
    atualizacoes: [], renegociacao: true,
};
const NEG_286 = {
    ...NEG_285,
    id: 286, anterior: '2026-12-29', promessa: '2026-12-30',
    justificativa: 'Cliente ja nao tem urgencia',
    situacaoOriginal: 'aguardando_confirmacao', situacao: 'aguardando_confirmacao',
    acordo: null, vigente: true, substituida: false, substituidaPor: null,
    quando: '2026-12-22 18:52:15',
};

/**
 * DOM falso com os mesmos seletores que a view `negociacao-detalhes.php` emite.
 *
 * Espelhar o HTML real é obrigatório: um fixture que não casa com o seletor devolve
 * null e finge um PASS.
 */
function criarDialogo() {
    const nós = new Map();
    const novo = (seletor, extra = {}) => {
        const no = {
            textContent: '',
            value: '',
            hidden: false,
            checked: false,
            dataset: {},
            children: [],
            tagName: 'DIV',
            appendChild(filho) { this.children.push(filho); },
            replaceChildren() { this.children = []; },
            ...extra,
        };
        nós.set(seletor, no);

        return no;
    };

    // alvos de leitura
    for (const chave of ['aviso', 'identidade', 'quando', 'autor', 'etapa', 'anterior', 'promessa',
        'tipo', 'motivo', 'canal', 'situacao', 'situacao-original', 'acordo', 'justificativa',
        'superada', 'erro', 'atualizacoes-bloco', 'atualizacoes']) {
        novo(`[data-os-neg-${chave}]`);
    }
    // formulário e campos, exatamente como a view os escreve
    const formulario = novo('[data-os-negociacao-consulta] form', { tagName: 'FORM' });
    novo('[data-os-negociacao-consulta] input[name="compromisso_id"]', { tagName: 'INPUT' });
    novo('[data-os-negociacao-consulta] [name="canal"]', { tagName: 'SELECT' });
    novo('[data-os-negociacao-consulta] [name="motivo"]', { tagName: 'SELECT' });
    novo('[data-os-negociacao-consulta] textarea[name="declaracao"]', { tagName: 'TEXTAREA' });
    for (const chave of Object.keys(MAPAS.situacoes)) {
        novo(`[data-os-negociacao-consulta] input[name="situacao"][value="${chave}"]`, { tagName: 'INPUT' });
    }
    const raiz = novo('[data-os-negociacao-consulta]', {
        dataset: { atualizarUrl: 'http://127.0.0.1:18263/index.php/os/atualizarNegociacao' },
    });

    const dialogo = {
        open: false,
        ownerDocument: { createElement: () => ({ textContent: '', dataset: {} }) },
        dataset: { osId: '1302', mapas: JSON.stringify(MAPAS) },
        querySelector: (seletor) => nós.get(seletor) ?? null,
        querySelectorAll: () => [],
        showModal() { this.open = true; },
        close() { this.open = false; },
    };
    raiz.form = formulario;

    return { dialogo, nós, formulario };
}

// --------------------------------------------------------------- utilitários --

test('dataBr e momento mostram o formato do operador a partir do ISO do banco', () => {
    assert.equal(dataBr('2026-12-29'), '29/12/2026');
    assert.equal(dataBr(''), '');
    assert.equal(dataBr(null), '');
    assert.equal(momento('2026-12-22 17:26:24'), '22/12/2026 às 17:26');
    assert.equal(momento('2026-12-22'), '22/12/2026');
    assert.equal(momento(''), '');
});

test('rotuloDe nunca silencia uma chave: vocabulário desconhecido sai cru', () => {
    assert.equal(rotuloDe(MAPAS, 'situacoes', 'aguardando_confirmacao'), 'Aguardando confirmação');
    assert.equal(rotuloDe(MAPAS, 'situacoes', 'situacao_futura'), 'situacao futura');
    assert.equal(rotuloDe(MAPAS, 'situacoes', ''), '');
});

test('textoOuFonte declara a ausência em vez de fingir um acordo', () => {
    assert.equal(textoOuFonte('justificativa real', 'registro', 'não registrado'), 'justificativa real');
    assert.equal(textoOuFonte(null, 'ausente', 'não registrado na época'), 'não registrado na época');
    assert.equal(textoOuFonte(null, 'registro', 'não registrado na época'), '—');
});

test('idDoGatilho lê a identidade persistente e recusa lixo', () => {
    assert.equal(idDoGatilho({ dataset: { osVerNegociacao: '285' } }), 285);
    assert.equal(idDoGatilho({ dataset: { osAtualizarNegociacao: '286' } }), 286);
    assert.equal(idDoGatilho({ dataset: { osVerNegociacao: 'abc' } }), 0);
    assert.equal(idDoGatilho({ dataset: {} }), 0);
    assert.equal(idDoGatilho(null), 0);
});

test('modoDoGatilho distingue consultar de atualizar', () => {
    assert.equal(modoDoGatilho({ dataset: { osVerNegociacao: '1' } }), 'consulta');
    assert.equal(modoDoGatilho({ dataset: { osAtualizarNegociacao: '1' } }), 'atualizar');
});

// ------------------------------------------------------- identidade do id --

test('negociacaoDoPayload devolve exatamente o id pedido e null para desconhecido (HOM-21)', () => {
    const payload = { 285: NEG_285, 286: NEG_286 };
    assert.equal(negociacaoDoPayload(payload, 285).promessa, '2026-12-29');
    assert.equal(negociacaoDoPayload(payload, 286).promessa, '2026-12-30');
    // Sem fallback para a mais recente: era esse o defeito que faria os dois registros
    // abrirem com o mesmo conteúdo.
    assert.equal(negociacaoDoPayload(payload, 999), null);
    assert.equal(negociacaoDoPayload(payload, 0), null);
    assert.equal(negociacaoDoPayload(null, 285), null);
});

test('fallback GET snake_case é normalizado sem inventar campo', () => {
    const retorno = normalizarNegociacao({
        id: 285, os_id: 1302, etapa: 'diagnostico', estado: 'renegociado',
        promessa_anterior: '2026-12-25', promessa_atual: '2026-12-29',
        tipo_alteracao: 'renegociacao', justificativa: 'Justificativa inteira',
        canal: 'whatsapp', canal_atual: 'telefone',
        situacao_original: 'aguardando_confirmacao', situacao_atual: 'cliente_concordou',
        acordo_cliente: 1, criado_em: '2026-12-22 17:26:24', autor: 'Victor',
        substituida_por: 286,
        atualizacoes: [{ id: 55, evento: 'confirmacao_cliente', criado_em: '2026-12-23 10:00:00',
            acordo_cliente: 1, situacao_negociacao: 'cliente_concordou', justificativa: 'Confirmou no telefone.' }],
    });
    assert.equal(retorno.id, 285);
    assert.equal(retorno.os, 1302);
    assert.equal(retorno.promessa, '2026-12-29');
    assert.equal(retorno.canalOriginal, 'whatsapp');
    assert.equal(retorno.canalAtual, 'telefone');
    assert.equal(retorno.situacao, 'cliente_concordou');
    assert.equal(retorno.substituidaPor, 286);
    assert.equal(retorno.atualizacoes[0].quando, '2026-12-23 10:00:00');
    assert.equal(retorno.atualizacoes[0].texto, 'Confirmou no telefone.');
    assert.equal(normalizarNegociacao(null), null);
});

test('lerPayload aceita apenas objeto JSON mapeado por id', () => {
    const alvo = { textContent: JSON.stringify({ 285: NEG_285 }) };
    const doc = { getElementById: (id) => (id === 'dados-negociacoes-1302' ? alvo : null) };
    assert.equal(lerPayload(doc, 1302)[285].id, 285);
    assert.deepEqual(lerPayload({ getElementById: () => null }, 1302), {});
    assert.deepEqual(lerPayload({ getElementById: () => ({ textContent: '{quebrado' }) }, 1302), {});
    assert.deepEqual(lerPayload({ getElementById: () => ({ textContent: '[1,2]' }) }, 1302), {});
});

// ------------------------------------------------------- preenchimento --

test('preencherDialogo mostra os dados PERSISTIDOS daquela negociação, não os da vigente', () => {
    const a = criarDialogo();
    const b = criarDialogo();
    preencherDialogo(a.dialogo, NEG_285, MAPAS, 'consulta', { fonte: 'registro' });
    preencherDialogo(b.dialogo, NEG_286, MAPAS, 'consulta', { fonte: 'registro' });

    assert.equal(a.dialogo.querySelector('[data-os-neg-identidade]').textContent, '#285 · OS 1302');
    assert.equal(b.dialogo.querySelector('[data-os-neg-identidade]').textContent, '#286 · OS 1302');
    assert.equal(a.dialogo.querySelector('[data-os-neg-anterior]').textContent, '25/12/2026');
    assert.equal(a.dialogo.querySelector('[data-os-neg-promessa]').textContent, '29/12/2026');
    assert.equal(b.dialogo.querySelector('[data-os-neg-anterior]').textContent, '29/12/2026');
    assert.equal(b.dialogo.querySelector('[data-os-neg-promessa]').textContent, '30/12/2026');
    assert.equal(a.dialogo.querySelector('[data-os-neg-justificativa]').textContent, 'nao abriremos no feriado');
    assert.equal(b.dialogo.querySelector('[data-os-neg-justificativa]').textContent, 'Cliente ja nao tem urgencia');
    assert.equal(a.dialogo.querySelector('[data-os-neg-canal]').textContent, 'WhatsApp');
    assert.equal(a.dialogo.querySelector('[data-os-neg-situacao]').textContent, 'Cliente concordou');
    assert.equal(b.dialogo.querySelector('[data-os-neg-situacao]').textContent, 'Aguardando confirmação');
    assert.equal(a.dialogo.querySelector('[data-os-neg-quando]').textContent, '22/12/2026 às 17:26');
    assert.equal(a.dialogo.querySelector('[data-os-neg-etapa]').textContent, 'Diagnóstico');
    assert.equal(a.dialogo.querySelector('[data-os-neg-tipo]').textContent, 'Renegociar a promessa vigente');
});

test('preencherDialogo não converte ausência em acordo (§HOM-20)', () => {
    const { dialogo } = criarDialogo();
    preencherDialogo(dialogo, { ...NEG_286, acordo: null }, MAPAS, 'consulta', { fonte: 'registro' });
    // NULL = ninguém declarou nada: diz "não informado", nunca "acordo registrado".
    assert.equal(dialogo.querySelector('[data-os-neg-acordo]').textContent, 'acordo não informado');
    assert.equal(dialogo.querySelector('[data-os-neg-situacao]').textContent, 'Aguardando confirmação');

    const b = criarDialogo();
    preencherDialogo(b.dialogo, { ...NEG_286, acordo: null, situacao: '' }, MAPAS, 'consulta', { fonte: 'ausente' });
    assert.match(b.dialogo.querySelector('[data-os-neg-acordo]').textContent, /acordo não informado/);
    assert.match(b.dialogo.querySelector('[data-os-neg-situacao]').textContent, /não registrado na época/);
    assert.ok(!/acordo registrado/.test(b.dialogo.querySelector('[data-os-neg-acordo]').textContent),
        'ausência não pode aparecer como acordo');
});

test('preencherDialogo distingue acordo registrado de recusa/pendência', () => {
    const a = criarDialogo();
    preencherDialogo(a.dialogo, { ...NEG_285, acordo: 1 }, MAPAS, 'consulta', { fonte: 'registro' });
    assert.match(a.dialogo.querySelector('[data-os-neg-acordo]').textContent, /acordo registrado/);

    const b = criarDialogo();
    preencherDialogo(b.dialogo, { ...NEG_285, acordo: 0 }, MAPAS, 'consulta', { fonte: 'registro' });
    assert.match(b.dialogo.querySelector('[data-os-neg-acordo]').textContent, /sem acordo/);
});

test('proposta superada avisa que registrar a resposta aqui não move a data vigente (§7)', () => {
    const a = criarDialogo();
    preencherDialogo(a.dialogo, NEG_285, MAPAS, 'atualizar', { fonte: 'registro' });
    assert.equal(a.dialogo.querySelector('[data-os-neg-superada]').hidden, false);
    assert.match(a.dialogo.querySelector('[data-os-neg-superada]').textContent, /superada por uma nova/);
    assert.match(a.dialogo.querySelector('[data-os-neg-superada]').textContent, /não altera a data operacional vigente/);

    const b = criarDialogo();
    preencherDialogo(b.dialogo, NEG_286, MAPAS, 'atualizar', { fonte: 'registro' });
    assert.equal(b.dialogo.querySelector('[data-os-neg-superada]').hidden, true, 'a vigente não é "superada"');
});

test('modo consulta oculta o formulário; modo atualização o mostra e escreve o id', () => {
    const consulta = criarDialogo();
    preencherDialogo(consulta.dialogo, NEG_286, MAPAS, 'consulta', { fonte: 'registro' });
    assert.equal(consulta.formulario.hidden, true, 'consultar não pode oferecer gravação');

    const atualizar = criarDialogo();
    preencherDialogo(atualizar.dialogo, NEG_285, MAPAS, 'atualizar', { fonte: 'registro' });
    assert.equal(atualizar.formulario.hidden, false);
    assert.equal(atualizar.dialogo.querySelector('[data-os-negociacao-consulta] input[name="compromisso_id"]').value, '285');
});

test('o formulário pré-preenche canal, motivo, situação e justificativa persistidos (HOM-22 F)', () => {
    const { dialogo } = criarDialogo();
    preencherDialogo(dialogo, NEG_285, MAPAS, 'atualizar', { fonte: 'registro' });

    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] [name="canal"]').value, 'whatsapp');
    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] [name="motivo"]').value, 'Outro');
    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] textarea[name="declaracao"]').value, 'nao abriremos no feriado');
    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] input[name="situacao"][value="cliente_concordou"]').checked, true);
    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] input[name="situacao"][value="aguardando_confirmacao"]').checked, false,
        'só a situação do registro fica marcada');
});

test('um registro sem dados não deixa campo pré-marcado de propósito', () => {
    const { dialogo } = criarDialogo();
    preencherDialogo(dialogo, { ...NEG_286, situacao: '', situacaoOriginal: '', justificativa: null, canal: '' },
        MAPAS, 'atualizar', { fonte: 'ausente' });

    for (const chave of Object.keys(MAPAS.situacoes)) {
        assert.equal(dialogo.querySelector(`[data-os-negociacao-consulta] input[name="situacao"][value="${chave}"]`).checked, false,
            `situação ${chave} não pode vir marcada sem registro`);
    }
    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] input[name="situacao"][value="cliente_concordou"]').checked, false,
        'ausência nunca vira acordo');
    assert.equal(dialogo.querySelector('[data-os-negociacao-consulta] [name="canal"]').value, '');
});

test('as atualizações posteriores aparecem com a hora REAL do registro (não retroagem)', () => {
    const { dialogo } = criarDialogo();
    preencherDialogo(dialogo, {
        ...NEG_286,
        atualizacoes: [{
            id: 30, evento: 'confirmacao_cliente', quando: '2026-12-23 09:15:00',
            canal: 'telefone', situacao: 'cliente_concordou',
            texto: 'cliente ligou confirmando', autor: 'Victor', acordo: 1,
        }],
    }, MAPAS, 'consulta', { fonte: 'registro' });

    const bloco = dialogo.querySelector('[data-os-neg-atualizacoes-bloco]');
    const lista = dialogo.querySelector('[data-os-neg-atualizacoes]');
    assert.equal(bloco.hidden, false);
    assert.equal(lista.children.length, 1);
    assert.match(lista.children[0].textContent, /23\/12\/2026 às 09:15/);
    assert.match(lista.children[0].textContent, /cliente confirmou/);
    assert.match(lista.children[0].textContent, /via Telefone/);
    // §HOM-22/§9: a confirmação de 23/12 não pode ser carimbada na data da alteração (22/12).
    assert.ok(!lista.children[0].textContent.includes('22/12/2026'));
});

test('sem atualizações o bloco fica oculto (lista não nasce inventada)', () => {
    const { dialogo } = criarDialogo();
    preencherDialogo(dialogo, NEG_286, MAPAS, 'consulta', { fonte: 'registro' });
    assert.equal(dialogo.querySelector('[data-os-neg-atualizacoes-bloco]').hidden, true);
});

test('registroVazia e mensagemInexistente não afirmam nada que não foi carregado', () => {
    const registro = registroVazia(285);
    assert.equal(registro.id, 285);
    assert.equal(registro.justificativa, null);
    assert.equal(registro.acordo, null);
    assert.deepEqual(registro.atualizacoes, []);
    assert.match(mensagemInexistente(285), /#285/);
    assert.match(mensagemInexistente(285), /nada foi alterado/i);
});
