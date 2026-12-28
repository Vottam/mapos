<?php
/**
 * HOM-21 / HOM-22 — diálogo único de consulta e atualização de uma negociação.
 *
 * A estrutura, os campos e as opções são os MESMOS do modal de renegociação aprovado
 * pelo proprietário (`negociacao-promessa.php`): o vocabulário vem de
 * `Os_compromisso_service::vocabularioNegociacao()` — nunca de uma segunda lista — e a
 * submissão reusa o caminho certificado de `tela.js` (`data-os-acao`), com CSRF,
 * validação nativa e troca de trechos sem recarregar a página.
 *
 * Dois modos sobre o mesmo registro:
 *  - consulta: apresenta o que foi salvo, integral. Ler não escreve nada — o endpoint
 *    de detalhes é GET e a abertura do diálogo não dispara nenhum POST;
 *  - atualização: formulário pré-preenchido com os dados PERSISTIDOS daquela
 *    negociação (identidade `compromisso_id`), para registrar confirmação tardia,
 *    recusa, nova tentativa, outro canal, complemento ou correção — sem exigir nova
 *    data e sem reservar vaga.
 *
 * A hidratação vem do JSON `dados-negociacoes-<os>` (`page_data`), montado pelo serviço
 * a partir de `os_compromissos` + `os_compromisso_historico`, e é escolhida pelo id do
 * botão clicado. Por isso o diálogo não abre vazio nem repete a negociação mais
 * recente em todos os registros.
 *
 * Nenhum controle fora do `<form>` tem `name`: um diálogo fechado não pode injetar
 * campos num salvamento ordinário da OS.
 *
 * @var object                         $os
 * @var array<int,array<string,mixed>> $negociacoes
 * @var array<string,array<string,string>> $opcoes
 */
if ($os === null || $negociacoes === []) {
    return;
}

$tipos = (array) ($opcoes['tipos'] ?? []);
$motivos = (array) ($opcoes['motivos'] ?? []);
$canais = (array) ($opcoes['canais'] ?? []);
$situacoes = (array) ($opcoes['situacoes'] ?? []);

$campo = 'rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text';
$rotulo = 'flex flex-col gap-1 text-caption text-muted';
$etapas = ['diagnostico' => 'Diagnóstico', 'orcamento' => 'Orçamento', 'conserto' => 'Conserto', 'entrega' => 'Entrega'];

/** `<option>` a partir de mapa chave => rótulo. */
$opcoesHtml = static function (array $mapa, bool $usarChave = true): string {
    $itens = '';
    foreach ($mapa as $chave => $rotuloItem) {
        $valor = $usarChave ? (string) $chave : (string) $rotuloItem;
        $itens .= '<option value="' . e($valor) . '">' . e((string) $rotuloItem) . '</option>';
    }

    return $itens;
};

// Os rótulos que o JavaScript usa ao preencher o diálogo vêm daqui, do mesmo
// vocabulário do servidor. Um mapa paralelo no JS seria a segunda lista proibida.
$mapas = [
    'situacoes' => $situacoes,
    'canais' => $canais,
    'tipos' => $tipos + [
        'tentativa_contato' => 'Tentativa de contato',
        'ocorrecao' => 'Ocorrência do atendimento',
        'correcao' => 'Correção administrativa do prazo',
    ],
    'etapas' => $etapas,
    'estados' => ['ativo' => 'Vigente', 'cumprido' => 'Cumprido', 'renegociado' => 'Renegociado', 'cancelado' => 'Cancelado'],
    'eventos' => [
        'confirmacao_cliente' => 'cliente confirmou',
        'recusa_cliente' => 'cliente recusou',
        'tentativa_contato' => 'nova tentativa de contato',
        'correcao_de_fato' => 'informação corrigida',
    ],
    'fonte' => [
        'registro' => 'dado registrado na época',
        'ausente' => 'não registrado na época',
    ],
];
?>
<div <?= js_module('os/negociacao-detalhes') ?>>
<?= component('modal', [
    'id' => 'os-negociacao-detalhes',
    'title' => 'Negociação da promessa',
    'size' => 'lg',
    'close_label' => 'Fechar sem gravar',
    'attrs' => [
        'data-os-negociacao-dialogo' => 'true',
        'data-os-id' => (int) $os->idOs,
        'data-mapas' => (string) json_encode($mapas, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT),
    ],
    'body' => new HtmlSeguro(
        '<div class="flex flex-col gap-4" data-os-negociacao-consulta'
        . ' data-atualizar-url="' . e(site_url('os/atualizarNegociacao')) . '">'
        . '<p class="text-caption text-muted" data-os-neg-aviso>'
        . 'Consultando a negociação salva. Fechar este diálogo não grava nada.</p>'
        . '<dl class="grid gap-2 rounded-lg border border-border bg-surface-subtle p-3 text-caption sm:grid-cols-2">'
            . '<div><dt class="text-muted">Negociação</dt><dd class="mt-0.5 font-medium text-text tabular-nums" data-os-neg-identidade>—</dd></div>'
            . '<div><dt class="text-muted">Registrada em</dt><dd class="mt-0.5 text-text tabular-nums" data-os-neg-quando>—</dd></div>'
            . '<div><dt class="text-muted">Responsável</dt><dd class="mt-0.5 text-text" data-os-neg-autor>—</dd></div>'
            . '<div><dt class="text-muted">Etapa</dt><dd class="mt-0.5 text-text" data-os-neg-etapa>—</dd></div>'
            . '<div><dt class="text-muted">Promessa anterior</dt><dd class="mt-0.5 font-medium text-text tabular-nums" data-os-neg-anterior>—</dd></div>'
            . '<div><dt class="text-muted">Nova data operacional</dt><dd class="mt-0.5 font-medium text-text tabular-nums" data-os-neg-promessa>—</dd></div>'
            . '<div><dt class="text-muted">Tipo de alteração</dt><dd class="mt-0.5 text-text" data-os-neg-tipo>—</dd></div>'
            . '<div><dt class="text-muted">Motivo informado</dt><dd class="mt-0.5 text-text" data-os-neg-motivo>—</dd></div>'
            . '<div><dt class="text-muted">Canal original</dt><dd class="mt-0.5 text-text" data-os-neg-canal-original>—</dd></div>'
            . '<div><dt class="text-muted">Canal atual</dt><dd class="mt-0.5 text-text" data-os-neg-canal>—</dd></div>'
            . '<div><dt class="text-muted">Situação comercial atual</dt><dd class="mt-0.5 text-text" data-os-neg-situacao>—</dd></div>'
            . '<div><dt class="text-muted">Situação registrada na época</dt><dd class="mt-0.5 text-text" data-os-neg-situacao-original>—</dd></div>'
            . '<div><dt class="text-muted">Acordo do cliente</dt><dd class="mt-0.5 text-text" data-os-neg-acordo>—</dd></div>'
            . '<div class="sm:col-span-2"><dt class="text-muted">Justificativa registrada</dt>'
            . '<dd class="mt-0.5 text-text whitespace-pre-line" data-os-neg-justificativa>—</dd></div>'
        . '</dl>'
        . '<div class="flex flex-col gap-1" data-os-neg-atualizacoes-bloco hidden>'
            . '<h4 class="text-caption font-medium text-text">Atualizações desta negociação</h4>'
            . '<ul class="flex flex-col gap-1 text-caption text-muted" data-os-neg-atualizacoes></ul>'
        . '</div>'
        . '<p class="text-caption text-warning-ink" data-os-neg-superada hidden></p>'
        . '<form method="post" action="' . e(site_url('os/atualizarNegociacao')) . '" novalidate'
        . ' class="flex flex-col gap-3 border-t border-border pt-3" data-os-acao="negociacao" data-os-limpar>'
            . '<input type="hidden" name="compromisso_id" value="">'
            . '<input type="hidden" name="os_id" value="' . (int) $os->idOs . '">'
            . '<h4 class="text-caption font-medium text-text">Atualizar esta negociação</h4>'
            . '<p class="text-caption text-muted">Registre a resposta do cliente ou corrija um dado. A data prometida,'
            . ' a etapa e a vaga desta negociação não são alteradas aqui; o registro original continua no histórico.</p>'
            . '<fieldset class="flex flex-col gap-1 text-caption text-muted"><legend class="mb-1">Situação atual do contato com o cliente</legend>'
            . implode('', array_map(static function (string $chave) use ($situacoes, $campo): string {
                return '<label class="flex items-start gap-2 text-body-md text-text"'
                    . ' for="neg-situacao-' . e($chave) . '">'
                    . '<input type="radio" name="situacao" id="neg-situacao-' . e($chave) . '" value="' . e($chave) . '"'
                    . ' class="mt-0.5 size-4 accent-primary">'
                    . '<span>' . e((string) $situacoes[$chave]) . '</span></label>';
            }, array_keys($situacoes)))
            . '</fieldset>'
            . '<div class="grid gap-3 sm:grid-cols-2">'
                . '<label class="' . $rotulo . '">Canal de comunicação'
                . '<select name="canal" id="neg-canal" class="' . $campo . '">'
                . '<option value="">Informe o canal</option>' . $opcoesHtml($canais)
                . '</select></label>'
                . '<label class="' . $rotulo . '">Motivo (obrigatório ao corrigir um dado)'
                . '<select name="motivo" id="neg-motivo" class="' . $campo . '">'
                . '<option value="">Escolha o motivo</option>' . $opcoesHtml($motivos, false)
                . '</select></label>'
            . '</div>'
            . '<label class="' . $rotulo . '">O que foi registrado agora (obrigatório)'
            . '<textarea name="declaracao" id="neg-declaracao" rows="3" maxlength="2000" class="' . $campo . '"'
            . ' placeholder="Ex.: cliente respondeu hoje à tarde confirmando o prazo de 30/12/2026"></textarea></label>'
            . '<label class="flex items-start gap-2 text-caption text-text" for="neg-corrigir">'
            . '<input type="checkbox" name="corrigir" id="neg-corrigir" value="1" class="mt-0.5 size-4 rounded border-border">'
            . '<span>Estou corrigindo uma informação registrada errada nesta negociação'
            . '<span class="mt-0.5 block text-caption text-muted">A correção entra como evento novo, com autor e hora reais. '
            . 'O valor original continua recuperável no histórico e a avaliação temporal do radar não é reescrita.</span></span></label>'
            . '<p class="text-caption text-danger-ink" data-os-neg-erro hidden role="alert"></p>'
            . '<div class="flex flex-wrap items-center justify-end gap-2">'
            . '<button type="button" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-caption font-medium text-text hover:bg-surface-subtle" data-modal-fechar>'
            . 'Fechar sem gravar</button>'
            . '<button type="submit" class="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-caption font-semibold text-white disabled:opacity-50" data-os-neg-enviar>'
            . 'Salvar atualização</button>'
            . '</div>'
        . '</form>'
        . '</div>'
    ),
]) ?>
</div>
