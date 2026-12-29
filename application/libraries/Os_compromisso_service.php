<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Núcleo server-side de compromisso de prazo, capacidade diária e qualidade.
 *
 * Única porta de entrada para: prometer data ao cliente, conferir capacidade do
 * dia, marcar urgência, renegociar sem perder o rastro, cumprir, cancelar e ler
 * os agregados de pontualidade e confiabilidade. Não é tela, não é controller,
 * não decide permissão e não envia nenhuma notificação — quem chama já precisa
 * ter o direito de mexer na OS.
 *
 * F01 — concorrência. A capacidade é recurso compartilhado do DIA, não da OS.
 * O lock advisory usa chave global `dia:AAAA-MM-DD` (sem `os_id`), então duas OS
 * diferentes disputando a última vaga do mesmo dia serializam na mesma chave.
 * Locks adicionais por OS (`os:<id>`) protegem a corrente de renegociação. A
 * ordem de aquisição é sempre alfabética, o que evita ciclo de deadlock quando
 * uma operação toca mais de um dia.
 *
 * F02 — reserva própria. Toda leitura de ocupação recebe `excluirIdOs` com a OS
 * em análise: editar mantendo a data, ou renegociar, nunca compete com a própria
 * vaga. A renegociação fecha a linha anterior e abre a nova na MESMA transação;
 * se a reserva nova falhar, o commit não acontece e o compromisso anterior
 * permanece íntegro.
 *
 * F03 — confirmação do cliente (SEMÂNTICA REVISTA EM HOM-16-R1).
 * A regra anterior (renegociar exigia acordo_cliente = 1) foi REJEITADA pelo
 * proprietário: o sistema de compromissos é informativo, operacional e de
 * controle de qualidade, e não pode parar a oficina por causa do estado comercial
 * da negociação. Quem MOVEM a data operacional agora é `negociar()`, que aceita as
 * cinco situações de contato (concordou, aguardando, não localizado, não
 * concordou, sem contato) e grava a situação real na trilha. `renegociar()`
 * permanece como o contrato estrito "prazo acordado" (exige acordo = 1), usado
 * pela API e pela aba de compromissos quando o operador afirma um novo acordo.
 * Em nenhum dos dois caminhos uma situação sem aceite escreve acordo: `acordo_cliente`
 * só vale 1 quando `situacao_negociacao = cliente_concordou`, e é essa coluna que
 * o Radar lê — ver `Os_compromisso_qualidade::classificar()`.
 *
 * F04 — conclusão técnica x retirada física. `resolver()` fecha o compromisso
 * com a data do cumprimento TÉCNICO e libera a vaga imediatamente; não exige nem
 * toca `os.dataEntrega`, que continua sendo exclusivamente a retirada física.
 * `cancelar()` libera capacidade sem simular cumprimento.
 *
 * F05 — qualidade e legado. As fórmulas são funções puras e documentadas
 * (`agregar()`), com denominador elegível explícito. Nada é atribuído sem
 * evidência: linhas sem autor identificado ficam fora (`verificado = 0`), o
 * legado nunca é escrito como compromisso, e a ocupação legada vem das constantes
 * canônicas do painel (`PAINEL_OS_ANDAMENTO`/`PAINEL_OS_ORCAMENTO`).
 */
class Os_compromisso_service
{
    /** Prefixo fixo de todo nome de lock desta área. */
    public const ESCOPO_LOCK = 'mapos_os_comp';

    /** `GET_LOCK` limita o nome a 64 caracteres. */
    public const LIMITE_NOME_LOCK = 64;

    /** Segundos esperando o lock. Acima disso a reserva falha em vez de travar o pedido. */
    public const TEMPO_LOCK = 10;

    public const ESTADO_ATIVO = 'ativo';

    public const ESTADO_CUMPRIDO = 'cumprido';

    public const ESTADO_RENEGOCIADO = 'renegociado';

    public const ESTADO_CANCELADO = 'cancelado';

    public const URGENCIA_NORMAL = 'normal';

    public const URGENCIA_URGENTE = 'urgente';

    /** Etapas: diagnóstico, orçamento, conserto (conclusão técnica), entrega. */
    public const ETAPAS = ['diagnostico', 'orcamento', 'conserto', 'entrega'];

    /**
     * HOM-16 §4 + HOM-16-R1 — vocabulário fechado da negociação. Lista, não texto
     * livre: o Radar separa renegociação tempestiva de tardia e tentativa sem
     * confirmação, e um campo livre não sustenta essa contagem.
     *
     * `sem_contato` entra na R1 porque o proprietário exige fidelidade: a data
     * operacional pode mudar mesmo quando o cliente ainda nem foi contatado, e esse
     * fato precisa existir no histórico em vez de ser escondido atrás de uma
     * situação falsa ("não localizado" não é "não contatado").
     */
    public const CANAIS = ['whatsapp', 'telefone', 'email', 'presencial', 'outro'];

    public const SITUACOES = ['cliente_concordou', 'aguardando_confirmacao', 'cliente_nao_localizado', 'cliente_nao_concordou', 'sem_contato'];

    /** Situação que declara acordo — a ÚNICA que autoriza gravar `acordo_cliente = 1`. */
    public const SITUACAO_ACORDO = 'cliente_concordou';

    /**
     * HOM-22 — situações com significado próprio na trilha. `aguardando_confirmacao`
     * é a pendência que o operador precisa enxergar na linha do tempo, e
     * `cliente_nao_concordou` é a recusa: um fato que NÃO pode ser lido como acordo,
     * mas que também zera um aceite declarado por engano. As duas permanecem no
     * vocabulário fechado de `SITUACOES`; estas constantes só dão nome ao que o
     * Radar já distingue, sem criar segunda lista.
     */
    public const SITUACAO_PENDENCIA = 'aguardando_confirmacao';

    public const SITUACAO_RECUSA = 'cliente_nao_concordou';

    /** Proposta não aceita, registrada apenas no histórico. */
    public const EVENTO_PROPOSTA_PENDENTE = 'proposta_pendente';

    /**
     * HOM-22 — eventos que SÃO atualização de uma negociação já salva. Diferem dos
     * fatos do atendimento (`ocorrecao`, `urgencia`, `sem_conserto`), que não falam
     * com o cliente sobre o prazo. A linha do tempo agrupa exatamente estes dentro do
     * movimento a que pertencem; os demais continuam como evento próprio.
     */
    public const EVENTOS_ATUALIZACAO = ['confirmacao_cliente', 'recusa_cliente', 'tentativa_contato', 'correcao_de_fato', self::EVENTO_PROPOSTA_PENDENTE];

    /**
     * Evento de histórico da REVISÃO consciente do compromisso vigente quando a OS
     * ingressa em Orçamento ou Aguardando Peças e o operador decide MANTER a data.
     * Não é renegociação: não cria compromisso, não duplica vaga, não encerra a
     * promessa e não altera fórmula alguma do Radar — apenas documenta que a
     * promessa foi revisada e mantida (missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION).
     */
    public const EVENTO_REVISAO_STATUS = 'revisao_status';

    /**
     * Situações em que NÃO existe canal a declarar: canal é fato da comunicação.
     * Exigir canal "sem contato realizado" empurraria o operador para uma
     * declaração falsa — exatamente o que a R1 proíbe.
     */
    public const SITUACOES_SEM_CANAL = ['sem_contato'];

    /** Motivos sugeridos ao operador; texto livre continua aceito (compatível com o legado). */
    public const MOTIVOS = [
        'aprovacao_orcamento' => 'Aprovação do orçamento / nova etapa',
        'necessidade_peca' => 'Necessidade de peça',
        'atraso_fornecedor' => 'Atraso de fornecedor',
        'complexidade_tecnica' => 'Complexidade técnica adicional',
        'reorganizacao_agenda' => 'Reorganização da agenda',
        'solicitacao_cliente' => 'Solicitação do cliente',
        'outro' => 'Outro',
    ];

    /**
     * Tipos de alteração de promessa (HOM-16 §3). São fatos diferentes e o histórico
     * precisa dizê-los: a primeira promessa não é renegociação; um novo compromisso
     * de etapa depois de a anterior ter sido CUMPRIDA não é descumprimento; e uma
     * tentativa de contato não substitui nada.
     */
    public const TIPOS_ALTERACAO = [
        'primeira_promessa',
        'nova_etapa',
        'renegociacao',
        'correcao_administrativa',
        'regularizacao_legado',
        'tentativa_contato',
        'ocorrecao',
    ];

    public const ETAPA_PADRAO = 'entrega';

    /** Dias úteis por semana (segunda a sexta). */
    public const DIAS_UTEIS_SEMANA = 5;

    /**
     * Limite de varredura da SUGESTÃO automática, não do agendamento: com
     * capacidade >= 1 a busca encontra vaga muito antes disso. Promessa manual
     * legítima de longo prazo nunca é limitada por esta constante.
     */
    public const HORIZONTE_SUGESTAO_DIAS = 730;

    /** Amostra mínima para publicar percentual; abaixo disso é "sem dados suficientes". */
    public const AMOSTRA_MINIMA = 5;

    /** @var object|null CI_DB_query_builder */
    private $db;

    /** @var Os_compromisso_model|null */
    private $modelo;

    /** @var callable(string, int): bool */
    private $adquirirLock;

    /** @var callable(string): void */
    private $liberarLock;

    /** @var callable(): DateTimeImmutable */
    private $relogio;

    /** @var list<string> */
    private array $locksEmUso = [];

    /** @var list<string> locks adquiridos pelo controller antes da transação externa */
    private array $locksExternos = [];

    /** @var Os_calendario_operacional|null calendário local (feriados/folgas); null = só seg–sex */
    private $calendario = null;

    /** @var Os_calendario_funcionamento|null camada administrativa do calendário */
    private $funcionamento = null;

    /** @var bool se a tentativa atual é urgente (controla a exceção de dia não útil) */
    private bool $urgenteAtual = false;

    /** @var int quantas consultas de calendário esta instância já fez (custo visível) */
    private int $consultasCalendario = 0;

    /** @param array{db?:mixed,modelo?:object,adquirir_lock?:callable,liberar_lock?:callable,relogio?:callable}|null */
    public function __construct($opcoes = null)
    {
        $opcoes = is_array($opcoes) ? $opcoes : [];
        $ci = function_exists('get_instance') ? get_instance() : null;

        // Classes de suporte da própria área: garantidas por require antes do
        // primeiro uso estático (libraries CI não têm autoload de classe).
        foreach (['Os_compromisso_prazo', 'Os_compromisso_qualidade', 'Os_calendario_operacional', 'Os_calendario_funcionamento', 'Os_calendario_provedores'] as $classe) {
            if (! class_exists($classe, false)) {
                $arquivo = defined('APPPATH') ? APPPATH . 'libraries/' . $classe . '.php' : __DIR__ . '/' . $classe . '.php';
                if (is_file($arquivo)) {
                    require_once $arquivo;
                }
            }
        }

        $this->db = $opcoes['db'] ?? (is_object($ci) ? ($ci->db ?? null) : null);

        if (isset($opcoes['modelo']) && is_object($opcoes['modelo'])) {
            $this->modelo = $opcoes['modelo'];
        } else {
            $arquivo = defined('APPPATH') ? APPPATH . 'models/Os_compromisso_model.php' : __DIR__ . '/../models/Os_compromisso_model.php';
            if (is_file($arquivo) && ! class_exists('Os_compromisso_model', false)) {
                require_once $arquivo;
            }
            $this->modelo = class_exists('Os_compromisso_model', false)
                ? new Os_compromisso_model(['db' => $this->db])
                : null;
        }

        if (isset($opcoes['calendario']) && is_object($opcoes['calendario'])) {
            $this->calendario = $opcoes['calendario'];
        }

        $this->adquirirLock = $opcoes['adquirir_lock'] ?? [$this, 'obterLockNoBanco'];
        $this->liberarLock = $opcoes['liberar_lock'] ?? [$this, 'soltarLockNoBanco'];
        $this->relogio = $opcoes['relogio'] ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', Os_compromisso_prazo::zona());
    }

    // ----------------------------------------------------------------- datas --

    /** Data ISO real (AAAA-MM-DD) ou null. Conversão de formulário não é aqui. */
    public function normalizarData($valor): ?string
    {
        return Os_compromisso_prazo::normalizarData($valor);
    }

    /**
     * Calendário local da instância. Criado sob demanda e com o MESMO `$db` do
     * serviço: uma instiação por requisição, cache interno por data, sem consulta
     * repetida. Se a tabela ainda não existe (banco sem migration), o calendário
     * devolve `esquemaDisponivel() = false` e o serviço cai na regra anterior
     * (segunda a sexta), sem quebrar a OS.
     *
     * @return Os_calendario_operacional|null
     */
    public function calendario()
    {
        if ($this->calendario === null && class_exists('Os_calendario_operacional', false) && is_object($this->db)) {
            $this->calendario = new Os_calendario_operacional(['db' => $this->db]);
        }

        return $this->calendario;
    }

    /** Data bruta de segunda a sexta, sem calendário (usado por fixtures puras). */
    public function diaSemanaUtil(string $dataYmd): bool
    {
        return Os_compromisso_prazo::diaUtil($dataYmd);
    }

    /**
     * Dia útil OPERACIONAL: segunda a sexta, menos feriado legal, fechamento
     * extraordinário e folga declarada; mais sábado/domingo/feriado quando o
     * administrador registrou `excecao_util` (a empresa trabalha).
     */
    public function diaUtil(string $dataYmd): bool
    {
        return $this->situacaoDoDia($dataYmd)['util'];
    }

    /**
     * Situação completa do dia (rótulo, tipo, abrangência, referência) para a
     * tela e para as mensagens. Sem calendário disponível, vale a semana.
     *
     * @return array<string,mixed>
     */
    public function situacaoDoDia(string $dataYmd): array
    {
        $calendario = $this->calendario();
        if ($calendario === null || ! $calendario->aplicavel()) {
            return Os_calendario_operacional::aplicaPrecedencia($dataYmd, null);
        }
        $this->consultasCalendario++;

        return $calendario->situacao($dataYmd);
    }

    /**
     * Validação da promessa. `permitirNaoUtil` é a exceção do urgente: o dia
     * continua sendo recusado para reserva NORMAL, mas o operador que marcou
     * urgência escolhe feriado, sábado, domingo ou fechamento conscientemente
     * (requisito §10). A recusa carrega a situação do dia para a UI explicar
     * QUAL feriado bloqueou, e não só "não é dia útil".
     *
     * @return array{ok:bool,data:?string,codigo:?string,mensagem:?string,situacao?:array<string,mixed>}
     */
    public function validarData($valor, bool $permitirNaoUtil = false): array
    {
        $data = $this->normalizarData($valor);
        if ($data === null) {
            return ['ok' => false, 'data' => null, 'codigo' => 'data_invalida', 'mensagem' => 'Informe a data do compromisso no formato AAAA-MM-DD.'];
        }
        $situacao = $this->situacaoDoDia($data);
        if (! $situacao['util'] && ! $permitirNaoUtil) {
            return [
                'ok' => false,
                'data' => null,
                'codigo' => $this->codigoNaoUtil($situacao),
                'mensagem' => $this->mensagemNaoUtil($situacao),
                'situacao' => $situacao,
            ];
        }

        return ['ok' => true, 'data' => $data, 'codigo' => null, 'mensagem' => null, 'situacao' => $situacao, 'excecao' => ! $situacao['util']];
    }

    /** Código estável por causa da indisponibilidade (a UI trata cada um). */
    private function codigoNaoUtil(array $situacao): string
    {
        return match ((string) ($situacao['motivo'] ?? '')) {
            'feriado' => 'dia_feriado',
            'fechamento' => 'dia_fechado',
            'folga_declarada' => 'dia_folga',
            default => 'dia_nao_util',
        };
    }

    /** Mensagem nomeando o feriado e a abrangência: "25/12 — Natal — Feriado nacional". */
    private function mensagemNaoUtil(array $situacao): string
    {
        $data = (string) ($situacao['data'] ?? '');
        $br = $data !== '' ? (new DateTimeImmutable($data, Os_compromisso_prazo::zona()))->format('d/m/Y') : '';
        $motivo = (string) ($situacao['motivo'] ?? '');
        if ($motivo === 'feriado' || $motivo === 'folga_declarada') {
            $abrangencia = match ((string) ($situacao['abrangencia'] ?? '')) {
                'nacional' => 'Feriado nacional',
                'estadual' => 'Feriado estadual',
                'municipal' => 'Feriado municipal',
                'empresa' => 'Folga da empresa',
                default => 'Feriado',
            };
            $rotulo = trim((string) ($situacao['nome'] ?? ''));
            $rotulo = $rotulo !== '' ? $rotulo : 'feriado';

            return sprintf('O dia %s é %s — %s (%s). Escolha outro dia útil ou assuma a OS como urgente.', $br, $rotulo, $abrangencia, (string) ($situacao['data'] ?? ''));
        }
        if ($motivo === 'fechamento') {
            return sprintf('O dia %s tem fechamento extraordinário cadastrado (%s). Escolha outro dia ou assuma a OS como urgente.', $br, trim((string) ($situacao['nome'] ?? '')) ?: 'sem expediente');
        }

        return 'O compromisso precisa cair em dia útil (segunda a sexta, sem feriado nem fechamento). Sábado e domingo não recebem reserva normal.';
    }

    public function hoje(): string
    {
        return $this->agora()->format('Y-m-d');
    }

    private function agora(): DateTimeImmutable
    {
        $agora = ($this->relogio)();

        return $agora instanceof DateTimeImmutable
            ? $agora->setTimezone(Os_compromisso_prazo::zona())
            : new DateTimeImmutable('now', Os_compromisso_prazo::zona());
    }

    /**
     * Próximo dia útil OPERACIONAL estritamente posterior a $dataYmd (ou a hoje),
     * pulando feriado, fim de semana e fechamento. Tem teto de varredura: se o
     * calendário estiver errado a ponto de não haver dia útil, falha em vez de
     * girar para sempre.
     */
    public function proximoDiaUtil(?string $dataYmd = null): string
    {
        $base = $this->normalizarData($dataYmd ?? $this->hoje()) ?? $this->hoje();
        // Estritamente posterior: prometer "hoje" é decisão do urgente no
        // agendamento, não do cálculo do próximo dia.
        $depois = (new DateTimeImmutable($base, Os_compromisso_prazo::zona()))->modify('+1 day')->format('Y-m-d');
        $sequencia = $this->uteisDesde($depois, 1, self::HORIZONTE_SUGESTAO_DIAS);

        return $sequencia[0] ?? Os_compromisso_prazo::proximoDiaUtil($base);
    }

    /** @return list<string> dias úteis OPERACIONAIS de uma janela, incluindo a borda quando útil. */
    public function diasUteisJanela(string $inicio, int $quantidade): array
    {
        return $this->uteisDesde($inicio, $quantidade, max($quantidade * 3, self::HORIZONTE_SUGESTAO_DIAS));
    }

    /**
     * Ponte com o calendário local: usa a sequência do calendário quando a tabela
     * existe e cai na regra de semana (seg–sex) quando não existe, mantendo o
     * comportamento pré-migration em bancos não atualizados.
     *
     * @return list<string>
     */
    private function uteisDesde(string $inicio, int $quantidade, int $limite): array
    {
        $calendario = $this->calendario();
        if ($calendario !== null && $calendario->aplicavel()) {
            $lida = $calendario->uteisEmSequencia($inicio, $quantidade, $limite);

            return (array) ($lida['dias'] ?? []);
        }

        return Os_compromisso_prazo::diasUteis($inicio, $quantidade);
    }

    /**
     * Metadados da última sequência de dias úteis lida (cobertura ausente), para
     * a sugestão poder informar a limitação em vez de fingir precisão.
     *
     * @return array<string,mixed>
     */
    public function sequenciaUtil(string $inicio, int $quantidade): array
    {
        $calendario = $this->calendario();
        if ($calendario === null || ! $calendario->aplicavel()) {
            return ['dias' => Os_compromisso_prazo::diasUteis($inicio, $quantidade), 'usou_calendario' => false, 'sem_cobertura' => [], 'varridos' => $quantidade];
        }

        return $calendario->uteisEmSequencia($inicio, $quantidade, self::HORIZONTE_SUGESTAO_DIAS);
    }

    /** O calendário local está disponível (tabela criada)? */
    public function calendarioDisponivel(): bool
    {
        $calendario = $this->calendario();

        return $calendario !== null && $calendario->aplicavel();
    }

    // ------------------------------------------------------------- capacidade --

    /** Conexão sob gestão do serviço (o chamador só lê; nunca commite por fora). */
    public function getDB()
    {
        return $this->db;
    }

    /**
     * Capacidade configurada com a origem do valor. Sem configuração válida o
     * serviço devolve capacidade 0 + erro; não existe 3 embutido na regra. Uma
     * urgência também não pode ser reservada nesse estado: exceder o teto exige
     * conhecer o teto, senão a agenda fica sem referência nenhuma.
     *
     * @return array{capacidade:int, configurada:bool, valida:bool, erro:?string}
     */
    public function capacidade(): array
    {
        if (! is_object($this->modelo)) {
            return ['capacidade' => 0, 'configurada' => false, 'valida' => false, 'erro' => 'Banco indisponível.'];
        }

        return $this->modelo->capacidadeDiaria();
    }

    /**
     * Capacidade EFETIVA de um dia: a excepcional (`os_calendario_dias.capacidade`)
     * quando definida e o dia estiver operacionalmente aberto; senao a padrao
     * configurada. Um dia fechado por decisao do proprietario nao tem capacidade
     * normal -- a urgencia continua passando por cima, como sempre passou.
     *
     * @param  array<string,mixed>  $situacao  saida de situacao()/aplicaPrecedencia
     * @param  array<string,mixed>  $padrao    saida de capacidade()
     * @return array{capacidade:int,origem:string,padrao:int}
     */
    public static function capacidadeDoDia(array $situacao, array $padrao): array
    {
        $padraoValor = (int) ($padrao['capacidade'] ?? 0);
        $cru = $situacao['capacidade'] ?? null;
        if (! empty($situacao['util']) && is_numeric($cru) && (int) $cru >= 1) {
            return ['capacidade' => (int) $cru, 'origem' => 'excepcional', 'padrao' => $padraoValor];
        }

        return ['capacidade' => $padraoValor, 'origem' => 'padrao', 'padrao' => $padraoValor];
    }

    /** Camada administrativa do calendario (funcionamento, capacidade, importacao). */
    public function funcionamento()
    {
        if ($this->funcionamento === null) {
            $arquivo = defined('APPPATH') ? APPPATH . 'libraries/Os_calendario_funcionamento.php' : __DIR__ . '/Os_calendario_funcionamento.php';
            if (is_file($arquivo) && ! class_exists('Os_calendario_funcionamento', false)) {
                require_once $arquivo;
            }
            if (class_exists('Os_calendario_funcionamento', false)) {
                $this->funcionamento = new Os_calendario_funcionamento(['db' => $this->db, 'calendario' => $this->calendario()]);
            }
        }

        return $this->funcionamento;
    }

    /**
     * Situação de um dia: ocupação registrada + ocupação legada derivada na
     * leitura, sem escrever nada. A OS em análise nunca compete consigo mesma.
     *
     * @return array<string, mixed>
     */
    public function disponibilidade($data, ?int $excluirIdOs = null): array
    {
        $validacao = $this->validarData($data);
        $capacidade = $this->capacidade();
        if (! $validacao['ok']) {
            return $validacao + [
                'capacidade' => $capacidade['capacidade'], 'ocupacao' => 0, 'vagas' => 0,
                'disponivel' => false, 'registrados' => 0, 'legado' => 0, 'urgentes' => 0,
                'capacidade_valida' => $capacidade['valida'], 'capacidade_erro' => $capacidade['erro'],
            ];
        }
        if (! $capacidade['valida']) {
            // Sem teto configurado não há como dizer se o dia tem vaga. Recusar é
            // mais honesto do que assumir 3 e deixar a agenda silenciosa.
            return [
                'ok' => false, 'data' => $validacao['data'], 'dia_util' => true,
                'capacidade' => 0, 'capacidade_configurada' => false, 'capacidade_valida' => false,
                'capacidade_erro' => $capacidade['erro'], 'codigo' => 'capacidade_invalida',
                'mensagem' => (string) $capacidade['erro'], 'registrados' => 0, 'legado' => 0,
                'urgentes' => 0, 'ocupacao' => 0, 'vagas' => 0, 'disponivel' => false,
                'sobre_capacidade' => false, 'esgotado' => false, 'rotulo' => 'Capacidade não configurada',
            ];
        }

        $dia = $validacao['data'];
        $situacao = $validacao['situacao'] ?? $this->situacaoDoDia($dia);
        $registrados = is_object($this->modelo) ? $this->modelo->contarAtivosNaData($dia, $excluirIdOs) : 0;
        $legado = is_object($this->modelo) ? (int) ($this->modelo->contarLegadoPorData([$dia], $excluirIdOs)[$dia] ?? 0) : 0;
        $urgentes = 0;
        foreach ((is_object($this->modelo) ? $this->modelo->compromissosAtivosNaData($dia) : []) as $linha) {
            if ($excluirIdOs !== null && (int) ($linha['os_id'] ?? 0) === $excluirIdOs) {
                continue;
            }
            if ((string) ($linha['urgencia'] ?? '') === self::URGENCIA_URGENTE) {
                $urgentes++;
            }
        }
        $ocupacao = $registrados + $legado;
        // Capacidade do DIA: a excepcional do calendário vence a padrão global e
        // nunca altera configuração nenhuma. Sem a coluna nova, $situacao['capacidade']
        // é nulo e o comportamento fica exatamente como antes.
        $efetiva = self::capacidadeDoDia(is_array($situacao) ? $situacao : [], $capacidade);
        $capacidadeDoDia = (int) $efetiva['capacidade'];

        return [
            'ok' => true,
            'data' => $dia,
            'dia_util' => (bool) ($situacao['util'] ?? true),
            // Fato neutro de calendário, não recusa: a consulta histórica de um dia
            // passado continua respondendo 200 com a ocupação real (§9 "não impedir
            // a consulta histórica de datas passadas"). Quem transforma isto em
            // bloqueio é a camada de escrita (`reservar`/`garantirCompromisso`) e o
            // formulário, que assim podem distinguir "estou consultando o passado"
            // de "estou prometendo o passado".
            'data_passada' => $dia < $this->hoje(),
            'e_hoje' => $dia === $this->hoje(),
            'dia_operacional' => $this->hoje(),
            'funcionamento' => (($situacao['funcionamento'] ?? null) ?: null),
            'capacidade_origem' => $efetiva['origem'],
            'capacidade_padrao' => $efetiva['padrao'],
            'motivo_dia' => (string) ($situacao['motivo'] ?? 'util'),
            'rotulo_dia' => (string) ($situacao['rotulo'] ?? ''),
            'feriado' => in_array((string) ($situacao['motivo'] ?? ''), ['feriado', 'fechamento', 'folga_declarada'], true)
                ? ['nome' => $situacao['nome'] ?? null, 'abrangencia' => $situacao['abrangencia'] ?? null, 'referencia' => $situacao['referencia'] ?? null]
                : null,
            'reserva_normal_permitida' => (bool) ($situacao['util'] ?? true),
            'capacidade' => $capacidadeDoDia,
            'capacidade_configurada' => $capacidade['configurada'],
            'capacidade_valida' => true,
            'capacidade_erro' => null,
            'registrados' => $registrados,
            'legado' => $legado,
            'urgentes' => $urgentes,
            'ocupacao' => $ocupacao,
            'vagas' => (bool) ($situacao['util'] ?? true) ? max(0, $capacidadeDoDia - $ocupacao) : 0,
            'disponivel' => (bool) ($situacao['util'] ?? true) && $ocupacao < $capacidadeDoDia,
            'sobre_capacidade' => $ocupacao > $capacidadeDoDia,
            'esgotado' => $ocupacao >= $capacidadeDoDia,
            'rotulo' => $this->rotuloOcupacao($ocupacao, $capacidadeDoDia),
            'codigo' => null,
            'mensagem' => null,
        ];
    }

    /** Rótulo textual da ocupação: a disponibilidade nunca é só cor. */
    public function rotuloOcupacao(int $ocupacao, int $capacidade): string
    {
        if ($ocupacao > $capacidade) {
            return $ocupacao . ' de ' . $capacidade . ' compromissos — capacidade excedida';
        }
        if ($ocupacao === $capacidade) {
            return 'Capacidade esgotada';
        }
        $vagas = $capacidade - $ocupacao;

        return $ocupacao . ' de ' . $capacidade . ' vagas ocupadas — ' . $vagas . ($vagas === 1 ? ' vaga disponível' : ' vagas disponíveis');
    }

    /**
     * Ocupação de várias datas para calendário/agenda, sem exigir dia útil.
     *
     * @param  list<string>  $datas
     * @return array<string, array<string, int|bool|string>>
     */
    public function ocupacao(array $datas, ?int $excluirIdOs = null): array
    {
        $normalizadas = [];
        foreach ($datas as $data) {
            $ymd = $this->normalizarData($data);
            if ($ymd !== null) {
                $normalizadas[] = $ymd;
            }
        }
        if ($normalizadas === []) {
            return [];
        }
        $normalizadas = array_values(array_unique($normalizadas));

        $capacidadeAtual = $this->capacidade();
        $capacidade = (int) $capacidadeAtual['capacidade'];
        // Um único "hoje" por chamada: é o dia operacional do servidor, e cada dia
        // da janela recebe fatos relativos a ele (passado / é hoje) na mesma leitura.
        $hojeOperacional = $this->hoje();
        $registradosPorData = is_object($this->modelo) ? $this->modelo->contarAtivosPorData($normalizadas, $excluirIdOs) : [];
        $legado = is_object($this->modelo) ? $this->modelo->contarLegadoPorData($normalizadas, $excluirIdOs) : [];
        // Ocupação alimenta o calendário: precisa usar o MESMO calendário local da
        // reserva (feriado e fechamento contam como indisponível), e em lote — um
        // SELECT por dia num mês inteiro navegado seria 31 consultas.
        $calendarioParaOcupacao = $this->calendario();
        $situacoes = [];
        if ($calendarioParaOcupacao !== null && $calendarioParaOcupacao->aplicavel()) {
            $calendarioParaOcupacao->cobrirIntervalo(min($normalizadas), max($normalizadas));
            // A situação completa (não só o bool útil) alimenta a capacidade do dia:
            // o calendário visual e o backend têm de ler o MESMO número.
            $situacoes = $calendarioParaOcupacao->dias($normalizadas);
            $diasUteis = [];
            foreach ($situacoes as $chave => $situacao) {
                $diasUteis[$chave] = (bool) (is_array($situacao) ? ($situacao['util'] ?? true) : true);
            }
        } else {
            $diasUteis = Os_compromisso_prazo::saoDiasUteis($normalizadas);
        }
        $resultado = [];
        foreach ($normalizadas as $dia) {
            if (! is_object($this->modelo)) {
                $resultado[$dia] = ['capacidade' => 0, 'vagas' => 0, 'ocupacao' => 0, 'legado' => 0, 'util' => (bool) ($diasUteis[$dia] ?? true), 'rotulo' => 'Cadastro indisponível'];
                continue;
            }
            $registrados = (int) ($registradosPorData[$dia] ?? 0);
            $lem = (int) ($legado[$dia] ?? 0);
            $ocupacao = $registrados + $lem;
            $valida = (bool) $capacidadeAtual['valida'];
            $util = (bool) ($diasUteis[$dia] ?? true);
            $situacao = (array) ($situacoes[$dia] ?? []);
            $efetiva = self::capacidadeDoDia($situacao, $capacidadeAtual);
            $capacidadeDoDia = (int) $efetiva['capacidade'];
            $resultado[$dia] = [
                'capacidade' => $capacidadeDoDia,
                'capacidade_valida' => $valida,
                'capacidade_origem' => $efetiva['origem'],
                'capacidade_padrao' => $efetiva['padrao'],
                'funcionamento' => $situacao['funcionamento'] ?? null,
                // Fatos de calendário, neutros (não são recusa): a tela precisa
                // distinguir "dia passado" de "dia sem vaga" para não anunciar vaga
                // em data que o serviço vai recusar, e para tratar "hoje" como dia
                // que só recebe promessa nova mediante urgência.
                'data_passada' => $dia < $hojeOperacional,
                'e_hoje' => $dia === $hojeOperacional,
                'dia_operacional' => $hojeOperacional,
                // Dia sem expediente não tem vaga normal, mesmo com capacidade sobrando.
                'vagas' => $util && $valida ? max(0, $capacidadeDoDia - $ocupacao) : 0,
                'ocupacao' => $ocupacao,
                'registrados' => $registrados,
                'legado' => $lem,
                'util' => $util,
                'disponivel' => $util && $valida && $ocupacao < $capacidadeDoDia,
                'esgotado' => $valida && $ocupacao >= $capacidadeDoDia,
                'excedido' => $valida && $ocupacao > $capacidadeDoDia,
                'rotulo' => ! $util
                    ? ($calendarioParaOcupacao !== null && $calendarioParaOcupacao->aplicavel()
                        ? (string) ($calendarioParaOcupacao->situacao($dia)['rotulo'] ?? 'Dia indisponível')
                        : 'Não é dia útil')
                    : ($valida ? $this->rotuloOcupacao($ocupacao, $capacidadeDoDia) : 'Capacidade não configurada'),
            ];
        }

        return $resultado;
    }

    /**
     * Sugestão de data: primeira vaga a partir do próximo dia útil, lida do
     * banco. Se não houver vaga no horizonte de varredura, devolve o próximo dia
     * útil marcado como sem vaga — o operador escolhe, o sistema não mente.
     *
     * @return array{data:string,com_vaga:bool,varrido:int,motivo?:string}
     */
    public function sugerirData(?int $excluirIdOs = null): array
    {
        $capacidadeAtual = $this->capacidade();
        $capacidade = (int) $capacidadeAtual['capacidade'];
        $inicio = $this->proximoDiaUtil($this->hoje());
        if (! $capacidadeAtual['valida']) {
            return ['data' => $inicio, 'com_vaga' => false, 'varrido' => 0, 'motivo' => 'capacidade_invalida'];
        }
        $dias = $this->diasUteisJanela($inicio, self::HORIZONTE_SUGESTAO_DIAS);
        if ($dias === []) {
            return ['data' => $inicio, 'com_vaga' => false, 'varrido' => 0, 'motivo' => 'sem_dias_uteis'];
        }

        $ocupacao = $this->ocupacao($dias, $excluirIdOs);
        foreach ($dias as $dia) {
            // Compara contra a capacidade DAQUELE dia: a excepcional do calendário
            // pode ser menor ou maior que a padrão, e a sugestão não pode prometer
            // uma vaga que o backend vai recusar.
            $limite = (int) ($ocupacao[$dia]['capacidade'] ?? $capacidade);
            if ((int) ($ocupacao[$dia]['ocupacao'] ?? $limite) < $limite) {
                return ['data' => $dia, 'com_vaga' => true, 'varrido' => count($dias)];
            }
        }

        return ['data' => $dia, 'com_vaga' => false, 'varrido' => count($dias), 'motivo' => 'agenda_cheia_no_horizonte'];
    }

    // -------------------------------------------------------------- consultas --

    /** @return array<string,mixed>|null */
    public function compromissoAtivo(int $idOs): ?array
    {
        return is_object($this->modelo) ? $this->modelo->compromissoAtivoPorOs($idOs) : null;
    }

    /**
     * Espelho derivado da promessa canônica para a coluna legada `os.dataFinal`.
     *
     * A coluna deixou de ser fonte operacional (§5/§7) mas não foi apagada (§7 exige
     * preservá-la durante a transição, e §16 exige não regressar garantia: 203 OS
     * `Entregue` do STAGING não têm `dataEntrega` e dependem do fallback em
     * `osDataBaseDaGarantia()`). Os 224 consumidores de `os.dataFinal` em SQL
     * (listagem, ordenação, relatórios, filtros de período) continuariam lendo uma
     * coluna que ninguém mais escreve — dado morto parecendo verdade.
     *
     * Então a coluna vira PROJEÇÃO: escrita somente por este caminho, somente a
     * partir da promessa canônica, e somente enquanto a OS está na oficina. Quando a
     * OS encerra, o espelho congela: a referência histórica (e a base de garantia
     * dela) é o fato que já foi certificado, e renegociar o prazo de uma OS entregue
     * não pode recalcular a garantia de um equipamento que já saiu da loja. Depois
     * disso a exibição usa a última promessa histórica (`promessaVigentePorOsLote`),
     * que tem o mesmo valor — não há duas fontes porque ninguém escreve a outra.
     *
     * `dataFinal` nunca volta a ser editável: nenhum formulário escreve isto.
     */
    private function espelharPromessaLegada(int $idOs, string $promessa): void
    {
        if (! is_object($this->db) || ! $this->modelo->colunaExiste('dataFinal', 'os')) {
            return;
        }

        $os = $this->modelo->os($idOs);
        if (! is_object($os)) {
            return;
        }

        $legada = trim((string) ($os->dataFinal ?? ''));
        if ($legada === $promessa) {
            return; // idempotência: regravar o mesmo valor não é mudança
        }

        // Só OS com trabalho prometido na oficina espelham. Status terminal =
        // referência histórica congelada (§16), não recálculo retroativo.
        if (in_array(mb_strtolower(trim((string) ($os->status ?? '')), 'UTF-8'), [
            'cancelado', 'sem conserto', 'entregue', 'faturado', 'finalizado',
        ], true)) {
            return;
        }

        // Preservação §6-F: se a coluna carries um valor que NÃO existe na cadeia de
        // compromissos da OS, ele é a única referência histórica daquele prazo e não
        // pode ser destruído por uma projeção. Recusar o espelho é seguro: a
        // exibição já lê a promessa canônica (`promessaVigentePorOsLote`), então a
        // coluna fica como memória e não como fonte operacional concorrente.
        if ($legada !== '' && ! $this->promessaEstaNaCadeia($idOs, $legada)) {
            return;
        }

        $this->db->update('os', ['dataFinal' => $promessa], ['idOs' => $idOs]);
    }

    /** A data já foi promessa registrada desta OS (linha viva ou corrente histórica)? */
    private function promessaEstaNaCadeia(int $idOs, string $data): bool
    {
        foreach ($this->modelo->compromissosPorOs($idOs) as $linha) {
            if (trim((string) ($linha['data_comprometida'] ?? '')) === $data) {
                return true;
            }
        }

        return false;
    }

    /** Última data prometida registrada, inclusive compromisso já encerrado. */
    public function ultimaPromessaRegistrada(int $idOs): ?string
    {
        if (! is_object($this->modelo) || $idOs < 1) {
            return null;
        }
        $linhas = $this->modelo->compromissosPorOs($idOs);
        for ($i = count($linhas) - 1; $i >= 0; $i--) {
            $data = $this->normalizarData($linhas[$i]['data_comprometida'] ?? null);
            if ($data !== null) {
                return $data;
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    public function compromissosDaOs(int $idOs): array
    {
        return is_object($this->modelo) ? $this->modelo->compromissosPorOs($idOs) : [];
    }

    /** Transições da OS, mais antiga primeiro, com autor resolvido sem N+1. */
    public function historico(int $idOs): array
    {
        if (! is_object($this->modelo)) {
            return [];
        }
        $transicoes = $this->modelo->transicoesPorOs($idOs);
        $nomes = $this->nomesUsuarios(array_column($transicoes, 'usuarios_id'));
        foreach ($transicoes as &$transicao) {
            $transicao['autor'] = $nomes[(int) ($transicao['usuarios_id'] ?? 0)] ?? null;
        }
        unset($transicao);

        return $transicoes;
    }

    /** @param list<int> $ids @return array<int,string> */
    private function nomesUsuarios(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || ! is_object($this->db) || ! $this->db->table_exists('usuarios')) {
            return [];
        }

        $nomes = [];
        foreach ($this->db->select('idUsuarios, nome')->where_in('idUsuarios', $ids)->get('usuarios')->result() as $linha) {
            $nomes[(int) $linha->idUsuarios] = (string) $linha->nome;
        }

        return $nomes;
    }

    public function nomeUsuario(int $idUsuario): ?string
    {
        return $this->nomesUsuarios([$idUsuario])[$idUsuario] ?? null;
    }

    // ---------------------------------------------------------------- mutações --

    /**
     * Cria OS + promessa sob o MESMO lock por dia e na MESMA transação. Toda
     * criação (web, API v1, portal/cliente) usa este método. Não há janela entre
     * inserir a OS e reservar a última vaga; qualquer falha de inserção, status
     * history ou compromisso reverte o conjunto.
     *
     * @param array<string,mixed> $dadosOs
     * @param array{data?:mixed,etapa?:string,urgente?:bool,usuarios_id?:int|null,motivo?:string} $entrada
     * @param callable(int):bool|null $posInsercao callback opcional ainda dentro da transação (ex.: vínculo do equipamento)
     * @return array{ok:bool,codigo:string,mensagem:string,os_id?:int,compromisso?:array<string,mixed>}
     */
    public function criarOsComCompromisso(array $dadosOs, array $entrada = [], ?callable $posInsercao = null): array
    {
        if (! $this->esquemaDisponivel() || ! is_object($this->db)) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        $promessa = $this->normalizarData($entrada['data'] ?? null);
        $promessaProposta = $this->normalizarData($entrada['proposta'] ?? null);
        if ($promessaProposta !== null) {
            $promessa = $promessaProposta;
        }
        if ($promessa === null) {
            return $this->recusado('data_obrigatoria', 'A primeira promessa ao cliente é obrigatória.');
        }
        $proposta = $this->normalizarData($entrada['proposta'] ?? null);
        if ($proposta !== null && (string) $promessa !== $proposta) {
            return $this->recusado('proposta_inconsistente', 'A proposta deve coincidir com a data enviada nesta operação.');
        }
        // A urgência precisa ser conhecida ANTES de validar a data: dia não útil
        // é exceção escolhida pelo operador (requisito §10), não motivo de recusa
        // para OS urgente.
        $urgente = $this->entradaEhUrgente($entrada);
        $validacao = $this->validarData($promessa, $urgente);
        if (! $validacao['ok']) {
            return $validacao + ['excecao_urgente' => $urgente];
        }
        $dia = $validacao['data'];
        if ($dia < $this->hoje()) {
            return $this->recusado('data_passada', 'A primeira promessa não pode estar no passado.');
        }
        // Regra aprovada do proprietário (§9/R20): o dia operacional recebe NOVA
        // promessa somente mediante urgência manual. A recusa mora no serviço, que é
        // a autoridade compartilhada por web, API v1 e portal do cliente; a tela só
        // antecipa o que aqui é decidido.
        if ($dia === $this->hoje() && ! $urgente) {
            return $this->recusado('urgencia_necessaria', 'Esta data está disponível somente para serviços urgentes. Marque a OS como urgente para prometer o próprio dia, ou escolha uma data futura.', ['situacao' => $validacao['situacao'] ?? null]);
        }
        $dadosOs['urgente'] = $urgente ? 1 : 0;
        // Campo de formulário, não existe em `os`: a promessa vive somente na
        // tabela canônica `os_compromissos`; `dataFinal` segue previsão legada.
        unset($dadosOs['dataPrometida']);
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? $dadosOs['usuarios_id'] ?? null);

        $datas = [$dia];
        return $this->transacaoComDias($datas, null, function () use ($dadosOs, $entrada, $dia, $urgente, $usuario, $posInsercao): array {
            $disponivel = $this->disponibilidade($dia);
            if (empty($disponivel['capacidade_valida'])) {
                return $this->recusado('capacidade_invalida', (string) ($disponivel['capacidade_erro'] ?? 'Capacidade diária não configurada.'));
            }
            if (! $urgente && (int) $disponivel['ocupacao'] >= (int) $disponivel['capacidade']) {
                return $this->recusado('sem_capacidade', 'O dia ' . $dia . ' está sem capacidade normal. Escolha outro dia útil ou assuma a OS como urgente.', ['disponibilidade' => $disponivel, 'sugestao' => $this->sugerirData()]);
            }
            // transacaoComDias() já abriu a transação depois do GET_LOCK e do
            // FOR UPDATE em uma linha pré-existente. Não iniciar transação
            // aninhada (CI3 usa um contador e poderia confirmar parcialmente).
            $releitura = $this->disponibilidade($dia);
            if (empty($releitura['capacidade_valida']) || (! $urgente && (int) $releitura['ocupacao'] >= (int) $releitura['capacidade'])) {
                return $this->recusado(empty($releitura['capacidade_valida']) ? 'capacidade_invalida' : 'sem_capacidade', (string) ($releitura['mensagem'] ?? 'A última vaga foi ocupada por outra OS. Atualize a agenda e escolha outra data.'), ['disponibilidade' => $releitura]);
            }

            if (! $this->modelo->inserirOs($dadosOs)) {
                return $this->falha('Não foi possível inserir a OS.');
            }
            $idOs = $this->modelo->ultimoIdInserido();
            if ($idOs <= 0) {
                return $this->falha('A OS foi inserida sem ID verificável; transação revertida.');
            }
            $os = $this->modelo->os($idOs);
            if (! is_object($os)) {
                return $this->falha('Não foi possível reler a OS recém-criada; transação revertida.');
            }
            if ($posInsercao !== null && ! $posInsercao($idOs)) {
                return $this->falha('Falha ao vincular o equipamento da OS; operação revertida.');
            }

            $dados = [
                'os_id' => $idOs,
                'clientes_id' => isset($os->clientes_id) ? (int) $os->clientes_id : null,
                'etapa' => $this->normalizarEtapa($entrada['etapa'] ?? self::ETAPA_PADRAO) ?? self::ETAPA_PADRAO,
                'estado' => self::ESTADO_ATIVO,
                'urgencia' => $urgente ? self::URGENCIA_URGENTE : self::URGENCIA_NORMAL,
                'sobre_reserva' => (int) $releitura['ocupacao'] >= (int) $releitura['capacidade'] ? 1 : 0,
                'data_comprometida' => $dia,
                'acordo_cliente' => null,
                'motivo' => $this->normalizarTexto($entrada['motivo'] ?? null, 255) ?: null,
                'observacoes' => null,
                'usuarios_id' => $usuario,
                'parent_id' => null,
                'origem' => 'operador',
                'verificado' => $usuario !== null ? 1 : 0,
                'criado_em' => $this->agora()->format('Y-m-d H:i:s'),
            ];
            $insercaoCompromisso = $this->modelo->inserirCompromisso($dados);
            $compromissoId = (int) ($insercaoCompromisso['id'] ?? 0);
            if (empty($insercaoCompromisso['ok']) || $compromissoId <= 0) {
                return $this->falha('Não foi possível criar a promessa; a OS também foi revertida.');
            }
            $compromisso = $this->modelo->compromisso($compromissoId);
            if (! is_array($compromisso) || ! $this->modelo->inserirTransicao($this->transicao($compromisso, self::ESTADO_ATIVO, null, self::ESTADO_ATIVO, $dados['motivo'] ?? 'Primeira promessa registrada.', $usuario, $dados['criado_em']))) {
                return $this->falha('Falha ao registrar o histórico da primeira promessa; OS e reserva revertidas.');
            }
            if ($urgente && (! $this->modelo->marcarUrgenciaOs($idOs, true) || ! $this->db->trans_status())) {
                return $this->falha('Falha ao gravar urgência; OS e promessa revertidas.');
            }
            // Projeção da promessa na coluna legada (mesma transação): a OS nasce
            // com a data prometida, nunca com um campo que o operador deixou em
            // branco. Falha aqui é falha da criação, não enfeite posterior.
            $this->espelharPromessaLegada($idOs, $dia);
            if (! $this->db->trans_status()) {
                return $this->falha('Falha transacional ao criar a OS e promessa.');
            }

            return $this->ok('criado', 'OS e primeira promessa registradas atomicamente.', ['os_id' => $idOs, 'compromisso' => $compromisso]);
        });
    }

    /**
     * Prepara lock da edição de OS antes de qualquer trans_begin externo (estoque,
     * equipamento, histórico). O controller mantém o lock até o próprio commit;
     * o serviço reusa esse lock durante `resolver/renegociar/cancelar/garantir`.
     *
     * @param list<string> $datas
     */
    public function prepararEdicaoOs(array $datas, int $idOs): array
    {
        if ($idOs <= 0 || $datas === []) {
            return $this->recusado('parametros_invalidos', 'OS e data da edição são obrigatórias.');
        }
        $limpas = array_values(array_unique(array_filter(array_map([$this, 'normalizarData'], $datas))));
        if ($limpas === []) {
            return $this->recusado('data_invalida', 'Data de compromisso inválida.');
        }
        foreach ($limpas as $dia) {
            if (! $this->modelo->garantirLinhaDia($dia)) {
                return $this->falha('Não foi possível preparar o bloqueio da agenda.');
            }
        }
        $nomes = self::chavesLock($limpas, $idOs);
        if (! $this->adquirirLocks($nomes)) {
            return $this->recusado('conflito_agenda', 'A agenda está sendo ajustada neste momento. Tente novamente.');
        }
        $this->locksExternos = $nomes;

        return $this->ok('lock_preparado', 'Lock da agenda preparado antes da transação da OS.', ['datas' => $limpas, 'locks' => $nomes]);
    }

    /** Bloqueia as linhas de dia já preparadas após o controller abrir a transação. */
    public function bloquearEdicaoOs(array $datas): bool
    {
        $limpas = array_values(array_unique(array_filter(array_map([$this, 'normalizarData'], $datas))));

        return $this->locksExternos !== [] && $limpas !== [] && $this->modelo->bloquearDias($limpas);
    }

    /** Libera os locks obtidos por prepararEdicaoOs() após o commit/rollback externo. */
    public function encerrarEdicaoOs(): void
    {
        // Solta primeiro os internos remanescentes e depois os externos; a ordem
        // inversa da aquisição não é exigida pelo MySQL, mas mantém o rastro claro.
        $externos = $this->locksExternos;
        $this->locksExternos = [];
        foreach (array_reverse($externos) as $nome) {
            $this->soltarLock($nome);
        }
    }

    /**
     * O conjunto de dias necessários já está sob lock nesta conexão? Compara com a
     * UNIÃO dos locks da transação externa (edição da OS) e dos locks da própria
     * operação. Se um dia novo aparecer, `adquirirLocks` passa a gerenciá-lo e o
     * libera no `finally`, sem tocar nos externos.
     */
    private function locksAtivosCobrem(array $necessarios): bool
    {
        $ativos = array_merge($this->locksEmUso, $this->locksExternos);

        return $necessarios !== [] && array_diff($necessarios, $ativos) === [];
    }

    /**
     * Registra (ou mantém) a promessa vigente de uma OS no caminho de gravação
     * da OS. É a entrada única para criação/edição do formulário, API e portal.
     *
     * Regras:
     * - sem compromisso ativo → reserva nova;
     * - ativo na MESMA data → nenhuma movimentação (edição não desloca, não
     *   duplica e não exige acordo — nada mudou para o cliente);
     * - ativo em OUTRA data → exige urgência? não: exige acordo explícito do
     *   cliente, porque mover a promessa é renegociar;
     * - OS sem promessa no request e com compromisso ativo → mantém intacto.
     *
     * @param  array{data?:mixed,etapa?:string,urgente?:bool,motivo?:string,acordo_cliente?:mixed,usuarios_id?:int|null}  $entrada
     * @return array<string,mixed>
     */
    public function garantirCompromisso(int $idOs, array $entrada): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $os = $this->modelo->os($idOs);
        if (! is_object($os)) {
            return $this->recusado('os_inexistente', 'A OS informada não existe.');
        }

        $ativa = $this->modelo->compromissoAtivoPorOs($idOs);
        $data = $this->normalizarData($entrada['data'] ?? null);

        if ($data === null) {
            if (is_array($ativa)) {
                // Salvamento sem data: preserve, não desloque, não duplique.
                return $this->ok('preservado', 'Compromisso de ' . $ativa['data_comprometida'] . ' preservado.', ['compromisso' => $ativa]);
            }
            if ($this->statusTerminaisAtivo($os)) {
                return $this->ok('nao_aplicavel', 'OS encerrada: nenhum compromisso prometido.', []);
            }

            return $this->recusado('data_obrigatoria', 'A data prometida ao cliente é obrigatória para novos compromissos.');
        }

        $urgente = $this->entradaEhUrgente($entrada, $os);

        // A data vigente, mesmo vencida, é um fato histórico já reservado e não
        // uma promessa nova. Reconheça a igualdade normalizada ANTES da validação
        // de passado, calendário e capacidade; esses gates só valem ao criar ou
        // realmente mover a promessa. Uma edição comum não pode renegociar à força.
        if (is_array($ativa)) {
            $ativaData = $this->normalizarData($ativa['data_comprometida'] ?? null);
            if ($ativaData === $data) {
                if ($urgente === ((string) ($ativa['urgencia'] ?? '') === self::URGENCIA_URGENTE)) {
                    return $this->ok('preservado', 'Compromisso de ' . $ativa['data_comprometida'] . ' mantido.', ['compromisso' => $ativa]);
                }

                $excedente = $this->ocupacaoExcedida($ativa);
                $mudanca = [
                    'urgencia' => $urgente ? self::URGENCIA_URGENTE : self::URGENCIA_NORMAL,
                    'sobre_reserva' => $urgente && $excedente['ocupacao'] >= $excedente['capacidade'] ? 1 : 0,
                ];

                return $this->transacaoComDias([$data], $idOs, function () use ($idOs, $ativa, $mudanca, $entrada, $urgente): array {
                    if (! $this->modelo->atualizarCompromisso((int) $ativa['id'], $mudanca)) {
                        return $this->falha('Falha ao atualizar a urgência do compromisso.');
                    }
                    if (! $this->modelo->inserirTransicao($this->transicao($ativa, 'urgencia', (string) $ativa['estado'], (string) $ativa['estado'], $urgente ? 'Urgência marcada sem mudar a data prometida.' : 'Urgência removida sem mudar a data prometida.', $this->normalizarUsuario($entrada['usuarios_id'] ?? null)))) {
                        return $this->falha('Falha ao registrar a alteração de urgência.');
                    }
                    if (! $this->modelo->marcarUrgenciaOs($idOs, $urgente)) {
                        return $this->falha('Falha ao atualizar o indicador de urgência da OS.');
                    }

                    return $this->ok('atualizado', 'Urgência ajustada; a data prometida permaneceu.', []);
                });
            }
        }

        $validacao = $this->validarData($data, $urgente);
        if (! $validacao['ok']) {
            return $validacao;
        }

        // HOM-16 §3: o tipo declarado no POST é conferido contra o banco. Uma OS sem
        // promessa vigente não pode "renegociar", e uma OS que já teve compromisso não
        // pode registrar "primeira promessa" — sem essa checagem, um POST direto
        // fabricaria a categoria que melhora o indicador (renegociação tempestiva com
        // acordo) para um fato que nunca aconteceu.
        $contratoTipo = $this->classificarTipoAlteracao(
            $ativa,
            $validacao['data'],
            $entrada,
            $this->modelo->linhasDaOs($idOs)
        );
        if (! $contratoTipo['ok']) {
            return $this->recusado('tipo_inconsistente', (string) $contratoTipo['mensagem'], ['compromisso' => $ativa]);
        }

        if (! is_array($ativa)) {
            $saida = $this->reservar($idOs, $validacao['data'], [
                'etapa' => $entrada['etapa'] ?? self::ETAPA_PADRAO,
                'urgente' => $urgente,
                'usuarios_id' => $entrada['usuarios_id'] ?? null,
                'motivo' => $entrada['motivo'] ?? null,
                'acordo_cliente' => $entrada['acordo_cliente'] ?? null,
                // HOM-16: a trilha de negociação desce até `reservar()` junto com a
                // reserva, para o histórico estruturado nascer na mesma transação.
                'tipo' => $entrada['tipo'] ?? null,
                'canal' => $entrada['canal'] ?? null,
                'situacao' => $entrada['situacao'] ?? null,
                'declaracao' => $entrada['declaracao'] ?? null,
                'data_obrigatoria_livre' => true,
            ]);

            return $saida;
        }

        if ((string) $ativa['data_comprometida'] === $validacao['data']) {
            // Mesma data: ajuste de urgência/etapa sem mexer na promessa.
            $mudanca = [];
            if ($urgente !== ((string) ($ativa['urgencia'] ?? '') === self::URGENCIA_URGENTE)) {
                $excedente = $this->ocupacaoExcedida($ativa);
                $mudanca = [
                    'urgencia' => $urgente ? self::URGENCIA_URGENTE : self::URGENCIA_NORMAL,
                    'sobre_reserva' => $urgente && $excedente['ocupacao'] >= $excedente['capacidade'] ? 1 : 0,
                ];
            }
            if ($mudanca !== []) {
                return $this->transacaoComDias([$validacao['data']], $idOs, function () use ($idOs, $ativa, $mudanca, $entrada, $urgente): array {
                    if (! $this->modelo->atualizarCompromisso((int) $ativa['id'], $mudanca)) {
                        return $this->falha('Falha ao atualizar a urgência do compromisso.');
                    }
                    if (! $this->modelo->inserirTransicao($this->transicao($ativa, 'urgencia', (string) $ativa['estado'], (string) $ativa['estado'], $urgente ? 'Urgência marcada sem mudar a data prometida.' : 'Urgência removida sem mudar a data prometida.', $this->normalizarUsuario($entrada['usuarios_id'] ?? null)))) {
                        return $this->falha('Falha ao registrar a alteração de urgência.');
                    }
                    if (! $this->modelo->marcarUrgenciaOs($idOs, $urgente)) {
                        return $this->falha('Falha ao atualizar o indicador de urgência da OS.');
                    }

                    return $this->ok('atualizado', 'Urgência ajustada; a data prometida permaneceu.', []);
                });
            }

            return $this->ok('preservado', 'Compromisso de ' . $ativa['data_comprometida'] . ' mantido.', ['compromisso' => $ativa]);
        }

        // Data diferente com promessa vigente: isso é renegociação do prazo vigente.
        //
        // HOM-16 §4 + HOM-16-R1: a trilha declarada no modal desce INTEIRA para o
        // serviço. Antes só motivo e acordo eram repassados, então o caminho web
        // gravava a renegociação sem tipo, canal, situação nem justificativa (provado
        // no E2E: histórico com as quatro colunas NULL). A R1 troca o operador
        // estrito: quem move a data aqui é `negociar()`, que aceita qualquer situação
        // de contato registrada com fidelidade; `renegociar()` (acordo obrigatório)
        // continua sendo o contrato da API e da aba de compromissos. Quem decide o
        // que é obrigatório continua sendo o serviço, não este repasse.
        return $this->negociar($idOs, [
            'data' => $validacao['data'],
            'proposta' => $entrada['proposta'] ?? null,
            'motivo' => $entrada['motivo'] ?? null,
            'acordo_cliente' => $entrada['acordo_cliente'] ?? null,
            'urgente' => $urgente,
            'usuarios_id' => $entrada['usuarios_id'] ?? null,
            'etapa' => $entrada['etapa'] ?? (string) $ativa['etapa'],
            'tipo' => $entrada['tipo'] ?? null,
            'canal' => $entrada['canal'] ?? null,
            'situacao' => $entrada['situacao'] ?? null,
            'declaracao' => $entrada['declaracao'] ?? null,
        ]);
    }

    /**
     * Primeira promessa da OS. Recusa se já houver ativo (a regra de um ativo por
     * OS é do banco; aqui a recusa é legível).
     *
     * @param  array{data?:mixed,etapa?:string,urgente?:bool,usuarios_id?:int|null,motivo?:string,acordo_cliente?:mixed}  $entrada
     * @return array<string,mixed>
     */
    public function criar(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (is_array($atual)) {
            return $this->recusado('compromisso_existente', 'Esta OS já tem compromisso ativo em ' . $atual['data_comprometida'] . '. Use renegociar.', ['compromisso' => $atual]);
        }

        $data = $this->normalizarData($entrada['data'] ?? null);
        if ($data === null) {
            $sugerida = $this->sugerirData($idOs);

            return $this->recusado('data_obrigatoria', 'Informe a data prometida. Sugestão do sistema: ' . $sugerida['data'] . ($sugerida['com_vaga'] ? '.' : ' (sem vaga: use urgência).'), ['sugestao' => $sugerida]);
        }

        return $this->reservar($idOs, $data, $entrada);
    }

    /**
     * HOM-16-R1 — ÚNICA porta de entrada do acordo do cliente.
     *
     * O acordo é fato declarado pelo operador, e só existe quando a situação
     * escolhida é "cliente_concordou". Uma marcação de `acordo_cliente` sem essa
     * situação (ou uma situação de não-aceite com acordo) é recusada em vez de
     * ser reinterpretada: é isso que impede a alteração unilateral de aparecer no
     * Radar como renegociação bem-sucedida. Retorno:
     *   ['ok'=>bool, 'acordo'=>?int, 'mensagem'=>?string]
     *
     * @param mixed $acordoBruto  valor vindo do POST (nunca injetado pela camada)
     * @return array{ok:bool,acordo:?int,mensagem:?string}
     */
    private function acordoDaSituacao($acordoBruto, ?string $situacao, bool $derivadaDaSituacao = false): array
    {
        $normalizado = $this->normalizarAcordo($acordoBruto);

        if ($situacao === null) {
            // Chamador não trabalha com o vocabulário de situações: mantém o
            // comportamento histórico do acordo declarado.
            return ['ok' => true, 'acordo' => $normalizado, 'mensagem' => null];
        }

        if ($normalizado === 1 && $situacao !== self::SITUACAO_ACORDO) {
            return ['ok' => false, 'acordo' => null, 'mensagem' => 'A situação registrada foi "' . $situacao . '", que não declara concordância do cliente: o acordo não pode ser gravado junto dela. Ajuste a situação para a que de fato aconteceu.'];
        }

        if ($derivadaDaSituacao) {
            // HOM-16-R1: no fluxo operacional a escolha da situação É a declaração.
            // "Cliente concordou" produz acordo; as demais produzem exatamente o que
            // dizem (pendência, recusa, tentativa, sem contato) e nunca um aceite.
            return ['ok' => true, 'acordo' => $situacao === self::SITUACAO_ACORDO ? 1 : $normalizado, 'mensagem' => null];
        }

        return ['ok' => true, 'acordo' => $normalizado, 'mensagem' => null];
    }

    /**
     * Substitui a promessa vigente por outra, com ACORDO EXPLÍCITO do cliente
     * (contrato estrito F03, preservado para a API `os/renegociarPrazo` e para a
     * aba de compromissos). HOM-16-R1: o fluxo operacional da OS usa `negociar()`,
     * que não exige aceite; este método continua recusando `acordo_cliente != 1`
     * justamente porque ele AFIRMA um novo prazo acordado.
     *
     * @param  array{data?:mixed,motivo?:string,acordo_cliente?:mixed,urgente?:bool,usuarios_id?:int|null,etapa?:string}  $entrada
     * @return array<string,mixed>
     */
    public function renegociar(int $idOs, array $entrada = []): array
    {
        return $this->mudarPromessa($idOs, $entrada, true);
    }

    /**
     * HOM-16-R1 — alteração da data OPERACIONAL com a situação real do contato.
     *
     * Diretriz do proprietário: uma alteração de data pode ocorrer mesmo quando o
     * cliente concordou, foi informado e não respondeu, não foi localizado, não
     * concordou, ou ainda nem foi contatado. Todas essas situações são registráveis
     * e nenhuma delas bloqueia a oficina. O que NÃO se faz aqui é inventar aceite:
     * `acordo_cliente` só vale 1 com `situacao_negociacao = cliente_concordou`, e é
     * essa coluna (não a data nova) que o Radar usa para distinguir renegociação
     * acordada de alteração unilateral.
     *
     * @param  array{data?:mixed,motivo?:string,acordo_cliente?:mixed,urgente?:bool,usuarios_id?:int|null,etapa?:string,tipo?:string,canal?:string,situacao?:string,declaracao?:string}  $entrada
     * @return array<string,mixed>
     */
    public function negociar(int $idOs, array $entrada = []): array
    {
        return $this->mudarPromessa($idOs, $entrada, false);
    }

    /**
     * Núcleo comum de `renegociar()` (acordo obrigatório) e `negociar()` (acordo
     * opcional). Uma única implementação de reserva, trilha e encerramento da
     * linha anterior: os dois vocabulários não podem divergir em integridade.
     *
     * @param  array<string,mixed>  $entrada
     */
    private function mudarPromessa(int $idOs, array $entrada, bool $exigeAcordo): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso', 'Esta OS ainda não tem compromisso ativo para renegociar.', ['sugestao' => $this->sugerirData($idOs)]);
        }

        $situacaoBruta = mb_strtolower(trim((string) ($entrada['situacao'] ?? '')), 'UTF-8');
        $situacao = $situacaoBruta === '' ? null : $situacaoBruta;
        if ($situacao !== null && ! in_array($situacao, self::SITUACOES, true)) {
            return $this->recusado('situacao_invalida', 'Situação da negociação desconhecida: ' . $situacao . '. Registre uma das opções do diálogo.', ['compromisso' => $atual]);
        }

        $propostaNova = $this->normalizarData($entrada['proposta'] ?? null);
        $promessaProposta = $propostaNova;
        $situacaoProposta = mb_strtolower(trim((string) ($entrada['situacao'] ?? '')), 'UTF-8');
        if ($propostaNova !== null && $situacaoProposta !== self::SITUACAO_PENDENCIA) {
            return $this->recusado('situacao_invalida', 'Uma proposta não confirmada precisa ficar aguardando confirmação.');
        }
        if ($propostaNova !== null && $this->normalizarAcordo($entrada['acordo_cliente'] ?? null) === 1) {
            return $this->recusado('acordo_inconsistente', 'Uma proposta pendente não pode ser marcada como aceita.');
        }
        $acordoResultado = $this->acordoDaSituacao($entrada['acordo_cliente'] ?? null, $situacao === '' ? null : $situacao, !$exigeAcordo);
        if (! $acordoResultado['ok']) {
            return $this->recusado('acordo_inconsistente', (string) $acordoResultado['mensagem'], ['compromisso' => $atual]);
        }
        $acordo = $acordoResultado['acordo'];

        if ($exigeAcordo && $acordo !== 1) {
            return $this->recusado('acordo_obrigatorio', 'Registrar um novo prazo ACORDADO exige a confirmação explícita de concordância do cliente. Para mover apenas a data operacional sem aceite, registre a situação real do contato.', [
                'compromisso' => $atual,
                'acordo' => $acordo,
            ]);
        }

        if (!$exigeAcordo && $situacao === null && $acordo !== 1) {
            // HOM-16-R1: não se exige aceite, mas exige-se FIDELIDADE. Sem situação e
            // sem acordo não há fato comercial registrado, e a trilha viraria
            // reescrita anônima de prazo. Qualquer uma das cinco situações serve —
            // inclusive "ainda não contatado".
            return $this->recusado('situacao_obrigatoria', 'Alterar a data prometida de uma OS com promessa vigente exige registrar a situação real do contato com o cliente (concordou, aguardando confirmação, não localizado, não concordou ou ainda não contatado).', [
                'compromisso' => $atual,
            ]);
        }

        $motivo = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
        if ($motivo === '') {
            return $this->recusado('motivo_obrigatorio', 'Renegociar um prazo exige o motivo registrado.', ['compromisso' => $atual]);
        }

        $nova = $this->normalizarData($entrada['data'] ?? null);
        if ($nova === null) {
            return $this->recusado('data_invalida', 'Informe a nova data no formato AAAA-MM-DD.', ['compromisso' => $atual]);
        }
        // A urgência da OS (persistida ou da entrada) autoriza feriado/fim de
        // semana também na renegociação, com o mesmo contrato da criação.
        $validacao = $this->validarData($nova, $this->entradaEhUrgente($entrada, $this->modelo->os($idOs)));
        if (! $validacao['ok']) {
            return $validacao + ['compromisso' => $atual];
        }
        if ($validacao['data'] === (string) $atual['data_comprometida']) {
            return $this->recusado('sem_mudanca', 'A nova data é igual à já prometida; nada foi renegociado.', ['compromisso' => $atual]);
        }

        if (! $exigeAcordo && $propostaNova !== null && $situacao === self::SITUACAO_PENDENCIA && $acordo !== 1) {
            return $this->registrarTentativaContato($idOs, [
                'observacao' => $entrada['declaracao'] ?? $motivo,
                'motivo' => $motivo,
                'proposta' => $entrada['proposta'] ?? null,
                'situacao' => $entrada['situacao'] ?? null,
                'canal' => $entrada['canal'] ?? null,
                'declaracao' => $entrada['declaracao'] ?? $motivo,
                'usuarios_id' => $entrada['usuarios_id'] ?? null,
            ]);
        }

        $os = $this->modelo->os($idOs);

        return $this->reservar($idOs, $validacao['data'], [
            'etapa' => $entrada['etapa'] ?? (string) $atual['etapa'],
            'urgente' => $this->entradaEhUrgente($entrada, $os),
            'usuarios_id' => $entrada['usuarios_id'] ?? null,
            'motivo' => $motivo,
            'acordo_cliente' => $acordo,
            'anterior' => $atual,
            // HOM-16-R1 (R21): marca a substituição como operacional SEM aceite, para
            // o reservar() zerar o acordo da linha encerrada. Sem isso uma OS que tinha
            // acordo registrado continuaria contável como "renegociação acordada" mesmo
            // depois de uma mudança unilateral.
            'renegociacao_sem_acordo' => ! $exigeAcordo && $acordo !== 1,
            'confirmacao_pendente' => ! empty($entrada['confirmacao_pendente']),
            // HOM-16 §4: canal, situação, tipo e justificativa acompanham a reserva,
            // e a transição os grava na mesma transação que substitui a promessa.
            'tipo' => 'renegociacao',
            'canal' => $entrada['canal'] ?? null,
            'situacao' => $entrada['situacao'] ?? null,
            'declaracao' => $entrada['declaracao'] ?? null,
            'origem' => in_array((string) ($entrada['origem'] ?? ''), ['correcao', 'portal', 'api'], true) ? (string) $entrada['origem'] : 'operador',
        ]);
    }

    /**
     * Correção ADMINISTRATIVA de uma promessa registrada errada (dedo no dia,
     * data trocada nadigitação). Exige justificativa e autor, PRESERVA a linha
     * anterior e — diferente da renegociação — NÃO declara concordância do cliente.
     *
     * É exatamente isso que fecha a porta de fabricar desempenho: a fórmula de
     * qualidade só conta `renegociado_tempestivo` com `acordo_cliente = 1`. Uma
     * correção entra com acordo nulo, então o evento antigo cai em
     * `vencido_sem_resposta`/`renegociado_tardio` conforme a data real, e o atraso
     * histórico continua no indicador. `origem = 'correcao'` deixa a trilha legível
     * no relatório de motivos.
     *
     * @param array{data?:mixed,motivo?:string,usuarios_id?:int|null,etapa?:string} $entrada
     * @return array<string,mixed>
     */
    public function corrigirCompromisso(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso', 'Esta OS não tem compromisso ativo para corrigir.', ['sugestao' => $this->sugerirData($idOs)]);
        }
        $motivo = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
        if ($motivo === '') {
            return $this->recusado('motivo_obrigatorio', 'Correção administrativa exige a justificativa do erro.', ['compromisso' => $atual]);
        }
        // Sem autor identificado não existe correção administrativa: quem corrigiu é
        // parte do fato, senão a trilha vira edição anônima de passado.
        if ($this->normalizarUsuario($entrada['usuarios_id'] ?? null) === null) {
            return $this->recusado('autor_obrigatorio', 'A correção administrativa precisa identificar o operador responsável.');
        }
        $nova = $this->normalizarData($entrada['data'] ?? null);
        if ($nova === null) {
            return $this->recusado('data_invalida', 'Informe a data correta no formato AAAA-MM-DD.', ['compromisso' => $atual]);
        }

        // Caminho próprio, NÃO `renegociar()`: renegociar exige acordo = 1 e a
        // correção administrativa justamente NÃO declara acordo. `reservar()` fecha a
        // linha anterior como `renegociado` (preservando data, motivo e autor no
        // histórico) e abre a nova com `acordo_cliente = null`, então a fórmula de
        // qualidade não pode contar isto como renegociação tempestiva.
        $validacao = $this->validarData($nova, $this->entradaEhUrgente($entrada, $this->modelo->os($idOs)));
        if (! $validacao['ok']) {
            return $validacao + ['compromisso' => $atual];
        }
        if ($validacao['data'] === (string) $atual['data_comprometida']) {
            return $this->recusado('sem_mudanca', 'A data informada é a mesma já registrada; nada foi corrigido.', ['compromisso' => $atual]);
        }

        return $this->reservar($idOs, $validacao['data'], [
            'etapa' => $entrada['etapa'] ?? (string) $atual['etapa'],
            'urgente' => $this->entradaEhUrgente($entrada, $this->modelo->os($idOs)),
            'usuarios_id' => $entrada['usuarios_id'] ?? null,
            'motivo' => 'Correção administrativa: ' . $motivo,
            // Nulo de propósito: correção não é concordância do cliente.
            'acordo_cliente' => null,
            'anterior' => $atual,
            'tipo' => 'correcao_administrativa',
            'canal' => $entrada['canal'] ?? null,
            'declaracao' => $entrada['declaracao'] ?? $motivo,
            'origem' => 'correcao',
        ]);
    }

    /** Proposta não resolvida associada ao compromisso ativo. */
    public function propostaPendente(int $idOs): ?array
    {
        if (! $this->esquemaDisponivel() || ! is_object($this->modelo)) {
            return null;
        }
        $ativa = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($ativa)) {
            return null;
        }
        $pendente = null;
        foreach ($this->modelo->transicoesPorOs($idOs) as $linha) {
            if ((int) ($linha['compromisso_id'] ?? 0) !== (int) $ativa['id']) {
                continue;
            }
            $evento = (string) ($linha['evento'] ?? '');
            if ($evento === self::EVENTO_PROPOSTA_PENDENTE) {
                $pendente = $linha;
            } elseif (in_array($evento, ['confirmacao_cliente', 'recusa_cliente'], true)) {
                $pendente = null;
            }
        }
        return $pendente;
    }

    /**
     * HOM-16 §6 (R1) — confirmação POSTERIOR do cliente, sem nova alteração de data.
     *
     * A promessa já foi movida antes com a situação real do contato (pendência, não
     * localizado, recusa, sem contato). Quando o cliente confirma depois, isso é um
     * FATO NOVO do atendimento: entra no histórico com sua própria data/hora reais
     * (`criado_em = agora`, `aprovacao_cliente_em` só com prova digital futura), e NÃO
     * regrava nenhuma data, não reserva vaga e não tem retroatividade.
     *
     * @return array<string,mixed>
     */
    public function confirmarNegociacao(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso', 'Esta OS não tem compromisso vigente para o qual registrar confirmação do cliente.');
        }

        $situacaoBruta = mb_strtolower(trim((string) ($entrada['situacao'] ?? '')), 'UTF-8');
        $confirmou = $this->normalizarAcordo($entrada['acordo_cliente'] ?? null) === 1;
        if ($confirmou) {
            if ($situacaoBruta !== '' && $situacaoBruta !== self::SITUACAO_ACORDO) {
                return $this->recusado('acordo_inconsistente', 'A situação informada não é de concordância: não é possível confirmar acordo com ela.');
            }
            $situacao = self::SITUACAO_ACORDO;
        } else {
            // O operador também pode registrar a RECUSA do cliente depois, com a mesma
            // fidelidade: recusa é fato, não se converte em aceito para limpar o radar.
            $situacao = in_array($situacaoBruta, self::SITUACOES, true) ? $situacaoBruta : null;
            if ($situacao === null || $situacao === self::SITUACAO_ACORDO) {
                return $this->recusado('situacao_invalida', 'Registre a situação real do contato (cliente concordou, não concordou, não localizado ou aguardando confirmação).');
            }
        }

        $texto = $this->normalizarTexto($entrada['declaracao'] ?? $entrada['observacao'] ?? $entrada['motivo'] ?? null, 2000);
        if ($texto === '') {
            return $this->recusado('texto_obrigatorio', 'Descreva o que o cliente respondeu.');
        }
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        if ($usuario === null) {
            return $this->recusado('autor_obrigatorio', 'A confirmação precisa identificar o operador que a registrou.');
        }

        $pendente = $this->propostaPendente($idOs);
        if (is_array($pendente) && (int) ($pendente['compromisso_id'] ?? 0) !== (int) $atual['id']) {
            // Uma proposta superada recebe a resposta no próprio histórico; a vigente não muda.
            return $this->atualizarNegociacao((int) $pendente['compromisso_id'], [
                'situacao' => $situacao,
                'canal' => $entrada['canal'] ?? $pendente['canal'] ?? null,
                'declaracao' => $texto,
                'acordo_cliente' => $confirmou ? 1 : 0,
                'usuarios_id' => $usuario,
            ]);
        }
        if (is_array($pendente) && (int) ($pendente['compromisso_id'] ?? 0) === (int) $atual['id'] && $situacao === self::SITUACAO_RECUSA) {
            return $this->atualizarNegociacao((int) $atual['id'], [
                'situacao' => $situacao, 'canal' => $entrada['canal'] ?? $pendente['canal'] ?? null,
                'declaracao' => $texto, 'acordo_cliente' => 0, 'usuarios_id' => $usuario,
            ]);
        }
        if (is_array($pendente) && (int) ($pendente['compromisso_id'] ?? 0) === (int) $atual['id'] && $confirmou && $situacao === self::SITUACAO_ACORDO) {
            $proposta = Os_compromisso_prazo::normalizarData($pendente['data_nova'] ?? null);
            if ($proposta === null) {
                return $this->recusado('proposta_invalida', 'A proposta pendente não contém data válida; a promessa vigente permanece.');
            }
            $urgente = $this->entradaEhUrgente([], $this->modelo->os($idOs));
            $validacaoProposta = $this->validarData($proposta, $urgente);
            if (! ($validacaoProposta['ok'] ?? false)) {
                return $validacaoProposta + ['compromisso' => $atual, 'proposta_pendente' => $pendente];
            }
            return $this->renegociar($idOs, [
                'data' => $validacaoProposta['data'], 'etapa' => (string) $atual['etapa'], 'urgente' => $urgente,
                'motivo' => (string) ($pendente['motivo'] ?? 'Proposta confirmada pelo cliente.'),
                'acordo_cliente' => 1, 'usuarios_id' => $usuario, 'anterior' => $atual,
                'tipo' => 'renegociacao', 'canal' => $entrada['canal'] ?? $pendente['canal'] ?? null,
                'situacao' => self::SITUACAO_ACORDO, 'declaracao' => $texto, 'origem' => 'operador',
                'confirmacao_pendente' => true,
            ]);
        }

        $agora = $this->agora()->format('Y-m-d H:i:s');
        $trilha = $this->trilhaNegociacao([
            'tipo' => 'ocorrecao',
            'canal' => $entrada['canal'] ?? null,
            'situacao' => $situacao,
            'declaracao' => $texto,
        ]);
        // A situação é o fato; nada aqui toca a data, e `aprovacao_cliente_em`
        // continua intocável — aprovação digital do cliente é integração futura.
        $trilha['situacao_negociacao'] = $situacao;

        return $this->transacaoComDias([(string) $atual['data_comprometida']], $idOs, function () use ($atual, $texto, $usuario, $agora, $trilha, $confirmou): array {
            if (! $this->modelo->inserirTransicao(array_merge([
                'compromisso_id' => (int) $atual['id'],
                'os_id' => (int) $atual['os_id'],
                'evento' => $confirmou ? 'confirmacao_cliente' : 'tentativa_contato',
                'estado_anterior' => (string) $atual['estado'],
                'estado_novo' => (string) $atual['estado'],
                'data_anterior' => (string) $atual['data_comprometida'],
                'data_nova' => (string) $atual['data_comprometida'],
                'acordo_cliente' => $confirmou ? 1 : 0,
                'motivo' => $texto,
                'usuarios_id' => $usuario,
                'criado_em' => $agora,
                'visivel_cliente' => 0,
            ], $trilha))) {
                return $this->falha('Falha ao registrar a resposta do cliente.');
            }

            // A linha VIGENTE passa a carregar o aceite, sem trocar de data: é a
            // referência que a fórmula do Radar lê para chamar este ciclo de
            // "renegociação tempestiva com acordo" quando a promessa original ainda
            // não venceu, ou de "renegociação tardia" quando já tinha vencido.
            if ($confirmou) {
                $mudanca = ['acordo_cliente' => 1, 'verificado' => 1];
                if ($this->modelo->atualizarCompromisso((int) $atual['id'], $mudanca) === false) {
                    return $this->falha('Falha ao registrar o acordo na promessa vigente.');
                }
            }

            return $this->ok(
                $confirmou ? 'confirmacao_registrada' : 'resposta_registrada',
                $confirmou
                    ? 'Cliente confirmou o prazo vigente de ' . $atual['data_comprometida'] . '. Nenhuma data foi alterada.'
                    : 'Resposta do cliente registrada no histórico; a promessa de ' . $atual['data_comprometida'] . ' permanece.',
                ['compromisso' => $atual]
            );
        });
    }

    /**
     * Cumpre o compromisso conforme a NATUREZA da promessa (diagnóstico,
     * orçamento, conclusão técnica). F04: a data de cumprimento é técnica e
     * própria; `os.dataEntrega` não é lida nem escrita aqui, e a vaga do dia é
     * liberada na hora — mesmo com o equipamento ainda na oficina.
     *
     * @return array<string,mixed>
     */
    public function resolver(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso', 'Esta OS não tem compromisso ativo para cumprir.');
        }

        $dataEfetiva = $this->normalizarData($entrada['data_efetiva'] ?? null) ?? $this->hoje();
        if ($dataEfetiva > $this->hoje()) {
            return $this->recusado('data_efetiva_futura', 'A conclusão técnica não pode ser registrada em uma data futura.');
        }
        if ($dataEfetiva === null) {
            return $this->recusado('data_efetiva_invalida', 'Informe uma data efetiva válida para a conclusão técnica.');
        }
        $validacao = ['ok' => true, 'data' => $dataEfetiva, 'codigo' => null, 'mensagem' => null];

        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $agora = $this->agora()->format('Y-m-d H:i:s');
        $classificacao = $this->classificarCumprimento((string) $atual['data_comprometida'], $validacao['data']);
        $mudanca = [
            'estado' => self::ESTADO_CUMPRIDO,
            'data_efetiva' => $validacao['data'],
            'resolvido_em' => $agora,
            'usuarios_id' => $usuario,
            'verificado' => $usuario !== null ? 1 : (int) ($atual['verificado'] ?? 0),
        ];
        $motivo = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
        if ($motivo !== '') {
            $mudanca['motivo'] = $motivo;
        }
        if (($entrada['etapa_comprida'] ?? null) !== null) {
            $mudanca['etapa'] = $this->normalizarEtapa($entrada['etapa_comprida']) ?? $atual['etapa'];
        }

        return $this->transacaoComDias([(string) $atual['data_comprometida']], $idOs, function () use ($atual, $mudanca, $validacao, $usuario, $agora, $classificacao): array {
            if (! $this->modelo->atualizarCompromisso((int) $atual['id'], $mudanca)) {
                return $this->falha('Falha ao fechar o compromisso de prazo.');
            }
            if (! $this->modelo->inserirTransicao($this->transicao($atual, self::ESTADO_CUMPRIDO, $atual['estado'], self::ESTADO_CUMPRIDO, 'Cumprido em ' . $validacao['data'] . ' (' . $classificacao . ').', $usuario, $agora))) {
                return $this->falha('Falha ao registrar o histórico do compromisso.');
            }

            return $this->ok('cumprido', 'Compromisso cumprido em ' . $validacao['data'] . '. A vaga de ' . $atual['data_comprometida'] . ' foi liberada.', [
                'compromisso' => $atual + $mudanca,
                'classificacao' => $classificacao,
                'vaga_liberada' => (string) $atual['data_comprometida'],
            ]);
        });
    }

    /**
     * §12 — Sem Conserto como RESOLUÇÃO TÉCNICA válida, com pontualidade medida.
     *
     * Diferente de `cancelar()` (o cliente desistiu: não há o que medir) e de
     * `resolver()` genérico (reparo concluído). Aqui o fato técnico é "a oficina
     * deu a resposta definitiva de que o equipamento não tem conserto", e a
     * promessa feita ao cliente era de dar essa resposta até a data prometida. Daí:
     *
     *   prometido 23, sem conserto no 22 -> adiantado
     *   prometido 23, sem conserto no 23 -> em dia
     *   prometido 23, sem conserto no 24 -> atrasado (o atraso não é apagado)
     *
     * Limites que esta função NÃO cruza, por exigência do requisito:
     *  - não simula reparo bem-sucedido: nenhum `os_finalizacoes` é escrito, e nada
     *    afirma que o equipamento ficou pronto;
     *  - não preenche `dataEntrega` (retirada física é fato separado, §16);
     *  - não toca estoque, financeiro, garantia ou notificações (efeitos legítimos do
     *    fluxo de OS continuam pertencendo ao controller);
     *  - libera a vaga imediatamente, que é o que §10 manda para o status.
     *
     * O estado fica `cumprido` porque é o único balde avaliável da fórmula, e
     * cumpriu-se a PROMESSA DE RESPOSTA — o `motivo` e o evento do histórico
     * registram explicitamente que a resposta foi "sem conserto", para a linha nunca
     * ser lida como reparo concluído.
     *
     * @param array{motivo?:string,usuarios_id?:int|null,data_efetiva?:mixed,origem?:string} $entrada
     * @return array<string,mixed>
     */
    public function resolverSemConserto(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            // Sem promessa vigente não há pontualidade a medir: o status em si é
            // gravado pelo fluxo da OS, e aqui não se inventa compromisso.
            return $this->ok('nada_a_fazer', 'Sem compromisso ativo para encerrar como resolução técnica.', []);
        }

        // A data da resolução é o dia em que a resposta foi dada. `data_efetiva` só é
        // aceita quando vier do registro real (transição histórica); nunca se aceita
        // data futura, que fabricaria pontualidade antes do fato.
        $resolucao = $this->normalizarData($entrada['data_efetiva'] ?? null) ?? $this->hoje();
        if ($resolucao > $this->hoje()) {
            $resolucao = $this->hoje();
        }

        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $agora = $this->agora()->format('Y-m-d H:i:s');
        $classificacao = $this->classificarCumprimento((string) $atual['data_comprometida'], $resolucao);
        $motivo = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
        $motivo = $motivo !== '' ? $motivo : 'Sem conserto: resolução técnica registrada pelo status.';

        $mudanca = [
            'estado' => self::ESTADO_CUMPRIDO,
            'data_efetiva' => $resolucao,
            'resolvido_em' => $agora,
            'usuarios_id' => $usuario ?? ($atual['usuarios_id'] ?? null),
            'verificado' => ($usuario !== null || (int) ($atual['verificado'] ?? 0) === 1) ? 1 : 0,
            'motivo' => $motivo,
        ];

        return $this->transacaoComDias([(string) $atual['data_comprometida']], $idOs, function () use ($atual, $mudanca, $motivo, $usuario, $agora, $resolucao, $classificacao): array {
            if (! $this->modelo->atualizarCompromisso((int) $atual['id'], $mudanca)) {
                return $this->falha('Falha ao encerrar o compromisso como resolução técnica; a OS não foi alterada.');
            }
            if (! $this->modelo->inserirTransicao($this->transicao(
                $atual, 'sem_conserto', (string) $atual['estado'], self::ESTADO_CUMPRIDO,
                $motivo . ' Resposta dada em ' . $resolucao . ' (prometido: ' . (string) $atual['data_comprometida'] . '; ' . $classificacao . ').',
                $usuario, $agora
            ))) {
                return $this->falha('Falha ao registrar o histórico da resolução sem conserto.');
            }

            return $this->ok('sem_conserto', 'Compromisso resolvido como sem conserto em ' . $resolucao . '. A vaga de ' . $atual['data_comprometida'] . ' foi liberada.', [
                'compromisso' => $atual + $mudanca,
                'vaga_liberada' => (string) $atual['data_comprometida'],
                'classificacao_temporal' => $classificacao,
                'reparo_concluido' => false,
            ]);
        });
    }

    /**
     * Cancela a promessa: libera capacidade imediatamente, preserva linha e
     * motivo, sem sucesso técnico fictício e sem tocar em data de entrega.
     *
     * @return array<string,mixed>
     */
    public function cancelar(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso', 'Esta OS não tem compromisso ativo para cancelar.');
        }

        $motivo = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
        if ($motivo === '') {
            return $this->recusado('motivo_obrigatorio', 'Cancelar um compromisso exige o motivo registrado.', ['compromisso' => $atual]);
        }

        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $agora = $this->agora()->format('Y-m-d H:i:s');
        $mudanca = [
            'estado' => self::ESTADO_CANCELADO,
            'resolvido_em' => $agora,
            'motivo' => $motivo,
            'usuarios_id' => $usuario,
            'verificado' => $usuario !== null ? 1 : (int) ($atual['verificado'] ?? 0),
        ];

        return $this->transacaoComDias([(string) $atual['data_comprometida']], $idOs, function () use ($atual, $mudanca, $motivo, $usuario, $agora): array {
            if (! $this->modelo->atualizarCompromisso((int) $atual['id'], $mudanca)) {
                return $this->falha('Falha ao cancelar o compromisso de prazo.');
            }
            if (! $this->modelo->inserirTransicao($this->transicao($atual, self::ESTADO_CANCELADO, $atual['estado'], self::ESTADO_CANCELADO, $motivo, $usuario, $agora))) {
                return $this->falha('Falha ao registrar o histórico do cancelamento.');
            }

            return $this->ok('cancelado', 'Compromisso cancelado. A vaga de ' . $atual['data_comprometida'] . ' foi liberada.', [
                'compromisso' => $atual + $mudanca,
                'vaga_liberada' => (string) $atual['data_comprometida'],
            ]);
        });
    }

    /**
     * Registra tentativa de contato SEM confirmação do cliente. Não altera o
     * compromisso, não cria reserva nova, não melhora indicador: a promessa e a
     * data originais permanecem, e o atraso continua refletido na qualidade.
     *
     * HOM-16 D: aceita também a trilha estruturada (canal + situação da negociação
     * + justificativa) e a data proposta ao cliente. A proposta fica escrita no
     * motivo do evento e NUNCA substitui a data vigente — é registro de contato, não
     * renegociação, e por isso não libera a vaga nem contabiliza acordo.
     *
     * @return array<string,mixed>
     */
    public function registrarTentativaContato(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso', 'Esta OS não tem compromisso ativo para o qual registrar tentativa.');
        }

        $motivo = $this->normalizarTexto($entrada['observacao'] ?? $entrada['motivo'] ?? 'Cliente não localizado.', 255);
        $proposta = $this->normalizarData($entrada['proposta'] ?? null);
        $situacao = mb_strtolower(trim((string) ($entrada['situacao'] ?? '')), 'UTF-8');
        if ($situacao !== '' && ! in_array($situacao, self::SITUACOES, true)) {
            return $this->recusado('situacao_invalida', 'Situação de contato inválida.');
        }
        if ($proposta !== null) {
            $motivo = $this->normalizarTexto($motivo . ' Proposta apresentada: ' . $proposta . '.', 255);
        }
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $agora = $this->agora()->format('Y-m-d H:i:s');
        $trilha = $this->trilhaNegociacao([
            'tipo' => $proposta !== null ? 'renegociacao' : 'tentativa_contato',
            'canal' => $entrada['canal'] ?? null,
            'situacao' => $situacao !== '' ? $situacao : null,
            'declaracao' => $entrada['declaracao'] ?? $entrada['observacao'] ?? $motivo,
        ]);

        return $this->transacaoComDias([(string) $atual['data_comprometida']], $idOs, function () use ($atual, $motivo, $usuario, $agora, $trilha, $proposta): array {
            if (! $this->modelo->inserirTransicao(array_merge([
                'compromisso_id' => (int) $atual['id'],
                'os_id' => (int) $atual['os_id'],
                'evento' => $proposta !== null ? self::EVENTO_PROPOSTA_PENDENTE : 'tentativa_contato',
                'estado_anterior' => (string) $atual['estado'],
                'estado_novo' => (string) $atual['estado'],
                'data_anterior' => (string) $atual['data_comprometida'],
                'data_nova' => $proposta ?? (string) $atual['data_comprometida'],
                'acordo_cliente' => 0,
                'motivo' => $motivo,
                'usuarios_id' => $usuario,
                'criado_em' => $agora,
                'visivel_cliente' => 0,
            ], $trilha))) {
                return $this->falha('Falha ao registrar a tentativa de contato.');
            }

            return $this->ok($proposta !== null ? 'proposta_pendente' : 'tentativa_registrada', $proposta !== null
                ? 'Proposta de ' . $proposta . ' registrada como pendente. A promessa vigente de ' . $atual['data_comprometida'] . ' permanece ativa.'
                : 'Tentativa registrada. O compromisso original de ' . $atual['data_comprometida'] . ' permanece.', [
                'compromisso' => $atual,
                'proposta' => $proposta,
            ]);
        });
    }

    /**
     * Regularização de legado pelo operador: cria o compromisso estruturado a
     * partir de uma data que o operador informa como a prometida. A linha nasce
     * marcada como origem legada e continua `verificado` apenas com autor
     * identificado; nenhuma data é inventada e nenhuma OS é reescrita.
     *
     * @return array<string,mixed>
     */
    public function regularizarLegado(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        if (is_array($this->modelo->compromissoAtivoPorOs($idOs))) {
            return $this->recusado('compromisso_existente', 'Esta OS já tem compromisso ativo estruturado.');
        }

        $data = $this->normalizarData($entrada['data'] ?? $this->modelo->os($idOs)->dataFinal ?? null);
        if ($data === null) {
            return $this->recusado('data_obrigatoria', 'Informe a data prometida original; sem evidência não há o que regularizar.');
        }
        $validacao = $this->validarData($data);
        if (! $validacao['ok']) {
            return $validacao;
        }

        $saida = $this->reservar($idOs, $validacao['data'], [
            'etapa' => $entrada['etapa'] ?? self::ETAPA_PADRAO,
            'urgente' => (bool) ($entrada['urgente'] ?? false),
            'usuarios_id' => $entrada['usuarios_id'] ?? null,
            'motivo' => $entrada['motivo'] ?? 'Regularização de compromisso legado pelo operador.',
            // HOM-16 E: regularização inicial é tipo próprio, sem negociação
            // nenhuma — não declara acordo, não escolhe canal, não fabrica
            // negociação histórica; só dá forma estruturada a um fato anterior.
            'tipo' => 'regularizacao_legado',
            'declaracao' => $entrada['declaracao'] ?? null,
            'origem' => 'legado',
            'data_passada_permitida' => true,
        ]);

        return $saida;
    }

    // ------------------------------------------------- finalização técnica ----

    /**
     * Registra a DATA E HORA em que o equipamento ficou pronto — fato próprio,
     * distinto da promessa (`os_compromissos.data_comprometida`), da previsão
     * legada (`os.dataFinal`) e da retirada física (`os.dataEntrega`).
     *
     * Idempotência de verdade: o evento já existente NUNCA é sobrescrito, e a
     * invariante não depende só de "leio-e-gravo" — a UNIQUE `uq_os_finalizacao_aberta`
     * sobre a coluna gerada fecha a porta para duas conexões que disputem o mesmo
     * ciclo. Re-salvar uma OS já finalizada devolve `ja_registrado` com o timestamp
     * original, sem mover a data.
     *
     * Não inventa nada: sem `finalizado_em` explícita usa o instante REAL da
     * operação no fuso operacional, e nenhuma OS legada recebe evento retroativo.
     * Roda na transação do chamador (que já mantém a OS sob FOR UPDATE no caminho
     * web), então status, finalização, compromisso e histórico comitam juntos.
     *
     * @param array{finalizado_em?:string|null,usuarios_id?:int|null,motivo?:string|null,status_anterior?:string|null,origem?:string,compromisso_id?:int|null,encerrar_compromisso?:bool} $entrada
     * @return array<string,mixed>
     */
    public function registrarFinalizacaoTecnica(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel() || ! is_object($this->modelo)) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        if (! method_exists($this->modelo, 'registrarFinalizacao') || ! $this->modelo->finalizacoesProntas()) {
            // Banco sem a migration 20261221130000: degradação controlada. A OS é
            // salva normalmente, sem finalização canônica; nada é inventado.
            return $this->ok('indisponivel', 'Finalização técnica ainda não disponível neste banco; nada foi gravado.', ['finalizacao' => null]);
        }

        $explicita = $this->normalizarData($entrada['finalizado_em'] ?? null);
        $agora = $this->agora();
        if ($explicita !== null && $explicita > $this->hoje()) {
            return $this->recusado('finalizacao_futura', 'A finalização técnica não pode ser registrada em data futura.');
        }
        // Data explícida => meia-noite + hora real do instante, para não perder o
        // requisito de "data E hora" quando o operador informa só o dia.
        $instante = $explicita !== null
            ? $explicita . ' ' . $agora->format('H:i:s')
            : $agora->format('Y-m-d H:i:s');

        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $os = $this->modelo->os($idOs);
        if (! is_object($os)) {
            return $this->recusado('os_inexistente', 'A OS informada não existe.');
        }

        $agoraRegistro = $this->agora()->format('Y-m-d H:i:s');
        $abertaAntes = $this->modelo->finalizacaoAberta($idOs);
        $isReabertura = $explicita === null && $this->statusNovoEhReabertura((string) ($os->status ?? ''));
        $compromisso = $this->modelo->compromissoAtivoPorOs($idOs);
        $encerrar = $entrada['encerrar_compromisso'] ?? true;

        // Closure não-estática: precisa de $this->modelo para gravar.
        $resultado = $this->transacaoFinalizacao($idOs, function () use ($idOs, $entrada, $instante, $usuario, $abertaAntes, $compromisso, $agoraRegistro): array {
            if (is_array($abertaAntes)) {
                return ['codigo' => 'ja_registrado', 'finalizacao' => $abertaAntes];
            }
            $gravado = $this->modelo->registrarFinalizacao([
                'os_id' => $idOs,
                'compromisso_id' => $compromisso['id'] ?? ($entrada['compromisso_id'] ?? null),
                'finalizado_em' => $instante,
                'origem' => (string) ($entrada['origem'] ?? 'status'),
                'status_anterior' => $entrada['status_anterior'] ?? null,
                'motivo' => $entrada['motivo'] ?? null,
                'usuarios_id' => $usuario,
                'criado_em' => $agoraRegistro,
            ]);
            if (($gravado['estado'] ?? '') === 'falha') {
                return ['falha' => 'Não foi possível registrar a finalização técnica; nada foi gravado.'];
            }

            return ['codigo' => $gravado['estado'] === 'existente' ? 'ja_registrado' : 'registrado', 'finalizacao' => $gravado['linha'] ?? null];
        });

        if (! ($resultado['ok'] ?? false)) {
            return $resultado;
        }
        $codigo = (string) ($resultado['codigo'] ?? 'registrado');
        $finalizacao = $resultado['finalizacao'] ?? null;
        $dataFinalizacao = $this->normalizarData(substr((string) ($finalizacao['finalizado_em'] ?? ''), 0, 10));

        // Libera a vaga imediatamente na finalização (requisito §7). A Etapa da
        // promessa fica no motivo, porque o significado do cumprimento depende dela:
        // uma promessa de DIAGNÓSTICO foi cumprida pelo diagnóstico, não pela
        // conclusão do conserto — o motivo rastreável impede que a tela faça essa
        // confusão. Sem esta liberação, o dia da promessa ficaria ocupado por um
        // equipamento que já saiu da bancada.
        $compromissoEncerrado = null;
        if ($codigo === 'registrado' && $encerrar && is_array($compromisso)) {
            $rotuloEtapa = ['diagnostico' => 'diagnóstico', 'orcamento' => 'orçamento', 'conserto' => 'conclusão técnica', 'entrega' => 'entrega ao cliente'];
            $resolucao = $this->resolver($idOs, [
                'data_efetiva' => $dataFinalizacao ?? $this->hoje(),
                'usuarios_id' => $usuario,
                'motivo' => (string) ($entrada['motivo'] ?? sprintf(
                    'Finalização técnica em %s; promessa de %s encerrada.',
                    (new DateTimeImmutable($instante, Os_compromisso_prazo::zona()))->format('d/m/Y H:i'),
                    $rotuloEtapa[(string) ($compromisso['etapa'] ?? '')] ?? (string) ($compromisso['etapa'] ?? 'promessa')
                )),
            ]);
            if (! ($resolucao['ok'] ?? false)) {
                return $resolucao;
            }
            $compromissoEncerrado = $resolucao['compromisso'] ?? null;
        }

        return $this->ok($codigo, $codigo === 'ja_registrado'
            ? 'A OS já estava finalizada: a data original de finalização foi preservada.'
            : 'Finalização técnica registrada em ' . (new DateTimeImmutable($instante, Os_compromisso_prazo::zona()))->format('d/m/Y H:i') . '.', [
            'finalizacao' => $finalizacao,
            'finalizado_em' => $instante,
            'reabertura' => $isReabertura,
            'compromisso_encerrado' => $compromissoEncerrado,
            'vaga_liberada' => $compromissoEncerrado['data_comprometida'] ?? ($compromisso['data_comprometida'] ?? null),
        ]);
    }

    /** Executa a finalização dentro de transação quando o chamador ainda não abriu. */
    private function transacaoFinalizacao(int $idOs, callable $acao): array
    {
        if ($this->transacaoEmCurso()) {
            return $acao() + ['ok' => true];
        }
        $this->db->trans_begin();
        $saida = $acao();
        if (isset($saida['falha']) || $this->db->trans_status() === false) {
            $this->db->trans_rollback();

            return $this->falha((string) ($saida['falha'] ?? 'Falha transacional ao registrar a finalização técnica.'));
        }
        $this->db->trans_commit();
        $saida['ok'] = true;

        return $saida;
    }

    /** O chamador já abriu transação? CI3 mantém um contador; usamos a própria leitura. */
    private function transacaoEmCurso(): bool
    {
        if (! is_object($this->db) || ! property_exists($this->db, 'trans_depth')) {
            return false;
        }

        return (int) $this->db->trans_depth > 0;
    }

    private function statusNovoEhReabertura(string $status): bool
    {
        return in_array(mb_strtolower(trim($status), 'UTF-8'), ['aberto', 'orçamento', 'orcamento', 'aguardando aprovação', 'aguardando aprovacao', 'autorizado', 'em conserto', 'em_andamento', 'em andamento', 'aguardando peças', 'aguardando pecas'], true);
    }

    /**
     * Finalização vigente da OS (ciclo aberto) para a tela; null se nunca
     * finalizada ou se o banco ainda não tem a tabela.
     *
     * @return array<string,mixed>|null
     */
    public function finalizacaoTecnica(int $idOs): ?array
    {
        if (! is_object($this->modelo) || ! method_exists($this->modelo, 'finalizacaoAberta')) {
            return null;
        }

        return $this->modelo->finalizacaoAberta($idOs);
    }

    /**
     * Todos os ciclos de finalização da OS (reaberturas preservadas), mais a
     * situação derivada para a tela. `concluido` distingue a promessa cumprida do
     * cancelamento — o requisito proíbe usar "cancelado" para cumprimento.
     *
     * @return list<array<string,mixed>>
     */
    public function finalizacoesDaOs(int $idOs): array
    {
        if (! is_object($this->modelo) || ! method_exists($this->modelo, 'finalizacoes')) {
            return [];
        }

        return $this->modelo->finalizacoes($idOs);
    }

    /**
     * HOM-16 §6 — linha do tempo de atendimento da OS.
     *
     * Une em ordem cronológica os FATOS que o sistema já registrou: entrada do
     * equipamento, cada promessa (cumprida antes, na data ou com atraso, vigente,
     * renegociada, cancelada), as tentativas de contato, as ocorrências
     * operacionais, as finalizações técnicas e a retirada física.
     *
     * Nada é inferido: orçamento "apresentado" só aparece se houver compromisso de
     * etapa `orcamento` efetivamente cumprido; aprovação só aparece se `os_historico`
     * registrar a transição de status. Nenhuma linha nasce de preenchimento deduzido
     * de campo — a especificação proíbe fabricar contato, aprovação ou resposta.
     *
     * Cada evento traz `origem` (novo_sistema | importado) e `escopo`
     * (comunicavel | interno). A classificação é metadado para a FUTURA visão do
     * cliente; nada é publicado aqui, e notas internas, dados administrativos e
     * informações de terceiros ficam marcados como internos por padrão.
     *
     * @return list<array<string,mixed>>
     */
    public function linhaDoTempo(int $idOs): array
    {
        $eventos = [];

        if (! is_object($this->modelo)) {
            return $eventos;
        }
        $os = $this->modelo->os($idOs);
        if (is_object($os) && ! empty($os->dataInicial)) {
            $eventos[] = [
                'quando' => (string) $os->dataInicial . ' 00:00:00',
                'tipo' => 'entrada',
                'rotulo' => 'Equipamento recebido',
                'detalhe' => 'Abertura da OS ' . $idOs,
                'origem' => 'os',
                'escopo' => 'comunicavel',
                'autor' => null,
            ];
        }

        $linhas = $this->compromissosDaOs($idOs);
        $finalizacoes = $this->finalizacoesDaOs($idOs);
        // HOM-20: as transições são lidas UMA vez e servem de fonte para a trilha
        // rica de cada negociação. Antes a linha do tempo derivava o movimento só do
        // estado da linha (`motivo` da tabela), e o par `renegociado`+`ativo` que o
        // MESMO salvamento escreve aparecia como duas entradas genéricas e desconexas
        // — exatamente o relato do proprietário na OS 1302, embora canal, situação e
        // justificativa já estivessem persistidos.
        $transicoes = $this->modelo->transicoesPorOs($idOs);
        $nomes = $this->nomesUsuarios(array_merge(
            array_column($linhas, 'usuarios_id'),
            array_column($transicoes, 'usuarios_id'),
            array_column($finalizacoes, 'usuarios_id'),
            array_column($this->modelo->historicoDeStatus($idOs), 'usuarios_id')
        ));

        $etapas = ['diagnostico' => 'diagnóstico', 'orcamento' => 'orçamento', 'conserto' => 'conserto', 'entrega' => 'entrega'];
        $cumprimentos = ['adiantado' => 'antes do prazo', 'em_dia' => 'na data prometida', 'atrasado' => 'com atraso'];

        // HOM-20: a mesma leitura rica alimenta a linha do tempo. Montar aqui (e não
        // só na tela) garante que API, relatório e aba compartilhem a MESMA
        // interpretação do que foi um movimento de negócio.
        $negociacoes = $this->montarNegociacoes($linhas, $transicoes, $this->modelo->compromissoAtivoPorOs($idOs));

        foreach ($linhas as $linha) {
            $prometida = (string) ($linha['data_comprometida'] ?? '');
            $etapa = (string) ($linha['etapa'] ?? '');
            $rotuloEtapa = $etapas[$etapa] ?? $etapa;
            $importado = (string) ($linha['origem'] ?? '') === 'legado';
            $quem = $nomes[(int) ($linha['usuarios_id'] ?? 0)] ?? null;
            $negociacao = $negociacoes[(int) ($linha['id'] ?? 0)] ?? null;
            $marcas = [];
            if ((string) ($linha['urgencia'] ?? '') === self::URGENCIA_URGENTE) {
                $marcas[] = 'urgente';
            }
            if ((int) ($linha['sobre_reserva'] ?? 0) === 1) {
                $marcas[] = 'acima da capacidade do dia';
            }

            // HOM-20: rótulo do MOVIMENTO, não eco do estado da tabela. Quando a
            // trilha existe, a tela diz o que aconteceu com o cliente; quando não
            // existe (legado, importação), diz apenas o que de fato há registrado.
            $rotuloPromessa = $prometida !== ''
                ? (new DateTimeImmutable($prometida))->format('d/m/Y')
                : '—';
            if ($negociacao !== null && ($negociacao['renegociacao'] ?? false)) {
                $anteriorNeg = (string) ($negociacao['promessa_anterior'] ?? '');
                $rotulo = 'Nova promessa: ' . $rotuloPromessa
                    . ($anteriorNeg !== '' ? ' (em vez de ' . (new DateTimeImmutable($anteriorNeg))->format('d/m/Y') . ')' : '');
            } elseif ($negociacao !== null && (string) ($negociacao['tipo_alteracao'] ?? '') === 'nova_etapa') {
                $rotulo = 'Nova etapa prometida: ' . $rotuloPromessa;
            } elseif ($negociacao !== null && (string) ($negociacao['tipo_alteracao'] ?? '') === 'regularizacao_legado') {
                $rotulo = 'Promessa registrada na regularização do histórico';
            } elseif ($negociacao !== null && (string) ($negociacao['tipo_alteracao'] ?? '') === 'correcao_administrativa') {
                $rotulo = 'Promessa corrigida administrativamente: ' . $rotuloPromessa;
            } else {
                $rotulo = $importado
                    ? 'Promessa registrada na regularização do histórico'
                    : ('Data prometida ao cliente: ' . $rotuloPromessa);
            }
            $detalhePromessa = trim($rotuloEtapa . ($marcas === [] ? '' : ' · ' . implode(' · ', $marcas)));
            if ($negociacao !== null && ! empty($negociacao['motivo'])) {
                $detalhePromessa = trim($detalhePromessa . ' · motivo: ' . (string) $negociacao['motivo']);
            }

            $eventoPromessa = [
                'quando' => (string) ($negociacao['criado_em'] ?? '') !== ''
                    ? (string) ($negociacao['criado_em'] ?? '')
                    : (string) ($linha['criado_em'] ?? ''),
                'tipo' => $negociacao !== null && ($negociacao['renegociacao'] ?? false) ? 'renegociado' : ($importado ? 'promessa_importada' : 'promessa'),
                'rotulo' => $rotulo,
                'detalhe' => $detalhePromessa,
                'origem' => $importado ? 'importado' : 'novo_sistema',
                'escopo' => $importado ? 'interno' : 'comunicavel',
                'autor' => $negociacao['autor'] ?? $quem,
                'compromisso_id' => (int) ($linha['id'] ?? 0),
                // HOM-21/22: identidade persistente + trilha integral. A view usa para
                // os botões "Ver detalhes"/"Atualizar negociação" e para exibir motivo,
                // justificativa, canal e situação sem consulta extra.
                'negociacao' => $negociacao,
                'situacao' => $negociacao['situacao_atual'] ?? null,
                'canal' => $negociacao['canal'] ?? null,
                'justificativa' => $negociacao['justificativa'] ?? null,
            ];
            if (! empty($negociacao['possui_pendencia'])) {
                $eventoPromessa['pendencia'] = true;
            }
            if ($negociacao !== null && ($negociacao['vigente'] ?? false)) {
                $eventoPromessa['vigente'] = true;
            }
            $eventos[] = $eventoPromessa;

            $estado = (string) ($linha['estado'] ?? '');
            if ($estado === self::ESTADO_CUMPRIDO) {
                $efetiva = Os_compromisso_prazo::normalizarData($linha['data_efetiva'] ?? null);
                $verificado = (int) ($linha['verificado'] ?? 0) === 1;
                if ($efetiva !== null && $verificado && $prometida !== '') {
                    $classe = $this->classificarCumprimento($prometida, $efetiva);
                    // §3-B: cumprido e depois aberto outro prazo é NOVA ETAPA, e o
                    // resultado positivo continua registrado — a linha cumprida não
                    // se transforma em descumprimento por causa do compromisso seguinte.
                    $eventos[] = [
                        'quando' => (string) ($linha['resolvido_em'] ?? $efetiva . ' 00:00:00'),
                        'tipo' => 'cumprido',
                        'rotulo' => ($etapa === 'orcamento'
                            ? 'Orçamento apresentado ao cliente'
                            : 'Compromisso cumprido') . ' em ' . (new DateTimeImmutable($efetiva))->format('d/m/Y')
                            . ' (' . ($cumprimentos[$classe] ?? $classe) . ')',
                        'detalhe' => $rotuloEtapa,
                        'origem' => $importado ? 'importado' : 'novo_sistema',
                        'escopo' => 'comunicavel',
                        'autor' => $nomes[(int) ($linha['usuarios_id'] ?? 0)] ?? null,
                        'compromisso_id' => (int) ($linha['id'] ?? 0),
                        'classificacao' => $classe,
                    ];
                } else {
                    $eventos[] = [
                        'quando' => (string) ($linha['resolvido_em'] ?? ''),
                        'tipo' => 'encerrado_sem_data',
                        'rotulo' => 'Compromisso encerrado sem data técnica comprovada',
                        'detalhe' => 'Fora dos indicadores de qualidade',
                        'origem' => $importado ? 'importado' : 'novo_sistema',
                        'escopo' => 'interno',
                        'autor' => $quem,
                        'compromisso_id' => (int) ($linha['id'] ?? 0),
                    ];
                }
            } elseif ($estado === self::ESTADO_RENEGOCIADO) {
                // HOM-20: o encerramento por substituição NÃO é um movimento aparte —
                // é a outra metade do salvamento que já criou a linha nova, e o
                // histórico das duas linhas carrega a MESMA trilha (provado na OS 1302:
                // transições 26/27 e 28/29 idênticas no mesmo instante). Renderizá-lo
                // solto era exatamente a "duas entradas genéricas desconexas" relatada.
                // Ele só aparece sozinho quando a substituta não confirma a trilha.
                $consumida = (bool) ($negociacao['encerramento_consumido'] ?? false);
                if (! $consumida) {
                    $eventos[] = [
                        'quando' => (string) ($linha['resolvido_em'] ?? ''),
                        'tipo' => 'renegociado',
                        'rotulo' => 'Promessa substituída por novo prazo',
                        'detalhe' => (string) ($linha['motivo'] ?? ''),
                        'origem' => $importado ? 'importado' : 'novo_sistema',
                        'escopo' => 'comunicavel',
                        'autor' => $quem,
                        'compromisso_id' => (int) ($linha['id'] ?? 0),
                        'negociacao' => $negociacao,
                    ];
                }
            } elseif ($estado === self::ESTADO_CANCELADO) {
                $eventos[] = [
                    'quando' => (string) ($linha['resolvido_em'] ?? ''),
                    'tipo' => 'cancelado',
                    'rotulo' => 'Compromisso cancelado (vaga liberada)',
                    'detalhe' => (string) ($linha['motivo'] ?? ''),
                    'origem' => $importado ? 'importado' : 'novo_sistema',
                    'escopo' => 'interno',
                    'autor' => $quem,
                    'compromisso_id' => (int) ($linha['id'] ?? 0),
                ];
            }
        }

        // Eventos do histórico que não são eco do estado da linha: tentativa de
        // contato, mudança de urgência, correção administrativa e ocorrências.
        $jaRenderizados = ['ativo', 'cumprido', 'renegociado', 'cancelado'];
        // HOM-20/22: as atualizações que já foram agrupadas dentro do movimento a que
        // pertencem não podem aparecer uma segunda vez como evento solto. A supressão é
        // por ID da transição — nunca por predicate de evento — então um fato órfão
        // (compromisso apagado, dado anterior à trilha) continua visível.
        $agrupadas = [];
        foreach ($negociacoes as $negociacaoMontada) {
            foreach ((array) ($negociacaoMontada['atualizacoes'] ?? []) as $itemAgrupado) {
                $agrupadas[(int) ($itemAgrupado['id'] ?? 0)] = true;
            }
        }
        unset($agrupadas[0]);
        foreach ($transicoes as $transicao) {
            $evento = (string) ($transicao['evento'] ?? '');
            if (in_array($evento, $jaRenderizados, true)) {
                continue;
            }
            if (isset($agrupadas[(int) ($transicao['id'] ?? 0)])) {
                continue;
            }
            $nova = Os_compromisso_prazo::normalizarData($transicao['data_nova'] ?? null);
            $anterior = Os_compromisso_prazo::normalizarData($transicao['data_anterior'] ?? null);
            $rotulos = [
                'tentativa_contato' => 'Tentativa de contato com o cliente',
                'confirmacao_cliente' => 'Cliente confirmou o prazo vigente',
                'urgencia' => 'Urgência ajustada',
                'sem_conserto' => 'Resposta técnica: sem conserto',
                'ocorrecao' => 'Ocorrência registrada no atendimento',
                'correcao' => 'Correção administrativa do prazo',
                // HOM-22: atualização registrada depois do salvamento, sempre pela
                // negociação dona do registro — nunca pela "última situação da OS".
                'recusa_cliente' => 'Cliente recusou a proposta',
                'correcao_de_fato' => 'Correção de informação nesta negociação',
            ];
            $escopo = in_array($evento, ['ocorrecao', 'correcao', 'correcao_de_fato', 'urgencia'], true) ? 'interno' : 'comunicavel';
            $detalhe = (string) ($transicao['motivo'] ?? '');
            if ($anterior !== null && $nova !== null && $anterior !== $nova) {
                $detalhe = trim($detalhe . sprintf(' (de %s para %s)', (new DateTimeImmutable($anterior))->format('d/m/Y'), (new DateTimeImmutable($nova))->format('d/m/Y')));
            }
            $eventos[] = [
                'quando' => (string) ($transicao['criado_em'] ?? ''),
                'tipo' => $evento,
                'rotulo' => $rotulos[$evento] ?? str_replace('_', ' ', $evento),
                'detalhe' => $detalhe,
                'canal' => $transicao['canal'] ?? null,
                'situacao' => $transicao['situacao_negociacao'] ?? null,
                'justificativa' => $transicao['justificativa'] ?? null,
                'origem' => 'novo_sistema',
                'escopo' => $escopo,
                'autor' => $nomes[(int) ($transicao['usuarios_id'] ?? 0)] ?? null,
                'compromisso_id' => (int) ($transicao['compromisso_id'] ?? 0),
            ];
        }

        foreach ($finalizacoes as $finalizacao) {
            $eventos[] = [
                'quando' => (string) ($finalizacao['finalizado_em'] ?? ''),
                'tipo' => 'finalizacao_tecnica',
                'rotulo' => 'Equipamento finalizado tecnicamente',
                'detalhe' => ($finalizacao['encerrado_em'] ?? null) === null
                    ? 'Ciclo em aberto'
                    : 'Ciclo anterior encerrado por reabertura',
                'origem' => 'novo_sistema',
                'escopo' => 'interno',
                'autor' => $nomes[(int) ($finalizacao['usuarios_id'] ?? 0)] ?? null,
            ];
        }

        if (is_object($os) && ! empty($os->dataEntrega)) {
            $eventos[] = [
                'quando' => (string) $os->dataEntrega . ' 00:00:00',
                'tipo' => 'entrega_fisica',
                'rotulo' => 'Equipamento retirado pelo cliente',
                'detalhe' => 'Data efetiva da entrega (independente da conclusão técnica)',
                'origem' => 'os',
                'escopo' => 'comunicavel',
                'autor' => null,
            ];
        }

        // Transições de status reais (os_historico): fato registrado, nunca inferido.
        foreach ($this->modelo->historicoDeStatus($idOs) as $linha) {
            $novo = trim((string) ($linha['status_novo'] ?? ''));
            $eventos[] = [
                'quando' => (string) ($linha['data_hora'] ?? ''),
                'tipo' => 'status',
                'rotulo' => 'Status: ' . trim((string) ($linha['status_anterior'] ?? '')) . ' → ' . $novo,
                'detalhe' => $novo === 'Aprovado' ? 'Aprovação registrada pelo operador' : '',
                'origem' => 'novo_sistema',
                'escopo' => $novo === 'Aprovado' ? 'comunicavel' : 'interno',
                'autor' => $nomes[(int) ($linha['usuarios_id'] ?? 0)] ?? null,
            ];
        }

        $ordem = static fn (array $a): string => ($a['quando'] ?? '') !== '' ? (string) $a['quando'] : '9999-12-31 23:59:59';
        usort($eventos, static fn (array $a, array $b): int => [$ordem($a), (string) ($a['tipo'] ?? '')] <=> [$ordem($b), (string) ($b['tipo'] ?? '')]);

        return $eventos;
    }

    /**
     * HOM-20/21 — as negociações da OS, com identidade persistente.
     *
     * A identidade é o `id` da linha de compromisso que aquele movimento criou:
     * já existe, já é vinculado à OS (`os_id`) e nunca é reutilizado. Não foi
     * preciso criar tabela nem coluna — a trilha rica (tipo, canal, situação,
     * justificativa) já nasce persistida em `os_compromisso_historico` desde a
     * migration 20261222050000; o que faltava era LÊ-LA.
     *
     * Um movimento de negociação é PROVA por duas linhas do histórico escritas no
     * MESMO salvamento: `renegociado` na linha encerrada e `ativo` na linha nova.
     * A função as reconhece pelo par `parent_id` + mesmo instante + mesma trilha, e
     * as apresenta como UMA negociação. Quando a trilha não bate (registro legado,
     * importação, ou escrita anterior à trilha), nada é fundido nem inventado: a
     * card mostra apenas o que de fato existe.
     *
     * @return array<int,array<string,mixed>> chaveado pelo id do compromisso
     */
    public function negociacoesDaOs(int $idOs): array
    {
        if (! $this->esquemaDisponivel() || ! is_object($this->modelo)) {
            return [];
        }

        return $this->montarNegociacoes(
            $this->compromissosDaOs($idOs),
            $this->modelo->transicoesPorOs($idOs),
            $this->modelo->compromissoAtivoPorOs($idOs)
        );
    }

    /**
     * Uma negociação específica, pelo seu id persistente. SOMENTE LEITURA: não abre
     * transação, não carimba nada, não toca agenda — é o que HOM-21 exige para o
     * botão "Ver detalhes".
     *
     * @return array<string,mixed>|null null quando o id não existe
     */
    public function negociacao(int $compromissoId): ?array
    {
        if ($compromissoId < 1 || ! $this->esquemaDisponivel() || ! is_object($this->modelo)) {
            return null;
        }
        $linha = $this->modelo->compromisso($compromissoId);
        if (! is_array($linha) || empty($linha['os_id'])) {
            return null;
        }

        $negociacoes = $this->negociacoesDaOs((int) $linha['os_id']);

        return $negociacoes[$compromissoId] ?? null;
    }

    /**
     * @param  list<array<string,mixed>>  $linhas
     * @param  list<array<string,mixed>>  $transicoes
     * @return array<int,array<string,mixed>>
     */
    private function montarNegociacoes(array $linhas, array $transicoes, ?array $vigente): array
    {
        if ($linhas === []) {
            return [];
        }

        $porCompromisso = [];
        foreach ($transicoes as $transicao) {
            $porCompromisso[(int) ($transicao['compromisso_id'] ?? 0)][] = $transicao;
        }
        $filhoPorPai = [];
        $porId = [];
        foreach ($linhas as $linha) {
            $porId[(int) $linha['id']] = $linha;
            $pai = (int) ($linha['parent_id'] ?? 0);
            if ($pai > 0) {
                $filhoPorPai[$pai] = (int) $linha['id'];
            }
        }

        $nomes = $this->nomesUsuarios(array_merge(
            array_column($linhas, 'usuarios_id'),
            array_column($transicoes, 'usuarios_id')
        ));

        $negociacoes = [];
        foreach ($linhas as $linha) {
            $id = (int) ($linha['id'] ?? 0);
            $criacao = null;
            $encerramento = null;
            $atualizacoes = [];
            foreach ($porCompromisso[$id] ?? [] as $transicao) {
                $evento = (string) ($transicao['evento'] ?? '');
                if ($evento === 'ativo' && $criacao === null) {
                    $criacao = $transicao;
                    continue;
                }
                if ($encerramento === null && in_array($evento, [self::ESTADO_RENEGOCIADO, self::ESTADO_CUMPRIDO, self::ESTADO_CANCELADO], true)) {
                    $encerramento = $transicao;
                    continue;
                }
                // Fatos do ATENDIMENTO (ocorrência, urgência, sem conserto) não são
                // atualização da negociação: continuam vivendo na linha do tempo do
                // atendimento. Listar os dois lugares duplicaria o evento na tela.
                if ($evento === self::EVENTO_PROPOSTA_PENDENTE) {
                    $atualizacoes[] = $transicao;
                    continue;
                }
                if (! in_array($evento, self::EVENTOS_ATUALIZACAO, true)) {
                    continue;
                }
                $atualizacoes[] = $transicao;
            }

            $prometida = Os_compromisso_prazo::normalizarData($linha['data_comprometida'] ?? null);
            $anterior = Os_compromisso_prazo::normalizarData($criacao['data_anterior'] ?? null);
            $pai = (int) ($linha['parent_id'] ?? 0);
            // Só há renegociação quando a linha veio de uma substituição real e a
            // transição de criação afirma outra data. Promessa inicial, regularização
            // de etapa e registro legado continuam sendo o que são.
            $renegociou = $pai > 0 && $anterior !== null && $prometida !== null && $anterior !== $prometida;

            $situacaoOriginal = (string) ($criacao['situacao_negociacao'] ?? '') ?: null;
            $situacaoAtual = $situacaoOriginal;
            $canalOriginal = (string) ($criacao['canal'] ?? '') ?: null;
            $canalAtual = $canalOriginal;
            foreach ($atualizacoes as $atualizacao) {
                $declarada = (string) ($atualizacao['situacao_negociacao'] ?? '');
                if ($declarada !== '') {
                    $situacaoAtual = $declarada;
                }
                $canalDeclarado = (string) ($atualizacao['canal'] ?? '');
                if ($canalDeclarado !== '') {
                    $canalAtual = $canalDeclarado;
                }
            }
            if ($atualizacoes !== []) {
                $ultima = $atualizacoes[count($atualizacoes) - 1];
                $situacaoAtual = (string) ($ultima['situacao_negociacao'] ?? '') ?: $situacaoAtual;
                $canalAtual = (string) ($ultima['canal'] ?? '') ?: $canalAtual;
            }

            $substituto = $filhoPorPai[$id] ?? null;
            $legado = (string) ($linha['origem'] ?? '') === 'legado';

            $negociacoes[$id] = [
                'id' => $id,
                'os_id' => (int) $linha['os_id'],
                'compromisso_id' => $id,
                'etapa' => (string) ($linha['etapa'] ?? ''),
                'estado' => (string) ($linha['estado'] ?? ''),
                'urgencia' => (string) ($linha['urgencia'] ?? ''),
                'sobre_reserva' => (int) ($linha['sobre_reserva'] ?? 0),
                'origem' => (string) ($linha['origem'] ?? ''),
                'legado' => $legado,
                'vigente' => $vigente !== null && (int) ($vigente['id'] ?? 0) === $id,
                'renegociacao' => $renegociou,
                'promessa_anterior' => $renegociou ? (string) $anterior : null,
                'promessa_atual' => $prometida,
                'tipo_alteracao' => (string) ($criacao['tipo_alteracao'] ?? '') ?: ($renegociou ? 'renegociacao' : null),
                'motivo' => (string) ($criacao['motivo'] ?? '') ?: (string) ($linha['motivo'] ?? '') ?: null,
                'justificativa' => (string) ($criacao['justificativa'] ?? '') ?: null,
                'canal' => $canalOriginal,
                'canal_atual' => $canalAtual,
                'situacao_original' => $situacaoOriginal,
                'situacao_atual' => $situacaoAtual,
                'acordo_cliente' => $linha['acordo_cliente'] ?? null,
                'criado_em' => (string) ($criacao['criado_em'] ?? $linha['criado_em'] ?? ''),
                'autor' => $nomes[(int) ($criacao['usuarios_id'] ?? $linha['usuarios_id'] ?? 0)] ?? null,
                'encerrado_em' => (string) ($linha['resolvido_em'] ?? ''),
                'encerramento_evento' => $encerramento !== null ? (string) ($encerramento['evento'] ?? '') : null,
                'encerramento_motivo' => $encerramento !== null ? (string) ($encerramento['motivo'] ?? '') : null,
                'encerramento_consumido' => $encerramento !== null
                    && (string) ($encerramento['evento'] ?? '') === self::ESTADO_RENEGOCIADO
                    && $substituto !== null
                    && $this->mesmoMovimento($encerramento, null, $porCompromisso, $substituto),
                'substituida_por' => $substituto,
                'substituida_em' => $encerramento !== null ? (string) ($encerramento['criado_em'] ?? '') : null,
                'transicao_criacao_id' => $criacao !== null ? (int) ($criacao['id'] ?? 0) : 0,
                'atualizacoes' => array_map(static function (array $linha) use ($nomes): array {
                    return [
                        'id' => (int) ($linha['id'] ?? 0),
                        'evento' => (string) ($linha['evento'] ?? ''),
                        'quando' => (string) ($linha['criado_em'] ?? ''),
                        'canal' => (string) ($linha['canal'] ?? '') ?: null,
                        'situacao' => (string) ($linha['situacao_negociacao'] ?? '') ?: null,
                        'justificativa' => (string) ($linha['justificativa'] ?? '') ?: (string) ($linha['motivo'] ?? '') ?: null,
                        'data_anterior' => $linha['data_anterior'] ?? null,
                        'data_nova' => $linha['data_nova'] ?? null,
                        'acordo_cliente' => $linha['acordo_cliente'] ?? null,
                        'autor' => $nomes[(int) ($linha['usuarios_id'] ?? 0)] ?? null,
                    ];
                }, $atualizacoes),
                'possui_pendencia' => $situacaoAtual === self::SITUACAO_PENDENCIA
                    && ! (bool) array_filter($atualizacoes, static fn (array $item): bool => in_array((string) ($item['evento'] ?? ''), ['confirmacao_cliente', 'recusa_cliente'], true)),
            ];
        }

        return $negociacoes;
    }

    /**
     * O encerramento de uma linha e a criação da substituta são o MESMO movimento de
     * negócio? Exige parentesco, mesmo instante e trilha idêntica — sem isso os dois
     * registros continuam aparecendo separados, porque fundi-los seria afirmar uma
     * relação que o banco não prova.
     *
     * @param array<string,mixed>|null $encerramento
     * @param array<int,array<string,mixed>> $porCompromisso
     */
    private function mesmoMovimento(?array $encerramento, ?array $criacaoFilho, array $porCompromisso, int $filhoId): bool
    {
        if ($criacaoFilho === null) {
            foreach ($porCompromisso[$filhoId] ?? [] as $transicao) {
                if ((string) ($transicao['evento'] ?? '') === 'ativo') {
                    $criacaoFilho = $transicao;
                    break;
                }
            }
        }
        if (! is_array($encerramento) || ! is_array($criacaoFilho)) {
            return false;
        }

        return (string) ($encerramento['criado_em'] ?? '') === (string) ($criacaoFilho['criado_em'] ?? '')
            && (string) ($encerramento['canal'] ?? '') === (string) ($criacaoFilho['canal'] ?? '')
            && (string) ($encerramento['situacao_negociacao'] ?? '') === (string) ($criacaoFilho['situacao_negociacao'] ?? '')
            && (string) ($encerramento['justificativa'] ?? '') === (string) ($criacaoFilho['justificativa'] ?? '')
            && (string) ($encerramento['tipo_alteracao'] ?? '') === (string) ($criacaoFilho['tipo_alteracao'] ?? '');
    }

    /**
     * HOM-22 — atualizar uma negociação já salva, sem mexer na agenda.
     *
     * É a porta que faltava na interface: a resposta do cliente chega depois, por
     * outro canal, e o operador precisa registrá-la NA NEGOCIAÇÃO correspondente —
     * inclusive numa proposta já superada. A regra é única:
     *  - NUNCA muda data, etapa, urgência ou reserva: `data_anterior` e `data_nova`
     *    da nova linha de auditoria são a própria data da negociação, então o Radar
     *    continua medindo tempestividade pelo fato que já aconteceu;
     *  - NUNCA sobrescreve histórico: cada atualização é uma linha nova, com autor da
     *    sessão e hora real; os valores originais ficam recuperáveis na trilha;
     *  - só escreve `acordo_cliente` na linha DESTA negociação (1 com concordância,
     *    0 com recusa explícita; demais situações não alteram o que já foi declarado).
     *
     * @param array{situacao?:string,canal?:string,declaracao?:string,motivo?:string,tipo?:string,os_id?:int|null,usuarios_id?:int|null,corrigir?:bool} $entrada
     * @return array<string,mixed>
     */
    public function atualizarNegociacao(int $compromissoId, array $entrada): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        if (! is_object($this->modelo)) {
            return $this->recusado('schema_indisponivel', 'Sem acesso ao cadastro de compromissos.');
        }

        $linha = $this->modelo->compromisso($compromissoId);
        if (! is_array($linha) || empty($linha['os_id'])) {
            return $this->recusado('negociacao_inexistente', 'Esta negociação não existe. Recarregue a tela da OS.');
        }
        $osId = (int) $linha['os_id'];
        if (isset($entrada['os_id']) && $entrada['os_id'] !== null && (int) $entrada['os_id'] !== $osId) {
            // HOM-21/T20: a negociação só é legível/alterável pela OS dona. Um POST
            // apontando para outra OS é recusado antes de qualquer leitura de trilha.
            return $this->recusado('negociacao_os_divergente', 'Esta negociação pertence a outra ordem de serviço.');
        }

        $situacao = mb_strtolower(trim((string) ($entrada['situacao'] ?? '')), 'UTF-8');
        if (! in_array($situacao, self::SITUACOES, true)) {
            return $this->recusado('situacao_invalida', 'Informe a situação real do contato para registrar a atualização.');
        }
        $corrigir = ! empty($entrada['corrigir']);

        $texto = $this->normalizarTexto($entrada['declaracao'] ?? $entrada['justificativa'] ?? $entrada['observacao'] ?? null, 2000);
        if ($texto === '') {
            return $this->recusado('texto_obrigatorio', 'Descreva o que foi registrado ou corrigido.');
        }
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        if ($usuario === null) {
            return $this->recusado('autor_obrigatorio', 'A atualização precisa identificar o operador que a registrou.');
        }

        $canal = mb_strtolower(trim((string) ($entrada['canal'] ?? '')), 'UTF-8');
        if ($canal !== '' && ! in_array($canal, self::CANAIS, true)) {
            return $this->recusado('canal_invalido', 'Canal de comunicação desconhecido: ' . $canal . '.');
        }
        if ($canal !== '' && in_array($situacao, self::SITUACOES_SEM_CANAL, true)) {
            return $this->recusado('canal_incompativel', 'A situação registra que ainda não houve contato: não há canal a declarar.');
        }

        $acordo = $this->normalizarAcordo($entrada['acordo_cliente'] ?? null);
        if ($acordo === 1 && $situacao !== self::SITUACAO_ACORDO) {
            return $this->recusado('acordo_inconsistente', 'A situação informada não é de concordância: não é possível confirmar acordo com ela.');
        }
        if ($corrigir) {
            // Corrigir um fato é a categoria mais perigosa: sem tipo e justificativa
            // próprios, o operador poderia reescrever a história. Exige declarar qual
            // informação estava errada, e o evento resultante é de correção.
            $motivoCorrecao = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
            if ($motivoCorrecao === '') {
                return $this->recusado('motivo_obrigatorio', 'Para corrigir um registro anterior, informe o que estava errado.');
            }
        }

        $prometida = (string) ($linha['data_comprometida'] ?? '');
        $agora = $this->agora()->format('Y-m-d H:i:s');
        if ($corrigir) {
            $evento = 'correcao_de_fato';
            $tipoTrilha = 'correcao_administrativa';
        } elseif ($situacao === self::SITUACAO_ACORDO) {
            $evento = 'confirmacao_cliente';
            $tipoTrilha = 'ocorrecao';
        } elseif ($situacao === self::SITUACAO_RECUSA) {
            $evento = 'recusa_cliente';
            $tipoTrilha = 'ocorrecao';
        } else {
            $evento = 'tentativa_contato';
            $tipoTrilha = 'tentativa_contato';
        }
        $trilha = $this->trilhaNegociacao([
            'tipo' => $tipoTrilha,
            'canal' => $canal,
            'situacao' => $situacao,
            'declaracao' => $texto,
        ]);

        return $this->transacaoComDias($prometida !== '' ? [$prometida] : [], $osId, function () use ($linha, $osId, $compromissoId, $prometida, $evento, $situacao, $texto, $usuario, $agora, $trilha): array {
            $acordoEvento = $situacao === self::SITUACAO_ACORDO ? 1 : ($situacao === self::SITUACAO_RECUSA ? 0 : null);

            if (! $this->modelo->inserirTransicao(array_merge([
                'compromisso_id' => $compromissoId,
                'os_id' => $osId,
                'evento' => $evento,
                'estado_anterior' => (string) $linha['estado'],
                'estado_novo' => (string) $linha['estado'],
                'data_anterior' => $prometida,
                'data_nova' => $prometida,
                'acordo_cliente' => $acordoEvento,
                'motivo' => $this->normalizarTexto($texto, 255),
                'usuarios_id' => $usuario,
                'criado_em' => $agora,
                'visivel_cliente' => 0,
            ], $trilha))) {
                return $this->falha('Falha ao registrar a atualização da negociação.');
            }

            // A coluna de acordo é o que o Radar lê, e ela pertence À NEGOCIAÇÃO
            // atualizada — nunca à promessa vigente da OS. Assim uma confirmação
            // tardia de proposta antiga não é atribuída à proposta mais nova.
            $mudanca = [];
            if ($acordoEvento === 1 && (int) ($linha['acordo_cliente'] ?? 0) !== 1) {
                $mudanca = ['acordo_cliente' => 1, 'verificado' => 1];
            } elseif ($acordoEvento === 0 && (int) ($linha['acordo_cliente'] ?? 0) === 1) {
                $mudanca = ['acordo_cliente' => 0];
            }
            if ($mudanca !== [] && $this->modelo->atualizarCompromisso($compromissoId, $mudanca) === false) {
                return $this->falha('Falha ao registrar a situação comercial desta negociação.');
            }

            return $this->ok('negociacao_atualizada', $this->mensagemDaAtualizacao($evento, $situacao, $prometida), [
                'compromisso_id' => $compromissoId,
                'os_id' => $osId,
                'evento' => $evento,
                'negociacao' => $this->negociacao($compromissoId),
            ]);
        });
    }

    private function mensagemDaAtualizacao(string $evento, string $situacao, string $prometida): string
    {
        $prazo = $prometida !== '' ? (new DateTimeImmutable($prometida))->format('d/m/Y') : '—';

        return match ($evento) {
            'confirmacao_cliente' => 'Cliente concordou com a proposta de ' . $prazo . '. A data e a vaga não foram alteradas.',
            'recusa_cliente' => 'Recusa registrada: a proposta de ' . $prazo . ' não conta como acordo. Nenhuma data foi alterada.',
            'correcao_de_fato' => 'Correção registrada nesta negociação. O valor original continua no histórico e nenhuma data foi alterada.',
            default => 'Atualização registrada nesta negociação (' . str_replace('_', ' ', $situacao) . '). Prazo e reserva permanecem.',
        };
    }

    /**
     * HOM-20/21 — vocabulário canônico do diálogo de negociação.
     *
     * Existe uma única fonte porque a regra homologada da missão anterior foi
     * "tela e servidor aceitam exatamente as mesmas opções (nunca duas listas)".
     * Os rótulos ficam aqui (e não no controlador) para que a aba Compromissos, o
     * formulário de edição e qualquer chamada de API montem o MESMO formulário.
     *
     * @return array{tipos:array<string,string>,motivos:array<string,string>,canais:array<string,string>,situacoes:array<string,string>}
     */
    public static function vocabularioNegociacao(): array
    {
        return [
            'tipos' => [
                'renegociacao' => 'Renegociar a promessa vigente',
                'nova_etapa' => 'Novo compromisso de outra etapa',
                'primeira_promessa' => 'Primeira data prometida',
                'regularizacao_legado' => 'Regularização inicial de OS antiga',
                // HOM-16-R1: registrar que a promessa prometida estava errada não é
                // renegociar com o cliente.
                'correcao_administrativa' => 'Corrigir registro prometido errado',
            ],
            'motivos' => self::MOTIVOS,
            'canais' => array_combine(self::CANAIS, [
                'WhatsApp', 'Telefone', 'E-mail', 'Presencial', 'Outro',
            ]),
            // HOM-16-R1: `sem_contato` é a opção que faltava — sem ela o operador era
            // forçado a declarar um contato que não aconteceu.
            'situacoes' => array_combine(self::SITUACOES, [
                'Cliente concordou', 'Aguardando confirmação', 'Cliente não localizado', 'Cliente não concordou', 'Ainda não contatado',
            ]),
        ];
    }

    /**
     * HOM-16 §6 — ocorrência operacional no histórico, SEM tocar a promessa.
     *
     * Reaproveita a trilha existente (`os_compromisso_historico`): o registro é o
     * mesmo mecanismo de auditoria dos demais eventos, então painel, relatório e aba
     * enxergam a ocorrência sem uma tabela paralela. Não reserva data, não libera
     * vaga, não declara acordo e não altera nenhum indicador: é memória do atendimento.
     *
     * @param array{observacao?:string,motivo?:string,usuarios_id?:int|null,canal?:string} $entrada
     * @return array<string,mixed>
     */
    public function registrarOcorrecao(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        $texto = $this->normalizarTexto($entrada['observacao'] ?? $entrada['motivo'] ?? null, 500);
        if ($texto === '') {
            return $this->recusado('texto_obrigatorio', 'Descreva a ocorrência registrada.');
        }
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        if ($usuario === null) {
            return $this->recusado('autor_obrigatorio', 'A ocorrência precisa identificar o operador que a registrou.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        $referencia = is_array($atual) ? $atual : $this->modelo->ultimaLinhaDaOs($idOs);
        if (! is_array($referencia)) {
            return $this->recusado('sem_compromisso', 'Registre a data prometida da OS antes de anexar ocorrências ao histórico de atendimento.');
        }

        $agora = $this->agora()->format('Y-m-d H:i:s');
        $trilha = $this->trilhaNegociacao([
            'tipo' => 'ocorrecao',
            'canal' => $entrada['canal'] ?? null,
            'declaracao' => $texto,
        ]);

        return $this->transacaoComDias([(string) $referencia['data_comprometida']], $idOs, function () use ($referencia, $texto, $usuario, $agora, $trilha): array {
            if (! $this->modelo->inserirTransicao(array_merge([
                'compromisso_id' => (int) $referencia['id'],
                'os_id' => (int) $referencia['os_id'],
                'evento' => 'ocorrecao',
                'estado_anterior' => (string) $referencia['estado'],
                'estado_novo' => (string) $referencia['estado'],
                'data_anterior' => (string) $referencia['data_comprometida'],
                'data_nova' => (string) $referencia['data_comprometida'],
                'acordo_cliente' => null,
                'motivo' => $texto,
                'usuarios_id' => $usuario,
                'criado_em' => $agora,
                'visivel_cliente' => 0,
            ], $trilha))) {
                return $this->falha('Falha ao registrar a ocorrência.');
            }

            return $this->ok('ocorrecao_registrada', 'Ocorrência registrada no histórico; a promessa de ' . $referencia['data_comprometida'] . ' permanece.', [
                'compromisso' => $referencia,
            ]);
        });
    }


    /**
     * As quatro datas da OS em "Situação e prazos", cada uma com seu significado
     * próprio: abertura, promessa vigente, finalização técnica e retirada física.
     * Nenhuma é derivada da outra; a finalização é somente leitura na operação
     * ordinária (nasce da transição para Finalizado).
     *
     * @return array<string,mixed>
     */
    public function situacaoDePrazos(int $idOs): array
    {
        $os = is_object($this->modelo) ? $this->modelo->os($idOs) : null;
        $vigente = $this->compromissoAtivo($idOs);
        $finalizada = $this->finalizacaoTecnica($idOs);
        $todas = $this->finalizacoesDaOs($idOs);
        $retirada = $os && ! empty($os->dataEntrega) ? (string) $os->dataEntrega : null;

        // Última finalização registrada (ciclo corrente, aberto ou encerrado).
        $ultima = $todas === [] ? null : end($todas);

        return [
            'data_inicial' => $os && ! empty($os->dataInicial) ? (string) $os->dataInicial : null,
            'promessa_vigente' => is_array($vigente) ? (string) ($vigente['data_comprometida'] ?? '') : null,
            'compromisso_vigente' => is_array($vigente) ? $vigente : null,
            'finalizacao_tecnica' => $finalizada['finalizado_em'] ?? ($ultima['finalizado_em'] ?? null),
            'finalizacao_aberta' => $finalizada !== null,
            'finalizacoes_anteriores' => count($todas),
            'entrega_efetiva' => $retirada,
            'status' => is_object($os) ? (string) $os->status : null,
            'aguardando_retirada' => $finalizada !== null && $retirada === null,
        ];
    }

    /**
     * Registra a REVISÃO consciente do compromisso vigente quando o operador decide
     * MANTER a data ao ingressar em Orçamento ou Aguardando Peças.
     *
     * Contrato (missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION):
     *  - NÃO cria renegociação fictícia, NÃO duplica o compromisso, NÃO consome
     *    vaga adicional e NÃO encerra artificialmente a promessa vigente;
     *  - grava UM evento `revisao_status` no histórico do compromisso, com o
     *    estado e as datas preservados (ativo → ativo, mesma data), autor e
     *    instante reais;
     *  - `acordo_cliente` permanece nulo: revisão não é acordo nem contato;
     *  - o motivo registra a transição real ("Status alterado de X para Y.
     *    Compromisso de D revisado e mantido.") — valores reais da operação.
     *
     * Roda DENTRO da transação aberta pelo chamador (edição da OS): a mudança de
     * status e a revisão são atômicas — qualquer falha reverte o conjunto.
     *
     * @param array{status_anterior?:string,status_novo?:string,usuarios_id?:int|null,motivo?:string} $entrada
     * @return array<string,mixed>
     */
    public function registrarRevisaoDeStatus(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }
        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        if (! is_array($atual)) {
            return $this->recusado('sem_compromisso_vigente', 'Não há compromisso vigente para revisar; use o fluxo de primeira promessa.');
        }
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $statusAnterior = trim((string) ($entrada['status_anterior'] ?? ''));
        $statusNovo = trim((string) ($entrada['status_novo'] ?? ''));
        $dataVigente = (string) $atual['data_comprometida'];
        // A decisão "manter" precisa carregar a revisão consciente e o motivo escolhido;
        // a chave sugerida fica separada do texto editável, e o histórico deixa explícito
        // que a chave era sugestão quando o operador não a substituiu.
        $chaveMotivo = mb_strtolower(trim((string) ($entrada['revisao_motivo_chave'] ?? $entrada['motivo_chave'] ?? '')), 'UTF-8');
        $motivosPermitidos = ['aprovacao_orcamento', 'necessidade_peca', 'atraso_fornecedor', 'complexidade_tecnica', 'reorganizacao_agenda', 'solicitacao_cliente', 'outro'];
        if (! in_array($chaveMotivo, $motivosPermitidos, true)) {
            $chaveMotivo = 'outro';
        }
        $rotulosMotivo = [
            'aprovacao_orcamento' => 'Aprovação do orçamento / nova etapa',
            'necessidade_peca' => 'Necessidade de peça',
            'atraso_fornecedor' => 'Atraso de fornecedor',
            'complexidade_tecnica' => 'Complexidade técnica adicional',
            'reorganizacao_agenda' => 'Reorganização da agenda',
            'solicitacao_cliente' => 'Solicitação do cliente',
            'outro' => 'Outro',
        ];
        $sugestaoContextual = Os_revisao_compromisso_status::motivoSugerido($statusNovo);
        $motivoSugerido = (string) ($rotulosMotivo[$sugestaoContextual['chave']] ?? $sugestaoContextual['chave']);
        $motivoEscolhido = (string) ($rotulosMotivo[$chaveMotivo] ?? 'Outro');
        $textoOperador = $this->normalizarTexto($entrada['revisao_motivo'] ?? $entrada['motivo'] ?? null, 2000);

        if ($textoOperador === '') {
            return $this->recusado('motivo_obrigatorio', 'Confirme ou complemente o motivo sugerido da revisão do compromisso.');
        }
        $textoHistorico = 'Status alterado de ' . $statusAnterior . ' para ' . $statusNovo
            . '. Compromisso de ' . $dataVigente . ' revisado e mantido. Motivo escolhido: ' . $motivoEscolhido
            . '. Sugestão inicial do sistema: ' . $motivoSugerido . '. Justificativa do operador: ' . $textoOperador;
        $agora = $this->agora()->format('Y-m-d H:i:s');
        $textoMotivoResumo = 'Status alterado de ' . $statusAnterior . ' para ' . $statusNovo
            . '. Compromisso de ' . $dataVigente . ' revisado e mantido; motivo escolhido: ' . $motivoEscolhido . '.';
        $textoJustificativa = 'Sugestão inicial do sistema: ' . $motivoSugerido
            . '. Justificativa do operador: ' . $textoOperador;
        $evento = [
            'compromisso_id' => (int) $atual['id'],
            'os_id' => (int) $atual['os_id'],
            'evento' => self::EVENTO_REVISAO_STATUS,
            'estado_anterior' => (string) $atual['estado'],
            'estado_novo' => (string) $atual['estado'],
            'data_anterior' => $dataVigente,
            'data_nova' => $dataVigente,
            'acordo_cliente' => null,
            'motivo' => $textoMotivoResumo,
            'justificativa' => $textoJustificativa,
            'usuarios_id' => $usuario,
            'criado_em' => $agora,
            'tipo_alteracao' => 'revisao_status',
            'visivel_cliente' => 0,
        ];
        if (! $this->modelo->inserirTransicao($evento)) {
            return $this->falha('Falha ao registrar a revisão do compromisso; a alteração de status foi revertida.');
        }
        return $this->ok('revisao_registrada', 'Compromisso de ' . $dataVigente . ' revisado e mantido; nenhuma renegociação foi criada.', [
            'compromisso' => $atual,
            'revisao' => $evento,
        ]);
    }

    /**
     * Efeito de transição de status comercial sobre a capacidade. Chamado pelo
     * caminho de gravação da OS, dentro ou logo após a transação da OS.
     *
     * - Finalizado / Faturado / Entregue → conclui o compromisso TÉCNICO na data
     *   em que o fato aconteceu, liberando a vaga futura. Nunca escreve
     *   `dataEntrega`.
     * - Cancelado / Sem Conserto → cancela, liberando capacidade, sem sucesso
     *   técnico.
     * - Reabertura (status ativo) → mantém o histórico; se não houver ativo, a
     *   próxima gravação do formulário cria o novo compromisso sem reescrever o
     *   anterior.
     * - Status intermediário → não libera nada.
     *
     * @return array<string,mixed>
     */
    public function aplicarTransicaoDeStatus(int $idOs, ?string $statusAnterior, string $statusNovo, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->recusado('schema_indisponivel', 'O cadastro de compromissos ainda não está disponível neste banco.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        $os = $this->modelo->os($idOs);
        $novo = mb_strtolower(trim($statusNovo), 'UTF-8');
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);

        // §12: `Sem Conserto` NÃO é cancelamento. É resolução técnica válida — a
        // oficina deu a resposta definitiva ao cliente — e por isso mede pontualidade
        // como qualquer cumprimento: prometido para 23 e declarado sem conserto no 22
        // é CUMPRIDO_ANTECIPADAMENTE, no 23 é NO_PRAZO, no 24 é COM_ATRASO. Rotear
        // isto por `cancelar()` jogava a OS no balde `cancelado`, que a fórmula trata
        // como `avaliavel = false`: o cliente fica sem prazo honrado no indicador e a
        // oficina perde o crédito por ter dado uma resposta técnica dentro do prazo.
        if ($novo === 'sem conserto') {
            return $this->resolverSemConserto($idOs, [
                'motivo' => $entrada['motivo'] ?? ('Equipamento sem conserto — registrado pela transição de status em ' . $statusNovo . '.'),
                'usuarios_id' => $usuario,
                'data_efetiva' => $entrada['data_tecnica'] ?? null,
                'origem' => (string) ($entrada['origem'] ?? 'status'),
            ]);
        }

        if (in_array($novo, ['cancelado'], true)) {
            if (! is_array($atual)) {
                return $this->ok('nada_a_fazer', 'Sem compromisso ativo para liberar.');
            }

            return $this->cancelar($idOs, [
                'motivo' => $entrada['motivo'] ?? ('Status da OS alterado para ' . $statusNovo . '.'),
                'usuarios_id' => $usuario,
            ]);
        }

        if ($novo === 'finalizado') {
            // Somente `Finalizado` atesta conclusão técnica. A finalização canônica
            // é registrada PRIMEIRO (data e hora do fato) e depois ela fecha o
            // compromisso que ela representa. Sem compromisso ativo a OS ainda é
            // finalizada: o equipamento ficou pronto, isso é um fato independente.
            $finalizada = $this->registrarFinalizacaoTecnica($idOs, [
                'finalizado_em' => $entrada['data_tecnica'] ?? $this->normalizarData(substr((string) ($this->modelo->ultimaTransicaoParaStatus($idOs, $statusNovo) ?? ''), 0, 10)),
                'usuarios_id' => $usuario,
                'status_anterior' => $statusAnterior,
                'origem' => (string) ($entrada['origem'] ?? 'status'),
                'motivo' => $entrada['motivo'] ?? 'Transição para Finalizado.',
                'encerrar_compromisso' => is_array($atual),
            ]);
            if (! ($finalizada['ok'] ?? false)) {
                return $finalizada;
            }
            if (! is_array($atual)) {
                return $finalizada + ['codigo' => ($finalizada['codigo'] ?? '') === 'registrado' ? 'finalizado' : 'preservado'];
            }
            if (in_array((string) ($finalizada['codigo'] ?? ''), ['indisponivel', 'ja_registrado'], true)) {
                // Sem tabela nova (degradação) ou ciclo já aberto: mantém o
                // comportamento certificado da conclusão do compromisso.
                $dataTecnica = $this->normalizarData(substr((string) (($finalizada['finalizacao']['finalizado_em'] ?? '') ?: $this->hoje()), 0, 10)) ?? $this->hoje();

                return $this->resolver($idOs, [
                    'data_efetiva' => $dataTecnica,
                    'usuarios_id' => $usuario,
                    'motivo' => $entrada['motivo'] ?? 'Conclusão técnica registrada pela transição para Finalizado.',
                ]);
            }

            // Contrato já certificado da transição: quando a finalização também
            // encerrou a promessa vigente, o código continua `cumprido` (a tela e as
            // suítes antigas leem isto); o evento novo vai no payload ao lado.
            if (($finalizada['codigo'] ?? '') === 'registrado' && ($finalizada['compromisso_encerrado'] ?? null) !== null) {
                $finalizada['codigo'] = 'cumprido';
            }

            return $finalizada;
        }

        if ($novo === 'entregue') {
            // Retirada física: o equipamento saiu, a agenda técnica tem de ser
            // liberada. Mas a data de entrega NÃO é prova da data de conclusão
            // técnica (F04), então a linha fecha com verificado = 0 e fica fora
            // dos indicadores de qualidade — sem fabricar pontualidade.
            if (! is_array($atual)) {
                return $this->ok('nada_a_fazer', 'Sem compromisso ativo para liberar na retirada.');
            }
            $retirada = $this->normalizarData($entrada['data_entrega'] ?? ($os->dataEntrega ?? null)) ?? $this->hoje();
            if ($retirada > $this->hoje()) {
                return $this->recusado('data_entrega_futura', 'A retirada física não pode estar em data futura.');
            }

            return $this->fecharPorRetirada($idOs, $atual, $retirada, $usuario);
        }

        if ($novo === 'faturado') {
            return $this->ok('preservado', 'Faturamento é evento financeiro: não prova conclusão técnica nem retirada; o compromisso permanece ativo.', ['compromisso' => $atual]);
        }

        // REVISÃO CONSCIENTE OBRIGATÓRIA (missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION):
        // o ingresso EFETIVO em Orçamento ou Aguardando Peças exige decisão explícita
        // sobre a promessa. O gate mora AQUI — na autoridade compartilhada por web,
        // API e qualquer outra superfície — e não em listener de JavaScript (§9):
        // um POST/PUT direto sem decisão é recusado, nunca gravado em silêncio.
        // Regularização legada (`revisao_status_pendente`) e rotinas históricas
        // permanecem separadas: não geram revisão retroativa.
        require_once APPPATH . 'libraries/Os_revisao_compromisso_status.php';
        $exigeRevisao = Os_revisao_compromisso_status::exigeRevisao(
            $statusAnterior,
            $statusNovo,
            (bool) ($entrada['regularizacao_legado'] ?? false)
        );
        if ($exigeRevisao) {
            $decisaoRevisao = Os_revisao_compromisso_status::normalizarDecisao($entrada['revisao_compromisso'] ?? null);
            $promessaAlteradaNoEnvio = (bool) ($entrada['promessa_alterada_na_edicao'] ?? false);
            if ($promessaAlteradaNoEnvio && $decisaoRevisao === Os_revisao_compromisso_status::DECISAO_NOVA_DATA) {
                // Fluxo Único (§8): renegociação/primeira promessa e transição foram
                // confirmadas na MESMA decisão explícita `nova_data` e no mesmo POST.
            } elseif (is_array($atual) && $decisaoRevisao === Os_revisao_compromisso_status::DECISAO_MANTER) {
                // Decisão B: manter a data vigente. Registra a revisão no histórico
                // SEM renegociação fictícia, sem duplicar vaga e sem encerrar a promessa.
                $revisao = $this->registrarRevisaoDeStatus($idOs, [
                    'status_anterior' => (string) $statusAnterior,
                    'status_novo' => $statusNovo,
                    'usuarios_id' => $usuario,
                    'motivo' => $entrada['revisao_motivo'] ?? null,
                    'motivo_chave' => $entrada['revisao_motivo_chave'] ?? null,
                ]);
                if (! ($revisao['ok'] ?? false)) {
                    return $revisao;
                }
                $encerrado = $this->encerrarCicloDeFinalizacao($idOs, $statusNovo);
                return $this->ok('preservado', 'Status alterado para ' . $statusNovo . '; compromisso de ' . $atual['data_comprometida'] . ' revisado e mantido.', [
                    'compromisso' => $atual,
                    'revisao' => $revisao['revisao'] ?? null,
                    'finalizacao_encerrada' => $encerrado,
                ]);
            } elseif (! is_array($atual) && $decisaoRevisao === Os_revisao_compromisso_status::DECISAO_SEM_COMPROMISSO) {
                // Sem promessa anterior comprovada: manter a AUSÊNCIA de compromisso
                // mediante decisão explícita, sem inventar negociação anterior (§5).
                $encerrado = $this->encerrarCicloDeFinalizacao($idOs, $statusNovo);
                $agora = $this->agora()->format('Y-m-d H:i:s');
                $textoRevisao = 'Status alterado de ' . trim((string) $statusAnterior) . ' para ' . $statusNovo
                    . '. Revisão explícita: nenhuma promessa vigente foi comprovada; ausência de compromisso mantida.';
                $registroAusencia = is_object($this->db) && $this->db->table_exists('anotacoes_os')
                    ? $this->db->insert('anotacoes_os', [
                        'anotacao' => $textoRevisao,
                        'data_hora' => $agora,
                        'os_id' => $idOs,
                    ])
                    : false;
                if (! $registroAusencia) {
                    return $this->falha('Falha ao registrar a decisão de manter a ausência de compromisso; a alteração de status foi revertida.');
                }
                return $this->ok('reabertura', 'Status alterado para ' . $statusNovo . ' sem compromisso vigente; ausência de promessa mantida por decisão explícita.', [
                    'sugestao' => $this->sugerirData($idOs),
                    'finalizacao_encerrada' => $encerrado,
                    'revisao_sem_compromisso' => true,
                ]);
            } elseif (! (is_array($atual)
                ? Os_revisao_compromisso_status::decisaoResolve($decisaoRevisao, $atual, false)
                : Os_revisao_compromisso_status::decisaoResolve($decisaoRevisao, null, false))) {
                // Sem decisão explícita: recusa ANTES de qualquer efeito. O chamador
                // (web/API) apresenta o modal ou o erro contratual; nada foi gravado.
                $contexto = Os_revisao_compromisso_status::contexto($statusAnterior, $statusNovo, $atual, $this->hoje());
                return $this->recusado(
                    Os_revisao_compromisso_status::CODIGO_REVISAO_OBRIGATORIA,
                    'A mudança de ' . trim((string) $statusAnterior) . ' para ' . $statusNovo . ' exige revisão consciente da promessa: estabeleça uma nova data prometida ou confirme manter a atual. Nenhuma alteração foi gravada.',
                    ['revisao' => $contexto]
                );
            }
        }

        // Reabertura com compromisso ainda ativo: o ciclo de finalização encerra,
        // mas a promessa vigente não é tocada (o equipamento voltou para a bancada
        // com o mesmo compromisso, não com uma promessa nova).
        if (in_array($novo, ['aberto', 'orçamento', 'orcamento', 'aguardando aprovação', 'aguardando aprovacao', 'autorizado', 'em conserto', 'em_andamento', 'em andamento', 'aguardando peças', 'aguardando pecas'], true) && ! is_array($atual)) {
            $encerrado = $this->encerrarCicloDeFinalizacao($idOs, $statusNovo);
            if ($encerrado !== null) {
                return $this->ok('reabertura', 'OS reaberta: o ciclo de finalização anterior foi preservado no histórico. Registre a nova promessa no salvamento.', [
                    'finalizacao_encerrada' => $encerrado,
                    'sugestao' => $this->sugerirData($idOs),
                ]);
            }
        }

        if (is_array($atual) && (string) ($atual['estado'] ?? '') === self::ESTADO_ATIVO) {
            // Reabertura com promessa ainda vigente: o ciclo de finalização anterior
            // é encerrado (novo ciclo técnico começa) e a promessa permanece — o
            // equipamento voltou para a bancada com o mesmo compromisso assumido.
            $encerrado = $this->encerrarCicloDeFinalizacao($idOs, $statusNovo);

            return $this->ok('preservado', 'Status intermediário: o compromisso de ' . $atual['data_comprometida'] . ' continua ativo.', [
                'compromisso' => $atual,
                'finalizacao_encerrada' => $encerrado,
            ]);
        }

        // Reabertura legítima (novo ciclo técnico): o evento de finalização
        // anterior é PRESERVADO, apenas encerrado. Nada é apagado e nenhuma métrica
        // consolidada é reescrita; o próximo `Finalizado` cria um ciclo novo.
        $cicloEncerrado = $this->encerrarCicloDeFinalizacao($idOs, (string) $statusNovo);

        return $this->ok('reabertura', 'OS reaberta sem compromisso ativo: registre a nova promessa no salvamento.', [
            'sugestao' => $this->sugerirData($idOs),
            'finalizacao_encerrada' => $cicloEncerrado,
        ]);
    }

    /**
     * Encerra o ciclo de finalização em reabertura. Idempotente e conservador: se
     * não há ciclo aberto, não escreve nada. A linha fica no histórico com sua
     * data/hora originais (requisito §7 — preservar o evento anterior).
     *
     * @return array<string,mixed>|null
     */
    private function encerrarCicloDeFinalizacao(int $idOs, string $statusNovo): ?array
    {
        if (! is_object($this->modelo) || ! method_exists($this->modelo, 'finalizacaoAberta') || ! $this->modelo->finalizacoesProntas()) {
            return null;
        }
        $aberta = $this->modelo->finalizacaoAberta($idOs);
        if (! is_array($aberta)) {
            return null;
        }
        if (! method_exists($this->modelo, 'encerrarCicloFinalizacao')
            || ! $this->modelo->encerrarCicloFinalizacao($idOs, $this->agora()->format('Y-m-d H:i:s'))) {
            return null;
        }

        return ['id' => (int) ($aberta['id'] ?? 0), 'finalizado_em' => (string) ($aberta['finalizado_em'] ?? ''), 'encerrada_por' => $statusNovo];
    }

    /**
     * Fechamento do compromisso pela retirada física (status Entregue), sem
     * afirmar quando a técnica terminou. Libera a vaga, mas grava `verificado=0`
     * e `data_efetiva=null`: a retirada não é prova de cumprimento técnico e,
     * por isso, a linha fica fora dos indicadores de qualidade (F05: nada é
     * atribuído sem evidência). O histórico preserva o motivo real.
     *
     * @return array<string,mixed>
     */
    /**
     * Registra o efeito operacional da entrega física sobre a agenda/compromissos (OPS-04 / OPS-06 / T39).
     * - Encerra eventual compromisso operacional ainda ocupando vaga técnica usando fecharPorRetirada()
     *   (verificado=0, data_efetiva=null), sem fabricar conclusão técnica nem cumprimento de prazo.
     * - Preserva integralmente o resultado técnico e histórico já registrados em Finalizado / Sem Conserto / Cancelado.
     *
     * @param  array{usuarios_id?:?int, data_entrega?:?string}  $entrada
     * @return array<string,mixed>
     */
    public function registrarRetiradaFisica(int $idOs, array $entrada = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return $this->ok('schema_indisponivel', 'Compromissos indisponíveis; entrega física registrada apenas na OS.');
        }

        $os = $this->modelo->os($idOs);
        if (! is_object($os)) {
            return $this->recusado('os_nao_encontrada', 'OS não encontrada.');
        }

        $atual = $this->modelo->compromissoAtivoPorOs($idOs);
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $statusAtual = mb_strtolower(trim((string) ($os->status ?? '')), 'UTF-8');
        $retirada = $this->normalizarData($entrada['data_entrega'] ?? ($os->dataEntrega ?? null)) ?? $this->hoje();

        if ($retirada > $this->hoje()) {
            return $this->recusado('data_entrega_futura', 'A retirada física não pode estar em data futura.');
        }

        if (! is_array($atual)) {
            return $this->ok('nada_a_fazer', 'Sem compromisso ativo ocupando vaga; histórico e resultado técnico preservados.', [
                'status_operacional' => (string) ($os->status ?? ''),
                'vaga_liberada' => null,
                'provou_qualidade' => false,
            ]);
        }

        // Encerra eventual ocupação operacional ativa pela retirada física com verificado=0,
        // sem fabricar conclusão técnica nem alterar status operacional.
        $motivoContexto = in_array($statusAtual, ['finalizado', 'sem conserto', 'cancelado'], true)
            ? 'Retirada física registrada em ' . $retirada . ' (OS com status operacional ' . $os->status . ').'
            : 'Retirada física registrada em ' . $retirada . ' sem conclusão técnica registrada.';

        $res = $this->fecharPorRetirada($idOs, $atual, $retirada, $usuario);
        if (($res['ok'] ?? false) && isset($res['transicao'])) {
            $res['motivo_encerramento'] = $motivoContexto;
        }

        return $res;
    }

    private function fecharPorRetirada(int $idOs, array $atual, string $retirada, ?int $usuario): array
    {
        $agora = $this->agora()->format('Y-m-d H:i:s');
        $mudanca = [
            'estado' => self::ESTADO_CUMPRIDO,
            'data_efetiva' => null,
            'resolvido_em' => $agora,
            'usuarios_id' => $usuario,
            // Sem prova da data técnica: sai do denominador de qualidade.
            'verificado' => 0,
            'motivo' => 'Compromisso encerrado pela retirada física em ' . $retirada . '; data de conclusão técnica não registrada.',
        ];

        return $this->transacaoComDias([(string) $atual['data_comprometida']], $idOs, function () use ($atual, $mudanca, $usuario, $agora, $retirada): array {
            if (! $this->modelo->atualizarCompromisso((int) $atual['id'], $mudanca)) {
                return $this->falha('Falha ao encerrar o compromisso na retirada.');
            }
            if (! $this->modelo->inserirTransicao($this->transicao($atual, 'retirada', (string) $atual['estado'], self::ESTADO_CUMPRIDO, 'Retirada física registrada em ' . $retirada . '.', $usuario, $agora))) {
                return $this->falha('Falha ao registrar o histórico da retirada.');
            }

            return $this->ok('retirada', 'Retirada registrada; a vaga de ' . $atual['data_comprometida'] . ' foi liberada sem afirmar conclusão técnica.', [
                'compromisso' => $atual + $mudanca,
                'vaga_liberada' => (string) $atual['data_comprometida'],
                'provou_qualidade' => false,
            ]);
        });
    }

    // ------------------------------------------------------------ reserva base --

    /**
     * Reserva sob lock global do(s) dia(s) + lock da OS, com releitura da
     * ocupação dentro da transação. Bloqueio por capacidade só vale para OS não
     * urgente; urgente passa e fica marcada como sobrecarga.
     *
     * @return array<string,mixed>
     */
    private function reservar(int $idOs, string $data, array $entrada): array
    {
        // Urgência primeiro: dia não útil é exceção ESCOLHIDA pelo operador, e a
        // recusa precisa saber se ela existe para não bloquear um urgente legítimo.
        $osParaUrgencia = is_object($this->modelo) ? $this->modelo->os($idOs) : null;
        $urgenciaInformada = $this->entradaEhUrgente($entrada, $osParaUrgencia);
        $validacao = $this->validarData($data, $urgenciaInformada);
        if (! $validacao['ok']) {
            return $validacao;
        }
        $dia = $validacao['data'];
        if ($dia < $this->hoje() && empty($entrada['data_passada_permitida'])) {
            return $this->recusado('data_passada', 'Não é possível criar ou renegociar uma promessa para uma data passada. O compromisso vigente permanece.');
        }
        // Regra aprovada do proprietário: o dia operacional só recebe NOVA promessa
        // mediante urgência manual declarada. Antes disto a recusa existia só no
        // comentário de `proximoDiaUtil()` ("prometer hoje é decisão do urgente no
        // agendamento") e não era aplicada em lugar nenhum — a tela e a API
        // aceitavam promessa em hoje sem urgência. A regularização de compromisso
        // legado (`data_passada_permitida`) e a correção administrativa continuam
        // preservando o fato histórico, porque ali não nasce uma promessa nova.
        if ($dia === $this->hoje() && ! $urgenciaInformada && empty($entrada['data_passada_permitida'])) {
            return $this->recusado('urgencia_necessaria', 'Esta data está disponível somente para serviços urgentes. Marque a OS como urgente para prometer o próprio dia, ou escolha uma data futura.');
        }

        $anterior = $entrada['anterior'] ?? (is_object($this->modelo) ? $this->modelo->compromissoAtivoPorOs($idOs) : null);
        if (! is_array($entrada['anterior'] ?? null) && is_array($anterior) && ($entrada['origem'] ?? '') !== 'legado') {
            return $this->recusado('compromisso_existente', 'Esta OS já tem compromisso ativo em ' . $anterior['data_comprometida'] . '.', ['compromisso' => $anterior]);
        }

        $os = $this->modelo->os($idOs);
        $urgente = $this->entradaEhUrgente($entrada, $os);
        $etapa = $this->normalizarEtapa($entrada['etapa'] ?? self::ETAPA_PADRAO) ?? self::ETAPA_PADRAO;
        $usuario = $this->normalizarUsuario($entrada['usuarios_id'] ?? null);
        $motivo = $this->normalizarTexto($entrada['motivo'] ?? null, 255);
        $acordo = $this->normalizarAcordo($entrada['acordo_cliente'] ?? null);

        // F1: promessa só pode nascer em dia útil; a busca de primeira vaga já
        // trata o caso "hoje" para urgência no próprio dia (a OS urgente pode ser
        // prometida para hoje quando ainda é dia útil).
        $datasEnvolvidas = [$dia];
        if (is_array($anterior) && isset($anterior['data_comprometida'])) {
            $datasEnvolvidas[] = (string) $anterior['data_comprometida'];
        }

        return $this->transacaoComDias($datasEnvolvidas, $idOs, function () use ($idOs, $dia, $urgente, $etapa, $usuario, $motivo, $acordo, $anterior, $os, $entrada): array {
            $disponivel = $this->disponibilidade($dia, $idOs);
            $capacidade = (int) $disponivel['capacidade'];
            $ocupacao = (int) $disponivel['ocupacao'];

            // Sem teto configurado, nem a urgência pode ser registrada: exceder a
            // capacidade exige uma capacidade de referência. Falha explícita,
            // nunca um 3 implícito no código.
            if (empty($disponivel['capacidade_valida'])) {
                return $this->recusado('capacidade_invalida', (string) ($disponivel['capacidade_erro'] ?? 'Capacidade diária não configurada.'), ['disponibilidade' => $disponivel]);
            }

            // Renegociar para a mesma data em que a OS já está não é furo de
            // fila: a própria OS já ocupa aquela vaga e foi descontada acima.
            if (! $urgente && $ocupacao >= $capacidade) {
                return $this->recusado('sem_capacidade', 'O dia ' . $dia . ' já tem ' . $ocupacao . ' de ' . $capacidade . ' compromissos. Escolha outro dia útil ou assuma a OS como urgente.', [
                    'disponibilidade' => $disponivel,
                    'sugestao' => $this->sugerirData($idOs),
                ]);
            }

            $agora = $this->agora()->format('Y-m-d H:i:s');
            $sobreReserva = $ocupacao >= $capacidade ? 1 : 0;
            // HOM-16 §3/§4: o que este salvamento é de fato — renegociação de uma
            // promessa vigente, nova etapa depois de a anterior ter sido cumprida,
            // primeira promessa ou regularização de legado. A distinção nasce do
            // estado do banco (`$anterior` é o ativo real), nunca do que o POST
            // afirma: uma etapa cumprida e reaberta não pode aparecer como
            // descumprimento, e um POST direto não consegue escolher um tipo que a
            // realidade desmente.
            $tipoDeclarado = mb_strtolower(trim((string) ($entrada['tipo'] ?? '')), 'UTF-8');
            $tipoEfetivo = is_array($anterior)
                ? 'renegociacao'
                : (($entrada['origem'] ?? '') === 'legado'
                    ? 'regularizacao_legado'
                    : (in_array($tipoDeclarado, ['nova_etapa', 'primeira_promessa'], true)
                        ? $tipoDeclarado
                        : ($this->modelo->transicoesPorOs($idOs) === [] ? 'primeira_promessa' : 'nova_etapa')));
            $trilha = $this->trilhaNegociacao($entrada) + ['tipo_alteracao' => $tipoEfetivo];

            $dados = [
                'os_id' => $idOs,
                'clientes_id' => $os && isset($os->clientes_id) ? (int) $os->clientes_id : null,
                'etapa' => $etapa,
                'estado' => self::ESTADO_ATIVO,
                'urgencia' => $urgente ? self::URGENCIA_URGENTE : self::URGENCIA_NORMAL,
                'sobre_reserva' => $sobreReserva,
                'data_comprometida' => $dia,
                'acordo_cliente' => $acordo,
                'motivo' => $motivo !== '' ? $motivo : null,
                'observacoes' => null,
                'usuarios_id' => $usuario,
                // HOM-16 B: a corrente de `parent_id` continua EXCLUSIVA da linha
                // substituta de uma promessa vigente (contrato homologado em T26/T29 e
                // na paridade financeira). Encadear também a nova etapa quebraria a
                // leitura de "OS sem renegociação": o que distingue etapa nova de
                // renegociação nesta versão é a TRILHA (`tipo_alteracao`) e o estado da
                // linha anterior, não o parentesco. Etapas de uma mesma OS permanecem
                // legíveis em ordem por `os_id` na linha do tempo.
                'parent_id' => is_array($anterior) ? (int) $anterior['id'] : null,
                'origem' => in_array($entrada['origem'] ?? '', ['legado', 'portal', 'api'], true) ? (string) $entrada['origem'] : 'operador',
                // Sem autor identificado a linha ocupa a agenda mas não serve de
                // prova em métrica de qualidade.
                'verificado' => $usuario !== null ? 1 : 0,
                'criado_em' => $agora,
                'resolvido_em' => null,
            ];

            $renegociada = is_array($anterior);
            if ($renegociada) {
                $encerrar = [
                    'estado' => self::ESTADO_RENEGOCIADO,
                    'resolvido_em' => $agora,
                    'usuarios_id' => $usuario ?? ($anterior['usuarios_id'] ?? null),
                    // O agregador do Radar lê o motivo da PRÓPRIA linha encerrada
                    // (estado=renegociado). A justificativa detalhada da promessa
                    // original continua preservada no histórico `ativo`; a linha
                    // recebe agora o motivo real que substituiu aquela promessa.
                    // Sem esta cópia transacional, A29 e o ranking de motivos ficam
                    // vazios embora o evento histórico esteja correto.
                    'motivo' => $motivo !== '' ? $motivo : ($anterior['motivo'] ?? null),
                ];
                // A concordância obtida é fato da linha que está SENDO substituída,
                // e é essa linha que a fórmula de qualidade avalia (`acordo` vem do
                // registro encerrado). Guardá-la só no histórico deixava uma
                // renegociação tempestiva com acordo cair em `vencido_sem_resposta`:
                // a oficina seria penalizada justamente por ter avisado o cliente.
                //
                // HOM-16-R1 (R21): quando a alteração é OPERACIONAL sem aceite
                // (`renegociacao_sem_acordo`), o valor anterior da coluna não pode
                // sobreviver: a linha seria lida como "renegociação tempestiva
                // acordada" quando o cliente nunca concordou, e isso é crédito fictício.
                // 0 é o fato registrado — e o Radar passa a ler
                // `vencido_sem_resposta / tempestiva_sem_acordo`, preservando o
                // vencimento original como referência. Uma confirmação posterior real
                // (`confirmarNegociacao`) pode restaurar o 1 com data/hora próprias.
                if ($acordo === 1) {
                    $encerrar['acordo_cliente'] = 1;
                } elseif (! empty($entrada['renegociacao_sem_acordo'])) {
                    $encerrar['acordo_cliente'] = 0;
                }
                $encerrar['verificado'] = ($usuario !== null || (int) ($anterior['verificado'] ?? 0) === 1) ? 1 : 0;
                if (! $this->modelo->atualizarCompromisso((int) $anterior['id'], $encerrar)) {
                    return $this->falha('Falha ao encerrar o compromisso anterior; a renegociação foi revertida.');
                }
                if (! $this->modelo->inserirTransicao($this->transicao(
                    $anterior, self::ESTADO_RENEGOCIADO, (string) $anterior['estado'], self::ESTADO_RENEGOCIADO,
                    $motivo !== '' ? $motivo : 'Renegociação sem motivo descrito.', $usuario, $agora,
                    (string) $anterior['data_comprometida'], $dia,
                    // HOM-16-R1: o histórico diz o acordo que DE FATO Acompanhou esta
                    // substituição — nunca um 1 fixo. Correção administrativa e
                    // alteração unilateral entram com acordo 0/null; só `negociar()`
                    // com "cliente concordou" ou `renegociar()` estrito gravam 1.
                    $acordo === 1 ? 1 : ($acordo === 0 ? 0 : null),
                    // HOM-16 C: a linha encerrada guarda data prometida antiga, nova,
                    // canal, situação e justificativa. A tempestividade (renegociar
                    // antes ou depois do vencimento) NÃO é coluna: deriva da
                    // comparação entre `data_anterior` e `resolvido_em` na fórmula,
                    // então uma renegociação tardia continua mostrando o atraso.
                    $trilha
                ))) {
                    return $this->falha('Falha ao registrar o histórico da renegociação.');
                }
            }

            $insercao = $this->modelo->inserirCompromisso($dados);
            if (! ($insercao['ok'] ?? false)) {
                $codigo = ($insercao['codigo'] ?? '') === 'compromisso_existente' ? 'compromisso_existente' : 'falha_gravacao';

                return $this->recusado($codigo, (string) ($insercao['mensagem'] ?? 'Falha ao registrar o compromisso.'));
            }

            $novo = $insercao['criado'] ?? $dados;
            if (! $this->modelo->inserirTransicao($this->transicao(
                $novo,
                ! empty($entrada['confirmacao_pendente']) ? 'confirmacao_cliente' : self::ESTADO_ATIVO,
                null,
                self::ESTADO_ATIVO,
                $motivo !== '' ? $motivo : ($renegociada ? 'Nova promessa aceita pelo cliente.' : 'Promessa registrada.'),
                $usuario, $agora, $renegociada ? (string) $anterior['data_comprometida'] : null, $dia, $acordo,
                $trilha
            ))) {
                return $this->falha('Falha ao registrar o histórico do compromisso.');
            }

            if ($urgente && is_object($this->modelo)) {
                $this->modelo->marcarUrgenciaOs($idOs, true);
            }
            // Projeção da promessa na coluna legada, dentro da MESMA transação da
            // reserva. Este é o único ponto por onde criar, renegociar, assumir
            // urgência e regularizar uma data antiga chegam à promessa — espelhar
            // aqui significa que nenhum chamador consegue escrever uma data
            // prometida sem o espelho, e nenhum chamador consegue esquecê-lo.
            $this->espelharPromessaLegada($idOs, $dia);

            $tempestiva = $renegociada ? Os_compromisso_prazo::renegociacaoTempestiva((string) $anterior['data_comprometida'], $this->hoje()) : null;

            return $this->ok($renegociada ? 'renegociado' : 'reservado', $urgente && $sobreReserva === 1
                ? 'Compromisso urgente registrado além da capacidade do dia ' . $dia . ' (' . ($ocupacao + 1) . ' de ' . $capacidade . ').'
                : 'Compromisso de prazo registrado para ' . $dia . '.', [
                'compromisso' => $novo,
                'anterior' => $renegociada ? $anterior + ['estado' => self::ESTADO_RENEGOCIADO] : null,
                'disponibilidade' => $disponivel,
                'sobre_reserva' => $sobreReserva === 1,
                'renegociacao_tempestiva' => $tempestiva,
            ]);
        });
    }

    /**
     * Ocupação do dia da promessa, excluindo a própria OS (F02): o indicador de
     * sobrecarga mede o que os OUTROS ocupam, nunca a vaga que a OS já tem.
     *
     * @return array{capacidade:int,ocupacao:int}
     */
    private function ocupacaoExcedida(array $ativa): array
    {
        $disp = $this->disponibilidade((string) $ativa['data_comprometida'], (int) $ativa['os_id']);

        return ['capacidade' => (int) $disp['capacidade'], 'ocupacao' => (int) $disp['ocupacao'] + 1];
    }

    /**
     * A OS está em estado terminal do ciclo operacional?
     *
     * Antes esta resposta vinha de uma lista LITERAL que misturava os três estados
     * terminais operacionais com `Entregue` e `Faturado`, que NÃO são status
     * operacionais definitivos — entrega física e faturamento são dimensões
     * independentes. Pior: uma lista paralela é exatamente o que produz semântica
     * divergente entre telas. Agora a resposta vem da fonte canônica única
     * `Os_encerramento_operacional`, onde Finalizado, Cancelado e Sem Conserto são
     * os três estados terminais.
     */
    private function statusTerminaisAtivo(?object $os): bool
    {
        if (! is_object($os)) {
            return false;
        }
        require_once APPPATH . 'libraries/Os_encerramento_operacional.php';

        return Os_encerramento_operacional::ehTerminal((string) ($os->status ?? ''));
    }

    /** Cumprimento antes, na data ou depois do prometido. */
    public function classificarCumprimento(string $comprometida, string $efetiva): string
    {
        return Os_compromisso_prazo::classificarCumprimento($comprometida, $efetiva);
    }

    // ------------------------------------------------------------- agregados --

    /**
     * Indicadores do radar de qualidade. A contagem vem das linhas `verificado=1`
     * do banco; a classificação é a função pura `Os_compromisso_qualidade`, a
     * mesma validada pelas fixtures — tela e relatório nunca reimplementam regra.
     *
     * @param  array{de?:string|null,ate?:string|null,usuarios_id?:int|null}  $filtro
     * @return array<string,mixed>
     */
    public function qualidade(array $filtro = []): array
    {
        $hoje = $this->hoje();
        if (! $this->esquemaDisponivel()) {
            return Os_compromisso_qualidade::agregar([], $hoje) + ['schema' => false];
        }

        $de = $this->normalizarData($filtro['de'] ?? null);
        $ate = $this->normalizarData($filtro['ate'] ?? null);
        $linhas = $this->modelo->compromissosNoPeriodo($de, $ate);
        // A consulta devolve o superconjunto das datas datáveis; a competência é
        // decidida pela fórmula pura, para que painel e relatório usem a MESMA
        // regra (nunca duas janelas diferentes para o mesmo indicador).
        $linhas = array_values(array_filter(
            $linhas,
            static fn (array $linha): bool => Os_compromisso_qualidade::emJanela($linha, $de, $ate)
        ));
        // Motivo de renegociação e instante decisivo do acordo vêm do histórico: a
        // linha de compromisso descreve o estado atual, não toda a trilha. Sem esta
        // ponte o relatório de motivos e a tempestividade ficariam deslocados. A
        // fórmula continua a única árbitra — só conta motivo nos baldes renegociado_*.
        $negociacaoIds = array_column(array_values(array_filter(
            $linhas,
            static fn (array $l): bool => in_array((string) ($l['estado'] ?? ''), [self::ESTADO_RENEGOCIADO, self::ESTADO_ATIVO], true)
        )), 'id');
        if ($negociacaoIds !== []) {
            $motivos = method_exists($this->modelo, 'motivosRenegociacao') ? $this->modelo->motivosRenegociacao($negociacaoIds) : [];
            // HOM-22/§9: a hora do aceite posterior também é fato do histórico. A
            // avaliação usa o timestamp da última resposta decisiva desta negociação,
            // não a situação final da OS nem o `acordo_cliente` isolado. Assim um
            // aceite que chegou depois do vencimento não vira acordo tempestivo; uma
            // recusa posterior remove o crédito; tentativas de contato não alteram o
            // resultado. A linha auditável original nunca é sobrescrita.
            $instantesAcordo = method_exists($this->modelo, 'instantesAcordoCliente')
                ? $this->modelo->instantesAcordoCliente($negociacaoIds)
                : [];
            foreach ($linhas as &$linha) {
                if ((string) ($linha['estado'] ?? '') === self::ESTADO_RENEGOCIADO) {
                    $idLinha = (int) ($linha['id'] ?? 0);
                    $resgatado = $motivos[$idLinha] ?? null;
                    if ($resgatado !== null) {
                        $linha['motivo'] = $resgatado;
                    }
                    if (in_array((string) ($linha['estado'] ?? ''), [self::ESTADO_RENEGOCIADO, self::ESTADO_ATIVO], true)
                        && array_key_exists($idLinha, $instantesAcordo)) {
                        $linha['acordo_confirmado_em'] = $instantesAcordo[$idLinha];
                    }
                }
            }
            unset($linha);
        }
        if (isset($filtro['usuarios_id']) && (int) $filtro['usuarios_id'] > 0) {
            $alvo = (int) $filtro['usuarios_id'];
            $linhas = array_values(array_filter($linhas, static fn (array $l): bool => (int) ($l['usuarios_id'] ?? 0) === $alvo));
        }

        $agregado = Os_compromisso_qualidade::agregar($linhas, $hoje);
        $agregado['periodo'] = ['de' => $de, 'ate' => $ate];
        // HOM-11 — demonstração por compromisso, calculada SOBRE AS MESMAS LINHAS e
        // pela MESMA fórmula. O relatório gerencial liga `detalhar`; o painel não,
        // porque a lista de linhas não aparece na tela. Ligar nos dois lados com
        // códigos diferentes seria a receita para painel e relatório divergirem.
        if (! empty($filtro['detalhar'])) {
            $agregado['demonstracao'] = Os_compromisso_qualidade::demonstracao($linhas, $hoje, ['de' => $de, 'ate' => $ate]);
            $agregado['fora_da_janela'] = count(array_filter(
                $agregado['demonstracao'],
                static fn (array $l): bool => ($l['codigo'] ?? '') === 'fora_da_janela'
            ));
        } else {
            $agregado['demonstracao'] = [];
            $agregado['fora_da_janela'] = 0;
        }
        // `sem_autor` é contado pela fórmula a partir das mesmas linhas do
        // período; a contagem global segue separada para diagnóstico.
        $agregado['excluidos']['sem_autor_no_periodo'] = $agregado['excluidos']['sem_autor'];
        $agregado['excluidos']['sem_autor_no_banco'] = $this->modelo->contarNaoVerificados();

        return $agregado;
    }

    /**
     * Agenda operacional de um dia: compromissos do dia, vencidos aguardando,
     * vagas, urgências e equipamentos finalizados esperando retirada. Só leitura;
     * quem pode ver é decidido pelo chamador (controller + permissions_map).
     *
     * @return array<string,mixed>
     */
    public function agenda(string $data): array
    {
        // Agenda é LEITURA: um feriado ou fim de semana com compromissos já
        // prometidos precisa aparecer (requisito §10 — destacar o conflito, não
        // escondê-lo). A restrição de dia útil vale para a RESERVA, não para a
        // consulta; `dia_util` e `feriado` saem no contrato para a tela avisar.
        $validacao = $this->validarData($data, true);
        if (! $validacao['ok']) {
            return $validacao;
        }
        $dia = $validacao['data'];
        $situacao = $validacao['situacao'] ?? $this->situacaoDoDia($dia);
        $hoje = $this->hoje();

        if (! $this->esquemaDisponivel()) {
            return $this->ok('agenda', 'Cadastro de compromissos indisponível.', [
                'data' => $dia, 'compromissos' => [], 'vencidos' => [], 'urgentes' => [],
                'cumpridos' => [], 'vagas' => 0, 'capacidade' => 0, 'ocupacao' => 0,
                'retirada' => [], 'resumo' => [],
            ]);
        }

        $disponivel = $this->disponibilidade($dia);
        $ativos = $this->modelo->compromissosAtivosNaData($dia);
        $nomes = $this->nomesUsuarios(array_column($ativos, 'os_id'));

        $vencidos = [];
        if ($this->esquemaDisponivel()) {
            foreach ($this->db->select('*')->from(Os_compromisso_model::TABELA)
                ->where('estado', self::ESTADO_ATIVO)
                ->where('data_comprometida <', $dia)
                ->order_by('data_comprometida', 'asc')->order_by('id', 'asc')
                ->limit(200)->get()->result() as $linha) {
                $vencidos[] = (array) $linha;
            }
        }

        $cumpridos = [];
        foreach ($this->db->select('*')->from(Os_compromisso_model::TABELA)
            ->where('estado', self::ESTADO_CUMPRIDO)
            ->where('data_efetiva', $dia)
            ->order_by('id', 'asc')->limit(200)->get()->result() as $linha) {
            $cumpridos[] = (array) $linha;
        }

        $urgentes = array_values(array_filter($ativos, static fn (array $l): bool => (string) ($l['urgencia'] ?? '') === self::URGENCIA_URGENTE));
        $retirada = $this->modelo->aguardandoRetirada(50);
        $precisamResposta = $dia <= $hoje ? count($ativos) + count($vencidos) : 0;

        return $this->ok('agenda', 'Agenda de ' . $dia . '.', [
            'data' => $dia,
            'dia_util' => (bool) ($situacao['util'] ?? true),
            'motivo_dia' => (string) ($situacao['motivo'] ?? 'util'),
            'rotulo_dia' => (string) ($situacao['rotulo'] ?? ''),
            'feriado' => in_array((string) ($situacao['motivo'] ?? ''), ['feriado', 'fechamento', 'folga_declarada'], true)
                ? ['nome' => $situacao['nome'] ?? null, 'abrangencia' => $situacao['abrangencia'] ?? null, 'referencia' => $situacao['referencia'] ?? null]
                : null,
            'capacidade' => $disponivel['capacidade'],
            'ocupacao' => $disponivel['ocupacao'],
            'vagas' => $disponivel['vagas'],
            'rotulo_ocupacao' => $disponivel['rotulo'],
            'compromissos' => $ativos,
            'vencidos' => $vencidos,
            'urgentes' => $urgentes,
            'cumpridos' => $cumpridos,
            'retirada' => $retirada,
            'resumo' => [
                'programado' => count($ativos),
                'cumprido' => count($cumpridos),
                'vencidos' => count($vencidos),
                'urgentes' => count($urgentes),
                'pendentes_resposta' => $precisamResposta,
                'aguardando_retirada' => count($retirada),
            ],
            'clientes' => $nomes,
        ]);
    }

    /**
     * Resumo de um dia para o painel, tolerante a fim de semana e a schema ausente.
     * `agenda()` exige dia útil (é a agenda operacional); o painel mostra o resumo
     * sempre, porque "hoje é sábado e não há compromisso" também é informação.
     *
     * @return array<string,mixed>
     */
    public function resumoDoDia(string $data): array
    {
        $dia = $this->normalizarData($data);
        if ($dia === null) {
            return $this->recusado('data_invalida', 'Data inválida.');
        }
        $situacao = $this->situacaoDoDia($dia);
        $util = (bool) $situacao['util'];
        if (! $util) {
            // Dia sem reserva normal (fim de semana, feriado ou fechamento). A
            // ocupação legada, os urgentes já prometidos e a retirada física
            // continuam sendo fatos reais: um feriado cadastrado DEPOIS de existir
            // promessa naquele dia precisa aparecer como conflito, e não sumir da
            // tela. `vagas = 0` continua correto porque ali não cabe reserva nova.
            $legado = is_object($this->modelo) ? (int) ($this->modelo->contarLegadoPorData([$dia])[$dia] ?? 0) : 0;
            $retirada = $this->esquemaDisponivel() ? $this->modelo->aguardandoRetirada(1) : [];
            $cumprido = $this->esquemaDisponivel() ? $this->modelo->contarCumpridosEm($dia) : 0;
            $programados = $this->esquemaDisponivel() ? $this->modelo->compromissosAtivosNaData($dia) : [];
            $urgentes = count(array_filter($programados, static fn (array $l): bool => (string) ($l['urgencia'] ?? '') === self::URGENCIA_URGENTE));

            return $this->ok('agenda', (string) $situacao['rotulo'] . ': nenhuma reserva normal.', [
                'data' => $dia, 'dia_util' => false, 'capacidade' => (int) $this->capacidade()['capacidade'],
                'capacidade_valida' => false, 'vencidos' => $this->contarVencidos(),
                'ocupacao' => 0, 'vagas' => 0, 'legado' => $legado, 'cumprido' => $cumprido,
                'programado' => count($programados), 'urgentes' => $urgentes,
                'conflito_calendario' => count($programados),
                'motivo_dia' => (string) $situacao['motivo'],
                'rotulo_dia' => (string) $situacao['rotulo'],
                'feriado' => in_array((string) $situacao['motivo'], ['feriado', 'fechamento', 'folga_declarada'], true)
                    ? ['nome' => $situacao['nome'] ?? null, 'abrangencia' => $situacao['abrangencia'] ?? null]
                    : null,
                'pendentes_resposta' => count($programados), 'aguardando_retirada' => $retirada === [] ? 0 : 1,
            ]);
        }
        if (! $this->esquemaDisponivel()) {
            return $this->ok('agenda', 'Cadastro de compromissos indisponível.', [
                'data' => $dia, 'dia_util' => true, 'capacidade' => 0, 'ocupacao' => 0, 'vagas' => 0,
                'legado' => 0, 'cumprido' => 0, 'programado' => 0, 'urgentes' => 0, 'vencidos' => 0,
                'pendentes_resposta' => 0, 'aguardando_retirada' => 0, 'schema' => false,
            ]);
        }

        $disponivel = $this->disponibilidade($dia);
        $ativos = $this->modelo->compromissosAtivosNaData($dia);
        $urgentes = count(array_filter($ativos, static fn (array $l): bool => (string) ($l['urgencia'] ?? '') === self::URGENCIA_URGENTE));
        $vencidos = $this->contarVencidos();
        $retirada = $this->modelo->aguardandoRetirada(200);

        return $this->ok('agenda', 'Agenda de ' . $dia . '.', [
            'data' => $dia,
            'dia_util' => true,
            'capacidade' => (int) $disponivel['capacidade'],
            'capacidade_valida' => (bool) ($disponivel['capacidade_valida'] ?? true),
            'ocupacao' => (int) $disponivel['ocupacao'],
            'vagas' => (int) $disponivel['vagas'],
            'legado' => (int) $disponivel['legado'],
            'esgotado' => (bool) $disponivel['esgotado'],
            'rotulo' => (string) $disponivel['rotulo'],
            'programado' => count($ativos),
            'urgentes' => $urgentes,
            'vencidos' => $vencidos,
            'cumprido' => $this->modelo->contarCumpridosEm($dia),
            'pendentes_resposta' => count($ativos) + $vencidos,
            'aguardando_retirada' => count($retirada),
        ]);
    }

    /**
     * Ocupação da capacidade em um intervalo: quantas vagas o calendário ofereceu
     * e quantas foram consumidas. A oferta usa os DIAS ÚTEIS OPERACIONAIS do
     * período (feriado, fechamento e fim de semana fora), então o percentual não
     * infla quando o mês tem muitos feriados — que era exatamente o motivo de
     * existir calendário local.
     *
     * @return array<string,mixed>
     */
    public function ocupacaoDoPeriodo(string $de, string $ate): array
    {
        $inicio = $this->normalizarData($de);
        $fim = $this->normalizarData($ate);
        if ($inicio === null || $fim === null || $inicio > $fim) {
            return ['oferecidas' => 0, 'consumidas' => 0, 'dias_uteis' => 0, 'percentual' => null, 'por_dia' => []];
        }
        $capacidade = (int) $this->capacidade()['capacidade'];
        $datas = [];
        $cursor = new DateTimeImmutable($inicio, Os_compromisso_prazo::zona());
        $limite = new DateTimeImmutable($fim, Os_compromisso_prazo::zona());
        while ($cursor <= $limite) {
            $datas[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }
        $ocupacao = $this->ocupacao($datas);

        $uteis = 0;
        $consumidas = 0;
        $esgotados = 0;
        $porDia = [];
        foreach ($datas as $dia) {
            $linha = $ocupacao[$dia] ?? [];
            if (! (bool) ($linha['util'] ?? false)) {
                continue;
            }
            $uteis++;
            $consumidas += (int) ($linha['ocupacao'] ?? 0);
            if ((bool) ($linha['esgotado'] ?? false)) {
                $esgotados++;
            }
            $porDia[$dia] = ['capacidade' => (int) ($linha['capacidade'] ?? 0), 'ocupacao' => (int) ($linha['ocupacao'] ?? 0)];
        }
        $oferecidas = $uteis * $capacidade;

        return [
            'capacidade_diaria' => $capacidade,
            'dias_corridos' => (int) (new DateTimeImmutable($inicio, Os_compromisso_prazo::zona()))->diff(new DateTimeImmutable($fim, Os_compromisso_prazo::zona()))->days + 1,
            'dias_uteis' => $uteis,
            'dias_esgotados' => $esgotados,
            'oferecidas' => $oferecidas,
            'consumidas' => $consumidas,
            'percentual' => $oferecidas > 0 ? round($consumidas / $oferecidas * 100, 1) : null,
            'por_dia' => $porDia,
        ];
    }

    /**
     * Tempo que equipamentos finalizados aguardam a retirada física. Usa o evento
     * canônico de finalização e `os.dataEntrega` — nunca `dataFinal`. Antecipação e
     * espera em DIAS ÚTEIS pelo calendário operacional, como exige §13.
     *
     * @return array<string,mixed>
     */
    public function tempoAguardandoRetirada(?string $de = null, ?string $ate = null, int $limite = 500, ?int $responsavel = null): array
    {
        if (! is_object($this->modelo) || ! method_exists($this->modelo, 'temposRetirada')) {
            return ['eventos' => 0, 'aguardando' => 0, 'media_dias_corridos' => null, 'media_dias_uteis' => null, 'max_dias_corridos' => null];
        }
        $linhas = $this->modelo->temposRetirada($de, $ate, $limite, $responsavel);
        $corridos = [];
        $uteis = [];
        $aguardando = 0;
        $hoje = $this->hoje();
        foreach ($linhas as $linha) {
            $fim = $this->normalizarData(substr((string) ($linha['finalizado_em'] ?? ''), 0, 10));
            if ($fim === null) {
                continue;
            }
            $retirada = $this->normalizarData(substr((string) ($linha['data_entrega'] ?? ''), 0, 10));
            if ($retirada === null) {
                $aguardando++;
                $retirada = $hoje;
            }
            $corridos[] = abs((int) Os_compromisso_prazo::diasCorridos($fim, $retirada));
            $uteis[] = abs((int) (Os_compromisso_prazo::diasUteisEntre($fim, $retirada) ?? 0));
        }

        return [
            'eventos' => count($linhas),
            'aguardando' => $aguardando,
            'media_dias_corridos' => $corridos === [] ? null : round(array_sum($corridos) / count($corridos), 1),
            'media_dias_uteis' => $uteis === [] ? null : round(array_sum($uteis) / count($uteis), 1),
            'max_dias_corridos' => $corridos === [] ? null : max($corridos),
        ];
    }

    /**
     * Relatório gerencial de compromissos: os indicadores aprovados na especificação,
     * todos derivados da MESMA fórmula pura do radar (nenhum número recomputado
     * aqui), mais ocupação da capacidade, frequência de urgências e o tempo de
     * espera pela retirada.
     *
     * @param array{de?:string|null,ate?:string|null,usuarios_id?:int|null} $filtro
     * @return array<string,mixed>
     */
    public function relatorioGerencial(array $filtro = []): array
    {
        // Defina primeiro a janela efetiva e passe o MESMO período à fórmula de
        // qualidade, à ocupação e à retirada. Antes, a tela declarava "últimos 90
        // dias" para capacidade, mas qualidade() recebia filtros vazios e contava
        // TODO o histórico — indicadores e oferta tinham universos diferentes.
        $fim = $this->normalizarData($filtro['ate'] ?? null) ?? $this->hoje();
        $inicio = $this->normalizarData($filtro['de'] ?? null)
            ?? (new DateTimeImmutable($fim, Os_compromisso_prazo::zona()))->modify('-90 day')->format('Y-m-d');
        // Defina primeiro a janela efetiva e passe o MESMO período à fórmula de
        // qualidade, à ocupação e à retirada. O padrão de 90 dias é relativo ao
        // fim filtrado, não ao "hoje" se o operador consultou uma janela histórica.
        $de = $inicio;
        $ate = $fim;
        $responsavel = isset($filtro['usuarios_id']) && (int) $filtro['usuarios_id'] > 0 ? (int) $filtro['usuarios_id'] : null;
        $filtroEfetivo = ['de' => $de, 'ate' => $ate, 'usuarios_id' => $responsavel, 'detalhar' => true];
        $agregado = $this->qualidade($filtroEfetivo);
        $balde = (array) ($agregado['distribuicao'] ?? []);
        $ocupacao = $this->ocupacaoDoPeriodo($de, $ate);
        $retirada = $this->tempoAguardandoRetirada($de, $ate, 500, $responsavel);

        $motivos = [];
        foreach ((array) ($agregado['renegociacoes']['motivos'] ?? []) as $motivo => $total) {
            $motivos[] = ['motivo' => (string) $motivo, 'total' => (int) $total];
        }
        usort($motivos, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        $porResponsavel = [];
        foreach ((array) ($agregado['por_responsavel'] ?? []) as $id => $numeros) {
            $porResponsavel[] = [
                'usuarios_id' => (int) $id,
                'nome' => $this->nomeUsuario((int) $id) ?? ('#' . (int) $id),
                'avaliaveis' => (int) $numeros['avaliaveis'],
                'pontuais' => (int) $numeros['pontuais'],
                'confiaveis' => (int) $numeros['confiaveis'],
                'pontualidade' => $numeros['avaliaveis'] > 0 ? round($numeros['pontuais'] / $numeros['avaliaveis'] * 100, 1) : null,
                'confiabilidade' => $numeros['avaliaveis'] > 0 ? round($numeros['confiaveis'] / $numeros['avaliaveis'] * 100, 1) : null,
            ];
        }
        usort($porResponsavel, static fn (array $a, array $b): int => $b['avaliaveis'] <=> $a['avaliaveis']);

        $evolucao = [];
        foreach ((array) ($agregado['evolucao_mensal'] ?? []) as $mes => $numeros) {
            $evolucao[] = [
                'mes' => (string) $mes,
                'avaliaveis' => (int) $numeros['avaliaveis'],
                'pontualidade' => $numeros['avaliaveis'] > 0 ? round($numeros['pontuais'] / $numeros['avaliaveis'] * 100, 1) : null,
                'confiabilidade' => $numeros['avaliaveis'] > 0 ? round($numeros['confiaveis'] / $numeros['avaliaveis'] * 100, 1) : null,
            ];
        }

        // HOM-11: `$ocupacao` vem de `ocupacaoDoPeriodo()` — 'oferecidas' é exatamente o
        // teto que a capacidade IMPORIA sobre a agenda do período (dias úteis ×
        // capacidade diária). Comparar com o total de compromissos efetivamente
        // analisados transforma a afirmação "a capacidade não limita o radar" em
        // número medido: quando o analisado passa do teto, está provado que não houve
        // filtragem por capacidade.
        $oferecidasNoPeriodo = (int) ($ocupacao['oferecidas'] ?? 0);
        $consultadosNoPeriodo = (int) ($agregado['compromissos'] ?? 0);

        return [
            'periodo' => ['de' => $de, 'ate' => $ate, 'responsavel' => $responsavel],
            'gerado_em' => $this->agora()->format('Y-m-d H:i:s'),
            'classificacoes' => [
                ['codigo' => 'adiantado', 'rotulo' => 'Cumprimento antecipado', 'total' => (int) ($balde['adiantado'] ?? 0)],
                ['codigo' => 'em_dia', 'rotulo' => 'Cumprimento na data', 'total' => (int) ($balde['em_dia'] ?? 0)],
                ['codigo' => 'atrasado', 'rotulo' => 'Cumprimento tardio', 'total' => (int) ($balde['atrasado'] ?? 0)],
                ['codigo' => 'renegociado_tempestivo', 'rotulo' => 'Renegociação tempestiva', 'total' => (int) ($balde['renegociado_tempestivo'] ?? 0)],
                ['codigo' => 'renegociado_tardio', 'rotulo' => 'Renegociação tardia', 'total' => (int) ($balde['renegociado_tardio'] ?? 0)],
                ['codigo' => 'vencido_sem_resposta', 'rotulo' => 'Compromissos vencidos sem resposta', 'total' => (int) ($balde['vencido_sem_resposta'] ?? 0)],
                ['codigo' => 'cancelado', 'rotulo' => 'Cancelamentos', 'total' => (int) ($balde['cancelado'] ?? 0)],
            ],
            'indicadores' => [
                'pontualidade_tecnica' => $agregado['pontualidade_tecnica'] ?? null,
                'confiabilidade_atendimento' => $agregado['confiabilidade_atendimento'] ?? null,
            ],
            'medias' => [
                'antecipacao_media_dias_uteis' => $agregado['antecipacao_media_dias_uteis'] ?? null,
                'atraso_medio_dias_uteis' => $agregado['atraso_medio_dias_uteis'] ?? null,
            ],
            'capacidade' => $ocupacao,
            'urgencia' => $agregado['urgencia'] ?? ['urgentes' => 0, 'sobre_reserva' => 0],
            'retirada' => $retirada,
            'motivos_renegociacao' => $motivos,
            'evolucao_mensal' => $evolucao,
            'por_responsavel' => $porResponsavel,
            'exclusoes' => $agregado['excluidos'] ?? [],
            'avaliaveis' => (int) ($agregado['avaliaveis'] ?? 0),
            'compromissos' => (int) ($agregado['compromissos'] ?? 0),
            'sem_dados' => (bool) ($agregado['sem_dados'] ?? true),
            'amostra_reduzida' => (bool) ($agregado['amostra_reduzida'] ?? false),
            'amostra_minima' => (int) ($agregado['amostra_minima'] ?? Os_compromisso_qualidade::AMOSTRA_MINIMA),
            'rotulo_amostra' => (string) ($agregado['rotulo_amostra'] ?? ''),
            // HOM-11: demonstração por compromisso (incluído/excluído, motivo exato,
            // prometida, resolução comprovada, classificação, competência).
            'demonstracao' => (array) ($agregado['demonstracao'] ?? []),
            'fora_da_janela' => (int) ($agregado['fora_da_janela'] ?? 0),
            // HOM-11: a capacidade operacional NÃO pode limitar quantos compromissos o
            // radar analisa. Em vez de afirmar isso com constante, a chave é medida:
            // compara-se o total consultado com o teto que a capacidade do período
            // imporia à agenda. Quando o analisado ultrapassa esse teto, está provado
            // no próprio número que nenhuma filtragem por capacidade ocorreu.
            'capacidade_limita_amostra' => $oferecidasNoPeriodo > 0 && $consultadosNoPeriodo > $oferecidasNoPeriodo,
            'capacidade_oferecidas_periodo' => $oferecidasNoPeriodo,
            'capacidade_consultadas_periodo' => $consultadosNoPeriodo,
        ];
    }

    /** Compromissos ativos com promessa já vencida (limite alto: é um contador). */
    private function contarVencidos(): int
    {
        if (! $this->esquemaDisponivel()) {
            return 0;
        }
        $hoje = $this->hoje();

        return (int) $this->db->where('estado', self::ESTADO_ATIVO)
            ->where('data_comprometida <', $hoje)
            ->count_all_results(Os_compromisso_model::TABELA);
    }

    // ------------------------------------------------------------------ locks --

    /**
     * Caminho único de escrita: deriva os locks dos dias envolvidos e da OS e
     * abre a transação já com o bloqueio por data. Centralizar aqui garante que
     * criar, reagendar, renegociar, resolver, cancelar e alterar urgência usem
     * exatamente a mesma serialização — regra espalhada por chamador é como a
     * capacidade vaza.
     *
     * @param  list<string>  $datas
     * @param  callable(): array<string,mixed>  $acao
     * @return array<string,mixed>
     */
    private function transacaoComDias(array $datas, ?int $idOs, callable $acao): array
    {
        $limpas = array_values(array_filter(array_map([$this, 'normalizarData'], $datas)));

        return $this->emTransacao(self::chavesLock($limpas, $idOs), $acao, $limpas);
    }

    /**
     * Chaves globais do dia (F01: sem `os_id` — a exclusão mútua protege a
     * capacidade compartilhada daquela data para QUALQUER OS) mais a chave da OS,
     * que protege a corrente de renegociação da própria OS.
     *
     * @param  list<string>  $datas
     * @return list<string>
     */
    public static function chavesLock(array $datas, ?int $idOs = null): array
    {
        $chaves = [];
        foreach ($datas as $data) {
            $ymd = Os_compromisso_prazo::normalizarData($data);
            if ($ymd !== null) {
                $chaves['dia:' . $ymd] = true;
            }
        }
        if ($idOs !== null && $idOs > 0) {
            $chaves['os:' . $idOs] = true;
        }
        $nomes = array_map(static fn (string $chave): string => self::nomeLock($chave), array_keys($chaves));
        sort($nomes);

        return $nomes;
    }

    /** Nome de lock estável: prefixo da classe + chave, truncado com hash. */
    public static function nomeLock(string $chave): string
    {
        $resumo = strlen($chave) > 24 ? hash('sha256', $chave) : $chave;
        $nome = self::ESCOPO_LOCK . ':' . $resumo;

        return strlen($nome) <= self::LIMITE_NOME_LOCK ? $nome : substr($nome, 0, self::LIMITE_NOME_LOCK);
    }

    /**
     * Roda $acao sob a serialização completa da capacidade. A ordem é sempre a
     * mesma em toda chamada, e é isso que impede deadlock:
     *
     *   1. garante a linha de controle de cada dia (autocommit, fora da transação);
     *   2. adquire os `GET_LOCK` em ordem alfabética e os segura até depois do
     *      COMMIT — um lock advisory vive na conexão, não na transação;
     *   3. abre a transação e bloqueia as mesmas linhas com `FOR UPDATE`, que é o
     *      bloqueio real contra escritores que passem por outra conexão;
     *   4. executa, commita ou rollback, e sempre libera os locks na ordem inversa.
     *
     * A coluna gerada única `os_id_ativo` continua sendo o árbitro final de "um
     * ativo por OS": mesmo se um dos bloqueios falhar, a segunda inserção é
     * recusada pelo banco e a transação é revertida.
     *
     * @param  list<string>  $nomes  chaves de lock advisory já normalizadas
     * @param  list<string>  $datas  dias envolvidos na operação
     * @param  callable(): array<string,mixed>  $acao
     * @return array<string,mixed>
     */
    private function emTransacao(array $nomes, callable $acao, array $datas = []): array
    {
        $reusarLock = $this->locksAtivosCobrem($nomes);
        $gerenciaTransacao = ! (is_object($this->db) && method_exists($this->db, 'trans_active') && $this->db->trans_active());

        if (! $reusarLock) {
            // Dentro de uma transação ABERTA POR OUTRO (edição da OS), criar a linha
            // do dia agora significaria `INSERT IGNORE` (S-lock) seguido de
            // `FOR UPDATE` (X-lock) na mesma transação — o ciclo que o InnoDB mata
            // por deadlock. O caller externo é obrigado a declarar todos os dias
            // antes de `trans_begin`; se algum faltou, falha fechado.
            if (! $gerenciaTransacao) {
                return $this->recusado('agenda_nao_bloqueada', 'As datas desta operação não foram bloqueadas antes da transação. Abra o salvamento novamente.');
            }
            foreach ($datas as $data) {
                if (! $this->modelo->garantirLinhaDia($data)) {
                    return $this->falha('Não foi possível preparar o bloqueio do dia ' . $data . '.');
                }
            }
            if (! $this->adquirirLocks($nomes)) {
                return $this->recusado('conflito_agenda', 'A agenda está sendo ajustada neste momento. Tente novamente em instantes.');
            }
        }
        $comecou = false;
        try {
            if (! is_object($this->db)) {
                return $this->falha('Sem conexão com o banco.');
            }
            if ($gerenciaTransacao) {
                if (! $this->db->trans_begin()) {
                    return $this->falha('Não foi possível abrir a transação do compromisso.');
                }
                $comecou = true;
            }

            if ($datas !== [] && is_object($this->modelo) && ! $this->modelo->bloquearDias($datas)) {
                if ($gerenciaTransacao) {
                    $this->db->trans_rollback();
                }

                return $this->recusado('conflito_agenda', 'Não foi possível bloquear o dia na agenda. Tente novamente.');
            }

            $resultado = $acao();
            if (! is_array($resultado) || ! ($resultado['ok'] ?? false)) {
                if ($gerenciaTransacao) {
                    $this->db->trans_rollback();
                }

                return is_array($resultado) ? $resultado : $this->falha('A operação de compromisso não foi concluída.');
            }
            if ($this->db->trans_status() === false) {
                if ($gerenciaTransacao) {
                    $this->db->trans_rollback();
                }

                return $this->falha('O banco rejeitou a gravação do compromisso; nada foi alterado.');
            }
            if ($gerenciaTransacao && ! $this->db->trans_commit()) {
                $this->db->trans_rollback();
                return $this->falha('O banco não confirmou a gravação do compromisso.');
            }

            return $resultado;
        } catch (Throwable $erro) {
            if ($comecou) {
                $this->db->trans_rollback();
            }
            if (function_exists('log_message')) {
                log_message('error', 'Os_compromisso_service: ' . $erro->getMessage());
            }

            return $this->falha('Erro ao gravar o compromisso de prazo.');
        } finally {
            if (! $reusarLock) {
                $this->soltarLocks();
            }
        }
    }

    private function adquirirLocks(array $nomes): bool
    {
        // Nunca readquire lock que esta conexão já segura: `GET_LOCK` é reentrante
        // por conexão, mas o bookkeeping precisa distinguir o que PERTENCE a esta
        // operação (liberado no finally) do que veio da transação externa.
        $jaPresos = array_merge($this->locksEmUso, $this->locksExternos);
        $nuevos = array_values(array_diff($nomes, $jaPresos));
        $adquiridos = [];
        foreach ($nuevos as $nome) {
            if (! ($this->adquirirLock)($nome, self::TEMPO_LOCK)) {
                foreach (array_reverse($adquiridos) as $liberado) {
                    $this->soltarLock($liberado);
                }

                return false;
            }
            $adquiridos[] = $nome;
        }
        $this->locksEmUso = array_merge($this->locksEmUso, $adquiridos);

        return true;
    }

    /** Libera apenas os locks da operação corrente; os externos vivem até o controller encerrar. */
    private function soltarLocks(): void
    {
        foreach (array_reverse($this->locksEmUso) as $nome) {
            $this->soltarLock($nome);
        }
        $this->locksEmUso = [];
    }

    private function soltarLock(string $nome): void
    {
        try {
            ($this->liberarLock)($nome);
        } catch (Throwable $erro) {
            if (function_exists('log_message')) {
                log_message('error', 'Os_compromisso_service: liberação de lock ' . $nome . ' falhou: ' . $erro->getMessage());
            }
        }
    }

    /** `GET_LOCK` real do MySQL; o resultado é o valor devolvido pelo servidor. */
    public function obterLockNoBanco(string $nome, int $segundos): bool
    {
        if (! is_object($this->db)) {
            return false;
        }
        $linha = $this->db->query('SELECT GET_LOCK(?, ?) AS obtido', [$nome, $segundos])->row();

        return is_object($linha) && (int) $linha->obtido === 1;
    }

    /** `RELEASE_LOCK` correspondente. Liberação nunca é opcional. */
    public function soltarLockNoBanco(string $nome): void
    {
        if (! is_object($this->db)) {
            return;
        }
        $this->db->query('SELECT RELEASE_LOCK(?) AS liberado', [$nome]);
    }

    // -------------------------------------------------------------- utilérios --

    private function esquemaDisponivel(): bool
    {
        return is_object($this->modelo) && $this->modelo->esquemaPronto();
    }

    /** @return array<int,string> */
    public function chavesParaAgenda(array $datas): array
    {
        return array_values(array_filter(array_map([$this, 'normalizarData'], $datas)));
    }

    /**
     * Urgência da entrada. Quando o chamador manda o campo explicitamente (mesmo
     * desmarcado = false), ele manda: sem isso desmarcar urgência no formulário
     * nunca teria efeito, porque o persistido na OS reempurraria o true (T19).
     * Sem o campo, vale o indicador persistido na OS.
     */
    private function entradaEhUrgente(array $entrada, ?object $os = null): bool
    {
        if (array_key_exists('urgente', $entrada)) {
            $valor = $entrada['urgente'];

            return $valor === true || $valor === 1 || $valor === '1' || $valor === 'on' || $valor === 'true';
        }
        if (array_key_exists('urgencia', $entrada)) {
            return (string) $entrada['urgencia'] === self::URGENCIA_URGENTE;
        }

        return is_object($os) && (int) ($os->urgente ?? 0) === 1;
    }

    private function normalizarEtapa($valor): ?string
    {
        $etapa = strtolower(trim((string) $valor));
        if ($etapa === 'conclusao' || $etapa === 'conclusão' || $etapa === 'reparo') {
            $etapa = 'conserto';
        }

        return in_array($etapa, self::ETAPAS, true) ? $etapa : null;
    }

    private function normalizarUsuario($valor): ?int
    {
        return is_numeric($valor) && (int) $valor > 0 ? (int) $valor : null;
    }

    private function normalizarTexto($valor, int $limite): string
    {
        $texto = is_scalar($valor) ? trim((string) $valor) : '';
        if ($texto === '') {
            return '';
        }
        $texto = preg_replace('/\s+/u', ' ', strip_tags($texto)) ?? '';

        return mb_substr($texto, 0, $limite);
    }

    /**
     * Acordo do cliente. Somente 1/true/'1'/'sim' confirmado é aceito como
     * concordância; nada aqui tem default verdadeiro (F03).
     */
    private function normalizarAcordo($valor): ?int
    {
        if ($valor === null || $valor === '' || (is_string($valor) && trim($valor) === '')) {
            return null;
        }
        if (is_bool($valor)) {
            return $valor ? 1 : 0;
        }
        if (is_string($valor)) {
            $texto = mb_strtolower(trim($valor), 'UTF-8');
            if (in_array($texto, ['sim', 'aceito', 'confirmado', 'true', '1', 'on'], true)) {
                return 1;
            }
            if (in_array($texto, ['nao', 'não', 'recusado', 'false', '0', 'off'], true)) {
                return 0;
            }

            return null;
        }

        return (int) $valor === 1 ? 1 : 0;
    }

    /** @return array<string,mixed> */
    private function transicao(array $linha, string $evento, ?string $anterior, string $novo, string $motivo, ?int $usuario, ?string $agora = null, ?string $dataAnterior = null, ?string $dataNova = null, ?int $acordo = null, array $trilha = []): array
    {
        return $trilha + [
            'compromisso_id' => (int) ($linha['id'] ?? 0),
            'os_id' => (int) ($linha['os_id'] ?? 0),
            'evento' => $evento,
            'estado_anterior' => $anterior,
            'estado_novo' => $novo,
            'data_anterior' => $dataAnterior ?? (isset($linha['data_comprometida']) ? (string) $linha['data_comprometida'] : null),
            'data_nova' => $dataNova ?? (isset($linha['data_comprometida']) ? (string) $linha['data_comprometida'] : null),
            'acordo_cliente' => $acordo,
            'motivo' => $motivo,
            'usuarios_id' => $usuario,
            'criado_em' => $agora ?? $this->agora()->format('Y-m-d H:i:s'),
            // §6: todo evento nasce interno. Nada é publicado ao cliente
            // automaticamente nesta versão; a coluna existe para que a decisão
            // futura seja explícita linha a linha.
            'visivel_cliente' => 0,
        ];
    }

    /**
     * HOM-16 §4 — sanitiza a trilha de negociação vinda do formulário.
     *
     * Vocabulário fechado para canal, situação e tipo; a justificativa é texto
     * limitado. `aprovacao_cliente_em` NÃO é aceita aqui de jeito nenhum: nesta
     * versão a confirmação é declaração responsável do operador, e escrever um
     * timestamp de aprovação a partir de um POST seria fabricar prova digital do
     * cliente. A coluna existe para a integração futura.
     *
     * @param array<string,mixed> $entrada
     * @return array<string,mixed>
     */
    private function trilhaNegociacao(array $entrada): array
    {
        $trilha = [];

        $canal = mb_strtolower(trim((string) ($entrada['canal'] ?? '')), 'UTF-8');
        if (in_array($canal, self::CANAIS, true)) {
            $trilha['canal'] = $canal;
        }

        $situacao = mb_strtolower(trim((string) ($entrada['situacao'] ?? '')), 'UTF-8');
        if (in_array($situacao, self::SITUACOES, true)) {
            $trilha['situacao_negociacao'] = $situacao;
        }

        $tipo = mb_strtolower(trim((string) ($entrada['tipo'] ?? '')), 'UTF-8');
        if (in_array($tipo, self::TIPOS_ALTERACAO, true)) {
            $trilha['tipo_alteracao'] = $tipo;
        }

        $justificativa = $this->normalizarTexto($entrada['declaracao'] ?? $entrada['justificativa'] ?? null, 2000);
        if ($justificativa !== '') {
            $trilha['justificativa'] = $justificativa;
        }

        return $trilha;
    }

    /**
     * HOM-16 §3 — qual tipo de alteração este salvamento está de fato fazendo,
     * conferido contra o estado do banco (nunca contra o que o POST afirma sozinho).
     *
     * @param array<string,mixed>|null $ativa
     * @return array{tipo:string,ok:bool,mensagem:?string}
     */
    private function classificarTipoAlteracao(?array $ativa, ?string $nova, array $entrada, array $linhasDaOs): array
    {
        $declarado = mb_strtolower(trim((string) ($entrada['tipo'] ?? '')), 'UTF-8');
        $temHistorico = $linhasDaOs !== [];

        if (is_array($ativa)) {
            // Promessa vigente em outra data: o fato é renegociação do prazo vigente.
            // As demais declarações seriam reescritas silenciosamente pelo servidor,
            // o que o requisito proíbe — então a recusa continua explícita, mas DESDE
            // A HOM-16-R1 ela não afirma que a alteração exige confirmação do cliente:
            // o que ela exige é fidelidade ao tipo do fato. A correção administrativa
            // tem rota própria (aba Compromissos / os/corrigirCompromisso).
            if ($declarado !== '' && $declarado !== 'renegociacao') {
                return ['tipo' => 'renegociacao', 'ok' => false, 'mensagem' => 'Esta OS tem promessa vigente em ' . (string) $ativa['data_comprometida'] . ': a nova data é registrada como renegociação desse prazo, com a situação real do contato. Escolha "Renegociar a promessa vigente" no diálogo.'];
            }

            return ['tipo' => 'renegociacao', 'ok' => true, 'mensagem' => null];
        }

        if ($nova === null) {
            return ['tipo' => '', 'ok' => true, 'mensagem' => null];
        }

        if ($declarado === 'renegociacao') {
            return ['tipo' => '', 'ok' => false, 'mensagem' => 'Não há promessa vigente para renegociar: o que nasce aqui é um compromisso novo. Escolha "nova etapa" ou "regularização de legado".'];
        }

        if ($declarado === 'nova_etapa' && ! $temHistorico) {
            return ['tipo' => '', 'ok' => false, 'mensagem' => 'Esta OS ainda não tem nenhum compromisso encerrado: não há etapa anterior concluída para abrir uma nova. Registre a primeira promessa ou a regularização de legado.'];
        }

        if ($declarado === 'primeira_promessa' && $temHistorico) {
            return ['tipo' => '', 'ok' => false, 'mensagem' => 'Esta OS já teve compromissos registrados: o novo prazo é uma nova etapa, não a primeira promessa.'];
        }

        $tipo = $declarado !== '' && in_array($declarado, ['nova_etapa', 'regularizacao_legado', 'primeira_promessa'], true)
            ? $declarado
            : ($temHistorico ? 'nova_etapa' : 'primeira_promessa');

        return ['tipo' => $tipo, 'ok' => true, 'mensagem' => null];
    }

    /** @return array<string,mixed> */
    private function ok(string $codigo, string $mensagem, array $extra = []): array
    {
        return $extra + ['ok' => true, 'status' => 200, 'codigo' => $codigo, 'mensagem' => $mensagem];
    }

    /** @return array<string,mixed> */
    private function recusado(string $codigo, string $mensagem, array $extra = []): array
    {
        return $extra + [
            'ok' => false,
            'status' => $codigo === 'conflito_agenda' ? 409 : 422,
            'codigo' => $codigo,
            'mensagem' => $mensagem,
        ];
    }

    /** @return array<string,mixed> */
    private function falha(string $mensagem): array
    {
        return ['ok' => false, 'status' => 500, 'codigo' => 'falha_gravacao', 'mensagem' => $mensagem];
    }
}
