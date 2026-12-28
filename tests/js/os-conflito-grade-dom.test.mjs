// Prova comportamental do calendário de conflito em DOM mínimo: executa o módulo REAL
// (assets/js/modules/os/compromisso-conflito.js) e verifica que ele inicializa sem lançar
// erro, que a grade sai com sete colunas de botões reais e que o clique aplica a data
// apenas quando a causa do dia permite.
//
// Por que existe: `node --check` valida sintaxe, não identificadores. Um ReferenceError
// real (`aplicando` usado sem declaração) passou no lint e quebrava o calendário em
// navegador — o clique nunca aplicava a data. Este teste falha nesse caso.
// O reenvio automático em um clique é travado em os-conflito-um-clique.test.mjs.

import test from 'node:test';
import assert from 'node:assert/strict';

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
        type: '',
        title: '',
        value: '',
        checked: false,
        open: false,
        disabled: false,
        style: {},
        _attrs: {},
        _handlers: {},
        classList: {
            _s: new Set(),
            add(...c) { c.forEach((x) => this._s.add(x)); },
            remove(...c) { c.forEach((x) => this._s.delete(x)); },
            toggle(c, on) { if (on) this._s.add(c); else this._s.delete(c); },
            contains(c) { return this._s.has(c); },
        },
        appendChild(f) { f.parentNode = el; el.children.push(f); return f; },
        append(...fs) { fs.forEach((f) => el.appendChild(f)); },
        replaceChildren(...fs) { el.children = []; fs.forEach((f) => el.appendChild(f)); },
        removeChild(f) { el.children = el.children.filter((x) => x !== f); },
        remove() { if (el.parentNode) el.parentNode.removeChild(el); },
        setAttribute(k, v) { el._attrs[k] = String(v); },
        getAttribute(k) { return k in el._attrs ? el._attrs[k] : null; },
        setAttributeNS(k, v) { el._attrs[k] = String(v); },
        addEventListener(t, fn) { if (!el._handlers[t]) el._handlers[t] = []; el._handlers[t].push(fn); },
        removeEventListener(t, fn) { el._handlers[t] = (el._handlers[t] || []).filter((f) => f !== fn); },
        dispatchEvent(ev) {
            if (!ev.target) ev.target = el;
            (el._handlers[ev.type] || []).forEach((f) => f(ev));
            return !ev.defaultPrevented;
        },
        querySelector(sel) { return buscar(el, sel)[0] || null; },
        querySelectorAll(sel) { return buscar(el, sel); },
        closest(sel) {
            let n = el;
            while (n) {
                if (matches(n, sel)) return n;
                n = n.parentNode;
            }
            return null;
        },
        contains(n) { let p = n; while (p) { if (p === el) return true; p = p.parentNode; } return false; },
        focus() { el.focado = true; },
        getBoundingClientRect() { return { x: 0, y: 0, width: 100, height: 20 }; },
        form: null,
        nextElementSibling: null,
    };
    return el;
}

function parteCorresponde(n, sel) {
    const m = /^([a-zA-Z]*)((?:\.[\w-]+)*)((?:\[[^\]]+\])*)(.*)$/.exec(sel);
    if (!m) return false;
    const [, tag, classes, attrs, resto] = m;
    if (tag && n.tagName !== tag.toUpperCase()) return false;
    for (const c of classes.split('.').filter(Boolean)) {
        if (!(n.className || '').split(/\s+/).includes(c)) return false;
    }
    for (const a of attrs.matchAll(/\[([\w-]+)(?:="?([^"\]]*)"?)?\]/g)) {
        const [, attr, val] = a;
        let atual;
        if (attr.startsWith('data-')) {
            const chave = attr.slice(5).replace(/-(\w)/g, (_, c) => c.toUpperCase());
            atual = n.dataset[chave];
        } else if (attr === 'type') {
            atual = n.type;
        } else if (attr === 'open') {
            atual = n.open ? '' : undefined;
        } else if (attr === 'disabled') {
            atual = n.disabled ? '' : undefined;
        } else {
            atual = n._attrs[attr];
        }
        if (val === undefined) {
            if (atual === undefined || atual === null || atual === '') return false;
        } else if (String(atual) !== val) {
            return false;
        }
    }
    if (resto.includes(':checked') && n.checked !== true) return false;
    if (resto.includes(':disabled') && n.disabled !== true) return false;
    return true;
}

function matches(n, sel) {
    if (!sel) return false;
    return sel.split(',').some((parte) => parteCorresponde(n, parte.trim()));
}

function buscar(raizNode, sel) {
    const grupos = sel.split(',').map((s) => s.trim()).filter(Boolean);
    const achados = [];
    for (const grupo of grupos) {
        let atual = [raizNode];
        for (const parte of grupo.split(/\s+/).filter(Boolean)) {
            const proximo = [];
            for (const n of atual) {
                const camadas = (function walks(node) {
                    const out = [];
                    for (const f of node.children) { out.push(f); out.push(...walks(f)); }
                    return out;
                })(n);
                proximo.push(...camadas.filter((c) => parteCorresponde(c, parte)));
            }
            atual = proximo;
        }
        achados.push(...atual.filter((x) => x !== raizNode));
    }
    return achados;
}

const doc = { _handlers: {}, createElement: (n) => no(n), body: no('body'), activeElement: null };
doc.querySelector = (sel) => buscar(doc.body, sel)[0] || (matches(doc.body, sel) ? doc.body : null);
doc.querySelectorAll = (sel) => buscar(doc.body, sel);
doc.addEventListener = (t, fn) => { if (!doc._handlers[t]) doc._handlers[t] = []; doc._handlers[t].push(fn); };
doc.removeEventListener = (t, fn) => { doc._handlers[t] = (doc._handlers[t] || []).filter((f) => f !== fn); };
doc.dispatchEvent = function (ev) {
    (this._handlers[ev.type] || []).forEach((f) => f(ev));
    return !ev.defaultPrevented;
};
globalThis.document = doc;

const payload = (dias) => ({ ok: true, ano: 2028, mes: 1, dias, cobertura: { ano: 2028, situacao: 'validado' }, localizacao: null });
const dia = (iso, extra = {}) => ({
    data: iso, util: true, capacidade: 3, capacidade_valida: true, ocupacao: 1, vagas: 2,
    esgotado: false, excedido: false, feriado: null, data_passada: false, e_hoje: false, ...extra,
});

async function montar({ dias, urgenteMarcado = false } = {}) {
    doc.body = no('body');
    const formulario = no('form');
    formulario.requestSubmit = function () {
        formulario._submits = (formulario._submits || 0) + 1;
        const ev = new Event('submit');
        ev.target = formulario;
        this.dispatchEvent(ev);
        doc.dispatchEvent(ev);
    };
    const campo = no('input');
    campo._attrs.name = 'dataPrometida';
    campo.value = '2028-01-10';
    campo.form = formulario;
    formulario.appendChild(campo);

    const check = no('input');
    check.type = 'checkbox';
    check._attrs.name = 'urgente';
    check.checked = urgenteMarcado;
    formulario.appendChild(check);

    const dialogo = no('dialog');
    dialogo.open = true;
    dialogo.close = () => { dialogo.open = false; };

    const zona = no('div');
    zona.dataset.conflitoCalendario = 'true';
    const confirmar = no('button');
    confirmar.dataset.conflitoConfirmar = 'true';
    confirmar.disabled = true;
    const rodape = no('div');
    rodape.appendChild(confirmar);
    const raiz = no('div');
    raiz.dataset.conflitoUrl = '/mapos/calendarioDisponibilidade';
    raiz.dataset.conflitoData = '2028-01-10';
    raiz.dataset.conflitoMes = '2028-01';
    raiz.dataset.conflitoOs = '0';
    raiz.dataset.conflitoSugestao = '2028-01-11';
    raiz.appendChild(zona);
    rodape.appendChild(raiz);
    dialogo.appendChild(rodape);
    doc.body.appendChild(dialogo);
    doc.body.appendChild(formulario);

    const { default: iniciar } = await import('../../assets/js/modules/os/compromisso-conflito.js');
    let erro = null;
    let api = null;
    try {
        api = iniciar(raiz, { buscar: async () => payload(dias) });
    } catch (e) {
        erro = e;
    }
    for (let i = 0; i < 6; i++) await Promise.resolve();
    return { api, erro, raiz, zona, formulario, campo, dialogo, confirmar, check };
}

function clickDia(zona, iso) {
    const botao = buscar(zona, `[data-conflito-dia="${iso}"]`)[0];
    if (!botao) return null;
    const ev = new Event('click');
    ev.target = { closest: (sel) => (matches(botao, sel) ? botao : null) };
    zona.dispatchEvent(ev);
    return botao;
}

const textoCelula = (n) => (n ? n.children.map((c) => c.textContent).join(' ') : '');

test('A0 — o módulo inicializa sem ReferenceError e o clique aplica a data', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10'), '2028-01-11': dia('2028-01-11') } });
    assert.equal(c.erro, null, 'iniciar() não pode lançar');
    assert.ok(c.api, 'o módulo devolve a API do calendário');
    clickDia(c.zona, '2028-01-11');
    assert.equal(c.campo.value, '2028-01-11', 'o clique em dia elegível aplica a data');
});

test('A1 — grade com sete colunas, cabeçalho horizontal e botões reais', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10'), '2028-01-11': dia('2028-01-11') } });
    const grade = buscar(c.zona, '.calendario-conflito-grade')[0];
    assert.ok(grade, 'a grade usa a classe escopada');
    assert.match(grade.className, /grid grid-cols-7/, 'classe escopada + utilitário do bundle');
    const cab = buscar(grade, '.calendario-conflito-cabecalho');
    assert.equal(cab.length, 7);
    assert.deepEqual(cab.map((x) => x.textContent), ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb']);
    const celulas = buscar(grade, '[data-conflito-dia]');
    assert.equal(celulas.length, 31);
    assert.equal(grade.getAttribute('role'), 'group');
    assert.ok(celulas.every((x) => x.tagName === 'BUTTON' && x.type === 'button'), 'cada dia é botão real (teclado)');
    assert.ok(celulas.every((x) => x.getAttribute('aria-label')), 'cada dia tem nome acessível com a causa');
});

test('A2 — dia passado desabilitado, com rótulo próprio e nunca com vaga', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10'), '2028-01-09': dia('2028-01-09', { data_passada: true, vagas: 2 }) } });
    const b = buscar(c.zona, '[data-conflito-dia="2028-01-09"]')[0];
    assert.equal(b.getAttribute('aria-disabled'), 'true');
    assert.match(textoCelula(b), /no passado/);
    assert.doesNotMatch(textoCelula(b), /vaga/);
    clickDia(c.zona, '2028-01-09');
    assert.equal(c.campo.value, '2028-01-10', 'clique em data passada não muda a promessa');
    assert.match(buscar(c.zona, '[data-conflito-aviso]')[0].textContent, /A data informada está no passado/);
});

test('A3 — elegibilidade por causa: lotado e não útil bloqueados com a frase certa', async () => {
    const c = await montar({ dias: {
        '2028-01-10': dia('2028-01-10'),
        '2028-01-11': dia('2028-01-11', { esgotado: true, vagas: 0, ocupacao: 3 }),
        '2028-01-12': dia('2028-01-12', { util: false }),
        '2028-01-13': dia('2028-01-13'),
    } });
    const st = {};
    for (const d of ['2028-01-10', '2028-01-11', '2028-01-12', '2028-01-13']) {
        st[d] = buscar(c.zona, `[data-conflito-dia="${d}"]`)[0].getAttribute('aria-disabled');
    }
    assert.deepEqual(st, { '2028-01-10': 'false', '2028-01-11': 'true', '2028-01-12': 'true', '2028-01-13': 'false' });
    clickDia(c.zona, '2028-01-11');
    assert.match(buscar(c.zona, '[data-conflito-aviso]')[0].textContent, /As vagas deste dia foram preenchidas/);
    clickDia(c.zona, '2028-01-12');
    assert.match(buscar(c.zona, '[data-conflito-aviso]')[0].textContent, /não recebem compromisso/);
});

test('A4 — hoje sem urgência não é escolha; urgência libera o próprio dia', async () => {
    const dias = { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-11': dia('2028-01-11', { e_hoje: true }) };
    const sem = await montar({ dias });
    clickDia(sem.zona, '2028-01-11');
    assert.equal(sem.campo.value, '2028-01-10', 'sem urgência a data não é aplicada');
    assert.match(buscar(sem.zona, '[data-conflito-aviso]')[0].textContent, /somente para serviços urgentes/);

    const com = await montar({ dias, urgenteMarcado: true });
    clickDia(com.zona, '2028-01-11');
    assert.equal(com.campo.value, '2028-01-11', 'com urgência declarada o próprio dia vale');
});
