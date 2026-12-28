// HOM-21/HOM-22 — consulta e atualização de UMA negociação salva da OS.
//
// A linha do tempo da aba Compromissos marca cada movimento com `data-os-negociacao`
// (o id persistente do compromisso que aquele movimento criou) e oferece dois botões:
// "Ver detalhes" e "Atualizar negociação". Este módulo resolve o registro pelo id e o
// apresenta no diálogo `os/partes/negociacao-detalhes.php`, reusando o vocabulário e a
// estrutura do modal de renegociação aprovado pelo proprietário.
//
// Regras que este arquivo representa:
// - consultar não escreve: nada aqui faz POST; os dados vêm do payload já servido com
//   a OS (mesmo serviço, mesma leitura) ou, se o payload não cobrir o id, de um GET
//   explícito em `os/negociacao/{id}` — também somente leitura;
// - o registro exibido é SEMPRE o do id clicado. Um id ausente do payload é erro
//   legível, nunca um fallback para a negociação mais recente (HOM-21);
// - o formulário de atualização só aparece no modo "atualizar"; no modo "consulta" ele
//   fica oculto e Fechar não grava nada;
// - o submit usa `data-os-acao="negociacao"`, ou seja, o mesmo caminho certificado de
//   assets/js/modules/os/tela.js: CSRF, validação nativa, trava de reentrada, troca de
//   trechos. Nada de segundo mecanismo de envio;
// - nenhum texto do registro vira HTML: tudo por textContent.

import { get } from '../../lib/http.js?v=mapos-534-customer-column-width-20261227-r1';

const MARCADOR = 'osNegociacaoDetalhesVinculado';

/** Id persistente declarado pelo gatilho, ou 0 quando o botão não aponta para nada. */
export function idDoGatilho(gatilho) {
    const bruto = gatilho?.dataset?.osVerNegociacao ?? gatilho?.dataset?.osAtualizarNegociacao ?? '';
    const numero = Number.parseInt(String(bruto), 10);

    return Number.isInteger(numero) && numero > 0 ? numero : 0;
}

/** 'consulta' ou 'atualizar', conforme o botão clicado. */
export function modoDoGatilho(gatilho) {
    return gatilho?.dataset?.osAtualizarNegociacao !== undefined && gatilho?.dataset?.osAtualizarNegociacao !== null
        ? 'atualizar'
        : 'consulta';
}

/** Payload embutido pela view via page_data(); {} quando ausente ou inválido. */
export function lerPayload(doc, osId) {
    const alvo = doc?.getElementById?.(`dados-negociacoes-${osId}`);
    if (!alvo) {
        return {};
    }
    try {
        const dados = JSON.parse(alvo.textContent || '{}');

        return dados && typeof dados === 'object' && !Array.isArray(dados) ? dados : {};
    } catch {
        return {};
    }
}

/**
 * Normaliza os dois contratos legítimos de retorno:
 * - `page_data` da view: chaves camelCase otimizadas para a UI;
 * - GET `os/negociacao/{id}`: DTO de serviço do CI, chaves snake_case.
 * Não infere nenhum fato; só renomeia os campos realmente presentes.
 */
export function normalizarNegociacao(negociacao) {
    if (!negociacao || typeof negociacao !== 'object' || Array.isArray(negociacao)) {
        return null;
    }
    const atualizacoes = Array.isArray(negociacao.atualizacoes) ? negociacao.atualizacoes.map((a) => ({
        id: a.id ?? 0,
        evento: a.evento ?? '',
        quando: a.quando ?? a.criado_em ?? '',
        canal: a.canal ?? null,
        situacao: a.situacao ?? null,
        texto: a.texto ?? a.justificativa ?? null,
        acordo: a.acordo ?? a.acordo_cliente ?? null,
        autor: a.autor ?? null,
    })) : [];

    return {
        ...negociacao,
        id: Number(negociacao.id ?? negociacao.compromisso_id ?? 0),
        os: Number(negociacao.os ?? negociacao.os_id ?? 0),
        etapa: negociacao.etapa ?? '',
        estado: negociacao.estado ?? '',
        anterior: negociacao.anterior ?? negociacao.promessa_anterior ?? null,
        promessa: negociacao.promessa ?? negociacao.promessa_atual ?? null,
        tipo: negociacao.tipo ?? negociacao.tipo_alteracao ?? null,
        justificativa: negociacao.justificativa ?? null,
        canalOriginal: negociacao.canalOriginal ?? negociacao.canal ?? null,
        canalAtual: negociacao.canalAtual ?? negociacao.canal_atual ?? negociacao.canal ?? null,
        situacaoOriginal: negociacao.situacaoOriginal ?? negociacao.situacao_original ?? null,
        situacao: negociacao.situacao ?? negociacao.situacao_atual ?? null,
        acordo: negociacao.acordo ?? negociacao.acordo_cliente ?? null,
        quando: negociacao.quando ?? negociacao.criado_em ?? '',
        autor: negociacao.autor ?? null,
        substituida: negociacao.substituida ?? Boolean(negociacao.substituida_por),
        substituidaPor: negociacao.substituidaPor ?? negociacao.substituida_por ?? null,
        renegociacao: negociacao.renegociacao ?? false,
        atualizacoes,
    };
}

/**
 * A negociação do id pedido, exatamente por id.
 *
 * Retorna null quando aquele id não existe no payload: é isso que impede o modal de
 * mostrar "a mais recente" para todos os registros (HOM-21).
 */
export function negociacaoDoPayload(payload, id) {
    const chave = String(id);
    const bruto = (payload || {})[chave] ?? (payload || {})[Number(id)];
    const normalizada = normalizarNegociacao(bruto);

    return normalizada && Number(normalizada.id) === Number(id) ? normalizada : null;
}

/** Data ISO (AAAA-MM-DD) → d/m/AAAA; texto vazio quando não é data. */
export function dataBr(texto) {
    const iso = String(texto ?? '').trim();
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso);
    if (!m) {
        return '';
    }

    return `${m[3]}/${m[2]}/${m[1]}`;
}

/** Momento completo (AAAA-MM-DD HH:MM:SS) → "d/m/AAAA às HH:MM"; '' quando ausente. */
export function momento(texto) {
    const bruto = String(texto ?? '').trim();
    if (bruto === '') {
        return '';
    }
    const dia = dataBr(bruto);
    const hora = /(\d{2}):(\d{2})/.exec(bruto.slice(10));

    return dia === '' ? bruto : `${dia}${hora ? ` às ${hora[1]}:${hora[2]}` : ''}`;
}

/** Rótulo de vocabulário com fallback honesto: chave crua, nunca silêncio. */
export function rotuloDe(mapas, grupo, chave) {
    const alvo = String(chave ?? '');
    if (alvo === '') {
        return '';
    }

    return String(mapas?.[grupo]?.[alvo] ?? alvo.replace(/_/g, ' '));
}

/**
 * O que dizer quando um campo não foi registrado na época.
 *
 * §HOM-20 proíbe transformar ausência em acordo. Cada campo incógnito devolve um texto
 * explícito, nunca "—" solto que o leitor poderia interpretar como "nada a declarar".
 */
export function textoOuFonte(valor, fonte, ausente) {
    const bruto = String(valor ?? '').trim();
    if (bruto !== '') {
        return bruto;
    }

    return String(fonte ?? '') === 'ausente' ? ausente : '—';
}

/** Aplica `texto` em textContent de cada alvo (null é ignorado). */
export function escrever(alvo, texto) {
    if (alvo) {
        alvo.textContent = String(texto ?? '');
    }
}

/**
 * Escreve num campo de formulário.
 *
 * `value` é o que o POST leva; `textContent` num <textarea> só define o valor padrão
 * enquanto o campo não foi editado (dirty-value flag), então depois de o operador
 * digitar, escrever textContent deixaria o POST com o texto antigo.
 */
export function escreverCampo(alvo, texto) {
    if (!alvo) {
        return;
    }
    if ('value' in alvo) {
        alvo.value = String(texto ?? '');
    } else {
        alvo.textContent = String(texto ?? '');
    }
}

/**
 * Preenche o diálogo com o registro. Somente leitura do lado do servidor: nenhuma
 * chamada de escrita acontece aqui.
 */
export function preencherDialogo(dialogo, negociacao, mapas, modo, opcoes = {}) {
    const alvo = (seletor) => dialogo?.querySelector?.(seletor);
    const fonte = opcoes.fonte ?? 'registro';
    const naoRegistrado = String(mapas?.fonte?.ausente ?? 'não registrado na época');

    escrever(alvo('[data-os-neg-identidade]'), `#${negociacao.id} · OS ${negociacao.os}`);
    escrever(alvo('[data-os-neg-quando]'), momento(negociacao.quando) || naoRegistrado);
    escrever(alvo('[data-os-neg-autor]'), negociacao.autor || naoRegistrado);
    escrever(alvo('[data-os-neg-etapa]'), rotuloDe(mapas, 'etapas', negociacao.etapa) || naoRegistrado);
    escrever(alvo('[data-os-neg-anterior]'), dataBr(negociacao.anterior) || (negociacao.renegociacao === false ? 'sem promessa anterior' : naoRegistrado));
    escrever(alvo('[data-os-neg-promessa]'), dataBr(negociacao.promessa) || naoRegistrado);
    escrever(alvo('[data-os-neg-tipo]'), rotuloDe(mapas, 'tipos', negociacao.tipo) || naoRegistrado);
    escrever(alvo('[data-os-neg-motivo]'), negociacao.motivo || naoRegistrado);
    escrever(alvo('[data-os-neg-canal]'), rotuloDe(mapas, 'canais', negociacao.canalAtual || negociacao.canal) || naoRegistrado);
    escrever(alvo('[data-os-neg-canal-original]'), rotuloDe(mapas, 'canais', negociacao.canalOriginal || negociacao.canal) || naoRegistrado);
    escrever(alvo('[data-os-neg-situacao]'), rotuloDe(mapas, 'situacoes', negociacao.situacao) || naoRegistrado);
    escrever(alvo('[data-os-neg-situacao-original]'), rotuloDe(mapas, 'situacoes', negociacao.situacaoOriginal) || naoRegistrado);
    escrever(alvo('[data-os-neg-justificativa]'), textoOuFonte(negociacao.justificativa, fonte, naoRegistrado));

    // `Number(null)` é 0. Tratar acordo por coercão apagaria justamente a diferença
    // entre "o cliente não concordou" (0) e "ninguém declarou" (NULL) — e é NULL que a
    // especificação proíbe converter em acordo. A checagem é por tipo, não por valor.
    const acordo = negociacao.acordo === null || negociacao.acordo === undefined || negociacao.acordo === ''
        ? null
        : (Number(negociacao.acordo) === 1 ? 1 : 0);
    escrever(
        alvo('[data-os-neg-acordo]'),
        acordo === 1 ? 'acordo registrado (cliente concordou)'
            : acordo === 0 ? 'sem acordo (recusa ou pendência registrada)'
                : `acordo não informado${fonte === 'ausente' ? ` — ${naoRegistrado.toLowerCase()}` : ''}`
    );

    // Atualizações posteriores: cada uma com hora real do registro, nunca retroativa.
    const bloco = alvo('[data-os-neg-atualizacoes-bloco]');
    const lista = alvo('[data-os-neg-atualizacoes]');
    const itens = Array.isArray(negociacao.atualizacoes) ? negociacao.atualizacoes : [];
    if (bloco && lista) {
        lista.replaceChildren();
        for (const item of itens) {
            const li = dialogo.ownerDocument?.createElement?.('li') ?? null;
            if (!li) {
                continue;
            }
            const partes = [
                momento(item.quando) || 'sem hora',
                rotuloDe(mapas, 'eventos', item.evento) || String(item.evento ?? '').replace(/_/g, ' '),
                item.canal ? `via ${rotuloDe(mapas, 'canais', item.canal)}` : '',
                item.autor ? `por ${item.autor}` : '',
                item.texto ? `"${item.texto}"` : '',
            ].filter((parte) => parte !== '');
            li.textContent = partes.join(' · ');
            lista.appendChild(li);
        }
        bloco.hidden = itens.length === 0;
    }

    // Proposta superada: registrar a resposta aqui NÃO move a data vigente.
    const aviso = alvo('[data-os-neg-superada]');
    if (aviso) {
        const substituida = Boolean(negociacao.substituida) || Number(negociacao.substituidaPor) > 0;
        aviso.hidden = !substituida;
        aviso.textContent = substituida
            ? `Esta proposta foi superada por uma nova (negociação #${negociacao.substituidaPor ?? '?'}). Confirmar ou recusar aqui documenta o fato desta proposta`
                + ' e não altera a data operacional vigente nem é atribuída à proposta mais recente.'
            : '';
    }

    // Campos do formulário: os dados PERSISTIDOS daquela negociação (HOM-22 F).
    const radioSituacao = negociacao.situacao || negociacao.situacaoOriginal || '';
    // O vocabulário é fechado (`SITUACOES`), e a chave só pode nomear um seletor
    // seguro; qualquer outra coisa é ignorada em vez de virar seletor quebrado.
    if (/^[a-z_]+$/.test(radioSituacao)) {
        const radio = alvo(`[data-os-negociacao-consulta] input[name="situacao"][value="${radioSituacao}"]`);
        if (radio) {
            radio.checked = true;
        }
    }
    const select = (nome, valor) => {
        const campo = alvo(`[data-os-negociacao-consulta] [name="${nome}"]`);
        if (campo) {
            campo.value = String(valor ?? '');
        }
    };
    select('canal', negociacao.canalAtual ?? negociacao.canal ?? '');
    select('motivo', negociacao.motivo ?? '');
    escreverCampo(alvo('[data-os-negociacao-consulta] textarea[name="declaracao"]'), negociacao.justificativa ?? '');
    const hidden = alvo('[data-os-negociacao-consulta] input[name="compromisso_id"]');
    if (hidden) {
        hidden.value = String(negociacao.id);
    }

    // Modo: consulta não oferece gravação; atualização abre o formulário.
    const formulario = alvo('[data-os-negociacao-consulta] form');
    if (formulario) {
        formulario.hidden = modo !== 'atualizar';
    }
    const avisoConsulta = alvo('[data-os-neg-aviso]');
    if (avisoConsulta) {
        avisoConsulta.textContent = modo === 'atualizar'
            ? 'Os campos abaixo já trazem o que foi salvo. Ajuste só o que mudou e salve: nada aqui move prazo ou vaga.'
            : 'Consultando a negociação salva. Nenhum dado é alterado; fechar este diálogo não grava nada.';
    }
    const erro = alvo('[data-os-neg-erro]');
    if (erro) {
        erro.hidden = true;
        erro.textContent = '';
    }
}

/** Mensagem quando o id clicado não existe no payload servido. */
export function mensagemInexistente(id) {
    return `Não foi possível carregar a negociação #${id}. Recarregue a tela da OS; nada foi alterado.`;
}

export function iniciar(raiz) {
    const doc = raiz?.ownerDocument ?? document;
    const dialogo = doc.getElementById?.('os-negociacao-detalhes');
    if (!dialogo || !doc.getElementById) {
        return;
    }
    const osId = String(dialogo.dataset.osId ?? raiz?.dataset?.osId ?? '').trim();
    const mapas = (() => {
        try {
            return JSON.parse(dialogo.dataset.mapas || '{}');
        } catch {
            return {};
        }
    })();

    // Um único delegado por documento: a parte de compromissos é trocada por innerHTML
    // depois de cada gravação, e registrar por instância empilharia listeners.
    if (doc[MARCADOR] !== true) {
        doc[MARCADOR] = true;
        doc.addEventListener('click', async (evento) => {
            const gatilho = evento.target?.closest?.('[data-os-ver-negociacao],[data-os-atualizar-negociacao]');
            if (!gatilho) {
                return;
            }
            evento.preventDefault();
            const id = idDoGatilho(gatilho);
            const modo = modoDoGatilho(gatilho);
            const alvo = doc.getElementById?.('os-negociacao-detalhes');
            if (!alvo || id === 0) {
                return;
            }
            let registro = negociacaoDoPayload(lerPayload(doc, osId), id);
            abrir(alvo);
            if (registro) {
                preencherDialogo(alvo, registro, mapas, modo, { fonte: 'registro' });

                return;
            }
            // Payload não cobre o id (fragmento antigo em cache): consulta o endpoint,
            // que é GET e não escreve. Falhar explícito é melhor que adivinhar.
            preencherDialogo(alvo, registroVazia(id), mapas, modo, { fonte: 'ausente' });
            const url = String(alvo.querySelector?.('[data-os-negociacao-consulta]')?.dataset?.atualizarUrl ?? '')
                .replace(/atualizarNegociacao\/?$/, 'negociacao/');
            try {
                const corpo = url !== '' ? await get(`${url}${id}`) : null;
                if (corpo?.result === true && corpo.negociacao) {
                    const negociacao = normalizarNegociacao(corpo.negociacao);
                    if (negociacao && Number(negociacao.id) === id && Number(negociacao.os) === Number(osId)) {
                        preencherDialogo(alvo, negociacao, mapas, modo, { fonte: 'registro' });
                    } else {
                        escrever(alvo.querySelector('[data-os-neg-aviso]'), mensagemInexistente(id));
                    }
                } else {
                    escrever(alvo.querySelector('[data-os-neg-aviso]'), mensagemInexistente(id));
                }
            } catch {
                escrever(alvo.querySelector('[data-os-neg-aviso]'), mensagemInexistente(id));
            }
        });
    }
}

/** Registro de espera: id knowable, todo o resto declarado como não carregado. */
export function registroVazia(id) {
    return {
        id, os: 0, etapa: '', estado: '', promessa: null, anterior: null, tipo: null,
        motivo: null, justificativa: null, canal: null, situacaoOriginal: null, situacao: null,
        acordo: null, quando: '', autor: null, urgencia: '', vigente: false, substituida: false,
        substituidaPor: null, legado: false, atualizacoes: [], renegociacao: false,
    };
}

function abrir(dialogo) {
    if (typeof dialogo.showModal === 'function') {
        if (!dialogo.open) {
            dialogo.showModal();
        }
    } else {
        dialogo.setAttribute('open', '');
    }
}

export default iniciar;
