<?php

/**
 * COMPATIBILIDADE DOS STATUS LEGADOS EXISTENTES NO LIVE.
 *
 * Missão KVM4_MAPOS_STAGING_FINAL_RESIDUAL_REMEDIATION, Unidade D.
 *
 * Contexto: o STAGING não tem nenhuma OS com os status `Negociação` e
 * `Aprovado`, mas o LIVE tem — o proprietário apresentou a OS 1360, no LIVE,
 * com status `Aprovado`. Portanto a ausência no STAGING NÃO representa a
 * situação real, e a futura promoção precisa de um instrumento próprio para
 * tratar esses registros sobre a base real do LIVE.
 *
 * Este motor é PURO: recebe fatos já lidos do banco e devolve uma avaliação.
 * Não consulta banco, não escreve nada, não altera status.
 *
 * Regras que ele respeita, todas vindas da diretriz do proprietário:
 *
 *  - NÃO existe mapeamento universal `Aprovado = Finalizado`.
 *  - NÃO se presume execução ou conclusão técnica que não esteja documentada.
 *  - `Negociação` pode corresponder a `Orçamento` quando o contexto confirma
 *    negociação comercial em andamento.
 *  - `Aprovado` é avaliado caso a caso: pode continuar em orçamento, estar
 *    aguardando início do trabalho, estar em andamento, estar aguardando peças
 *    ou ter outro resultado operacional COMPROVADO.
 *  - Só se classifica quando há evidência suficiente. Na dúvida, o status
 *    original é preservado em trilha legada e a necessidade de revisão é
 *    indicada.
 *  - Um status legado incompatível NUNCA impede edição ou regularização
 *    legítima: `permite_edicao_normal` é sempre verdadeiro.
 */
class Os_status_legado_compatibilidade
{
    public const CATEGORIA_COMPATIVEL = 'compativel';
    public const CATEGORIA_NEGOCIACAO = 'negociacao';
    public const CATEGORIA_APROVADO = 'aprovado';
    public const CATEGORIA_FATURADO_LEGADO = 'faturado_legado';
    public const CATEGORIA_ENTREGUE_LEGADO = 'entregue_legado';
    public const CATEGORIA_OUTRO_INCOMPATIVEL = 'outro_incompativel';

    /** Ações propostas — nenhuma delas é executada por este motor. */
    public const ACAO_NENHUMA = 'nenhuma';
    public const ACAO_CLASSIFICAR_COM_EVIDENCIA = 'classificar_com_evidencia';
    public const ACAO_REVISAO_MANUAL = 'revisao_manual';
    public const ACAO_RECUPERACAO_HISTORICA = 'recuperacao_historica';
    public const ACAO_PRESERVAR_E_REVISAR = 'preservar_original_e_revisar';

    /**
     * Avalia uma OS a partir dos fatos lidos do banco.
     *
     * @param array<string,mixed> $fatos
     * @return array{
     *   os_id:int, status_legado:string, compativel:bool, categoria:string,
     *   status_proposto:?string, confianca:string, evidencia:string,
     *   requer_revisao_manual:bool, acao_proposta:string,
     *   permite_edicao_normal:bool, preservar_status_original:bool,
     *   sinais:array<string,bool>
     * }
     */
    public static function avaliar(array $fatos): array
    {
        $status = trim((string) ($fatos['status'] ?? ''));
        $osId = (int) ($fatos['os_id'] ?? 0);

        $base = [
            'os_id' => $osId,
            'status_legado' => $status,
            'compativel' => false,
            'categoria' => self::CATEGORIA_OUTRO_INCOMPATIVEL,
            'status_proposto' => null,
            'confianca' => 'nenhuma',
            'evidencia' => '',
            'requer_revisao_manual' => true,
            'acao_proposta' => self::ACAO_REVISAO_MANUAL,
            // Um status legado jamais bloqueia a edição ou a regularização.
            'permite_edicao_normal' => true,
            'preservar_status_original' => true,
            'sinais' => [],
        ];

        $sinais = self::sinais($fatos);
        $base['sinais'] = $sinais;

        if ($status === '') {
            $base['evidencia'] = 'OS sem status preenchido. Nada é presumido; revisão manual necessária.';
            $base['acao_proposta'] = self::ACAO_PRESERVAR_E_REVISAR;

            return $base;
        }

        if (function_exists('osStatusOperacionalValido') && osStatusOperacionalValido($status)) {
            $base['compativel'] = true;
            $base['categoria'] = self::CATEGORIA_COMPATIVEL;
            $base['status_proposto'] = $status;
            $base['confianca'] = 'alta';
            $base['evidencia'] = 'Status já pertence aos sete status operacionais definitivos.';
            $base['requer_revisao_manual'] = false;
            $base['acao_proposta'] = self::ACAO_NENHUMA;
            $base['preservar_status_original'] = false;

            return $base;
        }

        $chave = self::chave($status);

        if ($chave === 'negociacao') {
            return self::avaliarNegociacao($base, $sinais, $fatos);
        }

        if ($chave === 'aprovado') {
            return self::avaliarAprovado($base, $sinais, $fatos);
        }

        if ($chave === 'faturado') {
            $base['categoria'] = self::CATEGORIA_FATURADO_LEGADO;
            $base['evidencia'] = 'Status legado "Faturado": faturamento é dimensão financeira independente e não compõe os sete status operacionais. A avaliação de destino pertence à rotina de recuperação histórica, não a este inventário.';
            $base['acao_proposta'] = self::ACAO_RECUPERACAO_HISTORICA;

            return $base;
        }

        if ($chave === 'entregue') {
            $base['categoria'] = self::CATEGORIA_ENTREGUE_LEGADO;
            $base['evidencia'] = 'Status legado "Entregue": a entrega física é dimensão independente e não compõe os sete status operacionais. A avaliação de destino pertence à rotina de recuperação histórica, não a este inventário.';
            $base['acao_proposta'] = self::ACAO_RECUPERACAO_HISTORICA;

            return $base;
        }

        $base['categoria'] = self::CATEGORIA_OUTRO_INCOMPATIVEL;
        $base['evidencia'] = 'Status "' . $status . '" não pertence aos sete status operacionais nem aos legados conhecidos (Negociação, Aprovado, Faturado, Entregue). Nenhum destino é presumido; o valor original é preservado e a OS segue editável normalmente.';
        $base['acao_proposta'] = self::ACAO_PRESERVAR_E_REVISAR;

        return $base;
    }

    /**
     * `Negociação` — a diretriz diz que `Orçamento` pode ser o destino adequado
     * QUANDO o contexto confirmar negociação comercial em andamento.
     *
     * @param array<string,mixed> $base
     * @param array<string,bool>  $sinais
     * @param array<string,mixed> $fatos
     * @return array<string,mixed>
     */
    private static function avaliarNegociacao(array $base, array $sinais, array $fatos): array
    {
        $base['categoria'] = self::CATEGORIA_NEGOCIACAO;

        // Conflito: o rótulo diz negociação comercial, mas os fatos mostram
        // serviço executado e equipamento entregue. Não se escolhe por conta
        // própria — o caso é segregado.
        if ($sinais['entrega_comprovada'] && $sinais['faturamento_real_positivo'] && ! $sinais['laudo_conclusivo']) {
            $base['evidencia'] = 'Status "Negociação", porém há entrega comprovada e faturamento real sem laudo técnico conclusivo. Os fatos contradizem o rótulo; nenhum destino é presumido.';
            $base['acao_proposta'] = self::ACAO_PRESERVAR_E_REVISAR;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        if ($sinais['laudo_conclusivo'] && $sinais['entrega_comprovada']) {
            $base['evidencia'] = 'Status "Negociação", porém há laudo técnico conclusivo e entrega comprovada. O rótulo está desatualizado em relação aos fatos; o destino exige confirmação humana.';
            $base['acao_proposta'] = self::ACAO_PRESERVAR_E_REVISAR;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        if ($sinais['laudo_indica_execucao']) {
            $base['status_proposto'] = 'Em Andamento';
            $base['confianca'] = 'media';
            $base['evidencia'] = 'Status "Negociação", mas o laudo técnico registra trabalho em execução. Proposta: Em Andamento, sujeita a confirmação.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // Cenário descrito pela diretriz: negociação comercial em andamento, sem
        // execução técnica documentada.
        $base['status_proposto'] = 'Orçamento';
        $base['confianca'] = 'media_alta';
        $base['evidencia'] = 'Status "Negociação" sem laudo técnico conclusivo, sem entrega comprovada e sem faturamento real: o contexto é de negociação comercial em andamento, que a semântica definitiva absorveu em "Orçamento".';
        $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
        // A classificação NUNCA é aplicada automaticamente por este instrumento.
        $base['requer_revisao_manual'] = true;

        return $base;
    }

    /**
     * `Aprovado` — a diretriz proíbe o mapeamento universal para `Finalizado` e
     * manda identificar a situação real do equipamento.
     *
     * @param array<string,mixed> $base
     * @param array<string,bool>  $sinais
     * @param array<string,mixed> $fatos
     * @return array<string,mixed>
     */
    private static function avaliarAprovado(array $base, array $sinais, array $fatos): array
    {
        $base['categoria'] = self::CATEGORIA_APROVADO;

        // 1. Resultado operacional comprovado: serviço concluído, equipamento
        //    entregue e faturamento real positivo. Só aqui "Finalizado" se
        //    sustenta — e nunca por causa da palavra "Aprovado" isolada.
        if ($sinais['laudo_conclusivo'] && $sinais['entrega_comprovada'] && $sinais['faturamento_real_positivo']) {
            $base['status_proposto'] = 'Finalizado';
            $base['confianca'] = 'alta';
            $base['evidencia'] = 'Status "Aprovado" com laudo técnico conclusivo, entrega comprovada e faturamento real positivo: resultado operacional comprovado, o que sustenta "Finalizado" — e não a palavra "Aprovado" isolada.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 2. Entrega e faturamento sem laudo conclusivo: indício forte, falta
        //    comprovação técnica. Não se conclui pela oficina.
        if ($sinais['entrega_comprovada'] && $sinais['faturamento_real_positivo'] && ! $sinais['laudo_conclusivo']) {
            $base['evidencia'] = 'Status "Aprovado" com entrega comprovada e faturamento real, porém sem laudo técnico conclusivo. A conclusão técnica não está documentada; "Finalizado" NÃO é presumido.';
            $base['acao_proposta'] = self::ACAO_PRESERVAR_E_REVISAR;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 3. Aguardando peças, quando o texto da OS registra a espera.
        if ($sinais['texto_indica_aguardando_peca']) {
            $base['status_proposto'] = 'Aguardando Peças';
            $base['confianca'] = 'media';
            $base['evidencia'] = 'Status "Aprovado" e registro textual de espera por peça. Proposta: Aguardando Peças, sujeita a confirmação.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 4. Trabalho em execução documentado.
        if ($sinais['laudo_indica_execucao']) {
            $base['status_proposto'] = 'Em Andamento';
            $base['confianca'] = 'media';
            $base['evidencia'] = 'Status "Aprovado" com laudo técnico registrando trabalho em execução. Proposta: Em Andamento, sujeita a confirmação.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 5. Execução concluída, mas sem entrega: serviço feito, equipamento
        //    ainda na oficina.
        if ($sinais['laudo_conclusivo'] && ! $sinais['entrega_comprovada']) {
            $base['status_proposto'] = 'Em Andamento';
            $base['confianca'] = 'media';
            $base['evidencia'] = 'Status "Aprovado" com laudo técnico conclusivo e equipamento ainda não entregue. Proposta: Em Andamento, porque a entrega física é dimensão independente e ainda não ocorreu.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 6. Continua em orçamento: aprovação registrada, orçamento ainda em
        //    composição, sem qualquer execução.
        if ($sinais['sem_itens_lancados'] && ! $sinais['laudo_preenchido']) {
            $base['status_proposto'] = 'Orçamento';
            $base['confianca'] = 'media';
            $base['evidencia'] = 'Status "Aprovado" sem itens lançados e sem laudo técnico: o contexto é de orçamento ainda em composição. Proposta: Orçamento, sujeita a confirmação.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 7. Caso concreto da OS 1360 do LIVE: aprovado, itens lançados, sem
        //    laudo, sem entrega e sem faturamento. O equipamento está na oficina
        //    aguardando o início do trabalho.
        if (! $sinais['laudo_preenchido'] && ! $sinais['entrega_comprovada'] && ! $sinais['faturamento_real_positivo']) {
            $base['status_proposto'] = 'Aberto';
            $base['confianca'] = 'media';
            $base['evidencia'] = 'Status "Aprovado" com itens lançados, sem laudo técnico, sem entrega e sem faturamento real: o equipamento está recebido e aguardando o início do trabalho. Proposta: Aberto, sujeita a confirmação — os itens lançados podem ter sido executados sem registro, e isso não é presumido.';
            $base['acao_proposta'] = self::ACAO_CLASSIFICAR_COM_EVIDENCIA;
            $base['requer_revisao_manual'] = true;

            return $base;
        }

        // 8. Qualquer outra combinação: dúvida real, nada é proposto.
        $base['evidencia'] = 'Status "Aprovado" num contexto que não se encaixa em nenhuma regra sustentada por evidência. O valor original é preservado e a revisão é obrigatória.';
        $base['acao_proposta'] = self::ACAO_PRESERVAR_E_REVISAR;
        $base['requer_revisao_manual'] = true;

        return $base;
    }

    /**
     * Sinais extraídos dos fatos. Cada sinal é uma constatação objetiva, nunca
     * uma inferência otimista.
     *
     * @param array<string,mixed> $fatos
     * @return array<string,bool>
     */
    private static function sinais(array $fatos): array
    {
        $laudo = self::normalizar((string) ($fatos['laudoTecnico'] ?? ''));
        $textos = self::normalizar(
            (string) ($fatos['descricaoProduto'] ?? '') . ' '
            . (string) ($fatos['defeito'] ?? '') . ' '
            . (string) ($fatos['observacoes'] ?? '') . ' '
            . (string) ($fatos['laudoTecnico'] ?? '')
        );

        $entregaComprovada = self::verdadeiro($fatos['entrega_comprovada'] ?? null);
        if ($entregaComprovada === null) {
            $entregueEm = trim((string) ($fatos['entregue_em'] ?? ''));
            $dataEntrega = trim((string) ($fatos['dataEntrega'] ?? ''));
            $origem = self::normalizar((string) ($fatos['entrega_origem'] ?? ''));
            $legado = self::verdadeiro($fatos['entrega_legado'] ?? null) === true;

            $entregaComprovada = ($entregueEm !== '' && $entregueEm !== '0000-00-00')
                || ($dataEntrega !== '' && $dataEntrega !== '0000-00-00' && ! $legado)
                || ($origem === 'legado_data_confirmada');
        }

        $faturamentoReal = self::numero($fatos['faturamento_real'] ?? null);
        if ($faturamentoReal === null) {
            $faturamentoReal = self::numero($fatos['valor_faturado'] ?? null) ?? 0.0;
        }

        $laudoPreenchido = trim($laudo) !== '';

        return [
            'laudo_preenchido' => $laudoPreenchido,
            'laudo_conclusivo' => $laudoPreenchido && self::contemAlgum($laudo, [
                'servico concluido', 'servico realizado', 'concluido', 'finalizado',
                'reparo concluido', 'equipamento reparado', 'troca realizada',
                'substituido', 'testado e aprovado', 'pronto', 'entregue ao cliente',
            ]),
            'laudo_indica_execucao' => $laudoPreenchido && ! self::contemAlgum($laudo, [
                'servico concluido', 'concluido', 'finalizado', 'entregue ao cliente',
            ]) && self::contemAlgum($laudo, [
                'em andamento', 'em execucao', 'iniciado', 'executando', 'montagem',
                'em teste', 'na bancada', 'em reparo',
            ]),
            'texto_indica_aguardando_peca' => self::contemAlgum($textos, [
                'aguardando peca', 'aguardando pecas', 'falta peca', 'falta a peca',
                'peca em transito', 'peca nao chegou', 'no aguardando da peca',
            ]),
            'entrega_comprovada' => (bool) $entregaComprovada,
            'faturamento_real_positivo' => $faturamentoReal > 0.0,
            'sem_itens_lancados' => ! empty($fatos['itens_lancados']) === false
                && ((int) ($fatos['qtd_itens'] ?? 0) === 0)
                && ((int) ($fatos['qtd_produtos'] ?? 0) === 0)
                && ((int) ($fatos['qtd_servicos'] ?? 0) === 0),
        ];
    }

    /** Comparação insensível a caixa e a acento. */
    public static function chave(string $valor): string
    {
        $n = self::normalizar($valor);

        return match ($n) {
            'negociacao' => 'negociacao',
            'aprovado' => 'aprovado',
            'faturado' => 'faturado',
            'entregue' => 'entregue',
            default => $n,
        };
    }

    private static function normalizar(string $texto): string
    {
        $semAcento = $texto;
        if (class_exists('Normalizer')) {
            $normalizado = Normalizer::normalize($texto, Normalizer::FORM_D);
            if (is_string($normalizado)) {
                $semAcento = preg_replace('/\p{Mn}+/u', '', $normalizado) ?? $texto;
            }
        } else {
            $semAcento = strtr($texto, [
                'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
                'é' => 'e', 'ê' => 'e', 'é' => 'e', 'è' => 'e', 'ë' => 'e',
                'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'õ' => 'o',
                'ô' => 'o', 'ò' => 'o', 'ö' => 'o', 'ú' => 'u', 'û' => 'u',
                'ù' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
                'Á' => 'a', 'À' => 'a', 'Ã' => 'a', 'Â' => 'a', 'Ä' => 'a',
                'É' => 'e', 'Ê' => 'e', 'È' => 'e', 'Ë' => 'e', 'Í' => 'i',
                'Î' => 'i', 'Ï' => 'i', 'Ó' => 'o', 'Õ' => 'o', 'Ô' => 'o',
                'Ò' => 'o', 'Ö' => 'o', 'Ú' => 'u', 'Û' => 'u', 'Ù' => 'u',
                'Ü' => 'u', 'Ç' => 'c', 'Ñ' => 'n',
            ]);
        }

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $semAcento)), 'UTF-8');
    }

    /** @param list<string> $agulhas */
    private static function contemAlgum(string $texto, array $agulhas): bool
    {
        foreach ($agulhas as $agulha) {
            if ($agulha !== '' && str_contains($texto, $agulha)) {
                return true;
            }
        }

        return false;
    }

    private static function verdadeiro(mixed $valor): ?bool
    {
        if ($valor === null) {
            return null;
        }
        if (is_bool($valor)) {
            return $valor;
        }
        if (is_int($valor) || is_float($valor)) {
            return (int) $valor !== 0;
        }
        $texto = self::normalizar((string) $valor);
        if (in_array($texto, ['1', 'true', 'sim', 's'], true)) {
            return true;
        }
        if (in_array($texto, ['0', 'false', 'nao', 'n', ''], true)) {
            return false;
        }

        return null;
    }

    private static function numero(mixed $valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $texto = str_replace(',', '.', trim((string) $valor));

        return is_numeric($texto) ? (float) $texto : null;
    }
}
