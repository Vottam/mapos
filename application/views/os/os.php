<?php
/**
 * Listagem de ordens de serviço (#2842), no padrão das listagens da v5 (#2852,
 * ver views/clientes/clientes.php): filtros em GET, data-table que vira
 * cartões abaixo de 640px, empty-state para "nada cadastrado" e "nada
 * encontrado", paginação que mantém os filtros, "Nova OS" na topbar e exclusão
 * com um modal-confirm só, preenchido pelo gatilho da linha (data-valor-*).
 *
 * @var list<object>          $results
 * @var array<string, string> $filtros
 * @var int                   $total
 * @var bool                  $status_ocultos  Sem filtro, só os status marcados em Configurações aparecem
 * @var bool                  $controle_editos OS faturada/cancelada continua editável
 * @var array                 $paginacao
 * @var array{adicionar: bool, editar: bool, excluir: bool} $pode
 */
$temFiltro = $filtros !== [];
$osUrl = static fn (string $path): string => rtrim((string) (parse_url(site_url(), PHP_URL_PATH) ?: '/index.php'), '/') . '/' . ltrim($path, '/');

// Data abreviada somente para apresentação na listagem (DD/MM/AA), sem alterar o banco.
$dataAbreviada = static function (?string $data): string {
    $data = trim((string) $data);
    if ($data === '') {
        return '';
    }

    // osGarantiaPill() devolve DD/MM/AAAA; encurta sem reparsear a data.
    if (preg_match('#^\d{2}/\d{2}/\d{4}$#', $data)) {
        return substr($data, 0, 6) . substr($data, 8);
    }

    $formatada = dataBr($data);
    return $formatada !== '' ? substr($formatada, 0, 6) . substr($formatada, 8) : '';
};

// A regra de "promessa vencida" NÃO mora mais aqui. Ela estava implementada nesta
// view, comparando apenas a data prometida com a data de hoje, e por isso marcava
// como atrasada uma OS já encerrada — o defeito da OS 1296, que está `Sem Conserto`
// com o compromisso cumprido e registrado como "em_dia". A regra agora é canônica
// e vive em `osPromessaVencida()` (application/helpers/os_helper.php), delegada a
// `Os_encerramento_operacional::promessaVencida()`, que considera o estado terminal
// da OS e o encerramento do compromisso.

$hojeListagem = (string) (isset($hoje) && is_string($hoje) ? $hoje : '');

// Celula de equipamento com truncamento visual. O valor integral fica disponível
// no title (mouse) E no aria-label (teclado e leitor de tela): a truncagem nunca
// esconde informação essencial por trás de um mecanismo só de mouse.
$equipamentoCelula = static function (?string $valor): HtmlSeguro {
    $texto = $valor ?: '—';
    return new HtmlSeguro('<span class="os-col-equipamento" title="' . e($texto) . '" aria-label="' . e($texto) . '">' . e($texto) . '</span>');
};

$colunas = [
    ['id' => 'idOs', 'key' => 'idOs', 'label' => 'Nº', 'selector_label' => 'Nº', 'class' => 'os-col-id', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'always_visible' => true],
    // Coluna priorizada na distribuição horizontal. Quando o nome ainda assim for
    // truncado, o conteúdo integral permanece acessível por title E por aria-label,
    // sem depender exclusivamente do mouse.
    ['id' => 'cliente', 'label' => 'Cliente', 'selector_label' => 'Cliente', 'class' => 'os-col-cliente', 'default_visible' => true, 'render' => static function ($o) use ($osUrl) {
        if ($o->nomeCliente === null) {
            return 'Cliente removido';
        }
        // CUSTOMER_COLUMN (2026-12-27): exibição limitada a 40 caracteres visíveis
        // (com reticências); o nome integral fica no title/aria-label. A truncagem
        // é exclusivamente visual — busca, ordenação e relatórios seguem no nome
        // completo armazenado.
        $nomeIntegral = nomeClienteExibicao($o->nomeCliente);
        $nomeVisivel = osNomeClienteListagem($nomeIntegral, 40);

        return component('link', [
            'label' => $nomeVisivel,
            'href' => $osUrl('clientes/visualizar/' . $o->clientes_id),
            'class' => 'font-medium',
            'attrs' => ['title' => $nomeIntegral, 'aria-label' => 'Cliente ' . $nomeIntegral],
        ]);
    }],
    ['id' => 'tipo', 'label' => 'Tipo', 'selector_label' => 'Tipo', 'class' => 'os-col-tipo', 'default_visible' => true, 'render' => fn ($o) => $equipamentoCelula($o->equipamento_tipo)],
    ['id' => 'marca', 'label' => 'Marca', 'selector_label' => 'Marca', 'class' => 'os-col-marca', 'default_visible' => true, 'render' => fn ($o) => $equipamentoCelula($o->equipamento_marca)],
    ['id' => 'modelo', 'label' => 'Modelo', 'selector_label' => 'Modelo', 'class' => 'os-col-modelo', 'default_visible' => true, 'render' => fn ($o) => $equipamentoCelula($o->equipamento_modelo)],
    ['id' => 'responsavel', 'key' => 'responsavel', 'label' => 'Responsável', 'selector_label' => 'Responsável', 'class' => 'os-col-responsavel', 'nowrap' => true, 'default_visible' => false],
    ['id' => 'data_inicial', 'label' => 'Data Inicial', 'selector_label' => 'Data Inicial', 'class' => 'os-col-data-inicial', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'render' => fn ($o) => $dataAbreviada($o->dataInicial)],
    ['id' => 'data_prometida', 'label' => 'Data Prometida', 'selector_label' => 'Data Prometida', 'class' => 'os-col-data-prometida', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'render' => fn ($o) => osCelulaDataPrometida($o->compromisso_vigente ?? null, $o, osPromessaVencida($o->compromisso_vigente ?? null, $o, $hojeListagem ?? ''))],
    ['id' => 'vencimento_garantia', 'label' => 'Venc. Garantia', 'selector_label' => 'Venc. Garantia', 'class' => 'os-col-garantia', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'render' => static function ($o) use ($dataAbreviada) {
        if (($o->garantia_modelo ?? null) === 'por_item') {
            $pill = garantiaPillPorItem($o->dataEntrega ?? null, $o->vencimento_geral ?? null);
            $rotulo = (string) ($pill['label'] ?? 'Aguardando entrega');
            $attrs = ['title' => ($pill['title'] ?? '') !== '' ? $pill['title'] : $rotulo];
            if ($rotulo === 'Aguardando entrega') {
                return component('pill-status', [
                    'label' => 'Ag. Ent.',
                    'variant' => 'neutral',
                    'dot' => false,
                    'attrs' => $attrs,
                ]);
            }
            if ($rotulo === 'Zero registrado') {
                return component('pill-status', [
                    'label' => 'Zero reg.',
                    'variant' => 'neutral',
                    'dot' => false,
                    'attrs' => $attrs,
                ]);
            }
            return component('pill-status', [
                'label' => $dataAbreviada($rotulo),
                'variant' => $pill['variant'] ?? 'neutral',
                'dot' => false,
                'attrs' => $attrs,
            ]);
        }
        $pill = osGarantiaPill($o->dataFinal ?? null, $o->garantia ?? null, null, $o->status ?? null, $o->dataEntrega ?? null, $o->status_legado_original ?? null);
        $label = $pill['label'];
        if ($label === 'Sem garantia') {
            $pill['label'] = 'Sem gar.';
            $pill['attrs'] = ['title' => 'Sem garantia'];
        } else {
            $pill['label'] = $dataAbreviada($label);
            $pill['attrs'] = ['title' => $label];
        }
        return component('pill-status', $pill);
    }],
    ['id' => 'valor_total', 'label' => 'Valor Total', 'selector_label' => 'Valor Total', 'class' => 'os-col-financeiro os-col-valor-total', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'render' => fn ($o) => dinheiro((float) $o->total)],
    ['id' => 'desconto', 'label' => 'Desconto', 'selector_label' => 'Desconto', 'class' => 'os-col-financeiro os-col-desconto', 'align' => 'right', 'nowrap' => true, 'default_visible' => false, 'render' => fn ($o) => dinheiro((float) ($o->desconto ?? 0))],
    ['id' => 'valor_com_desconto', 'label' => 'Valor c/ Desconto', 'selector_label' => 'Valor c/ Desconto', 'class' => 'os-col-financeiro os-col-valor-com-desconto', 'align' => 'right', 'nowrap' => true, 'default_visible' => false, 'render' => fn ($o) => (float) ($o->valor_desconto ?? 0) > 0 ? dinheiro((float) $o->valor_desconto) : '—'],
    ['id' => 'vt_faturado', 'label' => 'V.T. Faturado', 'selector_label' => 'V.T. Faturado', 'class' => 'os-col-financeiro os-col-vt-faturado', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'render' => static function ($o) {
        if (! osEstaFaturada($o)) {
            return component('pill-status', ['label' => 'Sem faturamento', 'variant' => 'neutral', 'dot' => false, 'class' => 'os-financial-pill']);
        }
        return dinheiro((float) ($o->vtFaturado ?? ($o->valor_faturado_real ?? 0)));
    }],
    ['id' => 'valor_liquido', 'label' => 'Valor Líquido', 'selector_label' => 'Valor Líquido', 'class' => 'os-col-financeiro os-col-valor-liquido', 'align' => 'right', 'nowrap' => true, 'default_visible' => true, 'render' => static function ($o) {
        $valor = dinheiro((float) ($o->valorLiquido ?? 0));
        return component('pill-status', ['label' => $valor, 'variant' => osEstaFaturada($o) ? 'success' : 'neutral', 'dot' => false, 'class' => 'os-financial-pill']);
    }],
    ['id' => 'status', 'label' => 'Status', 'selector_label' => 'Status', 'class' => 'os-col-status', 'nowrap' => true, 'default_visible' => true, 'render' => fn ($o) => component('pill-status', osStatusListPill($o->status, (int) ($o->revisao_status_pendente ?? 0) === 1))],
    // UX-04: Nova coluna informativa ENTREGA, imediatamente após STATUS e antes de AÇÕES.
    ['id' => 'entrega', 'label' => 'Entrega', 'selector_label' => 'Entrega', 'class' => 'os-col-entrega', 'align' => 'center', 'nowrap' => true, 'default_visible' => true, 'render' => static function ($o) {
        $entrega = osSituacaoEntrega($o);
        if ($entrega['entregue'] && ! $entrega['legado_sem_data']) {
            $titulo = $entrega['tooltip'];
            return new HtmlSeguro(
                '<span class="os-entrega-indicador os-entrega-indicador--entregue" title="' . e($titulo) . '" aria-label="' . e($titulo) . '">'
                . icon('check', ['class' => 'size-4', 'label' => $titulo])
                . '</span>'
            );
        }
        if ($entrega['entregue'] && $entrega['legado_sem_data']) {
            $titulo = $entrega['tooltip'];
            return new HtmlSeguro(
                '<span class="os-entrega-indicador os-entrega-indicador--legado" title="' . e($titulo) . '" aria-label="' . e($titulo) . '">'
                . icon('check', ['class' => 'size-4', 'label' => $titulo])
                . '</span>'
            );
        }
        return new HtmlSeguro('<span class="os-entrega-indicador os-entrega-indicador--pendente" title="Não entregue" aria-label="Não entregue">—</span>');
    }],
    // UX-01: Coluna Ações simplificada — somente Visualizar (olho) e Editar (lápis).
    ['id' => 'acoes', 'label' => 'Ações', 'selector_label' => 'Ações', 'align' => 'right', 'nowrap' => true, 'class' => 'os-acoes-cell', 'default_visible' => true, 'always_visible' => true, 'render' => function ($o) use ($pode, $controle_editos, $osUrl) {
        $numero = 'OS ' . $o->idOs;
        $editavel = osEditavel($o, $pode['editar'], $controle_editos);
        $acoes = [
            component('button', ['label' => 'Ver ' . $numero, 'icon' => 'eye', 'icon_only' => true, 'variant' => 'ghost', 'size' => 'sm', 'href' => $osUrl('os/visualizar/' . $o->idOs)]),
        ];
        if ($editavel) {
            $acoes[] = component('button', ['label' => 'Editar ' . $numero, 'icon' => 'pencil', 'icon_only' => true, 'variant' => 'ghost', 'size' => 'sm', 'href' => $osUrl('os/editar/' . $o->idOs)]);
        }

        return $acoes;
    }],
];

$colunaIds = array_values(array_map(static fn (array $coluna): string => $coluna['id'], $colunas));
$colunasPadrao = array_values(array_map(static fn (array $coluna): string => $coluna['id'], array_filter($colunas, static fn (array $coluna): bool => ! empty($coluna['default_visible']))));

$vazio = $temFiltro
    ? component('empty-state', [
        'title' => 'Nenhuma OS encontrada',
        'message' => 'Nada corresponde aos filtros. Confira a busca ou limpe os filtros.',
        'icon' => 'search-x',
        'action' => component('button', ['label' => 'Limpar filtros', 'variant' => 'outline', 'href' => $osUrl('os')]),
        'class' => 'border-0',
    ])
    : component('empty-state', [
        'title' => $status_ocultos ? 'Nenhuma OS nos status exibidos' : 'Nenhuma OS cadastrada',
        'message' => $status_ocultos
            ? 'A listagem mostra só os status marcados em Configurações. Filtre por outro status para ver as demais.'
            : 'As ordens de serviço cadastradas aparecem aqui.',
        'icon' => 'file-text',
        'action' => $pode['adicionar'] ? component('button', ['label' => 'Cadastrar OS', 'icon' => 'plus', 'variant' => 'outline', 'href' => $osUrl('os/adicionar')]) : null,
        'class' => 'border-0',
    ]);

$resumo = ($total === 1 ? '1 ordem de serviço' : number_format($total, 0, ',', '.') . ' ordens de serviço')
    . ($temFiltro ? ($total === 1 ? ' encontrada' : ' encontradas') . ' com os filtros' : '')
    . ($status_ocultos ? ' nos status marcados em Configurações' : '');
?>
<div class="os-listagem flex flex-col gap-4 pt-2 pb-8" <?= js_module('os/colunas') ?> data-os-coluna-ids="<?= e(json_encode($colunaIds, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>" data-os-colunas-padrao="<?= e(json_encode($colunasPadrao, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>" data-os-colunas-novas="<?= e(json_encode(['entrega'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>" data-os-storage-key="mapos:v5:os:listagem:colunas:v2">
    <header class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="font-display text-heading-xl text-text">Ordens de serviço</h1>
            <p class="text-caption text-muted" aria-live="polite"><?= e($resumo) ?></p>
        </div>
        <?php $pendentesRevisao = (int) ($pendentes_revisao_status ?? 0); if ($pendentesRevisao > 0) { ?>
            <div class="flex items-center gap-2 rounded-lg border border-warning-ink/30 bg-warning-soft px-3 py-1.5 text-caption text-text" role="status">
                <span><?= $pendentesRevisao === 1 ? '1 OS legada aguarda revisão de status operacional' : e($pendentesRevisao . ' OS legadas aguardam revisão de status operacional') ?></span>
                <a href="<?= e($osUrl('os?revisao=pendente')) ?>" class="font-semibold underline">Revisar</a>
            </div>
        <?php } ?>
    </header>

    <form method="get" action="<?= e($osUrl('os')) ?>" role="search" aria-label="Filtrar ordens de serviço" class="os-filtros-form grid items-end gap-2.5 rounded-xl border border-border bg-surface p-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1.45fr)_minmax(8.5rem,1fr)_minmax(7rem,0.75fr)_minmax(8.5rem,0.9fr)_minmax(8.5rem,0.85fr)_minmax(8.5rem,0.85fr)_auto]">
        <?= component('input', [
            'name' => 'pesquisa',
            'label' => 'Buscar',
            'type' => 'search',
            'value' => $filtros['pesquisa'] ?? null,
            'placeholder' => 'Nº, cliente, documento ou equipamento',
            'attrs' => ['maxlength' => 100],
        ]) ?>
        <?= component('select', [
            'name' => 'status',
            'label' => 'Status',
            'placeholder' => 'Todos',
            'options' => ['andamento' => 'Em andamento (todos)', 'orcamento' => 'Orçamento', 'revisao' => 'Legados em revisão'] + osStatusOperacionaisOpcoes(),
            'selected' => $filtros['revisao'] ?? ($filtros['status'] ?? null),
        ]) ?>
        <?= component('select', [
            'name' => 'entrega',
            'label' => 'Entrega',
            'placeholder' => 'Todos',
            'options' => ['entregues' => 'Entregues', 'nao_entregues' => 'Não entregues'],
            'selected' => $filtros['entrega'] ?? null,
        ]) ?>
        <?= component('select', [
            'name' => 'faturamento',
            'label' => 'Faturamento',
            'placeholder' => 'Todos',
            'options' => ['faturados' => 'Faturados', 'sem_faturamento' => 'Sem faturamento'],
            'selected' => $filtros['faturamento'] ?? null,
        ]) ?>
        <?= component('input', [
            'name' => 'de',
            'label' => 'Entrada de',
            'type' => 'date',
            'value' => $filtros['de'] ?? null,
        ]) ?>
        <?= component('input', [
            'name' => 'ate',
            'label' => 'Entrada até',
            'type' => 'date',
            'value' => $filtros['ate'] ?? null,
        ]) ?>
        <div class="flex gap-2">
            <?= component('button', ['label' => 'Filtrar', 'icon' => 'search', 'variant' => 'outline', 'type' => 'submit']) ?>
            <?php if ($temFiltro) { ?>
                <?= component('button', ['label' => 'Limpar', 'icon' => 'x', 'variant' => 'ghost', 'href' => $osUrl('os')]) ?>
            <?php } ?>
        </div>
    </form>

    <div class="os-colunas-barra flex items-center justify-end gap-3">
        <p class="sr-only" data-os-colunas-status aria-live="polite"></p>
        <div class="os-colunas relative" data-os-colunas>
            <button type="button" class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-md border border-hairline-cool bg-transparent px-3 py-2 text-button-cap-light uppercase text-text hover:bg-surface-subtle focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-ring" data-os-colunas-toggle aria-expanded="false" aria-controls="os-colunas-painel">
                <?= icon('settings', ['class' => 'size-4']) ?>
                <span>Colunas</span>
                <?= icon('chevron-down', ['class' => 'size-4']) ?>
            </button>
            <div id="os-colunas-painel" class="os-colunas-painel absolute right-0 z-20 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-xl border border-border bg-surface p-4 text-left shadow-overlay" role="region" aria-label="Colunas visíveis" hidden>
                <fieldset class="flex flex-col gap-1">
                    <legend class="mb-2 text-sm font-semibold text-text">Colunas visíveis</legend>
                    <?php foreach ($colunas as $coluna) { ?>
                        <label class="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm text-text hover:bg-surface-subtle">
                            <input id="os-coluna-<?= e($coluna['id']) ?>" type="checkbox" data-os-coluna="<?= e($coluna['id']) ?>"<?= ! empty($coluna['default_visible']) ? ' checked' : '' ?><?= ! empty($coluna['always_visible']) ? ' disabled' : '' ?> class="size-4 accent-primary focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-ring">
                            <span><?= e($coluna['selector_label']) ?><?= ! empty($coluna['always_visible']) ? ' (fixa)' : '' ?></span>
                        </label>
                    <?php } ?>
                </fieldset>
                <div class="mt-3 flex items-center justify-between gap-2 border-t border-border pt-3">
                    <span class="text-caption text-muted">Nº e Ações ficam sempre disponíveis.</span>
                    <?= component('button', ['label' => 'Restaurar padrão', 'variant' => 'ghost', 'size' => 'sm', 'attrs' => ['type' => 'button', 'data-os-restaurar' => true]]) ?>
                </div>
            </div>
        </div>
    </div>

    <?= component('data-table', [
        'columns' => $colunas,
        'rows' => $results,
        'empty' => $vazio,
        'caption' => 'Ordens de serviço',
        'dense' => true,
        'class' => 'os-listagem-tabela',
    ]) ?>

    <?= component('pagination', $paginacao) ?>
</div>
