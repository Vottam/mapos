<?php
/**
 * Formulário de OS, para cadastrar e editar os dados (#2842), no padrão dos
 * formulários da v5 (#2851, views/clientes/formulario.php).
 *
 * - POST comum, com o token CSRF; o módulo formulario/padrao valida no
 *   navegador e o servidor valida de novo (Os::formulario()).
 * - Cliente, técnico e termo de garantia são autocompletes (módulo
 *   os/formulario, lib/autocomplete.js): o texto fica no campo visível e o id
 *   escolhido no campo oculto ao lado. Digitar sem escolher da lista deixa o
 *   campo inválido.
 * - Os textos livres são texto simples; a formatação do editor antigo
 *   (Trumbowyg) sai ao salvar, e as quebras de linha ficam.
 * - Produtos, serviços, anexos, anotações, desconto e faturamento ficam na
 *   tela da OS (os/visualizar), linkada no topo ao editar.
 *
 * @var object|null             $os         null ao cadastrar
 * @var array<string, string>   $valores    osValoresDoFormulario()
 * @var array<string, string>   $erros      Por campo; _geral para falha ao salvar
 * @var list<string>            $formatados Campos de texto com formatação do editor antigo
 * @var array<string, bool>     $pode
 * @var object|null              $equipamento
 * @var array<string, string|int> $equipamento_valores
 */
$editando = $os !== null;
$erroGeral = $erros['_geral'] ?? null;
$errosDeCampo = array_diff_key($erros, ['_geral' => true]);

$caixa = 'rounded-xl border border-border bg-surface p-4 sm:p-6';
$grade = 'mt-4 grid gap-4 sm:grid-cols-2';

/*
 * Autocomplete: input visível (o texto) + oculto (o id), num wrapper que diz
 * ao módulo de onde vêm as opções (data-autocomplete) e qual campo guarda o
 * id (data-autocomplete-alvo).
 */
$urlPath = static fn (string $url): string => (string) (parse_url($url, PHP_URL_PATH) ?: $url);
$equipamentoId = (int) ($equipamento_valores['id'] ?? 0);
$serialSalvo = trim((string) ($equipamento_valores['num_serie'] ?? ''));
$etiquetaSerialUrl = $editando && $equipamentoId > 0
    ? $urlPath(site_url('os/imprimirEtiquetaSerial/' . (int) $os->idOs)) . '?equipamento=' . $equipamentoId
    : null;
$visivel = static fn (string $nome, array $props) => $props + [
    'name' => $nome,
    'value' => $valores[$nome] !== '' ? $valores[$nome] : null,
    'error' => $errosDeCampo[$nome] ?? null,
    'autocomplete' => 'off',
];
$wrapper = static fn (string $url, string $oculto, array $extras = []) => ['class' => 'relative', 'data-autocomplete' => $url, 'data-autocomplete-alvo' => componenteId($oculto)] + $extras;
$oculto = static fn (string $nome) => ['type' => 'hidden', 'id' => componenteId($nome), 'name' => $nome, 'value' => $valores[$nome]];

$texto = static fn (string $nome, string $label, ?string $ajuda = null) => [
    'name' => $nome,
    'label' => $label,
    'rows' => 4,
    'value' => $valores[$nome] !== '' ? $valores[$nome] : null,
    'error' => $errosDeCampo[$nome] ?? null,
    'help' => in_array($nome, $formatados, true)
        ? 'A formatação do editor antigo (negrito, listas) sai ao salvar. O texto e as quebras de linha ficam.'
        : $ajuda,
];

// OPS-01/OPS-02: formulário contém SOMENTE os 7 estados operacionais definitivos (T01),
// apresentados na ordem canônica e agrupados nas três etapas.
$statusOpcoesPlanas = function_exists('osStatusOperacionaisOpcoes')
    ? osStatusOperacionaisOpcoes()
    : array_combine(OS_STATUS_OPERACIONAIS_IDS, OS_STATUS_OPERACIONAIS_IDS);
$statusOpcoes = function_exists('osStatusOperacionaisPorEtapa')
    ? array_map(
        static fn (array $etapa): array => ['label' => $etapa['rotulo'], 'options' => $etapa['opcoes']],
        osStatusOperacionaisPorEtapa()
    )
    : $statusOpcoesPlanas;
// Valor histórico já gravado que não é mais atribuível (Faturado, Entregue,
// Negociação ou Aprovado): o registro é preservado e exibido, mas o operador
// precisa escolher um dos 7 status definitivos para regularizar a OS.
$statusAtualNaoAtribuivel = $editando && function_exists('osStatusNaoAtribuivel') && osStatusNaoAtribuivel((string) ($os->status ?? ''));
$legadoStatusPendente = $statusAtualNaoAtribuivel;
$statusSelecionado = $legadoStatusPendente
    ? (osStatusOperacionalValido((string) ($valores['status'] ?? '')) ? $valores['status'] : null)
    : (($valores['status'] ?? '') !== '' ? $valores['status'] : 'Aberto');
?>
<div class="flex max-w-4xl flex-col gap-4 pt-2 pb-8" <?= js_module('os/formulario') ?> data-documento-busca="<?= e($urlPath(site_url('clientes/buscarPorDocumento'))) ?>" data-equipamentos-url="<?= e($urlPath(site_url('equipamentos/porCliente'))) ?>" data-historico-url="<?= e($urlPath(site_url('equipamentos/historicoSerial'))) ?>" data-os-id="<?= e((string) ($os->idOs ?? 0)) ?>">
    <header class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="flex flex-col gap-1">
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="font-display text-heading-xl text-text"><?= e($editando ? 'Editar OS #' . $os->idOs : 'Nova OS') ?></h1>
                <?php if ($editando) { ?>
                    <?= component('pill-status', osStatusPill($os->status)) ?>
                <?php } ?>
            </div>
            <p class="text-caption text-muted"><?= e($editando ? $os->nomeCliente : 'Os produtos e serviços são adicionados depois de criar a OS.') ?></p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?php if ($editando && $pode['ver_os']) { ?>
                <?= component('button', [
                    'label' => 'Ver OS, itens e faturamento',
                    'icon' => 'eye',
                    'variant' => 'outline',
                    'href' => site_url('os/visualizar/' . (int) $os->idOs),
                ]) ?>
            <?php } ?>
        </div>
    </header>

    <?php if ($erroGeral !== null) { ?>
        <?= component('alert', ['variant' => 'danger', 'message' => $erroGeral]) ?>
    <?php } elseif ($errosDeCampo !== []) { ?>
        <?= component('alert', ['variant' => 'danger', 'message' => count($errosDeCampo) === 1 ? 'Confira o campo destacado.' : 'Confira os ' . count($errosDeCampo) . ' campos destacados.']) ?>
    <?php } ?>

    <form method="post" action="<?= e(current_url()) ?>" novalidate class="flex flex-col gap-4" <?= js_module('formulario/padrao') ?>>
        <input type="hidden" name="<?= e($this->security->get_csrf_token_name()) ?>" value="<?= e($this->security->get_csrf_hash()) ?>">
        <input type="hidden" name="os_create_token" value="<?= e($os_create_token ?? '') ?>">
        <?php if ($editando) { ?>
            <input type="hidden" name="idOs" value="<?= (int) $os->idOs ?>">
            <?php
            // HOM-16 §4: portadores da trilha de negociação. Existem só na edição —
            // na criação a primeira promessa não é renegociação, e campos vazios no
            // POST de criação não mudam comportamento algum.
            echo osTrilhaNegociacaoCampos($valores);
            ?>
        <?php } ?>

        <section class="<?= e($caixa) ?>" aria-labelledby="secao-responsaveis">
            <h2 id="secao-responsaveis" class="text-heading-sm text-text">Cliente e responsável</h2>
            <div class="<?= e($grade) ?>">
                <div class="sm:col-span-2 rounded-lg border border-border-subtle bg-surface-subtle p-3" data-os-documento>
                    <?= component('input', [
                        'name' => 'cliente_documento',
                        'label' => 'CPF ou CNPJ do cliente',
                        'value' => $valores['cliente_documento'] !== '' ? $valores['cliente_documento'] : null,
                        'placeholder' => 'Digite o documento para identificar o cliente',
                        'attrs' => [
                            'data-mascara' => 'documento',
                            'maxlength' => 20,
                            'inputmode' => 'numeric',
                            'autocomplete' => 'off',
                            'autofocus' => ! $editando,
                            'data-msg-invalido' => 'Informe um CPF ou CNPJ com 11 ou 14 dígitos.',
                        ],
                    ]) ?>
                    <div class="mt-2 flex flex-wrap items-center gap-2" data-documento-status aria-live="polite"></div>
                    <?php if ($pode['cadastrar_cliente']) { ?>
                        <?= component('button', ['label' => 'Cadastrar novo cliente', 'icon' => 'plus', 'variant' => 'outline', 'type' => 'button', 'class' => 'hidden', 'attrs' => ['data-documento-novo' => true]]) ?>
                    <?php } ?>
                </div>
                <div<?= componenteAtributos($wrapper($urlPath(site_url('os/autoCompleteCliente')), 'clientes_id', $pode['cadastrar_cliente'] ? [
                    'data-autocomplete-novo' => $urlPath(site_url('clientes/adicionar')),
                    'data-autocomplete-novo-modal' => 'cliente-rapido',
                    'data-autocomplete-novo-rotulo' => 'Cadastrar novo cliente',
                ] : [])) ?>>
                    <?= component('input', $visivel('cliente', [
                        'label' => 'Cliente',
                        'required' => true,
                        'placeholder' => 'Nome, documento ou telefone',
                        'attrs' => [
                            'autofocus' => ! $editando,
                            'data-msg-vazio' => 'Escolha o cliente da OS.',
                            'data-msg-invalido' => 'Escolha um cliente da lista.',
                        ],
                    ])) ?>
                    <input<?= componenteAtributos($oculto('clientes_id')) ?>>
                </div>
                <div<?= componenteAtributos($wrapper(site_url('os/autoCompleteUsuario'), 'usuarios_id')) ?>>
                    <?= component('input', $visivel('tecnico', [
                        'label' => 'Técnico responsável',
                        'required' => true,
                        'placeholder' => 'Nome do técnico',
                        'attrs' => [
                            'data-msg-vazio' => 'Escolha o técnico responsável.',
                            'data-msg-invalido' => 'Escolha um técnico da lista.',
                        ],
                    ])) ?>
                    <input<?= componenteAtributos($oculto('usuarios_id')) ?>>
                </div>
            </div>
        </section>

        <section class="<?= e($caixa) ?>" aria-labelledby="secao-situacao" <?= js_module('os/compromisso') ?> data-os-negociacao-form data-compromisso-url="<?= e($urlPath(site_url('mapos/compromissoDisponibilidade'))) ?>" data-os-id="<?= e((string) ($os->idOs ?? 0)) ?>" data-hoje-operacional="<?= e((string) ($hoje_operacional ?? '')) ?>" data-promessa-vigente="<?= e((string) ($promessa_vigente ?? '')) ?>">
            <h2 id="secao-situacao" class="text-heading-sm text-text">Situação e prazos</h2>
            <div class="<?= e($grade) ?>">
                <?php if ($legadoStatusPendente) { ?>
                    <div class="sm:col-span-2 mb-2">
                        <?= component('alert', [
                            'variant' => 'warning',
                            'message' => (osStatusRemovidoNaoAtribuivel((string) ($os->status ?? ''))
                                ? 'Status histórico "' . $os->status . '": este valor não faz mais parte dos status operacionais da OS. O registro original é preservado no histórico. Selecione abaixo um dos 7 status operacionais definitivos.'
                                : 'Revisão de status operacional necessária: esta OS legada mantém o registro original "' . $os->status . '" sem histórico conclusivo. O faturamento e a entrega física permanecem preservados. Selecione abaixo o status operacional real para regularizar.'),
                        ]) ?>
                    </div>
                <?php } ?>
                <?= component('select', [
                    'name' => 'status',
                    'label' => 'Status operacional',
                    'required' => true,
                    'options' => $statusOpcoes,
                    'placeholder' => $legadoStatusPendente ? 'Selecione o status operacional real…' : null,
                    'selected' => $statusSelecionado,
                    'error' => $errosDeCampo['status'] ?? null,
                    'help' => $legadoStatusPendente
                        ? 'Escolha um dos 7 status operacionais definitivos para regularizar esta OS.'
                        : 'Faturamento e entrega física são registrados na tela da OS de forma independente.',
                    // Missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION: o select
                    // carrega o status ANTERIOR real do banco. O módulo JS usa este par
                    // (anterior → selecionado) para abrir automaticamente o modal de
                    // revisão do compromisso ao ingressar em Orçamento/Aguardando Peças.
                    // Quem decide e grava continua sendo o servidor.
                    'attrs' => [
                        'data-os-status-anterior' => $editando ? (string) ($os->status ?? '') : '',
                        // Regularização de OS legada pendente não é transição operacional
                        // atual: o gatilho automático fica desligado (§9 da missão).
                        'data-os-revisao-status' => ($editando && ! $legadoStatusPendente) ? '1' : '0',
                    ],
                ]) ?>
                <div class="hidden sm:block" aria-hidden="true"></div>
                <?= component('input', [
                    'name' => 'dataInicial',
                    'label' => 'Data inicial',
                    'type' => 'date',
                    'required' => true,
                    'value' => $valores['dataInicial'] !== '' ? $valores['dataInicial'] : null,
                    'error' => $errosDeCampo['dataInicial'] ?? null,
                    'attrs' => ['data-msg-vazio' => 'Informe a data inicial.'],
                ]) ?>
                <?= component('input', [
                    'name' => 'dataPrometida',
                    'label' => 'Data prometida ao cliente',
                    'type' => 'date',
                    'required' => ! $editando,
                    'value' => $valores['dataPrometida'] !== '' ? $valores['dataPrometida'] : ($editando ? null : ($data_prometida_sugerida ?? null)),
                    'error' => $errosDeCampo['dataPrometida'] ?? null,
                    'help' => ! empty($promessa_encerrada)
                        ? 'Esta é a última promessa registrada e ela já foi ENCERRADA junto com o ciclo operacional. O valor é histórico e continua consultável; alterá-lo aqui cria uma nova promessa, não reabre a anterior.'
                        : 'Promessa técnica do MapOS. A primeira data disponível é sugerida; o servidor valida a capacidade novamente ao salvar. Deixar em branco mantém a promessa vigente na edição e agenda a vaga automaticamente na criação.',
                    'attrs' => [
                        'data-compromisso-date' => true,
                        // Diz ao JavaScript que o valor exibido é HISTÓRICO, de um ciclo já
                        // encerrado, e não uma nova promessa sendo digitada. Sem isto, a tela
                        // exibia "A data informada está no passado... escolha hoje ou uma data
                        // futura para continuar" numa OS já encerrada — ordem sem sentido, porque
                        // não há nada a continuar. O campo nunca chegou a bloquear o salvamento
                        // (`limiteDePromessa()` já punha o mínimo na própria data histórica), mas
                        // o texto assustava e contradizia a informação de encerramento ao lado.
                        'data-promessa-encerrada' => ! empty($promessa_encerrada) ? '1' : '0',
                    ],
                ]) ?>
                <input type="hidden" name="urgente" value="0">
                <?= component('checkbox', [
                    'name' => 'urgente',
                    'id' => 'os-urgente',
                    'value' => '1',
                    'label' => 'Serviço urgente',
                    'checked' => ($valores['urgente'] ?? '0') === '1' || (int) ($os->urgente ?? 0) === 1,
                    'help' => 'Urgência pode exceder a capacidade diária, sem deslocar outras OS; exige justificativa operacional no histórico.',
                ]) ?>
                <?php
                // ENCERRAMENTO OPERACIONAL (missão TERMINAL_COMMITMENT_LIFECYCLE_FIX, §9).
                //
                // A seção chamava-se "Finalização técnica" e só consultava
                // `os_finalizacoes`. Numa OS Cancelada ou Sem Conserto isso exibia
                // "Equipamento ainda não finalizado" seguido de "Ao salvar a OS com
                // status Finalizado…", mensagem que sugeria que o compromisso seguia
                // aberto esperando o status Finalizado — falso, porque os TRÊS estados
                // terminais encerram o ciclo operacional. Era o sintoma relatado pelo
                // proprietário na OS 1296.
                //
                // Agora a seção reflete o conceito amplo de encerramento operacional e
                // lê a fonte canônica `Os_encerramento_operacional`. As informações
                // específicas de sucesso técnico e reparo continuam exibidas quando
                // aplicáveis, e a data efetiva de entrega permanece campo independente
                // logo abaixo. Quando não há data exata comprovada, isso é DITO — não se
                // fabrica data de encerramento.
                $encerramentoOperacional = $encerramento_operacional ?? null;
                $encerramento = is_array($encerramentoOperacional) ? $encerramentoOperacional : [];
                $ehTerminalOs = (bool) ($encerramento['terminal'] ?? false);
                $resultadoTerminalOs = (string) ($encerramento['resultado_terminal'] ?? '');
                $sucessoTecnicoOs = (bool) ($encerramento['sucesso_tecnico'] ?? false);
                $dataEncerramentoOs = $encerramento['data_encerramento'] ?? null;
                $dataComprovadaOs = (bool) ($encerramento['data_comprovada'] ?? false);
                $rotuloResultadoOs = (string) ($encerramento['rotulo_resultado'] ?? '');
                $situacaoCompromissoOs = (string) ($encerramento['situacao_compromisso'] ?? '');
                $mensagemEncerramentoOs = (string) ($encerramento['mensagem'] ?? '');
                $finalizacao = $finalizacao_tecnica ?? null;
                $finalizadoEm = (string) ($finalizacao['finalizado_em'] ?? '');
                ?>
                <div class="rounded-lg border border-border bg-surface-subtle p-3" data-os-finalizacao data-os-encerramento-operacional>
                    <span class="block text-caption text-muted">Encerramento operacional</span>
                    <?php if ($ehTerminalOs) { ?>
                        <p class="mt-1 text-body-md font-semibold text-text">
                            <?= e($rotuloResultadoOs !== '' ? $rotuloResultadoOs : (string) ($encerramento['situacao'] ?? '')) ?>
                        </p>
                        <?php if ($dataComprovadaOs && $dataEncerramentoOs !== null) { ?>
                            <p class="mt-1 text-body-md text-text tabular-nums" data-os-encerramento-data>
                                <?= e(date('d/m/Y', strtotime((string) $dataEncerramentoOs))
                                    . (strlen((string) $dataEncerramentoOs) > 10 ? ' às ' . date('H:i', strtotime((string) $dataEncerramentoOs)) : '')) ?>
                            </p>
                        <?php } else { ?>
                            <p class="mt-1 text-body-md text-muted" data-os-encerramento-data-sem-evidencia>Data de encerramento não comprovada historicamente</p>
                        <?php } ?>
                        <p class="mt-1 text-caption text-muted" data-os-encerramento-compromisso>Compromisso: <?= e($situacaoCompromissoOs) ?></p>
                        <?php if (($encerramento['motivo'] ?? '') !== '') { ?>
                            <p class="mt-1 text-caption text-muted" data-os-encerramento-motivo>Motivo registrado: <?= e((string) $encerramento['motivo']) ?></p>
                        <?php } ?>
                        <?php if ($sucessoTecnicoOs && $finalizadoEm !== '') { ?>
                            <p class="mt-1 text-caption <?= ($os->dataEntrega ?? null) === null ? 'text-info-ink' : 'text-success-ink' ?>">
                                <?= ($os->dataEntrega ?? null) === null
                                    ? 'Equipamento finalizado — aguardando retirada'
                                    : 'Equipamento finalizado e retirado em ' . e(dataBr((string) $os->dataEntrega)) ?>
                            </p>
                        <?php } elseif (! $sucessoTecnicoOs) { ?>
                            <p class="mt-1 text-caption text-muted" data-os-encerramento-nao-e-reparo><?= e($mensagemEncerramentoOs) ?></p>
                        <?php } ?>
                        <?php if ($dataComprovadaOs) { ?>
                            <p class="mt-1 text-caption text-muted" data-os-encerramento-origem>
                                Origem da data: <?= e(match ((string) ($encerramento['origem_data'] ?? '')) {
                                    'finalizacao_tecnica' => 'finalização técnica registrada pelo sistema',
                                    'compromisso_resolvido' => 'resolução do compromisso',
                                    'historico_status' => 'histórico de transição de status',
                                    default => 'não comprovada',
                                }) ?>.
                            </p>
                        <?php } ?>
                        <p class="mt-1 text-caption text-muted">Encerrar o ciclo não depende de faturamento nem de retirada física — cada um é registrado de forma independente.</p>
                    <?php } else { ?>
                        <?php if ($finalizadoEm !== '') { ?>
                            <p class="mt-1 text-body-md text-text tabular-nums">
                                <?= e(date('d/m/Y', strtotime($finalizadoEm)) . ' às ' . date('H:i', strtotime($finalizadoEm))) ?>
                            </p>
                            <p class="mt-1 text-caption text-muted">Equipamento finalizado — aguardando retirada.</p>
                        <?php } else { ?>
                            <p class="mt-1 text-body-md text-muted">Ciclo operacional em aberto</p>
                            <p class="mt-1 text-caption text-muted" data-os-encerramento-orientacao>
                                O ciclo se encerra ao salvar a OS como Finalizado, Cancelado ou Sem Conserto.
                                Nos três casos o compromisso vigente é encerrado, o atraso ativo é interrompido
                                e a vaga prometida é liberada.
                            </p>
                        <?php } ?>
                    <?php } ?>
                </div>
                <?= component('input', [
                    'name' => 'dataEntrega',
                    'label' => 'Data efetiva da entrega',
                    'type' => 'date',
                    'value' => $valores['dataEntrega'] !== '' ? $valores['dataEntrega'] : null,
                    'help' => 'Registrada pela operação de entrega, no botão Entregar da tela da OS. É um fato independente do encerramento operacional e do faturamento — não é editável aqui.',
                    'attrs' => ['readonly' => true, 'aria-readonly' => 'true', 'data-data-entrega-efetiva' => true],
                ]) ?>
                <?php if (($os->garantia_modelo ?? null) === 'por_item' && ! empty($itensGarantiaNormalizados)) { ?>
                    <div class="sm:col-span-2 rounded-lg border border-border-subtle bg-surface-subtle p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h4 class="text-sm font-semibold text-text">Controle de garantias</h4>
                            <?php if (($os->dataEntrega ?? null) !== null) { ?>
                                <span class="text-caption text-muted">Contagem a partir da data efetiva de entrega <?= e(dataBr($os->dataEntrega)) ?>.</span>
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
                    </div>
                <?php } ?>
                <?php if ($editando && ($os->garantia_modelo ?? null) !== 'por_item') { ?>
                    <?= component('input', [
                        'name' => 'garantia',
                        'label' => 'Garantia histórica (dias)',
                        'type' => 'number',
                        'value' => $valores['garantia'] !== '' ? $valores['garantia'] : null,
                        'error' => $errosDeCampo['garantia'] ?? null,
                        'help' => 'Campo legado da OS histórica. Prazos por item não são representados por este valor.',
                        'attrs' => ['min' => 0, 'step' => 1, 'inputmode' => 'numeric'],
                    ]) ?>
                    <div<?= componenteAtributos($wrapper($urlPath(site_url('os/autoCompleteTermoGarantia')), 'garantias_id', ['data-autocomplete-min' => '1'])) ?>>
                        <?= component('input', $visivel('termoGarantia', [
                            'label' => 'Termo de garantia histórico',
                            'placeholder' => 'Opcional',
                            'help' => 'Documento legado da OS histórica.',
                            'attrs' => ['data-msg-invalido' => 'Escolha um termo da lista ou deixe o campo em branco.'],
                        ])) ?>
                        <input<?= componenteAtributos($oculto('garantias_id')) ?>>
                    </div>
                <?php } ?>
                <div class="sm:col-span-2 rounded-lg border border-border-subtle bg-surface-subtle p-3" data-garantia-retorno>
                    <label class="flex items-start gap-2 text-caption text-text">
                        <input type="checkbox" name="garantia_retorno" value="1" class="mt-1" data-garantia-retorno-toggle <?= ($valores['garantia_retorno'] ?? '') === '1' ? 'checked' : '' ?>>
                        <span><strong>OS em garantia / Retorno de garantia</strong><br><span class="text-muted">Somente marque após revisar o histórico e decidir manualmente.</span></span>
                    </label>
                    <input type="hidden" name="garantia_origem_os_id" value="<?= e($valores['garantia_origem_os_id'] ?? '') ?>" data-garantia-origem>
                    <p class="mt-2 hidden text-caption text-warning" data-garantia-origem-info></p>
                    <?php if (isset($errosDeCampo['garantia_retorno'])) { ?>
                        <p class="mt-2 text-caption text-danger"><?= e($errosDeCampo['garantia_retorno']) ?></p>
                    <?php } ?>
                </div>
            </div>
        </section>

        <section class="<?= e($caixa) ?>" aria-labelledby="secao-equipamento">
            <h2 id="secao-equipamento" class="text-heading-sm text-text">Equipamento e serviço</h2>
            <p class="mt-1 text-caption text-muted">Vincule um equipamento existente do cliente ou informe os dados para cadastrar um novo. O vínculo não altera status, estoque ou faturamento.</p>
            <div class="<?= e($grade) ?>">
                <?= component('select', [
                    'name' => 'equipamento_id',
                    'label' => 'Equipamento cadastrado',
                    'placeholder' => 'Novo equipamento ou nenhum',
                    'options' => $equipamento_valores['id'] > 0 ? [(string) $equipamento_valores['id'] => trim(implode(' · ', array_filter([$equipamento_valores['equipamento'], $equipamento_valores['modelo'], $equipamento_valores['num_serie']]))) ] : [],
                    'selected' => $equipamento_valores['id'] > 0 ? (string) $equipamento_valores['id'] : null,
                    'attrs' => ['data-equipamento-select' => true, 'data-msg-invalido' => 'Escolha um equipamento da lista ou deixe em novo.'],
                ]) ?>
                <div class="flex items-end text-caption text-muted" data-equipamento-status aria-live="polite"></div>
                <?= component('input', ['name' => 'equipamento', 'label' => 'Tipo de equipamento', 'value' => $equipamento_valores['equipamento'] !== '' ? $equipamento_valores['equipamento'] : null, 'attrs' => ['maxlength' => 150, 'data-equipamento-campo' => 'equipamento']]) ?>
                <?= component('input', ['name' => 'equipamento_marca', 'label' => 'Marca', 'value' => $equipamento_valores['marca'] !== '' ? $equipamento_valores['marca'] : null, 'attrs' => ['maxlength' => 100, 'data-equipamento-campo' => 'marca']]) ?>
                <?= component('input', ['name' => 'equipamento_modelo', 'label' => 'Modelo', 'value' => $equipamento_valores['modelo'] !== '' ? $equipamento_valores['modelo'] : null, 'attrs' => ['maxlength' => 80, 'data-equipamento-campo' => 'modelo']]) ?>
                <div class="flex flex-col gap-2">
                    <?= component('input', ['name' => 'equipamento_num_serie', 'label' => 'Número de série', 'value' => $equipamento_valores['num_serie'] !== '' ? $equipamento_valores['num_serie'] : null, 'attrs' => ['maxlength' => 80, 'data-equipamento-campo' => 'num_serie', 'data-equipamento-serial' => true]]) ?>
                    <?php if ($etiquetaSerialUrl !== null && $serialSalvo !== '') { ?>
                        <?= component('button', [
                            'label' => 'IMPRIMIR ETIQUETA DO SERIAL',
                            'icon' => 'barcode',
                            'variant' => 'outline',
                            'href' => $etiquetaSerialUrl,
                            'attrs' => ['target' => '_blank', 'rel' => 'noopener'],
                        ]) ?>
                    <?php } elseif ($editando) { ?>
                        <p class="text-caption text-muted">A etiqueta ficará disponível depois que o equipamento e o número de série forem salvos.</p>
                    <?php } else { ?>
                        <p class="text-caption text-muted">Salve a OS para gerar o serial definitivo e liberar a etiqueta.</p>
                    <?php } ?>
                </div>
                <?php if ($equipamento !== null) { ?>
                    <p class="text-caption text-muted sm:col-span-2">Equipamento atual: <?= component('link', ['label' => 'ver cadastro #' . (string) $equipamento->idEquipamentos, 'href' => site_url('equipamentos/visualizar/' . (int) $equipamento->idEquipamentos)]) ?></p>
                <?php } ?>
                <div class="sm:col-span-2" data-equipamento-historico aria-live="polite"></div>
                <?= component('textarea', $texto('descricaoProduto', 'Descrição do produto ou serviço', 'Equipamento, acessórios e contexto do atendimento.')) ?>
                <?= component('textarea', $texto('defeito', 'Defeito', 'O que o cliente relatou.')) ?>
                <?= component('textarea', $texto('observacoes', 'Observações')) ?>
                <?= component('textarea', $texto('laudoTecnico', 'Laudo técnico', 'Diagnóstico e o que foi feito.')) ?>
            </div>
        </section>

        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <?= component('button', ['label' => 'Cancelar', 'variant' => 'ghost', 'href' => site_url('os')]) ?>
            <?= component('button', ['label' => $editando ? 'Salvar alterações' : 'Criar OS', 'icon' => 'save', 'type' => 'submit', 'attrs' => ['data-rotulo-carregando' => 'Salvando…']]) ?>
        </div>
    </form>

    <?php if ($pode['cadastrar_cliente']) { ?>
        <?php $this->load->view('clientes/partes/cadastro-rapido') ?>
    <?php } ?>

    <?php
    // HOM-16 §4: modal integrado ao salvamento. Aparece só na edição de OS que já tem
    // promessa registrada — é ali que a data prometida pode ser alterada. Abrir o
    // diálogo no carregamento só acontece quando o servidor pediu (recusa por trilha
    // incompleta ou conflito de vaga), nunca por iniciativa da view.
    if ($editando) {
        $this->load->view('os/partes/negociacao-promessa', [
            'os' => $os,
            'promessaVigente' => (string) ($promessa_vigente ?? ''),
            'valores' => $valores,
            'opcoes' => $opcoes_negociacao ?? [],
            'aberto' => ! empty($renegociacao_incompleta) || ! empty($conflito_disponibilidade) || ! empty($revisao_status_pendente),
            // HOM-16-R1: só a recusa da TRILHA reabre o diálogo para correção. Conflito
            // de agenda continua no calendário próprio (um clique resolve a vaga), e a
            // data recusada é a chave que impede o reenvio cego do mesmo POST.
            'recusada' => ! empty($renegociacao_incompleta),
            'mensagemServidor' => (string) ($negociacao_erro ?? ''),
            'dataRecusada' => (string) ($negociacao_data_recusada ?? ''),
            // Revisão consciente de etapa: quando o servidor recusou a transição por
            // falta de decisão, o modal reabre em MODO DE REVISÃO com o contexto real
            // (status anterior, novo status, promessa vigente, motivo sugerido).
            'revisaoAberta' => ! empty($revisao_status_pendente),
            'revisaoContexto' => is_array($revisao_status_contexto ?? null) ? $revisao_status_contexto : null,
        ]);
    }

    // Conflito de disponibilidade detectado no salvamento: o modal abre com o
    // calendário do mês e a sugestão do serviço. O POST continua nos campos (o
    // re-render comum do formulário já devolveu tudo), então escolher outra data é
    // a única coisa que muda antes do novo envio.
    $conflito = $conflito_disponibilidade ?? null;
    if (is_array($conflito) && ($conflito['data'] ?? '') !== '') {
        $this->load->view('os/partes/compromisso-conflito', [
            'id' => 'compromisso-conflito',
            'dataConflito' => (string) $conflito['data'],
            'mensagem' => (string) ($conflito['mensagem'] ?? ''),
            'motivo' => (string) ($conflito['motivo'] ?? ''),
            'feriado_nome' => $conflito['feriado_nome'] ?? null,
            'sugestao' => (string) ($conflito['sugestao'] ?? ''),
            'sugestaoComVaga' => (bool) ($conflito['sugestao_com_vaga'] ?? false),
            'urlCalendario' => (string) ($conflito['url_calendario'] ?? site_url('mapos/calendarioDisponibilidade')),
            'osId' => (int) ($os->idOs ?? 0),
            'aberto' => true,
        ]);
    }
    ?>
</div>
