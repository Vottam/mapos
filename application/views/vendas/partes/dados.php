<?php
/**
 * Dados da venda — cartão reutilizado: na tela completa
 * (via load na view principal) e na resposta AJAX da entrega
 * (para atualizar junto com os trechos entrega/garantias).
 *
 * @var object $venda
 * @var array $pode flags de permissão do quadro (editar/faturar/ver_cliente etc.)
 * @var string|null $garantia_ate
 */
$campos = static fn (array $itens) => array_filter($itens, static fn ($valor) => $valor !== null && $valor !== '');

$dados = $campos([
    'Cliente' => $pode['ver_cliente']
        ? component('link', ['label' => $venda->nomeCliente, 'href' => site_url('clientes/visualizar/' . (int) $venda->clientes_id)])
        : $venda->nomeCliente,
    'Contato' => trim(implode(' · ', array_filter([$venda->celular, $venda->telefone]))),
    'E-mail' => $venda->email,
    'Vendedor' => $venda->nome,
    'Data da venda' => dataBr($venda->dataVenda),
    'Entrega' => strcasecmp(trim((string) ($venda->statusOperacionalEntrega ?? 'Pendente')), 'Entregue') === 0
        ? 'Entregue' . ($venda->dataEntrega ? ' em ' . dataBr($venda->dataEntrega) : '')
        : 'Pendente',
    'Garantia' => ($venda->garantia_modelo ?? null) === 'por_item'
        ? 'Por item'
        : ((int) $venda->garantia > 0 ? (int) $venda->garantia . ' dias' . ($garantia_ate ? ', até ' . dataBr($garantia_ate) : '') : null),
]);
?>
<section class="rounded-xl border border-border bg-surface p-4 sm:p-6" aria-labelledby="secao-dados">
    <h2 id="secao-dados" class="text-heading-sm text-text">Dados da venda</h2>
    <dl class="mt-3 flex flex-col gap-3">
        <?php foreach ($dados as $rotulo => $valor) { ?>
            <div>
                <dt class="text-caption text-muted"><?= e($rotulo) ?></dt>
                <dd class="text-body-md [overflow-wrap:anywhere] text-text"><?= componenteConteudo($valor) ?></dd>
            </div>
        <?php } ?>
    </dl>
</section>
