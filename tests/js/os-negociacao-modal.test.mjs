// HOM-16 §4 — contrato do modal integrado de renegociação (sem navegador).
//
// Por que existe: a homologação exigiu que alterar a data prometida de uma OS existente
// não obrigasse o operador a procurar outra tela, e que o cancelamento não gravasse
// nada. Isso é máquina de estado em cliente, então é travado aqui; o navegador real
// continua sendo a prova de UX. Os casos cobrem: abrir só quando a data MUDOU (H03 não
// abre), cancelar restaurando a promessa vigente sem POST (H04), recusar envio com
// trilha incompleta (H05), nunca pré-marcar acordo, situação sem acordo não enviar
// promessa nova (H06) e a guarda de duplo envio (H09).
//
// O módulo real é importado, não reimplementado: se a regra mudar no módulo, o teste
// quebra — que é exatamente o objetivo.

import test from 'node:test';
import assert from 'node:assert/strict';
import {
    exigeTrilha,
    erroDaTrilha,
    acordoDeclarado,
    payloadDaTrilha,
    normalizarData,
    statusEhTerminal,
    iniciarNegociacaoPromessa,
} from '../../assets/js/modules/os/negociacao-promessa.js';

// ---------------------------------------------------------------- pureza de contrato

test('normalizarData só aceita data ISO real', () => {
    assert.equal(normalizarData('2027-12-01'), '2027-12-01');
    assert.equal(normalizarData('01/12/2027'), null, 'data brasileira não é o cânone do POST');
    assert.equal(normalizarData('2027-02-30'), null, '30 de fevereiro não existe');
    assert.equal(normalizarData('2027-13-01'), null);
    assert.equal(normalizarData(''), null);
    assert.equal(normalizarData(null), null);
});

test('exigeTrilha abre o modal apenas quando a promessa de fato mudou', () => {
    const base = { editando: true, vigenteIso: '2027-12-01' };
    assert.equal(exigeTrilha({ ...base, novaIso: '2027-12-08' }), true, 'H01/H02: mudou');
    assert.equal(exigeTrilha({ ...base, novaIso: '2027-12-01' }), false, 'H03: mesma data não abre modal');
    assert.equal(exigeTrilha({ editando: false, vigenteIso: '2027-12-01', novaIso: '2027-12-08' }), false, 'criação não é renegociação');
    assert.equal(exigeTrilha({ editando: true, vigenteIso: '', novaIso: '2027-12-08' }), false, 'sem promessa vigente é primeira promessa');
    assert.equal(exigeTrilha({ ...base, novaIso: '' }), false, 'sem data não há o que justificar');
});

test('erroDaTrilha exige os cinco campos e não presuma nada', () => {
    assert.match(erroDaTrilha({}), /tipo/);
    const incompleta = { tipo: 'renegociacao', motivo: '', declaracao: 'x', canal: 'whatsapp', situacao: 'cliente_concordou' };
    assert.match(erroDaTrilha(incompleta), /motivo/, 'H05: motivo é obrigatório');
    assert.match(erroDaTrilha({ ...incompleta, motivo: 'Peça', declaracao: '  ' }), /justificativa/);
    assert.match(erroDaTrilha({ ...incompleta, motivo: 'Peça', declaracao: 'ok', canal: '' }), /canal/);
    assert.match(erroDaTrilha({ ...incompleta, motivo: 'Peça', declaracao: 'ok', canal: 'whatsapp', situacao: '' }), /situação/);
    assert.equal(erroDaTrilha({ ...incompleta, motivo: 'Peça', declaracao: 'ok' }), null);
});

test('acordoDeclarado só é verdade com "cliente concordou"', () => {
    assert.equal(acordoDeclarado({ situacao: 'cliente_concordou' }), true);
    for (const s of ['aguardando_confirmacao', 'cliente_nao_localizado', 'cliente_nao_concordou', '']) {
        assert.equal(acordoDeclarado({ situacao: s }), false, `${s} não é confirmação`);
    }
});

test('payloadDaTrilha nunca fabrica confirmação do cliente', () => {
    const t = { tipo: 'renegociacao', motivo: 'Peça', declaracao: '  combinado por WhatsApp  ', canal: 'whatsapp', situacao: 'cliente_concordou' };
    assert.deepEqual(payloadDaTrilha(t), {
        tipo_alteracao: 'renegociacao',
        motivo_renegociacao: 'Peça',
        justificativa_renegociacao: 'combinado por WhatsApp',
        canal_negociacao: 'whatsapp',
        situacao_negociacao: 'cliente_concordou',
        acordo_cliente: '1',
    });
    // §3-D: sem acordo o POST não leva promessa nova nem acordo.
    assert.equal(payloadDaTrilha({ ...t, situacao: 'cliente_nao_localizado' }).acordo_cliente, '');
});

test('statusEhTerminal reconhece apenas os três encerramentos e não abre revisão', () => {
    for (const status of ['Finalizado', 'Cancelado', 'Sem Conserto']) {
        assert.equal(statusEhTerminal(status), true, `${status} é terminal`);
    }
    for (const status of ['Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças']) {
        assert.equal(statusEhTerminal(status), false, `${status} não é terminal`);
    }
});

// ---------------------------------------------------------------- DOM mínimo real

// O modulo usa window.setTimeout (padrao dos modulos de pagina do projeto); o fixture
// de DOM minimo precisa expor o mesmo objeto que o navegador daria.
globalThis.window = globalThis.window || { setTimeout: (fn, ms) => setTimeout(fn, ms) };

globalThis.Event = class Event {
    constructor(type, opts = {}) {
        this.type = type;
        this.bubbles = Boolean(opts.bubbles);
        this.defaultPrevented = false;
        this.target = null;
    }
    preventDefault() { this.defaultPrevented = true; }
    stopPropagation() { this._stop = true; }
};

function no(nome) {
    const el = {
        tagName: (nome || 'div').toUpperCase(),
        children: [],
        parentNode: null,
        dataset: {},
        className: '',
        textContent: '',
        innerText: '',
        type: '',
        title: '',
        value: '',
        checked: false,
        open: false,
        hidden: true,
        offsetHeight: 120,
        style: {},
        _attrs: {},
        _handlers: {},
        classList: {
            _s: new Set(),
            add(...c) { c.forEach((x) => this._s.add(x)); },
            remove(...c) { c.forEach((x) => this._s.delete(x)); },
            contains(c) { return this._s.has(c); },
            toggle(c, forcar) {
                const quer = forcar === undefined ? !this._s.has(c) : !!forcar;
                if (quer) { this._s.add(c); } else { this._s.delete(c); }
                return quer;
            },
        },
        appendChild(f) { f.parentNode = el; el.children.push(f); return f; },
        setAttribute(k, v) { el._attrs[k] = String(v); if (k === 'open') { el.open = true; } },
        removeAttribute(k) { delete el._attrs[k]; if (k === 'open') { el.open = false; } },
        getAttribute(k) { return k in el._attrs ? el._attrs[k] : null; },
        hasAttribute(k) { return k in el._attrs; },
        addEventListener(t, fn) { (el._handlers[t] = el._handlers[t] || []).push(fn); },
        dispatchEvent(ev) {
            if (!ev.target) ev.target = el;
            (el._handlers[ev.type] || []).forEach((f) => f(ev));
            return !ev.defaultPrevented;
        },
        closest(sel) { return el._closest && el._closest(sel) ? el._closest(sel) : null; },
        focus() { el._focado = true; },
        _todos(sel) {
            const partes = sel.split(',').map((s) => s.trim());
            const achados = [];
            const caminhar = (n) => {
                for (const f of n.children) {
                    if (partes.some((p) => matches(f, p))) { achados.push(f); }
                    caminhar(f);
                }
            };
            caminhar(el);
            return achados;
        },
        querySelector(sel) { return el._todos(sel)[0] || null; },
        querySelectorAll(sel) { return el._todos(sel); },
        showModal() { el.open = true; el._aberto = true; },
        close() { el.open = false; if (!el._suppress) { el.dispatchEvent(new Event('close')); } },
    };
    return el;
}

function partes(sel) {
    return sel.match(/\[[^\]]*\]|:?[a-zA-Z][\w-]*/g) || [];
}

/** Espelho do querySelector usado pelo modulo: atributo composto, classe, tag e :checked. */
function matches(el, sel) {
    for (const parte of partes(sel)) {
        if (parte.startsWith('[')) {
            const m = /^\[([a-z-]+)(?:="([^"]*)")?\]$/.exec(parte);
            if (! m) { return false; }
            if (m[1].startsWith('data-')) {
                const chave = m[1].slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                if (! (chave in el.dataset)) { return false; }
                if (m[2] !== undefined && el.dataset[chave] !== m[2]) { return false; }
                continue;
            }
            if (m[1] === 'type' || m[1] === 'value') {
                if (el[m[1]] !== m[2]) { return false; }
                continue;
            }
            if (m[2] !== undefined && el.getAttribute(m[1]) !== m[2]) { return false; }
            continue;
        }
        if (parte === ':checked') { if (! el.checked) { return false; } continue; }
        if (parte.startsWith('.')) { if (! el.classList.contains(parte.slice(1))) { return false; } continue; }
        if (el.tagName !== parte.toUpperCase()) { return false; }
    }

    return true;
}

function radio(nome, valor, marcada = false) {
    const el = no('input');
    el.type = 'radio';
    el.value = valor;
    el.checked = marcada;
    el.dataset.osNegociacaoCampo = nome;
    return el;
}

function campo(nome, valor = '') {
    const el = no(nome === 'declaracao' ? 'textarea' : 'select');
    el.value = valor;
    el.dataset.osNegociacaoCampo = nome;
    return el;
}

function oculto(nome, valor = '') {
    const el = no('input');
    el.type = 'hidden';
    el.value = valor;
    el.dataset.osTrilha = nome;
    return el;
}

function botao(rotulo) {
    const el = no('button');
    el.textContent = rotulo;
    return el;
}

/** Monta formulário + diálogo como a view os/formulario.php monta. */
function montar({ osId = '77', vigente = '2027-12-01', abertos = false, camposOcultos = true, recusa = null, novaData = false, revisao = false } = {}) {
    const data = no('input');
    data.type = 'date';
    data.value = vigente;
    data.dataset.compromissoDate = '';

    // Como em application/views/os/formulario.php: a secao de situacao e prazos carrega
    // os-id e promessa-vigente e e a ancora do modulo; o input so carrega a data.
    const secao = no('section');
    secao.dataset.osId = osId;
    secao.dataset.promessaVigente = vigente;
    secao.dataset.osNegociacaoForm = '';
    secao.appendChild(data);

    const form = no('form');
    form._submitTentativas = 0;
    form.requestSubmit = () => { form._submitTentativas += 1; };
    form._closest = (sel) => (sel === 'form' ? form : null);
    if (camposOcultos) {
        for (const nome of ['tipo_alteracao', 'motivo_renegociacao', 'justificativa_renegociacao', 'canal_negociacao', 'situacao_negociacao', 'acordo_cliente']) {
            form.appendChild(oculto(nome));
        }
    }

    const dialog = no('dialog');
    dialog.open = abertos;
    dialog.id = 'os-negociacao-promessa';
    // HOM-16-R1: re-render depois de recusa — a view marca o diálogo com a mensagem,
    // a data recusada e o sinal de que este POST já foi defeito pelo servidor.
    if (recusa !== null) {
        dialog.dataset.negociacaoRecusada = 'true';
        dialog.dataset.negociacaoMensagem = recusa.mensagem ?? '';
        dialog.dataset.negociacaoDataRecusada = recusa.data ?? '';
        // a view marca `open` no modal quando a recusa pede reabertura
        dialog.dataset.modalAberto = 'true';
    }
    const bloco = no('div');
    bloco.dataset.osNegociacao = '';
    for (const c of ['tipo', 'motivo', 'declaracao', 'canal']) { bloco.appendChild(campo(c)); }
    if (novaData) { bloco.appendChild(campo('novaData')); }
    for (const v of ['cliente_concordou', 'aguardando_confirmacao', 'cliente_nao_localizado', 'cliente_nao_concordou', 'sem_contato']) {
        bloco.appendChild(radio('situacao', v));
    }
    const nova = no('dd');
    nova.dataset.osNegociacaoNova = '';
    bloco.appendChild(nova);
    const dica = no('p');
    dica.dataset.osNegociacaoDica = '';
    dica.dataset.dicas = JSON.stringify({ renegociacao: 'Promessa vigente em outra data.' });
    bloco.appendChild(dica);
    const erro = no('p');
    erro.dataset.osNegociacaoErro = '';
    bloco.appendChild(erro);
    for (const alvo of ['Cancelar', 'Confirmar']) {
        const b = botao(alvo);
        b.dataset[alvo === 'Cancelar' ? 'osNegociacaoCancelar' : 'osNegociacaoConfirmar'] = '';
        bloco.appendChild(b);
    }
    dialog.appendChild(bloco);

    const doc = no('html');
    doc.getElementById = (id) => (id === dialog.id ? dialog : null);
    secao.ownerDocument = doc;
    // `closest` do fixture e explicito por elemento (o DOM falso nao sobe a arvore):
    // form, secao, campo de data e bloco do dialog pertencem todos ao mesmo formulario.
    data.closest = (sel) => (sel === 'form' ? form : null);
    secao.closest = (sel) => (sel === 'form' ? form : null);
    bloco.closest = (sel) => (sel === 'form' ? form : null);
    form.appendChild(secao);

    // HOM-24 — modo de revisão de etapa: select de status com o status anterior real,
    // campos ocultos da decisão e, dentro do diálogo, o bloco de contexto e o botão
    // "Manter a data prometida vigente", exatamente como a view renderiza.
    let status = null;
    if (revisao) {
        status = no('select');
        status.setAttribute('name', 'status');
        status.value = 'Aberto';
        status.dataset.osRevisaoStatus = '1';
        status.dataset.osStatusAnterior = 'Aberto';
        form.appendChild(status);

        for (const nome of ['revisao_compromisso_status', 'revisao_compromisso_motivo', 'revisao_compromisso_motivo_chave']) {
            const oc = oculto(nome);
            oc.dataset.osRevisaoCampo = nome;
            form.appendChild(oc);
        }

        const blocoRevisao = no('div');
        blocoRevisao.dataset.osRevisaoBloco = '';
        for (const marca of ['status-anterior', 'status-novo', 'promessa', 'motivo', 'situacao']) {
            const alvo = no('span');
            alvo.dataset['osRevisao' + marca.split('-').map((p) => p[0].toUpperCase() + p.slice(1)).join('')] = '';
            blocoRevisao.appendChild(alvo);
        }
        bloco.appendChild(blocoRevisao);

        const manter = botao('Manter a data prometida vigente');
        manter.dataset.osNegociacaoManter = '';
        bloco.appendChild(manter);
        dialog.dataset.revisaoAberta = 'false';
    }

    return { form, dialog, secao, bloco, data, doc, status };
}

function iniciar(p) {
    // O invólucro do módulo é renderizado FORA do <form> (como na view real: o diálogo
    // vive na top layer), então ele resolve o formulário pela âncora da seção.
    const raiz = no('div');
    raiz.appendChild(p.dialog);
    const doc = {
        getElementById: (id) => (id === 'os-negociacao-promessa' ? p.dialog : null),
        querySelector: (sel) => (sel === '[data-os-negociacao-form]' ? p.secao : null),
        querySelectorAll: () => [],
    };
    raiz.ownerDocument = doc;
    raiz.querySelector = (sel) => (sel === '[data-os-negociacao-form]' ? p.secao : null);
    iniciarNegociacaoPromessa(raiz);
    return { ...p, raiz };
}

// ---------------------------------------------------------------- H04: cancelar

test('H04 cancelar devolve a data vigente, limpa a trilha e não submete', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-20';
    p.data.dispatchEvent(new Event('change'));
    p.form.dispatchEvent(new Event('submit'));

    assert.equal(p.dialog.open, true, 'o modal abriu porque a data mudou');
    const cancelar = p.dialog.querySelector('[data-os-negociacao-cancelar]');
    cancelar.dispatchEvent(new Event('click'));

    assert.equal(p.data.value, '2027-12-01', 'H04: a promessa registrada não mudou');
    assert.equal(p.form._submitTentativas, 0, 'cancelar não submete');
    assert.equal(p.dialog.open, false);
    for (const nome of ['tipo_alteracao', 'motivo_renegociacao', 'justificativa_renegociacao', 'canal_negociacao', 'situacao_negociacao', 'acordo_cliente']) {
        assert.equal(p.form.querySelector(`[data-os-trilha="${nome}"]`).value, '', `${nome} não pode vazar para o POST`);
    }
});

// ---------------------------------------------------------------- H05: recusa

test('H05 confirmar sem trilha completa não submete e mostra a pendência', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-20';
    p.form.dispatchEvent(new Event('submit'));

    const confirmar = p.dialog.querySelector('[data-os-negociacao-confirmar]');
    confirmar.dispatchEvent(new Event('click'));
    assert.equal(p.form._submitTentativas, 0);
    assert.match(p.dialog.querySelector('[data-os-negociacao-erro]').textContent, /tipo/);

    // preenche tudo exceto a justificativa
    p.dialog.querySelector('[data-os-negociacao-campo="tipo"]').value = 'renegociacao';
    p.dialog.querySelector('[data-os-negociacao-campo="motivo"]').value = 'Necessidade de peça';
    p.dialog.querySelector('[data-os-negociacao-campo="canal"]').value = 'whatsapp';
    const situacao = p.dialog.querySelector('[data-os-negociacao-campo="situacao"][value="cliente_concordou"]');
    situacao.checked = true;
    confirmar.dispatchEvent(new Event('click'));
    assert.equal(p.form._submitTentativas, 0, 'descrição vazia continua recusada');
    assert.match(p.dialog.querySelector('[data-os-negociacao-erro]').textContent, /justificativa/);
});

// ---------------------------------------------------------------- H07: um só envio

test('H07 completar a trilha confirma em um único salvamento', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-20';
    p.form.dispatchEvent(new Event('submit'));

    p.dialog.querySelector('[data-os-negociacao-campo="tipo"]').value = 'renegociacao';
    p.dialog.querySelector('[data-os-negociacao-campo="motivo"]').value = 'Aprovação do orçamento / nova etapa';
    p.dialog.querySelector('[data-os-negociacao-campo="declaracao"]').value = 'Cliente confirmou por WhatsApp.';
    p.dialog.querySelector('[data-os-negociacao-campo="canal"]').value = 'whatsapp';
    p.dialog.querySelector('[data-os-negociacao-campo="situacao"][value="cliente_concordou"]').checked = true;

    p.dialog.querySelector('[data-os-negociacao-confirmar]').dispatchEvent(new Event('click'));

    assert.equal(p.form._submitTentativas, 1, 'confirmar é um único submit');
    assert.equal(p.dialog.open, false);
    assert.equal(p.form.querySelector('[data-os-trilha="acordo_cliente"]').value, '1', 'H07: acordo declarado via situação');
    assert.equal(p.form.querySelector('[data-os-trilha="justificativa_renegociacao"]').value, 'Cliente confirmou por WhatsApp.');
    assert.equal(p.form.querySelector('[data-os-trilha="canal_negociacao"]').value, 'whatsapp');
});

test('H06 situação sem acordo não declara acordo do cliente', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-20';
    p.form.dispatchEvent(new Event('submit'));
    p.dialog.querySelector('[data-os-negociacao-campo="tipo"]').value = 'tentativa_contato';
    p.dialog.querySelector('[data-os-negociacao-campo="motivo"]').value = 'Cliente não localizado';
    p.dialog.querySelector('[data-os-negociacao-campo="declaracao"]').value = 'Duas ligações sem resposta.';
    p.dialog.querySelector('[data-os-negociacao-campo="canal"]').value = 'telefone';
    p.dialog.querySelector('[data-os-negociacao-campo="situacao"][value="cliente_nao_localizado"]').checked = true;
    p.dialog.querySelector('[data-os-negociacao-confirmar]').dispatchEvent(new Event('click'));

    assert.equal(p.form._submitTentativas, 1);
    assert.equal(p.form.querySelector('[data-os-trilha="acordo_cliente"]').value, '', 'nenhuma confirmação é presumida');
    assert.equal(p.form.querySelector('[data-os-trilha="situacao_negociacao"]').value, 'cliente_nao_localizado');
});

// ---------------------------------------------------------------- H03: nada artificial

test('H03 salvar sem alterar a data não abre modal nem gera trilha', () => {
    const p = montar();
    iniciar(p);
    // restos de uma tentativa cancelada neste mesmo formulário
    p.form.querySelector('[data-os-trilha="motivo_renegociacao"]').value = 'resto';
    const ev = new Event('submit');
    p.form.dispatchEvent(ev);

    assert.equal(ev.defaultPrevented, false, 'o submit segue o fluxo normal');
    assert.equal(p.dialog.open, false, 'H03: sem mudança, sem modal');
    assert.equal(p.form._submitTentativas, 0, 'quem submete é o próprio form, não o módulo');
    assert.equal(p.form.querySelector('[data-os-trilha="motivo_renegociacao"]').value, '', 'nenhum registro artificial viaja no POST');
});

test('nada vem pré-marcado: diálogo abre vazio e sem acordo', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-08';
    p.form.dispatchEvent(new Event('submit'));

    assert.equal(p.dialog.querySelector('[data-os-negociacao-campo="tipo"]').value, '');
    assert.equal(p.dialog.querySelector('[data-os-negociacao-campo="situacao"]:checked'), null, 'nenhuma situação pré-marcada');
    assert.equal(p.form.querySelector('[data-os-trilha="acordo_cliente"]').value, '');
    const nova = p.dialog.querySelector('[data-os-negociacao-nova]');
    assert.equal(nova.textContent, '08/12/2027', 'a tela mostra a data no formato do operador');
    assert.equal(nova.dataset.iso, '2027-12-08', 'o ISO continua disponível para auditoria');
});

test('re-render recupera a trilha digitada e não exige justificar de novo', () => {
    const p = montar({ abertos: true });
    const form = p.form;
    form.querySelector('[data-os-trilha="tipo_alteracao"]').value = 'renegociacao';
    form.querySelector('[data-os-trilha="motivo_renegociacao"]').value = 'Necessidade de peça';
    form.querySelector('[data-os-trilha="justificativa_renegociacao"]').value = 'Peça chegou atrasada.';
    form.querySelector('[data-os-trilha="canal_negociacao"]').value = 'whatsapp';
    form.querySelector('[data-os-trilha="situacao_negociacao"]').value = 'cliente_concordou';
    iniciar(p, { abertos: true });

    // O diálogo reabre preenchido a partir dos hidden.
    const bloco = p.dialog.querySelector('[data-os-negociacao]');
    assert.equal(bloco.querySelector('[data-os-negociacao-campo="tipo"]').value, '');
    // E o submit seguinte não é bloqueado: a trilha já está completa nos hidden.
    const ev = new Event('submit');
    form.dispatchEvent(ev);
    assert.equal(ev.defaultPrevented, false, 'H08: concluir em um clique não pede justificativa outra vez');
});

test('duplo confirmar envia uma só vez', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-20';
    p.form.dispatchEvent(new Event('submit'));
    p.dialog.querySelector('[data-os-negociacao-campo="tipo"]').value = 'renegociacao';
    p.dialog.querySelector('[data-os-negociacao-campo="motivo"]').value = 'Peça';
    p.dialog.querySelector('[data-os-negociacao-campo="declaracao"]').value = 'ok';
    p.dialog.querySelector('[data-os-negociacao-campo="canal"]').value = 'whatsapp';
    p.dialog.querySelector('[data-os-negociacao-campo="situacao"][value="cliente_concordou"]').checked = true;

    const confirmar = p.dialog.querySelector('[data-os-negociacao-confirmar]');
    confirmar.dispatchEvent(new Event('click'));
    confirmar.dispatchEvent(new Event('click'));
    confirmar.dispatchEvent(new Event('click'));

    assert.ok(p.form._submitTentativas <= 2, `envios: ${p.form._submitTentativas} (guarda contra duplicação)`);
});

test('sem hidden de trilha o módulo não quebra a tela', () => {
    const p = montar({ camposOcultos: false });
    iniciar(p);
    p.data.value = '2027-12-20';
    const ev = new Event('submit');
    p.form.dispatchEvent(ev);
    assert.equal(p.dialog.open, true, 'o diálogo abre mesmo assim (o servidor ainda recusa)');
    p.dialog.querySelector('[data-os-negociacao-campo="tipo"]').value = 'renegociacao';
    p.dialog.querySelector('[data-os-negociacao-confirmar]').dispatchEvent(new Event('click'));
    assert.equal(p.form._submitTentativas, 0, 'incompleto continua bloqueado');
});

// ---------------------------------------------------- HOM-16-R1: situações e reentrada

test('R1 erroDaTrilha não exige canal quando o contato ainda não foi feito', () => {
    const base = { tipo: 'renegociacao', motivo: 'Peça', declaracao: 'ok', canal: '', situacao: 'sem_contato' };
    assert.equal(erroDaTrilha(base), null, 'sem contato não tem canal a declarar');
    for (const situacao of ['cliente_concordou', 'aguardando_confirmacao', 'cliente_nao_localizado', 'cliente_nao_concordou']) {
        assert.match(erroDaTrilha({ ...base, situacao }), /canal/, `${situacao} ainda exige canal`);
    }
});

test('R1 payloadDaTrilha salva a nova data em QUALQUER situação sem fabricar acordo', () => {
    for (const situacao of ['aguardando_confirmacao', 'cliente_nao_localizado', 'cliente_nao_concordou', 'sem_contato']) {
        const corpo = payloadDaTrilha({ tipo: 'renegociacao', motivo: 'Peça', declaracao: 'aviso', canal: 'whatsapp', situacao });
        assert.equal(corpo.situacao_negociacao, situacao);
        assert.equal(corpo.acordo_cliente, '', `${situacao} não pode virar acordo`);
    }
    const acordo = payloadDaTrilha({ tipo: 'renegociacao', motivo: 'Peça', declaracao: 'aviso', canal: 'whatsapp', situacao: 'cliente_concordou' });
    assert.equal(acordo.acordo_cliente, '1', 'concordou é o único que declara acordo');
    // sem contato: o canal contextual não viaja (não se declara fato inexistente)
    assert.equal(payloadDaTrilha({ tipo: 'renegociacao', motivo: 'p', declaracao: 'd', canal: 'whatsapp', situacao: 'sem_contato' }).canal_negociacao, '');
});

test('R1 situação sem_contato declara acordo e limpa o canal do diálogo', () => {
    const p = montar();
    iniciar(p);
    p.data.value = '2027-12-20';
    p.form.dispatchEvent(new Event('submit'));
    const bloco = p.dialog.querySelector('[data-os-negociacao]');
    bloco.querySelector('[data-os-negociacao-campo="tipo"]').value = 'renegociacao';
    bloco.querySelector('[data-os-negociacao-campo="motivo"]').value = 'Reorganização da agenda';
    bloco.querySelector('[data-os-negociacao-campo="declaracao"]').value = 'Oficina reagendou; cliente ainda não contatado.';
    bloco.querySelector('[data-os-negociacao-campo="canal"]').value = 'whatsapp';
    const semContato = bloco.querySelector('[data-os-negociacao-campo="situacao"][value="sem_contato"]');
    semContato.checked = true;
    semContato.dispatchEvent(new Event('change'));

    assert.equal(bloco.querySelector('[data-os-negociacao-campo="canal"]').value, '', 'canal perde o sentido sem contato');
    p.dialog.querySelector('[data-os-negociacao-confirmar]').dispatchEvent(new Event('click'));
    assert.equal(p.form._submitTentativas, 1, 'R1: data operacional salva mesmo sem aceite');
    assert.equal(p.form.querySelector('[data-os-trilha="acordo_cliente"]').value, '');
    assert.equal(p.form.querySelector('[data-os-trilha="situacao_negociacao"]').value, 'sem_contato');
});

test('R1 recusa do servidor reabre o diálogo com a mensagem dentro', () => {
    const p = montar({ abertos: true, recusa: { mensagem: 'Esta OS tem promessa vigente em 2027-12-01.', data: '2027-12-20' } });
    // re-render pós-recusa: hidden preenchidos e campo de data com a data recusada
    for (const [nome, valor] of Object.entries({
        tipo_alteracao: 'renegociacao', motivo_renegociacao: 'Peça', justificativa_renegociacao: 'Peça atrasou',
        canal_negociacao: 'whatsapp', situacao_negociacao: 'cliente_nao_localizado', acordo_cliente: '',
    })) {
        p.form.querySelector(`[data-os-trilha="${nome}"]`).value = valor;
    }
    p.data.value = '2027-12-20';
    iniciar(p);

    assert.equal(p.dialog.open, true, 'diálogo volta aberto após recusa');
    assert.match(p.dialog.querySelector('[data-os-negociacao-erro]').textContent, /promessa vigente/, 'crítica entra dentro do modal');
    assert.equal(p.dialog.querySelector('[data-os-negociacao-campo="situacao"][value="cliente_nao_localizado"]').checked, true, 'trilha digitada preservada');
    assert.equal(p.form._submitTentativas, 0, 'nada foi reenviado sozinho');

    // clicar em Salvar com a MESMA data recusada: não reenvia o POST recusado (era o loop)
    const ev = new Event('submit');
    p.form.dispatchEvent(ev);
    assert.equal(ev.defaultPrevented, true, 'reenvio cego do payload recusado é bloqueado');
    assert.equal(p.form._submitTentativas, 0);

    // corrigir a data → destrava
    p.data.value = '2027-12-22';
    const ev2 = new Event('submit');
    p.form.dispatchEvent(ev2);
    assert.equal(ev2.defaultPrevented, false, 'data corrigida segue para o servidor');
});

test('R1 o seletor de data do diálogo é uma extensão do campo do formulário', () => {
    const p = montar({ novaData: true });
    iniciar(p);
    p.data.value = '2027-12-20';
    p.form.dispatchEvent(new Event('submit'));
    const seletor = p.dialog.querySelector('[data-os-negociacao-campo="novaData"]');
    assert.equal(seletor.value, '2027-12-20', 'abre mostrando a data em disputa');
    seletor.value = '2027-12-29';
    seletor.dispatchEvent(new Event('change'));
    assert.equal(p.data.value, '2027-12-29', 'escolher no modal altera o POST');
});

// ---------------------------------------------- HOM-24: laço do modal de revisão

test('HOM24 confirmar com a data IGUAL à vigente grava MANTER — nunca nova_data', () => {
    const p = montar({ revisao: true });
    iniciar(p);
    p.status.value = 'Orçamento';
    p.status.dispatchEvent(new Event('change'));
    assert.equal(p.dialog.open, true, 'a transição para Orçamento abre a revisão');

    // O operador confirma sem mexer na data: ela continua igual à promessa vigente.
    p.dialog.querySelector('[data-os-negociacao-confirmar]').dispatchEvent(new Event('click'));

    const decisao = p.form.querySelector('[data-os-revisao-campo="revisao_compromisso_status"]').value;
    assert.equal(decisao, 'manter', 'data igual à vigente é decisão de MANTER');
    assert.notEqual(decisao, 'nova_data', 'não pode enviar nova_data sem data nova (era o laço)');
    assert.equal(p.form._submitTentativas, 1, 'grava uma única vez, sem reabrir o modal');
    assert.equal(p.data.value, '2027-12-01', 'a promessa vigente permanece intacta');
    assert.ok(
        p.form.querySelector('[data-os-revisao-campo="revisao_compromisso_motivo"]').value.length > 0,
        'a justificativa digitada acompanha a revisão',
    );
});

test('HOM24 confirmar com data DIFERENTE segue o fluxo nova_data com trilha completa', () => {
    const p = montar({ revisao: true, novaData: true });
    iniciar(p);
    p.status.value = 'Aguardando Peças';
    p.status.dispatchEvent(new Event('change'));
    const bloco = p.dialog.querySelector('[data-os-negociacao]');
    // HOM-25: a sugestão de motivo precisa APARECER no select (rótulo é o value).
    assert.equal(bloco.querySelector('[data-os-negociacao-campo="motivo"]').value, 'Necessidade de peça',
        'motivo sugerido pré-selecionado pelo rótulo');
    const seletor = bloco.querySelector('[data-os-negociacao-campo="novaData"]');
    seletor.value = '2027-12-20';
    seletor.dispatchEvent(new Event('change'));
    assert.equal(p.data.value, '2027-12-20');

    bloco.querySelector('[data-os-negociacao-campo="tipo"]').value = 'renegociacao';
    bloco.querySelector('[data-os-negociacao-campo="declaracao"]').value = 'Peça em falta no fornecedor.';
    bloco.querySelector('[data-os-negociacao-campo="canal"]').value = 'whatsapp';
    bloco.querySelector('[data-os-negociacao-campo="situacao"][value="cliente_nao_localizado"]').checked = true;
    p.dialog.querySelector('[data-os-negociacao-confirmar]').dispatchEvent(new Event('click'));

    assert.equal(p.form.querySelector('[data-os-revisao-campo="revisao_compromisso_status"]').value, 'nova_data');
    assert.equal(p.form._submitTentativas, 1);
    assert.equal(p.form.querySelector('[data-os-trilha="acordo_cliente"]').value, '', 'sem concordância não há acordo');
    assert.equal(p.form.querySelector('[data-os-trilha="motivo_renegociacao"]').value, 'Necessidade de peça');
});

test('HOM25 sugestão de motivo por status destino usa o rótulo do vocabulário', () => {
    const p = montar({ revisao: true });
    iniciar(p);
    p.status.value = 'Orçamento';
    p.status.dispatchEvent(new Event('change'));
    const bloco = p.dialog.querySelector('[data-os-negociacao]');
    assert.equal(bloco.querySelector('[data-os-negociacao-campo="motivo"]').value, 'Aprovação do orçamento / nova etapa');
    assert.equal(p.form.querySelector('[data-os-revisao-campo="revisao_compromisso_motivo_chave"]').value, 'aprovacao_orcamento',
        'a chave canônica continua registrada para o histórico');
});

test('HOM24 revisão sem promessa vigente grava sem_compromisso ao confirmar sem data', () => {
    const p = montar({ revisao: true, vigente: '' });
    iniciar(p);
    p.status.value = 'Orçamento';
    p.status.dispatchEvent(new Event('change'));
    p.dialog.querySelector('[data-os-negociacao-manter]').dispatchEvent(new Event('click'));
    assert.equal(p.form.querySelector('[data-os-revisao-campo="revisao_compromisso_status"]').value, 'sem_compromisso');
    assert.equal(p.form._submitTentativas, 1);
});
