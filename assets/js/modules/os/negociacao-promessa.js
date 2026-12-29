// HOM-16 §4 + HOM-16-R1 — modal de renegociação integrado ao salvamento da OS.
//
// Quando a data prometida de uma OS EXISTENTE é efetivamente alterada, o salvamento
// não pode gravar uma nova promessa sem a trilha (tipo, motivo, justificativa,
// canal, situação). Em vez de mandar o operador procurar outra tela, este módulo abre
// o diálogo dentro do próprio fluxo de submit: um único salvamento, um único POST.
//
// Regras que este arquivo representa (a autoridade é sempre o servidor):
// - a promessa vigente vem do banco (`data-promessa-vigente`); se a data não mudou,
//   nada acontece: nenhum registro artificial de renegociação é criado;
// - cancelar devolve o campo para a data atual e não submete;
// - os controles do diálogo não têm `name`: só os hidden do formulário viajam no
//   POST, então um modal fechado jamais trava um salvamento normal;
// - HOM-16-R1: QUALQUER situação de contato registrada com fidelidade permite salvar
//   a nova data operacional; a situação não é portão comercial, é fato histórico.
//   O que continua restrito é o ACORDO: `acordo_cliente` só vale 1 com
//   "cliente_concordou", e é ele (não a data) que o Radar lê;
// - confirmar é uma operação só: escreve a trilha e submete, com guarda contra
//   duplicação de envio;
// - HOM-16-R1 (reentrada): depois de recusa com a MESMA data já rejeitada, o diálogo
//   reabre para correção em vez de reenviar o payload recusado em loop.
//
// AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION — revisão consciente ao mudar de etapa:
// - o ingresso EFETIVO em `Orçamento` ou `Aguardando Peças` abre ESTE MESMO diálogo em
//   modo de revisão, automaticamente, no momento da seleção — antes de qualquer
//   gravação (o servidor é a autoridade e recusa POST sem decisão);
// - as demais transições (Em Andamento, estados terminais, status inalterado, outros
//   campos) NUNCA abrem o modal;
// - o bloco de contexto mostra status anterior, novo status, promessa vigente e motivo
//   SUGERIDO (sugestão, não fato declarado);
// - duas decisões explícitas: "Manter a data prometida vigente" (registra a revisão no
//   histórico sem renegociação, sem duplicar vaga, sem encerrar a promessa) ou o fluxo
//   completo de nova data já homologado;
// - cancelar o diálogo no modo de revisão restaura a seleção de status ANTERIOR e
//   preserva todos os demais campos preenchidos;
// - mudança de status E de data no mesmo envio é UM único fluxo de confirmação.

const CAMPOS = ['tipo', 'motivo', 'declaracao', 'canal', 'situacao'];
const TRILHA = {
    tipo: 'tipo_alteracao',
    motivo: 'motivo_renegociacao',
    declaracao: 'justificativa_renegociacao',
    canal: 'canal_negociacao',
    situacao: 'situacao_negociacao',
};
const SITUACAO_ACORDO = 'cliente_concordou';
// HOM-16-R1: sem contato realizado não existe canal a declarar. Manter a exigência
// empurraria o operador para uma declaração falsa de comunicação.
const SITUACOES_SEM_CANAL = ['sem_contato'];

/** Data ISO (AAAA-MM-DD) ou null. */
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
 * A alteração exige a trilha? Só quando existe OS editada, promessa vigente REAL e a
 * nova data é diferente dela. Promessa vencida recebendo nova data conta: é
 * renegociação (§3-C). Mesma data nunca abre modal (§H03).
 */
export function exigeTrilha({ editando, vigenteIso, novaIso }) {
    if (!editando) {
        return false;
    }
    const nova = normalizarData(novaIso);
    const vigente = normalizarData(vigenteIso);
    if (nova === null) {
        return false;
    }
    if (vigente === null) {
        // Sem promessa vigente: nova promessa normal, tratada pelo fluxo já
        // certificado da criação/regularização — não é renegociação.
        return false;
    }
    return nova !== vigente;
}

// -------------------------------------- revisão consciente por mudança de etapa --
//
// Espelho declarativo do contrato do servidor (`Os_revisao_compromisso_status`).
// O navegador NÃO decide nada: ele apenas antecipa a abertura do MESMO modal para
// que a mudança de status não seja gravada sem decisão consciente. Um POST direto
// sem decisão continua sendo recusado pelo backend.

const STATUS_REVISAO = ['orçamento', 'aguardando peças'];

/** Normaliza um status operacional para comparação estável. */
export function normalizarStatus(status) {
    return String(status ?? '').trim().toLowerCase();
}

/** O status informado é um dos dois que exigem revisão de compromisso? */
export function statusExigeRevisao(status) {
    return STATUS_REVISAO.includes(normalizarStatus(status));
}

/** Terminais do ciclo operacional nunca acionam revisão/reserva de compromisso. */
export function statusEhTerminal(status) {
    const chave = normalizarStatus(status).normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    return ['finalizado', 'cancelado', 'sem conserto'].includes(chave);
}

/**
 * A transição anterior → novo exige revisão consciente da promessa?
 * Só em mudança EFETIVA para Orçamento/Aguardando Peças. Ingresso em Em Andamento,
 * estados terminais, status inalterado e criação nunca exigem.
 */
export function exigeRevisaoDeStatus({ editando, statusAnterior, statusNovo }) {
    if (!editando) {
        return false;
    }
    const anterior = normalizarStatus(statusAnterior);
    const novo = normalizarStatus(statusNovo);
    if (anterior === '' || novo === '' || anterior === novo) {
        return false;
    }
    return STATUS_REVISAO.includes(novo);
}

/** Motivo SUGERIDO (nunca fato declarado) por status destino. */
export function motivoSugeridoParaStatus(statusNovo) {
    return normalizarStatus(statusNovo) === 'orçamento'
        ? {
            chave: 'aprovacao_orcamento',
            rotulo: 'Aprovação do orçamento / nova etapa',
            texto: 'Revisão de compromisso ao ingressar na etapa de orçamento (diagnóstico, apresentação e negociação comercial).',
        }
        : {
            chave: 'necessidade_peca',
            rotulo: 'Necessidade de peça',
            texto: 'Revisão de compromisso ao ingressar em Aguardando Peças (necessidade, aquisição ou espera de componentes).',
        };
}

/** Texto factual da situação do compromisso vigente (espelho do servidor). */
export function situacaoDoCompromisso(vigenteIso, hojeIso) {
    const vigente = normalizarData(vigenteIso);
    if (vigente === null) {
        return {
            situacao: 'sem_compromisso',
            texto: 'Não há promessa vigente registrada para esta OS. O fluxo correto é a primeira promessa — nenhuma renegociação anterior será inventada.',
        };
    }
    const hoje = normalizarData(hojeIso);
    if (hoje !== null && vigente < hoje) {
        return {
            situacao: 'ativo_vencido',
            texto: `Compromisso anterior ainda vigente e já vencido em ${vigente}. Registrar nova data não apaga o atraso anterior nem gera crédito de qualidade.`,
        };
    }
    return {
        situacao: 'ativo_no_prazo',
        texto: `Compromisso anterior vigente, prometido para ${vigente}. Mudar de etapa não significa que a promessa foi cumprida.`,
    };
}

/** Contexto completo da revisão para o bloco do diálogo. */
export function montarContextoRevisao({ statusAnterior, statusNovo, vigenteIso, hojeIso }) {
    const motivo = motivoSugeridoParaStatus(statusNovo);
    const situacao = situacaoDoCompromisso(vigenteIso, hojeIso);
    return {
        statusAnterior: String(statusAnterior ?? '').trim(),
        statusNovo: String(statusNovo ?? '').trim(),
        promessaVigente: normalizarData(vigenteIso),
        motivoChave: motivo.chave,
        motivoRotulo: motivo.rotulo,
        motivoTexto: motivo.texto,
        situacao: situacao.situacao,
        situacaoTexto: situacao.texto,
    };
}

/**
 * Erro de completude da trilha, ou null quando está pronta para enviar.
 * É a mesma matriz da validação do servidor, e pela mesma razão: o operador descobre
 * na tela, não depois do POST. Tipo, motivo e justificativa são obrigatórios; a
 * situação tem de ser escolhida; o canal é obrigatório EXCETO quando a situação diz
 * que ainda não houve contato (HOM-16-R1 — não se declara um fato que não existe).
 */
export function erroDaTrilha(trilha) {
    const t = trilha || {};
    if (!t.tipo) {
        return 'Escolha o tipo de alteração.';
    }
    if (!t.motivo) {
        return 'Escolha o motivo da alteração.';
    }
    if (String(t.declaracao ?? '').trim() === '') {
        return 'Descreva a justificativa da alteração.';
    }
    if (!t.situacao) {
        return 'Informe a situação real do contato com o cliente.';
    }
    if (!t.canal && !SITUACOES_SEM_CANAL.includes(t.situacao)) {
        return 'Escolha o canal de comunicação com o cliente.';
    }
    return null;
}

/** O acordo do cliente declarado (única situação que autoriza mover a promessa). */
export function acordoDeclarado(trilha) {
    return String(trilha?.situacao ?? '') === SITUACAO_ACORDO;
}

/**
 * Estado final do POST: o que viaja nos hidden. `acordo_cliente` só vale 1 quando a
 * situação é "cliente concordou" — nunca é presumido, e uma tentativa de contato não
 * fabrica confirmação.
 *
 * HOM-16-R1: diferente da regra anterior, a data NOVA viaja em QUALQUER situação. A
 * separação entre "prazo operacional" e "prazo acordado" é feita pela coluna de
 * acordo e pela situação gravada na trilha, não por suprimir a data escolhida —
 * suprimi-la era o que transformava a situação comercial em bloqueio da oficina.
 */
export function payloadDaTrilha(trilha) {
    const t = trilha || {};
    return {
        tipo_alteracao: t.tipo ?? '',
        motivo_renegociacao: t.motivo ?? '',
        justificativa_renegociacao: String(t.declaracao ?? '').trim(),
        // Canal sem contato é contradição: o campo contextual não pode viajar quando
        // a situação declara que a comunicação ainda não aconteceu.
        canal_negociacao: SITUACOES_SEM_CANAL.includes(String(t.situacao ?? '')) ? '' : (t.canal ?? ''),
        situacao_negociacao: t.situacao ?? '',
        acordo_cliente: acordoDeclarado(t) ? '1' : '',
    };
}

/** Lê o estado digitado (controles do diálogo, ou hidden no re-render). */
export function lerTrilha(raiz) {
    const saida = {};
    for (const campo of CAMPOS) {
        const el = raiz.querySelector(`[data-os-negociacao-campo="${campo}"]`);
        if (!el) {
            continue;
        }
        if (campo === 'situacao') {
            const marcada = raiz.querySelector('[data-os-negociacao-campo="situacao"]:checked');
            saida[campo] = marcada ? marcada.value : '';
        } else {
            saida[campo] = el.value ?? '';
        }
    }
    return saida;
}

/** Restaura os controles do diálogo a partir dos hidden (re-render após recusa). */
export function restaurarTrilha(raiz, formulario) {
    for (const campo of CAMPOS) {
        const nome = TRILHA[campo];
        const oculto = formulario.querySelector(`[data-os-trilha="${nome}"]`);
        const valor = String(oculto?.value ?? '');
        if (valor === '') {
            continue;
        }
        const el = raiz.querySelector(`[data-os-negociacao-campo="${campo}"]`);
        if (!el) {
            continue;
        }
        if (campo === 'situacao') {
            const alvo = raiz.querySelector(`[data-os-negociacao-campo="situacao"][value="${valor}"]`);
            if (alvo) {
                alvo.checked = true;
            }
        } else {
            el.value = valor;
        }
    }
}

/** Escreve a trilha nos hidden do formulário. Um único ponto de saída para o POST. */
export function escreverTrilha(formulario, trilha) {
    const payload = payloadDaTrilha(trilha);
    for (const [nome, valor] of Object.entries(payload)) {
        const el = formulario.querySelector(`[data-os-trilha="${nome}"]`);
        if (el) {
            el.value = valor;
        }
    }
    return payload;
}

/**
 * A trilha já está completa nos campos ocultos? É o caso de um re-render depois de
 * recusa ou de conflito de vaga: o operador já declarou tudo e o POST seguinte não
 * pode exigir a declaração de novo — isso quebraria o salvamento em um clique do
 * calendário de conflito (certificado na missão anterior).
 */
export function trilhaPronta(formulario) {
    const valores = {};
    for (const [campo, nome] of Object.entries(TRILHA)) {
        valores[campo] = String(formulario.querySelector(`[data-os-trilha="${nome}"]`)?.value ?? '');
    }
    return erroDaTrilha(valores) === null;
}

export function iniciarNegociacaoPromessa(raiz) {
    const doc = raiz.ownerDocument ?? document;
    const dialog = doc.getElementById('os-negociacao-promessa');
    // O invólucro do módulo é renderizado fora do <form> (o diálogo vive na top
    // layer). A âncora do formulário é a própria seção de situação e prazos.
    const secao = doc.querySelector('[data-os-negociacao-form]');
    const formulario = secao?.closest('form') ?? doc.querySelector('form');
    const campoData = secao?.querySelector('[data-compromisso-date]');
    if (!formulario || !dialog || !campoData) {
        return;
    }
    const bloco = dialog.querySelector('[data-os-negociacao]');
    if (!bloco) {
        return;
    }

    // `os-id` e `promessa-vigente` vivem na SEÇÃO de situação e prazos (quem carrega o
    // módulo os/compromisso), não no invólucro do diálogo: ler de `raiz` deixaria
    // `editando` sempre falso e o modal nunca abriria no navegador.
    const osId = ((secao.dataset.osId || raiz.dataset.osId || '') + '').trim();
    const editando = osId !== '' && osId !== '0';
    const vigente = ((secao.dataset.promessaVigente ?? raiz.dataset.promessaVigente ?? '') + '').trim();
    const campoDataDialogo = dialog.querySelector('[data-os-negociacao-campo="novaData"]');
    if (campoDataDialogo) {
        // HOM-16-R1: o seletor do diálogo é uma EXTENSÃO do campo do formulário, não
        // um controle independente — duas caixas de data dariam duas verdades para o
        // mesmo POST. Toda decisão (guarda de recusa, payload, validação do servidor)
        // continua lendo `campoData`.
        campoDataDialogo.addEventListener('change', () => {
            const iso = normalizarData(campoDataDialogo.value);
            if (iso === null) {
                return;
            }
            campoData.value = iso;
            mostrarNova();
            erro(null);
        });
    }
    const mostrarNova = () => {
        const alvo = dialog.querySelector('[data-os-negociacao-nova]');
        // HOM-16-R1: depois de uma recusa, escolher OUTRA data é a correção mais
        // comum. O diálogo ganha um seletor ligado ao mesmo valor do formulário: o
        // operador corrige sem fechar o modal (fechar = cancelar = manter a atual).
        if (campoDataDialogo && campoDataDialogo.value !== campoData.value) {
            campoDataDialogo.value = campoData.value ?? '';
        }
        if (!alvo) {
            return;
        }
        // O POST e o banco usam ISO; a TELA mostra dia/mês/ano, que e o formato com que
        // o operador le a promessa atual logo ao lado. Mostrar as duas formatos no mesmo
        // cartao (18/06/2031 x 2031-07-15) faria o operador comparar strings, nao datas.
        const iso = normalizarData(campoData.value);
        alvo.textContent = iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)}` : '—';
        alvo.dataset.iso = iso ?? '';
    };
    const erro = (mensagem) => {
        const alvo = dialog.querySelector('[data-os-negociacao-erro]');
        if (!alvo) {
            return;
        }
        alvo.textContent = mensagem ?? '';
        alvo.hidden = mensagem === null || mensagem === '';
    };
    const dica = () => {
        const alvo = dialog.querySelector('[data-os-negociacao-dica]');
        const mapa = alvo ? JSON.parse(alvo.dataset.dicas || '{}') : {};
        if (!alvo) {
            return;
        }
        const trilha = lerTrilha(bloco);
        alvo.textContent = mapa[trilha.tipo] ?? '';
    };

    let enviando = false;
    let autorizar = false;
    let cancelando = false;
    let enviado = false;
    // Revisão consciente de etapa (AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION).
    const selectStatus = formulario.querySelector('select[name="status"]');
    const statusOriginal = String(selectStatus?.dataset?.osStatusAnterior ?? '').trim();
    const marcaEncerramento = () => {
        if (!campoData) return;
        const atual = String(selectStatus?.value ?? '').trim();
        const terminalAtual = statusEhTerminal(atual);
        const terminalOriginal = statusEhTerminal(statusOriginal);
        if (terminalAtual && !terminalOriginal) {
            campoData.dataset.promessaEncerrada = '1';
        } else if (terminalAtual && normalizarData(campoData.value) === normalizarData(vigente)) {
            campoData.dataset.promessaEncerrada = '1';
        } else {
            campoData.dataset.promessaEncerrada = campoData.dataset.promessaEncerradaOriginal ?? '0';
        }
        campoData.dispatchEvent(new Event('change', { bubbles: true }));
    };
    selectStatus?.addEventListener('change', marcaEncerramento);
    const revisaoAtiva = selectStatus?.dataset?.osRevisaoStatus === '1';
    const campoDecisaoRevisao = formulario.querySelector('[data-os-revisao-campo="revisao_compromisso_status"]');
    const campoMotivoRevisao = formulario.querySelector('[data-os-revisao-campo="revisao_compromisso_motivo"]');
    const campoMotivoChaveRevisao = formulario.querySelector('[data-os-revisao-campo="revisao_compromisso_motivo_chave"]');
    const blocoRevisao = dialog.querySelector('[data-os-revisao-bloco]');
    const botaoManter = dialog.querySelector('[data-os-negociacao-manter]');
    let emModoRevisao = false;
    let statusAntesDaRevisao = null;

    const escreverDecisaoRevisao = (valor, motivo, chaveMotivo) => {
        if (campoDecisaoRevisao) {
            campoDecisaoRevisao.value = valor ?? '';
        }
        if (campoMotivoRevisao) {
            campoMotivoRevisao.value = motivo ?? '';
        }
        if (campoMotivoChaveRevisao) {
            campoMotivoChaveRevisao.value = chaveMotivo ?? '';
        }
    };
    const limparDecisaoRevisao = () => escreverDecisaoRevisao('', '', '');

    /** Preenche e exibe (ou oculta) o bloco de contexto da revisão no diálogo. */
    const pintarContextoRevisao = (contexto) => {
        if (!blocoRevisao) {
            return;
        }
        const visivel = contexto !== null && contexto !== undefined;
        blocoRevisao.classList.toggle('hidden', !visivel);
        blocoRevisao.classList.toggle('flex', visivel);
        if (botaoManter) {
            // "Manter a data vigente" só existe quando há promessa vigente para manter;
            // sem promessa anterior, a decisão honesta é a primeira data (ou o servidor
            // aceita `sem_compromisso` explícito pelo mesmo botão, com rótulo próprio).
            const temVigente = visivel && normalizarData(contexto?.promessaVigente) !== null;
            botaoManter.classList.toggle('hidden', !visivel);
            botaoManter.textContent = temVigente
                ? 'Manter a data prometida vigente'
                : 'Manter sem promessa registrada (decisão explícita)';
        }
        if (!visivel) {
            return;
        }
        const br = (iso) => {
            const n = normalizarData(iso);
            return n ? `${n.slice(8, 10)}/${n.slice(5, 7)}/${n.slice(0, 4)}` : 'sem promessa registrada';
        };
        const por = (seletor, texto) => {
            const el = blocoRevisao.querySelector(seletor);
            if (el) {
                el.textContent = texto;
            }
        };
        por('[data-os-revisao-status-anterior]', contexto.statusAnterior || '—');
        por('[data-os-revisao-status-novo]', contexto.statusNovo || '—');
        por('[data-os-revisao-promessa]', br(contexto.promessaVigente));
        por('[data-os-revisao-motivo]', contexto.motivoTexto || '—');
        por('[data-os-revisao-situacao]', contexto.situacaoTexto || '');
    };

    /** Abre o MESMO diálogo em modo de revisão de etapa, com o contexto real. */
    const abrirRevisao = (contexto, mensagemServidor) => {
        emModoRevisao = true;
        statusAntesDaRevisao = statusAntesDaRevisao
            ?? (selectStatus ? valorAnteriorDoStatus() : statusOriginal);
        pintarContextoRevisao(contexto);
        // Sugestão de motivo: pré-seleciona a opção canônica correspondente. É
        // SUGESTÃO editável — o operador confirma, altera ou complementa; nada é
        // declarado automaticamente como fato.
        //
        // HOM-25: o `<select>` do diálogo usa o RÓTULO como `value` (o POST leva o
        // texto do motivo, não a chave). Tentar atribuir a chave deixava o select
        // vazio e a sugestão nunca aparecia — o operador levava "Escolha o motivo da
        // alteração." ao confirmar. Aqui o rótulo é a primeira tentativa; a chave
        // continua como reserva para selects que a usem.
        const campoMotivo = dialog.querySelector('[data-os-negociacao-campo="motivo"]');
        if (campoMotivo && contexto?.motivoChave) {
            const candidatos = [contexto.motivoRotulo, contexto.motivoChave]
                .filter((v) => typeof v === 'string' && v !== '');
            let aplicado = false;
            for (const candidato of candidatos) {
                campoMotivo.value = candidato;
                if (campoMotivo.value === candidato) {
                    aplicado = true;
                    break;
                }
            }
            if (!aplicado) {
                campoMotivo.value = '';
            }
        }
        if (campoMotivoChaveRevisao && contexto?.motivoChave) {
            campoMotivoChaveRevisao.value = contexto.motivoChave;
        }
        const campoDeclaracao = dialog.querySelector('[data-os-negociacao-campo="declaracao"]');
        if (campoDeclaracao && contexto?.motivoTexto) {
            campoDeclaracao.value = contexto.motivoTexto;
        }
        abrir(mensagemServidor ?? null);
    };

    /** Último status confirmado (sem decisão pendente) — o ponto de restauração. */
    let statusConfirmado = statusOriginal;
    const valorAnteriorDoStatus = () => statusConfirmado;

    const abrir = (mensagemServidor) => {
        mostrarNova();
        restaurarTrilha(bloco, formulario);
        dica();
        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) {
                dialog.showModal();
            }
        } else {
            dialog.setAttribute('open', '');
        }
        // HOM-16-R1: a crítica do servidor entra DENTRO do diálogo, junto dos campos
        // que precisam ser corrigidos — não apenas no topo da página, onde o operador
        // a via sem nenhuma porta de volta (a tela presa relatada na OS 1302).
        if (mensagemServidor) {
            erro(String(mensagemServidor));
        }
        dialog.querySelector('[data-os-negociacao-campo="tipo"]')?.focus();
    };

    const fechar = () => {
        if (typeof dialog.close === 'function' && dialog.open) {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    };

    // Cancelar: a promessa registrada não muda. Devolve o campo para a data vigente e
    // não submete — nenhum registro artificial é escrito. No MODO DE REVISÃO, cancelar
    // também cancela a transição pendente: restaura a seleção de status ANTERIOR e
    // preserva todos os demais dados preenchidos na OS (§5 da missão de revisão).
    const cancelar = () => {
        if (cancelando) {
            return;
        }
        cancelando = true;
        if (normalizarData(vigente) !== null) {
            campoData.value = vigente;
        }
        for (const nome of Object.values(TRILHA)) {
            const el = formulario.querySelector(`[data-os-trilha="${nome}"]`);
            if (el) {
                el.value = '';
            }
        }
        const acordo = formulario.querySelector('[data-os-trilha="acordo_cliente"]');
        if (acordo) {
            acordo.value = '';
        }
        limparDecisaoRevisao();
        if (emModoRevisao) {
            // Cancelou a revisão = cancelou a transição pendente: o select volta ao
            // status confirmado e nenhum estado intermediário fica entre tela e banco.
            if (selectStatus && statusAntesDaRevisao !== null) {
                selectStatus.value = statusAntesDaRevisao;
            }
            emModoRevisao = false;
            statusAntesDaRevisao = null;
            pintarContextoRevisao(null);
        }
        autorizar = false;
        enviando = false;
        enviado = false;
        fechar();
        cancelando = false;
        campoData.dispatchEvent(new Event('change', { bubbles: true }));
    };

    for (const botao of dialog.querySelectorAll('[data-os-negociacao-cancelar]')) {
        botao.addEventListener('click', cancelar);
    }
    // Esc / clique no fundo fecham pelo componente de modal; o estado volta ao mesmo
    // lugar: sem trilha no POST e com a data vigente no campo.
    dialog.addEventListener('close', () => {
        if (!autorizar) {
            cancelar();
        }
    });
    dialog.addEventListener('cancel', (evento) => {
        evento.preventDefault();
        cancelar();
    });

    for (const campo of CAMPOS) {
        for (const el of dialog.querySelectorAll(`[data-os-negociacao-campo="${campo}"]`)) {
            el.addEventListener('change', () => {
                erro(null);
                dica();
                // HOM-16-R1: canal é contexto da comunicação. Ao declarar "ainda não
                // contatado", um canal digitado antes deixa de ter sentido e não pode
                // viajar como fato.
                if (campo === 'situacao' && SITUACOES_SEM_CANAL.includes(el.value ?? '')) {
                    const canal = dialog.querySelector('[data-os-negociacao-campo="canal"]');
                    if (canal) {
                        canal.value = '';
                    }
                }
            });
            el.addEventListener('input', () => erro(null));
        }
    }

    const confirmar = () => {
        // Guarda de duplicacao: um clique a mais nao pode virar um POST a mais. Sem
        // isto, triplo clique no botao confirmava a renegociacao tres vezes (provado
        // em teste de DOM). O `enviado` so e resetado quando a pagina vai embora junto
        // com o submit; se o servidor recusar, a propria pagina recarrega e recomeca.
        if (enviado) {
            return;
        }
        // HOM-24 — no modo de revisão de etapa, confirmar com a data IGUAL à promessa
        // vigente (ou sem data) NÃO é `nova_data`: é manter a data. O servidor recusa
        // `nova_data` sem data nova (`decisaoResolve` exige que a promessa tenha
        // mudado) e reabre o modal — era o laço relatado na homologação: o operador
        // confirmava, a página voltava com o mesmo diálogo e nada gravava. Aqui a
        // decisão honesta é gravada pelo mesmo caminho do botão "Manter" (histórico
        // `revisao_status`, sem renegociação, sem duplicar vaga, sem encerrar a
        // promessa) e o POST sai uma única vez.
        if (emModoRevisao) {
            const dataAlvo = normalizarData(campoData.value);
            const dataVigente = normalizarData(vigente);
            if (dataAlvo === null || dataAlvo === dataVigente) {
                manterPromessa();
                return;
            }
        }
        const trilha = lerTrilha(bloco);
        const pendencia = erroDaTrilha(trilha);
        if (pendencia !== null) {
            erro(pendencia);
            return;
        }
        escreverTrilha(formulario, trilha);
        // Confirmação com nova data TAMBÉM resolve a revisão de etapa: fluxo ÚNICO
        // para mudança de status + data simultâneas (§8/A25) — um só modal, um só POST.
        if (emModoRevisao) {
            escreverDecisaoRevisao('nova_data', '');
            emModoRevisao = false;
            pintarContextoRevisao(null);
            if (selectStatus) {
                statusConfirmado = selectStatus.value;
                statusAntesDaRevisao = null;
            }
        }
        erro(null);
        autorizar = true;
        enviado = true;
        fechar();
        // requestSubmit() mantém a validação nativa e o handler de duplo-envio do
        // formulário/padrao; um segundo clique é ignorado pela guarda acima.
        if (typeof formulario.requestSubmit === 'function') {
            formulario.requestSubmit();
        } else {
            formulario.submit();
        }
    };
    for (const botao of dialog.querySelectorAll('[data-os-negociacao-confirmar]')) {
        botao.addEventListener('click', confirmar);
    }

    // Decisão B da revisão de etapa: MANTER a data prometida vigente. Registra a
    // revisão no histórico do servidor sem renegociação fictícia, sem duplicar vaga e
    // sem encerrar a promessa; permite a mudança operacional no mesmo POST atômico.
    const manterPromessa = () => {
        if (enviado) {
            return;
        }
        const temVigente = normalizarData(vigente) !== null;
        const declaracao = dialog.querySelector('[data-os-negociacao-campo="declaracao"]');
        const motivo = dialog.querySelector('[data-os-negociacao-campo="motivo"]');
        const justificativa = String(declaracao?.value ?? '').trim();
        const chaveMotivo = String(motivo?.value ?? '').trim() || String(campoMotivoChaveRevisao?.value ?? '').trim() || 'outro';
        if (justificativa === '') {
            erro('Confirme ou complemente o motivo sugerido para registrar a revisão.');
            declaracao?.focus();
            return;
        }
        escreverDecisaoRevisao(temVigente ? 'manter' : 'sem_compromisso', justificativa, chaveMotivo);
        // A data do formulário volta a ser exatamente a vigente: manter é manter — sem
        // deslocamento de vaga, sem renegociação, sem consumo de capacidade adicional.
        if (temVigente) {
            campoData.value = vigente;
        }
        for (const nome of Object.values(TRILHA)) {
            const el = formulario.querySelector(`[data-os-trilha="${nome}"]`);
            if (el) {
                el.value = '';
            }
        }
        erro(null);
        emModoRevisao = false;
        pintarContextoRevisao(null);
        if (selectStatus) {
            statusConfirmado = selectStatus.value;
            statusAntesDaRevisao = null;
        }
        autorizar = true;
        enviado = true;
        fechar();
        if (typeof formulario.requestSubmit === 'function') {
            formulario.requestSubmit();
        } else {
            formulario.submit();
        }
    };
    for (const botao of dialog.querySelectorAll('[data-os-negociacao-manter]')) {
        botao.addEventListener('click', manterPromessa);
    }

    // GATILHO AUTOMÁTICO (§3): a mudança EFETIVA do select para Orçamento/Aguardando
    // Peças abre o modal de revisão imediatamente — antes de qualquer gravação.
    // Em Andamento, estados terminais e demais transições não abrem nada (§4).
    selectStatus?.addEventListener('change', () => {
        if (!revisaoAtiva || !editando) {
            return;
        }
        const novo = String(selectStatus.value ?? '').trim();
        if (!exigeRevisaoDeStatus({ editando, statusAnterior: statusOriginal, statusNovo: novo })) {
            // A comparação SEMPRE usa o status confirmado pelo banco ao carregar a
            // edição (`statusOriginal`), nunca uma seleção intermediária ainda não
            // salva. Assim Aberto -> Em Andamento -> Aguardando Peças continua sendo
            // uma transição efetiva desde Aberto e abre a revisão corretamente.
            limparDecisaoRevisao();
            return;
        }
        const contexto = montarContextoRevisao({
            statusAnterior: statusConfirmado,
            statusNovo: novo,
            vigenteIso: vigente,
            hojeIso: secao.dataset.hojeOperacional ?? '',
        });
        statusAntesDaRevisao = statusConfirmado;
        abrirRevisao(contexto, null);
    });

    campoData.addEventListener('change', mostrarNova);

    formulario.addEventListener('submit', (evento) => {
        if (autorizar) {
            autorizar = false;
            return;
        }
        if (enviando) {
            evento.preventDefault();
            evento.stopPropagation();
            return;
        }
        // REVISÃO DE ETAPA NO SUBMIT (defesa em profundidade do gate do servidor):
        // status exigente selecionado, decisão ainda ausente e data inalterada → o
        // modal de revisão abre em vez de enviar um POST que o servidor recusaria.
        // Se a data TAMBÉM mudou, o fluxo único de negociação abaixo resolve os
        // dois em UMA confirmação (A25) — nunca dois modais consecutivos.
        // O formulário exibe a promessa persistida (ativa OU histórica). A igualdade
        // normalizada significa preservar esse fato, não criar nova promessa. Só
        // chamar o fluxo de renegociação quando a data efetivamente mudou.
        const dataMudou = vigente !== ''
            ? exigeTrilha({ editando, vigenteIso: vigente, novaIso: campoData.value })
            : normalizarData(campoData.value) !== null;
        if (revisaoAtiva && editando && selectStatus && !dataMudou && !statusEhTerminal(selectStatus.value)) {
            const decisao = String(campoDecisaoRevisao?.value ?? '').trim();
            const pendente = decisao === ''
                && exigeRevisaoDeStatus({ editando, statusAnterior: statusConfirmado, statusNovo: selectStatus.value });
            if (pendente) {
                evento.preventDefault();
                evento.stopPropagation();
                const contexto = montarContextoRevisao({
                    statusAnterior: statusConfirmado,
                    statusNovo: selectStatus.value,
                    vigenteIso: vigente,
                    hojeIso: secao.dataset.hojeOperacional ?? '',
                });
                statusAntesDaRevisao = statusConfirmado;
                abrirRevisao(contexto, null);
                return;
            }
        }
        if (!dataMudou) {
            // Data não alterada: nem modal, nem trilha, nem registro. Limpa restos de
            // uma tentativa anterior cancelada neste mesmo formulário.
            for (const nome of Object.values(TRILHA)) {
                const el = formulario.querySelector(`[data-os-trilha="${nome}"]`);
                if (el && el.value !== '') {
                    el.value = '';
                }
            }
            return;
        }
        // Trilha já declarada e válida neste POST (re-render por recusa/conflito): o
        // calendário de conflito resolve a vaga em um clique e não pode exigir que o
        // operador justifique duas vezes o mesmo fato.
        //
        // HOM-16-R1 (trava da OS 1302): quando a página volta marcando RECUSA, a
        // trilha preenchida é o eco de um salvamento que o servidor DEFEZ. Reenviá-la
        // como estava recusaria de novo, em loop, sem nenhuma janela de correção — era
        // exatamente o sintoma: o modal não reabria e a crítica ficava na tela. Aqui o
        // diálogo reabre com a mensagem dentro; o operador corrige data, tipo ou
        // situação e confirma. Conflito de AGENDA não cai neste ramo: ali o servidor
        // abre o calendário próprio e o reenvio em um clique continua valendo.
        if (trilhaPronta(formulario)) {
            const recusada = normalizarData(dialog.dataset.negociacaoDataRecusada ?? '');
            const mesmaTentativa = dialog.dataset.negociacaoRecusada === 'true'
                && recusada !== null
                && normalizarData(campoData.value) === recusada;
            if (mesmaTentativa) {
                evento.preventDefault();
                evento.stopPropagation();
                abrir(dialog.dataset.negociacaoMensagem || '');
                return;
            }
            return;
        }
        evento.preventDefault();
        evento.stopPropagation();
        enviando = true;
        abrir();
        // Reabilita a guarda mesmo que o operador cancele antes do envio.
        window.setTimeout(() => { enviando = false; }, 0);
    }, true);

    // Servidor pediu para reabrir (recusa por trilha incompleta, recusa do serviço ou
    // conflito de vaga): os campos já voltaram preenchidos, a crítica entra dentro do
    // diálogo (HOM-16-R1) e o calendário de disponibilidade segue no modal de conflito.
    //
    // Revisão de etapa recusada pelo SERVIDOR (POST direto sem decisão, corrida de
    // status, JS desabilitado): o diálogo reabre em MODO DE REVISÃO com o contexto que
    // o servidor devolveu — o gate não depende deste módulo, mas o caminho de volta é
    // o mesmo modal homologado.
    if (dialog.dataset.revisaoAberta === 'true') {
        let contextoServidor = null;
        try {
            const bruto = bloco?.dataset?.revisaoContexto ?? '';
            const parsed = bruto === '' ? null : JSON.parse(bruto);
            contextoServidor = parsed && Object.keys(parsed).length > 0
                ? {
                    statusAnterior: parsed.status_anterior ?? '',
                    statusNovo: parsed.status_novo ?? '',
                    promessaVigente: parsed.promessa_vigente ?? null,
                    motivoChave: parsed.motivo_sugerido_chave ?? '',
                    motivoRotulo: parsed.motivo_sugerido_rotulo ?? '',
                    motivoTexto: parsed.motivo_sugerido_texto ?? '',
                    situacao: parsed.situacao_compromisso ?? '',
                    situacaoTexto: parsed.situacao_descricao ?? '',
                }
                : null;
        } catch (e) {
            contextoServidor = null;
        }
        if (contextoServidor === null && selectStatus) {
            contextoServidor = montarContextoRevisao({
                statusAnterior: statusOriginal,
                statusNovo: selectStatus.value,
                vigenteIso: vigente,
                hojeIso: secao.dataset.hojeOperacional ?? '',
            });
        }
        statusAntesDaRevisao = statusOriginal !== '' ? statusOriginal : statusConfirmado;
        abrirRevisao(contextoServidor, dialog.dataset.negociacaoMensagem || '');
    } else if (dialog.dataset.modalAberto === 'true' || dialog.hasAttribute('open')) {
        abrir(dialog.dataset.negociacaoMensagem || '');
    }
}

export default iniciarNegociacaoPromessa;
