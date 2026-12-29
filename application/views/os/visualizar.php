<?php
/**
 * Tela da OS (#2842), migrada para os componentes da v5.
 *
 * - Cabeçalho com o número, o status (pill-status) e o cliente. "Editar OS"
 *   é a ação principal, na topbar; faturar, impressões, termo de garantia,
 *   WhatsApp, e-mail, cobrança e excluir são secundárias.
 * - Abas por link (?aba=): resumo, produtos, serviços, anexos, anotações e
 *   histórico. Os trechos que mudam ficam em [data-os-parte] e vêm de
 *   views/os/partes/, que os endpoints renderizam de novo.
 * - O módulo os/tela envia os formulários [data-os-acao] sem recarregar a
 *   página (lib/http.js) e troca os trechos devolvidos pelo servidor.
 *
 * @var object      $os
 * @var string      $aba
 * @var array       $totais
 * @var array<string, bool> $pode
 * @var object|null $cobranca
 * @var array|null  $whatsapp
 * @var string|null $garantia_ate
 * @var bool        $controle_estoque
 * @var array<string, string> $gateways
 * @var object|null  $equipamento
 * @var string|null  $promessa_exibicao_rotulo rótulo canônico calculado por dadosDaTela()
 * @var list<object> $equipamentosDaOs
 */
$idOs = (int) $os->idOs;
$equipamentosDaOs = $equipamentosDaOs ?? [];
$equipamento = $equipamento ?? null;
$faturamentoSituacao = $faturamento_situacao ?? osSituacaoFaturamento($os);
$entregaSituacao = $entrega_situacao ?? osSituacaoEntrega($os);
$revisaoStatus = $revisao_status ?? ['pendente' => false, 'motivo' => '', 'status_legado_original' => '', 'revisao_faturamento_pendente' => false];
$fechada = ! empty($faturamentoSituacao['faturado']) || $os->status === 'Cancelado';
$caixa = 'rounded-xl border border-border bg-surface p-4 sm:p-6';
$campos = static fn (array $itens) => array_filter($itens, static fn ($valor) => $valor !== null && $valor !== '');
$pathUrl = static fn (string $url): string => (string) (parse_url($url, PHP_URL_PATH) ?: $url);
$equipamentosComSerial = array_values(array_filter(
    $equipamentosDaOs,
    static fn ($item): bool => trim((string) ($item->num_serie ?? '')) !== ''
));

$dados = $campos([
    'Cliente' => $pode['ver_cliente']
        ? component('link', ['label' => $os->nomeCliente, 'href' => site_url('clientes/visualizar/' . (int) $os->clientes_id)])
        : $os->nomeCliente,
    'Contato' => trim(implode(' · ', array_filter([$os->celular_cliente, $os->telefone_cliente]))),
    'Técnico responsável' => $os->nome,
    'Entrada' => dataBr($os->dataInicial),
    // §7/§8: a visualização mostra a PROMESSA CANÔNICA, não a coluna legada — a mesma
    // precedência da listagem e do formulário (vigente; em OS encerrada, a última
    // promessa histórica). Antes esta linha trazia outro nome para a mesma data, e a
    // mesma data aparecia com rótulos diferentes conforme a tela — a duplicidade verbal
    // que a missão eliminou. `promessa_exibicao_rotulo` vem de dadosDaTela(), já
    // calculado uma única vez pelo controller. (Não escrever o rótulo antigo aqui: o
    // contrato de superfície varre o texto da fonte, inclusive comentários.)
    'Data prometida' => $promessa_exibicao_rotulo ?? osRotuloPromessa(null, $os),
    'Garantia' => ($os->garantia_modelo ?? null) === 'por_item'
        ? 'Por item'
        : ((int) $os->garantia > 0 ? (int) $os->garantia . ' dias' . ($garantia_ate ? ', até ' . dataBr($garantia_ate) : '') : null),
    'Termo de garantia' => ($os->garantia_modelo ?? null) === 'por_item' ? null : ($os->refGarantia ?? null),
]);

$texto = static fn ($valor) => trim(strip_tags((string) $valor)) !== '' ? osTextoExibicao($valor) : null;
$equipamentoResumo = $equipamento === null ? null : trim(implode(' · ', array_filter([
    $equipamento->equipamento,
    $equipamento->marca_nome ?? null,
    $equipamento->modelo ?? null,
    $equipamento->num_serie ?? null,
])));
$textos = [
    'Descrição do produto ou serviço' => $texto($os->descricaoProduto),
    'Defeito' => $texto($os->defeito),
    'Observações' => $texto($os->observacoes),
    'Laudo técnico' => $texto($os->laudoTecnico),
];

?>
<div class="flex flex-col gap-4 pt-2 pb-8" <?= js_module('os/tela') ?> data-os-aba="<?= e($aba) ?>" data-os-garantia-root data-os-id="<?= $idOs ?>">
    <div <?= js_module('os/garantias-pendentes') ?> hidden></div>
    <header class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="font-display text-heading-xl text-text"><?= e('OS #' . $idOs) ?></h1>
                <?= component('pill-status', osStatusPill($os->status, ! empty($revisaoStatus['pendente']))) ?>
                <?= component('pill-status', [
                    'label' => $faturamentoSituacao['faturado']
                        ? ($faturamentoSituacao['rotulo'] . ' · ' . dinheiro((float) $faturamentoSituacao['valor_faturado']))
                        : 'Sem faturamento',
                    'variant' => $faturamentoSituacao['faturado'] ? 'roxo' : 'neutral',
                    'dot' => false,
                    'attrs' => ['title' => 'Situação financeira real (independente do status operacional)'],
                ]) ?>
                <?= component('pill-status', [
                    'label' => $entregaSituacao['entregue']
                        ? ($entregaSituacao['legado_sem_data'] ? 'Entregue (legado s/ data)' : 'Entregue em ' . $entregaSituacao['data_br'])
                        : 'Não entregue',
                    'variant' => $entregaSituacao['entregue'] ? ($entregaSituacao['legado_sem_data'] ? 'info' : 'success') : 'neutral',
                    'dot' => false,
                    'attrs' => ['title' => $entregaSituacao['tooltip']],
                ]) ?>
            </div>
            <p class="text-caption [overflow-wrap:anywhere] text-muted"><?= e($os->nomeCliente . ' · Técnico: ' . $os->nome) ?></p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?php if (($os->garantia_modelo ?? null) === 'por_item' && ($pode['garantia_item'] ?? false)) { ?>
                <div class="flex items-center gap-2">
                    <?= component('button', ['label' => 'Salvar alterações', 'icon' => 'save', 'variant' => 'outline', 'size' => 'sm', 'attrs' => ['type' => 'button', 'data-os-garantia-save-all' => '1', 'title' => 'Salva apenas os prazos de garantia alterados nesta tela.']]) ?>
                    <span class="text-caption text-muted" data-os-garantia-status role="status" aria-live="polite">Salvo</span>
                </div>
            <?php } ?>
            <?php if ($pode['faturar']) { ?>
                <?= component('button', ['label' => 'Faturar', 'icon' => 'circle-dollar-sign', 'variant' => 'outline', 'attrs' => ['data-modal-abrir' => 'faturar-os']]) ?>
            <?php } ?>
            <?php if (! empty($pode['entregar'])) { ?>
                <?= component('button', ['label' => 'Entregar', 'icon' => 'circle-check', 'variant' => 'outline', 'attrs' => ['data-modal-abrir' => 'entregar-os']]) ?>
            <?php } elseif (! empty($pode['corrigir_entrega'])) { ?>
                <?= component('button', ['label' => 'Entregue (legado s/ data)', 'icon' => 'circle-check', 'variant' => 'outline', 'attrs' => ['data-modal-abrir' => 'corrigir-entrega-legada']]) ?>
            <?php } elseif ($entregaSituacao['entregue']) { ?>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-success-soft px-3 py-1.5 text-caption font-semibold text-success-ink" data-os-entregue-indicador="1">
                    <?= icon('check', ['class' => 'size-4', 'label' => 'Entregue']) ?>
                    <?= e('Entregue em ' . $entregaSituacao['data_br']) ?>
                </span>
            <?php } ?>
            <?= component('button', ['label' => 'Imprimir', 'icon' => 'printer', 'variant' => 'ghost', 'href' => site_url('os/imprimir/' . $idOs), 'attrs' => ['target' => '_blank', 'rel' => 'noopener']]) ?>
            <?= component('button', ['label' => 'Etiqueta 40x25', 'icon' => 'barcode', 'variant' => 'ghost', 'href' => site_url('os/imprimirEtiqueta/' . $idOs), 'attrs' => ['target' => '_blank', 'rel' => 'noopener']]) ?>
            <?php foreach ($equipamentosComSerial as $equipamentoSerial) { ?>
                <?php $idEquipamentoSerial = (int) $equipamentoSerial->idEquipamentos; ?>
                <?= component('button', [
                    'label' => count($equipamentosComSerial) > 1 ? 'Etiqueta serial #' . $idEquipamentoSerial : 'Etiqueta do serial',
                    'icon' => 'qr-code',
                    'variant' => 'ghost',
                    'href' => $pathUrl(site_url('os/imprimirEtiquetaSerial/' . $idOs)) . '?equipamento=' . $idEquipamentoSerial,
                    'attrs' => ['target' => '_blank', 'rel' => 'noopener'],
                ]) ?>
            <?php } ?>
            <?= component('button', ['label' => 'Cupom 80mm', 'icon' => 'receipt', 'variant' => 'ghost', 'href' => site_url('os/imprimirTermica/' . $idOs), 'attrs' => ['target' => '_blank', 'rel' => 'noopener']]) ?>
            <?php if ($os->garantias_id) { ?>
                <?= component('button', ['label' => 'Termo de garantia', 'icon' => 'file-text', 'variant' => 'ghost', 'href' => site_url('garantias/imprimirGarantiaOs/' . $idOs), 'attrs' => ['target' => '_blank', 'rel' => 'noopener']]) ?>
            <?php } ?>
            <?php if ($whatsapp !== null) { ?>
                <?= component('button', [
                    'label' => 'WhatsApp',
                    'icon' => 'message-circle',
                    'variant' => 'ghost',
                    'href' => 'https://wa.me/' . $whatsapp['telefone'] . '?text=' . rawurlencode($whatsapp['texto']),
                    'attrs' => ['target' => '_blank', 'rel' => 'noopener'],
                ]) ?>
            <?php } ?>
            <form method="post" action="<?= e(site_url('os/enviar_email/' . $idOs)) ?>" class="inline">
                <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
                <input type="hidden" name="email_manual_nonce" value="<?= e((string) ($email_manual_nonce ?? '')) ?>">
                <?= component('button', ['label' => 'E-mail', 'icon' => 'mail', 'variant' => 'ghost', 'type' => 'submit']) ?>
            </form>
            <?php if ($pode['cobrar'] && $gateways !== []) { ?>
                <?= component('button', ['label' => 'Gerar cobrança', 'icon' => 'banknote', 'variant' => 'ghost', 'attrs' => ['data-modal-abrir' => 'gerar-cobranca']]) ?>
            <?php } elseif ($cobranca !== null && $pode['ver_cobranca']) { ?>
                <?= component('button', ['label' => 'Ver cobrança', 'icon' => 'banknote', 'variant' => 'ghost', 'href' => site_url('cobrancas/visualizar/' . (int) $cobranca->idCobranca)]) ?>
            <?php } ?>
            <?php if ($pode['excluir']) { ?>
                <?= component('button', ['label' => 'Excluir', 'icon' => 'trash-2', 'variant' => 'ghost', 'class' => 'hover:text-danger-ink', 'attrs' => ['data-modal-abrir' => 'excluir-os']]) ?>
            <?php } ?>
        </div>
    </header>
    <?php if (! empty($revisaoStatus['pendente'])) { ?>
        <div class="rounded-xl border border-warning-ink/30 bg-warning-soft p-4 text-body-md text-text">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-semibold">Revisão de status operacional necessária</p>
                    <p class="mt-1 text-caption text-muted">
                        Status legado original preservado: <strong><?= e($revisaoStatus['status_legado_original'] ?: $os->status) ?></strong> sem histórico conclusivo.
                        <?= ! empty($revisaoStatus['revisao_faturamento_pendente']) ? ' Identificada ausência de faturamento real associado ao registro legado (nenhum lançamento foi fabricado).' : '' ?>
                        Faturamento e entrega física permanecem preservados.
                    </p>
                </div>
                <?php if (! empty($pode['editar'])) { ?>
                    <div class="shrink-0">
                        <?= component('button', ['label' => 'Regularizar status operacional', 'icon' => 'pencil', 'variant' => 'primary', 'size' => 'sm', 'href' => site_url('os/editar/' . $idOs)]) ?>
                    </div>
                <?php } ?>
            </div>
        </div>
    <?php } elseif (! empty($revisaoStatus['revisao_faturamento_pendente'])) { ?>
        <?= component('alert', [
            'variant' => 'warning',
            'message' => 'Inconsistência legada de faturamento identificada: não há lançamento financeiro real registrado para esta OS. Nenhum lançamento foi fabricado.',
        ]) ?>
    <?php } ?>

    <?php if ($fechada && ! $pode['editar']) { ?>
        <?= component('alert', ['variant' => 'info', 'message' => 'Esta OS está ' . ($os->status === 'Cancelado' ? 'cancelada' : 'faturada') . ': produtos, serviços, anexos, anotações e desconto não podem mais ser alterados.']) ?>
    <?php } ?>

    <div data-os-parte="abas"><?php $this->load->view('os/partes/abas'); ?></div>

    <?php if ($aba === 'resumo') { ?>
        <div data-os-parte="totais"><?php $this->load->view('os/partes/totais'); ?></div>

        <?php
        $itensGarantiaNormalizados = isset($itensGarantia) && is_array($itensGarantia)
            ? garantiaItensNormalizados($itensGarantia, $os->dataEntrega ?? null)
            : [];
        if (($os->garantia_modelo ?? null) === 'por_item' && $itensGarantiaNormalizados !== []) {
        ?>
        <section class="<?= e($caixa) ?>" aria-labelledby="secao-controle-garantias">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="secao-controle-garantias" class="text-heading-sm text-text">Controle de garantias</h2>
                <?php if (($os->dataEntrega ?? null) !== null) { ?>
                    <span class="text-caption text-muted">Contagem a partir da data efetiva de entrega <?= e(dataBr($os->dataEntrega)) ?>.</span>
                <?php } else { ?>
                    <span class="text-caption text-muted">Aguardando a data efetiva de entrega para iniciar a contagem.</span>
                <?php } ?>
            </div>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full min-w-[42rem] text-left text-caption">
                    <thead>
                        <tr class="border-b border-border-subtle text-muted">
                            <th class="py-1 pr-3 font-medium">Item</th>
                            <th class="py-1 pr-3 font-medium">Tipo</th>
                            <th class="py-1 pr-3 font-medium">Prazo</th>
                            <th class="py-1 pr-3 font-medium">Vencimento</th>
                            <th class="py-1 pr-3 font-medium">Situação</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($itensGarantiaNormalizados as $linhaGarantia) { ?>
                            <tr class="border-b border-border-subtle last:border-b-0">
                                <td class="py-2 pr-3 align-top text-text"><?= e($linhaGarantia['nome']) ?></td>
                                <td class="py-2 pr-3 align-top text-text"><?= e($linhaGarantia['tipo']) ?></td>
                                <td class="py-2 pr-3 align-top text-text"><?= e($linhaGarantia['prazo_texto']) ?></td>
                                <td class="py-2 pr-3 align-top text-text"><?= e($linhaGarantia['vencimento_br'] ?? '—') ?></td>
                                <td class="py-2 pr-3 align-top"><?= component('pill-status', ['label' => $linhaGarantia['situacao_texto'], 'variant' => $linhaGarantia['variant'], 'dot' => false, 'attrs' => ['title' => $linhaGarantia['situacao_texto']]]) ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-caption text-muted">Prazos por item; o vencimento geral é a maior data de vencimento entre os itens com prazo positivo.</p>
        </section>
        <?php } ?>

        <section class="<?= e($caixa) ?>" aria-labelledby="secao-entrega-faturamento">
            <h2 id="secao-entrega-faturamento" class="text-heading-sm text-text">Entrega física e faturamento</h2>
            <div class="mt-3" data-os-parte="entrega"><?php $this->load->view('os/partes/entrega'); ?></div>
        </section>

        <div class="grid gap-4 lg:grid-cols-3">
            <section class="<?= e($caixa) ?>" aria-labelledby="secao-dados">
                <h2 id="secao-dados" class="text-heading-sm text-text">Dados da OS</h2>
                <dl class="mt-3 flex flex-col gap-3">
                    <?php foreach ($dados as $rotulo => $valor) { ?>
                        <div>
                            <dt class="text-caption text-muted"><?= e($rotulo) ?></dt>
                            <dd class="text-body-md [overflow-wrap:anywhere] text-text"><?= componenteConteudo($valor) ?></dd>
                        </div>
                    <?php } ?>
                </dl>
            </section>
            <section class="<?= e($caixa) ?> lg:col-span-2" aria-labelledby="secao-equipamento">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="secao-equipamento" class="text-heading-sm text-text">Equipamento e serviço</h2>
                    <?php if ($pode['editar']) { ?>
                        <?= component('button', ['label' => 'Editar', 'icon' => 'pencil', 'variant' => 'outline', 'href' => site_url('os/editar/' . $idOs)]) ?>
                    <?php } ?>
                </div>
                <dl class="mt-3 grid gap-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-caption text-muted">Cadastro vinculado</dt>
                        <dd class="text-body-md [overflow-wrap:anywhere] <?= $equipamentoResumo === null ? 'text-muted' : 'text-text' ?>">
                            <?php if ($equipamentoResumo === null) { ?>
                                Não informado
                            <?php } else { ?>
                                <?= component('link', ['label' => $equipamentoResumo, 'href' => site_url('equipamentos/visualizar/' . (int) $equipamento->idEquipamentos)]) ?>
                            <?php } ?>
                        </dd>
                    </div>
                    <?php foreach ($textos as $rotulo => $valor) { ?>
                        <div>
                            <dt class="text-caption text-muted"><?= e($rotulo) ?></dt>
                            <dd class="text-body-md [overflow-wrap:anywhere] <?= $valor === null ? 'text-muted' : 'text-text' ?>"><?= $valor === null ? 'Não informado' : componenteConteudo($valor) ?></dd>
                        </div>
                    <?php } ?>
                </dl>
            </section>
        </div>

        <div data-os-parte="desconto"><?php $this->load->view('os/partes/desconto'); ?></div>
        <div data-os-parte="pix"><?php $this->load->view('os/partes/pix'); ?></div>
    <?php } elseif ($aba === 'produtos' || $aba === 'servicos') { ?>
        <?php $produto = $aba === 'produtos'; ?>
        <?php if ($pode['editar']) { ?>
            <section class="<?= e($caixa) ?>" aria-labelledby="secao-adicionar-item">
                <h2 id="secao-adicionar-item" class="text-heading-sm text-text"><?= e($produto ? 'Adicionar produto' : 'Adicionar serviço') ?></h2>
                <form method="post" action="<?= e(site_url($produto ? 'os/adicionarProduto' : 'os/adicionarServico')) ?>" novalidate
                      class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_7rem_9rem_auto] lg:items-start"
                      data-os-acao="<?= e($produto ? 'produto' : 'servico') ?>" data-os-limpar>
                    <input type="hidden" name="<?= e($produto ? 'idOsProduto' : 'idOsServico') ?>" value="<?= e($idOs) ?>">
                    <div class="relative sm:col-span-2 lg:col-span-1"<?= componenteAtributos([
                        'data-autocomplete' => site_url($produto ? 'os/autoCompleteProduto' : 'os/autoCompleteServico'),
                        'data-autocomplete-alvo' => 'item-id',
                        'data-os-preco' => 'item-preco',
                        'data-os-estoque' => $produto && $controle_estoque ? 'item-estoque' : null,
                    ]) ?>>
                        <?= component('input', [
                            'name' => $produto ? 'produto' : 'servico',
                            'id' => 'item-nome',
                            'label' => $produto ? 'Produto' : 'Serviço',
                            'required' => true,
                            'autocomplete' => 'off',
                            'placeholder' => $produto ? 'Descrição ou código de barras' : 'Nome do serviço',
                            'help' => $produto && $controle_estoque ? 'O produto sai do estoque ao ser adicionado.' : null,
                            'attrs' => [
                                'data-msg-vazio' => $produto ? 'Escolha o produto.' : 'Escolha o serviço.',
                                'data-msg-invalido' => $produto ? 'Escolha um produto da lista.' : 'Escolha um serviço da lista.',
                            ],
                        ]) ?>
                        <input type="hidden" id="item-id" name="<?= e($produto ? 'idProduto' : 'idServico') ?>" value="">
                        <p id="item-estoque" class="mt-1 text-caption text-muted" aria-live="polite"></p>
                    </div>
                    <?= component('input', [
                        'name' => 'quantidade',
                        'id' => 'item-quantidade',
                        'label' => 'Quantidade',
                        'type' => 'number',
                        'value' => '1',
                        'required' => true,
                        'attrs' => array_filter([
                            'min' => $produto ? '1' : '0.01',
                            'step' => $produto ? '1' : '0.01',
                            'inputmode' => $produto ? 'numeric' : 'decimal',
                            'data-msg-vazio' => 'Informe a quantidade.',
                            'data-msg-invalido' => $produto ? 'Informe um número inteiro maior que zero.' : 'Informe uma quantidade maior que zero.',
                        ]),
                    ]) ?>
                    <?= component('input', [
                        'name' => 'preco',
                        'id' => 'item-preco',
                        'label' => 'Preço (R$)',
                        'required' => true,
                        'placeholder' => '0,00',
                        'help' => 'Sugerido pelo cadastro; pode ser alterado.',
                        'attrs' => [
                            'inputmode' => 'numeric',
                            'data-mascara' => 'dinheiro',
                            'data-msg-vazio' => 'Informe o preço.',
                        ],
                    ]) ?>
                    <div class="lg:pt-7">
                        <?= component('button', ['label' => 'Adicionar', 'icon' => 'plus', 'variant' => 'outline', 'type' => 'submit', 'attrs' => ['data-rotulo-carregando' => 'Adicionando…']]) ?>
                    </div>
                </form>
            </section>
        <?php } ?>
        <div data-os-parte="<?= e($aba) ?>"><?php $this->load->view('os/partes/' . $aba); ?></div>
    <?php } elseif ($aba === 'anexos') { ?>
        <?php if ($pode['editar']) { ?>
            <section class="<?= e($caixa) ?>" aria-labelledby="secao-anexar">
                <h2 id="secao-anexar" class="text-heading-sm text-text">Anexar arquivos</h2>
                <form method="post" action="<?= e(site_url('os/anexar')) ?>" enctype="multipart/form-data" novalidate
                      class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-start" data-os-acao="anexo" data-os-limpar>
                    <input type="hidden" name="idOs" value="<?= e($idOs) ?>">
                    <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                        <label for="anexo-arquivos" class="text-label-md text-text">Arquivos <span class="text-danger-ink" aria-hidden="true">*</span></label>
                        <input type="file" id="anexo-arquivos" name="userfile[]" multiple required
                               accept=".jpg,.jpeg,.png,.gif,.pdf,.cdr,.docx,.txt"
                               aria-describedby="anexo-arquivos-ajuda"
                               data-msg-vazio="Escolha ao menos um arquivo."
                               class="block w-full rounded-sm border border-input bg-field px-3 py-2 text-body-md text-text file:mr-3 file:rounded-sm file:border-0 file:bg-surface-subtle file:px-3 file:py-1 file:text-label-md file:text-text focus:outline-3 focus:outline-offset-0 focus:outline-ring">
                        <p id="anexo-arquivos-ajuda" class="text-caption text-muted">Imagens (JPG, PNG, GIF), PDF, DOCX, CDR ou TXT. Pode escolher vários de uma vez.</p>
                    </div>
                    <div class="sm:pt-7">
                        <?= component('button', ['label' => 'Enviar', 'icon' => 'upload', 'variant' => 'outline', 'type' => 'submit', 'attrs' => ['data-rotulo-carregando' => 'Enviando…']]) ?>
                    </div>
                </form>
            </section>
        <?php } ?>
        <div data-os-parte="anexos"><?php $this->load->view('os/partes/anexos'); ?></div>
    <?php } elseif ($aba === 'anotacoes') { ?>
        <?php if ($pode['editar']) { ?>
            <section class="<?= e($caixa) ?>" aria-labelledby="secao-anotar">
                <h2 id="secao-anotar" class="text-heading-sm text-text">Nova anotação</h2>
                <form method="post" action="<?= e(site_url('os/adicionarAnotacao')) ?>" novalidate class="mt-4 flex flex-col gap-3" data-os-acao="anotacao" data-os-limpar>
                    <input type="hidden" name="idOs" value="<?= e($idOs) ?>">
                    <?= component('textarea', [
                        'name' => 'anotacao',
                        'id' => 'anotacao-texto',
                        'label' => 'Anotação',
                        'rows' => 3,
                        'required' => true,
                        'help' => 'Interna: o cliente não vê. Fica registrada com o seu nome e a data.',
                        'attrs' => ['maxlength' => '200', 'data-msg-vazio' => 'Escreva a anotação.'],
                    ]) ?>
                    <div>
                        <?= component('button', ['label' => 'Adicionar anotação', 'icon' => 'plus', 'variant' => 'outline', 'type' => 'submit', 'attrs' => ['data-rotulo-carregando' => 'Salvando…']]) ?>
                    </div>
                </form>
            </section>
        <?php } ?>
        <div data-os-parte="anotacoes"><?php $this->load->view('os/partes/anotacoes'); ?></div>
    <?php } elseif ($aba === 'compromissos') { ?>
        <section class="<?= e($caixa) ?>" aria-labelledby="secao-compromissos">
            <h2 id="secao-compromissos" class="text-heading-sm text-text">Compromissos de prazo</h2>
            <p class="mt-1 text-caption text-muted">Data prometida, cumprimento técnico e retirada física são fatos separados. Alterar o prazo é sempre possível à oficina; o que exige registro fiel é a situação do contato — só "cliente concordou" conta como novo acordo.</p>
            <div class="mt-4" data-os-parte="compromissos"><?php $this->load->view('os/partes/compromissos'); ?></div>
        </section>
    <?php } else { ?>
        <section class="<?= e($caixa) ?>" aria-labelledby="secao-historico">
            <h2 id="secao-historico" class="text-heading-sm text-text">Histórico de status</h2>
            <div class="mt-4" data-os-parte="historico"><?php $this->load->view('os/partes/historico'); ?></div>
        </section>
    <?php } ?>
</div>

<?php
// Exclusões: um modal-confirm por tipo, preenchido pelo botão da linha
// (data-valor-id, data-valor-nome), e um formulário oculto que o módulo
// os/tela envia sem recarregar.
$exclusoes = [];
if ($pode['editar']) {
    $exclusoes = [
        'produto' => ['os/excluirProduto', 'Excluir produto?', ' sai da OS.' . ($controle_estoque ? ' A quantidade volta ao estoque.' : '') . ' O desconto da OS, se houver, é removido.'],
        'servico' => ['os/excluirServico', 'Excluir serviço?', ' sai da OS. O desconto da OS, se houver, é removido.'],
        'anexo' => ['os/excluirAnexo', 'Excluir anexo?', ' será apagado do servidor. Essa ação não pode ser desfeita.'],
        'anotacao' => ['os/excluirAnotacao', 'Excluir anotação?', ' será removida da OS. Essa ação não pode ser desfeita.'],
    ];
}
foreach ($exclusoes as $tipo => [$rota, $titulo, $consequencia]) { ?>
    <form id="<?= e('form-excluir-' . $tipo) ?>" method="post" action="<?= e(site_url($rota)) ?>" hidden data-os-acao="<?= e($tipo) ?>">
        <input type="hidden" name="idOs" value="<?= e($idOs) ?>">
        <input type="hidden" name="idItem" value="" data-modal-de="<?= e('excluir-' . $tipo) ?>" data-modal-valor="id">
    </form>
    <?= component('modal-confirm', [
        'id' => 'excluir-' . $tipo,
        'title' => $titulo,
        // Marcação estática; o nome entra por textContent (modules/componentes/modal.js).
        'message' => [new HtmlSeguro('<strong class="font-semibold text-text" data-modal-valor="nome"></strong>'), $consequencia],
        'confirm_label' => 'Excluir',
        'confirm_attrs' => ['form' => 'form-excluir-' . $tipo],
    ]) ?>
<?php } ?>

<?php if ($pode['excluir']) { ?>
    <form id="form-excluir-os" method="post" action="<?= e(site_url('os/excluir')) ?>" hidden>
        <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
        <input type="hidden" name="id" value="<?= e($idOs) ?>">
    </form>
    <?= component('modal-confirm', [
        'id' => 'excluir-os',
        'title' => 'Excluir OS #' . $idOs . '?',
        'message' => 'Produtos, serviços, anexos (inclusive os arquivos), anotações e o histórico da OS serão removidos.' . ((int) $os->faturado === 1 ? ' O lançamento da fatura também sai do financeiro.' : '') . ' Essa ação não pode ser desfeita.',
        'confirm_label' => 'Excluir OS',
        'confirm_attrs' => ['form' => 'form-excluir-os'],
    ]) ?>
<?php } ?>

<?php if ($pode['faturar']) { ?>
    <form id="form-faturar" method="post" action="<?= e(site_url('os/faturar')) ?>" novalidate hidden data-os-acao="faturar">
        <input type="hidden" name="idOs" value="<?= e($idOs) ?>">
        <input type="hidden" name="os_id" value="<?= e($idOs) ?>">
        <input type="hidden" name="valor" value="<?= e(number_format((float) $totais['total'], 2, '.', '')) ?>">
        <input type="hidden" name="cliente" value="<?= e($os->nomeCliente) ?>">
        <input type="hidden" name="clientes_id" value="<?= e($os->clientes_id) ?>">
        <input type="hidden" name="tipo" value="receita">
    </form>
    <?= component('modal', [
        'id' => 'faturar-os',
        'title' => 'Faturar OS #' . $idOs,
        'body' => [
            component('alert', [
                'variant' => $totais['total'] > 0 ? 'info' : 'warning',
                'message' => $totais['total'] > 0
                    ? 'Será lançada uma receita de ' . dinheiro($totais['total']) . ($totais['desconto'] > 0 ? ' (' . dinheiro($totais['bruto']) . ' menos ' . dinheiro($totais['desconto']) . ' de desconto)' : '') . ' para ' . $os->nomeCliente . '. O status operacional atual (' . $os->status . ') e a entrega física permanecem inalterados.'
                    : 'Esta OS está com valor R$ 0,00. Marque a confirmação abaixo para registrar o faturamento com valor zero sem alterar o status operacional (' . $os->status . ').',
            ]),
            new HtmlSeguro('<div class="mt-4 grid gap-4 sm:grid-cols-2">'),
            new HtmlSeguro('<div class="sm:col-span-2">'),
            component('input', ['name' => 'descricao', 'id' => 'fatura-descricao', 'label' => 'Descrição', 'value' => 'Fatura de OS Nº: ' . $idOs, 'required' => true, 'attrs' => ['form' => 'form-faturar', 'maxlength' => '255', 'data-msg-vazio' => 'Informe a descrição do lançamento.']]),
            new HtmlSeguro('</div>'),
            component('input', ['name' => 'vencimento', 'id' => 'fatura-vencimento', 'label' => 'Vencimento', 'type' => 'date', 'value' => date('Y-m-d'), 'required' => true, 'attrs' => ['form' => 'form-faturar', 'data-msg-vazio' => 'Informe o vencimento.']]),
            component('select', ['name' => 'formaPgto', 'id' => 'fatura-forma', 'label' => 'Forma de pagamento', 'options' => array_combine(OS_FORMAS_PAGAMENTO, OS_FORMAS_PAGAMENTO), 'placeholder' => 'Escolha', 'required' => true, 'attrs' => ['form' => 'form-faturar', 'data-msg-vazio' => 'Escolha a forma de pagamento.']]),
            component('checkbox', ['name' => 'recebido', 'id' => 'fatura-recebido', 'label' => 'Já foi recebido', 'help' => 'Marca o lançamento como pago.', 'attrs' => ['form' => 'form-faturar', 'data-os-recebido' => 'fatura-recebimento']]),
            component('input', ['name' => 'recebimento', 'id' => 'fatura-recebimento', 'label' => 'Data do recebimento', 'type' => 'date', 'value' => date('Y-m-d'), 'disabled' => true, 'help' => 'Habilitada ao marcar "Já foi recebido".', 'attrs' => ['form' => 'form-faturar', 'data-msg-vazio' => 'Informe a data do recebimento.']]),
            $totais['total'] == 0
                ? component('checkbox', ['name' => 'permitir_valor_zero', 'id' => 'fatura-valor-zero', 'label' => 'Confirmar faturamento com valor R$ 0,00', 'help' => 'Registra o lançamento sem movimentação financeira positiva.', 'attrs' => ['form' => 'form-faturar', 'value' => '1']])
                : null,
            new HtmlSeguro('<div class="sm:col-span-2">'),
            component('textarea', ['name' => 'observacoes', 'id' => 'fatura-observacoes', 'label' => 'Observações', 'rows' => 2, 'attrs' => ['form' => 'form-faturar']]),
            new HtmlSeguro('</div></div>'),
        ],
        'footer' => [
            component('button', ['label' => 'Cancelar', 'variant' => 'ghost', 'attrs' => ['data-modal-fechar' => true]]),
            component('button', ['label' => 'Faturar', 'icon' => 'circle-dollar-sign', 'type' => 'submit', 'disabled' => false, 'attrs' => ['form' => 'form-faturar', 'data-rotulo-carregando' => 'Faturando…']]),
        ],
    ]) ?>
<?php } ?>

<?php if (! empty($pode['entregar'])) {
    $statusNaoConclusivoEntrega = ! in_array((string) $os->status, ['Finalizado', 'Sem Conserto', 'Cancelado'], true);
    ?>
    <form id="form-entregar" method="post" action="<?= e(site_url('os/confirmarEntrega')) ?>" novalidate hidden data-os-acao="entregar">
        <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
        <input type="hidden" name="idOs" value="<?= e($idOs) ?>">
    </form>
    <?= component('modal', [
        'id' => 'entregar-os',
        'title' => 'Confirmar entrega física — OS #' . $idOs,
        'body' => [
            component('alert', [
                'variant' => $statusNaoConclusivoEntrega ? 'warning' : 'info',
                'message' => $statusNaoConclusivoEntrega
                    ? 'Atenção: esta OS está com status operacional "' . $os->status . '" (não conclusivo). Registrar a entrega física NÃO equivale a uma conclusão técnica e NÃO altera o status operacional.'
                    : 'Confirma a entrega física do equipamento da OS #' . $idOs . ' para ' . $os->nomeCliente . ' em ' . date('d/m/Y') . '? O status operacional atual (' . $os->status . ') e a situação financeira permanecem inalterados.',
            ]),
            new HtmlSeguro('<div class="mt-4">'),
            component('input', [
                'name' => 'entrega_observacao',
                'id' => 'entrega-observacao',
                'label' => 'Observação da entrega (opcional)',
                'placeholder' => 'Ex.: Equipamento retirado pelo titular',
                'attrs' => ['form' => 'form-entregar', 'maxlength' => '255'],
            ]),
            new HtmlSeguro('</div>'),
        ],
        'footer' => [
            component('button', ['label' => 'Cancelar', 'variant' => 'ghost', 'attrs' => ['data-modal-fechar' => true]]),
            component('button', ['label' => 'Confirmar entrega', 'icon' => 'circle-check', 'type' => 'submit', 'attrs' => ['form' => 'form-entregar', 'data-rotulo-carregando' => 'Registrando…']]),
        ],
    ]) ?>
<?php } ?>

<?php if (! empty($pode['corrigir_entrega'])) { ?>
    <form id="form-corrigir-entrega-legada" method="post" action="<?= e(site_url('os/corrigirEntregaLegada')) ?>" novalidate hidden data-os-acao="corrigir-entrega-legada">
        <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
        <input type="hidden" name="idOs" value="<?= e($idOs) ?>">
    </form>
    <?= component('modal', [
        'id' => 'corrigir-entrega-legada',
        'title' => 'Registrar data efetiva da entrega legada — OS #' . $idOs,
        'body' => [
            component('alert', [
                'variant' => 'info',
                'message' => 'Esta OS possui indicação histórica de entrega sem data comprovada. Confirma registrar a data efetiva de hoje (' . date('d/m/Y') . ') pelo operador autenticado? O status operacional (' . $os->status . ') e o faturamento permanecem inalterados.',
            ]),
            new HtmlSeguro('<div class="mt-4">'),
            component('input', [
                'name' => 'entrega_observacao',
                'id' => 'entrega-legada-observacao',
                'label' => 'Observação (opcional)',
                'placeholder' => 'Ex.: Regularização de data de entrega legada',
                'attrs' => ['form' => 'form-corrigir-entrega-legada', 'maxlength' => '255'],
            ]),
            new HtmlSeguro('</div>'),
        ],
        'footer' => [
            component('button', ['label' => 'Cancelar', 'variant' => 'ghost', 'attrs' => ['data-modal-fechar' => true]]),
            component('button', ['label' => 'Registrar data efetiva', 'icon' => 'calendar-check', 'type' => 'submit', 'attrs' => ['form' => 'form-corrigir-entrega-legada', 'data-rotulo-carregando' => 'Registrando…']]),
        ],
    ]) ?>
<?php } ?>

<?php if ($pode['cobrar'] && $gateways !== []) { ?>
    <form id="form-cobranca" method="post" action="<?= e(site_url('cobrancas/adicionar')) ?>" novalidate hidden data-os-acao="cobranca">
        <input type="hidden" name="id" value="<?= e($idOs) ?>">
        <input type="hidden" name="tipo" value="os">
        <input type="hidden" name="gateway_de_pagamento" value="">
        <input type="hidden" name="forma_pagamento" value="">
    </form>
    <?= component('modal', [
        'id' => 'gerar-cobranca',
        'title' => 'Gerar cobrança da OS #' . $idOs,
        'size' => 'sm',
        'body' => [
            component('select', [
                'name' => 'cobranca',
                'id' => 'cobranca-forma',
                'label' => 'Gateway e forma de pagamento',
                'options' => $gateways,
                'placeholder' => 'Escolha',
                'required' => true,
                'help' => 'A cobrança de ' . dinheiro($totais['total']) . ' é criada no gateway escolhido.',
                'attrs' => ['form' => 'form-cobranca', 'data-msg-vazio' => 'Escolha o gateway e a forma de pagamento.'],
            ]),
        ],
        'footer' => [
            component('button', ['label' => 'Cancelar', 'variant' => 'ghost', 'attrs' => ['data-modal-fechar' => true]]),
            component('button', ['label' => 'Gerar cobrança', 'icon' => 'banknote', 'type' => 'submit', 'attrs' => ['form' => 'form-cobranca', 'data-rotulo-carregando' => 'Gerando…']]),
        ],
    ]) ?>
<?php } ?>
