// Modal de conflito de disponibilidade da OS.
//
// A disponibilidade mostrada enquanto o operador preenche a OS é INFORMATIVA: a
// reserva só acontece no salvamento. Se a última vaga do dia for ocupada por outra
// OS (ou se o dia deixou de ser útil) entre a leitura e o envio, este módulo
// apresenta o conflito sem tocar no que já foi digitado: nenhuma data é trocada
// silenciosamente, nenhum campo é reescrito e nada é enviado por trás do operador.
//
// Fluxo (requisito §3):
//   1. o calendário do mês é lido de `mapos/calendarioDisponibilidade` (o servidor
//      é a autoridade; nenhuma regra de capacidade é recalculada aqui);
//   2. o operador escolhe outro dia, ou aceita a próxima data disponível indicada
//      pelo servidor como SUGESTÃO (o sistema sugere, o humano confirma);
//   3. a escolha só é aplicada ao campo `dataPrometida` depois do clique em
//      "Usar a data selecionada" (confirmação explícita);
//   4. fechar sem confirmar devolve o foco ao formulário com os dados intactos;
//   5. o envio subsequente revalida no servidor (nada aqui reserva vaga).
//
// Todo texto vindo da API entra por textContent; nenhuma resposta vira HTML.

import { get } from '../../lib/http.js';
import { normalizarData, nomeDoDia } from './compromisso.js';

const MESES = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

/** Valida o shape mínimo de `calendarioDisponibilidade`. */
export function respostaCalendarioValida(payload) {
    if (payload === null || typeof payload !== 'object' || Array.isArray(payload)) {
        return false;
    }
    if (payload.ok !== true || typeof payload.dias !== 'object' || payload.dias === null) {
        return false;
    }
    const chaves = Object.keys(payload.dias);

    return chaves.length === 0 || chaves.every((c) => normalizarData(c) !== null);
}

/** AAAA-MM do mês seguinte (navegação do calendário). */
export function mesSeguinte(ym, sentido = 1) {
    const m = /^(\d{4})-(0[1-9]|1[0-2])$/.exec(String(ym ?? ''));
    if (!m) {
        return '';
    }
    let ano = Number(m[1]);
    let mes = Number(m[2]) + sentido;
    while (mes < 1) {
        mes += 12;
        ano -= 1;
    }
    while (mes > 12) {
        mes -= 12;
        ano += 1;
    }

    return `${ano}-${String(mes).padStart(2, '0')}`;
}

/** Rótulo curto do dia, sempre com texto (nunca só cor). */
export function rotuloDoDia(dia) {
    if (!dia || typeof dia !== 'object') {
        return 'sem leitura';
    }
    // Data passada nunca anuncia vaga: não é dia em que se possa prometer, e a
    // frase de vaga levaria o operador a escolher uma data que o servidor recusa.
    if (dataPassada(dia)) {
        return 'no passado';
    }
    if (dia.feriado && dia.feriado.nome) {
        const abrangencia = { nacional: 'nacional', estadual: 'estadual', municipal: 'municipal', empresa: 'da empresa' }[dia.feriado.tipo === 'fechamento' ? 'empresa' : (dia.feriado.abrangencia || 'nacional')] || '';
        return `${dia.feriado.nome}${abrangencia ? ' — ' + abrangencia : ''}`;
    }
    if (!dia.util) {
        return 'não útil';
    }
    if (dia.capacidade_valida === false) {
        return 'capacidade não configurada';
    }
    if (ehHoje(dia)) {
        return 'só com urgência';
    }
    if (dia.esgotado) {
        return 'sem vaga';
    }
    if (dia.excedido) {
        return `capacidade excedida (${dia.ocupacao}/${dia.capacidade})`;
    }
    if (typeof dia.vagas === 'number') {
        return `${dia.vagas} vaga${dia.vagas === 1 ? '' : 's'}`;
    }

    return 'aberto';
}

/**
 * Mensagem que nomeia a CAUSA REAL da inelegibilidade. O modal e o aviso do
 * calendário usam este contrato: "vagas preenchidas" só aparece quando o dia
 * efetivamente ficou sem vaga (requisito §10 da missão de homologação).
 *
 * @returns {{codigo: string, texto: string}|null} null quando o dia é escolha válida
 */
export function motivoDeInelegibilidade(dia, urgente = false) {
    if (!dia || typeof dia !== 'object') {
        return { codigo: 'sem_leitura', texto: 'Sem leitura do calendário para esta data.' };
    }
    if (dataPassada(dia)) {
        return { codigo: 'data_passada', texto: 'A data informada está no passado.' };
    }
    if (dia.capacidade_valida === false) {
        return { codigo: 'cobertura_insuficiente', texto: 'Calendário operacional ainda não preparado para esta data.' };
    }
    if (urgente) {
        return null;
    }
    if (ehHoje(dia)) {
        return { codigo: 'urgencia_necessaria', texto: 'Esta data está disponível somente para serviços urgentes.' };
    }
    if (!dia.util) {
        const tipo = (dia.feriado && dia.feriado.tipo) || (dia.feriado ? 'feriado' : 'nao_util');
        if (tipo === 'fechamento') {
            return { codigo: 'dia_fechado', texto: 'A oficina não terá funcionamento nesta data.' };
        }
        if (dia.feriado && dia.feriado.nome) {
            return { codigo: 'dia_feriado', texto: `Feriado: ${dia.feriado.nome}.` };
        }
        return { codigo: 'dia_nao_util', texto: 'Sábado e domingo não recebem compromisso.' };
    }
    if (dia.esgotado) {
        return { codigo: 'capacidade_esgotada', texto: 'As vagas deste dia foram preenchidas.' };
    }

    return null;
}

/**
 * O dia pode ser escolhido como promessa? Feriado, fim de semana e dia lotado não
 * podem como OS normal; a urgência é a exceção escolhida pelo operador (o checkbox
 * do formulário é quem autoriza, e o servidor revalida).
 *
 * Data passada NUNCA é escolha, com ou sem urgência: ontem não volta a ter vaga, e
 * o serviço recusa `data_passada` na escrita — o calendário não pode oferecer o que
 * o backend vai recusar (requisito §9 da missão de homologação).
 *
 * "Hoje" recebe promessa nova somente mediante urgência manual (regra aprovada do
 * proprietário): sem urgência marcada, a célula fica ineligible e explica o motivo.
 */
export function podeEscolherNormal(dia, urgente = false) {
    if (!dia || typeof dia !== 'object') {
        return false;
    }
    if (dataPassada(dia)) {
        return false;
    }
    if (ehHoje(dia) && !urgente) {
        return false;
    }
    if (urgente) {
        // Urgência pode exceder capacidade e marcar dia não útil; capacidade
        // inexistente continua sendo falha de configuração, não exceção.
        return dia.capacidade_valida !== false;
    }

    return dia.util === true && dia.capacidade_valida !== false && dia.esgotado !== true;
}

/** Fato de calendário vindo do servidor: dia anterior ao dia operacional. */
export function dataPassada(dia) {
    return Boolean(dia && typeof dia === 'object' && dia.data_passada === true);
}

/** Fato de calendário vindo do servidor: é o próprio dia operacional. */
export function ehHoje(dia) {
    return Boolean(dia && typeof dia === 'object' && dia.e_hoje === true);
}

/**
 * Células do mês a partir da resposta do servidor. Dias fora do mês vêm como
 * null para manter o alinhamento da grade (domingo a sábado).
 *
 * @returns {{cabeçalho:string[], celulas:Array<object|null>, titulo:string, cobertura:object}}
 */
export function montarMes(payload) {
    const dias = (payload && payload.dias) || {};
    const ano = Number(payload?.ano) || 0;
    const mes = Number(payload?.mes) || 0;
    if (!ano || !mes) {
        return { cabecalho: [], celulas: [], titulo: '', cobertura: payload?.cobertura || null, localizacao: payload?.localizacao || null };
    }

    const primeiroDia = new Date(Date.UTC(ano, mes - 1, 1));
    const deslocamento = primeiroDia.getUTCDay();
    const ultimoDia = new Date(Date.UTC(ano, mes, 0)).getUTCDate();

    const celulas = [];
    for (let i = 0; i < deslocamento; i++) {
        celulas.push(null);
    }
    for (let d = 1; d <= ultimoDia; d++) {
        const iso = `${ano}-${String(mes).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
        celulas.push({ ...(dias[iso] || { data: iso }), data: iso });
    }
    while (celulas.length % 7 !== 0) {
        celulas.push(null);
    }

    return {
        cabecalho: ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'],
        celulas,
        titulo: `${MESES[mes - 1]} de ${ano}`,
        cobertura: payload?.cobertura || null,
        localizacao: payload?.localizacao || null,
    };
}

/** Primeira data com vaga normal no mês, começando depois de $aPartirDe. */
export function primeiraDisponivelDoMes(payload, aPartirDe, urgente = false) {
    const dias = (payload && payload.dias) || {};
    const chaves = Object.keys(dias).filter((c) => normalizarData(c) !== null).sort();
    for (const chave of chaves) {
        if (aPartirDe && chave <= aPartirDe) {
            continue;
        }
        if (podeEscolherNormal(dias[chave], urgente)) {
            return chave;
        }
    }

    return null;
}

function elemento(nome, classes, texto) {
    const no = document.createElement(nome);
    if (classes) {
        no.className = classes;
    }
    if (texto !== undefined) {
        no.textContent = texto;
    }

    return no;
}

const CLASSE_DIA = {
    livre: 'rounded-md border border-border bg-surface px-1 py-1.5 text-left hover:bg-surface-subtle',
    indisponivel: 'rounded-md border border-border bg-surface-subtle px-1 py-1.5 text-left opacity-70',
    selecionado: 'rounded-md border-2 border-primary bg-surface px-1 py-1.5 text-left font-semibold',
    conflito: 'rounded-md border border-danger px-1 py-1.5 text-left bg-danger-soft',
};

export default function iniciar(raiz, { buscar = get } = {}) {
    if (!raiz) {
        return null;
    }
    const url = raiz.dataset.conflitoUrl || '';
    const osId = raiz.dataset.conflitoOs || '';
    const dataConflito = raiz.dataset.conflitoData || '';
    const sugestaoServidor = raiz.dataset.conflitoSugestao || '';
    const zonaCalendario = raiz.querySelector('[data-conflito-calendario]');
    const botaoConfirmar = raiz.parentElement?.querySelector('[data-conflito-confirmar]') || document.querySelector(`[data-conflito-confirmar]`);
    const botaoSugestao = raiz.querySelector('[data-conflito-usar-sugestao]');
    if (!zonaCalendario || !url) {
        return null;
    }

    let mesAtual = raiz.dataset.conflitoMes || (dataConflito.length >= 7 ? dataConflito.slice(0, 7) : '');
    let escolhida = null;
    let ultimoPayload = null;

    const campoData = () => document.querySelector('input[name="dataPrometida"]');
    const situacao = (iso) => (ultimoPayload?.dias || {})[iso] || null;
    // A urgência é escolha do operador no formulário, e é ela que abre a exceção do
    // calendário (hoje, feriado, dia cheio). O servidor revalida sempre.
    const campoUrgente = () => document.querySelector('input[name="urgente"]:checked')
        || document.querySelector('select[name="urgente"]');
    const urgenteMarcada = () => {
        const campo = campoUrgente();
        if (!campo) {
            return false;
        }

        return campo.type === 'checkbox' ? campo.checked === true : String(campo.value) === '1';
    };
    const aviso = (texto, variante = 'text-danger-ink') => {
        const no = zonaCalendario.querySelector('[data-conflito-aviso]')
            || (() => {
                const novo = elemento('p', `mt-1 text-caption ${variante}`);
                novo.dataset.conflitoAviso = 'true';
                novo.setAttribute('role', 'status');
                zonaCalendario.appendChild(novo);

                return novo;
            })();
        no.className = `mt-1 text-caption ${variante}`;
        no.textContent = texto;
    };

    const atualizarConfirmar = () => {
        if (!botaoConfirmar) {
            return;
        }
        botaoConfirmar.disabled = escolhida === null;
        botaoConfirmar.textContent = escolhida
            ? `Usar ${nomeDoDia(escolhida)}, ${escolhida.slice(8, 10)}/${escolhida.slice(5, 7)}/${escolhida.slice(0, 4)}`
            : 'Selecione uma data no calendário';
    };

    const pintar = () => {
        zonaCalendario.textContent = '';
        if (!ultimoPayload) {
            zonaCalendario.appendChild(elemento('p', 'text-caption text-danger-ink', 'Não foi possível carregar o calendário. Escolha a data no campo acima; o servidor confere novamente ao salvar.'));

            return;
        }
        const mes = montarMes(ultimoPayload);
        const urgente = urgenteMarcada();
        const barra = elemento('div', 'mb-2 flex items-center justify-between gap-2');
        const anterior = elemento('button', 'rounded-md border border-border px-2 py-1 text-caption text-text hover:bg-surface-subtle');
        anterior.type = 'button';
        anterior.textContent = '‹ mês anterior';
        anterior.dataset.conflitoNavegar = '-1';
        const proximo = elemento('button', 'rounded-md border border-border px-2 py-1 text-caption text-text hover:bg-surface-subtle');
        proximo.type = 'button';
        proximo.textContent = 'próximo mês ›';
        proximo.dataset.conflitoNavegar = '1';
        barra.append(anterior, elemento('strong', 'text-label-md text-text', mes.titulo), proximo);
        zonaCalendario.appendChild(barra);

        // Classe escopada do componente ALÉM do utilitário do bundle: se o CSS
        // commitado ficar para trás do JS, a grade continua em sete colunas
        // (foi exatamente assim que o mês virou uma lista vertical de 31 linhas).
        const grade = elemento('div', 'calendario-conflito-grade grid grid-cols-7 gap-1');
        grade.setAttribute('role', 'group');
        grade.setAttribute('aria-label', `Calendário de disponibilidade — ${mes.titulo}`);
        const linhaCabecalho = elemento('div', 'col-span-7 flex');
        for (const cabecalho of mes.cabecalho) {
            linhaCabecalho.appendChild(elemento('span', 'calendario-conflito-cabecalho flex-1 text-center text-caption font-medium text-muted', cabecalho));
        }
        grade.appendChild(linhaCabecalho);
        for (const celula of mes.celulas) {
            if (celula === null) {
                grade.appendChild(elemento('span', 'calendario-conflito-vazio'));
                continue;
            }
            const botao = elemento('button', '');
            botao.type = 'button';
            botao.dataset.conflitoDia = celula.data;
            const motivo = motivoDeInelegibilidade(celula, urgente);
            const livre = motivo === null;
            const ehConflito = celula.data === dataConflito;
            botao.className = 'calendario-conflito-dia ' + (escolhida === celula.data
                ? CLASSE_DIA.selecionado
                : (ehConflito ? CLASSE_DIA.conflito : (livre ? CLASSE_DIA.livre : CLASSE_DIA.indisponivel)));
            botao.appendChild(elemento('span', 'calendario-conflito-dia-numero block text-caption font-semibold tabular-nums', String(celula.data.slice(8, 10))));
            botao.appendChild(elemento('span', 'calendario-conflito-dia-rotulo block text-[0.65rem] leading-tight text-muted', rotuloDoDia(celula)));
            botao.title = `${nomeDoDia(celula.data)}: ${livre ? rotuloDoDia(celula) : motivo.texto}`;
            botao.setAttribute('aria-label', `${nomeDoDia(celula.data)}, ${celula.data.slice(8, 10)}/${celula.data.slice(5, 7)}/${celula.data.slice(0, 4)}: ${livre ? rotuloDoDia(celula) : motivo.texto}`);
            // Dia não escolhível continua clicável para EXPLICAR o motivo, mas não
            // seleciona: a recusa é do servidor e não queremos simular escolha.
            botao.setAttribute('aria-disabled', livre ? 'false' : 'true');
            grade.appendChild(botao);
        }
        zonaCalendario.appendChild(grade);

        if (mes.localizacao) {
            zonaCalendario.appendChild(elemento('p', 'mt-2 text-caption text-muted', `Calendário de ${mes.localizacao.municipio}/${mes.localizacao.uf} (${mes.localizacao.pais}).`));
        }
        if (mes.cobertura && (mes.cobertura.situacao === 'sem_cobertura' || mes.cobertura.situacao === 'desconhecida')) {
            // Ausência de dados nunca é "não há feriados".
            zonaCalendario.appendChild(elemento('p', 'mt-1 text-caption text-warning-ink', `O calendário de ${mes.titulo.split(' de ')[1]} ainda não foi validado em fonte oficial. Datas podem mudar; revise em Configurações > Ordens de serviço.`));
        }
        atualizarConfirmar();
    };

    const carregar = async (desejado) => {
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(String(desejado))) {
            return;
        }
        mesAtual = desejado;
        zonaCalendario.textContent = 'Carregando o calendário…';
        const parametros = new URLSearchParams({ mes: desejado });
        if (osId !== '' && osId !== '0') {
            parametros.set('os', osId);
        }
        let payload = null;
        try {
            payload = await buscar(`${url}?${parametros.toString()}`);
        } catch (erro) {
            ultimoPayload = null;
            pintar();

            return;
        }
        ultimoPayload = respostaCalendarioValida(payload) ? payload : null;
        pintar();
    };

    // Aplicar a data escolhida ao formulário e fechar o calendário. Este é o único
    // ponto que escreve no formulário: só a promessa, nunca outro campo — cliente,
    // equipamento, defeito e observações continuam como o operador os deixou.
    //
    // ATENÇÃO: aqui a data é apenas aplicada; a tentativa de salvamento iniciada
    // antes do conflito ainda precisa ser concluída pelo operador. A conclusão em
    // um clique é a Unidade B desta missão.
    // Guarda de reentrância: um clique não pode aplicar a data duas vezes enquanto o
    // primeiro ainda produz efeitos.
    let aplicando = false;

    // UNIDADE B — um clique conclui o salvamento que o operador já iniciou.
    //
    // Este modal só existe porque houve uma tentativa EXPLÍCITA de salvar (o servidor
    // recusou a data e re-renderizou a tela com o calendário aberto). Escolher uma data
    // elegível deve, portanto, aplicar a data e repetir o envio completo — sem voltar ao
    // formulário e sem um segundo clique em "Salvar OS".
    //
    // O reenvio é o POST comum do formulário: CSRF, os_create_token, permissões e toda a
    // revalidação do serviço continuam valendo. Nada é gravado por fora dele. Se o novo
    // dia também conflitar, o servidor devolve o modal de novo, com os campos intactos.
    //
    // Seleção de data DURANTE o preenchimento inicial não passa por aqui: o módulo só age
    // em clique dentro do calendário deste modal, então não existe autosave prematuro.
    //
    // Duplo clique: `submetido` é ligado antes de qualquer efeito e nunca é religado no
    // caminho de sucesso, então a página não reenvia duas vezes.
    let submetido = false;

    const aplicarDataEscolhida = () => {
        if (aplicando || submetido || !escolhida) {
            return;
        }
        const campo = campoData();
        const formulario = campo && campo.form ? campo.form : null;
        const dialogo = raiz.closest('dialog');
        aplicando = true;
        try {
            if (campo) {
                campo.value = escolhida;
                campo.dispatchEvent(new Event('change', { bubbles: true }));
                campo.dispatchEvent(new Event('input', { bubbles: true }));
            }
        } finally {
            aplicando = false;
        }

        if (!formulario) {
            // Sem formulário (render parcial): aplica e fecha, sem fingir que salvou.
            if (dialogo && typeof dialogo.close === 'function' && dialogo.open) {
                dialogo.close();
            }
            campo?.focus();

            return;
        }

        submetido = true;
        let impedido = false;
        const vigia = (evento) => {
            if (evento.target === formulario && evento.defaultPrevented) {
                impedido = true;
            }
        };
        // Bolha no documento: roda depois dos handlers do próprio formulário
        // (formulario/padrao e a guarda de promessa), que são quem chama preventDefault
        // quando algum campo está inválido.
        document.addEventListener('submit', vigia);
        try {
            if (typeof formulario.requestSubmit === 'function') {
                formulario.requestSubmit();
            } else {
                formulario.submit();
            }
        } catch (erro) {
            impedido = true;
        }
        document.removeEventListener('submit', vigia);

        if (impedido) {
            // A validação local recusou: nenhum pedido saiu e nenhum dado se perdeu.
            // O calendário continua aberto e o operador pode corrigir e tentar de novo.
            submetido = false;
            aviso('A data foi aplicada, mas o formulário ainda tem campos para conferir. Nenhum dado foi perdido: corrija e salve novamente.', 'text-warning-ink');

            return;
        }

        // O modal NÃO fecha aqui: sucesso só depois da resposta do servidor. Este é um
        // POST de navegação — se o novo dia também estiver cheio, a mesma página volta
        // com o calendário aberto (e o re-render reinicializa este módulo, liberando um
        // novo clique). Fechar antes seria fingir sucesso.
        //
        // O botão de envio entra em carregamento pelo módulo formulário/padrao, que já
        // troca o rótulo para "Salvando…" e bloqueia um segundo clique.
        const botao = formulario.querySelector('[type=submit][aria-busy="true"]')
            || formulario.querySelector('[type=submit]');
        if (botao) {
            botao.setAttribute('aria-disabled', 'true');
        }
    };

    // Urgência é a exceção escolhida pelo operador: ao marcar/desmarcar, a
    // elegibilidade das células muda (hoje, feriado, dia cheio) e o calendário
    // precisa refletir isso na hora, sem recalcular regra nenhuma no navegador.
    for (const gatilhoUrgencia of document.querySelectorAll('input[name="urgente"], select[name="urgente"]')) {
        gatilhoUrgencia.addEventListener('change', () => {
            if (ultimoPayload) {
                pintar();
            }
        });
    }

    // Teclado: as células são botões reais (Tab funciona); as setas percorrem a
    // grade de sete colunas sem obrigar o operador a passar por 31 linhas.
    zonaCalendario.addEventListener('keydown', (evento) => {
        const passos = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 7, ArrowUp: -7 };
        if (!Object.prototype.hasOwnProperty.call(passos, evento.key)) {
            return;
        }
        const celulas = Array.from(zonaCalendario.querySelectorAll('[data-conflito-dia]'));
        const indice = celulas.findIndex((no) => no === document.activeElement || no.contains(document.activeElement));
        if (indice === -1) {
            return;
        }
        evento.preventDefault();
        const proximo = Math.min(celulas.length - 1, Math.max(0, indice + passos[evento.key]));
        celulas[proximo]?.focus();
    });

    zonaCalendario.addEventListener('click', (evento) => {
        const gatilho = evento.target.closest?.('[data-conflito-dia],[data-conflito-navegar]');
        if (!gatilho) {
            return;
        }
        evento.preventDefault();
        if (gatilho.dataset.conflitoNavegar) {
            carregar(mesSeguinte(mesAtual, Number(gatilho.dataset.conflitoNavegar)));

            return;
        }
        const iso = gatilho.dataset.conflitoDia;
        const dia = situacao(iso);
        const motivo = motivoDeInelegibilidade(dia || {}, urgenteMarcada());
        if (motivo !== null) {
            // Não seleciona, mas diz POR QUÊ — com o código de causa do servidor,
            // nunca "vagas preenchidas" para um dia que está vazio por outro motivo.
            aviso(`${nomeDoDia(iso)} ${motivo.texto}${motivo.codigo === 'urgencia_necessaria' || motivo.codigo === 'data_passada' ? '' : ' Escolha outro dia.'}`);

            return;
        }
        escolhida = iso;
        const avisoExistente = zonaCalendario.querySelector('[data-conflito-aviso]');
        if (avisoExistente) {
            avisoExistente.remove();
        }
        aplicarDataEscolhida();
    });

    botaoSugestao?.addEventListener('click', (evento) => {
        evento.preventDefault();
        const urgente = urgenteMarcada();
        const assumir = (iso) => {
            escolhida = iso;
            aplicarDataEscolhida();
        };
        // A sugestão do servidor pode cair em mês diferente: abre o mês dela.
        if (sugestaoServidor.length >= 7 && sugestaoServidor.slice(0, 7) !== mesAtual) {
            carregar(sugestaoServidor.slice(0, 7)).then(() => {
                if (motivoDeInelegibilidade(situacao(sugestaoServidor), urgente) === null) {
                    assumir(sugestaoServidor);
                }
            });

            return;
        }
        if (motivoDeInelegibilidade(situacao(sugestaoServidor), urgente) === null) {
            assumir(sugestaoServidor);

            return;
        }
        const alternativa = primeiraDisponivelDoMes(ultimoPayload, dataConflito, urgente);
        if (alternativa) {
            assumir(alternativa);
        }
    });

    botaoConfirmar?.addEventListener('click', (evento) => {
        evento.preventDefault();
        aplicarDataEscolhida();
    });

    carregar(mesAtual);

    return { recarregar: () => carregar(mesAtual), selecionada: () => escolhida };
}
