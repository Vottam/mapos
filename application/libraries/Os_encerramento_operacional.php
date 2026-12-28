<?php

/**
 * FONTE CANÔNICA ÚNICA DO ENCERRAMENTO OPERACIONAL E DO CONTROLE DE PRAZO.
 *
 * Missão KVM4_MAPOS_STAGING_TERMINAL_COMMITMENT_LIFECYCLE_FIX.
 *
 * REGRA ARQUITETURAL PERMANENTE, definida pelo proprietário:
 *
 *     FINALIZADO, CANCELADO E SEM CONSERTO SÃO ESTADOS TERMINAIS DO CICLO
 *     OPERACIONAL. Todos os três encerram o compromisso vigente e interrompem o
 *     atraso ativo, preservando o resultado histórico e as dimensões
 *     independentes de faturamento e de entrega física.
 *
 * Antes desta classe a semântica estava espalhada e divergente: a regra de
 * "atraso ativo" morava dentro da VIEW da listagem (`views/os/os.php`), comparava
 * apenas a data prometida com a data de hoje, e por isso apresentava como
 * atrasada uma OS `Sem Conserto` cujo compromisso estava cumprido e registrado
 * como "em_dia". A seção de edição da OS só olhava `os_finalizacoes`, exibindo
 * "Equipamento ainda não finalizado" para OS legitimamente encerradas. E o
 * formulário lia apenas a promessa ATIVA, enquanto a listagem lia a última
 * promessa histórica — a mesma OS mostrava data numa tela e vazio na outra.
 *
 * Esta classe não escreve no banco e não consulta o banco: ela INTERPRETA fatos já
 * lidos. Assim nenhuma tela, controller, model, helper ou JavaScript precisa
 * reimplementar a regra.
 *
 * O que ela NÃO faz, por determinação do proprietário:
 *  - não estabelece faturamento como requisito de encerramento operacional;
 *  - não estabelece retirada física como requisito de encerramento operacional;
 *  - não fabrica data de encerramento quando ela não é comprovada;
 *  - não converte encerramento em reparo bem-sucedido;
 *  - não apaga atraso histórico real.
 */
class Os_encerramento_operacional
{
    /** Estados não terminais do ciclo operacional. */
    public const STATUS_NAO_TERMINAIS = ['Aberto', 'Orçamento', 'Em Andamento', 'Aguardando Peças'];

    /**
     * Estados terminais do ciclo operacional. Os TRÊS encerram o compromisso
     * vigente, interrompem o atraso ativo e liberam a vaga eventualmente ocupada.
     */
    public const STATUS_TERMINAIS = ['Finalizado', 'Cancelado', 'Sem Conserto'];

    /** Resultado terminal: conclusão técnica bem-sucedida. */
    public const RESULTADO_SUCESSO_TECNICO = 'sucesso_tecnico';
    /** Resultado terminal: encerramento por decisão do cliente. */
    public const RESULTADO_CANCELAMENTO = 'cancelamento';
    /** Resultado terminal: encerramento por inviabilidade declarada pela oficina. */
    public const RESULTADO_INVIABILIDADE = 'inviabilidade';

    /**
     * As oito situações do controle de prazo determinadas pelo proprietário (§5).
     */
    public const PRAZO_ATIVO_EM_DIA = 'ativo_em_dia';                             // A
    public const PRAZO_ATIVO_ATRASADO = 'ativo_atrasado';                         // B
    public const PRAZO_ENCERRADO_ANTECIPADO = 'encerrado_antecipadamente';        // C
    public const PRAZO_ENCERRADO_NO_PRAZO = 'encerrado_no_prazo';                 // D
    public const PRAZO_ENCERRADO_COM_ATRASO = 'encerrado_com_atraso';             // E
    public const PRAZO_ENCERRADO_CANCELADO = 'encerrado_por_cancelamento';        // F
    public const PRAZO_ENCERRADO_SEM_CONSERTO = 'encerrado_sem_conserto';         // G
    public const PRAZO_ENCERRADO_SEM_CRONOLOGIA = 'encerrado_sem_cronologia';     // H
    public const PRAZO_SEM_COMPROMISSO = 'sem_compromisso';

    /** Origens possíveis da informação de encerramento. */
    public const ORIGEM_FINALIZACAO_TECNICA = 'finalizacao_tecnica';
    public const ORIGEM_COMPROMISSO_RESOLVIDO = 'compromisso_resolvido';
    public const ORIGEM_HISTORICO_STATUS = 'historico_status';
    public const ORIGEM_SEM_EVIDENCIA = 'sem_evidencia';

    /**
     * A OS está em estado terminal do ciclo operacional?
     *
     * Comparação insensível a acento e caixa, como manda o contrato dos status.
     */
    public static function ehTerminal(?string $status): bool
    {
        return self::resultadoTerminal($status) !== null;
    }

    /** A OS está em estado não terminal (ciclo ainda vigente)? */
    public static function ehNaoTerminal(?string $status): bool
    {
        $chave = self::chave($status);
        foreach (self::STATUS_NAO_TERMINAIS as $permitido) {
            if (self::chave($permitido) === $chave) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resultado terminal correspondente ao status, ou null quando o status não é
     * terminal. Encerrar o ciclo NÃO é sinônimo de reparo bem-sucedido.
     */
    public static function resultadoTerminal(?string $status): ?string
    {
        return match (self::chave($status)) {
            'finalizado' => self::RESULTADO_SUCESSO_TECNICO,
            'cancelado' => self::RESULTADO_CANCELAMENTO,
            'sem conserto' => self::RESULTADO_INVIABILIDADE,
            default => null,
        };
    }

    /** Rótulo legível do resultado terminal. */
    public static function rotuloResultadoTerminal(?string $status): string
    {
        return match (self::resultadoTerminal($status)) {
            self::RESULTADO_SUCESSO_TECNICO => 'Conclusão técnica',
            self::RESULTADO_CANCELAMENTO => 'Cancelamento pelo cliente',
            self::RESULTADO_INVIABILIDADE => 'Sem conserto declarado pela oficina',
            default => '',
        };
    }

    /**
     * Encerra-se por reparo bem-sucedido? Só `Finalizado`. Cancelamento e Sem
     * Conserto encerram o ciclo SEM sucesso técnico, e é por isso que uma
     * finalização técnica NUNCA pode ser gravada neles.
     */
    public static function ehSucessoTecnico(?string $status): bool
    {
        return self::resultadoTerminal($status) === self::RESULTADO_SUCESSO_TECNICO;
    }

    /**
     * Interrompe a contagem de atraso ativo?
     *
     * Verdadeiro para os três estados terminais. Este é o ponto que a listagem
     * não consultava e que produzia o falso atraso da OS 1296.
     */
    public static function interrompeAtrasoAtivo(?string $status): bool
    {
        return self::ehTerminal($status);
    }

    /**
     * O compromisso está encerrado, pelo estado gravado na linha?
     *
     * `ativo` é o único estado que ainda consome prazo e ocupa vaga.
     */
    public static function compromissoEncerrado(?string $estadoDoCompromisso): bool
    {
        $estado = self::chave($estadoDoCompromisso);

        return $estado !== '' && $estado !== 'ativo';
    }

    /**
     * A OS ainda consome prazo ativo? Só quando NÃO é terminal E o compromisso
     * não foi encerrado.
     */
    public static function consomePrazoAtivo(?string $statusOs, ?string $estadoDoCompromisso): bool
    {
        if (self::interrompeAtrasoAtivo($statusOs)) {
            return false;
        }

        return ! self::compromissoEncerrado($estadoDoCompromisso);
    }

    /**
     * SITUAÇÃO DO PRAZO — as oito distinções do §5, num lugar só.
     *
     * @param array<string,mixed>|null $compromisso linha de os_compromissos (ativo OU última histórica)
     * @param array<string,mixed>|object|null $os linha de `os`
     * @param string $hoje data operacional Y-m-d (fuso America/Sao_Paulo), nunca o relógio do navegador
     *
     * @return array{
     *   situacao:string, rotulo:string, atraso_ativo:bool, atraso_historico:bool,
     *   encerrado:bool, terminal:bool, resultado_terminal:?string,
     *   data_comprometida:?string, data_efetiva:?string, encerra_em:?string,
     *   cronologia_comprovada:bool, dias_de_atraso:int, consome_vaga:bool
     * }
     */
    public static function situacaoDoPrazo($compromisso, $os, string $hoje): array
    {
        $osArray = is_object($os) ? (array) $os : (array) ($os ?? []);
        $statusOs = isset($osArray['status']) ? (string) $osArray['status'] : null;
        $terminal = self::ehTerminal($statusOs);
        $resultado = self::resultadoTerminal($statusOs);

        $c = is_array($compromisso) ? $compromisso : [];
        $temCompromisso = $c !== [];

        $estadoCompromisso = isset($c['estado']) ? (string) $c['estado'] : null;
        $prometida = self::data($c['data_comprometida'] ?? null);
        // Referência legada só quando a OS nunca entrou no modelo de compromissos.
        if ($prometida === null && ! $temCompromisso) {
            $prometida = self::data($osArray['dataFinal'] ?? null);
        }
        $efetiva = self::data($c['data_efetiva'] ?? null);
        $resolvidoEm = self::data($c['resolvido_em'] ?? null);
        $encerraEm = $efetiva ?? $resolvidoEm;

        $base = [
            'situacao' => self::PRAZO_SEM_COMPROMISSO,
            'rotulo' => 'Sem compromisso registrado',
            'atraso_ativo' => false,
            'atraso_historico' => false,
            'encerrado' => false,
            'terminal' => $terminal,
            'resultado_terminal' => $resultado,
            'data_comprometida' => $prometida,
            'data_efetiva' => $efetiva,
            'encerra_em' => $encerraEm,
            'cronologia_comprovada' => false,
            'dias_de_atraso' => 0,
            'consome_vaga' => false,
        ];

        // Compromisso encerrado, ou OS em estado terminal: o atraso ativo para AQUI.
        $encerrado = $terminal || self::compromissoEncerrado($estadoCompromisso);
        $base['encerrado'] = $encerrado;
        $base['consome_vaga'] = self::consomePrazoAtivo($statusOs, $estadoCompromisso);

        if (! $encerrado) {
            // A e B: compromisso vigente.
            if ($prometida === null) {
                return $base;
            }
            $hojeNorm = self::data($hoje);
            $vencido = $hojeNorm !== null && $prometida < $hojeNorm;
            $base['situacao'] = $vencido ? self::PRAZO_ATIVO_ATRASADO : self::PRAZO_ATIVO_EM_DIA;
            $base['rotulo'] = $vencido ? 'Compromisso ativo atrasado' : 'Compromisso ativo em dia';
            $base['atraso_ativo'] = $vencido;
            $base['consome_vaga'] = true;
            if ($vencido && $hojeNorm !== null) {
                $base['dias_de_atraso'] = self::diasEntre($prometida, $hojeNorm);
            }

            return $base;
        }

        // Encerrado. O atraso ATIVO nunca mais avança daqui.
        $base['atraso_ativo'] = false;

        // F: cancelamento. Categoria própria, sem crédito fictício.
        if ($resultado === self::RESULTADO_CANCELAMENTO || self::chave($estadoCompromisso) === 'cancelado') {
            $base['situacao'] = self::PRAZO_ENCERRADO_CANCELADO;
            $base['rotulo'] = 'Compromisso encerrado por cancelamento';
            $base['cronologia_comprovada'] = $encerraEm !== null;

            return $base;
        }

        // G: Sem Conserto. A resposta técnica foi dada; a qualidade depende da
        // natureza do compromisso, e não se presume promessa cumprida.
        //
        // Quando NÃO há data comprovada, H prevalece sobre G. A diretriz do
        // proprietário é explícita: "A ausência de data histórica comprovada não
        // autoriza inventar uma data de encerramento. Nesse caso: reconhecer o
        // estado terminal quando comprovado; interromper atraso ativo indevido;
        // preservar a incerteza histórica; não atribuir pontualidade fictícia; não
        // atribuir atraso histórico fictício." Por isso a situação passa a ser
        // `encerrado_sem_cronologia`, e o resultado terminal `inviabilidade`
        // continua sendo carregado em `resultado_terminal` — nada se perde, e a
        // incerteza fica dita em vez de mascarada por uma categoria que sugeriria
        // cronologia conhecida.
        if ($resultado === self::RESULTADO_INVIABILIDADE) {
            if ($encerraEm === null) {
                $base['situacao'] = self::PRAZO_ENCERRADO_SEM_CRONOLOGIA;
                $base['rotulo'] = 'Encerrado sem conserto — cronologia histórica insuficientemente comprovada';
                $base['cronologia_comprovada'] = false;

                return $base;
            }
            $base['situacao'] = self::PRAZO_ENCERRADO_SEM_CONSERTO;
            $base['rotulo'] = 'Compromisso encerrado sem conserto';
            $base['cronologia_comprovada'] = true;
            if ($prometida !== null && $encerraEm > $prometida) {
                $base['atraso_historico'] = true;
                $base['dias_de_atraso'] = self::diasEntre($prometida, $encerraEm);
            }

            return $base;
        }

        // C, D, E e H: encerramento com apuração de pontualidade.
        if ($encerraEm === null) {
            // H: sem data comprovada não se inventa data, nem pontualidade, nem atraso.
            $base['situacao'] = self::PRAZO_ENCERRADO_SEM_CRONOLOGIA;
            $base['rotulo'] = 'Encerrado — cronologia histórica insuficientemente comprovada';
            $base['cronologia_comprovada'] = false;

            return $base;
        }

        $base['cronologia_comprovada'] = true;
        if ($prometida === null) {
            $base['situacao'] = self::PRAZO_ENCERRADO_NO_PRAZO;
            $base['rotulo'] = 'Compromisso encerrado';
            $base['cronologia_comprovada'] = false;

            return $base;
        }

        // Granularidade de data: prometido e encerrado no MESMO dia não é atraso,
        // independentemente da hora (§5, e preservando o que já foi homologado).
        if ($encerraEm < $prometida) {
            $base['situacao'] = self::PRAZO_ENCERRADO_ANTECIPADO;
            $base['rotulo'] = 'Compromisso encerrado antecipadamente';
        } elseif ($encerraEm === $prometida) {
            $base['situacao'] = self::PRAZO_ENCERRADO_NO_PRAZO;
            $base['rotulo'] = 'Compromisso encerrado no prazo';
        } else {
            $base['situacao'] = self::PRAZO_ENCERRADO_COM_ATRASO;
            $base['rotulo'] = 'Compromisso encerrado depois do prazo';
            $base['atraso_historico'] = true;
            $base['dias_de_atraso'] = self::diasEntre($prometida, $encerraEm);
        }

        return $base;
    }

    /**
     * A listagem deve marcar "promessa vencida" (atraso ATIVO) nesta OS?
     *
     * Este é o substituto canônico de `osPromessaVencida()`, que morava dentro da
     * view e comparava apenas data prometida com hoje. Devolve false para qualquer
     * OS encerrada, que é o defeito da OS 1296.
     *
     * @param array<string,mixed>|null $compromisso
     */
    public static function promessaVencida($compromisso, $os, string $hoje): bool
    {
        return self::situacaoDoPrazo($compromisso, $os, $hoje)['atraso_ativo'];
    }

    /**
     * INTERPRETAÇÃO DO ENCERRAMENTO OPERACIONAL para a tela da OS (§9).
     *
     * Recebe os fatos disponíveis e devolve o que se pode afirmar — e o que NÃO
     * se pode. Nunca fabrica data.
     *
     * @param array<string,mixed> $fatos {
     *   status?:string, finalizado_em?:?string, compromisso?:?array,
     *   encerrado_em_historico?:?string, entrega_efetiva?:?string,
     *   tem_finalizacao_tecnica?:bool, motivo_encerramento?:?string
     * }
     *
     * @return array{
     *   terminal:bool, resultado_terminal:?string, rotulo_resultado:string,
     *   situacao:string, data_encerramento:?string, origem_data:string,
     *   data_comprovada:bool, compromisso_encerrado:bool, situacao_compromisso:string,
     *   motivo:string, sucesso_tecnico:bool, mensagem:string, entrega_independente:bool
     * }
     */
    public static function interpretarEncerramento(array $fatos): array
    {
        $status = isset($fatos['status']) ? (string) $fatos['status'] : null;
        $terminal = self::ehTerminal($status);
        $resultado = self::resultadoTerminal($status);
        $compromisso = is_array($fatos['compromisso'] ?? null) ? $fatos['compromisso'] : null;

        $finalizadoEm = self::dataHora($fatos['finalizado_em'] ?? null);
        $temFinalizacao = ! empty($fatos['tem_finalizacao_tecnica']) || $finalizadoEm !== null;
        $resolvidoEm = self::dataHora(is_array($compromisso) ? ($compromisso['resolvido_em'] ?? null) : null);
        $dataEfetiva = self::data(is_array($compromisso) ? ($compromisso['data_efetiva'] ?? null) : null);
        $historicoEm = self::dataHora($fatos['encerrado_em_historico'] ?? null);

        // Precedência da evidência de data, da mais forte para a mais fraca.
        // `Finalizado` usa a finalização técnica; os demais terminais usam a
        // resolução do compromisso e, na falta, a transição no histórico de status.
        // Data de entrega e data de faturamento NÃO entram aqui: são dimensões
        // independentes e não provam a data do encerramento operacional (§7).
        $dataEncerramento = null;
        $origem = self::ORIGEM_SEM_EVIDENCIA;
        if ($resultado === self::RESULTADO_SUCESSO_TECNICO && $finalizadoEm !== null) {
            $dataEncerramento = $finalizadoEm;
            $origem = self::ORIGEM_FINALIZACAO_TECNICA;
        } elseif ($dataEfetiva !== null) {
            $dataEncerramento = $dataEfetiva;
            $origem = self::ORIGEM_COMPROMISSO_RESOLVIDO;
        } elseif ($resolvidoEm !== null) {
            $dataEncerramento = $resolvidoEm;
            $origem = self::ORIGEM_COMPROMISSO_RESOLVIDO;
        } elseif ($historicoEm !== null) {
            $dataEncerramento = $historicoEm;
            $origem = self::ORIGEM_HISTORICO_STATUS;
        } elseif ($finalizadoEm !== null) {
            $dataEncerramento = $finalizadoEm;
            $origem = self::ORIGEM_FINALIZACAO_TECNICA;
        }

        $compromissoEncerrado = self::compromissoEncerrado(is_array($compromisso) ? ($compromisso['estado'] ?? null) : null);
        $sucessoTecnico = self::ehSucessoTecnico($status);
        $motivo = trim((string) ($fatos['motivo_encerramento'] ?? ''));

        $situacaoCompromisso = $compromissoEncerrado
            ? 'Encerrado' . (is_array($compromisso) && trim((string) ($compromisso['motivo'] ?? '')) !== ''
                ? ' — ' . trim((string) $compromisso['motivo'])
                : '')
            : ($compromisso === null ? 'Sem compromisso registrado' : 'Vigente');

        return [
            'terminal' => $terminal,
            'resultado_terminal' => $resultado,
            'rotulo_resultado' => self::rotuloResultadoTerminal($status),
            'situacao' => $status !== null && trim($status) !== '' ? $status : 'Não informado',
            'data_encerramento' => $dataEncerramento,
            'origem_data' => $origem,
            'data_comprovada' => $dataEncerramento !== null,
            'compromisso_encerrado' => $compromissoEncerrado || $terminal,
            'situacao_compromisso' => $situacaoCompromisso,
            'motivo' => $motivo,
            'sucesso_tecnico' => $sucessoTecnico,
            'mensagem' => self::mensagemDeEncerramento($status, $dataEncerramento, $sucessoTecnico),
            'entrega_independente' => true,
            'tem_finalizacao_tecnica' => $temFinalizacao,
        ];
    }

    /**
     * Mensagem coerente para a tela da OS. Nunca sugere que o compromisso
     * permanece aberto aguardando o status `Finalizado` numa OS já encerrada.
     */
    public static function mensagemDeEncerramento(?string $status, ?string $dataEncerramento, bool $sucessoTecnico): string
    {
        if (! self::ehTerminal($status)) {
            return 'Ciclo operacional em aberto.';
        }

        $quando = $dataEncerramento !== null
            ? 'Encerrado em ' . self::paraBr($dataEncerramento) . '.'
            : 'Data de encerramento não comprovada historicamente — não foi registrada porque não há evidência.';

        if ($sucessoTecnico) {
            return $quando;
        }

        $resultado = self::resultadoTerminal($status);
        if ($resultado === self::RESULTADO_CANCELAMENTO) {
            return 'Ciclo operacional encerrado por cancelamento decidido pelo cliente. ' . $quando
                . ' Não representa reparo concluído.';
        }

        return 'Ciclo operacional encerrado por inviabilidade declarada pela oficina. ' . $quando
            . ' Não representa reparo concluído, e o compromisso vigente foi encerrado.';
    }

    /**
     * Classifica, para o Radar de Qualidade, o resultado de um compromisso.
     *
     * Regra universal: interromper o atraso ativo. A classificação histórica
     * depende da evidência disponível e do significado do compromisso original,
     * e encerramento NÃO equivale automaticamente a promessa cumprida (§6).
     *
     * @param array<string,mixed>|null $compromisso
     * @return array{categoria:string, avaliavel:bool, credito_de_qualidade:bool, atraso_ativo:bool, motivo:string}
     */
    public static function classificarParaQualidade($compromisso, $os, string $hoje): array
    {
        $situacao = self::situacaoDoPrazo($compromisso, $os, $hoje);
        $status = is_object($os) ? (string) (((array) $os)['status'] ?? '') : (string) ($os['status'] ?? '');
        $resultado = self::resultadoTerminal($status);

        // Cancelamento: categoria própria, identificado separadamente, sem crédito
        // fictício (T19).
        if ($resultado === self::RESULTADO_CANCELAMENTO) {
            return [
                'categoria' => 'cancelado',
                'avaliavel' => false,
                'credito_de_qualidade' => false,
                'atraso_ativo' => false,
                'motivo' => 'Cancelamento pelo cliente: categoria própria, sem crédito de pontualidade.',
            ];
        }

        // Sem Conserto: a resposta técnica FOI dada. Mede pontualidade pela
        // natureza do compromisso assumido, sem pressupor promessa cumprida.
        if ($resultado === self::RESULTADO_INVIABILIDADE) {
            if (! $situacao['cronologia_comprovada']) {
                return [
                    'categoria' => 'sem_conserto_sem_data',
                    'avaliavel' => false,
                    'credito_de_qualidade' => false,
                    'atraso_ativo' => false,
                    'motivo' => 'Sem conserto sem data comprovada de resposta: não se atribui pontualidade nem atraso.',
                ];
            }
            if ($situacao['atraso_historico']) {
                return [
                    'categoria' => 'sem_conserto_com_atraso',
                    'avaliavel' => true,
                    'credito_de_qualidade' => false,
                    'atraso_ativo' => false,
                    'motivo' => 'Sem conserto respondido depois da data prometida: atraso histórico real preservado.',
                ];
            }

            return [
                'categoria' => 'sem_conserto_no_prazo',
                'avaliavel' => true,
                'credito_de_qualidade' => true,
                'atraso_ativo' => false,
                'motivo' => 'Sem conserto respondido dentro do prazo: resposta técnica dada no prazo, preservada como cumprimento.',
            ];
        }

        return [
            'categoria' => $situacao['situacao'],
            'avaliavel' => $situacao['cronologia_comprovada'],
            'credito_de_qualidade' => in_array($situacao['situacao'], [
                self::PRAZO_ENCERRADO_ANTECIPADO,
                self::PRAZO_ENCERRADO_NO_PRAZO,
            ], true),
            'atraso_ativo' => $situacao['atraso_ativo'],
            'motivo' => $situacao['rotulo'],
        ];
    }

    /** Comparação insensível a acento, caixa e espaço excedente. */
    public static function chave(?string $valor): string
    {
        // Espaço excedente é colapsado ANTES de qualquer outra normalização, e
        // também depois: medido em laboratório que 'sem  conserto', com dois
        // espaços, atravessava sem ser reconhecido como estado terminal quando a
        // normalização era delegada a `osStatusNormalizarChave()`, que não colapsa.
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $valor));
        if ($texto === '') {
            return '';
        }
        if (function_exists('osStatusNormalizarChave')) {
            $normalizado = trim((string) preg_replace('/\s+/u', ' ', (string) osStatusNormalizarChave($texto)));
            if ($normalizado !== '') {
                return $normalizado;
            }
        }
        $semAcento = strtr($texto, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a', 'Á' => 'a', 'À' => 'a', 'Ã' => 'a', 'Â' => 'a',
            'é' => 'e', 'ê' => 'e', 'è' => 'e', 'É' => 'e', 'Ê' => 'e', 'È' => 'e',
            'í' => 'i', 'î' => 'i', 'Í' => 'i', 'Î' => 'i', 'ó' => 'o', 'õ' => 'o', 'ô' => 'o', 'Ó' => 'o', 'Õ' => 'o', 'Ô' => 'o',
            'ú' => 'u', 'û' => 'u', 'Ú' => 'u', 'Û' => 'u', 'ç' => 'c', 'Ç' => 'c',
        ]);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $semAcento)), 'UTF-8');
    }

    /** Normaliza para Y-m-d, recusando '0000-00-00' e lixo. */
    public static function data(mixed $valor): ?string
    {
        $texto = trim((string) $valor);
        if ($texto === '' || str_starts_with($texto, '0000-00-00')) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $texto, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $m[1] . '-' . $m[2] . '-' . $m[3] : null;
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $texto, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? $m[3] . '-' . $m[2] . '-' . $m[1] : null;
        }

        return null;
    }

    /** Normaliza para Y-m-d H:i:s preservando a hora quando existir. */
    public static function dataHora(mixed $valor): ?string
    {
        $texto = trim((string) $valor);
        if ($texto === '' || str_starts_with($texto, '0000-00-00')) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/', $texto, $m) === 1) {
            if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':' . ($m[6] ?? '00');
        }
        $so = self::data($texto);

        return $so;
    }

    private static function diasEntre(string $de, string $ate): int
    {
        try {
            $d1 = new DateTimeImmutable($de . ' 00:00:00', new DateTimeZone('America/Sao_Paulo'));
            $d2 = new DateTimeImmutable($ate . ' 00:00:00', new DateTimeZone('America/Sao_Paulo'));
        } catch (Exception $e) {
            return 0;
        }
        $dif = $d1->diff($d2);

        return (int) $dif->format('%r%a');
    }

    private static function paraBr(string $valor): string
    {
        $d = self::data($valor);
        if ($d === null) {
            return $valor;
        }
        $br = substr($d, 8, 2) . '/' . substr($d, 5, 2) . '/' . substr($d, 0, 4);
        $dh = self::dataHora($valor);
        if ($dh !== null && strlen($dh) > 10) {
            $br .= ' às ' . substr($dh, 11, 5);
        }

        return $br;
    }
}
