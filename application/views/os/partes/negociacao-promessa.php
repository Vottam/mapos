<?php
/**
 * HOM-16 §4 — diálogo de renegociação da data prometida.
 *
 * Renderizado junto do modal de conflito de disponibilidade, ou seja, FORA do
 * `<form>`: o `<dialog>` vive na top layer e não precisa ser filho do formulário. Os
 * portadores da trilha ficam dentro do form (see `osTrilhaNegociacaoCampos()`), e o
 * módulo `assets/js/modules/os/negociacao-promessa.js` copia o que foi digitado para
 * eles antes de submeter. Por isso nenhum controle daqui tem `name`: um diálogo
 * fechado não pode travar um salvamento normal, e o POST continua tendo um único
 * vocabulário de campos.
 *
 * O invólucro com `data-module` é o que liga o módulo: o `<dialog>` em si já carrega
 * `data-module="componentes/modal"` do componente, e um elemento só recebe um módulo.
 *
 * @var object|null $os
 * @var string      $promessaVigente
 * @var array<string,mixed> $opcoes
 * @var bool        $aberto
 */
if ($os === null) {
    return;
}

$tipos = (array) ($opcoes['tipos'] ?? []);
$motivos = (array) ($opcoes['motivos'] ?? []);
$canais = (array) ($opcoes['canais'] ?? []);
$situacoes = (array) ($opcoes['situacoes'] ?? []);
$prometidaBr = $promessaVigente !== '' ? dataBr($promessaVigente) : 'sem promessa registrada';
$revisaoContexto = is_array($revisaoContexto ?? null) ? $revisaoContexto : null;
$revisaoAberta = ! empty($revisaoAberta);
$motivos = (array) ($opcoes['motivos'] ?? []);
$motivos = [
    'aprovacao_orcamento' => $motivos['aprovacao_orcamento'] ?? 'Aprovação do orçamento / nova etapa',
    'necessidade_peca' => $motivos['necessidade_peca'] ?? 'Necessidade de peça',
    'atraso_fornecedor' => $motivos['atraso_fornecedor'] ?? 'Atraso de fornecedor',
    'complexidade_tecnica' => $motivos['complexidade_tecnica'] ?? 'Complexidade técnica adicional',
    'reorganizacao_agenda' => $motivos['reorganizacao_agenda'] ?? 'Reorganização da agenda',
    'solicitacao_cliente' => $motivos['solicitacao_cliente'] ?? 'Solicitação do cliente',
    'outro' => $motivos['outro'] ?? 'Outro',
];
$dicas = [
    'primeira_promessa' => 'Ainda não havia data prometida registrada para esta OS.',
    'nova_etapa' => 'A etapa anterior foi cumprida; este é o prazo de uma etapa nova, não uma renegociação por descumprimento.',
    'renegociacao' => 'A promessa vigente ainda não foi cumprida e o prazo operacional vai mudar. A situação escolhida abaixo documenta o que de fato aconteceu com o cliente.',
    'regularizacao_legado' => 'Regularização inicial de uma OS antiga: nenhum contato ou acordo histórico é fabricado.',
];
$optionsHtml = static function (array $mapa, bool $usarChave = true): string {
    $itens = '';
    foreach ($mapa as $chave => $rotulo) {
        $valor = $usarChave ? (string) $chave : (string) $rotulo;
        $itens .= '<option value="' . e($valor) . '">' . e((string) $rotulo) . '</option>';
    }

    return $itens;
}
?>
<div <?= js_module('os/negociacao-promessa') ?>>
<?= component('modal', [
    'id' => 'os-negociacao-promessa',
    'title' => 'Registrar a alteração da data prometida',
    'size' => 'lg',
    'open' => ! empty($aberto),
    'footer' => null,
    // HOM-16-R1: quando o servidor recusou este mesmo salvamento, a página volta com
    // o diálogo aberto, a crítica escrita dentro dele e a trilha preenchida. O
    // módulo usa esses dois atributos para distinguir "recusa da trilha" (reabrir e
    // corrigir) de "conflito de agenda" (escolher outra vaga em um clique).
    'attrs' => [
        // HOM-16-R1: quando o servidor recusou o salvamento por QUESTÃO DE TRILHA
        // (não por vaga), a página volta com o diálogo aberto e a crítica escrita
        // DENTRO dele. `data-negociacao-recusada` é o que distingue isso do conflito
        // de agenda, no qual o reenvio em um clique pelo calendário é certificado.
        'data-negociacao-recusada' => ! empty($recusada) ? 'true' : 'false',
        'data-negociacao-mensagem' => (string) ($mensagemServidor ?? ''),
        // A data que o servidor recusou: reenviá-la seria recusar de novo (loop).
        // Escolher OUTRA data destrava o envio sem precisar do diálogo.
        'data-negociacao-data-recusada' => (string) ($dataRecusada ?? ''),
        // Modo de revisão de etapa: '1' quando o servidor recusou a transição por
        // falta de decisão explícita sobre a promessa (reabertura automática).
        'data-revisao-aberta' => $revisaoAberta ? 'true' : 'false',
    ],
    'body' => new HtmlSeguro(
        '<div class="flex flex-col gap-4" data-os-negociacao'
        . ' data-promessa-vigente="' . e($promessaVigente) . '"'
        // Contexto da revisão em JSON para o módulo JS pré-preencher o bloco quando o
        // servidor reabre o diálogo após recusa (ou quando o gatilho é automático).
        . ' data-revisao-contexto="' . e(json_encode($revisaoContexto ?? new stdClass(), JSON_UNESCAPED_UNICODE)) . '">'
        // MODO DE REVISÃO DE ETAPA (missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION):
        // bloco de contexto exibido quando a mudança de status para Orçamento/Aguardando
        // Peças exige decisão consciente. Nasce oculto; o módulo JS o preenche e exibe
        // ao detectar a transição (ou o servidor o reabre já preenchido após recusa).
        // Os campos viajam SEM `name`: o POST continua com um único vocabulário.
        . '<div class="hidden flex-col gap-2 rounded-lg border border-warning bg-surface-subtle p-3" data-os-revisao-bloco>'
            . '<p class="text-body-md font-semibold text-text" data-os-revisao-titulo>Revisão do compromisso prometido</p>'
            . '<dl class="grid gap-1 text-caption sm:grid-cols-2">'
                . '<div><dt class="text-muted">Status operacional anterior</dt>'
                . '<dd class="mt-0.5 font-medium text-text" data-os-revisao-status-anterior>—</dd></div>'
                . '<div><dt class="text-muted">Novo status operacional</dt>'
                . '<dd class="mt-0.5 font-medium text-text" data-os-revisao-status-novo>—</dd></div>'
                . '<div><dt class="text-muted">Data prometida vigente</dt>'
                . '<dd class="mt-0.5 font-medium text-text tabular-nums" data-os-revisao-promessa>—</dd></div>'
                . '<div><dt class="text-muted">Motivo sugerido para a revisão</dt>'
                . '<dd class="mt-0.5 text-text" data-os-revisao-motivo>—</dd></div>'
            . '</dl>'
            . '<p class="text-caption text-muted" data-os-revisao-situacao></p>'
            . '<p class="text-caption text-muted">Mudar de etapa não significa que a promessa anterior foi cumprida. '
            . 'Escolha uma decisão: mantenha a data vigente ou estabeleça uma nova data abaixo.</p>'
        . '</div>'
        . '<p class="text-caption text-muted">OS <strong class="tabular-nums">' . (int) $os->idOs
            . '</strong> · ' . e((string) ($os->nomeCliente ?? 'Cliente removido'))
            . '. A nova data só passa a valer depois de confirmada aqui. Cancelar mantém a promessa atual.</p>'
        . '<dl class="grid gap-2 rounded-lg border border-border bg-surface-subtle p-3 text-caption sm:grid-cols-2">'
            . '<div><dt class="text-muted">Promessa atual</dt>'
            . '<dd class="mt-0.5 font-medium text-text tabular-nums">' . e($prometidaBr) . '</dd></div>'
            . '<div><dt class="text-muted">Nova data proposta</dt>'
            // HOM-16-R1: depois de uma recusa o diálogo reabre para CORREÇÃO. Escolher
            // outra data precisa acontecer aqui dentro: fechar o diálogo é cancelar, e
            // cancelar devolve a data e limpa a trilha já digitada.
            . '<dd class="mt-0.5"><input type="date" class="w-full rounded-md border border-border bg-surface px-2 py-1.5 text-body-md tabular-nums text-text" data-os-negociacao-campo="novaData" aria-label="Nova data prometida">'
            . '<span class="mt-1 inline-block text-caption text-muted" data-os-negociacao-nova>—</span></dd></div>'
        . '</dl>'
        . '<div class="flex flex-col gap-3">'
            . '<label class="flex flex-col gap-1 text-caption text-muted">Tipo de alteração'
            . '<select class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text" data-os-negociacao-campo="tipo">'
            . '<option value="">Escolha o tipo</option>' . $optionsHtml($tipos)
            . '</select></label>'
            . '<p class="text-caption text-muted" data-os-negociacao-dica data-dicas="'
            . e(json_encode($dicas, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) . '"></p>'
            . '<label class="flex flex-col gap-1 text-caption text-muted">Motivo'
            . '<select class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text" data-os-negociacao-campo="motivo">'
            . '<option value="">Escolha o motivo</option>' . $optionsHtml($motivos, false)
            . '</select></label>'
            . '<label class="flex flex-col gap-1 text-caption text-muted">Descrição / justificativa (obrigatória)'
            . '<textarea rows="3" maxlength="2000" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"'
            . ' data-os-negociacao-campo="declaracao" placeholder="Por que a data mudou e o que de fato aconteceu com o cliente"></textarea></label>'
            . '<div class="grid gap-3 sm:grid-cols-2">'
                . '<label class="flex flex-col gap-1 text-caption text-muted">Canal de comunicação'
                . '<select class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text" data-os-negociacao-campo="canal">'
                . '<option value="">Escolha o canal</option>' . $optionsHtml($canais)
                . '</select></label>'
                . '<fieldset class="flex flex-col gap-1 text-caption text-muted"><legend class="mb-1">Situação real do contato com o cliente</legend>'
                . implode('', array_map(static fn (string $chave, string $rotulo): string =>
                    '<label class="flex items-start gap-2 text-body-md text-text">'
                    . '<input type="radio" value="' . e($chave) . '" class="mt-1 size-4 accent-primary" data-os-negociacao-campo="situacao">'
                    . '<span>' . e($rotulo) . '</span></label>', array_keys($situacoes), array_values($situacoes)))
                . '</fieldset>'
            . '</div>'
            // HOM-16-R1: a situação documenta o contato; ela NÃO é portão para salvar a
            // data. Só o ACORDO continua restrito a "cliente concordou" — é o que o
            // Radar lê, e é por isso que uma alteração unilateral nunca vira
            // renegociação bem-sucedida.
            . '<p class="text-caption text-warning-ink">A data operacional é salva em qualquer situação registrada acima. '
            . 'Somente "Cliente concordou" grava novo acordo com o cliente: as demais ficam no histórico como tentativa, '
            . 'pendência, recusa ou contato ainda não realizado, e continuam avaliadas pela promessa anterior.</p>'
            . '<p class="text-caption text-muted">O canal é obrigatório apenas quando houve comunicação. '
            . 'Em "Ainda não contatado" o campo fica livre: não se declara um fato que não existiu.</p>'
            . '<p class="text-caption text-danger-ink" data-os-negociacao-erro hidden role="alert"></p>'
        . '</div>'
        . '<div class="flex flex-wrap justify-end gap-2 border-t border-border pt-3">'
            . '<button type="button" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-caption font-medium text-text hover:bg-surface-subtle" data-os-negociacao-cancelar>'
            . 'Cancelar e manter a data atual</button>'
            // Decisão B da revisão de etapa: MANTER a data prometida vigente e permitir a
            // mudança operacional. Aparece apenas no modo de revisão; registra a revisão
            // no histórico sem criar renegociação, sem duplicar vaga e sem encerrar a
            // promessa. Não submete formulário nenhum antes do clique explícito.
            . '<button type="button" class="hidden inline-flex items-center gap-1.5 rounded-lg border border-border bg-surface px-3 py-2 text-caption font-semibold text-text hover:bg-surface-subtle" data-os-negociacao-manter>'
            . 'Manter a data prometida vigente</button>'
            . '<button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-caption font-semibold text-white disabled:opacity-50" data-os-negociacao-confirmar>'
            . 'Salvar com o histórico registrado</button>'
        . '</div>'
        . '</div>'
    ),
]) ?>
</div>
