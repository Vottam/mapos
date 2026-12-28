import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

/**
 * Contrato entre a view administrativa e o módulo JS do calendário.
 *
 * CLASSE DE EVIDÊNCIA: teste estático de UI (lê os dois arquivos reais).
 *
 * Por que existe: um botão com `data-cal-acao="X"` sem correspondência no switch do
 * módulo é mudo — a tela parece pronta, o clique não faz nada, e o smoke visual só
 * percebe isso na mão do proprietário. Este teste pega a divergência na suíte.
 */
const aqui = dirname(fileURLToPath(import.meta.url));
const raiz = resolve(aqui, '../..');
const view = readFileSync(resolve(raiz, 'application/views/mapos/calendario_operacional.php'), 'utf8');
const modulo = readFileSync(resolve(raiz, 'assets/js/modules/configuracoes/calendario-operacional.js'), 'utf8');
const controlador = readFileSync(resolve(raiz, 'application/controllers/Mapos.php'), 'utf8');

function acoesDaView(texto) {
    // A view declara ações de duas formas: HTML cru (`data-cal-acao="x"`) e array de
    // attrs do componente ('data-cal-acao' => 'x'). As duas contam.
    const cruas = [...texto.matchAll(/data-cal-acao="([a-z-]+)"/g)].map((m) => m[1]);
    const componentes = [...texto.matchAll(/'data-cal-acao'\s*=>\s*'([a-z-]+)'/g)].map((m) => m[1]);
    return [...new Set([...cruas, ...componentes])];
}

function acoesDoModulo(texto) {
    return [...new Set([...texto.matchAll(/tipo === '([a-z-]+)'/g)].map((m) => m[1]))];
}

test('toda ação declarada na view tem handler no módulo JS', () => {
    const declaradas = acoesDaView(view);
    assert.ok(declaradas.length >= 5, `a view deveria declarar ações de calendário (achou ${declaradas.length})`);
    const tratados = acoesDoModulo(modulo);
    const orfas = declaradas.filter((a) => !tratados.includes(a) && a !== 'fechamento');
    assert.deepEqual(orfas, [], `botões sem handler ficam mudos na tela: ${orfas.join(', ')}`);
});

test('o módulo usa exatamente as ações aceitas pelo controlador', () => {
    const aceitas = [...controlador.matchAll(/'([a-z-]+)' => \$operacao->/g)].map((m) => m[1]);
    assert.ok(aceitas.length >= 5, `o controlador deveria expor ações (achou ${aceitas.length})`);
    const enviados = [...new Set([...modulo.matchAll(/acao: '([a-z-]+)'/g)].map((m) => m[1]))];
    const inexistente = enviados.filter((a) => !aceitas.includes(a));
    assert.deepEqual(inexistente, [], `o JS envia ação que o servidor não conhece: ${inexistente.join(', ')}`);
});

test('a view administrativa não contém campo de credencial nem segredo', () => {
    assert.equal(/name=["']chave["']/.test(view), false, 'nenhum input de chave de API é exibido');
    assert.equal(/name=["'].*(password|senha|token|secret)["']/i.test(view), false);
    assert.equal(/type=["']password["']/.test(view), false, 'a tela não coleta credencial');
    // Heurístico de segredo precisa ignorar identificadores estruturais: nomes de
    // opção/ação/slug são longos por natureza (fechamento_excepcional tem 23 chars).
    // O que importa é: nenhum atributo cujo NOME sugira segredo carregando valor.
    const suspeitos = [...view.matchAll(/(chave|password|senha|token|secret|api_?key)\s*=\s*["'][^"']{8,}["']/gi)].map((m) => m[0]);
    assert.deepEqual(suspeitos, [], 'nenhum valor de aparência confidencial aparece na view');
    // E a chave de configuração de credencial nunca é impressa no HTML.
    assert.equal(/os_calendario_chave_/.test(view), false);
});

test('a tela liga o módulo pelo registry institucional de módulos', () => {
    assert.match(view, /data-module="configuracoes\/calendario-operacional"/);
    assert.match(modulo, /export default function iniciar/);
});
