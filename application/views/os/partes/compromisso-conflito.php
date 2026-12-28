<?php
/**
 * Modal de conflito de disponibilidade (#compromisso-conflito).
 *
 * Aberto quando a vaga escolhida se esgotou durante o preenchimento, ou quando o
 * dia deixou de ser útil (feriado cadastrado depois). A reserva só acontece no
 * salvamento, então o conflito é sempre apresentado ANTES de gravar, e o
 * formulário continua com todos os dados já digitados — nada é reescrito aqui.
 *
 * Regras que este componente representa (e não decide):
 * - nenhuma data é trocada silenciosamente: o calendário abre no mês da promessa
 *   conflitada e o operador é quem escolhe;
 * - a próxima data disponível vem do MESMO serviço (`sugerirData`), indicada como
 *   sugestão, nunca aplicada sozinha;
 * - o texto nunca é só cor: cada dia tem rótulo (vagas, esgotado, feriado);
 * - fechar sem confirmar devolve o foco ao formulário com os dados intactos.
 *
 * O corpo do calendário é preenchido pelo módulo os/compromisso-conflito a
 * partir de `mapos/calendarioDisponibilidade`; sem JS o modal continua útil,
 * mostrando o conflito e a sugestão calculada no servidor.
 *
 * @var string      $id            id do dialog
 * @var string      $dataConflito  data ISO recusadas (AAAA-MM-DD)
 * @var string      $mensagem      mensagem vinda do serviço
 * @var string|null $sugestao      data ISO sugerida pelo serviço
 * @var bool        $sugestaoComVaga
 * @var string      $urlCalendario rota de leitura do mês
 * @var int         $osId          0 em criação
 * @var bool        $aberto        abre ao carregar (rejeição no POST do formulário)
 * @var string      $motivo        codigo do serviço (sem_capacidade|dia_feriado|...)
 */
$id = (string) ($id ?? 'compromisso-conflito');
$dataConflito = (string) ($dataConflito ?? '');
$dataBr = static function (string $iso): string {
    $p = preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) === 1 ? $m : null;

    return $p !== null ? $p[3] . '/' . $p[2] . '/' . $p[1] : $iso;
};
$br = $dataBr($dataConflito);
$motivo = (string) ($motivo ?? '');

/**
 * Causa → título e rótulo. Contrato §10 da homologação: "as vagas foram
 * preenchidas" só pode aparecer quando a causa É capacidade esgotada. O
 * screenshot do proprietário mostrava exatamente essa frase para uma data
 * passada, porque existiam apenas dois títulos possíveis.
 */
$causas = [
    'data_passada' => [
        'titulo' => 'A data informada está no passado',
        'rotulo' => 'no passado',
        'texto' => sprintf('A data prometida não pode estar no passado: o dia %s já passou, e urgência não autoriza prometer um dia que já passou. Escolha hoje ou uma data futura para continuar.', $br),
    ],
    'sem_capacidade' => [
        'titulo' => 'As vagas deste dia foram preenchidas',
        'rotulo' => 'sem vaga',
        'texto' => sprintf('As vagas para o dia %s foram preenchidas. Por favor, selecione outra data para continuar.', $br),
    ],
    'dia_feriado' => [
        'titulo' => 'A data escolhida é feriado',
        'rotulo' => 'feriado',
        'texto' => sprintf('O dia %s é feriado no calendário da empresa%s. Escolha outro dia útil ou assuma a OS como urgente.', $br, ! empty($feriado_nome) ? ' — ' . trim((string) $feriado_nome) : ''),
    ],
    'dia_fechado' => [
        'titulo' => 'A oficina não terá funcionamento nesta data',
        'rotulo' => 'fechamento',
        'texto' => sprintf('O dia %s tem fechamento cadastrado%s. Escolha outro dia ou assuma a OS como urgente.', $br, ! empty($feriado_nome) ? ' (' . trim((string) $feriado_nome) . ')' : ''),
    ],
    'dia_folga' => [
        'titulo' => 'A data escolhida é folga da empresa',
        'rotulo' => 'folga',
        'texto' => sprintf('O dia %s é folga declarada da empresa. Escolha outro dia útil ou assuma a OS como urgente.', $br),
    ],
    'urgencia_necessaria' => [
        'titulo' => 'Esta data exige serviço urgente',
        'rotulo' => 'só com urgência',
        'texto' => sprintf('O dia %s está disponível somente para serviços urgentes. Marque urgência no formulário para prometer esta data, ou escolha um dia futuro.', $br),
    ],
    'dia_nao_util' => [
        'titulo' => 'O dia escolhido deixou de ser operacional',
        'rotulo' => 'dia indisponível',
        'texto' => sprintf('O dia %s não é um dia útil no calendário da empresa. Escolha outra data para continuar.', $br),
    ],
    'cobertura_insuficiente' => [
        'titulo' => 'Calendário ainda não preparado para esta data',
        'rotulo' => 'sem calendário',
        'texto' => sprintf('A capacidade do dia %s não está configurada, então o MapOS não pode prometer essa data. Revise Configurações > Ordens de serviço.', $br),
    ],
];
$causa = $causas[$motivo] ?? $causas['sem_capacidade'];
$titulo = $causa['titulo'];
// Preservação de dados só é afirmada quando o fluxo de fato preserva: este modal é
// aberto por re-render do próprio POST, sem limpar campo algum. A frase continua
// correta aqui; o que mudou é que ela não é mais dita para uma data passada, cujo
// motivo é outro.
$textoPrincipal = $causa['texto'] . ' Todos os dados preenchidos foram preservados.';
$mesInicial = strlen($dataConflito) >= 7 ? substr($dataConflito, 0, 7) : date('Y-m');

$corpo = new HtmlSeguro(
    '<div class="flex flex-col gap-3" data-module="os/compromisso-conflito"'
    . ' data-os-conflito'
    . ' data-conflito-url="' . e($urlCalendario ?? '') . '"'
    . ' data-conflito-mes="' . e($mesInicial) . '"'
    . ' data-conflito-os="' . e((string) (int) ($osId ?? 0)) . '"'
    . ' data-conflito-data="' . e($dataConflito) . '"'
    . ' data-conflito-sugestao="' . e((string) ($sugestao ?? '')) . '"'
    . '>'
    . '<p class="text-body-md text-text">' . e($textoPrincipal) . '</p>'
    . '<div class="flex flex-wrap items-center gap-2 text-caption">'
    . '<span class="rounded-full bg-danger-soft px-2 py-0.5 font-semibold text-danger-ink">' . e($dataBr($dataConflito)) . ' — ' . e($causa['rotulo']) . '</span>'
    . (! empty($sugestao) && ($sugestaoComVaga ?? true)
        ? '<button type="button" class="rounded-md border border-border px-2 py-1 font-medium text-text hover:bg-surface-subtle" data-conflito-usar-sugestao>'
            . 'Usar a próxima data disponível: ' . e($dataBr((string) $sugestao)) . '</button>'
        : '')
    . '</div>'
    . '<p class="text-caption text-muted">' . e((string) ($mensagem ?? '')) . '</p>'
    . '<div class="rounded-lg border border-border bg-surface-subtle p-3" data-conflito-calendario aria-live="polite">'
    . '<p class="text-caption text-muted">Carregando o calendário…</p>'
    . '</div>'
    . '<p class="text-caption text-muted">A disponibilidade será conferida de novo no salvamento.</p>'
    . '</div>'
);

$rodape = [
    component('button', ['label' => 'Manter meus dados e fechar', 'variant' => 'ghost', 'attrs' => ['data-modal-fechar' => true]]),
    new HtmlSeguro('<button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-caption font-semibold text-white disabled:opacity-50" data-conflito-confirmar disabled>' . 'Usar a data selecionada</button>'),
];
?>
<?= component('modal', [
    'id' => $id,
    'title' => $titulo,
    'size' => 'md',
    'body' => $corpo,
    'footer' => $rodape,
    'open' => ! empty($aberto),
]) ?>
