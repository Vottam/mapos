// HOM-12 / HOM-15 — contrato da identidade visual de urgência.
//
// Por que existe: a homologação mostrou OS urgente pintada de VERDE no calendário (OS
// 1296/1302), porque a cor vinha exclusivamente do status. A correção não é "trocar uma
// classe no HTML" — é o contrato de que urgência tem cor PRÓPRIA em toda superfície e de
// que status e atraso continuam existindo. Este arquivo trava isso em CI:
//  - o módulo real marca o evento como `urgencia` e mantém o resto do status legível;
//  - o registro de dias urgentes nasce da resposta do servidor (não de estado global);
//  - o CSS servido (assets/dist) contém as regras usadas pelo JS/PHP, com as variáveis
//    dos três temas. Verificar só a existência da classe no HTML é o que já falhou antes.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { criarRegistroDeUrgencias, classNamesDoEvento } from '../../assets/js/modules/painel/painel.js';

const ler = (caminho) => readFile(new URL(caminho, import.meta.url), 'utf8');

test('evento urgente recebe a variante de urgência sem perder o status', () => {
    const props = { variante: 'success', status: 'Faturado', urgente: true, atrasado: true };
    const classes = classNamesDoEvento({ extendedProps: props });
    assert.ok(classes.includes('evento-urgencia'), 'HOM-12: cor própria da urgência');
    assert.ok(!classes.includes('evento-success'), 'urgência não é pintada pela cor do status');
    assert.ok(classes.includes('evento-status-success'), 'o status continua distinguível (classe espelho)');
    assert.ok(classes.includes('fc-list-event-urgencia'), 'a agenda em lista usa o mesmo marcador');
});

test('sem urgência a cor continua sendo a do status', () => {
    assert.deepEqual(classNamesDoEvento({ extendedProps: { variante: 'roxo' } }), ['evento-roxo']);
    assert.deepEqual(classNamesDoEvento({}), ['evento-neutral']);
});

test('registro de dias urgentes vem do feed e cobre só os dias com urgência', () => {
    const r = criarRegistroDeUrgencias();
    r.atualizar([
        { start: '2026-12-25', extendedProps: { urgente: true } },
        { start: '2026-12-26', extendedProps: { urgente: false } },
        { start: '2026-12-27T00:00:00', extendedProps: { urgente: true } },
        { start: '2026-12-28' },
    ]);
    assert.equal(r.tem('2026-12-25'), true);
    assert.equal(r.tem('2026-12-27'), true, 'datetime também precisa ser reconhecido');
    assert.equal(r.tem('2026-12-26'), false, 'urgência não se propaga para o dia vizinho');
    assert.equal(r.tem('2026-12-28'), false, 'sem a marca não há suposição');
    r.atualizar([{ start: '2027-01-04', extendedProps: { urgente: true } }]);
    assert.equal(r.tem('2026-12-25'), false, 're-carga do calendário substitui o registro');
});

test('OS urgente sem compromisso estruturado também entra no registro', async () => {
    const helper = await ler('../../application/helpers/painel_helper.php');
    assert.match(helper, /\$situacao\['urgente'\] \|\| \(int\) \(\$os->urgente \?\? 0\) === 1/,
        'HOM-12: OS marcada como urgente pelo fluxo antigo continua visível');
    // O feed entrega o FATO (`urgente`), não uma cor: `variante` continua sendo a do
    // status, e quem escolhe a identidade visual é o cliente (classNamesDoEvento).
    // Asserções literais aqui já pegaram regressão real: sobrescrever `variante`
    // apagava a informação de status do payload.
    assert.match(helper, /\$evento\['extendedProps'\]\['urgente'\] = \(bool\) \$situacao\['urgente'\]/);
    assert.doesNotMatch(helper, /\$evento\['extendedProps'\]\['variante'\] = 'urgencia'/,
        'urgência não substitui a variante de status no feed');
    assert.match(helper, /'varianteEvento' => \(int\) \(\$os->urgente \?\? 0\) === 1 \? 'urgencia' : \$pill\['variant'\]/,
        'o feed da lista também entrega a marca de urgência');
});

test('CSS servido contém a identidade de urgência em todos os temas', async () => {
    const css = await ler('../../assets/dist/app.css');
    // `.os-data-prometida-atraso` SAIU desta lista por determinação expressa do
    // proprietário (missão TERMINAL_COMMITMENT_LIFECYCLE_FIX, §10): o texto visível
    // "atrasada" foi removido do badge da listagem geral, onde a urgência é
    // identificada pelo raio e pela identidade magenta. A asserção não foi
    // simplesmente apagada — ela foi substituída por duas mais específicas sobre o
    // contrato visual novo, logo abaixo.
    for (const regra of [
        '.painel-agenda .evento-urgencia',
        '.fc-daygrid-day-urgencia',
        '.fc-list-event-urgencia',
        '.os-data-prometida-urgente',
        '.os-data-prometida-valor',
    ]) {
        assert.ok(css.includes(regra), `${regra} não está no CSS servido`);
    }
    // Contrato visual novo do badge de urgência na listagem: raio e data na MESMA
    // linha, sem crescer a altura da linha nem invadir a coluna vizinha.
    assert.match(css, /\.os-data-prometida-urgente\{[^}]*flex-wrap:nowrap/,
        '§10: raio e data precisam ficar na mesma linha (flex-wrap: nowrap)');
    assert.match(css, /\.os-data-prometida-urgente\{[^}]*white-space:nowrap/,
        '§10: o badge de urgência não pode quebrar em duas linhas');
    // As variáveis efetivas, não só o nome da classe: era exatamente assim que o verde
    // aparecia mesmo com a classe certa no HTML.
    assert.match(css, /--color-urgencia:\s*#db2777/);
    // Tres temas definem a identidade: claro, escuro (que o Grafite herda) e o soft
    // proprio do Grafite. `soft` e `ink` aparecem em cada bloco de tema.
    assert.ok((css.match(/--mapos-urgencia-soft:/g) || []).length >= 3,
        'urgência precisa ter fundo próprio nos temas claro, escuro e Grafite');
    assert.ok((css.match(/--mapos-urgencia-ink:/g) || []).length >= 2,
        'urgência precisa ter texto próprio no claro e no escuro');
    assert.match(css, /--fc-event-text-color:\s*var\(--color-urgencia-ink\)/,
        'FullCalendar só pinta o título pela sua própria CSS variable');
});

test('urgência tem par de cores próprio em cada tema', async () => {
    const tokens = await ler('../../assets/src/tokens.css');
    // Compara-se o PAR (texto, fundo) dentro do MESMO bloco de tema, nao um hex isolado:
    // se o par de urgencia igualasse o de um status, a OS urgente voltaria a ser
    // indistinguivel desse status — que e exatamente o defeito homologado (OS 1296/1302
    // verdes). Blocos sem ao menos tres pares sao blocos parciais de tema de cor.
    const blocos = (tokens.match(/\{[^{}]*\}/g) || []).filter(
        (b) => (b.match(/--mapos-[a-z0-9]+-ink:/gi) || []).length >= 3,
    );
    assert.ok(blocos.length >= 2, 'esperava blocos de tema claro e escuro');
    const pares = (bloco) => {
        const softs = new Map([...bloco.matchAll(/--mapos-([a-z0-9]+)-soft:\s*(#[0-9a-f]{6})/gi)]
            .map((m) => [m[1].toLowerCase(), m[2].toLowerCase()]));
        const saida = new Map();
        for (const m of bloco.matchAll(/--mapos-([a-z0-9]+)-ink:\s*(#[0-9a-f]{6})/gi)) {
            const v = m[1].toLowerCase();
            if (softs.has(v)) { saida.set(v, `${m[2].toLowerCase()}/${softs.get(v)}`); }
        }
        return saida;
    };
    let comUrgencia = 0;
    for (const bloco of blocos) {
        const mapa = pares(bloco);
        const par = mapa.get('urgencia');
        if (par === undefined) { continue; }
        comUrgencia += 1;
        for (const [variante, valor] of mapa) {
            if (variante === 'urgencia') { continue; }
            assert.notEqual(valor, par, `urgencia reusa o par de ${variante}: ${par}`);
        }
    }
    assert.ok(comUrgencia >= 2, `urgencia precisa de par proprio em claro e escuro (achei ${comUrgencia})`);
    // Grafite redefine ao menos o fundo, para nao colidir com o cinza dos status do tema.
    assert.match(tokens, /--mapos-urgencia-soft:/);
});

test('a listagem de OS destaca a própria célula, sem coluna nova nem pill duplicado', async () => {
    const view = await ler('../../application/views/os/os.php');
    const colunas = [...view.matchAll(/\['id' => '([a-z_]+)'/g)].map((m) => m[1]);
    assert.equal(colunas.filter((c) => c.includes('urgent')).length, 0, 'HOM-15: nenhuma coluna adicional');
    assert.match(view, /osCelulaDataPrometida\(/, 'a célula Data Prometida carrega a marca');
    const helper = await ler('../../application/helpers/os_helper.php');
    assert.match(helper, /icon\('zap'/, 'ícone de raio com rótulo acessível');
    assert.match(helper, /class="os-data-prometida-urgente" title="/, 'a célula tem tooltip explicativo');
    // §10, determinação do proprietário: o texto VISÍVEL "atrasada" foi removido do
    // badge da listagem geral. A asserção que exigia `os-data-prometida-atraso` foi
    // substituída por duas mais fortes: o texto visível não pode voltar, e a
    // INFORMAÇÃO de atraso tem de continuar existindo — no tooltip acessível.
    assert.doesNotMatch(helper, /class="os-data-prometida-atraso"/,
        '§10: o texto visível "atrasada" não deve voltar ao badge da listagem');
    assert.match(helper, /OS urgente com promessa vencida: urgência e atraso são fatos separados/,
        '§10: a informação de atraso precisa ser preservada no tooltip acessível');
    // E a causa raiz do falso atraso: a célula consulta a fonte canônica, que
    // reconhece encerramento operacional, e não mais uma comparação de data solta.
    assert.match(helper, /Os_encerramento_operacional::promessaVencida\(/,
        'o atraso ativo sai da fonte canônica, que interrompe a contagem nos três estados terminais');
});

test('urgência não altera as cores de status existentes', async () => {
    const css = await ler('../../assets/dist/app.css');
    for (const variante of ['success', 'info', 'warning', 'danger', 'neutral', 'azulescuro', 'roxo']) {
        assert.ok(css.includes(`.painel-agenda .evento-${variante}`), `${variante} sumiu do CSS`);
    }
});
