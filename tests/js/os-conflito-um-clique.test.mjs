// Prova comportamental do um-clique (Unidade B) sem navegador: um DOM mínimo executa o
// módulo REAL (assets/js/modules/os/compromisso-conflito.js) e verifica que um clique em
// uma data elegível aplica a promessa E reenvia o formulário, com guarda de duplo envio.
//
// Por que existe: o E2E em navegador real é a prova de comportamento; este trava o
// mecanismo em CI. Ele já pegou um ReferenceError real (`aplicando` usado sem declarar),
// que `node --check` não vê e que quebrava silenciosamente o um-clique no navegador.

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
    // seletores simples usados pelo módulo: tag + .classe + [attr="valor"] + pseudo :checked/:disabled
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
globalThis.HTMLElement = function HTMLElement() {};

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
        // o navegador dispara o evento submit no requestSubmit()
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
    const api = iniciar(raiz, { buscar: async () => payload(dias) });
    for (let i = 0; i < 6; i++) await Promise.resolve();
    return { api, raiz, zona, formulario, campo, dialogo, confirmar, check };
}

function clickDia(zona, iso) {
    const botao = buscar(zona, `[data-conflito-dia="${iso}"]`)[0];
    if (!botao) return null;
    const ev = new Event('click');
    ev.target = { closest: (sel) => (matches(botao, sel) ? botao : null) };
    zona.dispatchEvent(ev);
    return botao;
}

test('B1 — um clique em data elegível aplica a promessa e reenvia o formulário', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-12': dia('2028-01-12') } });
    assert.equal(c.formulario._submits || 0, 0, 'nada é enviado sem clique');
    clickDia(c.zona, '2028-01-12');
    assert.equal(c.campo.value, '2028-01-12', 'a data escolhida entra no campo');
    assert.equal(c.formulario._submits, 1, 'o reenvio acontece no mesmo clique');
});

test('B1a — sucesso só é mostrado depois do servidor: modal não fecha antes do POST voltar', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-12': dia('2028-01-12') } });
    clickDia(c.zona, '2028-01-12');
    assert.equal(c.dialogo.open, true, 'fechar antes da resposta fingiria sucesso (era o defeito anterior)');
});

test('B1b — reenvio dispara o evento submit do formulário (CSRF/token seguem no POST)', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-12': dia('2028-01-12') } });
    let visto = 0;
    c.formulario.addEventListener('submit', () => { visto += 1; });
    clickDia(c.zona, '2028-01-12');
    assert.equal(visto, 1, 'o reenvio é um submit real, não uma gravação paralela');
});

test('B2 — segundo clique não reenvia (proteção de duplo clique)', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-12': dia('2028-01-12'), '2028-01-13': dia('2028-01-13') } });
    clickDia(c.zona, '2028-01-12');
    clickDia(c.zona, '2028-01-13');
    assert.equal(c.formulario._submits, 1, 'exatamente um POST por tentativa');
    assert.equal(c.campo.value, '2028-01-12', 'a primeira escolha conclui a tentativa');
});

test('B3 — data inelegível não envia nada e explica a causa real', async () => {
    const c = await montar({ dias: {
        '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }),
        '2028-01-09': dia('2028-01-09', { data_passada: true }),
        '2028-01-08': dia('2028-01-08', { util: false }),
    } });
    clickDia(c.zona, '2028-01-09');
    assert.equal(c.formulario._submits || 0, 0);
    assert.equal(c.campo.value, '2028-01-10', 'data passada não altera a promessa');
    assert.match(buscar(c.zona, '[data-conflito-aviso]')[0].textContent, /A data informada está no passado/);
    clickDia(c.zona, '2028-01-08');
    assert.match(buscar(c.zona, '[data-conflito-aviso]')[0].textContent, /não recebem compromisso/);
    assert.equal(c.formulario._submits || 0, 0);
});

test('B4 — hoje sem urgência não conclui o salvamento; com urgência conclui', async () => {
    const sem = await montar({ dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-11': dia('2028-01-11', { e_hoje: true }) } });
    clickDia(sem.zona, '2028-01-11');
    assert.equal(sem.formulario._submits || 0, 0, 'hoje exige urgência');
    assert.match(buscar(sem.zona, '[data-conflito-aviso]')[0].textContent, /somente para serviços urgentes/);

    const com = await montar({ urgenteMarcado: true, dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-11': dia('2028-01-11', { e_hoje: true }) } });
    clickDia(com.zona, '2028-01-11');
    assert.equal(com.formulario._submits, 1, 'urgência autoriza o próprio dia');
});

test('B5 — botão confirmar não duplica o envio já feito', async () => {
    const c = await montar({ dias: { '2028-01-10': dia('2028-01-10', { esgotado: true, vagas: 0, ocupacao: 3 }), '2028-01-12': dia('2028-01-12') } });
    clickDia(c.zona, '2028-01-12');
    assert.equal(c.formulario._submits, 1);
    c.confirmar.disabled = false;
    const ev = new Event('click');
    ev.target = { closest: (sel) => (matches(c.confirmar, sel) ? c.confirmar : null) };
    c.confirmar.dispatchEvent(ev);
    assert.equal(c.formulario._submits, 1);
});
