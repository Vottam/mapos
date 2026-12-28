<?php
/**
 * Ficha do produto (#2841): dados, preços com o lucro e o estoque, com a
 * entrada de estoque no próprio cartão. "Editar produto" fica na topbar;
 * "Excluir" no cabeçalho, com modal-confirm.
 *
 * @var object              $produto
 * @var array<string, bool> $pode
 */
$id = (int) $produto->idProdutos;
$compra = (float) $produto->precoCompra;
$venda = (float) $produto->precoVenda;
// Markup sobre a compra e margem sobre a venda, como o cálculo do formulário.
$markup = $compra > 0 ? ($venda - $compra) / $compra * 100 : null;
$margem = $venda > 0 ? ($venda - $compra) / $venda * 100 : null;
$porcento = static fn (?float $valor) => $valor === null ? '—' : number_format($valor, 1, ',', '.') . '%';
$baixo = produtoEstoqueBaixo($produto);
$unidade = (string) $produto->unidade;

$movimento = array_filter([$produto->entrada ? 'Entrada' : null, $produto->saida ? 'Saída' : null]);
// HOM-17: a ficha legada nunca mostrou garantia, e o requisito manda restaurar os
// atributos que a visualização deveria ter. Os prazos vêm dos MESMOS helpers do
// formulário e da listagem (nunca de conta paralela): prazo comercial efetivo, se é
// personalizado ou herdado do padrão, e a garantia do fornecedor com o restante real.
// Base comercial e prazo EFETIVO são fatos diferentes quando o repasse do fornecedor
// está ativo: a base é o que o produto promete, a sugestão é o maior prazo oferecido a
// novas OS. Mostrar só um dos dois faria a ficha divergir do formulário.
$diasGarantia = garantiaBaseComercialDias($produto, 'produto');
$diasEfetivo = garantiaSugestaoCatalogoDias($produto, 'produto');
$personalizada = garantiaDiasCustomizado($produto);
$repasse = (int) ($produto->supplier_warranty_pass_through ?? 0) === 1;
$fornecedorDias = $produto->supplier_warranty_days !== null ? (int) $produto->supplier_warranty_days : null;
$fornecedorRestante = garantiaFornecedorRestanteDias($produto);
$fornecedorVencimento = garantiaFornecedorVencimento($produto);
$prazoComercial = $diasGarantia === null ? '' : (
    (int) $diasGarantia . ' ' . ((int) $diasGarantia === 1 ? 'dia' : 'dias')
    . ($personalizada ? ' (personalizado)' : ' (padrão global)')
);
$prazoFornecedor = '';
if ($fornecedorDias === null) {
    // Mesma palavra do formulário: "não informada" é o fato, não um prazo inventado.
    $prazoFornecedor = 'Não informada';
} else {
    $prazoFornecedor = $fornecedorDias . ' ' . ($fornecedorDias === 1 ? 'dia' : 'dias');
    if ($fornecedorRestante !== null) {
        if ($fornecedorRestante > 0) {
            $prazoFornecedor .= ' · ' . $fornecedorRestante . ' restantes';
            if ($fornecedorVencimento !== null) {
                $prazoFornecedor .= ' (vence em ' . date('d/m/Y', strtotime($fornecedorVencimento)) . ')';
            }
        } else {
            $prazoFornecedor .= ' · vencida';
        }
    }
}
$prazoEfetivo = '';
if ($diasEfetivo !== null && $diasGarantia !== null && (int) $diasEfetivo !== (int) $diasGarantia) {
    $prazoEfetivo = (int) $diasEfetivo . ' ' . ((int) $diasEfetivo === 1 ? 'dia' : 'dias') . ' (repasse ao cliente)';
}
$secoes = [
    'Produto' => array_filter([
        'Código' => (string) $id,
        'Descrição' => (string) $produto->descricao,
        'Código de barras' => (string) $produto->codDeBarra,
        'Unidade' => unidadesDeMedida()[$unidade] ?? $unidade,
        'Movimenta o estoque' => $movimento === [] ? 'Não' : implode(' e ', $movimento),
    ], static fn ($valor) => $valor !== ''),
    'Preços' => [
        'Compra' => dinheiro($compra),
        'Venda' => dinheiro($venda),
        'Markup' => $porcento($markup),
        'Margem' => $porcento($margem),
    ],
    'Garantia' => array_filter([
        'Prazo comercial' => $prazoComercial,
        'Efetivo em novas OS' => $prazoEfetivo,
        'Fornecedor' => $prazoFornecedor,
        'Repasse ao cliente' => $repasse ? 'Ativo' : 'Não',
    ], static fn ($valor) => $valor !== ''),
];
?>
<div class="flex flex-col gap-4 pt-2 pb-8">
    <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="font-display text-heading-xl [overflow-wrap:anywhere] text-text"><?= e($produto->descricao) ?></h1>
                <?php if ($baixo) { ?><?= component('pill-status', ['label' => 'Estoque baixo', 'variant' => 'warning']) ?><?php } ?>
            </div>
            <p class="text-caption [overflow-wrap:anywhere] text-muted"><?= e('Produto nº ' . $id . ($produto->codDeBarra ? ' · ' . $produto->codDeBarra : '')) ?></p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?= component('button', ['label' => 'Etiqueta 40x25', 'icon' => 'barcode', 'variant' => 'ghost', 'href' => site_url('produtos/imprimirEtiqueta/' . $id), 'attrs' => ['target' => '_blank', 'rel' => 'noopener']]) ?>
            <?php if ($pode['excluir']) { ?>
                <?= component('button', ['label' => 'Excluir', 'icon' => 'trash-2', 'variant' => 'ghost', 'class' => 'hover:text-danger-ink', 'attrs' => ['data-modal-abrir' => 'excluir-produto']]) ?>
            <?php } ?>
        </div>
    </header>

    <div class="grid gap-4 lg:grid-cols-3">
        <?php foreach ($secoes as $titulo => $itens) { ?>
            <section class="rounded-xl border border-border bg-surface p-4 sm:p-6" aria-label="<?= e($titulo) ?>">
                <h2 class="text-heading-sm text-text"><?= e($titulo) ?></h2>
                <dl class="mt-3 grid grid-cols-2 gap-3">
                    <?php foreach ($itens as $rotulo => $valor) { ?>
                        <div>
                            <dt class="text-caption text-muted"><?= e($rotulo) ?></dt>
                            <dd class="text-body-md tabular-nums [overflow-wrap:anywhere] text-text"><?= e($valor) ?></dd>
                        </div>
                    <?php } ?>
                </dl>
            </section>
        <?php } ?>

        <section class="rounded-xl border border-border bg-surface p-4 sm:p-6" aria-labelledby="titulo-estoque">
            <h2 id="titulo-estoque" class="text-heading-sm text-text">Estoque</h2>
            <dl class="mt-3 grid grid-cols-2 gap-3">
                <div>
                    <dt class="text-caption text-muted">Em estoque</dt>
                    <dd class="font-display text-heading-lg tabular-nums text-text"><?= e((int) $produto->estoque . ' ' . $unidade) ?></dd>
                </div>
                <div>
                    <dt class="text-caption text-muted">Mínimo</dt>
                    <dd class="text-body-md tabular-nums text-text"><?= e($produto->estoqueMinimo !== null && $produto->estoqueMinimo !== '' ? (int) $produto->estoqueMinimo . ' ' . $unidade : '—') ?></dd>
                </div>
            </dl>
            <?php if ($pode['editar']) { ?>
                <form method="post" action="<?= e(site_url('produtos/atualizar_estoque')) ?>" novalidate class="mt-4 grid grid-cols-[minmax(0,1fr)_auto] items-start gap-2 border-t border-border pt-4" <?= js_module('formulario/padrao') ?>>
                    <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
                    <input type="hidden" name="id" value="<?= e($id) ?>">
                    <?= component('input', [
                        'name' => 'quantidade',
                        'label' => 'Entrada de estoque',
                        'type' => 'number',
                        'required' => true,
                        'help' => 'Negativo para retirar.',
                        'attrs' => ['step' => 1, 'min' => -1000000, 'max' => 1000000, 'inputmode' => 'numeric', 'data-msg-vazio' => 'Informe a quantidade.'],
                    ]) ?>
                    <?= component('button', ['label' => 'Atualizar', 'icon' => 'package-plus', 'variant' => 'outline', 'type' => 'submit', 'class' => 'mt-7', 'attrs' => ['data-rotulo-carregando' => 'Salvando…']]) ?>
                </form>
            <?php } ?>
        </section>
    </div>
</div>

<?php if ($pode['excluir']) { ?>
    <form id="form-excluir-produto" method="post" action="<?= e(site_url('produtos/excluir')) ?>" hidden>
        <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
        <input type="hidden" name="id" value="<?= e($id) ?>">
    </form>
    <?= component('modal-confirm', [
        'id' => 'excluir-produto',
        'title' => 'Excluir produto?',
        'message' => [
            new HtmlSeguro('<strong class="font-semibold text-text">'),
            $produto->descricao,
            new HtmlSeguro('</strong>'),
            ' será removido do catálogo e também das ordens de serviço e das vendas em que foi usado. Essa ação não pode ser desfeita.',
        ],
        'confirm_label' => 'Excluir',
        'confirm_attrs' => ['form' => 'form-excluir-produto'],
    ]) ?>
<?php } ?>
