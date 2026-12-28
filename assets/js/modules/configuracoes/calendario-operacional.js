import { post } from '../../lib/http.js';
import { mostrarToast } from '../../lib/toast.js';

/**
 * Calendário operacional inteligente.
 *
 * Responsabilidades da view:
 * - salvar configuração dos provedores (sem credenciais: os públicos não pedem);
 * - testar conexão/importar ano sem jamais ligar e-mail/Telegram;
 * - mudar funcionamento ABERTO/FECHADO/capacidade específica, enviar POST com
 *   CSRF via `../../lib/http.js` (a mesma origem institucional);
 * - preservar mensagem de conflito do backend; nunca mover OS no cliente;
 * - reconsultar a grade após uma gravação para refletir o estado real do banco.
 *
 * Não há regra comercial aqui: a decisão efetiva é do serviço/backend.
 */

export function respostaValida(payload) {
    return Boolean(payload && typeof payload === 'object' && typeof payload.ok === 'boolean');
}

export function dadosFuncionamento(data, funcionamento, capacidade = '') {
    return { acao: 'funcionamento', data, funcionamento, capacidade };
}

function texto(elemento, valor) {
    if (elemento) elemento.textContent = String(valor ?? '');
}

function criarTexto(doc, tag, classe, valor) {
    const item = doc.createElement(tag);
    item.className = classe;
    item.textContent = String(valor ?? '');
    return item;
}

export default function iniciar(raiz, { doc = document } = {}) {
    const url = raiz.dataset.urlAcao ?? '';
    const urlGrade = raiz.dataset.urlGrade ?? '';
    const anoAtual = Number(raiz.dataset.ano) || new Date().getFullYear();
    const status = raiz.querySelector('[data-cal-status]');
    const statusTexto = (mensagem, erro = false) => {
        if (!status) return;
        status.replaceChildren();
        status.appendChild(criarTexto(doc, 'p', erro ? 'text-body-sm text-danger-ink' : 'text-body-sm text-success-ink', mensagem));
    };

    async function acao(dados) {
        statusTexto('Salvando…');
        try {
            const payload = await post(url, dados);
            if (!respostaValida(payload)) throw new Error('Resposta inválida do servidor.');
            const mensagem = payload.mensagem ?? payload.message ?? 'Alteração concluída.';
            const conflitos = Array.isArray(payload.conflitos) ? payload.conflitos : [];
            const alertas = Array.isArray(payload.compromissos_afetados) ? payload.compromissos_afetados : [];
            let final = mensagem;
            if (conflitos.length > 0) {
                final += ` Há ${conflitos.length} compromisso(s) preservado(s) que precisam de revisão; nenhuma data foi deslocada.`;
            }
            if (alertas.length > 0) {
                final += ` Foram preservadas ${alertas.length} promessa(s) existente(s).`;
            }
            statusTexto(final);
            mostrarToast({ mensagem: final, variante: conflitos.length ? 'warning' : 'success' }, doc);
            return payload;
        } catch (erro) {
            const mensagem = erro?.message ?? 'Não foi possível gravar a alteração.';
            statusTexto(mensagem, true);
            mostrarToast({ mensagem, variante: 'error' }, doc);
            return null;
        }
    }

    function valorCapacidade(data) {
        return raiz.querySelector(`[data-cal-capacidade="${CSS.escape(data)}"]`)?.value?.trim() ?? '';
    }

    function atualizarLinha(data, payload) {
        const linha = raiz.querySelector(`[data-cal-linha="${CSS.escape(data)}"]`);
        if (!linha || !payload) return;
        const estado = String(payload.funcionamento ?? '');
        if (estado === 'aberto' || estado === 'fechado') linha.dataset.funcionamentoAtual = estado;
        const badge = linha.querySelector('[data-cal-condicao]');
        if (badge && estado) {
            badge.textContent = estado === 'aberto' ? 'Aberto' : 'Fechado';
            badge.classList.toggle('border-success-ink', estado === 'aberto');
            badge.classList.toggle('text-success-ink', estado === 'aberto');
            badge.classList.toggle('text-muted', estado !== 'aberto');
        }
    }

    function recarregarGrade(ano = anoAtual) {
        const qs = new URLSearchParams({ ano: String(ano) });
        // GET da página inteira usa render do servidor como fonte da verdade; a
        // navegação não cria promessa nem altera dado além da ação já gravada.
        window.location.assign(`${urlGrade}?${qs.toString()}`);
    }

    raiz.addEventListener('click', async (evento) => {
        const botao = evento.target.closest?.('[data-cal-acao]');
        if (!botao || !raiz.contains(botao)) return;
        evento.preventDefault();
        const tipo = botao.dataset.calAcao;
        const data = botao.dataset.data ?? '';
        const provedor = botao.dataset.provedor ?? '';
        const ano = Number(botao.dataset.ano || anoAtual);

        if (tipo === 'salvar-configuracao') {
            // Botão da seção de provedores: persiste principal/alternativo atuais +
            // importação automática + endpoint personalizado.
            const cfg = await acao({
                acao: 'configurar',
                provedor: raiz.dataset.provedorPrincipal || '',
                provedor_alternativo: raiz.dataset.provedorAlternativo ?? '',
                importacao_automatica: raiz.querySelector('[data-cal-automatico]')?.checked ? '1' : '0',
                endpoint: raiz.querySelector('#cal-endpoint')?.value?.trim() ?? '',
            });
            if (cfg?.ok) recarregarGrade(anoAtual);
            return;
        }
        if (tipo === 'principal') {
            const automatica = raiz.querySelector('[data-cal-automatico]')?.checked ? '1' : '0';
            const endpoint = raiz.querySelector('#cal-endpoint')?.value?.trim() ?? '';
            const cfg = await acao({ acao: 'configurar', provedor, provedor_alternativo: raiz.dataset.provedorAlternativo ?? '', importacao_automatica: automatica, endpoint });
            if (cfg?.ok) recarregarGrade(anoAtual);
            return;
        }
        if (tipo === 'alternativa' || tipo === 'alternativa-remover') {
            const estado = raiz.dataset.provedorPrincipal || 'brasilapi';
            const automatica = raiz.querySelector('[data-cal-automatico]')?.checked ? '1' : '0';
            const alternativo = tipo === 'alternativa' ? provedor : '';
            const cfg = await acao({ acao: 'configurar', provedor: estado, provedor_alternativo: alternativo, importacao_automatica: automatica });
            if (cfg?.ok) recarregarGrade(anoAtual);
            return;
        }
        if (tipo === 'testar') {
            await acao({ acao: 'testar', provedor, ano });
            return;
        }
        if (tipo === 'importar') {
            const ok = window.confirm(`Importar calendário de ${ano}? A importação preserva decisões administrativas e promessas existentes.`);
            if (!ok) return;
            const resultado = await acao({ acao: 'importar', ano });
            if (resultado?.ok) recarregarGrade(ano);
            return;
        }
        if (tipo === 'funcionamento') {
            const resultado = await acao(dadosFuncionamento(data, botao.dataset.condicao, valorCapacidade(data)));
            if (resultado?.ok) atualizarLinha(data, resultado);
            return;
        }
        if (tipo === 'capacidade') {
            const capacidade = valorCapacidade(data);
            const condicao = raiz.querySelector(`[data-cal-linha="${CSS.escape(data)}"]`)?.dataset.funcionamentoAtual || 'aberto';
            if (condicao === 'fechado') {
                statusTexto('O dia está fechado. Defina Aberto antes de configurar uma capacidade excepcional.', true);
                return;
            }
            if (!capacidade || Number(capacidade) < 1) {
                statusTexto('Informe uma capacidade excepcional positiva, ou deixe vazio para usar a padrão.', true);
                return;
            }
            const resultado = await acao(dadosFuncionamento(data, 'aberto', capacidade));
            if (resultado?.ok) recarregarGrade(anoAtual);
            return;
        }
        if (tipo === 'limpar') {
            const ok = window.confirm('Limpar a decisão administrativa? A classificação oficial (quando houver) será preservada.');
            if (!ok) return;
            const resultado = await acao({ acao: 'limpar', data });
            if (resultado?.ok) recarregarGrade(anoAtual);
        }
    });

    raiz.querySelector('[data-cal-fechar]')?.addEventListener('submit', async (evento) => {
        evento.preventDefault();
        const form = evento.currentTarget;
        const valores = Object.fromEntries(new FormData(form).entries());
        const resultado = await acao({ acao: 'fechar', ...valores });
        if (resultado?.ok) recarregarGrade(anoAtual);
    });

    // Localização/fuso: mesma chamada de configurar, sem chave de credencial.
    raiz.querySelector('[data-cal-local]')?.addEventListener('submit', async (evento) => {
        evento.preventDefault();
        const valores = Object.fromEntries(new FormData(evento.currentTarget).entries());
        const automatica = raiz.querySelector('[data-cal-automatico]')?.checked ? '1' : '0';
        const cfg = await acao({ acao: 'configurar', ...valores, importacao_automatica: automatica });
        if (cfg?.ok) recarregarGrade(anoAtual);
    });
}
