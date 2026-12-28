<?php

/**
 * Regras do painel inicial (#2847), em funções puras para serem testadas sem
 * banco nem sessão.
 */
if (! defined('PAINEL_OS_ANDAMENTO')) {
    // OS que ainda estão com a oficina (o card "OS em andamento" e a lista).
    // Aprovado saiu dos status operacionais definitivos (pertencerá ao futuro
    // módulo de orçamento), então não compõe mais este universo.
    define('PAINEL_OS_ANDAMENTO', ['Aberto', 'Em Andamento', 'Aguardando Peças']);
}

if (! defined('PAINEL_OS_ORCAMENTO')) {
    // OS na etapa de orçamento: diagnóstico, composição, comunicação,
    // negociação, aprovação ou recusa comercial pelo cliente. O antigo status
    // "Negociação" foi absorvido pela semântica ampla de "Orçamento".
    define('PAINEL_OS_ORCAMENTO', ['Orçamento']);
}

if (! defined('PAINEL_VENDAS_ABERTAS')) {
    // Vendas que ainda não foram faturadas, finalizadas nem canceladas.
    //
    // ATENÇÃO (remediação residual 2026-12-24, Unidade C): "Negociação" e
    // "Aprovado" eram status de OS e saíram da lista operacional definitiva em
    // 24/12/2026. Mantê-los aqui fazia o painel exibir abas e contadores para
    // status removidos como se ainda fossem válidos ("Aprovado 0",
    // "Negociação 0"). Os valores canônicos de vendas em aberto são os quatro
    // abaixo; eventual registro LEGADO de venda que ainda use um status removido
    // continua sendo contado e exibido por painelStatusVendasEmAberto(), para
    // nunca ocultar registro real por exclusão silenciosa.
    define('PAINEL_VENDAS_ABERTAS_CANONICAS', ['Orçamento', 'Aberto', 'Em Andamento', 'Aguardando Peças']);

    // Lista completa, preservada para leitura de registros legados de venda.
    define('PAINEL_VENDAS_ABERTAS', ['Orçamento', 'Negociação', 'Aberto', 'Aprovado', 'Em Andamento', 'Aguardando Peças']);
}

if (! defined('PAINEL_OS_ABAS')) {
    // Status mostrados como abas na seção de OS do painel (#3036), nesta ordem.
    define('PAINEL_OS_ABAS', PAINEL_OS_ANDAMENTO);
}

if (! defined('PAINEL_VENDAS_ABAS')) {
    // O filtro detalhado representa exatamente o universo do cartão aberto.
    define('PAINEL_VENDAS_ABAS', PAINEL_VENDAS_ABERTAS);
}

if (! defined('PAINEL_GRUPOS_STATUS')) {
    // Valores de ?status= das listagens que reúnem vários status (os cards do painel apontam para eles, #3037).
    define('PAINEL_GRUPOS_STATUS', [
        'andamento' => PAINEL_OS_ANDAMENTO,
        'orcamento' => PAINEL_OS_ORCAMENTO,
        'abertas' => PAINEL_VENDAS_ABERTAS,
    ]);
}

if (! defined('PAINEL_MESES')) {
    define('PAINEL_MESES', ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez']);
}

if (! function_exists('painelGrupoStatus')) {
    /**
     * Status que o filtro ?status= reúne quando o valor é um grupo (andamento,
     * orcamento, abertas); null quando é um status só.
     *
     * @return list<string>|null
     */
    function painelGrupoStatus(string $filtro): ?array
    {
        return PAINEL_GRUPOS_STATUS[$filtro] ?? null;
    }
}

if (! function_exists('painelAno')) {
    /**
     * Ano do balanço (?ano=): de 2000 até o ano que vem. Fora disso, ou
     * inválido, o ano atual.
     */
    function painelAno($valor, int $atual): int
    {
        $texto = is_scalar($valor) ? trim((string) $valor) : '';

        return ctype_digit($texto) && (int) $texto >= 2000 && (int) $texto <= $atual + 1 ? (int) $texto : $atual;
    }
}

if (! function_exists('painelSomar')) {
    /**
     * Soma das contagens dos status pedidos.
     *
     * @param  array<string, int>  $porStatus  status => quantidade
     * @param  list<string>        $status
     */
    function painelSomar(array $porStatus, array $status): int
    {
        return array_sum(array_map(static fn ($s) => (int) ($porStatus[$s] ?? 0), $status));
    }
}

if (! function_exists('painelBalanco')) {
    /**
     * Balanço mês a mês de um ano a partir das linhas agrupadas do banco
     * (mes = AAAA-MM, tipo e total), com zero nos meses sem movimento.
     * A receita líquida usa o faturamento real menos o custo histórico dos
     * componentes/itens faturados; despesas gerais ficam em série própria.
     *
     * @param  iterable<object|array>  $linhas
     * @return array{meses: list<string>, receitas: list<float>, despesas: list<float>, receita_bruta: list<float>, receita_liquida: list<float>, custos_componentes: list<float>, custos_fixos_pago: list<float>, custos_fixos_a_pagar: list<float>, inadimplencia: list<float>, saldo: list<float>}
     */
    function painelBalanco(iterable $linhas, int $ano): array
    {
        $receitas = array_fill(0, 12, 0.0);
        $despesas = array_fill(0, 12, 0.0);
        $custosComponentes = array_fill(0, 12, 0.0);
        $custosFixosPago = array_fill(0, 12, 0.0);
        $custosFixosAPagar = array_fill(0, 12, 0.0);
        $inadimplencia = array_fill(0, 12, 0.0);

        foreach ($linhas as $linha) {
            $linha = (array) $linha;
            if (! preg_match('/^(\d{4})-(\d{2})$/', (string) ($linha['mes'] ?? ''), $partes) || (int) $partes[1] !== $ano) {
                continue;
            }

            $indice = (int) $partes[2] - 1;
            if ($indice < 0 || $indice > 11) {
                continue;
            }

            $total = round((float) ($linha['total'] ?? 0), 2);
            switch ((string) ($linha['tipo'] ?? '')) {
                case 'receita':
                    $receitas[$indice] = round($receitas[$indice] + $total, 2);
                    break;
                case 'despesa':
                    $despesas[$indice] = round($despesas[$indice] + $total, 2);
                    break;
                case 'custo_os':
                case 'custo_vendas':
                    $custosComponentes[$indice] = round($custosComponentes[$indice] + $total, 2);
                    break;
                case 'custos_fixos_pago':
                    $custosFixosPago[$indice] = round($custosFixosPago[$indice] + $total, 2);
                    break;
                case 'custos_fixos_a_pagar':
                    $custosFixosAPagar[$indice] = round($custosFixosAPagar[$indice] + $total, 2);
                    break;
                case 'inadimplencia':
                    $inadimplencia[$indice] = round($inadimplencia[$indice] + $total, 2);
                    break;
            }
        }

        $receitaLiquida = array_map(
            static fn ($receita, $custo) => round($receita - $custo, 2),
            $receitas,
            $custosComponentes
        );

        return [
            'meses' => PAINEL_MESES,
            // Alias mantidos para o card "Saldo do mês" e consumidores v5.
            'receitas' => $receitas,
            'despesas' => $despesas,
            'receita_bruta' => $receitas,
            'receita_liquida' => $receitaLiquida,
            'custos_componentes' => $custosComponentes,
            'custos_fixos_pago' => $custosFixosPago,
            'custos_fixos_a_pagar' => $custosFixosAPagar,
            'inadimplencia' => $inadimplencia,
            'saldo' => array_map(static fn ($r, $d) => round($r - $d, 2), $receitas, $despesas),
        ];
    }
}

if (! function_exists('painelOsPorStatus')) {
    /**
     * Fatias do gráfico de OS por status, na ordem do fluxo da OS
     * (OS_STATUS_VARIANTES), só com os status que têm OS. Status fora da lista
     * vai no fim, em neutral.
     *
     * O valor por status (#3037), quando informado, entra em cada fatia para o
     * modo R$ do gráfico; sem ele, a fatia só tem a quantidade (valor 0).
     *
     * @param  array<string, int>    $porStatus
     * @param  array<string, float>  $valores  status => valor somado
     * @return list<array{status: string, total: int, valor: float, variante: string}>
     */
    function painelOsPorStatus(array $porStatus, array $valores = []): array
    {
        $mapaOperacional = defined('OS_STATUS_OPERACIONAIS') ? OS_STATUS_OPERACIONAIS : OS_STATUS_VARIANTES;
        $fatias = [];
        foreach ($mapaOperacional as $status => $variante) {
            if ((int) ($porStatus[$status] ?? 0) > 0) {
                $fatias[] = ['status' => $status, 'total' => (int) $porStatus[$status], 'valor' => round((float) ($valores[$status] ?? 0), 2), 'variante' => $variante];
            }
        }

        // Valores legados Faturado/Entregue e status operacionais removidos
        // (Negociação/Aprovado) não entram como status operacionais no gráfico
        // operacional do painel; continuam legíveis nas telas de histórico.
        $legadosIgnorados = defined('OS_STATUS_NAO_ATRIBUIVEIS')
            ? OS_STATUS_NAO_ATRIBUIVEIS
            : (defined('OS_STATUS_LEGADOS_NAO_OPERACIONAIS') ? OS_STATUS_LEGADOS_NAO_OPERACIONAIS : ['Faturado', 'Entregue']);
        foreach ($porStatus as $status => $total) {
            if (! array_key_exists($status, $mapaOperacional) && ! in_array((string) $status, $legadosIgnorados, true) && (int) $total > 0) {
                $fatias[] = ['status' => (string) $status !== '' ? (string) $status : 'Sem status', 'total' => (int) $total, 'valor' => round((float) ($valores[$status] ?? 0), 2), 'variante' => 'neutral'];
            }
        }

        return $fatias;
    }
}

if (! function_exists('painelAbasStatus')) {
    /**
     * Subconjunto de OS_STATUS_VARIANTES (status => variante) na ordem de
     * $status, para montar só as abas escolhidas das seções de OS/Vendas do
     * painel (#3036). Status fora de OS_STATUS_VARIANTES vai em neutral.
     *
     * @param  list<string>  $status
     * @return array<string, string>
     */
    function painelAbasStatus(array $status): array
    {
        $variantes = [];
        foreach ($status as $s) {
            $variantes[$s] = OS_STATUS_VARIANTES[$s] ?? 'neutral';
        }

        return $variantes;
    }
}

if (! function_exists('painelStatusVendasEmAberto')) {
    /**
     * Status de venda que compõem o universo "em aberto" do painel.
     *
     * Devolve sempre os canônicos (PAINEL_VENDAS_ABERTAS_CANONICAS) e acrescenta
     * um status legado/removido APENAMENTE quando existe registro real com ele.
     * Assim o painel deixa de anunciar "Aprovado 0" / "Negociação 0" como se
     * fossem status válidos, sem nunca esconder uma venda legada que exista de
     * fato — a inconsistência real aparece, a inexistente não é inventada.
     *
     * @param  array<string, int> $vendasPorStatus status => quantidade (do banco)
     * @return list<string>
     */
    function painelStatusVendasEmAberto(array $vendasPorStatus): array
    {
        $status = PAINEL_VENDAS_ABERTAS_CANONICAS;

        foreach (PAINEL_VENDAS_ABERTAS as $possivel) {
            if (in_array($possivel, $status, true)) {
                continue;
            }
            if ((int) ($vendasPorStatus[$possivel] ?? 0) > 0) {
                $status[] = $possivel;
            }
        }

        return $status;
    }
}

if (! function_exists('painelAbasVendas')) {
    /**
     * Abas da seção "Vendas em aberto" do painel: mesma regra de
     * painelStatusVendasEmAberto(), já na forma status => variante.
     *
     * @param  array<string, int> $vendasPorStatus status => quantidade (do banco)
     * @return array<string, string>
     */
    function painelAbasVendas(array $vendasPorStatus): array
    {
        return painelAbasStatus(painelStatusVendasEmAberto($vendasPorStatus));
    }
}

if (! function_exists('painelStatusAtivo')) {
    /**
     * Status da aba aberta nas seções de OS/Vendas do painel (#3036): o pedido
     * (query string) quando é um status válido; senão o primeiro status que tem
     * registro; senão o primeiro da lista. Mantém a seção sempre com uma aba
     * marcada, mesmo sem nada cadastrado.
     *
     * @param  array<string, string>  $variantes  status => variante (OS_STATUS_VARIANTES)
     * @param  array<string, int>     $contagem   status => quantidade
     * @param  mixed                  $pedido     ?status= da URL
     */
    function painelStatusAtivo(array $variantes, array $contagem, $pedido): string
    {
        $status = array_keys($variantes);
        $texto = is_scalar($pedido) ? trim((string) $pedido) : '';

        if ($texto !== '' && in_array($texto, $status, true)) {
            return $texto;
        }

        foreach ($status as $s) {
            if ((int) ($contagem[$s] ?? 0) > 0) {
                return (string) $s;
            }
        }

        return (string) ($status[0] ?? '');
    }
}

if (! function_exists('painelStatusAbas')) {
    /**
     * Abas por status das seções de OS/Vendas do painel (#3036): uma aba por
     * status na ordem do fluxo (OS_STATUS_VARIANTES), com a contagem (0 quando
     * não há registro) e qual está aberta.
     *
     * @param  array<string, string>  $variantes  status => variante
     * @param  array<string, int>     $contagem   status => quantidade
     * @return list<array{status: string, variante: string, count: int, active: bool}>
     */
    function painelStatusAbas(array $variantes, array $contagem, string $ativo): array
    {
        $abas = [];
        foreach ($variantes as $status => $variante) {
            $abas[] = [
                'status' => (string) $status,
                'variante' => (string) $variante,
                'count' => (int) ($contagem[$status] ?? 0),
                'active' => (string) $status === $ativo,
            ];
        }

        return $abas;
    }
}

if (! function_exists('painelMesIntervalo')) {
    /**
     * Início e fim do mês escolhido no gráfico de OS por status (#3037):
     * 'passado' é o mês anterior, qualquer outro valor é o mês de $hoje. O fim
     * inclui o último dia até 23:59:59 (os.dataInicial costuma ter hora).
     *
     * @return array{inicio: string, fim: string}
     */
    function painelMesIntervalo(string $mes, string $hoje): array
    {
        $ts = strtotime($hoje) ?: time();
        $base = $mes === 'passado' ? strtotime('first day of last month', $ts) : strtotime('first day of this month', $ts);

        return ['inicio' => date('Y-m-01', $base), 'fim' => date('Y-m-t', $base) . ' 23:59:59'];
    }
}

if (! function_exists('painelMesValido')) {
    /** O mês pedido quando é 'atual' ou 'passado'; senão 'atual'. */
    function painelMesValido($mes): string
    {
        return (is_scalar($mes) ? (string) $mes : '') === 'passado' ? 'passado' : 'atual';
    }
}

if (! function_exists('painelOsGrafico')) {
    /**
     * Fatias do gráfico de OS por status a partir do resumo (qtd + valor) do
     * Mapos_model::osResumoPorStatus() (#3037).
     *
     * @param  array<string, array{qtd: int, valor: float}>  $resumo
     * @return list<array{status: string, total: int, valor: float, variante: string}>
     */
    function painelOsGrafico(array $resumo): array
    {
        $contagens = [];
        $valores = [];
        foreach ($resumo as $status => $dados) {
            $contagens[$status] = (int) $dados['qtd'];
            $valores[$status] = (float) $dados['valor'];
        }

        return painelOsPorStatus($contagens, $valores);
    }
}

if (! function_exists('painelEventoDaOs')) {
    /**
     * Evento do FullCalendar para uma OS da agenda (data final). Só texto e
     * URLs: o módulo painel/painel monta o modal com textContent.
     *
     * O total segue a regra das telas de OS: o valor com desconto, quando há,
     * senão produtos + serviços.
     *
     * @param  object  $os  Linha de Mapos_model::calendario()
     */
    function painelEventoDaOs(object $os, string $urlVer, ?string $urlEditar, ?array $compromisso = null, ?string $hoje = null): array
    {
        $bruto = (float) ($os->totalProdutos ?? 0) + (float) ($os->totalServicos ?? 0);
        $total = (float) ($os->valor_desconto ?? 0) > 0 ? (float) $os->valor_desconto : $bruto;
        $pill = osStatusPill($os->status ?? null);

        $evento = [
            'id' => (string) $os->idOs,
            'title' => 'OS ' . $os->idOs . ' · ' . ($os->nomeCliente ?? 'Cliente removido'),
            'start' => substr((string) $os->dataFinal, 0, 10),
            'allDay' => true,
            'extendedProps' => [
                'numero' => (string) $os->idOs,
                'cliente' => (string) ($os->nomeCliente ?? 'Cliente removido'),
                'status' => $pill['label'],
                'variante' => $pill['variant'],
                'dataInicial' => dataBr($os->dataInicial ?? null),
                'dataFinal' => dataBr($os->dataFinal ?? null),
                'equipamento' => osTextoCurto($os->descricaoProduto ?? null, 120),
                'total' => dinheiro($total),
                'faturado' => (int) ($os->faturado ?? 0) === 1,
                // HOM-12: urgência é fato da OS e não depende de haver compromisso
                // estruturado — a listagem de feed já entrega a marca para a tela.
                'urgente' => (int) ($os->urgente ?? 0) === 1,
                'varianteEvento' => (int) ($os->urgente ?? 0) === 1 ? 'urgencia' : $pill['variant'],
                'url' => $urlVer,
                'urlEditar' => $urlEditar,
            ],
        ];

        // Situação de prazo vem do compromisso canônico, nunca de `dataFinal`
        // (previsão legada). O caller decide se enriquece; sem dados o evento
        // continua igual ao comportamento anterior.
        if ($compromisso !== null || $hoje !== null) {
            $situacao = painelCompromissoDaOs($compromisso, $os->dataFinal ?? null, $hoje ?? date('Y-m-d'));
            // Uma OS marcada como urgente pelo fluxo antigo continua visível como
            // urgência mesmo sem compromisso estruturado.
            $situacao['urgente'] = $situacao['urgente'] || (int) ($os->urgente ?? 0) === 1;
            $evento['extendedProps']['compromisso'] = $situacao;
            // HOM-12/HOM-15: a urgência é identidade visual própria, não um status.
            // O calendário pinta o evento em rosa/magenta quando ela existe, mantendo
            // o rótulo de atraso no texto — urgência e atrasado coexistem.
            $evento['extendedProps']['urgente'] = (bool) $situacao['urgente'];
            $evento['extendedProps']['atrasado'] = (bool) ($situacao['atrasado'] ?? false);
            // HOM-12: `variante` continua sendo a do STATUS (a cor própria da urgência é
            // escolhida pelo cliente a partir de `urgente`, e o status permanece
            // distinguível pela borda). Sobrescrever a variante aqui apagaria a
            // informação de status do payload, exatamente o que a restrição
            // "não modificar as cores dos status existentes" veda.
            // O modal do painel preenche campos planos por textContent; um texto
            // pronto evita que a view reimplemente a regra de rótulo.
            $evento['extendedProps']['prazo'] = painelTextoPrazoDaAgenda($situacao);
            // Fonte única de verdade da agenda: com compromisso ativo, o evento é
            // posicionado pela data prometida. Sem compromisso, nada muda (o feed
            // continua na previsão legada), então nenhuma OS existente desaparece.
            if ($situacao['origem'] === 'compromisso') {
                $evento['start'] = $situacao['prometida'];
            }
            $titulo = $evento['title'];
            $marcas = [];
            if ($situacao['urgente']) {
                $marcas[] = 'URGENTE';
            }
            if ($situacao['atrasado']) {
                $marcas[] = 'ATRASADO';
            }
            // urgência e atraso precisam aparecer juntos quando ambos existem
            if ($marcas !== []) {
                $evento['title'] = $titulo . ' · ' . implode(' + ', $marcas);
            }
        }

        return $evento;
    }
}

if (! function_exists('painelCompromissoDaOs')) {
    /**
     * Situação de prazo de uma OS para a agenda, derivada do compromisso canônico
     * (nunca de `os.dataFinal`, que é a previsão legada). Sem compromisso ativo a
     * OS aparece como "sem compromisso definido" — nunca como "em dia" inventado.
     *
     * @param  array<string,mixed>|null  $compromisso  linha ativa de os_compromissos
     * @param  ?string  $dataFinal  previsão legada, usada só para rotular legado
     * @param  string  $hoje  Y-m-d do fuso operacional
     * @return array<string,string|bool|null>
     */
    function painelCompromissoDaOs(?array $compromisso, ?string $dataFinal, string $hoje): array
    {
        // Bibliotecas do CI3 não têm autoload de classe: o helper é carregado em
        // qualquer tela e precisa da função pura de data disponível aqui.
        require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
        // Normaliza antes de comparar: string que não é data (dado legado ou
        // corrompido) não pode virar "em dia" por comparação lexicográfica.
        $prazo = Os_compromisso_prazo::normalizarData($compromisso['data_comprometida'] ?? null);
        if ($prazo === null) {
            $legado = Os_compromisso_prazo::normalizarData($dataFinal);

            return [
                'estado' => 'sem_compromisso',
                'rotulo' => 'Sem compromisso definido',
                'urgente' => false,
                'atrasado' => false,
                'venceHoje' => false,
                'prometida' => null,
                'prometidaBr' => null,
                'origem' => $legado !== null ? 'previsao_legada' : 'nenhuma',
                'etapa' => null,
            ];
        }
        $urgente = (string) ($compromisso['urgencia'] ?? '') === 'urgente';
        $atrasado = $prazo < $hoje;
        $venceHoje = $prazo === $hoje;
        $estado = $atrasado ? 'atrasado' : ($venceHoje ? 'vence_hoje' : 'em_dia');
        $rotulos = [
            'atrasado' => 'Atrasado',
            'vence_hoje' => 'Vence hoje',
            'em_dia' => 'Em dia',
        ];

        return [
            'estado' => $estado,
            'rotulo' => $rotulos[$estado],
            'urgente' => $urgente,
            'atrasado' => $atrasado,
            'venceHoje' => $venceHoje,
            'prometida' => $prazo,
            'prometidaBr' => dataBr($prazo),
            'origem' => 'compromisso',
            'etapa' => isset($compromisso['etapa']) ? (string) $compromisso['etapa'] : null,
        ];
    }
}

if (! function_exists('painelTextoPrazoDaAgenda')) {
    /**
     * Frase curta de prazo para a agenda/modal. Urgência e atraso são informados
     * juntos quando ambos existem, e nunca dependem só de cor (T18).
     *
     * @param  array<string,mixed>  $situacao  saída de painelCompromissoDaOs()
     */
    function painelTextoPrazoDaAgenda(array $situacao): string
    {
        if (($situacao['origem'] ?? '') !== 'compromisso') {
            return (string) ($situacao['rotulo'] ?? 'Sem compromisso definido');
        }
        $partes = [(string) ($situacao['rotulo'] ?? '')];
        if (! empty($situacao['urgente'])) {
            $partes[] = 'urgente';
        }
        if (! empty($situacao['prometidaBr'])) {
            $partes[] = 'prometida em ' . $situacao['prometidaBr'];
        }
        $partes = array_values(array_filter($partes, static fn (string $p): bool => $p !== ''));

        return implode(' · ', $partes);
    }
}

if (! function_exists('painelRadarQualidade')) {
    /**
     * Apresentação do Radar de Qualidade a partir do agregado canônico do serviço.
     *
     * Não calcula nada: só traduz. Por isso a amostra insuficiente continua
     * aparecendo como "Sem dados suficientes" (nunca 100% fictício, T48) e os
     * percentuais vêm prontos do serviço com numerador e denominador.
     *
     * @param  array<string,mixed>|null  $agregado
     * @return array<string,mixed>|null
     */
    function painelRadarQualidade(?array $agregado): ?array
    {
        if ($agregado === null || ! isset($agregado['pontualidade_tecnica'], $agregado['confiabilidade_atendimento'])) {
            return null;
        }
        $medidor = static function (array $ind, string $rotulo) use ($agregado): array {
            $semDados = (bool) ($agregado['sem_dados'] ?? false);
            $reduzida = (bool) ($agregado['amostra_reduzida'] ?? false);
            $percentual = $ind['percentual'] ?? null;

            return [
                'rotulo' => $rotulo,
                'percentual' => $percentual,
                // HOM-13: com 1+ avaliável o número REAL aparece; só com zero
                // avaliáveis é "Sem dados suficientes". Amostra reduzida é aviso
                // que acompanha o número, nunca substituto dele.
                'valorTexto' => $semDados || $percentual === null
                    ? 'Sem dados suficientes'
                    : number_format((float) $percentual, 1, ',', '.') . '%',
                'numerador' => (int) ($ind['numerador'] ?? 0),
                'denominador' => (int) ($ind['denominador'] ?? 0),
                'amostra_reduzida' => $reduzida,
                'formula' => (string) ($ind['formula'] ?? ''),
                'meta' => isset($ind['meta']) ? (float) $ind['meta'] : null,
                'variante' => $semDados || $percentual === null
                    ? 'neutral'
                    : ($percentual >= 90 ? 'success' : ($percentual >= 70 ? 'warning' : 'danger')),
            ];
        };
        $balde = (array) ($agregado['distribuicao'] ?? []);
        $rotulos = [
            'adiantado' => 'Cumprido antecipadamente',
            'em_dia' => 'Cumprido na data prometida',
            'renegociado_tempestivo' => 'Renegociado a tempo, com acordo',
            'atrasado' => 'Cumprido com atraso',
            'renegociado_tardio' => 'Renegociação após o vencimento',
            'vencido_sem_resposta' => 'Vencido sem resposta tempestiva',
            'cancelado' => 'Cancelado (categoria separada)',
            'pendente_no_prazo' => 'Ainda pendente dentro do prazo',
            'sem_prova' => 'Sem evidência de cumprimento',
        ];
        $distribuicao = [];
        foreach ($rotulos as $chave => $rotulo) {
            if (isset($balde[$chave]) && (int) $balde[$chave] > 0) {
                $distribuicao[] = ['chave' => $chave, 'rotulo' => $rotulo, 'total' => (int) $balde[$chave]];
            }
        }

        return [
            'pontualidade' => $medidor((array) $agregado['pontualidade_tecnica'], 'Pontualidade técnica'),
            'confiabilidade' => $medidor((array) $agregado['confiabilidade_atendimento'], 'Confiabilidade no atendimento'),
            'sem_dados' => (bool) ($agregado['sem_dados'] ?? false),
            'amostra_reduzida' => (bool) ($agregado['amostra_reduzida'] ?? false),
            'rotulo_amostra' => (string) ($agregado['rotulo_amostra'] ?? ''),
            'periodo' => (array) ($agregado['periodo'] ?? []),
            'distribuicao' => $distribuicao,
            'excluidos' => (array) ($agregado['excluidos'] ?? []),
            'antecipacao_media' => $agregado['antecipacao_media_dias_uteis'] ?? null,
            'atraso_medio' => $agregado['atraso_medio_dias_uteis'] ?? null,
            'urgentes' => (int) ($agregado['urgencia']['urgentes'] ?? 0),
            'referencia' => (string) ($agregado['referencia'] ?? ''),
        ];
    }
}

if (! function_exists('painelDataPorExtenso')) {
    /** "quinta-feira, 9 de outubro de 2026" (sem depender da extensão intl). */
    function painelDataPorExtenso(string $ymd): string
    {
        $instante = strtotime($ymd);
        if ($instante === false) {
            return '';
        }

        $dias = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
        $meses = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

        return $dias[(int) date('w', $instante)] . ', ' . (int) date('j', $instante) . ' de ' . $meses[(int) date('n', $instante) - 1] . ' de ' . date('Y', $instante);
    }
}

if (! function_exists('painelIndicadorUrgenciaDia')) {
    /**
     * Indicador visual de urgência do resumo diário da agenda.
     *
     * É o único fragmento de HTML confiável do resumo: o raio magenta (símbolo
     * `zap` do sprite Lucide) mais a contagem. Recebe um inteiro já resolvido,
     * então o único valor dinâmico é numérico e ainda assim passa por e().
     *
     * @return HtmlSeguro|null null quando não há urgência no dia
     */
    function painelIndicadorUrgenciaDia(int $urgentes): ?HtmlSeguro
    {
        if ($urgentes < 1) {
            return null;
        }

        return new HtmlSeguro(
            '<span class="inline-flex items-center gap-1 rounded-full bg-urgencia-soft px-2 py-0.5 font-medium text-urgencia-ink" title="OS urgente neste dia">'
            . '<svg width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true" class="shrink-0"><use href="'
            . e(iconeSpriteHref('zap'))
            . '"></use></svg>'
            . e((string) $urgentes) . ' urgente(s)</span>'
        );
    }
}

if (! function_exists('painelResumoAgendaHtml')) {
    /**
     * Linha-resumo da agenda do painel ("3 compromissos hoje · 3 de 3 vagas
     * usadas · [raio] 1 urgente · 4 vencidos sem resposta").
     *
     * BUG-AGENDA-01: a versão anterior fazia `e(implode(' · ', [...]))` com um
     * HtmlSeguro dentro do array. O implode() converte o objeto em string crua
     * (Stringable::__toString) e o e() do conjunto escapava a marcação confiável
     * junto com os textos — o span e o svg apareciam como código literal na
     * tela sempre que havia OS urgente no dia.
     *
     * Aqui a separação é explícita: cada texto dinâmico é escapado
     * individualmente com e(); números são coagidos a int; e o único componente
     * visual confiável (o indicador de urgência) entra como HtmlSeguro já
     * montado. A junção acontece depois, sobre partes comprovadamente seguras,
     * e o resultado volta marcado como HtmlSeguro — em nenhum momento texto do
     * usuário é impresso sem escape.
     *
     * @param  array<string,mixed> $resumo retorno de Os_compromisso_service::resumoDoDia()
     */
    function painelResumoAgendaHtml(array $resumo): HtmlSeguro
    {
        $diaUtil = ! empty($resumo['dia_util']);
        $programado = (int) ($resumo['programado'] ?? 0);
        $capacidade = (int) ($resumo['capacidade'] ?? 0);
        $vagas = (int) ($resumo['vagas'] ?? 0);
        $capacidadeValida = ! empty($resumo['capacidade_valida']);
        $urgentes = (int) ($resumo['urgentes'] ?? 0);
        $vencidos = (int) ($resumo['vencidos'] ?? 0);
        $aguardandoRetirada = (int) ($resumo['aguardando_retirada'] ?? 0);

        /** Partes já seguras: texto passa por e(), HTML confiável já vem montado. */
        $partes = [];

        if (! $diaUtil) {
            $partes[] = e('Hoje é fim de semana (sem reservas normais)');
        }

        $partes[] = $programado > 0
            ? e($programado . ' compromisso(s) hoje')
            : e('Nenhum compromisso prometido hoje');

        // vagas só fazem sentido num dia útil com capacidade válida:
        // num fim de semana "0 vagas" não significa agenda cheia
        if ($diaUtil && $capacidade > 0 && $capacidadeValida) {
            $partes[] = e(($capacidade - $vagas) . ' de ' . $capacidade . ' vagas usadas');
        }

        if ($diaUtil && $vagas > 0) {
            $partes[] = e($vagas . ' vaga(s) livre(s)');
        }

        // HOM-12: a urgência tem identidade visual própria também na agenda
        // diária, com texto (não só cor). Este é o único trecho de HTML
        // confiável da linha e por isso é composto fora do e() do conjunto.
        $indicadorUrgencia = painelIndicadorUrgenciaDia($urgentes);
        if ($indicadorUrgencia !== null) {
            $partes[] = (string) $indicadorUrgencia;
        }

        if ($vencidos > 0) {
            $partes[] = e($vencidos . ' vencido(s) sem resposta');
        }

        if ($aguardandoRetirada > 0) {
            $partes[] = e($aguardandoRetirada . ' aguardando retirada');
        }

        return new HtmlSeguro(implode(' · ', $partes));
    }
}
