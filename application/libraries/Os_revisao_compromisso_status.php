<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Revisão consciente do compromisso ao mudar etapa operacional (missão
 * AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION).
 *
 * Classe PURA: sem banco, sem sessão, sem relógio global. É a fonte canônica
 * única que decide QUANDO uma transição de status operacional exige a revisão
 * da promessa vigente, qual motivo é sugerido e o que constitui uma decisão
 * explícita válida. Nenhuma tela, controller, model ou JavaScript pode
 * reimplementar esta regra — web, API v1 e serviço consultam ESTA classe.
 *
 * Contrato dos sete estados operacionais preservado integralmente:
 *   Aberto, Orçamento, Em Andamento, Aguardando Peças, Finalizado, Cancelado,
 *   Sem Conserto.
 *
 * Regra (determinação do proprietário):
 *  - ingresso EFETIVO em `Orçamento` → exige revisão consciente da promessa;
 *  - ingresso EFETIVO em `Aguardando Peças` → exige revisão consciente;
 *  - ingresso em `Em Andamento` (ou permanência, ou estados terminais) → NÃO
 *    exige revisão automática; os terminais continuam encerrando o compromisso
 *    pela fonte canônica `Os_encerramento_operacional` /
 *    `aplicarTransicaoDeStatus`.
 *
 * "Ingresso efetivo" = o novo status é exigente E difere do anterior. Abrir,
 * recarregar, visualizar, faturar, entregar, registrar observação ou alterar
 * outros campos não é transição e nunca abre revisão.
 */
class Os_revisao_compromisso_status
{
    /** Status operacionais cujo ingresso exige revisão consciente da promessa. */
    public const STATUS_QUE_EXIGEM_REVISAO = ['orçamento', 'aguardando peças'];

    /** Decisões explícitas aceitas no contrato de revisão. */
    public const DECISAO_MANTER = 'manter';
    public const DECISAO_NOVA_DATA = 'nova_data';
    public const DECISAO_SEM_COMPROMISSO = 'sem_compromisso';

    public const DECISOES = [self::DECISAO_MANTER, self::DECISAO_NOVA_DATA, self::DECISAO_SEM_COMPROMISSO];

    /** Código estável de recusa quando a revisão obrigatória não foi decidida. */
    public const CODIGO_REVISAO_OBRIGATORIA = 'revisao_compromisso_obrigatoria';

    /** Normaliza um status operacional para comparação estável. */
    public static function normalizar(?string $status): string
    {
        return mb_strtolower(trim((string) $status), 'UTF-8');
    }

    /** Normaliza datas para comparar promessa persistida e valor submetido. */
    public static function normalizarDataPromessa(?string $data): ?string
    {
        require_once APPPATH . 'libraries/Os_compromisso_prazo.php';

        return Os_compromisso_prazo::normalizarData($data);
    }

    /**
     * Uma data só é promessa nova/alterada quando o valor submetido, normalizado,
     * difere da última promessa persistida. Campo presente, hydration e conversão
     * de formato não são alteração. Sem valor persistido, uma data válida é nova.
     */
    public static function promessaAlterada(?string $persistida, ?string $submetida): bool
    {
        $nova = self::normalizarDataPromessa($submetida);
        if ($nova === null) {
            return false;
        }

        return self::normalizarDataPromessa($persistida) !== $nova;
    }

    /** O status informado é um dos dois que exigem revisão de compromisso? */
    public static function statusExigeRevisao(?string $status): bool
    {
        return in_array(self::normalizar($status), self::STATUS_QUE_EXIGEM_REVISAO, true);
    }

    /**
     * A transição de `$statusAnterior` para `$statusNovo` exige revisão consciente?
     *
     * Só há revisão quando existe mudança EFETIVA (anterior diferente do novo) e o
     * destino é uma das duas etapas exigentes. Criação de OS (sem anterior),
     * permanência no mesmo status e ingresso em `Em Andamento` ou em estados
     * terminais devolvem false — cada qual segue seu fluxo já homologado.
     *
     * `$regularizacaoLegado` marca a regularização assistida de OS legada pendente
     * de revisão (`revisao_status_pendente = 1`): corrigir o registro histórico
     * não é transição operacional atual e não pode gerar modal retroativo (§9).
     */
    public static function exigeRevisao(?string $statusAnterior, ?string $statusNovo, bool $regularizacaoLegado = false): bool
    {
        if ($regularizacaoLegado) {
            return false;
        }
        $novo = self::normalizar($statusNovo);
        $anterior = self::normalizar($statusAnterior);
        if ($novo === '' || $anterior === '') {
            // Sem anterior não há transição (criação trata a primeira promessa no
            // fluxo próprio); sem novo não há destino.
            return false;
        }
        if ($novo === $anterior) {
            return false;
        }
        return self::statusExigeRevisao($novo);
    }

    /**
     * Motivo SUGERIDO (nunca fato declarado) para a revisão, por status destino.
     *
     * Devolve a chave do vocabulário canônico `Os_compromisso_service::MOTIVOS`
     * a pré-selecionar no modal e um texto de justificativa sugerido. O operador
     * confirma, altera ou complementar — nada aqui vira declaração automática.
     *
     * @return array{chave:string,texto:string}
     */
    public static function motivoSugerido(?string $statusNovo): array
    {
        return self::normalizar($statusNovo) === 'orçamento'
            ? [
                'chave' => 'aprovacao_orcamento',
                'texto' => 'Revisão de compromisso ao ingressar na etapa de orçamento (diagnóstico, apresentação e negociação comercial).',
            ]
            : [
                'chave' => 'necessidade_peca',
                'texto' => 'Revisão de compromisso ao ingressar em Aguardando Peças (necessidade, aquisição ou espera de componentes).',
            ];
    }

    /**
     * Situação do compromisso anterior, em texto factual derivado dos dados lidos.
     * Não afirma cumprimento: descreve apenas o estado registrado.
     *
     * @param array<string,mixed>|null $compromissoAtivo
     * @return array{situacao:string,descricao:string,data:?string}
     */
    public static function situacaoDoCompromissoAnterior(?array $compromissoAtivo, string $hoje): array
    {
        if (! is_array($compromissoAtivo) || trim((string) ($compromissoAtivo['data_comprometida'] ?? '')) === '') {
            return [
                'situacao' => 'sem_compromisso',
                'descricao' => 'Não há promessa vigente registrada para esta OS. O fluxo correto é a primeira promessa — nenhuma renegociação anterior será inventada.',
                'data' => null,
            ];
        }
        $data = (string) $compromissoAtivo['data_comprometida'];
        $estado = self::normalizar((string) ($compromissoAtivo['estado'] ?? 'ativo'));
        if ($estado !== 'ativo') {
            return [
                'situacao' => 'sem_compromisso',
                'descricao' => 'A última promessa registrada está encerrada; não há compromisso vigente. O fluxo correto é a primeira promessa desta nova etapa.',
                'data' => null,
            ];
        }
        if ($hoje !== '' && $data < $hoje) {
            return [
                'situacao' => 'ativo_vencido',
                'descricao' => 'Compromisso anterior ainda vigente e já vencido em ' . $data . '. Atraso preservado: registrar nova data não apaga o atraso anterior nem gera crédito de qualidade.',
                'data' => $data,
            ];
        }
        return [
            'situacao' => 'ativo_no_prazo',
            'descricao' => 'Compromisso anterior vigente, prometido para ' . $data . '. Mudar de etapa não significa que a promessa foi cumprida.',
            'data' => $data,
        ];
    }

    /** Normaliza a decisão explícita declarada (web: `revisao_compromisso_status`; API: `revisao_compromisso`). */
    public static function normalizarDecisao(?string $decisao): string
    {
        return mb_strtolower(trim((string) $decisao), 'UTF-8');
    }

    public static function decisaoValida(?string $decisao): bool
    {
        return in_array(self::normalizarDecisao($decisao), self::DECISOES, true);
    }

    /**
     * A decisão declarada resolve conscientemente a revisão exigida?
     *
     * - `nova_data` / data prometida alterada no mesmo envio: resolvido pelo fluxo
     *   único de negociação/primeira promessa já homologado (nunca dois modais);
     * - `manter`: mantém a promessa vigente e permite a transição;
     * - `sem_compromisso`: mantém a AUSÊNCIA de compromisso mediante decisão
     *   explícita (só existe quando não há promessa vigente — não substitui uma).
     *
     * @param array<string,mixed>|null $compromissoAtivo
     */
    public static function decisaoResolve(?string $decisao, ?array $compromissoAtivo, bool $promessaAlteradaNoEnvio): bool
    {
        $d = self::normalizarDecisao($decisao);
        // Alterar a data só resolve a revisão quando o operador declara
        // EXPLICITAMENTE `nova_data`. A simples presença de dataPrometida num POST/PUT
        // não é decisão: isso impediria um payload direto de pular a confirmação.
        if ($promessaAlteradaNoEnvio) {
            return $d === self::DECISAO_NOVA_DATA;
        }
        $temVigente = is_array($compromissoAtivo)
            && self::normalizar((string) ($compromissoAtivo['estado'] ?? 'ativo')) === 'ativo'
            && trim((string) ($compromissoAtivo['data_comprometida'] ?? '')) !== '';
        if ($d === self::DECISAO_MANTER) {
            // Manter a data vigente só faz sentido quando ela existe; sem promessa
            // vigente a decisão honesta é `sem_compromisso` ou a primeira promessa.
            return $temVigente;
        }
        if ($d === self::DECISAO_SEM_COMPROMISSO) {
            // Manter ausência de compromisso só é válido quando realmente não há
            // promessa vigente — jamais para descartar uma promessa existente.
            return ! $temVigente;
        }
        return false;
    }

    /**
     * Contexto completo da revisão para interface, API e histórico. Uma única
     * montagem para que as três superfícies apresentem os MESMOS fatos.
     *
     * @param array<string,mixed>|null $compromissoAtivo
     * @return array<string,mixed>
     */
    public static function contexto(?string $statusAnterior, ?string $statusNovo, ?array $compromissoAtivo, string $hoje): array
    {
        $motivo = self::motivoSugerido($statusNovo);
        $situacao = self::situacaoDoCompromissoAnterior($compromissoAtivo, $hoje);
        $rotulos = [
            'aprovacao_orcamento' => 'Aprovação do orçamento / nova etapa',
            'necessidade_peca' => 'Necessidade de peça',
        ];
        return [
            'status_anterior' => trim((string) $statusAnterior),
            'status_novo' => trim((string) $statusNovo),
            'promessa_vigente' => $situacao['data'],
            'situacao_compromisso' => $situacao['situacao'],
            'situacao_descricao' => $situacao['descricao'],
            'motivo_sugerido_chave' => $motivo['chave'],
            'motivo_sugerido_rotulo' => $rotulos[$motivo['chave']] ?? $motivo['chave'],
            'motivo_sugerido_texto' => $motivo['texto'],
            'decisoes' => self::DECISOES,
            'codigo' => self::CODIGO_REVISAO_OBRIGATORIA,
        ];
    }
}
