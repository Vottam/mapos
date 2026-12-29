// Calendário de disponibilidade do formulário de OS.
//
// A data prometida ao cliente é uma reserva de capacidade do DIA, então a tela
// precisa dizer, antes de salvar, quantas vagas existem. O servidor é a autoridade
// (a reserva é revalidada dentro da transação); este módulo só antecipa a leitura,
// para o operador não descobrir a recusa depois de preencher tudo.
//
// Regras da especificação implementadas aqui:
// - disponibilidade nunca é transmitida só por cor: sempre há texto (role=status);
// - dia esgotado ou não útil bloqueia reserva NORMAL, mas urgência continua possível;
// - nenhuma data é substituída silenciosamente: o campo mantém o que o operador escolheu;
// - a promessa vigente de uma OS em edição nunca compete consigo mesma (excluirIdOs).
//
// Todo texto vindo da API entra com textContent; nenhuma resposta vira HTML.

import { get } from '../../lib/http.js';

const DIAS_SEMANA = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

/** Valida o shape mínimo da resposta de `Mapos::compromissoDisponibilidade`. */
export function respostaValida(payload) {
    if (payload === null || typeof payload !== 'object' || Array.isArray(payload)) {
        return false;
    }
    if (typeof payload.ok !== 'boolean') {
        return false;
    }
    if (payload.ok !== true) {
        return true; // recusa com codigo/mensagem também é uma resposta legítima
    }

    return Number.isInteger(payload.capacidade)
        && Number.isInteger(payload.ocupacao)
        && Number.isInteger(payload.vagas)
        && typeof payload.rotulo === 'string';
}

/** Data ISO (AAAA-MM-DD) a partir do value de um input[type=date]; null se inválida. */
export function normalizarData(valor) {
    const texto = String(valor ?? '').trim();
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(texto);
    if (!m) {
        return null;
    }
    const [ano, mes, dia] = [Number(m[1]), Number(m[2]), Number(m[3])];
    if (mes < 1 || mes > 12 || dia < 1 || dia > 31) {
        return null;
    }
    const d = new Date(Date.UTC(ano, mes - 1, dia));

    return d.getUTCFullYear() === ano && d.getUTCMonth() === mes - 1 && d.getUTCDate() === dia ? texto : null;
}

/**
 * Situação de um dia a partir da leitura do servidor. `podeReservarNormal` é a
 * resposta para "posso prometer este dia sem ser urgente"; urgência tem regra
 * própria (pode exceder o teto), por isso não depende dela.
 *
 * @returns {{util: boolean, capacidade: number, ocupacao: number, vagas: number,
 *            podeReservarNormal: boolean, esgotado: boolean, excedido: boolean,
 *            rotulo: string, motivo: string|null}}
 */
export function classificarDia(payload) {
    if (!respostaValida(payload)) {
        return {
            util: false, capacidade: 0, ocupacao: 0, vagas: 0, podeReservarNormal: false,
            esgotado: false, excedido: false, rotulo: 'Não foi possível consultar a agenda.',
            motivo: 'consulta_indisponivel',
        };
    }
    if (payload.ok !== true) {
        const motivo = typeof payload.codigo === 'string' ? payload.codigo : 'recusado';
        // fim de semana e capacidade ausente são casos distintos e devem aparecer assim
        const util = motivo !== 'dia_nao_util';

        return {
            util, capacidade: Number(payload.capacidade) || 0, ocupacao: Number(payload.ocupacao) || 0,
            vagas: 0, podeReservarNormal: false, esgotado: motivo === 'sem_capacidade' || motivo === 'capacidade_invalida',
            excedido: false,
            rotulo: typeof payload.mensagem === 'string' && payload.mensagem !== ''
                ? payload.mensagem
                : (util ? 'Sem disponibilidade nesta data.' : 'Sábado e domingo não recebem compromisso.'),
            motivo,
        };
    }

    const capacidade = Number(payload.capacidade) || 0;
    const ocupacao = Number(payload.ocupacao) || 0;
    const vagas = Number(payload.vagas) || 0;
    const validaCapacidade = payload.capacidade_valida !== false;
    // Fatos do dia operacional, lidos do MESMO serviço que recusa a reserva. Sem
    // isto, uma segunda-feira passada com capacidade livre chegava aqui como
    // "2 de 3 compromissos" pintada de verde: a tela anunciava vaga em data que o
    // backend recusaria (requisito §9 da homologação do proprietário).
    const passado = payload.data_passada === true;
    const hoje = payload.e_hoje === true;

    return {
        util: payload.dia_util !== false,
        capacidade,
        ocupacao,
        passado,
        hoje,
        vagas: passado ? 0 : vagas,
        podeReservarNormal: !passado && validaCapacidade && ocupacao < capacidade,
        esgotado: passado ? false : (validaCapacidade && ocupacao >= capacidade),
        excedido: passado ? false : (validaCapacidade && ocupacao > capacidade),
        rotulo: passado
            ? 'Data no passado'
            : (typeof payload.rotulo === 'string' && payload.rotulo !== ''
                ? payload.rotulo
                : (ocupacao + ' de ' + capacidade + ' compromissos')),
        motivo: passado ? 'data_passada' : null,
    };
}

/** Nome do dia da semana no fuso do navegador, a partir da data ISO. */
export function nomeDoDia(dataIso) {
    const norm = normalizarData(dataIso);
    if (norm === null) {
        return '';
    }
    const [ano, mes, dia] = norm.split('-').map(Number);
    // Construída em UTC para o nome não depender do fuso nem de horário de verão.
    return DIAS_SEMANA[new Date(Date.UTC(ano, mes - 1, dia)).getUTCDay()] ?? '';
}

/**
 * Frase final para o operador. Urgência muda a mensagem: um dia cheio continua
 * utilisável para serviço urgente, e isso precisa ficar explícito em texto.
 *
 * A causa nomeia o motivo real. "Sem vaga" nunca é dito para um dia que está no
 * passado, fechado ou que só aceita urgência (contrato §10 da homologação).
 */
export function mensagemParaOperador(situacao, urgente) {
    // PROMESSA HISTÓRICA DE CICLO ENCERRADO: a data está no passado por definição,
    // porque o ciclo operacional já terminou. Isto não é erro do operador e não é
    // nova promessa — é consulta a um fato consumado. Dizer "escolha hoje ou uma data
    // futura para continuar" numa OS encerrada era uma ordem sem sentido, e
    // contradizia o painel de encerramento operacional exibido ao lado.
    if (situacao.encerrada === true) {
        return 'Promessa histórica de um ciclo operacional já encerrado. O valor continua consultável e pode ser substituído por uma nova data; nada aqui reabre o compromisso anterior.';
    }
    if (situacao.passado === true) {
        return 'A data informada está no passado. Urgência não autoriza prometer um dia que já passou.';
    }
    if (situacao.motivo === 'urgencia_necessaria' || (situacao.hoje === true && !urgente)) {
        return 'Esta data está disponível somente para serviços urgentes. Marque urgência ou escolha outro dia.';
    }
    if (situacao.util === false) {
        if (urgente) {
            return 'Sábado e domingo não recebem compromisso normal; como OS urgente, este dia pode ser prometido. Confirme a exceção com o cliente.';
        }

        return 'Sábado e domingo não recebem compromisso. Feriado e fechamento também não: escolha um dia útil ou marque urgência.';
    }
    if (urgente) {
        return situacao.excedido
            ? situacao.rotulo + '. Urgência pode exceder a capacidade; registre o motivo no histórico.'
            : (situacao.esgotado
                ? 'Capacidade esgotada. Como serviço urgente, ainda pode ser prometido, sem deslocar as demais OS.'
                : situacao.rotulo);
    }
    if (situacao.esgotado) {
        return situacao.rotulo + '. Escolha outro dia útil ou marque a OS como urgente.';
    }

    return situacao.rotulo;
}

/**
 * Limite mínimo do seletor de promessa (§9).
 *
 * Uma OS em edição que já tem promessa VENCIDA não pode perder o campo: o operador
 * precisa poder salvá-la (editar outros campos, concluir, reagendar para o futuro)
 * sem que o `min` do input invalide a data que já está lá — §9 proíbe impedir a
 * edição de OS com compromisso vencido. Nesse caso o limite é a própria promessa
 * vencida, que continua legível e preservável, e a recusa de NOVA data passada fica
 * a cargo de recusaPromessaPassada() no envio.
 */
export function limiteDePromessa(hojeIso, vigenteIso) {
    const hoje = normalizarData(hojeIso);
    const vigente = normalizarData(vigenteIso);
    if (hoje === null) {
        return null;
    }
    if (vigente !== null && vigente < hoje) {
        return vigente;
    }

    return hoje;
}

/**
 * Motivo de recusa para uma promessa em data passada, ou null se aceitável.
 *
 * Regra §9: nenhuma NOVA promessa pode nascer no passado, e urgência não é
 * exceção (o dia de ontem não volta a ter vaga). Manter a promessa vencida que a OS
 * já tinha não é criar nada no passado — é preservar o fato histórico, e a
 * alternativa (empurrar a data sozinha) seria deslocar silenciosamente um compromisso
 * já feito ao cliente, que é justamente o que §8 proíbe.
 *
 * A consulta da agenda em si nunca passa por aqui: datas passadas continuam
 * consultáveis e exibíveis (P12).
 */
export function recusaPromessaPassada(valorIso, hojeIso, vigenteIso) {
    const valor = normalizarData(valorIso);
    const hoje = normalizarData(hojeIso);
    if (valor === null || hoje === null || valor >= hoje) {
        return null;
    }
    if (normalizarData(vigenteIso) === valor) {
        return null;
    }

    return 'A data prometida não pode estar no passado. Urgência não autoriza prometer um dia que já passou; escolha hoje ou um dia futuro.';
}

/**
 * Recusa de "hoje sem urgência" (§9/R20, regra aprovada do proprietário).
 *
 * Vive SEPARADA de `recusaPromessaPassada` de propósito: aquela função é travada
 * pelos testes P10/P11 como "assinatura de três argumentos, sem flag de urgência",
 * porque urgência não é exceção para o passado. Urgência É a exceção para HOJE,
 * e só ela. Promessa vigente igual à data não é promessa nova: é preservar o fato,
 * então continua aceitável sem urgência.
 */
export function recusaPromessaSemUrgencia(valorIso, hojeIso, vigenteIso, urgente = false) {
    const valor = normalizarData(valorIso);
    const hoje = normalizarData(hojeIso);
    if (valor === null || hoje === null || urgente === true) {
        return null;
    }
    if (valor !== hoje) {
        return null;
    }
    if (normalizarData(vigenteIso) === valor) {
        return null;
    }

    return 'Esta data está disponível somente para serviços urgentes. Marque urgência para prometer o próprio dia, ou escolha uma data futura.';
}

/**
 * Guarda única do envio: passado (sempre recusado) e hoje sem urgência. É o ponto
 * que o `submit` consulta; o servidor repete a mesma decisão em `reservar()`.
 */
export function recusaDePromessa(valorIso, hojeIso, vigenteIso, urgente = false) {
    return recusaPromessaPassada(valorIso, hojeIso, vigenteIso)
        ?? recusaPromessaSemUrgencia(valorIso, hojeIso, vigenteIso, urgente);
}

/**
 * Cria/mantém o nó de status acessível abaixo do campo de data.
 *
 * `encerrada` marca a promessa HISTÓRICA de um ciclo operacional já encerrado
 * (Finalizado, Cancelado ou Sem Conserto). Ela está no passado por definição, e
 * isso não é erro do operador: não pinta de vermelho, não bloqueia o envio e não
 * recebe a ordem de "escolha hoje ou uma data futura para continuar".
 */
function pintarZona(zona, situacao, urgente, dataIso) {
    const nome = nomeDoDia(dataIso);
    const texto = (nome !== '' ? nome + ': ' : '') + mensagemParaOperador(situacao, urgente);
    // Dia passado e dia que exige urgência nunca são pintados como "há vaga":
    // era exatamente isso que contradizia a recusa do servidor na homologação.
    const bloqueada = situacao.encerrada === true
        ? false
        : (situacao.passado === true
            || (situacao.hoje === true && !urgente)
            || situacao.util === false
            || (situacao.esgotado && !urgente));

    zona.textContent = texto;
    zona.classList.toggle('text-danger-ink', bloqueada);
    zona.classList.toggle('text-warning-ink', situacao.encerrada === true
        || situacao.excedido
        || (situacao.esgotado && urgente)
        || (situacao.hoje === true && !urgente));
    zona.classList.toggle('text-success-ink', situacao.encerrada !== true
        && !bloqueada && situacao.util === true && !situacao.esgotado);
    // texto+estado, nunca só cor
    zona.dataset.estado = situacao.encerrada === true
        ? 'promessa-encerrada'
        : (situacao.passado === true
            ? 'data-passada'
            : (situacao.util === false
                ? 'nao-util'
                : (situacao.hoje === true && !urgente
                    ? 'urgencia-necessaria'
                    : (situacao.excedido ? 'excedido' : (situacao.esgotado ? 'esgotado' : 'disponivel')))));
}

export async function iniciarCompromisso(raiz) {
    const campo = raiz.querySelector('[data-compromisso-date]');
    const urlBase = raiz.dataset.compromissoUrl;
    if (!campo || !urlBase) {
        return;
    }
    // O formulário declara DOIS campos chamados `urgente`: um hidden com value="0"
    // (para o POST sempre levar o flag quando a caixa está desmarcada) e o checkbox
    // real. `querySelector('[name="urgente"]')` devolve o hidden, que nunca muda —
    // ou seja, a tela lia "não urgente" mesmo com a caixa marcada, e a mensagem de
    // capacidade/urgência ficava errada. Lemos o checkbox; o hidden só interessa ao POST.
    const urgente = raiz.querySelector('input[type="checkbox"][name="urgente"]');
    const urgenteMarcada = () => urgente?.checked === true;
    const osId = raiz.dataset.osId || '';

    // §9 no frontend: o servidor é a autoridade (reservar() recusa data passada mesmo
    // com urgência), mas o operador não pode descobrir isso depois de preencher tudo.
    // `hoje` vem do servidor porque o relógio do navegador não é o dia operacional do
    // MapOS — fuso diferente faria "hoje" significar duas coisas na mesma tela.
    const hojeServidor = raiz.dataset.hojeOperacional || '';
    // NÃO usar o valor atual do campo como fallback aqui: na criação o campo já vem
    // preenchido com a sugestão, e tratá-lo como "promessa vigente" faria uma data
    // passada digitada pelo operador equivaler à própria vigente e passar sem bloqueio.
    const vigente = raiz.dataset.promessaVigente || '';
    // Promessa histórica de ciclo operacional encerrado (Finalizado, Cancelado ou
    // Sem Conserto). O PHP marca o campo com `data-promessa-encerrada="1"` quando a
    // OS não tem compromisso ativo e está mostrando a última promessa registrada.
    // Só vale enquanto o valor do campo continuar sendo aquele: se o operador digitar
    // outra data, aí sim é nova promessa e as regras normais voltam a valer.
    // O status muda dentro da mesma edição; consultar o select a cada evento evita
    // manter uma fotografia antiga do ciclo operacional.
    const cicloEncerrado = () => {
        const status = String(raiz.querySelector('select[name="status"]')?.value ?? '');
        const terminal = status.trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        return ['finalizado', 'cancelado', 'sem conserto'].includes(terminal);
    };
    const ehPromessaEncerrada = (valorIso) => {
        const igual = vigente !== '' && normalizarData(valorIso) === normalizarData(vigente);
        return igual && (campo.dataset.promessaEncerrada === '1' || cicloEncerrado());
    };
    const comMarcaDeEncerrada = (situacao, valorIso) => {
        if (!ehPromessaEncerrada(valorIso)) {
            return situacao;
        }

        return { ...situacao, encerrada: true, passado: false };
    };

    const bloquear = (mensagem) => {
        campo.dataset.promessaRecusada = mensagem === null ? '' : mensagem;
        // remove o atributo quando aceitável: `min` fantasma travando o save é uma
        // classe de bug que já existe na tela de OS e não se reproduz aqui.
        if (mensagem === null) {
            campo.removeAttribute('data-promessa-invalida');
            campo.form?.removeEventListener('submit', impedirEnvio, true);

            return;
        }
        campo.dataset.promessaInvalida = mensagem;
        campo.form?.addEventListener('submit', impedirEnvio, true);
    };
    function impedirEnvio(evento) {
        const motivo = campo.dataset.promessaRecusada;
        if (motivo !== '' && motivo !== undefined) {
            evento.preventDefault();
            evento.stopPropagation();
            zona.hidden = false;
            zona.textContent = motivo;
            // O estado descreve a CAUSA (passado x urgencia necessaria); pintar tudo
            // como data-passada mentiria para o operador e para os testes de contrato.
            zona.dataset.estado = campo.dataset.promessaCausa || 'data-passada';
            zona.className = campo.dataset.promessaCausa === 'urgencia-necessaria'
                ? 'text-caption text-warning-ink'
                : 'text-caption text-danger-ink';
            campo.focus();
        }
    }

    const aplicarMinimo = () => {
        const limite = limiteDePromessa(hojeServidor, vigente);
        if (limite !== null) {
            campo.min = limite;
        }
        const motivo = recusaDePromessa(campo.value, hojeServidor, vigente, urgenteMarcada());
        campo.dataset.promessaCausa = motivo === null
            ? ''
            : (recusaPromessaPassada(campo.value, hojeServidor, vigente) !== null ? 'data-passada' : 'urgencia-necessaria');
        bloquear(motivo);
    };

    const zona = document.createElement('p');
    zona.className = 'text-caption text-muted';
    zona.setAttribute('role', 'status');
    zona.setAttribute('aria-live', 'polite');
    zona.hidden = true;
    campo.insertAdjacentElement('afterend', zona);

    let sequencia = 0;

    const atualizar = async () => {
        const data = normalizarData(campo.value);
        if (data === null) {
            zona.hidden = true;
            return;
        }
        if (cicloEncerrado() && ehPromessaEncerrada(data)) {
            sequencia++;
            pintarZona(zona, comMarcaDeEncerrada(classificarDia(null), data), urgenteMarcada(), data);
            return;
        }
        const minha = ++sequencia;
        zona.hidden = false;
        zona.textContent = 'Consultando a agenda…';
        zona.dataset.estado = 'consultando';
        const parametros = new URLSearchParams({ data });
        if (osId !== '' && osId !== '0') {
            parametros.set('os', osId);
        }
        let payload = null;
        try {
            payload = await get(urlBase + '?' + parametros.toString());
        } catch (erro) {
            if (minha !== sequencia) {
                return;
            }
            pintarZona(zona, comMarcaDeEncerrada(classificarDia(null), data), urgenteMarcada(), data);

            return;
        }
        if (minha !== sequencia) {
            return; // resposta obsoleta: o operador já escolheu outra data
        }
        pintarZona(zona, comMarcaDeEncerrada(classificarDia(payload), data), urgenteMarcada(), data);
    };

    campo.addEventListener('change', atualizar);
    campo.addEventListener('input', atualizar);
    urgente?.addEventListener('change', () => {
        atualizar();
        // A urgencia e a excecao de "hoje": desmarcar pode invalidar a data ja aceita.
        aplicarMinimo();
    });
    const seletorStatus = raiz.querySelector('select[name="status"]');
    seletorStatus?.addEventListener('change', () => {
        aplicarMinimo();
        // A entrada em estado terminal transforma a promessa vigente em histórico:
        // atualiza a mensagem sem consultar vagas nem exigir data futura.
        atualizar();
    });
    campo.addEventListener('change', aplicarMinimo);
    campo.addEventListener('input', aplicarMinimo);
    aplicarMinimo();
    if (normalizarData(campo.value) !== null && !(cicloEncerrado() && ehPromessaEncerrada(campo.value))) {
        await atualizar();
    }
}

export default iniciarCompromisso;
