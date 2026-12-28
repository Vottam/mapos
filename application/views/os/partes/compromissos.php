<?php
/**
 * Compromissos de prazo da OS (gestão de capacidade e qualidade).
 *
 * Fatos separados de propósito: a data prometida ao cliente (`data_comprometida`),
 * o cumprimento técnico (`data_efetiva` de uma linha cumprida com verificado=1) e a
 * retirada física (`os.dataEntrega`) nunca são fundidos num só campo. Renegociar
 * cria linha nova e preserva a anterior; nada aqui regrava uma promessa passada.
 *
 * @var array<string,mixed> $compromissos  saída de compromissosDaOsParaTela()
 * @var object              $os
 * @var array<string, bool> $pode
 */
if (empty($compromissos['disponivel'])) { ?>
    <?= component('alert', [
        'variant' => 'warning',
        'title' => 'Compromissos ainda não disponíveis',
        'message' => 'O banco precisa ser atualizado (Configurações > Atualizar banco de dados) para registrar prazos prometidos ao cliente.',
    ]) ?>
<?php return;
}

$linhas = (array) ($compromissos['linhas'] ?? []);
$transicoes = (array) ($compromissos['transicoes'] ?? []);
$negociacoes = (array) ($compromissos['negociacoes'] ?? []);
$vigente = $compromissos['vigente'] ?? null;
$hoje = (string) ($compromissos['hoje'] ?? '');
$editavel = ! empty($pode['editar']);
// HOM-21/22: quem pode editar a OS pode documentar a resposta do cliente. A identidade
// do movimento vem da própria linha do tempo, então os botões existem mesmo quando o
// payload embutido estiver incompleto (fragmento antigo em cache) — nesse caso o módulo
// consulta o endpoint de leitura.
$negociavel = $editavel;
// HOM-20: a situação comercial tem de ser legível SEM depender de cor. Cada situação
// própria ganha classe literal (o Tailwind só gera o que enxerga no código) e um
// prefixo textual; ausência de dado nunca é apresentada como acordo.
$classeSituacao = [
    'cliente_concordou' => 'bg-success-soft text-success-ink',
    'aguardando_confirmacao' => 'bg-warning-soft text-warning-ink',
    'cliente_nao_localizado' => 'bg-neutral-soft text-neutral-ink',
    'cliente_nao_concordou' => 'bg-danger-soft text-danger-ink',
    'sem_contato' => 'bg-neutral-soft text-neutral-ink',
];
$rotuloSituacaoCurto = [
    'cliente_concordou' => 'acordo registrado',
    'aguardando_confirmacao' => 'aguardando o cliente',
    'cliente_nao_localizado' => 'cliente não localizado',
    'cliente_nao_concordou' => 'cliente não concordou',
    'sem_contato' => 'ainda não contatado',
];
$situacaoVigente = static function (?array $negociacao) use ($rotuloSituacaoCurto, $classeSituacao): array {
    if ($negociacao === null) {
        return ['rotulo' => 'situação não registrada', 'classe' => 'bg-neutral-soft text-neutral-ink', 'desconhecida' => true];
    }
    $chave = (string) ($negociacao['situacao_atual'] ?? '');
    if ($chave === '') {
        return ['rotulo' => 'sem informação de contato registrada', 'classe' => 'bg-neutral-soft text-neutral-ink', 'desconhecida' => true];
    }

    return [
        'rotulo' => $rotuloSituacaoCurto[$chave] ?? str_replace('_', ' ', $chave),
        'classe' => $classeSituacao[$chave] ?? 'bg-neutral-soft text-neutral-ink',
        'desconhecida' => ! isset($rotuloSituacaoCurto[$chave]),
    ];
};
$negociacaoVigente = is_array($vigente) ? ($negociacoes[(int) ($vigente['id'] ?? 0)] ?? null) : null;
$estoSituacaoVigente = $situacaoVigente($negociacaoVigente);
// §7: pendências vivas para destacar a promessa que ainda espera resposta.
$pendencias = array_values(array_filter(
    $negociacoes,
    static fn (array $n): bool => ! empty($n['possui_pendencia'])
));
/** Projeção mínima e estável da negociação para o hidratar do diálogo (HOM-21). */
$paraDialogo = static function (?array $n): array {
    if ($n === null) {
        return [];
    }

    return [
        'id' => (int) ($n['id'] ?? 0),
        'os' => (int) ($n['os_id'] ?? 0),
        'etapa' => (string) ($n['etapa'] ?? ''),
        'estado' => (string) ($n['estado'] ?? ''),
        'anterior' => $n['promessa_anterior'] ?? null,
        'promessa' => $n['promessa_atual'] ?? null,
        'tipo' => $n['tipo_alteracao'] ?? null,
        'motivo' => $n['motivo'] ?? null,
        'justificativa' => $n['justificativa'] ?? null,
        'canal' => $n['canal'] ?? null,
        'canalOriginal' => $n['canal'] ?? null,
        'canalAtual' => $n['canal_atual'] ?? ($n['canal'] ?? null),
        'situacaoOriginal' => $n['situacao_original'] ?? null,
        'situacao' => $n['situacao_atual'] ?? null,
        'acordo' => $n['acordo_cliente'],
        'quando' => (string) ($n['criado_em'] ?? ''),
        'autor' => $n['autor'] ?? null,
        'urgencia' => (string) ($n['urgencia'] ?? ''),
        'vigente' => ! empty($n['vigente']),
        'substituida' => ! empty($n['substituida_por']),
        'substituidaPor' => $n['substituida_por'] ?? null,
        'legado' => ! empty($n['legado']),
        'atualizacoes' => array_map(static fn (array $a): array => [
            'id' => (int) ($a['id'] ?? 0),
            'evento' => (string) ($a['evento'] ?? ''),
            'quando' => (string) ($a['quando'] ?? ''),
            'canal' => $a['canal'] ?? null,
            'situacao' => $a['situacao'] ?? null,
            'texto' => $a['justificativa'] ?? null,
            'acordo' => $a['acordo_cliente'] ?? null,
            'autor' => $a['autor'] ?? null,
        ], (array) ($n['atualizacoes'] ?? [])),
    ];
};
$rotuloEtapa = ['diagnostico' => 'Diagnóstico', 'orcamento' => 'Orçamento', 'conserto' => 'Conserto', 'entrega' => 'Entrega'];
$rotuloEstado = ['ativo' => 'Vigente', 'cumprido' => 'Cumprido', 'renegociado' => 'Renegociado', 'cancelado' => 'Cancelado'];
// HOM-16 §4/§6: vocabulário fechado da negociação, o mesmo do serviço. A view só
// traduz rótulos; nunca decide regra.
$rotuloCanal = ['whatsapp' => 'WhatsApp', 'telefone' => 'Telefone', 'email' => 'E-mail', 'presencial' => 'Presencial', 'outro' => 'Outro'];
$rotuloSituacao = [
    'cliente_concordou' => 'cliente concordou',
    'aguardando_confirmacao' => 'aguardando confirmação do cliente',
    'cliente_nao_localizado' => 'cliente não localizado',
    'cliente_nao_concordou' => 'cliente não concordou',
    // HOM-16-R1: a situação que faltava. Sem ela, o operador era obrigado a declarar
    // um contato que não aconteceu só para liberar o formulário.
    'sem_contato' => 'contato ainda não realizado',
];
// Classes completas e literais: o Tailwind só gera utilitários que enxerga no
// código, então nada de montar "bg-" . $variante . "-soft" dinamicamente.
$pillClasse = [
    'info' => 'bg-info-soft text-info-ink',
    'success' => 'bg-success-soft text-success-ink',
    'warning' => 'bg-warning-soft text-warning-ink',
    'danger' => 'bg-danger-soft text-danger-ink',
    'neutral' => 'bg-neutral-soft text-neutral-ink',
    'roxo' => 'bg-roxo-soft text-roxo-ink',
];

// Data prometida em relação a hoje: atrasado e urgente podem coexistir (T18).
$situacao = static function (?string $prometida) use ($hoje): string {
    if ($prometida === null || $prometida === '') {
        return 'sem';
    }

    return $prometida < $hoje ? 'atrasado' : ($prometida === $hoje ? 'hoje' : 'futuro');
};
?>
<div class="flex flex-col gap-4">
    <?php if ($vigente !== null) { ?>
        <?php
        $prometidaVigente = (string) ($vigente['data_comprometida'] ?? '');
        $estadoVigente = $situacao($prometidaVigente !== '' ? $prometidaVigente : null);
        ?>
        <div class="rounded-xl border border-border bg-surface p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="flex items-center gap-1.5 text-label-md text-text">
                        <?= icon('calendar-days', ['class' => 'size-4 text-primary']) ?> Compromisso vigente
                    </h3>
                    <p class="mt-1 text-body-md text-text">
                        Prometido para <strong class="tabular-nums"><?= e(dataBr($prometidaVigente)) ?></strong>
                        <?php if ($estadoVigente === 'atrasado') { ?>
                            <span class="ml-1 rounded-full bg-danger-soft px-2 py-0.5 text-caption font-semibold text-danger-ink">vencido</span>
                        <?php } elseif ($estadoVigente === 'hoje') { ?>
                            <span class="ml-1 rounded-full bg-warning-soft px-2 py-0.5 text-caption font-semibold text-warning-ink">vence hoje</span>
                        <?php } ?>
                        <?php if ((string) ($vigente['urgencia'] ?? '') === 'urgente') { ?>
                            <span class="ml-1 rounded-full bg-roxo-soft px-2 py-0.5 text-caption font-semibold text-roxo-ink">urgente</span>
                        <?php } ?>
                        <?php if ((int) ($vigente['sobre_reserva'] ?? 0) === 1) { ?>
                            <span class="ml-1 rounded-full bg-warning-soft px-2 py-0.5 text-caption font-semibold text-warning-ink">acima da capacidade</span>
                        <?php } ?>
                    </p>
                    <p class="mt-1 text-caption text-muted">
                        Etapa: <?= e($rotuloEtapa[(string) ($vigente['etapa'] ?? '')] ?? (string) ($vigente['etapa'] ?? '—')) ?>
                        · registrada em <?= e(dataBr(substr((string) ($vigente['criado_em'] ?? ''), 0, 10))) ?>
                        <?php if (! empty($vigente['motivo'])) { ?>
                            · <?= e((string) $vigente['motivo']) ?>
                        <?php } ?>
                    </p>
                    <?php
                    // §7: a situação comercial da PROMESSA VIGENTE fica ao lado da data,
                    // para o operador não ter de caçar em outra tela. Ausência de registro
                    // é dita como ausência — nunca como acordo ("prazo acordado com o
                    // cliente" só aparece quando o cliente de fato concordou).
                    ?>
                    <p class="mt-1.5 flex flex-wrap items-center gap-1.5 text-caption">
                        <span class="rounded-full <?= e($estoSituacaoVigente['classe']) ?> px-2 py-0.5 font-semibold">
                            <?= e($estoSituacaoVigente['rotulo']) ?>
                        </span>
                        <?php if ($estoSituacaoVigente['desconhecida']) { ?>
                            <span class="text-muted">informação não registrada na época</span>
                        <?php } elseif ((string) ($negociacaoVigente['canal_atual'] ?? ($negociacaoVigente['canal'] ?? '')) !== ''
                            && isset($rotuloCanal[(string) ($negociacaoVigente['canal_atual'] ?? $negociacaoVigente['canal'])])) { ?>
                            <span class="text-muted">via <?= e($rotuloCanal[(string) ($negociacaoVigente['canal_atual'] ?? $negociacaoVigente['canal'])]) ?></span>
                        <?php } ?>
                        <?php if ($pendencias !== [] && empty($negociacaoVigente['vigente'] && $estoSituacaoVigente['rotulo'] === 'acordo registrado')) { ?>
                            <span class="text-muted">· <?= count($pendencias) ?> proposta(s) aguardando resposta</span>
                        <?php } ?>
                    </p>
                </div>
                <span class="rounded-full bg-neutral-soft px-2 py-1 text-caption font-medium text-neutral-ink">
                    <?= e($rotuloEstado[(string) ($vigente['estado'] ?? '')] ?? (string) ($vigente['estado'] ?? '')) ?>
                </span>
            </div>

            <?php if ($editavel) { ?>
                <details class="mt-3 rounded-lg border border-border bg-surface-subtle p-3" data-os-compromisso-form>
                    <summary class="cursor-pointer text-caption font-medium text-text">Renegociar prazo ou registrar tentativa de contato</summary>
                    <form method="post" action="<?= e(site_url('os/renegociarPrazo')) ?>" novalidate class="mt-3 flex flex-col gap-3" data-os-acao="renegociar" data-os-limpar>
                        <input type="hidden" name="os_id" value="<?= (int) $os->idOs ?>">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="flex flex-col gap-1 text-caption text-muted">Nova data prometida
                                <input type="date" name="data" required class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"
                                    data-compromisso-date value="">
                            </label>
                            <label class="flex flex-col gap-1 text-caption text-muted">Etapa atendida
                                <select name="etapa" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text">
                                    <?php foreach ($rotuloEtapa as $chave => $rotulo) { ?>
                                        <option value="<?= e($chave) ?>" <?= $chave === (string) ($vigente['etapa'] ?? '') ? 'selected' : '' ?>><?= e($rotulo) ?></option>
                                    <?php } ?>
                                </select>
                            </label>
                        </div>
                        <label class="flex flex-col gap-1 text-caption text-muted">Motivo da renegociação
                            <textarea name="motivo" rows="2" required maxlength="255" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"
                                placeholder="Ex.: aguardando peça; complexidade técnica; pedido do cliente"></textarea>
                        </label>
                        <?php
                        // HOM-16-R1: a situação real do contato é obrigatória e o aceite
                        // é uma das cinco opções — não condição para salvar.
                        ?>
                        <fieldset class="flex flex-col gap-1 text-caption text-muted">
                            <legend class="mb-1">Situação real do contato com o cliente</legend>
                            <?php foreach ($rotuloSituacao as $chave => $rotulo) { ?>
                                <label class="flex items-start gap-2 text-body-md text-text">
                                    <input type="radio" name="situacao" value="<?= e($chave) ?>" class="mt-0.5 size-4 accent-primary" required>
                                    <span><?= e($rotulo) ?></span>
                                </label>
                            <?php } ?>
                        </fieldset>
                        <label class="flex items-start gap-2 text-caption text-text">
                            <input type="checkbox" name="acordo_cliente" value="1" class="mt-0.5 size-4 rounded border-border">
                            <span>
                                Concordância do cliente registrada pelo operador.
                                <span class="block text-caption text-muted mt-0.5">
                                    Marque apenas se o cliente de fato concordou. Sem marcá-la a data operacional é salva
                                    mesmo assim, e o ciclo continua avaliado pela promessa anterior no radar.
                                </span>
                            </span>
                        </label>
                        <p class="text-caption text-muted" role="status" aria-live="polite" data-compromisso-aviso></p>
                        <div class="flex flex-wrap gap-2">
                            <?= component('button', ['label' => 'Registrar renegociação', 'icon' => 'calendar-days', 'type' => 'submit', 'size' => 'sm']) ?>
                        </div>
                    </form>
                    <form method="post" action="<?= e(site_url('os/corrigirCompromisso')) ?>" novalidate class="mt-3 flex flex-col gap-3 border-t border-border pt-3" data-os-acao="correcao" data-os-limpar>
                        <input type="hidden" name="os_id" value="<?= (int) $os->idOs ?>">
                        <h4 class="text-caption font-medium text-text">Corrigir registro prometido errado (correção administrativa)</h4>
                        <label class="flex flex-col gap-1 text-caption text-muted">Data correta
                            <input type="date" name="data" required class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text" data-compromisso-date>
                        </label>
                        <label class="flex flex-col gap-1 text-caption text-muted">Justificativa do erro
                            <textarea name="motivo" rows="2" required maxlength="255" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"
                                placeholder="Ex.: data digitada errada ao cadastrar; compromisso criado na OS certa"></textarea>
                        </label>
                        <p class="text-caption text-warning-ink">Esta correção NÃO declara concordância do cliente e não conta como renegociação tempestiva. O registro anterior fica no histórico.</p>
                        <?= component('button', ['label' => 'Registrar correção', 'icon' => 'pencil', 'type' => 'submit', 'size' => 'sm', 'variant' => 'outline']) ?>
                    </form>
                    <form method="post" action="<?= e(site_url('os/registrarTentativaContato')) ?>" novalidate class="mt-3 flex flex-col gap-3 border-t border-border pt-3" data-os-acao="tentativa" data-os-limpar>
                        <input type="hidden" name="os_id" value="<?= (int) $os->idOs ?>">
                        <label class="flex flex-col gap-1 text-caption text-muted">Tentativa de contato (não muda o prazo)
                            <textarea name="observacoes" rows="2" maxlength="255" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"
                                placeholder="Ex.: ligado três vezes, sem resposta"></textarea>
                        </label>
                        <label class="flex flex-col gap-1 text-caption text-muted">Canal da tentativa
                            <select name="canal" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text">
                                <option value="">Informe o canal</option>
                                <?php foreach ($rotuloCanal as $chave => $rotulo) { ?>
                                    <option value="<?= e($chave) ?>"><?= e($rotulo) ?></option>
                                <?php } ?>
                            </select>
                        </label>
                        <?= component('button', ['label' => 'Registrar tentativa', 'icon' => 'message-circle', 'type' => 'submit', 'size' => 'sm', 'variant' => 'outline']) ?>
                        <p class="text-caption text-muted">Registrar tentativa preserva a promessa original e o atraso continua refletido nos indicadores.</p>
                    </form>
                    <?php
                    // HOM-16-R1 §6: a resposta do cliente pode chegar DEPOIS de a data
                    // operacional já ter sido movida. Este formulário fecha a lacuna:
                    // registra o aceite (ou a recusa) com a data/hora REAIS do registro,
                    // sem exigir nova alteração de prazo e sem retroatividade.
                    ?>
                    <form method="post" action="<?= e(site_url('os/confirmarNegociacao')) ?>" novalidate class="mt-3 flex flex-col gap-3 border-t border-border pt-3" data-os-acao="confirmacao" data-os-limpar>
                        <input type="hidden" name="os_id" value="<?= (int) $os->idOs ?>">
                        <h4 class="text-caption font-medium text-text">Registrar a resposta do cliente (sem mudar o prazo)</h4>
                        <fieldset class="flex flex-col gap-1 text-caption text-muted">
                            <legend class="mb-1">O que o cliente respondeu</legend>
                            <?php foreach ($rotuloSituacao as $chave => $rotulo) { ?>
                                <label class="flex items-start gap-2 text-body-md text-text">
                                    <input type="radio" name="situacao" value="<?= e($chave) ?>" class="mt-0.5 size-4 accent-primary" required>
                                    <span><?= e($rotulo) ?></span>
                                </label>
                            <?php } ?>
                        </fieldset>
                        <label class="flex flex-col gap-1 text-caption text-muted">Descrição da resposta
                            <textarea name="observacoes" rows="2" maxlength="500" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"
                                placeholder="Ex.: cliente respondeu hoje à tarde confirmando o novo prazo"></textarea>
                        </label>
                        <label class="flex flex-col gap-1 text-caption text-muted">Canal da resposta
                            <select name="canal" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text">
                                <option value="">Informe o canal</option>
                                <?php foreach ($rotuloCanal as $chave => $rotulo) { ?>
                                    <option value="<?= e($chave) ?>"><?= e($rotulo) ?></option>
                                <?php } ?>
                            </select>
                        </label>
                        <label class="flex items-start gap-2 text-caption text-text">
                            <input type="checkbox" name="acordo_cliente" value="1" class="mt-0.5 size-4 rounded border-border">
                            <span>Cliente concordou com o prazo vigente
                                <span class="block text-caption text-muted mt-0.5">
                                    Só esta marca transforma o ciclo em acordo registrado. A data prometida não é alterada
                                    e o horário gravado é o deste registro, nunca o da alteração anterior.
                                </span>
                            </span>
                        </label>
                        <?= component('button', ['label' => 'Registrar resposta', 'icon' => 'check', 'type' => 'submit', 'size' => 'sm', 'variant' => 'outline']) ?>
                    </form>
                    <?php
                    // §6: ocorrência operacional entra na mesma linha do tempo, sem
                    // tocar a promessa — reaproveita a trilha de histórico existente.
                    ?>
                    <form method="post" action="<?= e(site_url('os/registrarOcorrecao')) ?>" novalidate class="mt-3 flex flex-col gap-3 border-t border-border pt-3" data-os-acao="ocorrecao" data-os-limpar>
                        <input type="hidden" name="os_id" value="<?= (int) $os->idOs ?>">
                        <label class="flex flex-col gap-1 text-caption text-muted">Ocorrência do atendimento (não muda o prazo)
                            <textarea name="observacoes" rows="2" maxlength="500" class="rounded-md border border-border bg-surface px-2 py-1.5 text-body-md text-text"
                                placeholder="Ex.: equipamento devolvido ao cliente para teste; peça chega segunda-feira"></textarea>
                        </label>
                        <?= component('button', ['label' => 'Registrar ocorrência', 'icon' => 'pencil', 'type' => 'submit', 'size' => 'sm', 'variant' => 'outline']) ?>
                        <p class="text-caption text-muted">Fica no histórico como nota interna e não altera promessa, vaga nem indicador.</p>
                    </form>
                </details>
            <?php } ?>
        </div>
    <?php } else { ?>
        <?= component('empty-state', [
            'title' => 'Sem compromisso vigente',
            'message' => 'Nenhuma data prometida em aberto para esta OS. Ao salvar a OS com a data prometida, o compromisso passa a ser registrado e medido.',
            'icon' => 'calendar-days',
        ]) ?>
    <?php } ?>

    <?php if ($linhas !== []) { ?>
        <section aria-labelledby="titulo-historico-compromissos">
            <h3 id="titulo-historico-compromissos" class="flex items-center gap-1.5 text-label-md text-text">
                <?= icon('history', ['class' => 'size-4 text-muted']) ?> Histórico de compromissos
            </h3>
            <ol class="mt-2 flex flex-col divide-y divide-border rounded-xl border border-border bg-surface" aria-label="Compromissos da OS, do mais antigo ao mais recente">
                <?php foreach (array_reverse($linhas) as $linha) {
                    $prometida = (string) ($linha['data_comprometida'] ?? '');
                    $estado = (string) ($linha['estado'] ?? '');
                    $efetiva = $linha['data_efetiva'] ?? null;
                    $variante = $estado === 'ativo' ? 'info' : ($estado === 'cumprido' ? 'success' : ($estado === 'renegociado' ? 'warning' : 'neutral'));
                    $classificacao = null;
                    if ($estado === 'cumprido' && $efetiva !== null) {
                        // a classificação vem do MESMO serviço/função pura canônica;
                        // a view nunca reimplementa a regra de antecipado/em dia/atrasado
                        $classificacao = ! empty($compromissos['servico'])
                            ? $compromissos['servico']->classificarCumprimento($prometida, (string) $efetiva)
                            : (class_exists('Os_compromisso_prazo') ? Os_compromisso_prazo::classificarCumprimento($prometida, (string) $efetiva) : null);
                    }
                    $rotulosClass = ['adiantado' => 'antecipado', 'em_dia' => 'na data prometida', 'atrasado' => 'com atraso'];
                ?>
                    <li class="flex flex-wrap items-start justify-between gap-3 p-3">
                        <div class="min-w-0">
                            <p class="text-body-md text-text">
                                Prometido <strong class="tabular-nums"><?= e(dataBr($prometida)) ?></strong>
                                <?php if ($estado === 'cumprido') { ?>
                                    <?php if ($efetiva !== null) { ?>
                                        · cumprido em <span class="tabular-nums"><?= e(dataBr((string) $efetiva)) ?></span>
                                        <?php if ($classificacao !== null) { ?>
                                            <span class="ml-1 rounded-full <?= e($classificacao === 'atrasado' ? 'bg-warning-soft text-warning-ink' : 'bg-success-soft text-success-ink') ?> px-2 py-0.5 text-caption font-semibold"><?= e($rotulosClass[$classificacao] ?? $classificacao) ?></span>
                                        <?php } ?>
                                    <?php } else { ?>
                                        · encerrado sem data técnica registrada
                                    <?php } ?>
                                <?php } elseif ($estado === 'renegociado') { ?>
                                    · substituído por nova promessa
                                <?php } elseif ($estado === 'cancelado') { ?>
                                    · cancelado
                                <?php } ?>
                            </p>
                            <?php if (! empty($linha['motivo'])) { ?>
                                <p class="mt-0.5 text-caption text-muted"><?= e((string) $linha['motivo']) ?></p>
                            <?php } ?>
                            <?php if ($estado === 'cumprido' && (int) ($linha['verificado'] ?? 0) === 0) { ?>
                                <p class="mt-0.5 flex items-center gap-1 text-caption text-warning-ink">
                                    <?= icon('triangle-alert', ['class' => 'size-3.5']) ?> Sem evidência da data técnica: fora dos indicadores de qualidade.
                                </p>
                            <?php } ?>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <span class="rounded-full <?= e($pillClasse[$variante] ?? $pillClasse['neutral']) ?> px-2 py-0.5 text-caption font-semibold"><?= e($rotuloEstado[$estado] ?? $estado) ?></span>
                            <?php if ((string) ($linha['urgencia'] ?? '') === 'urgente') { ?>
                                <span class="text-caption font-medium text-roxo-ink">urgente</span>
                            <?php } ?>
                            <?php if ($linha['acordo_cliente'] !== null) { ?>
                                <span class="text-caption text-muted"><?= (int) $linha['acordo_cliente'] === 1 ? 'concordância declarada pelo operador' : 'sem concordância registrada' ?></span>
                            <?php } ?>
                        </div>
                    </li>
                <?php } ?>
            </ol>
        </section>
    <?php } ?>

    <?php
    // Eventos de finalização técnica (migration 20261221130000): "quando o
    // equipamento ficou pronto" é fato próprio, com data e hora, e sobrevive a
    // reabertura. A retirada física continua sendo `os.dataEntrega`, listada à
    // parte — as duas datas permanecem consultáveis sem se confundirem.
    $finalizacoes = (array) ($compromissos['finalizacoes'] ?? []);
    if ($finalizacoes !== []) { ?>
        <section aria-labelledby="titulo-finalizacoes">
            <h3 id="titulo-finalizacoes" class="flex items-center gap-1.5 text-label-md text-text">
                <?= icon('wrench', ['class' => 'size-4 text-muted']) ?> Finalizações técnicas
            </h3>
            <ol class="mt-2 flex flex-col divide-y divide-border rounded-xl border border-border bg-surface" aria-label="Finalizações técnicas da OS, da mais antiga à mais recente">
                <?php foreach ($finalizacoes as $i => $evento) {
                    $quando = (string) ($evento['finalizado_em'] ?? '');
                    $aberta = ($evento['encerrado_em'] ?? null) === null;
                ?>
                    <li class="flex flex-wrap items-start justify-between gap-3 p-3">
                        <div class="min-w-0">
                            <p class="text-body-md text-text tabular-nums">
                                <?= $quando !== '' ? e(date('d/m/Y', strtotime($quando)) . ' às ' . date('H:i', strtotime($quando))) : '—' ?>
                                <?php if (! $aberta) { ?>
                                    <span class="ml-1 rounded-full bg-neutral-soft px-2 py-0.5 text-caption font-semibold text-neutral-ink">ciclo encerrado por reabertura</span>
                                <?php } ?>
                            </p>
                            <?php if (! empty($evento['motivo'])) { ?>
                                <p class="mt-0.5 text-caption text-muted"><?= e((string) $evento['motivo']) ?></p>
                            <?php } ?>
                            <p class="mt-0.5 text-caption text-muted">
                                <?= e(str_replace('_', ' ', (string) ($evento['origem'] ?? 'status'))) ?>
                                <?php if (! empty($evento['status_anterior'])) { ?>
                                    · status anterior: <?= e((string) $evento['status_anterior']) ?>
                                <?php } ?>
                            </p>
                        </div>
                        <span class="rounded-full <?= $aberta ? 'bg-success-soft text-success-ink' : 'bg-neutral-soft text-neutral-ink' ?> px-2 py-0.5 text-caption font-semibold">
                            <?= $aberta ? ('equipamento pronto' . (($os->dataEntrega ?? null) === null ? ' — aguardando retirada' : ' — retirado')) : 'ciclo anterior' ?>
                        </span>
                    </li>
                <?php } ?>
            </ol>
            <?php if (($os->dataEntrega ?? null) !== null) { ?>
                <p class="mt-2 text-caption text-muted">Retirada física em <?= e(dataBr((string) $os->dataEntrega)) ?> — data independente da finalização técnica.</p>
            <?php } elseif (! empty($finalizacoes)) { ?>
                <p class="mt-2 text-caption text-info-ink">Aguardando retirada física do equipamento finalizado.</p>
            <?php } ?>
        </section>
    <?php } ?>

    <?php
    // HOM-16 §6 — linha do tempo do atendimento. Os eventos vêm prontos do serviço
    // (`linhaDoTempo`), que só junta fatos já registrados: nada é montado nem
    // deduzido aqui. Quando o serviço ainda não devolve a linha do tempo (degradação
    // de versão), a trilha antiga de transições continua aparecendo.
    $eventos = (array) ($compromissos['linha_do_tempo'] ?? []);
    if ($eventos !== []) { ?>
        <section aria-labelledby="titulo-linha-tempo">
            <h3 id="titulo-linha-tempo" class="flex items-center gap-1.5 text-label-md text-text">
                <?= icon('shield-check', ['class' => 'size-4 text-muted']) ?> Linha do tempo do atendimento
            </h3>
            <p class="mt-1 text-caption text-muted">
                Eventos reais registrados nesta OS, do mais antigo ao mais recente.
                Notas internas, dados administrativos e eventos importados são marcados —
                só o que é comunicável ao cliente aparece sem ressalva (a visão do cliente ainda não existe).
            </p>
            <ol class="mt-3 flex flex-col gap-0" aria-label="Linha do tempo, do primeiro ao último evento">
                <?php foreach ($eventos as $evento) {
                    $quando = (string) ($evento['quando'] ?? '');
                    $hora = $quando !== '' && strlen($quando) >= 16 ? date('H:i', strtotime($quando)) : '';
                    $mostrado = $quando !== '' ? date('d/m/Y', strtotime($quando)) . ($hora !== '' ? ' às ' . $hora : '') : 'sem data registrada';
                    $escopo = (string) ($evento['escopo'] ?? 'interno');
                    $importado = (string) ($evento['origem'] ?? '') === 'importado';
                    $neg = is_array($evento['negociacao'] ?? null) ? $evento['negociacao'] : null;
                    $classeEvento = [
                        'entrada' => 'border-info-ink/40 bg-info-soft text-info-ink',
                        'promessa' => 'border-info-ink/40 bg-info-soft text-info-ink',
                        'cumprido' => 'border-success-ink/40 bg-success-soft text-success-ink',
                        'finalizacao_tecnica' => 'border-azulescuro-ink/40 bg-azulescuro-soft text-azulescuro-ink',
                        'entrega_fisica' => 'border-success-ink/40 bg-success-soft text-success-ink',
                        'renegociado' => 'border-warning-ink/40 bg-warning-soft text-warning-ink',
                        'tentativa_contato' => 'border-warning-ink/40 bg-warning-soft text-warning-ink',
                        'confirmacao_cliente' => 'border-success-ink/40 bg-success-soft text-success-ink',
                        'recusa_cliente' => 'border-danger-ink/40 bg-danger-soft text-danger-ink',
                        'correcao_de_fato' => 'border-neutral-ink/40 bg-neutral-soft text-neutral-ink',
                        'cancelado' => 'border-danger-ink/40 bg-danger-soft text-danger-ink',
                        'sem_conserto' => 'border-danger-ink/40 bg-danger-soft text-danger-ink',
                    ];
                    $cor = $classeEvento[(string) ($evento['tipo'] ?? '')] ?? 'border-border bg-surface-subtle text-muted';
                    $estoNeg = $neg !== null ? $situacaoVigente($neg) : null;
                    $negociacaoId = $neg !== null ? (int) ($neg['id'] ?? 0) : 0;
                    $promessaDe = (string) ($neg['promessa_atual'] ?? '');
                    $anteriorDe = (string) ($neg['promessa_anterior'] ?? '');
                ?>
                    <li class="relative flex gap-3 pb-3 pl-4 last:pb-0" data-os-evento="<?= e((string) ($evento['tipo'] ?? '')) ?>"
                        <?php if ($negociacaoId > 0) { ?>data-os-negociacao="<?= $negociacaoId ?>"<?php } ?>>
                        <span class="absolute left-0 top-1.5 size-2.5 rounded-full border <?= e($cor) ?>" aria-hidden="true"></span>
                        <span class="absolute left-[4px] top-5 bottom-0 w-px bg-border" aria-hidden="true"></span>
                        <div class="min-w-0 flex-1 <?= $neg !== null && ! empty($neg['substituida_por']) && empty($neg['vigente']) ? 'opacity-60' : '' ?>">
                            <p class="text-body-md text-text">
                                <span class="tabular-nums text-caption text-muted"><?= e($mostrado) ?></span>
                                · <?= e((string) ($evento['rotulo'] ?? '')) ?>
                                <?php if (! empty($evento['detalhe'])) { ?>
                                    <span class="block text-caption text-muted"><?= e((string) $evento['detalhe']) ?></span>
                                <?php } ?>
                            </p>
                            <?php if ($neg !== null) { ?>
                                <?php
                                // HOM-20: o movimento em si, compacto e inteligível: o que
                                // mudou, por quê, o que foi dito ao cliente e em que situação
                                // está. Vem todo do registro — nada é deduzido.
                                ?>
                                <div class="mt-1 flex flex-col gap-1 rounded-lg border border-border bg-surface-subtle p-2">
                                    <?php if ($anteriorDe !== '' && $promessaDe !== '' && $anteriorDe !== $promessaDe) { ?>
                                        <p class="text-caption text-text">
                                            <span class="text-muted">Prazo:</span>
                                            <span class="tabular-nums"><?= e(dataBr($anteriorDe)) ?></span>
                                            → <strong class="tabular-nums"><?= e(dataBr($promessaDe)) ?></strong>
                                            <?php if (! empty($neg['vigente'])) { ?>
                                                <span class="ml-1 rounded-full bg-info-soft px-1.5 py-0.5 text-caption font-semibold text-info-ink">promessa vigente</span>
                                            <?php } elseif (! empty($neg['substituida_por'])) { ?>
                                                <span class="ml-1 rounded-full bg-neutral-soft px-1.5 py-0.5 text-caption font-medium text-neutral-ink">superada por nova proposta</span>
                                            <?php } ?>
                                        </p>
                                    <?php } ?>
                                    <?php if (! empty($neg['justificativa'])) { ?>
                                        <p class="text-caption text-text">
                                            <span class="text-muted">Justificativa:</span> "<?= e((string) $neg['justificativa']) ?>"
                                        </p>
                                    <?php } ?>
                                    <p class="flex flex-wrap items-center gap-1 text-caption">
                                        <?php if ($estoNeg !== null) { ?>
                                            <span class="rounded-full <?= e($estoNeg['classe']) ?> px-2 py-0.5 font-semibold"><?= e($estoNeg['rotulo']) ?></span>
                                        <?php } ?>
                                        <?php
                                        $canalLinha = (string) ($neg['canal_atual'] ?? ($neg['canal'] ?? ''));
                                        if ($canalLinha !== '' && isset($rotuloCanal[$canalLinha])) { ?>
                                            <span class="text-muted">· canal: <?= e($rotuloCanal[$canalLinha]) ?></span>
                                        <?php } elseif ($canalLinha !== '') { ?>
                                            <span class="text-muted">· canal: <?= e(str_replace('_', ' ', $canalLinha)) ?></span>
                                        <?php } ?>
                                        <?php if ((string) ($neg['urgencia'] ?? '') === 'urgente') { ?>
                                            <span class="text-roxo-ink font-medium">· urgente</span>
                                        <?php } ?>
                                        <?php if (! empty($neg['legado'])) { ?>
                                            <span class="text-muted">· dado histórico não registrado na época</span>
                                        <?php } ?>
                                    </p>
                                    <?php $historicoAtualizacoes = (array) ($neg['atualizacoes'] ?? []); ?>
                                    <?php if ($historicoAtualizacoes !== []) { ?>
                                        <?php
                                        // HOM-20/22: as atualizações posteriores aparecem DENTRO
                                        // do movimento a que pertencem, pela hora real do registro —
                                        // nunca retroagidas à data da primeira alteração.
                                        $rotuloEvento = [
                                            'confirmacao_cliente' => 'cliente confirmou',
                                            'recusa_cliente' => 'cliente recusou',
                                            'tentativa_contato' => 'nova tentativa de contato',
                                            'correcao_de_fato' => 'informação corrigida',
                                            'ocorrecao' => 'ocorrência',
                                            'urgencia' => 'urgência ajustada',
                                            'sem_conserto' => 'resposta: sem conserto',
                                        ];
                                        ?>
                                        <ul class="flex flex-col gap-0.5 text-caption text-muted" aria-label="Atualizações desta negociação">
                                            <?php foreach ($historicoAtualizacoes as $item) {
                                                $quandoItem = (string) ($item['quando'] ?? '');
                                                $mostraItem = $quandoItem !== ''
                                                    ? date('d/m/Y', strtotime($quandoItem)) . ' ' . date('H:i', strtotime($quandoItem))
                                                    : 'sem hora registrada';
                                            ?>
                                                <li class="flex flex-wrap items-baseline gap-1">
                                                    <span class="tabular-nums"><?= e($mostraItem) ?></span>
                                                    <span>· <?= e($rotuloEvento[(string) ($item['evento'] ?? '')] ?? str_replace('_', ' ', (string) ($item['evento'] ?? ''))) ?></span>
                                                    <?php if (! empty($item['canal']) && isset($rotuloCanal[(string) $item['canal']])) { ?>
                                                        <span>via <?= e($rotuloCanal[(string) $item['canal']]) ?></span>
                                                    <?php } ?>
                                                    <?php if (! empty($item['autor'])) { ?>
                                                        <span>· <?= e((string) $item['autor']) ?></span>
                                                    <?php } ?>
                                                    <?php if ((string) ($item['evento'] ?? '') === Os_compromisso_service::EVENTO_PROPOSTA_PENDENTE && ! empty($item['data_nova'])) { ?>
                                                        <span class="w-full text-warning-ink">proposta de <?= e(dataBr((string) $item['data_nova'])) ?> — não é promessa confirmada</span>
                                                    <?php } ?>
                                                    <?php if (! empty($item['justificativa'])) { ?>
                                                        <span class="w-full text-text">"<?= e((string) $item['justificativa']) ?>"</span>
                                                    <?php } ?>
                                                </li>
                                            <?php } ?>
                                        </ul>
                                    <?php } ?>
                                    <?php if ($negociavel && $negociacaoId > 0) { ?>
                                        <div class="flex flex-wrap gap-1.5 pt-0.5">
                                            <?= component('button', [
                                                'label' => 'Ver detalhes', 'icon' => 'eye', 'variant' => 'ghost', 'size' => 'sm',
                                                'attrs' => ['data-os-ver-negociacao' => (string) $negociacaoId],
                                            ]) ?>
                                            <?= component('button', [
                                                'label' => 'Atualizar negociação', 'icon' => 'pencil', 'variant' => 'outline', 'size' => 'sm',
                                                'attrs' => ['data-os-atualizar-negociacao' => (string) $negociacaoId],
                                            ]) ?>
                                        </div>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                            <p class="mt-0.5 flex flex-wrap items-center gap-1 text-caption text-muted">
                                <?php if (! empty($evento['autor'])) { ?>
                                    <span>por <?= e((string) $evento['autor']) ?></span>
                                <?php } ?>
                                <?php if ($neg === null && ! empty($evento['canal']) && isset($rotuloCanal[(string) $evento['canal']])) { ?>
                                    <span>· via <?= e($rotuloCanal[(string) $evento['canal']]) ?></span>
                                <?php } ?>
                                <?php if ($neg === null && ! empty($evento['situacao']) && isset($rotuloSituacao[(string) $evento['situacao']])) { ?>
                                    <span>· <?= e($rotuloSituacao[(string) $evento['situacao']]) ?></span>
                                <?php } ?>
                                <?php if ($neg === null && ! empty($evento['justificativa'])) { ?>
                                    <span class="block text-caption text-muted">"<?= e((string) $evento['justificativa']) ?>"</span>
                                <?php } ?>
                                <?php if ($importado) { ?>
                                    <span class="ml-1 rounded-full bg-neutral-soft px-2 py-0.5 text-caption font-medium text-neutral-ink">registro importado</span>
                                <?php } ?>
                                <?php if ($escopo === 'interno') { ?>
                                    <span class="ml-1 rounded-full bg-neutral-soft px-2 py-0.5 text-caption font-medium text-neutral-ink" title="Não comunicável ao cliente">nota interna</span>
                                <?php } ?>
                            </p>
                        </div>
                    </li>
                <?php } ?>
            </ol>
            <?php if ($negociavel) { ?>
                <?= page_data('dados-negociacoes-' . (int) $os->idOs, array_map($paraDialogo, $negociacoes)) ?>
                <?php $this->load->view('os/partes/negociacao-detalhes', [
                    'os' => $os,
                    'negociacoes' => $negociacoes,
                    'opcoes' => $opcoes_negociacao ?? [],
                ]); ?>
            <?php } ?>
        </section>
    <?php } elseif ($transicoes !== []) { ?>
        <section aria-labelledby="titulo-transicoes-compromisso">
            <h3 id="titulo-transicoes-compromisso" class="flex items-center gap-1.5 text-label-md text-text">
                <?= icon('shield-check', ['class' => 'size-4 text-muted']) ?> Trilha de alterações
            </h3>
            <ul class="mt-2 flex flex-col gap-1 text-caption text-muted" aria-label="Transições de compromisso, da mais recente à mais antiga">
                <?php foreach (array_reverse($transicoes) as $transicao) { ?>
                    <li>
                        <?= e(date('d/m/Y H:i', strtotime((string) ($transicao['criado_em'] ?? 'now')))) ?>
                        · <?= e((string) ($transicao['autor'] ?? 'usuário removido')) ?>
                        · <?= e(str_replace('_', ' ', (string) ($transicao['evento'] ?? ''))) ?>
                        <?php if (! empty($transicao['motivo'])) { ?>
                            · <?= e((string) $transicao['motivo']) ?>
                        <?php } ?>
                    </li>
                <?php } ?>
            </ul>
        </section>
    <?php } ?>
</div>
