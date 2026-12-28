<?php

/**
 * Status de OS e vendas como pill-status (DESIGN.md: estado sempre com a
 * palavra). Cada status das OS tem cor própria (#3044) para leitura rápida.
 *
 *     component('pill-status', osStatusPill($os->status))
 *
 * ARQUITETURALMENTE (refinamento operacional 2026-12-24) a OS tem exatamente
 * SETE status operacionais definitivos. Negociação e Aprovado foram REMOVIDOS
 * da lista operacional: esses conceitos pertencerão a um futuro módulo de
 * orçamento, negociação comercial e aprovação digital pelo cliente, que ainda
 * não existe. Faturamento (operação financeira real) e Entrega física (saída
 * do equipamento) continuam sendo dimensões independentes e NÃO fazem parte
 * dos status operacionais selecionáveis.
 *
 * As palavras removidas continuam reconhecidas para LEITURA de histórico
 * (OS_STATUS_VARIANTES, OS_STATUS_LIST_CLASSES, osStatusCorCalendario) — o que
 * se proíbe é a NOVA ATRIBUIÇÃO.
 */
if (! defined('OS_STATUS_OPERACIONAIS')) {
    /**
     * Os 7 status operacionais definitivos da OS, na ordem canônica do fluxo:
     * etapa inicial -> etapa intermediária -> etapa final.
     */
    define('OS_STATUS_OPERACIONAIS', [
        'Aberto' => 'success',
        'Orçamento' => 'neutral',
        'Em Andamento' => 'progress',
        'Aguardando Peças' => 'warning',
        'Finalizado' => 'azulescuro',
        'Cancelado' => 'danger',
        'Sem Conserto' => 'danger',
    ]);
}

if (! defined('OS_STATUS_OPERACIONAIS_IDS')) {
    define('OS_STATUS_OPERACIONAIS_IDS', array_keys(OS_STATUS_OPERACIONAIS));
}

if (! defined('OS_STATUS_OPERACIONAIS_ORDEM')) {
    /** Ordem canônica explícita dos 7 status operacionais definitivos. */
    define('OS_STATUS_OPERACIONAIS_ORDEM', [
        'Aberto',
        'Orçamento',
        'Em Andamento',
        'Aguardando Peças',
        'Finalizado',
        'Cancelado',
        'Sem Conserto',
    ]);
}

if (! defined('OS_STATUS_OPERACIONAIS_ETAPAS')) {
    /**
     * Agrupamento didático dos 7 status operacionais definitivos.
     *
     * etapa_inicial:        Aberto — equipamento recebido e ordem registrada.
     * etapa_intermediaria:  Orçamento (diagnóstico, composição do orçamento,
     *                       comunicação, negociação, aprovação ou recusa
     *                       comercial pelo cliente), Em Andamento (trabalho
     *                       técnico) e Aguardando Peças.
     * etapa_final:          Finalizado (tecnicamente concluído com sucesso),
     *                       Cancelado (encerrado por decisão do cliente) e
     *                       Sem Conserto (encerrado por decisão técnica ou
     *                       comercial da oficina).
     */
    define('OS_STATUS_OPERACIONAIS_ETAPAS', [
        'etapa_inicial' => ['Aberto'],
        'etapa_intermediaria' => ['Orçamento', 'Em Andamento', 'Aguardando Peças'],
        'etapa_final' => ['Finalizado', 'Cancelado', 'Sem Conserto'],
    ]);
}

if (! defined('OS_STATUS_LEGADOS_NAO_OPERACIONAIS')) {
    // Valores antigos reconhecidos apenas para interpretação de legado e histórico.
    // Nunca podem ser selecionados nem atribuídos como status operacional.
    define('OS_STATUS_LEGADOS_NAO_OPERACIONAIS', ['Faturado', 'Entregue']);
}

if (! defined('OS_STATUS_REMOVIDOS_NAO_ATRIBUIVEIS')) {
    /**
     * Status que ERAM operacionais e foram removidos da lista definitiva.
     * Continuam reconhecidos para leitura de histórico e para preservação
     * documental, mas NUNCA podem receber nova atribuição por formulário,
     * POST direto, API, portal do cliente ou qualquer outro caminho de escrita.
     *
     * Negociação e Aprovado serão tratados futuramente dentro de um módulo
     * específico de orçamento, negociação comercial e aprovação digital pelo
     * cliente. Isto é independente da negociação de datas prometidas da OS,
     * que é uma atividade legítima e permanece intacta.
     */
    define('OS_STATUS_REMOVIDOS_NAO_ATRIBUIVEIS', ['Negociação', 'Aprovado']);
}

if (! defined('OS_STATUS_NAO_ATRIBUIVEIS')) {
    // União de tudo que não pode receber nova atribuição como status operacional.
    define('OS_STATUS_NAO_ATRIBUIVEIS', array_merge(OS_STATUS_LEGADOS_NAO_OPERACIONAIS, OS_STATUS_REMOVIDOS_NAO_ATRIBUIVEIS));
}

if (! function_exists('osStatusOperacionalValido')) {
    /** Diz se o valor é um dos 7 status operacionais definitivos da OS. */
    function osStatusOperacionalValido(?string $status): bool
    {
        $status = trim((string) $status);
        return in_array($status, OS_STATUS_OPERACIONAIS_IDS, true);
    }

    /**
     * Diz se o valor corresponde a um dos 7 status operacionais definitivos
     * independentente de caixa e de acentuação ("orcamento", "AGUARDANDO PECAS").
     * Serve para DETECTAR a intenção do operador; a forma canônica é sempre a de
     * OS_STATUS_OPERACIONAIS_IDS.
     */
    function osStatusOperacionalEquivalente(?string $status): ?string
    {
        $norm = osStatusNormalizarChave($status);
        foreach (OS_STATUS_OPERACIONAIS_ORDEM as $canonico) {
            if ($norm === osStatusNormalizarChave($canonico)) {
                return $canonico;
            }
        }

        return null;
    }
}

if (! function_exists('osStatusNormalizarChave')) {
    /**
     * Normaliza um status para COMPARAÇÃO: minúsculas, sem acentos e sem
     * espaços nas pontas. Impede que uma variação de grafia ("Negociacao",
     * "NEGOCIAÇÃO", "entregue") atravesse a validação por POST direto, API ou
     * qualquer outro caminho de escrita. NUNCA é usada para gravar ou exibir.
     */
    function osStatusNormalizarChave(?string $status): string
    {
        $texto = mb_strtolower(trim((string) $status), 'UTF-8');

        return strtr($texto, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
            'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i',
            'ó' => 'o', 'õ' => 'o', 'ô' => 'o', 'ò' => 'o', 'ö' => 'o',
            'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
    }
}

if (! function_exists('osStatusLegadoNaoOperacional')) {
    /** Diz se o valor corresponde a um status legado removido da lista operacional (Faturado / Entregue). */
    function osStatusLegadoNaoOperacional(?string $status): bool
    {
        $norm = osStatusNormalizarChave($status);
        return $norm === 'faturado' || $norm === 'entregue';
    }
}

if (! function_exists('osStatusRemovidoNaoAtribuivel')) {
    /**
     * Diz se o valor é um status operacional REMOVIDO da lista definitiva
     * (Negociação / Aprovado). É reconhecido para leitura histórica, mas uma
     * nova atribuição deve ser recusada.
     */
    function osStatusRemovidoNaoAtribuivel(?string $status): bool
    {
        $norm = osStatusNormalizarChave($status);
        foreach (OS_STATUS_REMOVIDOS_NAO_ATRIBUIVEIS as $removido) {
            if ($norm === osStatusNormalizarChave($removido)) {
                return true;
            }
        }

        return false;
    }
}

if (! function_exists('osStatusNaoAtribuivel')) {
    /**
     * Diz se o valor é um status que NÃO pode receber nova atribuição como
     * status operacional da OS: legados (Faturado, Entregue) ou removidos
     * (Negociação, Aprovado).
     */
    function osStatusNaoAtribuivel(?string $status): bool
    {
        return osStatusLegadoNaoOperacional($status) || osStatusRemovidoNaoAtribuivel($status);
    }
}

if (! function_exists('osMensagemStatusNaoAtribuivel')) {
    /** Mensagem canônica de recusa para status que não pode ser atribuído à OS. */
    function osMensagemStatusNaoAtribuivel(?string $status): string
    {
        if (osStatusRemovidoNaoAtribuivel($status)) {
            return 'Negociação e Aprovado não são mais status operacionais da OS. Escolha um dos 7 status operacionais válidos; a negociação comercial e a aprovação do cliente serão tratadas no módulo de orçamento.';
        }

        return 'Faturado e Entregue não são status operacionais. Escolha um dos 7 status operacionais válidos; faturamento e entrega devem ser registrados pelas ações próprias.';
    }
}

if (! function_exists('osStatusHistoricoReconhecido')) {
    /**
     * Diz se o valor é qualquer status de OS já reconhecido pelo sistema —
     * os 7 operacionais atuais, os legados (Faturado/Entregue) e os removidos
     * (Negociação/Aprovado). Serve para interpretar HISTÓRICO sem jamais
     * confundir com a lista de valores atribuíveis hoje.
     */
    function osStatusHistoricoReconhecido(?string $status): bool
    {
        $status = trim((string) $status);
        if ($status === '') {
            return false;
        }
        if (in_array($status, OS_STATUS_OPERACIONAIS_IDS, true)) {
            return true;
        }

        return osStatusNaoAtribuivel($status);
    }
}

if (! function_exists('osStatusExibicaoHistorica')) {
    /**
     * Rótulo de EXIBIÇÃO de um status de OS, preservando o valor histórico.
     *
     * Um status removido da lista operacional (Negociação / Aprovado) ou legado
     * (Faturado / Entregue) continua sendo exibido com o próprio nome — a
     * informação documental nunca é apagada nem reescrita. O rótulo apenas
     * sinaliza, para quem lê, que aquele valor é histórico e não pode mais ser
     * atribuído a uma OS.
     *
     * Isto NÃO converte nem normaliza registro algum: é somente apresentação.
     */
    function osStatusExibicaoHistorica(?string $status): string
    {
        $status = trim((string) $status);
        if ($status === '') {
            return '';
        }
        if (osStatusOperacionalValido($status)) {
            return $status;
        }
        if (osStatusRemovidoNaoAtribuivel($status)) {
            return $status . ' (histórico)';
        }
        if (osStatusLegadoNaoOperacional($status)) {
            return $status . ' (legado)';
        }

        return $status;
    }
}

if (! function_exists('osStatusOperacionaisOpcoes')) {
    /** Opções dos 7 status operacionais definitivos (chave => rótulo), na ordem canônica. */
    function osStatusOperacionaisOpcoes(): array
    {
        $opcoes = [];
        foreach (OS_STATUS_OPERACIONAIS_ORDEM as $status) {
            $opcoes[$status] = $status;
        }

        return $opcoes;
    }
}

if (! function_exists('osStatusOperacionaisPorEtapa')) {
    /**
     * Os 7 status operacionais definitivos agrupados por etapa, para
     * <optgroup> nos formulários.
     *
     * @return array<string, array{rotulo: string, opcoes: array<string,string>}>
     */
    function osStatusOperacionaisPorEtapa(): array
    {
        $rotulos = [
            'etapa_inicial' => 'Etapa inicial',
            'etapa_intermediaria' => 'Etapa intermediária',
            'etapa_final' => 'Etapa final',
        ];
        $grupos = [];
        foreach (OS_STATUS_OPERACIONAIS_ETAPAS as $chave => $status) {
            $opcoes = [];
            foreach ($status as $s) {
                $opcoes[$s] = $s;
            }
            $grupos[$chave] = ['rotulo' => $rotulos[$chave] ?? $chave, 'opcoes' => $opcoes];
        }

        return $grupos;
    }
}

if (! defined('OS_STATUS_VARIANTES')) {
    // Todos os status de OS historicamente reconhecidos, com cor própria por
    // status (#3044) para leitura rápida: além das semânticas, azul-escuro
    // (Finalizado) e roxo (Faturado). Inclui Faturado, Entregue, Negociação e
    // Aprovado porque registros históricos e o módulo de Vendas ainda os
    // exibem — presença aqui NÃO significa que possam ser atribuídos a uma OS.
    define('OS_STATUS_VARIANTES', [
        'Orçamento' => 'neutral',
        'Negociação' => 'warning',
        'Aberto' => 'success',
        'Aprovado' => 'info',
        'Em Andamento' => 'progress',
        'Aguardando Peças' => 'warning',
        'Finalizado' => 'azulescuro',
        'Faturado' => 'roxo',
        'Cancelado' => 'danger',
        'Entregue' => 'success',
        'Sem Conserto' => 'danger',
    ]);
}

if (! function_exists('osStatusPill')) {
    /**
     * Props do pill-status para o status de uma OS. Status desconhecido
     * aparece como está, em neutral.
     *
     * @return array{label: string, variant: string}
     */
    function osStatusPill(?string $status): array
    {
        $status = trim((string) $status);

        return ['label' => $status !== '' ? $status : 'Sem status', 'variant' => OS_STATUS_VARIANTES[$status] ?? 'neutral'];
    }
}

if (! defined('OS_STATUS_LIST_CLASSES')) {
    // A listagem de OS recupera a família cromática do LIVE legado sem
    // alterar a paleta semântica usada pelos demais módulos v5. As classes de
    // Negociação e Aprovado permanecem para que ocorrências históricas ainda
    // apareçam com a cor original.
    define('OS_STATUS_LIST_CLASSES', [
        'Orçamento' => 'os-status-pill--orcamento',
        'Negociação' => 'os-status-pill--negociacao',
        'Aberto' => 'os-status-pill--aberto',
        'Aprovado' => 'os-status-pill--aprovado',
        'Em Andamento' => 'os-status-pill--em-andamento',
        'Aguardando Peças' => 'os-status-pill--aguardando-pecas',
        'Finalizado' => 'os-status-pill--finalizado',
        'Faturado' => 'os-status-pill--faturado',
        'Cancelado' => 'os-status-pill--cancelado',
        'Entregue' => 'os-status-pill--entregue',
        'Sem Conserto' => 'os-status-pill--sem-conserto',
    ]);
}

if (! function_exists('osStatusListPill')) {
    /**
     * Paleta específica da tabela de OS, preservando os demais pill-status v5.
     *
     * @return array{label: string, variant: string, class: string, dot: bool}
     */
    function osStatusCorCalendario(?string $status): string
    {
        return match (trim((string) $status)) {
            'Aberto' => '#00cd00',
            'Aprovado' => '#0d6efd',
            'Negociação' => '#AEB404',
            'Em Andamento' => '#436eee',
            'Orçamento' => '#CDB380',
            'Aguardando Peças' => '#FF7F00',
            'Finalizado' => '#256',
            'Faturado' => '#B266FF',
            'Entregue' => '#17a2b8',
            'Cancelado' => '#CD0000',
            'Sem Conserto' => '#f78da7',
            default => '#E0E4CC',
        };
    }

    function osStatusListPill(?string $status, bool $revisaoPendente = false): array
    {
        $pill = osStatusPill($status);
        $chave = trim((string) $status);

        if ($revisaoPendente && osStatusLegadoNaoOperacional($chave)) {
            return [
                'label' => $chave . ' (revisar)',
                'variant' => $pill['variant'],
                'class' => trim((OS_STATUS_LIST_CLASSES[$chave] ?? '') . ' os-status-pill--revisao'),
                'dot' => false,
                'attrs' => ['title' => 'Status legado ' . $chave . ' sem histórico conclusivo. Abra a OS para revisar e definir o status operacional real.'],
            ];
        }

        // Ocorrência histórica de um status operacional removido (Negociação /
        // Aprovado) continua legível, mas sinalizada como histórico para que
        // ninguém a confunda com um status atribuível hoje.
        if (osStatusRemovidoNaoAtribuivel($chave)) {
            return $pill + [
                'class' => trim((OS_STATUS_LIST_CLASSES[$chave] ?? '') . ' os-status-pill--historico'),
                'dot' => false,
                'attrs' => ['title' => 'Status histórico ' . $chave . '. Não faz mais parte dos status operacionais da OS; o registro é preservado e um dos 7 status atuais deve ser escolhido.'],
            ];
        }

        return $pill + [
            'class' => OS_STATUS_LIST_CLASSES[$chave] ?? '',
            'dot' => false,
        ];
    }
}

if (! function_exists('vendaFaturadaPill')) {
    /**
     * @return array{label: string, variant: string}
     */
    function vendaFaturadaPill($faturado): array
    {
        return (int) $faturado === 1 ? ['label' => 'Faturada', 'variant' => 'success'] : ['label' => 'Em aberto', 'variant' => 'warning'];
    }
}

if (! function_exists('dinheiro')) {
    /** Valor em reais: "R$ 1.234,50". */
    function dinheiro($valor): string
    {
        return 'R$ ' . number_format((float) $valor, 2, ',', '.');
    }
}

if (! function_exists('dataBr')) {
    /** Data AAAA-MM-DD (ou data e hora) em DD/MM/AAAA; vazio para data vazia ou zerada. */
    function dataBr(?string $data): string
    {
        $data = trim((string) $data);
        if ($data === '' || str_starts_with($data, '0000-00-00')) {
            return '';
        }

        $instante = strtotime($data);

        return $instante === false ? '' : date('d/m/Y', $instante);
    }
}

if (! function_exists('valorDecimal')) {
    /**
     * Valor digitado ("1.234,56", "1234,56" ou "1234.56") em decimal para o
     * banco ("1234.56"), ou null se não for um valor válido. Com vírgula, o
     * ponto é separador de milhar; sem vírgula, o ponto é o decimal.
     *
     * $digitosInteiros é o limite da coluna: DECIMAL(10,2) guarda 8 dígitos
     * antes da vírgula (até 99.999.999,99). Acima disso o MySQL sem modo
     * estrito cortaria o valor em silêncio, então ele é recusado aqui.
     */
    function valorDecimal($valor, int $digitosInteiros = 8): ?string
    {
        if (! is_string($valor) && ! is_numeric($valor)) {
            return null;
        }

        $texto = str_replace(['R$', ' ', "\u{00A0}"], '', trim((string) $valor));
        if (str_contains($texto, ',')) {
            $texto = str_replace(['.', ','], ['', '.'], $texto);
        }

        if (! preg_match('/^(\d+)(\.\d{1,2})?$/', $texto, $partes) || strlen(ltrim($partes[1], '0')) > $digitosInteiros) {
            return null;
        }

        return number_format((float) $texto, 2, '.', '');
    }
}
