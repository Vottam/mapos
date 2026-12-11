<?php
/**
 * Controle de garantias por item da venda.
 *
 * Exibe cada produto com: nome, prazo concedido, data de entrega, vencimento,
 * vigência, dias restantes ou vencidos. Valores vêm de dados reais (snapshot
 * próprio de cada item ou sugestão do catálogo quando não há snapshot),
 * normalizados por garantiaItensNormalizados() (o mesmo motor V2 das OSs).
 *
 * @var object $venda
 * @var list<array> $itensGarantia saída de garantiaItensNormalizados()
 */
$caixa = 'rounded-xl border border-border bg-surface p-4 sm:p-6';
$entregaConfirmada = strcasecmp(trim((string) ($venda->statusOperacionalEntrega ?? 'Pendente')), 'Entregue') === 0;
$dataEntrega = $venda->dataEntrega !== null ? substr(trim((string) $venda->dataEntrega), 0, 10) : null;
$itens = $itensGarantia ?? $venda->itensGarantia ?? [];
?>
<section class="<?= e($caixa) ?>" aria-labelledby="secao-garantias">
    <h2 id="secao-garantias" class="text-heading-sm text-text">Controle de garantias</h2>

    <?php if ($entregaConfirmada && $dataEntrega) { ?>
        <p class="mt-1 text-caption text-muted">
            A entrega foi confirmada em <?= e(dataBr($dataEntrega)) ?> — os vencimentos abaixo partem desta data.
        </p>
    <?php } else { ?>
        <p class="mt-1 text-caption text-muted">
            A garantia começa após a entrega ser confirmada. Os prazos abaixo mostram o que será aplicado a cada item quando a entrega for registrada.
        </p>
    <?php } ?>

    <?php if (empty($itens)) { ?>
        <p class="mt-2 text-caption text-muted">Esta venda não tem itens com garantia calculada.</p>
    <?php } else { ?>
        <div class="overflow-x-auto mt-4 rounded-lg border border-border">
            <table class="min-w-full text-left text-body-sm">
                <thead class="bg-surface-alt">
                    <tr>
                        <th scope="col" class="border-b border-border p-3">Item</th>
                        <th scope="col" class="border-b border-border p-3 whitespace-nowrap">Garantia</th>
                        <th scope="col" class="border-b border-border p-3 whitespace-nowrap">Entrega</th>
                        <th scope="col" class="border-b border-border p-3 whitespace-nowrap">Vencimento</th>
                        <th scope="col" class="border-b border-border p-3 whitespace-nowrap">Situação</th>
                        <th scope="col" class="border-b border-border p-3 whitespace-nowrap">Restam / Vencidos</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($itens as $item) {
                        $prazoTexto = (string) ($item['prazo_texto'] ?? '—');
                        $vencTexto = (string) ($item['vencimento_br'] ?? '—');
                        $situacaoTexto = (string) ($item['situacao_texto'] ?? '—');
                        $situacao = (string) ($item['situacao'] ?? 'nao_informado');
                        $diasRestantes = $item['dias_restantes'] ?? null;
                        $diasVencidos = $item['dias_vencidos'] ?? null;

                        $entregaTexto = $entregaConfirmada && $dataEntrega ? dataBr($dataEntrega) : '—';

                        if ($situacao === 'vigente' || $situacao === 'vence_hoje') {
                            $restoTexto = $diasRestantes !== null ? $diasRestantes . ' ' . ($diasRestantes === 1 ? 'dia restante' : 'dias restantes') : ($situacao === 'vence_hoje' ? 'Vence hoje' : '—');
                            $variant = $situacao === 'vence_hoje' ? 'warning' : 'success';
                        } elseif ($situacao === 'vencido') {
                            $restoTexto = $diasVencidos !== null ? 'Vencida há ' . $diasVencidos . ' ' . ($diasVencidos === 1 ? 'dia' : 'dias') : '—';
                            $variant = 'danger';
                        } elseif ($situacao === 'zero_registrado') {
                            $restoTexto = '0 dias';
                            $variant = 'neutral';
                        } else {
                            $restoTexto = '—';
                            $variant = 'neutral';
                        }
                        ?>
                        <tr>
                            <td class="border-b border-border p-3"><?= e($item['nome']) ?></td>
                            <td class="border-b border-border p-3"><?= e($prazoTexto) ?></td>
                            <td class="border-b border-border p-3"><?= e($entregaTexto) ?></td>
                            <td class="border-b border-border p-3"><?= e($vencTexto) ?></td>
                            <td class="border-b border-border p-3">
                                <?= component('pill-status', ['label' => $situacaoTexto, 'variant' => $variant, 'dot' => false]) ?>
                            </td>
                            <td class="border-b border-border p-3"><?= e($restoTexto) ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>
</section>