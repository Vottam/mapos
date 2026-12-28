<?php
/**
 * Central de provedores + grade anual do Calendário Operacional Inteligente.
 *
 * Identidade visual MapOS v5: surface/border/text/ink, cards compactos,
 * responsivos e legíveis em tema claro/escuro. A tela só apresenta fatos já
 * persistidos; as ações são AJAX com o helper fetch/CSRF institucional.
 *
 * Modelo híbrido: a classificação oficial (`tipo`, `abrangencia`, `referencia`)
 * permanece separada da decisão administrativa (`condicao`, `capacidade`).
 * Exemplo de feriado nacional aberto continua rotulado como feriado nacional.
 *
 * @var array<string,mixed> $estado
 * @var array<string,mixed> $grade
 * @var int                 $ano
 * @var string              $url_acao
 * @var string              $url_grade
 * @var array<string,mixed> $aviso_revisao
 */
$caixa = 'rounded-xl border border-border bg-surface p-4 sm:p-5';
$estadoCobertura = (string) ($grade['cobertura']['situacao'] ?? 'desconhecida');
$classeCobertura = match ($estadoCobertura) {
    'validado' => 'text-success-ink',
    'parcial' => 'text-warning-ink',
    default => 'text-danger-ink',
};
$anoAnterior = max(1900, $ano - 1);
$anoSeguinte = min(2199, $ano + 1);
?>
<section class="flex flex-col gap-5 py-3 pb-10" aria-labelledby="titulo-calendario-operacional" data-module="configuracoes/calendario-operacional"
    data-url-acao="<?= e($url_acao) ?>" data-url-grade="<?= e($url_grade) ?>" data-ano="<?= e((string) $ano) ?>"
    data-provedor-principal="<?= e((string) ($estado['principal'] ?? 'brasilapi')) ?>" data-provedor-alternativo="<?= e((string) ($estado['alternativo'] ?? '')) ?>">
    <header class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <p class="text-caption text-muted">Configurações · Ordens de serviço</p>
            <h1 id="titulo-calendario-operacional" class="font-display text-heading-xl text-text"><?= e($titulo) ?></h1>
            <p class="mt-1 max-w-3xl text-body-sm text-muted">As fontes públicas informam feriados. A oficina decide quando trabalha e quantas ordens assume. A reserva de OS usa o calendário local — nunca consulta a internet.</p>
        </div>
        <nav class="flex items-center gap-2" aria-label="Ano do calendário">
            <a class="inline-flex items-center gap-1 rounded-lg border border-border px-3 py-2 text-label-sm text-text hover:bg-surface-muted" href="<?= e($url_grade . listagemQuery(['ano' => $anoAnterior])) ?>" aria-label="Ano anterior">
                <?= icon('chevron-left') ?> <?= e((string) $anoAnterior) ?>
            </a>
            <span class="rounded-lg border border-border bg-surface-muted px-4 py-2 text-label-md text-text" aria-current="date"><?= e((string) $ano) ?></span>
            <a class="inline-flex items-center gap-1 rounded-lg border border-border px-3 py-2 text-label-sm text-text hover:bg-surface-muted" href="<?= e($url_grade . listagemQuery(['ano' => $anoSeguinte])) ?>" aria-label="Ano seguinte">
                <?= e((string) $anoSeguinte) ?> <?= icon('chevron-right') ?>
            </a>
        </nav>
    </header>

    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Resumo do calendário">
        <article class="<?= e($caixa) ?>">
            <p class="text-caption text-muted">Localização operacional</p>
            <p class="mt-1 text-label-md text-text"><?= e((string) ($estado['localizacao']['municipio'] ?? '—')) ?>, <?= e((string) ($estado['localizacao']['uf'] ?? '—')) ?></p>
            <p class="mt-1 text-caption text-muted"><?= e((string) ($estado['localizacao']['pais'] ?? 'Brasil')) ?> · IBGE <?= e((string) ($estado['localizacao']['ibge'] ?? 'não informado')) ?> · fuso <?= e((string) ($estado['localizacao']['fuso_efetivo'] ?? 'America/Sao_Paulo')) ?></p>
        </article>
        <article class="<?= e($caixa) ?>">
            <p class="text-caption text-muted">Cobertura de <?= e((string) $ano) ?></p>
            <p class="mt-1 text-label-md <?= e($classeCobertura) ?>"><?= e(match ($estadoCobertura) { 'validado' => 'Validado', 'parcial' => 'Parcial', default => 'Sem cobertura confirmada' }) ?></p>
            <p class="mt-1 text-caption text-muted">A API não entrega dados municipais; Porto Alegre vem das leis e do motor local.</p>
        </article>
        <article class="<?= e($caixa) ?>">
            <p class="text-caption text-muted">Revisões administrativas</p>
            <p class="mt-1 text-label-md text-text"><?= e((string) ($grade['revisadas'] ?? 0)) ?> revisadas · <?= e((string) ($grade['pendentes'] ?? 0)) ?> aguardam revisão</p>
            <p class="mt-1 text-caption text-muted">Defaults conservadores já valem; revisar é individual, não há confirmação repetida.</p>
        </article>
        <article class="<?= e($caixa) ?>">
            <p class="text-caption text-muted">Capacidade diária padrão</p>
            <p class="mt-1 text-label-md text-text"><?= e((string) ($grade['capacidade_padrao'] ?? 'Indefinida')) ?> OS</p>
            <p class="mt-1 text-caption text-muted">Capacidade excepcional por data não altera esse valor.</p>
        </article>
    </div>

    <?php if (! empty($aviso_revisao['mostrar'])) { ?>
        <?= component('alert', ['variant' => 'warning', 'title' => 'Planejamento do próximo ano', 'message' => (string) ($aviso_revisao['mensagem'] ?? '')]) ?>
    <?php } ?>

    <section class="<?= e($caixa) ?>" aria-labelledby="titulo-provedores">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h2 id="titulo-provedores" class="text-heading-sm text-text">Provedores de feriados</h2>
                <p class="mt-1 text-caption text-muted">A cobertura é medida pelos registros e pela abrangência real; HTTP 200, sozinho, não valida o ano.</p>
            </div>
            <span class="rounded-full border border-border px-2.5 py-1 text-caption text-muted">Gratuitos · HTTPS · sem chave necessária</span>
        </div>

        <div class="mt-4 grid gap-3 lg:grid-cols-3" aria-label="Provedores disponíveis">
            <?php foreach ((array) ($estado['provedores'] ?? []) as $provedor) { ?>
                <?php
                $id = (string) ($provedor['id'] ?? '');
                $principal = ! empty($provedor['selecionado']);
                $alternativo = ! empty($provedor['alternativo']);
                $sel = $principal ? 'border-accent bg-accent-soft' : 'border-border bg-surface';
                ?>
                <article class="rounded-xl border <?= e($sel) ?> p-4" data-provedor-card="<?= e($id) ?>">
                    <div class="flex items-start justify-between gap-2">
                        <h3 class="text-label-md text-text"><?= e((string) ($provedor['rotulo'] ?? '')) ?></h3>
                        <?php if ($principal) { ?>
                            <span class="rounded-full border border-accent px-2 py-0.5 text-caption text-accent-ink">Principal</span>
                        <?php } elseif ($alternativo) { ?>
                            <span class="rounded-full border border-border px-2 py-0.5 text-caption text-muted">Alternativo</span>
                        <?php } ?>
                    </div>
                    <dl class="mt-3 grid gap-1 text-caption text-muted">
                        <div><dt class="inline text-text">Abrangência: </dt><dd class="inline"><?= e(implode(', ', (array) ($provedor['abrangencias'] ?? []))) ?></dd></div>
                        <div><dt class="inline text-text">Municipal: </dt><dd class="inline"><?= ! empty($provedor['municipal']) ? 'sim (dados locais)' : 'não comprovada' ?></dd></div>
                        <div><dt class="inline text-text">Custo: </dt><dd class="inline"><?= e((string) ($provedor['custo'] ?? 'gratuita')) ?></dd></div>
                        <div><dt class="inline text-text">Cadastro/chave: </dt><dd class="inline"><?= ! empty($provedor['precisa_chave']) ? 'necessário' : 'não' ?></dd></div>
                    </dl>
                    <?php if (! empty($provedor['observacao'])) { ?>
                        <p class="mt-3 text-caption text-muted"><?= e((string) $provedor['observacao']) ?></p>
                    <?php } ?>
                    <div class="mt-4 flex flex-wrap gap-2">
                        <?= component('button', ['label' => $principal ? 'Selecionado' : 'Usar como principal', 'icon' => $principal ? 'check' : 'settings', 'variant' => $principal ? 'ghost' : 'outline', 'size' => 'sm', 'attrs' => ['data-cal-acao' => 'principal', 'data-provedor' => $id, 'aria-pressed' => $principal ? 'true' : 'false', 'disabled' => $principal]]) ?>
                        <?php if ($id !== 'motor_local') { ?>
                            <?= component('button', ['label' => $alternativo ? 'Remover alternativa' : 'Usar como alternativa', 'icon' => 'plus', 'variant' => 'ghost', 'size' => 'sm', 'attrs' => ['data-cal-acao' => $alternativo ? 'alternativa-remover' : 'alternativa', 'data-provedor' => $id]]) ?>
                            <?= component('button', ['label' => 'Testar conexão', 'icon' => 'search', 'variant' => 'ghost', 'size' => 'sm', 'attrs' => ['data-cal-acao' => 'testar', 'data-provedor' => $id, 'data-ano' => (string) $ano]]) ?>
                        <?php } else { ?>
                            <?= component('button', ['label' => 'Testar motor local', 'icon' => 'check', 'variant' => 'ghost', 'size' => 'sm', 'attrs' => ['data-cal-acao' => 'testar', 'data-provedor' => $id, 'data-ano' => (string) $ano]]) ?>
                        <?php } ?>
                    </div>
                </article>
            <?php } ?>
        </div>

        <div class="mt-4 grid gap-3 rounded-lg border border-border bg-surface-muted p-3 sm:grid-cols-2">
            <label class="flex items-start gap-2 text-label-sm text-text">
                <input type="checkbox" class="mt-0.5 accent-current" data-cal-automatico <?= ! empty($estado['automatica']) ? 'checked' : '' ?>>
                <span>Importar calendário automaticamente quando o ano é preparado <span class="block text-caption text-muted">Sem daemon novo; a importação também pode ser executada manualmente. OS nunca consulta API externa.</span></span>
            </label>
            <div class="text-caption text-muted">
                <span class="font-semibold text-text">Motor local disponível:</span> Brasil, RS e Porto Alegre. Sem internet, a agenda continua operando sobre dados persistidos.
                <?= component('button', ['label' => 'Usar somente o motor local', 'icon' => 'settings', 'variant' => 'outline', 'size' => 'sm', 'attrs' => ['data-cal-acao' => 'principal', 'data-provedor' => 'motor_local']]) ?>
            </div>
        </div>
        <div class="mt-3 grid gap-3 rounded-lg border border-border bg-surface-muted p-3 sm:grid-cols-[1fr_auto] sm:items-end">
            <label class="flex flex-col gap-1 text-label-sm text-text" for="cal-endpoint">Endpoint personalizado (opcional; mesmo domínio do provedor)
                <input id="cal-endpoint" type="url" inputmode="url" autocomplete="url" placeholder="https://brasilapi.com.br/api/feriados/v1/{ano}" class="w-full rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
                <span class="text-caption text-muted">Somente HTTPS e domínio autorizado. IP privado, loopback, metadata, multicast e redirect externo são recusados. Endpoint sem configuração usa o padrão oficial do catálogo.</span>
            </label>
            <?= component('button', ['label' => 'Salvar configuração', 'icon' => 'save', 'variant' => 'outline', 'attrs' => ['data-cal-acao' => 'salvar-configuracao']]) ?>
        </div>

        <form class="mt-4 grid gap-3 rounded-lg border border-border p-3 sm:grid-cols-2 xl:grid-cols-5" data-cal-local>
            <label class="flex flex-col gap-1 text-label-sm text-text">País
                <input name="pais" type="text" maxlength="60" value="<?= e((string) ($estado['localizacao']['pais'] ?? 'Brasil')) ?>" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
            </label>
            <label class="flex flex-col gap-1 text-label-sm text-text">UF
                <input name="uf" type="text" inputmode="text" maxlength="2" pattern="[A-Za-z]{2}" value="<?= e((string) ($estado['localizacao']['uf'] ?? 'RS')) ?>" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text uppercase">
            </label>
            <label class="flex flex-col gap-1 text-label-sm text-text">Município
                <input name="municipio" type="text" maxlength="80" value="<?= e((string) ($estado['localizacao']['municipio'] ?? 'Porto Alegre')) ?>" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
            </label>
            <label class="flex flex-col gap-1 text-label-sm text-text">Código IBGE
                <input name="ibge_municipio" type="text" inputmode="numeric" maxlength="7" pattern="\d{7}" value="<?= e((string) ($estado['localizacao']['ibge'] ?? '4314902')) ?>" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
            </label>
            <label class="flex flex-col gap-1 text-label-sm text-text">Fuso horário
                <select name="fuso" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
                    <?php foreach ((array) ($estado['fusos'] ?? []) as $id => $rotulo) { ?>
                        <option value="<?= e((string) $id) ?>" <?= ((string) ($estado['localizacao']['fuso_efetivo'] ?? '')) === (string) $id ? 'selected' : '' ?>><?= e((string) $rotulo) ?></option>
                    <?php } ?>
                </select>
            </label>
            <div class="sm:col-span-2 xl:col-span-5 flex flex-wrap items-center gap-3">
                <?= component('button', ['label' => 'Salvar localização e fuso', 'icon' => 'save', 'type' => 'submit']) ?>
                <span class="text-caption text-muted">Não há geolocalização em tempo real nem hardcode de cidade: a lei estadual/municipal só é afirmada quando existe fonte cadastrada para esta localidade.</span>
            </div>
        </form>
        <div class="mt-3 flex flex-wrap items-center gap-2">
            <?= component('button', ['label' => 'Importar este ano', 'icon' => 'download', 'variant' => 'primary', 'attrs' => ['data-cal-acao' => 'importar', 'data-ano' => (string) $ano]]) ?>
            <?= component('button', ['label' => 'Importar ano seguinte', 'icon' => 'download', 'variant' => 'outline', 'attrs' => ['data-cal-acao' => 'importar', 'data-ano' => (string) $anoSeguinte]]) ?>
            <span class="text-caption text-muted">Última importação: <?= empty($estado['ultima_importacao']) ? 'nenhuma registrada' : e((string) ($estado['ultima_importacao']['criado_em'] ?? '')) ?></span>
        </div>
        <div class="mt-3" data-cal-status aria-live="polite" role="status"></div>
    </section>

    <section class="<?= e($caixa) ?>" aria-labelledby="titulo-grade">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 id="titulo-grade" class="text-heading-sm text-text">Grade anual de funcionamento</h2>
                <p class="mt-1 text-caption text-muted">Padrão: feriado legal fechado, ponto facultativo sem fechamento automático, sábado/domingo fechados. A decisão individual da oficina prevalece.</p>
            </div>
            <form method="get" action="<?= e($url_grade) ?>" class="flex items-end gap-2">
                <label for="cal-ano" class="flex flex-col gap-1 text-label-sm text-text">Ano
                    <input id="cal-ano" name="ano" type="number" min="1900" max="2199" value="<?= e((string) $ano) ?>" class="w-28 rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
                </label>
                <?= component('button', ['label' => 'Consultar', 'icon' => 'search', 'type' => 'submit']) ?>
            </form>
        </div>
        <?php if (! empty($grade['integridade'])) { ?>
            <div class="mt-3"><?= component('alert', ['variant' => 'warning', 'title' => 'Confira estas situações', 'message' => implode(' · ', (array) $grade['integridade'])]) ?></div>
        <?php } ?>

        <div class="mt-4 overflow-x-auto rounded-lg border border-border">
            <table class="w-full min-w-[880px] border-collapse text-left text-body-sm" aria-label="Dias especiais e finais de semana de <?= e((string) $ano) ?>">
                <thead class="bg-surface-muted text-label-sm text-text">
                    <tr>
                        <th class="px-3 py-2" scope="col">Data</th>
                        <th class="px-3 py-2" scope="col">Nome / classificação oficial</th>
                        <th class="px-3 py-2" scope="col">Abrangência / fonte</th>
                        <th class="px-3 py-2" scope="col">Funcionamento</th>
                        <th class="px-3 py-2" scope="col">Capacidade do dia</th>
                        <th class="px-3 py-2" scope="col">Revisão</th>
                        <th class="px-3 py-2" scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    <?php foreach ((array) ($grade['datas'] ?? []) as $dia) { ?>
                        <?php
                        $especial = ! empty($dia['especial']);
                        $data = (string) $dia['data'];
                        $fechado = (string) ($dia['condicao'] ?? '') === 'fechado';
                        $revisado = ! empty($dia['revisado']);
                        $semana = (int) ($dia['dia_semana'] ?? 1);
                        ?>
                        <tr class="hover:bg-surface-muted/60" data-cal-linha="<?= e($data) ?>" data-funcionamento-atual="<?= e((string) ($dia['condicao'] ?? 'fechado')) ?>">
                            <td class="whitespace-nowrap px-3 py-2 align-top">
                                <span class="font-medium text-text"><?= e((new DateTimeImmutable($data, new DateTimeZone('America/Sao_Paulo')))->format('d/m/Y')) ?></span>
                                <span class="block text-caption text-muted"><?= e((string) ($dia['nome_dia'] ?? '')) ?></span>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <span class="font-medium text-text"><?= e((string) ($dia['nome'] ?? '')) ?></span>
                                <span class="block text-caption text-muted"><?= e((string) ($dia['classificacao'] ?? '')) ?></span>
                                <?php if ($especial && ! empty($dia['referencia'])) { ?><span class="block max-w-sm text-caption text-muted"><?= e((string) $dia['referencia']) ?></span><?php } ?>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <span class="text-text"><?= e((string) ($dia['abrangencia'] ?? 'empresa')) ?></span>
                                <span class="block text-caption text-muted"><?= e((string) ($dia['fonte'] ?? 'calendário local')) ?></span>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <span class="inline-flex rounded-full border <?= $fechado ? 'border-border text-muted' : 'border-success-ink text-success-ink' ?> px-2 py-0.5 text-caption" data-cal-condicao><?= e((string) ($dia['condicao_rotulo'] ?? '')) ?></span>
                                <?php if (! $revisado && $especial) { ?><span class="mt-1 block text-caption text-warning-ink">Ainda não revisado</span><?php } ?>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <span class="text-text"><?= $fechado ? '— (fechado)' : e((string) ($dia['capacidade'] ?? 'padrão')) ?></span>
                                <?php if (! $fechado) { ?>
                                    <span class="block text-caption text-muted"><?= ($dia['capacidade_origem'] ?? '') === 'excepcional' ? 'excepcional' : 'padrão global' ?></span>
                                <?php } ?>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <span class="text-caption <?= $revisado ? 'text-success-ink' : 'text-warning-ink' ?>"><?= $revisado ? 'Revisado' : ($especial ? 'Pendente' : 'Padrão') ?></span>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <div class="flex flex-wrap gap-1">
                                    <button type="button" class="rounded-md border border-border px-2 py-1 text-caption text-text hover:bg-surface-muted" data-cal-acao="funcionamento" data-data="<?= e($data) ?>" data-condicao="aberto" aria-label="Abrir <?= e((string) ($dia['nome'] ?? $data)) ?>">Abrir</button>
                                    <button type="button" class="rounded-md border border-border px-2 py-1 text-caption text-text hover:bg-surface-muted" data-cal-acao="funcionamento" data-data="<?= e($data) ?>" data-condicao="fechado" aria-label="Fechar <?= e((string) ($dia['nome'] ?? $data)) ?>">Fechar</button>
                                    <?php if (! $fechado) { ?>
                                        <label class="sr-only" for="cap-<?= e($data) ?>">Capacidade excepcional de <?= e($data) ?></label>
                                        <input id="cap-<?= e($data) ?>" type="number" min="1" max="999" inputmode="numeric" placeholder="Cap." class="w-16 rounded-md border border-border bg-surface px-2 py-1 text-caption text-text" data-cal-capacidade="<?= e($data) ?>">
                                        <button type="button" class="rounded-md border border-border px-2 py-1 text-caption text-text hover:bg-surface-muted" data-cal-acao="capacidade" data-data="<?= e($data) ?>">Salvar capacidade</button>
                                    <?php } ?>
                                    <?php if ($revisado) { ?>
                                        <button type="button" class="rounded-md border border-border px-2 py-1 text-caption text-muted hover:bg-surface-muted" data-cal-acao="limpar" data-data="<?= e($data) ?>">Limpar decisão</button>
                                    <?php } ?>
                                </div>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-caption text-muted">A grade exibe datas especiais e finais de semana. Dias comuns de segunda a sexta seguem abertos por padrão. Fechar data com compromissos não os desloca; o operador recebe o conflito para renegociação autorizada.</p>
    </section>

    <section class="<?= e($caixa) ?>" aria-labelledby="titulo-fechamento">
        <h2 id="titulo-fechamento" class="text-heading-sm text-text">Fechamento extraordinário</h2>
        <p class="mt-1 text-caption text-muted">Recesso, férias coletivas, manutenção ou outro motivo. Não precisa ser feriado oficial.</p>
        <form class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" data-cal-fechar>
            <label class="flex flex-col gap-1 text-label-sm text-text">Data
                <input name="data" type="date" required class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
            </label>
            <label class="flex flex-col gap-1 text-label-sm text-text">Motivo
                <input name="motivo" type="text" maxlength="120" required placeholder="Ex.: manutenção da oficina" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
            </label>
            <label class="flex flex-col gap-1 text-label-sm text-text">Categoria
                <select name="categoria" class="rounded-lg border border-border bg-surface px-3 py-2 text-body-sm text-text">
                    <option value="recesso">Recesso</option><option value="ferias_coletivas">Férias coletivas</option><option value="manutencao">Manutenção</option><option value="fechamento_excepcional">Fechamento excepcional</option><option value="outro">Outro</option>
                </select>
            </label>
            <div class="flex items-end"><?= component('button', ['label' => 'Registrar fechamento', 'icon' => 'calendar-days', 'type' => 'submit']) ?></div>
        </form>
    </section>

    <section class="<?= e($caixa) ?>" aria-labelledby="titulo-historico">
        <h2 id="titulo-historico" class="text-heading-sm text-text">Importações recentes</h2>
        <?php $historico = (array) ($historico_importacoes ?? []); ?>
        <?php if ($historico === []) { ?>
            <p class="mt-2 text-body-sm text-muted">Nenhuma importação registrada. O motor local continua disponível.</p>
        <?php } else { ?>
            <ul class="mt-3 divide-y divide-border" aria-label="Histórico de importações">
                <?php foreach ($historico as $item) { ?>
                    <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2 text-body-sm">
                        <span class="text-text"><?= e((string) $item['provedores']) ?></span>
                        <span class="text-caption text-muted"><?= e((string) $item['ano']) ?> · <?= e((string) $item['situacao']) ?> · <?= e((string) $item['encontrados']) ?> datas · <?= e((string) $item['criado_em']) ?></span>
                    </li>
                <?php } ?>
            </ul>
        <?php } ?>
    </section>
</section>
