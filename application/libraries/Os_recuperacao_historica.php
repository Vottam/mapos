<?php

/**
 * Motor de decisão da RECUPERAÇÃO HISTÓRICA de status operacional da OS.
 *
 * Esta biblioteca é DELIBERADAMENTE separada dos fluxos permanentes de criação,
 * edição, faturamento e entrega da OS. Ela NÃO altera nada: recebe fatos já
 * apurados e devolve uma proposta de classificação, a regra aplicada, a
 * evidência utilizada e se a decisão é conclusiva. Quem escreve no banco é o
 * serviço Os_recuperacao_historica_service, e somente no modo de aplicação
 * controlada.
 *
 * REGRA COMERCIAL EXCEPCIONAL DO PROPRIETÁRIO (válida APENAS para OS legadas
 * pendentes de revisão operacional — jamais como regra permanente do sistema):
 *
 *     ENTREGA FÍSICA COMPROVADA + FATURAMENTO REAL E POSITIVO = Finalizado
 *
 * A regra não se aplica a OS atuais nem futuras, não se aplica ao status legado
 * "Faturado" isolado, não se aplica a valor total estimado, valor de orçamento
 * nem a indicação falsa de faturamento.
 *
 * A análise contextual dos quatro blocos descritivos (descricaoProduto, defeito,
 * observacoes, laudoTecnico) NÃO é um classificador simplista de palavras-chave:
 * ela (1) remove blocos embutidos de histórico de OS ANTERIOR, (2) normaliza
 * texto, (3) aplica contextos de bloqueio por padrão (negação, hipótese,
 * situação intermediária, referência a estado anterior), (4) detecta
 * contradições entre campos e (5) recusa concluir quando há conflito.
 */
class Os_recuperacao_historica
{
    /** Status operacional de destino usado pela regra excepcional. */
    public const STATUS_FINALIZADO = 'Finalizado';
    public const STATUS_CANCELADO = 'Cancelado';
    public const STATUS_SEM_CONSERTO = 'Sem Conserto';

    /** Regras identificadas (constantes estáveis, usadas em relatório e auditoria). */
    public const R_REGRA_FATURAMENTO = 'H1_FATURAMENTO_REAL_COM_ENTREGA';
    public const R_CANCELADO = 'C1_CANCELAMENTO_EXPLICITO_CLIENTE';
    public const R_SEM_CONSERTO = 'C2_INVIABILIDADE_DECLARADA_OFICINA';
    public const R_FINALIZADO_DOCUMENTAL = 'C3_SERVICO_EXECUTADO_DOCUMENTADO';
    public const R_CONTRADITORIA = 'C4_REGISTROS_CONTRADITORIOS';
    public const R_INDETERMINADA = 'C5_EVIDENCIA_INSUFICIENTE';
    public const R_PRESERVADA = 'A0_JA_REGULARIZADA_OU_NAO_PENDENTE';

    /** Ações propostas (constantes estáveis). */
    public const ACAO_RECLASSIFICAR = 'RECLASSIFICAR';
    public const ACAO_REVISAO_MANUAL = 'MANTER_EM_REVISAO_MANUAL';
    public const ACAO_ANALISE_ESPECIFICA = 'SEGREGAR_ANALISE_ESPECIFICA';
    public const ACAO_NADA = 'NENHUMA_ALTERACAO_PRESERVAR';

    /**
     * Marcador de bloco embutido de histórico de OS ANTERIOR por número de série.
     * Tudo a partir dele é proveniente de OUTRA OS e não pode sustentar decisão
     * sobre a OS atual (cronologia e proveniência da informação).
     */
    private const MARCADOR_HISTORICO_ANTERIOR = '/\[?\s*hist[oó]rico anterior por n[uú]mero de s[eé]rie/iu';

    /**
     * Converte HTML de editor antigo em texto plano comparável.
     */
    public static function normalizarTexto(?string $html): string
    {
        $texto = (string) $html;
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        $texto = (string) preg_replace('#<br\s*/?>#i', "\n", $texto);
        $texto = (string) preg_replace('#</(p|div|li|h[1-6]|tr)>#i', "\n", $texto);
        $texto = html_entity_decode(strip_tags($texto), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = (string) preg_replace('/[ \t]+/u', ' ', $texto);
        $texto = (string) preg_replace('/\n{2,}/u', "\n", $texto);

        return trim($texto);
    }

    /**
     * Minúsculas e sem acentos, para comparação de padrões.
     */
    public static function normalizarParaBusca(?string $texto): string
    {
        $texto = mb_strtolower(self::normalizarTexto($texto), 'UTF-8');
        $mapa = [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
            'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i',
            'ó' => 'o', 'õ' => 'o', 'ô' => 'o', 'ò' => 'o', 'ö' => 'o',
            'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ];

        return strtr($texto, $mapa);
    }

    /**
     * Remove do texto o bloco embutido de histórico de OS ANTERIOR por número de
     * série. Devolve [texto_da_os_atual, houve_historico_embutido].
     *
     * @return array{0: string, 1: bool}
     */
    public static function removerHistoricoAnterior(string $texto): array
    {
        $texto = self::normalizarTexto($texto);
        if ($texto === '') {
            return ['', false];
        }
        if (preg_match(self::MARCADOR_HISTORICO_ANTERIOR, $texto, $m, PREG_OFFSET_CAPTURE) === 1) {
            $corte = (int) $m[0][1];
            return [trim(substr($texto, 0, $corte)), true];
        }

        return [$texto, false];
    }

    /**
     * Extrai os quatro blocos descritivos da OS ATUAL, já sem o histórico
     * embutido de OS anterior.
     *
     * @param  array<string, mixed>  $os
     * @return array{textos: array<string,string>, campos_com_historico_anterior: list<string>}
     */
    public static function extrairBlocosAtuais(array $os): array
    {
        $campos = ['descricaoProduto', 'defeito', 'observacoes', 'laudoTecnico'];
        $textos = [];
        $embutidos = [];
        foreach ($campos as $campo) {
            $bruto = isset($os[$campo]) ? (string) $os[$campo] : '';
            [$atual, $teveHistorico] = self::removerHistoricoAnterior($bruto);
            $textos[$campo] = $atual;
            if ($teveHistorico) {
                $embutidos[] = $campo;
            }
        }

        return ['textos' => $textos, 'campos_com_historico_anterior' => $embutidos];
    }

    /**
     * Avaliação contextual dos textos descritivos da OS atual.
     *
     * Cada achado carrega o campo de origem e o trecho literal que o sustenta,
     * para que a decisão seja auditável.
     *
     * @param  array<string, string>  $textos
     * @return array<string, mixed>
     */
    public static function avaliarTextos(array $textos): array
    {
        $achados = [
            'cancelamento_cliente' => [],
            'inviabilidade_oficina' => [],
            'reparo_executado' => [],
            'hipotese' => [],
            'intermediario' => [],
            'aprovacao_em_aberto' => [],
            'negacao_de_reparo' => [],
            'contradicao' => [],
            'referencia_estado_anterior' => [],
        ];

        foreach ($textos as $campo => $texto) {
            $norm = self::normalizarParaBusca($texto);
            if ($norm === '') {
                continue;
            }

            // ---- Contextos de bloqueio (avaliados primeiro) --------------------
            $temHipotese = self::casaAlgum($norm, [
                'possivel', 'possivel ', 'parece ', 'pode resolver', 'talvez', 'aparentemente',
                'provavel', 'nao foi possivel determinar', 'nao foi possivel identificar',
                'faltou testar', 'hipotese', 'suspeita',
            ]);
            if ($temHipotese !== null) {
                $achados['hipotese'][] = ['campo' => $campo, 'trecho' => $temHipotese];
            }

            $temIntermediario = self::casaAlgum($norm, [
                'aguardando', 'aguardar ', 'falta chegar', 'falta cobrar', 'falta aprovar',
                'falta autorizar', 'pronto para retirada', 'ainda nao', 'no momento',
            ]);
            if ($temIntermediario !== null) {
                $achados['intermediario'][] = ['campo' => $campo, 'trecho' => $temIntermediario];
            }

            // Referência a estado ANTERIOR do equipamento (CASO 7 do proprietário):
            // a expressão isolada não representa o resultado da intervenção atual.
            $temEstadoAnterior = self::casaAlgum($norm, [
                'sem conserto anterior', 'sem conserto ja', 'chegou sem conserto',
                'veio sem conserto', 'ja veio sem', 'ja estava sem conserto',
                'anteriormente sem conserto',
            ]);
            if ($temEstadoAnterior !== null) {
                $achados['referencia_estado_anterior'][] = ['campo' => $campo, 'trecho' => $temEstadoAnterior];
            }

            $temNegacaoReparo = self::casaAlgum($norm, [
                'nao teve reparo', 'sem reparo', 'nao houve reparo', 'nao foi feito reparo',
                'nao foi realizado reparo', 'nenhum reparo',
            ]);
            if ($temNegacaoReparo !== null) {
                $achados['negacao_de_reparo'][] = ['campo' => $campo, 'trecho' => $temNegacaoReparo];
            }

            // "ainda não aprovou" / "ainda não autorizou" descreve uma situação EM
            // ABERTO, não uma decisão definitiva de cancelamento (CASO 5 do
            // proprietário). Só é cancelamento quando há desfecho declarado.
            $temAindaNao = self::casaAlgum($norm, [
                'ainda nao aprovou', 'ainda nao aprova', 'ainda nao autorizou',
                'ainda nao foi aprovado', 'ainda nao defin', 'aguardando aprovacao',
                'aguardando o aval', 'sem aprovacao ate o momento',
            ]) !== null;

            // ---- C1: cancelamento explícito pelo cliente ----------------------
            $cancelamento = self::casaAlgum($norm, [
                'orcamento nao aprovado', 'orcamento recusado', 'orcamento nao foi aprovado',
                'nao aprovou o orcamento', 'nao aprovado o orcamento', 'nao aprova o orcamento',
                'nao foi aprovado o orcamento', 'recusou o orcamento', 'recusa do orcamento',
                'nao foi autorizado o reparo', 'nao autorizou o reparo', 'nao autorizado o reparo',
                'cliente desistiu', 'desistiu do servico', 'desistencia do cliente',
                'nao pode esperar o orcamento', 'nao pode esperar orcamento',
                'retirou sem aguardar', 'retirou o equipamento antes',
            ]);
            if ($temAindaNao) {
                $achados['aprovacao_em_aberto'][] = ['campo' => $campo, 'trecho' => 'aprovação do cliente ainda em aberto'];
            } elseif ($cancelamento !== null && ! self::bloqueadoPorEstadoAnterior($temEstadoAnterior)) {
                $achados['cancelamento_cliente'][] = ['campo' => $campo, 'trecho' => $cancelamento];
            }

            // ---- C2: inviabilidade declarada pela oficina ---------------------
            // "sem conserto" isolado conta como declaração NA OS ATUAL, salvo
            // quando a expressão se refere a estado anterior do equipamento.
            $inviabilidade = self::casaAlgum($norm, [
                'nao podemos consertar', 'nao e possivel consertar', 'nao e possivel reparar',
                'impossivel consertar', 'impossivel reparar', 'impossibilidade de reparo',
                'impossibilidade de conserto', 'oficina informou impossibilidade',
                'inviavel', 'inviabilidade', 'sem possibilidade de reparo', 'sem possibilidade de conserto',
                'nao esta disponivel no mercado', 'nao disponivel no mercado',
                'indisponivel no mercado', 'componente indisponivel', 'peca indisponivel',
                'material indisponivel', 'material de .* nao disponivel', 'componente .* nao disponivel',
                'peca .* nao disponivel', 'sem conserto',
            ]);
            if ($inviabilidade !== null) {
                // 'sem reparo' NÃO entra aqui: registrar que não houve reparo não
                // equivale a declarar inviabilidade técnica pela oficina.
                if (! self::bloqueadoPorEstadoAnterior($temEstadoAnterior)) {
                    $achados['inviabilidade_oficina'][] = ['campo' => $campo, 'trecho' => $inviabilidade];
                }
            }

            // ---- C3: serviço executado e concluído -----------------------------
            $reparo = self::casaAlgum($norm, [
                'tudo ok', 'reparo concluido', 'servico concluido', 'servico realizado com sucesso',
                'feito reparo', 'realizado reparo', 'reparo realizado', 'trocamos a ', 'trocamos o ',
                'bios nova', 'windows novo', 'sistema novo instalado',
                'troca da placa mae', 'troca de placa mae', 'troca de regulador', 'desoxidacao',
                'troca do conector', 'substituicao do ssd', 'substituicao da tela',
            ]);
            if ($reparo !== null) {
                // ORÇAMENTO/COTAÇÃO não é serviço executado: "orçado troca de placa-mãe"
                // descreve um valor proposto, não um reparo realizado.
                $temCotacao = self::casaAlgum($norm, [
                    'orcado', 'orcamento de', 'valor de', 'mao de obra', 'total de ',
                    'demora .* para chegar', 'após compra', 'apos compra', 'proposto',
                ]) !== null;
                $bloqueado = $temHipotese !== null
                    || $temIntermediario !== null
                    || $temCotacao
                    || self::casaAlgum($norm, ['voltou novamente', 'retornou o defeito', 'nao funcionou', 'continua com defeito', 'permanece com defeito']) !== null;
                if (! $bloqueado) {
                    $achados['reparo_executado'][] = ['campo' => $campo, 'trecho' => $reparo];
                }
            }

            // ---- C4: contradições internas do texto ----------------------------
            $contradicao = self::casaAlgum($norm, [
                'voltou novamente', 'retornou o defeito', 'defeito voltou', 'nao trouxe o equipamento',
                'nao retirou o equipamento', 'nao retirou', 'nao levou o equipamento',
                'deixou para sucata', 'para sucata', 'equipamento doado', 'monitor doado',
                'foi doado', 'doado /',
            ]);
            if ($contradicao !== null) {
                $achados['contradicao'][] = ['campo' => $campo, 'trecho' => $contradicao];
            }
        }

        return $achados;
    }

    /**
     * Decide a classificação de UMA OS a partir dos fatos apurados.
     *
     * @param  array<string, mixed>  $fatos
     * @return array<string, mixed>
     */
    public static function classificar(array $fatos): array
    {
        $osId = (int) ($fatos['os_id'] ?? 0);
        $statusAtual = trim((string) ($fatos['status'] ?? ''));
        $pendente = ! empty($fatos['revisao_status_pendente']);

        $base = [
            'os_id' => $osId,
            'status_atual' => $statusAtual,
            'status_proposto' => null,
            'regra_aplicada' => self::R_INDETERMINADA,
            'evidencia_utilizada' => '',
            'confianca' => null,
            'motivo_pendencia' => null,
            'acao_proposta' => self::ACAO_REVISAO_MANUAL,
            'conclusiva' => false,
            'campos_com_historico_anterior_ignorado' => [],
        ];

        // ---- A0: só se recupera o que está efetivamente pendente -------------
        // OS já regularizadas (pela missão anterior ou pelo proprietário) e OS
        // que nunca foram pendentes são integralmente preservadas.
        // (array_merge, e NÃO `+`: o operador `+` preserva a chave da esquerda e
        //  devolveria regra_aplicada/motivo errados justamente na guarda que
        //  protege o que não pode ser tocado.)
        if (! $pendente) {
            return array_merge($base, [
                'regra_aplicada' => self::R_PRESERVADA,
                'evidencia_utilizada' => 'revisao_status_pendente=0; status atual "' . $statusAtual . '" preservado.',
                'acao_proposta' => self::ACAO_NADA,
                'conclusiva' => false,
            ]);
        }

        $entregaComprovada = ! empty($fatos['entrega_comprovada']);
        $faturamentoReal = ! empty($fatos['faturamento_real']);
        $valorFaturado = $fatos['valor_faturado'] ?? null;
        $falsoFaturamento = ! empty($fatos['falso_faturamento']);
        $faturamentoEstornado = ! empty($fatos['faturamento_estornado']);
        $contradicoesExternas = (array) ($fatos['contradicoes'] ?? []);

        $blocos = self::extrairBlocosAtuais((array) ($fatos['textos'] ?? []) + [
            'descricaoProduto' => '', 'defeito' => '', 'observacoes' => '', 'laudoTecnico' => '',
        ]);
        $textos = $blocos['textos'];
        $base['campos_com_historico_anterior_ignorado'] = $blocos['campos_com_historico_anterior'];

        $achados = self::avaliarTextos($textos);
        $base['achados_contextuais'] = $achados;

        $contradicoes = $contradicoesExternas;
        foreach ($achados['contradicao'] as $c) {
            $contradicoes[] = 'texto em ' . $c['campo'] . ': "' . $c['trecho'] . '"';
        }

        // ---- H1: regra comercial excepcional do proprietário -----------------
        $h1Valida = $entregaComprovada
            && $faturamentoReal
            && is_numeric($valorFaturado)
            && (float) $valorFaturado > 0.0
            && ! $falsoFaturamento
            && ! $faturamentoEstornado
            && $contradicoes === [];

        if ($h1Valida) {
            return array_merge($base, [
                'status_proposto' => self::STATUS_FINALIZADO,
                'regra_aplicada' => self::R_REGRA_FATURAMENTO,
                'evidencia_utilizada' => sprintf(
                    'OS legada pendente; entrega física comprovada (%s); faturamento real válido em lançamento de receita no valor de %s. Regra comercial excepcional do proprietário, restrita à recuperação histórica.',
                    (string) ($fatos['entrega_origem'] ?? 'origem legada'),
                    number_format((float) $valorFaturado, 2, ',', '.')
                ),
                'confianca' => 'alta',
                'motivo_pendencia' => null,
                'acao_proposta' => self::ACAO_RECLASSIFICAR,
                'conclusiva' => true,
            ]);
        }

        // ---- C4: contradições são segregadas, nunca forçadas ----------------
        if ($contradicoes !== []) {
            return array_merge($base, [
                'status_proposto' => null,
                'regra_aplicada' => self::R_CONTRADITORIA,
                'evidencia_utilizada' => implode(' | ', $contradicoes),
                'confianca' => null,
                'motivo_pendencia' => 'Registros contraditórios entre si. Segregada para análise específica, sem forçar conclusão.',
                'acao_proposta' => self::ACAO_ANALISE_ESPECIFICA,
                'conclusiva' => false,
            ]);
        }

        // ---- Decisões contextuais conclusivas --------------------------------
        $candidatas = [];
        if ($achados['cancelamento_cliente'] !== []) {
            $candidatas[self::R_CANCELADO] = [
                'status' => self::STATUS_CANCELADO,
                'achado' => $achados['cancelamento_cliente'][0],
                'confianca' => 'alta',
                'texto' => 'Cancelamento explícito por decisão do cliente',
            ];
        }
        if ($achados['inviabilidade_oficina'] !== []) {
            $candidatas[self::R_SEM_CONSERTO] = [
                'status' => self::STATUS_SEM_CONSERTO,
                'achado' => $achados['inviabilidade_oficina'][0],
                'confianca' => 'media_alta',
                'texto' => 'Inviabilidade declarada pela oficina',
            ];
        }
        // A conclusão técnica por documento exige entrega física comprovada: uma OS
        // faturada — ou com serviço descrito — que pode ainda estar dentro da oficina
        // NÃO é classificada automaticamente como Finalizado.
        if ($achados['reparo_executado'] !== [] && $achados['negacao_de_reparo'] === [] && $entregaComprovada) {
            $candidatas[self::R_FINALIZADO_DOCUMENTAL] = [
                'status' => self::STATUS_FINALIZADO,
                'achado' => $achados['reparo_executado'][0],
                'confianca' => 'media',
                'texto' => 'Serviço executado documentado no laudo da própria OS',
            ];
        }

        // Conflito entre regras conclusivas = ambiguidade real -> revisão manual.
        if (count($candidatas) === 1) {
            $regra = array_key_first($candidatas);
            $c = $candidatas[$regra];

            return array_merge($base, [
                'status_proposto' => $c['status'],
                'regra_aplicada' => $regra,
                'evidencia_utilizada' => $c['texto'] . ' — campo "' . $c['achado']['campo'] . '": "' . $c['achado']['trecho'] . '"',
                'confianca' => $c['confianca'],
                'motivo_pendencia' => null,
                'acao_proposta' => self::ACAO_RECLASSIFICAR,
                'conclusiva' => true,
            ]);
        }
        if (count($candidatas) > 1) {
            $partes = [];
            foreach ($candidatas as $regra => $c) {
                $partes[] = $regra . ' (' . $c['achado']['campo'] . ': "' . $c['achado']['trecho'] . '")';
            }

            return array_merge($base, [
                'status_proposto' => null,
                'regra_aplicada' => self::R_CONTRADITORIA,
                'evidencia_utilizada' => 'Regras conclusivas concorrentes: ' . implode(' | ', $partes),
                'confianca' => null,
                'motivo_pendencia' => 'Evidências conclusivas concorrentes entre si. Segregada para análise específica.',
                'acao_proposta' => self::ACAO_ANALISE_ESPECIFICA,
                'conclusiva' => false,
            ]);
        }

        // ---- C5: insuficiente / ambígua / intermediária / hipotética --------
        $motivos = [];
        if (! $entregaComprovada) {
            $motivos[] = 'entrega física não comprovada';
        }
        if ($falsoFaturamento) {
            $motivos[] = 'indicação de faturamento sem lançamento financeiro real (falso faturamento)';
        }
        if ($faturamentoEstornado) {
            $motivos[] = 'lançamento financeiro estornado ou anulado';
        }
        if ($achados['hipotese'] !== []) {
            $motivos[] = 'formulação hipotética no laudo';
        }
        if ($achados['intermediario'] !== []) {
            $motivos[] = 'situação intermediária registrada';
        }
        if ($achados['aprovacao_em_aberto'] !== []) {
            $motivos[] = 'aprovação do cliente ainda em aberto naquele registro — a falta de aprovação naquele momento não comprova cancelamento definitivo';
        }
        if ($achados['referencia_estado_anterior'] !== []) {
            $motivos[] = 'expressão refere-se a estado anterior do equipamento';
        }
        if ($achados['negacao_de_reparo'] !== []) {
            $motivos[] = 'registro de ausência de reparo, sem declaração de inviabilidade nem de desistência';
        }
        if ($blocos['campos_com_historico_anterior'] !== []) {
            $motivos[] = 'informação pertinente a OS anterior embutida no texto (ignorada por proveniência)';
        }
        if ($motivos === []) {
            $motivos[] = 'evidência documental insuficiente, ambígua ou ausente nos quatro blocos descritivos';
        }

        $evidencias = [];
        foreach (['cancelamento_cliente', 'inviabilidade_oficina', 'reparo_executado', 'hipotese', 'intermediario', 'negacao_de_reparo', 'referencia_estado_anterior'] as $tipo) {
            foreach ($achados[$tipo] as $a) {
                $evidencias[] = $tipo . ' em ' . $a['campo'] . ': "' . $a['trecho'] . '"';
            }
        }
        if ($evidencias === []) {
            $preenchidos = [];
            foreach ($textos as $campo => $t) {
                if (trim((string) $t) !== '') {
                    $preenchidos[] = $campo;
                }
            }
            $evidencias[] = $preenchidos === []
                ? 'nenhum conteúdo nos quatro blocos descritivos da OS atual'
                : 'campos preenchidos sem desfecho conclusivo: ' . implode(', ', $preenchidos);
        }

        return array_merge($base, [
            'status_proposto' => null,
            'regra_aplicada' => self::R_INDETERMINADA,
            'evidencia_utilizada' => implode(' | ', $evidencias),
            'confianca' => null,
            'motivo_pendencia' => ucfirst(implode('; ', $motivos)) . '.',
            'acao_proposta' => self::ACAO_REVISAO_MANUAL,
            'conclusiva' => false,
        ]);
    }

    /**
     * Procura o primeiro padrão da lista no texto já normalizado, devolvendo o
     * trecho literal encontrado (para auditoria) ou null.
     *
     * @param  list<string>  $padroes
     */
    private static function casaAlgum(string $textoNormalizado, array $padroes): ?string
    {
        foreach ($padroes as $padrao) {
            $temCuringa = str_contains($padrao, '.*');
            $regex = $temCuringa
                ? '/' . str_replace('\*', '\*', $padrao) . '/u'
                : '/' . preg_quote(trim($padrao), '/') . '/u';
            if (preg_match($regex, $textoNormalizado, $m) === 1) {
                return trim((string) $m[0]);
            }
        }

        return null;
    }

    /**
     * Uma referência a estado anterior do equipamento invalida a leitura de
     * encerramento atual (CASO 7 do proprietário).
     */
    private static function bloqueadoPorEstadoAnterior(?string $trechoEstadoAnterior): bool
    {
        return $trechoEstadoAnterior !== null;
    }
}
