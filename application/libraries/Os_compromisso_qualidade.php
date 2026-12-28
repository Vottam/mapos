<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Fórmulas verificáveis do radar de qualidade (F05).
 *
 * Funções puras: recebem linhas de compromisso (arrays) e devolvem números.
 * Sem banco, sem relógio global (a data de referência é parâmetro), sem
 * consulta a dados demonstrativos — a mesma entrada produz a mesma saída em
 * qualquer execução, o que permite validar as fórmulas com fixtures.
 *
 * POPULAÇÃO AVALIÁVEL (denominador comum dos dois indicadores):
 *   inclui  compromisso encerrado (cumprido de qualquer espécie, renegociado)
 *           + compromisso ativo cuja data prometida já venceu (vencido sem
 *             resposta): a ausência de resposta é o fato que se quer medir;
 *           + cancelamento que já estava vencido quando cancelado (a falha de
 *             atendimento aconteceu antes do cancelamento e não é apagada);
 *   exclui  compromisso ativo ainda dentro do prazo (não avaliável: não é
 *             sucesso nem falha antecipada);
 *   exclui  compromisso futuro;
 *   exclui  cancelamento ocorrido antes do vencimento (categoria separada);
 *   exclui  qualquer linha sem autor identificado (verificado = 0): dado sem
 *             prova não entra no número, nem como zero.
 *
 * CLASSIFICAÇÕES MUTUAMENTE EXCLUSIVAS (uma linha, um balde):
 *   adiantado              cumprido antes da data prometida;
 *   em_dia                 cumprido exatamente na data prometida;
 *   atrasado               cumprido depois da prometida, sem renegociamento
 *                          tempestivo anterior;
 *   renegociado_tempestivo encerrado por renegociação registrada antes ou no
 *                          dia do vencimento, com acordo do cliente;
 *   renegociado_tardio     encerrado por renegociação depois do vencimento
 *                          (o atraso já ocorrido é preservado);
 *   vencido_sem_resposta   ativo e vencido na data de referência, ou cancelado
 *                          depois de vencido;
 *   cancelado              cancelado antes do vencimento (fora do denominador).
 *
 * PONTUALIDADE TÉCNICA = (adiantado + em_dia) / avaliáveis.
 *   Mede exclusivamente o cumprimento do prazo originalmente assumido. Uma
 *   renegociação tempestiva NÃO infla a pontualidade: prometeu-se uma data e a
 *   entrega técnica aconteceu em outra.
 *
 * CONFIABILIDADE NO ATENDIMENTO = (adiantado + em_dia +
 *   renegociado_tempestivo) / avaliáveis.
 *   Mede cumprir ou renegociar tempestivamente com concordância do cliente.
 *
 * Amostra: `avaliaveis == 0` → `sem_dados = true` e percentuais null (nunca 0% nem
 * 100% inventado). Com `avaliaveis >= 1` o percentual real é publicado com a
 * contagem; abaixo de `AMOSTRA_MINIMA` vem `amostra_reduzida = true` como aviso de
 * transparência, não como ocultação (HOM-13).
 *
 * Fixtures de validação: `fixture_referencia()` gera os 100 compromissos do
 * exemplo aprovado (35 adiantados, 55 em dia, 7 renegociados tempestivos,
 * 3 descumpridos sem resposta tempestiva) → 90% e 97%.
 */
class Os_compromisso_qualidade
{
    /**
     * Amostra mínima a partir da qual o percentual deixa de ser sinalizado como
     * reduzido. HOM-13: este valor deixou de ser portão de publicação. Abaixo dele
     * o indicador continua sendo publicado com o percentual real e a contagem, e o
     * que aparece é o AVISO de amostra reduzida. Com zero avaliáveis não há número
     * nenhum — nem 0% nem 100% inventados.
     */
    public const AMOSTRA_MINIMA = 5;

    /**
     * MOTIVOS DE EXCLUSÃO (HOM-11): código estável + rótulo legível. Um compromisso
     * fora do denominador nunca fica sem explicação; o relatório mostra o par
     * (código, motivo) de cada linha.
     */
    public const MOTIVOS_EXCLUSAO = [
        'sem_autor' => 'Sem operador identificado no registro (sem evidência de autoria)',
        'pendente_no_prazo' => 'Promessa ainda em aberto dentro do prazo (não é sucesso nem falha)',
        'futuro' => 'Promessa futura sem resolução registrada',
        'cancelado' => 'Cancelamento antes do vencimento (categoria separada)',
        'sem_prova' => 'Sem evidência datável de resolução',
        'fora_da_janela' => 'Fato ocorrido fora da janela de competência consultada',
        'legado' => 'Compromisso legado de origem não auditável',
    ];

    public const BALDES = [
        'adiantado',
        'em_dia',
        'atrasado',
        'renegociado_tempestivo',
        'renegociado_tardio',
        'vencido_sem_resposta',
        'cancelado',
        'pendente_no_prazo',
        'sem_prova',
    ];

    /**
     * Classifica uma linha. `data_comprometida` e as datas de resolução são o
     * que existe no registro; ausência nunca vira avaliação favorável.
     *
     * @param array<string,mixed> $linha
     * @return array{balde:string,avaliavel:bool,pontual:bool,confiavel:bool,dias:?int,tempestividade:?string}
     */
    public static function classificar(array $linha, string $hoje): array
    {
        $estado = strtolower(trim((string) ($linha['estado'] ?? '')));
        $prometida = Os_compromisso_prazo::normalizarData($linha['data_comprometida'] ?? null);
        $efetiva = Os_compromisso_prazo::normalizarData($linha['data_efetiva'] ?? null);
        $resolvidoEm = Os_compromisso_prazo::normalizarData(substr((string) ($linha['resolvido_em'] ?? ''), 0, 10) ?: null);
        $acordo = $linha['acordo_cliente'] ?? null;

        if ($prometida === null) {
            return self::forma('sem_prova', false, false, false, null, null);
        }

        if ($estado === 'cumprido') {
            $dias = Os_compromisso_prazo::diasUteisEntre($prometida, $efetiva);
            $classe = Os_compromisso_prazo::classificarCumprimento($prometida, $efetiva);
            if ($classe === 'adiantado') {
                return self::forma('adiantado', true, true, true, $dias, null);
            }
            if ($classe === 'em_dia') {
                return self::forma('em_dia', true, true, true, 0, null);
            }
            if ($classe === 'atrasado') {
                return self::forma('atrasado', true, false, false, $dias, null);
            }

            return self::forma('sem_prova', false, false, false, null, null);
        }

        if ($estado === 'renegociado') {
            // Tempestividade medida contra a DATA DA RENEGOCIAÇÃO (resolvido_em),
            // não contra a data nova: o que se avalia é se o cliente foi avisado
            // antes de a promessa original vencer.
            $quando = $resolvidoEm ?? $hoje;
            $tempestiva = Os_compromisso_prazo::renegociacaoTempestiva($prometida, $quando);
            // `acordo_cliente` é retrato do estado; quando a concordância veio depois,
            // `acordo_confirmado_em` é o instante real do fato. O Radar nunca dá crédito
            // retroativo: o cliente precisa ter concordado até o momento em que a
            // renegociação foi registrada. Uma aprovação tardia continua no histórico,
            // mas não muda a classe temporal da promessa anterior.
            $instanteAcordo = trim((string) ($linha['acordo_confirmado_em'] ?? ''));
            $acordoNaHora = $instanteAcordo === ''
                || substr($instanteAcordo, 0, 10) <= $quando;
            $comAcordo = (int) $acordo === 1 && $acordoNaHora;
            $dias = Os_compromisso_prazo::diasUteisEntre($prometida, $quando);

            if ($tempestiva && $comAcordo) {
                return self::forma('renegociado_tempestivo', true, false, true, $dias, 'tempestiva');
            }
            if ($tempestiva) {
                // Renegociou antes de vencer mas sem acordo registrado: a
                // promessa original continua de pé na prática do cliente.
                return self::forma('vencido_sem_resposta', true, false, false, $dias, 'tempestiva_sem_acordo');
            }

            return self::forma('renegociado_tardio', true, false, false, $dias, 'tardia');
        }

        if ($estado === 'cancelado') {
            $venciaAntes = $resolvidoEm !== null && Os_compromisso_prazo::diasCorridos($resolvidoEm, $prometida) < 0;
            if ($venciaAntes) {
                return self::forma('vencido_sem_resposta', true, false, false, Os_compromisso_prazo::diasUteisEntre($prometida, $resolvidoEm), 'cancelado_apos_vencer');
            }

            return self::forma('cancelado', false, false, false, null, null);
        }

        if ($estado === 'ativo') {
            $vencido = Os_compromisso_prazo::vencidoSemResposta($prometida, $hoje);
            if ($vencido) {
                return self::forma('vencido_sem_resposta', true, false, false, Os_compromisso_prazo::diasUteisEntre($prometida, $hoje), null);
            }
            $hojeNormalizada = Os_compromisso_prazo::normalizarData($hoje);
            $futura = $hojeNormalizada !== null && Os_compromisso_prazo::diasCorridos($hojeNormalizada, $prometida) > 0;

            return self::forma($futura ? 'pendente_no_prazo' : 'pendente_no_prazo', false, false, false, null, null);
        }

        return self::forma('sem_prova', false, false, false, null, null);
    }

    /**
     * Data do FATO que encerra o ciclo. HOM-11: a competência do indicador é o
     * momento em que o compromisso deixou de ser uma promessa em aberto, não a
     * data prometida. Uma OS prometida para 23/12 e concluída em 22/12 tem fato em
     * 22/12 — se a janela terminar em 22/12, ela já é avaliável hoje, e esperar o
     * dia prometido chegava era exatamente o que mantinha o radar mudo.
     *
     * - `cumprido`  → `data_efetiva` (dia técnico, F04). Sem data efetiva não há
     *   fato datável: cai na prometida e continua fora se não tiver evidência.
     * - `renegociado` / `cancelado` → `resolvido_em` (dia em que o cliente foi
     *   avisado ou a vaga foi liberada).
     * - `ativo`     → null: enquanto a promessa está de pé, o único fato é a
     *   própria data prometida (e ela só vira avaliação quando vence).
     *
     * @param array<string,mixed> $linha
     */
    public static function dataDoFato(array $linha): ?string
    {
        $estado = strtolower(trim((string) ($linha['estado'] ?? '')));
        if ($estado === 'cumprido') {
            return Os_compromisso_prazo::normalizarData($linha['data_efetiva'] ?? null);
        }
        if ($estado === 'renegociado' || $estado === 'cancelado') {
            return Os_compromisso_prazo::normalizarData(substr((string) ($linha['resolvido_em'] ?? ''), 0, 10) ?: null);
        }

        return null;
    }

    /**
     * Pertence à janela de competência `[de, ate]`?
     *
     * A linha entra se QUALQUER dos seus dois fatos datáveis estiver na janela: a
     * data prometida OU a data do fato encerrador. É a união, não a interseção:
     * a interseção sumiria com uma promessa de 20/12 resolvida em 27/12 quando se
     * olha dezembro, e a promessa cumprida antes morreria fora da janela do mês
     * corrente. A união mantém a competência onde o fato aconteceu sem esconder o
     * compromisso do mês em que foi prometido. Cada linha entra uma única vez
     * (filtro por predicado, não por UNION de consultas), então não há dupla
     * contabilização entre promise-month e fact-month.
     *
     * @param array<string,mixed> $linha
     */
    public static function emJanela(array $linha, ?string $de, ?string $ate): bool
    {
        if ($de === null && $ate === null) {
            return true;
        }
        $prometida = Os_compromisso_prazo::normalizarData($linha['data_comprometida'] ?? null);
        $fato = self::dataDoFato($linha);
        foreach ([$prometida, $fato] as $data) {
            if ($data === null) {
                continue;
            }
            if ($de !== null && $data < $de) {
                continue;
            }
            if ($ate !== null && $data > $ate) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** @return array{balde:string,avaliavel:bool,pontual:bool,confiavel:bool,dias:?int,tempestividade:?string} */
    private static function forma(string $balde, bool $avaliavel, bool $pontual, bool $confiavel, ?int $dias, ?string $tempestividade): array
    {
        return [
            'balde' => $balde,
            'avaliavel' => $avaliavel,
            'pontual' => $pontual,
            'confiavel' => $confiavel,
            'dias' => $dias,
            'tempestividade' => $tempestividade,
        ];
    }

    /**
     * Agrega linhas em indicadores. Função pura e determinística: ordena por
     * (data_comprometida, id) antes de contar, para que dois conjuntos iguais
     * produzam exatamente o mesmo relatório.
     *
     * @param  list<array<string,mixed>>  $linhas
     * @return array<string,mixed>
     */
    public static function agregar(array $linhas, string $hoje, array $opcoes = []): array
    {
        $somenteVerificados = $opcoes['somente_verificados'] ?? true;
        $ordenadas = array_values(array_filter($linhas, 'is_array'));
        usort($ordenadas, static function (array $a, array $b): int {
            return [(string) ($a['data_comprometida'] ?? ''), (int) ($a['id'] ?? 0)]
                <=> [(string) ($b['data_comprometida'] ?? ''), (int) ($b['id'] ?? 0)];
        });

        $balde = array_fill_keys(self::BALDES, 0);
        $avaliaveis = 0;
        $pontuais = 0;
        $confiaveis = 0;
        $adiantamentos = [];
        $atrasos = [];
        $excluidos = ['sem_autor' => 0, 'pendente_no_prazo' => 0, 'cancelado' => 0, 'sem_prova' => 0, 'futuro' => 0];
        $motivos = [];
        $urgentes = 0;
        $sobreReserva = 0;
        $porResponsavel = [];
        $mensal = [];

        foreach ($ordenadas as $linha) {
            if ($somenteVerificados && (int) ($linha['verificado'] ?? 0) !== 1) {
                $excluidos['sem_autor']++;
                continue;
            }

            $classificacao = self::classificar($linha, $hoje);
            $balde[$classificacao['balde']]++;

            if ((string) ($linha['urgencia'] ?? '') === 'urgente') {
                $urgentes++;
            }
            if ((int) ($linha['sobre_reserva'] ?? 0) === 1) {
                $sobreReserva++;
            }

            $motivo = trim((string) ($linha['motivo'] ?? ''));
            if ($motivo !== '' && in_array($classificacao['balde'], ['renegociado_tempestivo', 'renegociado_tardio'], true)) {
                $motivos[$motivo] = (int) ($motivos[$motivo] ?? 0) + 1;
            }

            $responsavel = (int) ($linha['usuarios_id'] ?? 0);
            if ($responsavel > 0 && $classificacao['avaliavel']) {
                $atual = $porResponsavel[$responsavel] ?? ['avaliaveis' => 0, 'pontuais' => 0, 'confiaveis' => 0];
                $atual['avaliaveis']++;
                $atual['pontuais'] += $classificacao['pontual'] ? 1 : 0;
                $atual['confiaveis'] += $classificacao['confiavel'] ? 1 : 0;
                $porResponsavel[$responsavel] = $atual;
            }

            $mes = substr((string) $linha['data_comprometida'], 0, 7);
            if ($mes !== '' && $classificacao['avaliavel']) {
                $serie = $mensal[$mes] ?? ['avaliaveis' => 0, 'pontuais' => 0, 'confiaveis' => 0];
                $serie['avaliaveis']++;
                $serie['pontuais'] += $classificacao['pontual'] ? 1 : 0;
                $serie['confiaveis'] += $classificacao['confiavel'] ? 1 : 0;
                $mensal[$mes] = $serie;
            }

            if (! $classificacao['avaliavel']) {
                if ($classificacao['balde'] === 'cancelado') {
                    $excluidos['cancelado']++;
                } elseif ($classificacao['balde'] === 'pendente_no_prazo') {
                    $excluidos['pendente_no_prazo']++;
                } else {
                    $excluidos['sem_prova']++;
                }
                continue;
            }

            $avaliaveis++;
            $pontuais += $classificacao['pontual'] ? 1 : 0;
            $confiaveis += $classificacao['confiavel'] ? 1 : 0;
            if (in_array($classificacao['balde'], ['adiantado'], true) && $classificacao['dias'] !== null) {
                $adiantamentos[] = abs($classificacao['dias']);
            }
            if (in_array($classificacao['balde'], ['atrasado', 'renegociado_tardio'], true) && $classificacao['dias'] !== null && $classificacao['dias'] > 0) {
                $atrasos[] = $classificacao['dias'];
            }
        }

        $amostraSuficiente = $avaliaveis >= self::AMOSTRA_MINIMA;
        // HOM-13: a amostra deixou de ser portão de publicação. Com 1+ avaliável o
        // percentual REAL é publicado junto da contagem; abaixo do mínimo, um aviso
        // de amostra reduzido acompanha o número (transparência, não ocultação).
        // Com zero avaliáveis não existe percentual — nem 0% nem 100% fictício.
        $semDados = $avaliaveis === 0;
        $amostraReduzida = ! $semDados && ! $amostraSuficiente;
        $publicar = $avaliaveis > 0;
        $rotuloAmostra = $semDados
            ? 'Sem dados suficientes (0 de ' . self::AMOSTRA_MINIMA . ' avaliáveis)'
            : ($amostraReduzida
                ? $avaliaveis . ' compromisso(s) avaliável(is) — amostra reduzida (menos de ' . self::AMOSTRA_MINIMA . ')'
                : $avaliaveis . ' compromissos avaliáveis');

        return [
            'referencia' => $hoje,
            'compromissos' => count($ordenadas),
            'avaliaveis' => $avaliaveis,
            'sem_dados' => $semDados,
            'amostra_reduzida' => $amostraReduzida,
            'amostra_minima' => self::AMOSTRA_MINIMA,
            'rotulo_amostra' => $rotuloAmostra,
            'distribuicao' => $balde,
            'excluidos' => $excluidos,
            'urgencia' => ['urgentes' => $urgentes, 'sobre_reserva' => $sobreReserva],
            'renegociacoes' => ['tempestivas' => $balde['renegociado_tempestivo'], 'tardias' => $balde['renegociado_tardio'], 'motivos' => $motivos],
            'pontualidade_tecnica' => [
                'numerador' => $pontuais,
                'denominador' => $avaliaveis,
                'percentual' => $publicar && $avaliaveis > 0 ? round($pontuais / $avaliaveis * 100, 1) : null,
                'formula' => '(adiantado + em_dia) / avaliaveis',
            ],
            'confiabilidade_atendimento' => [
                'numerador' => $confiaveis,
                'denominador' => $avaliaveis,
                'percentual' => $publicar && $avaliaveis > 0 ? round($confiaveis / $avaliaveis * 100, 1) : null,
                'meta' => 100.0,
                'formula' => '(adiantado + em_dia + renegociado_tempestivo) / avaliaveis',
            ],
            'antecipacao_media_dias_uteis' => $adiantamentos === [] ? null : round(array_sum($adiantamentos) / count($adiantamentos), 2),
            'atraso_medio_dias_uteis' => $atrasos === [] ? null : round(array_sum($atrasos) / count($atrasos), 2),
            'por_responsavel' => $porResponsavel,
            'evolucao_mensal' => $mensal,
        ];
    }

    /**
     * HOM-11 — DEMONSTRAÇÃO por compromisso. A pedido do requisito, cada linha da
     * janela responde, em uma linha legível: entrou ou saiu, por qual motivo exato,
     * a data prometida, a data efetiva de resolução (só se comprovada), a
     * classificação de qualidade e a competência do indicador.
     *
     * É a mesma fórmula aplicada linha a linha — não reimplementa regra nenhuma,
     * então painel, relatório e demonstração nunca divergem.
     *
     * @param  list<array<string,mixed>>  $linhas
     * @param  array{de?:string|null,ate?:string|null}  $janela
     * @return list<array<string,mixed>>
     */
    public static function demonstracao(array $linhas, string $hoje, array $janela = [], array $opcoes = []): array
    {
        $somenteVerificados = $opcoes['somente_verificados'] ?? true;
        $de = $janela['de'] ?? null;
        $ate = $janela['ate'] ?? null;
        $saida = [];

        foreach (array_values(array_filter($linhas, 'is_array')) as $linha) {
            $prometida = Os_compromisso_prazo::normalizarData($linha['data_comprometida'] ?? null);
            $fato = self::dataDoFato($linha);
            $dentroDaJanela = self::emJanela($linha, $de, $ate);
            $classificacao = null;

            if (! $dentroDaJanela) {
                $motivo = 'fora_da_janela';
                $avaliavel = false;
                $balde = 'fora_da_janela';
            } elseif ($somenteVerificados && (int) ($linha['verificado'] ?? 0) !== 1) {
                // A ordem replica `agregar()`: quem é excluído por autoria não é
                // nem mesmo classificado, e a demonstração não pode inventar um
                // balde que o indicador não usa.
                $motivo = 'sem_autor';
                $avaliavel = false;
                $balde = 'sem_prova';
            } else {
                $classificacao = self::classificar($linha, $hoje);
                $balde = $classificacao['balde'];
                $avaliavel = $classificacao['avaliavel'];
                $motivo = $avaliavel
                    ? 'avaliavel'
                    : (($linha['origem'] ?? '') === 'legado' && $balde === 'pendente_no_prazo'
                        ? 'legado'
                        : (isset(self::MOTIVOS_EXCLUSAO[$balde]) ? $balde : 'sem_prova'));
            }
            if ($avaliavel && ($linha['origem'] ?? '') === 'legado') {
                // Legado com fato comprovado continua avaliado; a origem apenas fica
                // visível na demonstração, para o operador separar o que foi migrado
                // do que foi registrado pelo sistema novo.
                $motivo = 'avaliavel_legado';
            }

            $saida[] = [
                'id' => (int) ($linha['id'] ?? 0),
                'os_id' => (int) ($linha['os_id'] ?? 0),
                'etapa' => (string) ($linha['etapa'] ?? ''),
                'estado' => (string) ($linha['estado'] ?? ''),
                'origem' => (string) ($linha['origem'] ?? ''),
                'incluido' => $avaliavel,
                'codigo' => $motivo,
                'motivo' => $motivo === 'avaliavel'
                    ? 'Incluído: ' . str_replace('_', ' ', $balde) . ' dentro da competência'
                    : (self::MOTIVOS_EXCLUSAO[$motivo] ?? str_replace('_', ' ', $motivo)),
                'classificacao' => $avaliavel ? $balde : null,
                'data_comprometida' => $prometida,
                'data_resolucao' => self::dataResolucaoComprovada($linha),
                'competencia' => $fato ?? $prometida,
                'verificado' => (int) ($linha['verificado'] ?? 0) === 1,
                'pontual' => $avaliavel && $classificacao['pontual'],
                'confiavel' => $avaliavel && $classificacao['confiavel'],
            ];
        }

        usort($saida, static function (array $a, array $b): int {
            return [(string) ($a['competencia'] ?? ''), $a['os_id'], $a['id']]
                <=> [(string) ($b['competencia'] ?? ''), $b['os_id'], $b['id']];
        });

        return $saida;
    }

    /**
     * Data de resolução COMPROVADA. `data_efetiva` só vale quando a linha tem
     * autoria verificada; sem evidência, nenhuma data é afirmada aqui (o requisito
     * proíbe contar mudança de status como resolução).
     *
     * @param array<string,mixed> $linha
     */
    public static function dataResolucaoComprovada(array $linha): ?string
    {
        if ((int) ($linha['verificado'] ?? 0) !== 1) {
            return null;
        }
        $estado = strtolower(trim((string) ($linha['estado'] ?? '')));
        if ($estado === 'cumprido') {
            return Os_compromisso_prazo::normalizarData($linha['data_efetiva'] ?? null);
        }
        if ($estado === 'renegociado' || $estado === 'cancelado') {
            return Os_compromisso_prazo::normalizarData(substr((string) ($linha['resolvido_em'] ?? ''), 0, 10) ?: null);
        }

        return null;
    }


    /**
     * Fixture do exemplo aprovado na especificação: 100 compromissos avaliáveis,
     * 35 adiantados, 55 na data, 7 renegociados tempestivamente (com acordo),
     * 3 vencidos sem resposta tempestiva. Serve para validar a fórmula, nunca
     * para aparecer no ambiente operacional.
     *
     * @return list<array<string,mixed>>
     */
    public static function fixture_referencia(string $base = '2026-01-05'): array
    {
        $dias = Os_compromisso_prazo::diasUteis($base, 40);
        $linhas = [];
        $id = 1;
        $montar = static function (string $estado, string $prometida, ?string $efetiva, ?string $resolvidoEm, ?int $acordo) use (&$id): array {
            $linha = [
                'id' => $id++,
                'os_id' => 90000 + $id,
                'estado' => $estado,
                'etapa' => 'conserto',
                'urgencia' => 'normal',
                'sobre_reserva' => 0,
                'data_comprometida' => $prometida,
                'data_efetiva' => $efetiva,
                'resolvido_em' => $resolvidoEm,
                'acordo_cliente' => $acordo,
                'usuarios_id' => 1,
                'verificado' => 1,
                'motivo' => null,
            ];

            return $linha;
        };

        // Adiantados: prometida em dias[1..35], cumprido no dia útil anterior.
        for ($i = 0; $i < 35; $i++) {
            $prometida = $dias[$i + 1];
            $efetiva = $dias[$i];
            $linhas[] = $montar('cumprido', $prometida, $efetiva, $efetiva . ' 10:00:00', null);
        }
        for ($i = 0; $i < 55; $i++) {
            $prometida = $dias[$i % 40];
            $linhas[] = $montar('cumprido', $prometida, $prometida, $prometida . ' 11:00:00', null);
        }
        for ($i = 0; $i < 7; $i++) {
            $prometida = $dias[$i + 5];
            $linhas[] = $montar('renegociado', $prometida, null, $dias[$i + 4] . ' 09:00:00', 1);
        }
        for ($i = 0; $i < 3; $i++) {
            // Promessa vencida e nunca respondida na data de referência.
            $prometida = '2025-11-1' . $i;
            $linhas[] = $montar('ativo', $prometida, null, null, null);
        }

        return $linhas;
    }

    /** @return array{avaliaveis:int,pontualidade:?float,confiabilidade:?float} */
    public static function validarFixture(array $opcoes = []): array
    {
        $linhas = self::fixture_referencia();
        $agregado = self::agregar($linhas, $opcoes['hoje'] ?? '2025-12-01');

        return [
            'avaliaveis' => $agregado['avaliaveis'],
            'pontualidade' => $agregado['pontualidade_tecnica']['percentual'],
            'confiabilidade' => $agregado['confiabilidade_atendimento']['percentual'],
            'distribuicao' => $agregado['distribuicao'],
        ];
    }
}
