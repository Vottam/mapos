<?php
/**
 * Bloco de situação de entrega física da OS (independente do status operacional e do faturamento).
 *
 * @var object      $os
 * @var array       $entrega_situacao
 * @var array       $faturamento_situacao
 * @var object|null $ultima_entrega_registrada
 * @var list<object> $entrega_historico
 */
$entregaSituacao = $entrega_situacao ?? osSituacaoEntrega($os);
$faturamentoSituacao = $faturamento_situacao ?? osSituacaoFaturamento($os);
$ultimaEntrega = $ultima_entrega_registrada ?? null;
$historicoEntrega = $entrega_historico ?? [];
?>
<div class="grid gap-3 sm:grid-cols-2">
    <div class="rounded-lg border border-border-subtle bg-surface-subtle p-3">
        <p class="text-caption font-medium text-muted">Entrega física</p>
        <p class="mt-1 text-body-md font-semibold text-text">
            <?= e($entregaSituacao['entregue']
                ? ($entregaSituacao['legado_sem_data'] ? 'Entregue (registro legado sem data comprovada)' : 'Entregue em ' . $entregaSituacao['data_br'])
                : 'Não entregue') ?>
        </p>
        <?php if ($ultimaEntrega !== null && ! empty($ultimaEntrega->operador_nome)) { ?>
            <p class="mt-1 text-caption text-muted">Registrado por <?= e((string) $ultimaEntrega->operador_nome) ?><?= ! empty($ultimaEntrega->data_hora) ? ' em ' . e(date('d/m/Y \à\s H:i', strtotime((string) $ultimaEntrega->data_hora))) : '' ?>.</p>
        <?php } elseif ($entregaSituacao['legado_sem_data']) { ?>
            <p class="mt-1 text-caption text-muted">Data efetiva não registrada no histórico anterior.</p>
        <?php } ?>
    </div>
    <div class="rounded-lg border border-border-subtle bg-surface-subtle p-3">
        <p class="text-caption font-medium text-muted">Faturamento real</p>
        <p class="mt-1 text-body-md font-semibold text-text">
            <?= e($faturamentoSituacao['faturado']
                ? ($faturamentoSituacao['rotulo'] . ' · ' . dinheiro((float) $faturamentoSituacao['valor_faturado']))
                : 'Sem faturamento') ?>
        </p>
        <p class="mt-1 text-caption text-muted">Status operacional atual: <?= e((string) $os->status) ?> (independente).</p>
    </div>
</div>
<?php if ($historicoEntrega !== []) { ?>
    <div class="mt-3">
        <p class="text-caption font-medium text-muted">Registros de entrega</p>
        <ul class="mt-1 flex flex-col gap-1 text-caption text-text">
            <?php foreach ($historicoEntrega as $ev) { ?>
                <li>
                    <?php
                    $rotuloEvento = match ((string) ($ev->evento ?? 'entrega')) {
                        'correcao' => 'Data efetiva da entrega legada registrada',
                        'legado_reconciliado' => ! empty($ev->data_entrega)
                            ? 'Entrega histórica preservada'
                            : 'Indicação legada de entrega (sem data comprovada)',
                        default => 'Entrega física confirmada',
                    };
                    $quandoEv = ! empty($ev->data_hora) ? date('d/m/Y \à\s H:i', strtotime((string) $ev->data_hora)) : '';
                    $autorEv = ! empty($ev->operador_nome) ? (string) $ev->operador_nome : (! empty($ev->usuarios_id) ? 'Usuário #' . (int) $ev->usuarios_id : 'Sistema / migração');
                    ?>
                    <strong><?= e($rotuloEvento) ?></strong>
                    <?php if (! empty($ev->data_entrega) && ! str_starts_with((string) $ev->data_entrega, '0000-00-00')) { ?>
                        — data efetiva: <?= e(dataBr((string) $ev->data_entrega)) ?>
                    <?php } ?>
                    (<?= e($autorEv) ?><?= $quandoEv !== '' ? ' · ' . e($quandoEv) : '' ?>)
                    <?php if (! empty($ev->observacao)) { ?>
                        · <?= e((string) $ev->observacao) ?>
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>
    </div>
<?php } ?>
