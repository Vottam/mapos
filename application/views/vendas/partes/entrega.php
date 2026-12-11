<?php
/**
 * Entrega da venda (independente do faturamento), conforme MAPOS_531.
 *
 * Apresenta o estado atual (Pendente / Entregue + data) e um resumo dos itens
 * com garantia. A confirmação em si fica no modal "Confirmar entrega"; esta
 * seção apenas mostra o resultado. O trecho é reaproveitado pelo Smart Save
 * (data-os-parte="entrega"), por isso o markup aqui é leve.
 *
 * @var object $venda
 */
$caixa = 'rounded-xl border border-border bg-surface p-4 sm:p-6';
$entregaConfirmada = strcasecmp(trim((string) ($venda->statusOperacionalEntrega ?? 'Pendente')), 'Entregue') === 0;
$dataEntrega = $venda->dataEntrega ?? null;
?>
<section class="<?= e($caixa) ?>" aria-labelledby="secao-entrega">
    <h2 id="secao-entrega" class="text-heading-sm text-text">Entrega</h2>
    <?php if ($entregaConfirmada) { ?>
        <p class="mt-1 text-caption text-muted">
            Entrega confirmada
            <?= $dataEntrega ? 'em ' . e(dataBr($dataEntrega)) : '' ?>.
            A garantia dos itens passou a contar a partir desta data.
        </p>
    <?php } else { ?>
        <p class="mt-1 text-caption text-muted">
            A entrega ainda não foi confirmada. A garantia dos itens começa a contar na data em que a entrega for confirmada — independentemente do faturamento.
        </p>
    <?php } ?>
</section>