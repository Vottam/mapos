<?php
/**
 * Relatório gerencial de compromissos (B6). Os números chegam do mesmo
 * Os_compromisso_service::relatorioGerencial() que alimenta o Radar; esta view
 * só apresenta os valores, sem refazer fórmulas.
 *
 * @var array<string,mixed> $relatorio
 * @var array<string,mixed> $filtros
 * @var list<object> $tecnicos
 */
$classeCartao = 'rounded-xl border border-border bg-surface p-4 sm:p-5';
$numero = static fn ($valor): string => $valor === null ? '—' : e(number_format((float) $valor, 1, ',', '.'));
$percentual = static fn ($indicador): string => ! is_array($indicador) || ($indicador['percentual'] ?? null) === null
    ? 'Sem dados suficientes'
    : e(number_format((float) $indicador['percentual'], 1, ',', '.') . '%');
?>
<section class="flex flex-col gap-5 py-3 pb-10" aria-labelledby="titulo-relatorio-compromissos">
    <header>
        <h1 id="titulo-relatorio-compromissos" class="font-display text-heading-xl text-text"><?= e($titulo) ?></h1>
        <p class="mt-1 text-body-sm text-muted">Compromissos, capacidade operacional, cumprimento técnico e espera pela retirada física.</p>
    </header>

    <form method="get" action="<?= e(site_url('relatorios/compromissos')) ?>" class="grid gap-3 rounded-xl border border-border bg-surface p-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Filtros do relatório gerencial">
        <?= component('input', ['name' => 'de', 'label' => 'Período de', 'type' => 'date', 'value' => $filtros['de']]) ?>
        <?= component('input', ['name' => 'ate', 'label' => 'Período até', 'type' => 'date', 'value' => $filtros['ate']]) ?>
        <?= component('select', [
            'name' => 'usuarios_id',
            'label' => 'Técnico responsável',
            'placeholder' => 'Todos os técnicos',
            'selected' => $filtros['usuarios_id'] ?? null,
            'options' => array_reduce($tecnicos, static function (array $saida, $tecnico): array {
                $saida[(string) $tecnico->idUsuarios] = (string) $tecnico->nome;
                return $saida;
            }, []),
        ]) ?>
        <div class="flex items-end gap-2">
            <?= component('button', ['label' => 'Aplicar filtros', 'icon' => 'search', 'type' => 'submit']) ?>
            <?= component('button', ['label' => 'Limpar', 'icon' => 'x', 'variant' => 'ghost', 'href' => site_url('relatorios/compromissos')]) ?>
        </div>
    </form>

    <p class="text-caption text-muted" role="status">
        Período <?= e(date('d/m/Y', strtotime($relatorio['periodo']['de']))) ?> a <?= e(date('d/m/Y', strtotime($relatorio['periodo']['ate']))) ?>
        · <?= e($relatorio['rotulo_amostra']) ?>.
        <?php if ($relatorio['sem_dados']) { ?>
            Nenhum compromisso avaliável nesta competência: nenhum percentual é publicado, nem 0% nem 100%.
        <?php } elseif (! empty($relatorio['amostra_reduzida'])) { ?>
            A amostra é reduzida (menos de <?= e($relatorio['amostra_minima'] ?? 5) ?> avaliáveis): o percentual acima é o cálculo real sobre os registros existentes e deve ser lido com prudência.
        <?php } ?>
        <?php if (! empty($relatorio['capacidade_limita_amostra'])) { ?>
            A capacidade operacional limita a amostra.
        <?php } else { ?>
            A capacidade operacional diária não limita a quantidade de compromissos analisada.
        <?php } ?>
    </p>

    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Indicadores de qualidade">
        <?php foreach ([
            'Pontualidade técnica' => $relatorio['indicadores']['pontualidade_tecnica'] ?? null,
            'Confiabilidade no atendimento' => $relatorio['indicadores']['confiabilidade_atendimento'] ?? null,
        ] as $rotulo => $indicador) { ?>
            <article class="<?= e($classeCartao) ?>">
                <h2 class="text-heading-sm text-text"><?= e($rotulo) ?></h2>
                <p class="mt-2 font-display text-heading-xl tabular-nums text-text"><?= $percentual($indicador) ?></p>
                <?php if (is_array($indicador)) { ?>
                    <p class="mt-1 text-caption text-muted">Numerador <?= e($indicador['numerador']) ?> · denominador <?= e($indicador['denominador']) ?></p>
                    <p class="mt-1 text-caption text-muted">Fórmula: <?= e($indicador['formula']) ?></p>
                <?php } ?>
            </article>
        <?php } ?>
        <article class="<?= e($classeCartao) ?>">
            <h2 class="text-heading-sm text-text">Antecipação média</h2>
            <p class="mt-2 font-display text-heading-xl tabular-nums text-text"><?= $numero($relatorio['medias']['antecipacao_media_dias_uteis'] ?? null) ?></p>
            <p class="text-caption text-muted">dias úteis</p>
        </article>
        <article class="<?= e($classeCartao) ?>">
            <h2 class="text-heading-sm text-text">Atraso médio</h2>
            <p class="mt-2 font-display text-heading-xl tabular-nums text-text"><?= $numero($relatorio['medias']['atraso_medio_dias_uteis'] ?? null) ?></p>
            <p class="text-caption text-muted">dias úteis</p>
        </article>
    </section>

    <section class="grid gap-4 xl:grid-cols-2" aria-label="Cumprimento e capacidade">
        <article class="<?= e($classeCartao) ?>">
            <h2 class="text-heading-md text-text">Classificação dos compromissos</h2>
            <p class="mt-1 text-caption text-muted">Cada registro é apresentado no balde canônico da fórmula de qualidade.</p>
            <dl class="mt-4 grid gap-x-4 gap-y-2 sm:grid-cols-2">
                <?php foreach ($relatorio['classificacoes'] as $linha) { ?>
                    <div class="flex items-center justify-between gap-3 border-b border-border py-2">
                        <dt class="text-body-sm text-text"><?= e($linha['rotulo']) ?></dt>
                        <dd class="font-semibold tabular-nums text-text"><?= e($linha['total']) ?></dd>
                    </div>
                <?php } ?>
            </dl>
            <?php
            // Exclusões são parte do contrato de qualidade: o operador precisa
            // ver quantos registros ficaram fora e por qual motivo. Renderizar
            // o array cru (json_encode) escondia o significado e mostrava
            // chaves técnicas na tela.
            $rotulosExclusao = [
                'sem_autor' => 'sem autor responsável',
                'fora_da_janela' => 'fato fora da competência consultada',
                'legado' => 'legado não avaliável',
                'sem_autor_no_periodo' => 'sem autor no período',
                'sem_autor_no_banco' => 'sem autor no banco',
                'pendente_no_prazo' => 'pendente dentro do prazo',
                'cancelado' => 'cancelados',
                'sem_prova' => 'sem prova de conclusão',
                'futuro' => 'compromissos futuros',
            ];
            $exclusoes = (array) ($relatorio['exclusoes'] ?? []);
            $listaExclusao = [];
            foreach ($exclusoes as $chave => $total) {
                $listaExclusao[] = ($rotulosExclusao[$chave] ?? (string) $chave) . ': ' . e($total);
            }
            ?>
            <p class="mt-4 text-caption text-muted">Exclusões da amostra: <?= $listaExclusao ? e(implode(' · ', $listaExclusao)) : 'nenhuma' ?></p>
        </article>

        <article class="<?= e($classeCartao) ?>">
            <h2 class="text-heading-md text-text">Ocupação da capacidade</h2>
            <p class="mt-2 text-body-sm text-text">Oferta: <?= e($relatorio['capacidade']['oferecidas']) ?> vagas · consumidas: <?= e($relatorio['capacidade']['consumidas']) ?> · <?= e($relatorio['capacidade']['dias_uteis']) ?> dias úteis operacionais</p>
            <p class="mt-2 text-body-sm text-text">Ocupação do período: <?= $percentual(['percentual' => $relatorio['capacidade']['percentual']]) ?> · dias esgotados: <?= e($relatorio['capacidade']['dias_esgotados']) ?></p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full min-w-[24rem] text-left text-body-sm">
                    <thead><tr class="border-b border-border text-muted"><th scope="col" class="py-2">Indicador de operação</th><th scope="col" class="py-2 text-right">Registros</th></tr></thead>
                    <tbody>
                        <tr class="border-b border-border"><th scope="row" class="py-2 font-normal">Compromissos urgentes</th><td class="py-2 text-right tabular-nums"><?= e($relatorio['urgencia']['urgentes'] ?? 0) ?></td></tr>
                        <tr><th scope="row" class="py-2 font-normal">Reservas urgentes acima da capacidade</th><td class="py-2 text-right tabular-nums"><?= e($relatorio['urgencia']['sobre_reserva'] ?? 0) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </article>
    </section>

    <section class="grid gap-4 xl:grid-cols-2" aria-label="Renegociações e espera pela retirada">
        <article class="<?= e($classeCartao) ?>">
            <h2 class="text-heading-md text-text">Motivos de renegociação</h2>
            <?php if ($relatorio['motivos_renegociacao'] === []) { ?>
                <p class="mt-3 text-body-sm text-muted">Nenhuma renegociação com motivo registrado neste período.</p>
            <?php } else { ?>
                <ul class="mt-3 flex flex-col gap-2">
                    <?php foreach ($relatorio['motivos_renegociacao'] as $motivo) { ?>
                        <li class="flex justify-between gap-3 border-b border-border py-2"><span class="text-body-sm text-text"><?= e($motivo['motivo']) ?></span><span class="font-semibold tabular-nums text-text"><?= e($motivo['total']) ?></span></li>
                    <?php } ?>
                </ul>
            <?php } ?>
        </article>
        <article class="<?= e($classeCartao) ?>">
            <h2 class="text-heading-md text-text">Aguardando retirada física</h2>
            <p class="mt-3 text-body-sm text-text">Amostra de finalizações técnicas: <?= e($relatorio['retirada']['eventos']) ?> · aguardando retirada: <?= e($relatorio['retirada']['aguardando']) ?></p>
            <p class="mt-2 text-body-sm text-text">Espera média: <?= $numero($relatorio['retirada']['media_dias_corridos']) ?> dias corridos · <?= $numero($relatorio['retirada']['media_dias_uteis']) ?> dias úteis</p>
            <p class="mt-1 text-caption text-muted">Maior espera observada: <?= $relatorio['retirada']['max_dias_corridos'] === null ? '—' : e($relatorio['retirada']['max_dias_corridos'] . ' dias corridos') ?>. A conclusão técnica e a retirada são eventos independentes.</p>
        </article>
    </section>

    <section class="grid gap-4 xl:grid-cols-2" aria-label="Evolução mensal e técnicos">
        <article class="<?= e($classeCartao) ?> overflow-x-auto">
            <h2 class="text-heading-md text-text">Evolução mensal</h2>
            <?php if ($relatorio['evolucao_mensal'] === []) { ?><p class="mt-3 text-body-sm text-muted">Sem eventos mensais avaliáveis neste período.</p><?php } else { ?>
                <table class="mt-3 w-full min-w-[34rem] text-left text-body-sm">
                    <thead><tr class="border-b border-border text-muted"><th scope="col" class="py-2">Mês</th><th scope="col" class="py-2 text-right">Avaliáveis</th><th scope="col" class="py-2 text-right">Pontualidade</th><th scope="col" class="py-2 text-right">Confiabilidade</th></tr></thead>
                    <tbody><?php foreach ($relatorio['evolucao_mensal'] as $mes) { ?><tr class="border-b border-border"><th scope="row" class="py-2 font-normal"><?= e($mes['mes']) ?></th><td class="py-2 text-right tabular-nums"><?= e($mes['avaliaveis']) ?></td><td class="py-2 text-right tabular-nums"><?= $percentual(['percentual' => $mes['pontualidade']]) ?></td><td class="py-2 text-right tabular-nums"><?= $percentual(['percentual' => $mes['confiabilidade']]) ?></td></tr><?php } ?></tbody>
                </table>
            <?php } ?>
        </article>
        <article class="<?= e($classeCartao) ?> overflow-x-auto">
            <h2 class="text-heading-md text-text">Por técnico responsável</h2>
            <?php if ($relatorio['por_responsavel'] === []) { ?><p class="mt-3 text-body-sm text-muted">Sem amostra atribuível a um técnico neste período.</p><?php } else { ?>
                <table class="mt-3 w-full min-w-[28rem] text-left text-body-sm">
                    <thead><tr class="border-b border-border text-muted"><th scope="col" class="py-2">Técnico</th><th scope="col" class="py-2 text-right">Avaliáveis</th><th scope="col" class="py-2 text-right">Pontualidade</th><th scope="col" class="py-2 text-right">Confiabilidade</th></tr></thead>
                    <tbody><?php foreach ($relatorio['por_responsavel'] as $tecnico) { ?><tr class="border-b border-border"><th scope="row" class="py-2 font-normal"><?= e($tecnico['nome']) ?></th><td class="py-2 text-right tabular-nums"><?= e($tecnico['avaliaveis']) ?></td><td class="py-2 text-right tabular-nums"><?= $percentual(['percentual' => $tecnico['pontualidade']]) ?></td><td class="py-2 text-right tabular-nums"><?= $percentual(['percentual' => $tecnico['confiabilidade']]) ?></td></tr><?php } ?></tbody>
                </table>
            <?php } ?>
        </article>
    </section>

    <?php
    // HOM-11 — demonstração por compromisso. A tabela não recalcula nada: cada linha
    // vem de Os_compromisso_qualidade::demonstracao(), a MESMA fórmula que produziu os
    // percentuais acima. É isto que responde "por que a OS X não entrou no indicador".
    $demonstracao = (array) ($relatorio['demonstracao'] ?? []);
    $rotuloClassificacao = [
        'adiantado' => 'Cumprido antecipadamente',
        'em_dia' => 'Cumprido na data',
        'atrasado' => 'Cumprido com atraso',
        'renegociado_tempestivo' => 'Renegociação tempestiva',
        'renegociado_tardio' => 'Renegociação tardia',
        'vencido_sem_resposta' => 'Vencido sem resposta',
        'cancelado' => 'Cancelado antes do vencimento',
        'pendente_no_prazo' => 'Pendente dentro do prazo',
        'sem_prova' => 'Sem evidência',
        'fora_da_janela' => 'Fora da competência',
    ];
    ?>
    <section class="<?= e($classeCartao) ?>" aria-labelledby="titulo-demonstracao">
        <h2 id="titulo-demonstracao" class="text-heading-md text-text">Demonstração por compromisso</h2>
        <p class="mt-1 text-caption text-muted">
            Cada compromisso da competência, com o motivo exato de ter entrado ou saído dos indicadores.
            A data de resolução só aparece quando há evidência registrada; ausência nunca é preenchida.
        </p>
        <?php if ($demonstracao === []) { ?>
            <p class="mt-3 text-body-sm text-muted">Nenhum compromisso na consulta atual.</p>
        <?php } else { ?>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full min-w-[54rem] text-left text-body-sm">
                    <thead><tr class="border-b border-border text-muted">
                        <th scope="col" class="py-2">OS</th>
                        <th scope="col" class="py-2">Etapa</th>
                        <th scope="col" class="py-2">Na amostra</th>
                        <th scope="col" class="py-2">Motivo exato</th>
                        <th scope="col" class="py-2 text-right">Prometida</th>
                        <th scope="col" class="py-2 text-right">Resolução comprovada</th>
                        <th scope="col" class="py-2 text-right">Competência</th>
                        <th scope="col" class="py-2">Classificação</th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($demonstracao as $item) { ?>
                            <tr class="border-b border-border">
                                <th scope="row" class="py-2 font-normal tabular-nums">#<?= e((string) $item['os_id']) ?></th>
                                <td class="py-2"><?= e(str_replace('_', ' ', (string) $item['etapa'])) ?></td>
                                <td class="py-2">
                                    <?php if (! empty($item['incluido'])) { ?>
                                        <span class="rounded-full bg-success-soft px-2 py-0.5 text-caption font-semibold text-success-ink">incluído</span>
                                    <?php } else { ?>
                                        <span class="rounded-full bg-neutral-soft px-2 py-0.5 text-caption font-semibold text-neutral-ink">excluído</span>
                                    <?php } ?>
                                </td>
                                <td class="py-2 text-caption text-muted"><?= e((string) $item['motivo']) ?></td>
                                <td class="py-2 text-right tabular-nums"><?= $item['data_comprometida'] ? e(dataBr((string) $item['data_comprometida'])) : '—' ?></td>
                                <td class="py-2 text-right tabular-nums"><?= $item['data_resolucao'] ? e(dataBr((string) $item['data_resolucao'])) : 'sem evidência' ?></td>
                                <td class="py-2 text-right tabular-nums"><?= $item['competencia'] ? e(dataBr((string) $item['competencia'])) : '—' ?></td>
                                <td class="py-2 text-caption"><?= e($rotuloClassificacao[(string) ($item['classificacao'] ?? '')] ?? '—') ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <p class="mt-3 text-caption text-muted">
                <?= e($relatorio['avaliaveis']) ?> avaliável(is) de <?= e($relatorio['compromissos']) ?> registro(s) na consulta
                · <?= e($relatorio['fora_da_janela'] ?? 0) ?> fora da competência.
            </p>
        <?php } ?>
    </section>
</section>
