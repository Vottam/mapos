<?php
/**
 * Lista de OS de um status na seção do painel (#3036). Usada no primeiro
 * render (mapos/painel.php) e nas trocas de aba por AJAX (Mapos::painelOs),
 * por isso é só a tabela, sem a faixa de abas em volta.
 *
 * @var list<object>                               $os_lista
 * @var string                                     $hoje
 * @var array{ver: bool, editar: bool, imprimir: bool} $acoes_os
 */
?>
<?= component('data-table', [
    'caption' => 'Ordens de serviço do status selecionado, pela data prometida',
    'dense' => true,
    'rows' => $os_lista,
    'columns' => [
        ['label' => 'Nº', 'align' => 'right', 'nowrap' => true, 'render' => fn ($o) => component('link', ['label' => (string) $o->idOs, 'href' => site_url('os/visualizar/' . (int) $o->idOs)])],
        ['label' => 'Cliente', 'class' => 'min-w-32 [overflow-wrap:anywhere]', 'render' => fn ($o) => (string) ($o->nomeCliente ?? 'Cliente removido')],
        // §7: no painel a coluna de prazo também passa a se chamar "Prometida" e a
        // distinguir os dois fatos. `dataFinal` é desde a migration a projeção canônica
        // da promessa, então o valor já é o certo — o que estava errado era o rótulo
        // "Entrega", que sugere retirada física (§16: entrega é outro campo, dataEntrega).
        // "—" vira "Sem data" para não deixar parecer dados ausentes por erro.
        // HOM-12/HOM-15: a urgência destaca a própria célula de prazo em rosa/magenta,
        // sem nova coluna e sem mudar a cor dos status. Urgência e atraso continuam
        // fatos independentes: quando a promessa venceu, o pill de atraso permanece e
        // a marca de urgência fica visível junto (texto "urgente"), não um no lugar
        // do outro.
        ['label' => 'Prometida', 'align' => 'right', 'nowrap' => true, 'render' => static function ($o) use ($hoje) {
            $vencida = $o->dataFinal !== null && $o->dataFinal !== '' && substr((string) $o->dataFinal, 0, 10) < $hoje;
            $conteudo = $o->dataFinal !== null && $o->dataFinal !== ''
                ? ($vencida
                    ? component('pill-status', ['label' => 'Atrasada · ' . dataBr($o->dataFinal), 'variant' => 'warning'])
                    : dataBr($o->dataFinal))
                : 'Sem data';
            if ((int) ($o->urgente ?? 0) !== 1) {
                return $conteudo;
            }
            $rotulo = $o->dataFinal !== null && $o->dataFinal !== '' ? dataBr($o->dataFinal) : 'sem data';
            $novo = new HtmlSeguro(
                '<span class="os-data-prometida-urgente" title="'
                . e($vencida ? 'OS urgente com promessa vencida: urgência e atraso são fatos separados' : 'OS urgente')
                . '">'
                . icon('zap', ['class' => 'size-3', 'label' => 'Urgente'])
                . '<span class="tabular-nums">' . e($rotulo) . '</span></span>'
            );

            return $vencida
                ? new HtmlSeguro((string) $novo . ' ' . (string) component('pill-status', ['label' => 'Atrasada', 'variant' => 'warning']))
                : $novo;
        }],
        ['label' => 'Status', 'nowrap' => true, 'render' => fn ($o) => component('pill-status', osStatusPill($o->status))],
        ['label' => 'Ações', 'align' => 'right', 'nowrap' => true, 'render' => function ($o) use ($acoes_os) {
            $acoes = [];
            if ($acoes_os['ver']) {
                $acoes[] = component('button', ['label' => 'Ver OS ' . $o->idOs, 'icon' => 'eye', 'icon_only' => true, 'variant' => 'ghost', 'size' => 'sm', 'href' => site_url('os/visualizar/' . (int) $o->idOs)]);
            }
            if ($acoes_os['editar']) {
                $acoes[] = component('button', ['label' => 'Editar OS ' . $o->idOs, 'icon' => 'pencil', 'icon_only' => true, 'variant' => 'ghost', 'size' => 'sm', 'href' => site_url('os/editar/' . (int) $o->idOs)]);
            }
            if ($acoes_os['imprimir']) {
                $acoes[] = component('button', ['label' => 'Imprimir OS ' . $o->idOs, 'icon' => 'printer', 'icon_only' => true, 'variant' => 'ghost', 'size' => 'sm', 'href' => site_url('os/imprimir/' . (int) $o->idOs), 'attrs' => ['target' => '_blank', 'rel' => 'noopener']]);
            }

            return $acoes;
        }],
    ],
    'empty' => component('empty-state', ['title' => 'Nenhuma OS neste status', 'message' => 'Escolha outro status na faixa acima.', 'icon' => 'wrench', 'class' => 'border-0']),
]) ?>
