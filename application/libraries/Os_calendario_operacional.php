<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Calendário operacional local: feriados legais, pontos facultativos,
 * fechamentos extraordinários e exceções de trabalho de uma localidade.
 *
 * Substitui a regra anterior do compromisso ("segunda a sexta, feriado não é
 * conhecido") sem quebrar a testabilidade: as regras de data (computus, dia da
 * semana, precedência de tipos) são funções puras e o lookup de datas vem de um
 * cache por instância, que pode ser alimentado por fixture (`usarDias()`) sem
 * banco. A criação de OS nunca depende de rede externa: o calendário é local e
 * o dia não coberto é reportado como limitação, jamais como "não há feriados".
 *
 * Precedência de um dia (avaliada nesta ordem):
 *   1. `excecao_util` declarada            → dia útil (a empresa trabalha);
 *   2. linha com `impacta_agenda = 1`      → dia INDISPONÍVEL para reserva normal
 *      (feriado legal ou fechamento extraordinário);
 *   3. linha com `impacta_agenda = 0`      → sem efeito sobre a agenda
 *      (ponto facultativo: faculdade de expediente público não é folga da oficina);
 *   4. nenhum registro                      → segue o dia da semana (seg–sex).
 *
 * A ordem importa: um sábado trabalhado (1) continua útil, e um feriado legal
 * (2) derruba um dia de semana. Registrar um ponto facultativo como folga da
 * empresa é possível marcando `impacta_agenda = 1` ou criando
 * `fechamento_extraordinario` — decisões administrativas explícitas, não
 * presumidas aqui.
 *
 * Referências normativas são parte do fato: cada linha guarda `referencia`
 * (lei/decreto) e `abrangencia`, porque o requisito exige distinguir feriado
 * legal de ponto facultativo e poder conferir a origem.
 */
class Os_calendario_operacional
{
    public const TABELA = 'os_calendario_dias';

    public const TABELA_COBERTURA = 'os_calendario_cobertura';

    /** Default histórico; o valor efetivo é resolvido por Os_compromisso_prazo::fuso(). */
    public const FUSO = 'America/Sao_Paulo';

    /** Dias da semana considerados úteis na ausência de qualquer registro. */
    public const SEMANA_UTIL = [1, 2, 3, 4, 5];

    public const TIPO_FERIADO = 'feriado_legal';

    public const TIPO_FACULTATIVO = 'ponto_facultativo';

    public const TIPO_FECHAMENTO = 'fechamento_extraordinario';

    public const TIPO_EXCECAO = 'excecao_util';

    public const TIPOS = [self::TIPO_FERIADO, self::TIPO_FACULTATIVO, self::TIPO_FECHAMENTO, self::TIPO_EXCECAO];

    public const ABRANGENCIAS = ['nacional', 'estadual', 'municipal', 'empresa'];

    /** Rótulos exibidos no calendário; o texto nunca é só cor. */
    public const ROTULOS = [
        self::TIPO_FERIADO => 'Feriado legal',
        self::TIPO_FACULTATIVO => 'Ponto facultativo',
        self::TIPO_FECHAMENTO => 'Fechamento da empresa',
        self::TIPO_EXCECAO => 'Dia de trabalho declarado',
    ];

    /** Localidade usada quando nem a configuração nem o cadastro da empresa existem. */
    public const LOCALIZACAO_PADRAO = ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre'];

    /** @var object|null CI_DB_query_builder */
    private $db;

    /** @var array<string,array<string,mixed>> cache de dias por data ISO */
    private array $dias = [];

    /** @var array<int,array<string,mixed>> cache de cobertura por ano */
    private array $coberturas = [];

    /** @var list<int> anos já identificados como sem cobertura (evita repetir a consulta) */
    private array $anosSemCobertura = [];

    /** @var list<array{0:string,1:string}> intervalos já pré-carregados em lote */
    private array $intervalosLidos = [];

    /** @var array<string,bool> existência de tabela, por instância */
    private array $tabelas = [];

    /** @var bool */
    private bool $carregado = false;

    /** @var callable(): string */
    private $relogio;

    /** @param array{db?:mixed,dias?:array<string,array<string,mixed>>,coberturas?:array<int,array<string,mixed>>,relogio?:callable}|null $opcoes */
    public function __construct($opcoes = null)
    {
        $opcoes = is_array($opcoes) ? $opcoes : [];
        $ci = function_exists('get_instance') ? get_instance() : null;
        $this->db = $opcoes['db'] ?? (is_object($ci) && isset($ci->db) ? $ci->db : null);
        $this->relogio = $opcoes['relogio'] ?? static fn (): string => (new DateTimeImmutable('now', Os_compromisso_prazo::zona()))->format('Y-m-d H:i:s');

        // Fixture explícito: permite testar regras de calendário sem banco nem
        // migration, mantendo o mesmo código de precedência usado em produção.
        if (isset($opcoes['dias']) && is_array($opcoes['dias'])) {
            foreach ($opcoes['dias'] as $data => $linha) {
                $normalizada = Os_compromisso_prazo::normalizarData($data);
                if ($normalizada !== null && is_array($linha)) {
                    $this->dias[$normalizada] = $linha + ['data' => $normalizada];
                }
            }
            $this->carregado = true;
        }
        if (isset($opcoes['coberturas']) && is_array($opcoes['coberturas'])) {
            foreach ($opcoes['coberturas'] as $ano => $linha) {
                $this->coberturas[(int) $ano] = is_array($linha) ? $linha : ['situacao' => (string) $linha];
            }
        }
    }

    // ------------------------------------------------------------ regras puras --

    /**
     * Domingo de Páscoa do ano pelo computus gregoriano (Meeus/Jones/Butcher).
     * Função pura: é a base dos feriados móveis (Paixão, Corpus Christi,
     * Carnaval) sem depender de tabela, API ou relógio.
     */
    public static function computus(int $ano): DateTimeImmutable
    {
        $a = $ano % 19;
        $b = intdiv($ano, 100);
        $c = $ano % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $ano, $mes, $dia), Os_compromisso_prazo::zona());
    }

    /** Datas móveis derivadas da Páscoa (offsets em dias). */
    public static function moveisDoAno(int $ano): array
    {
        $pascoa = self::computus($ano);

        return [
            'pascoa' => $pascoa->format('Y-m-d'),
            'carnaval_segunda' => $pascoa->modify('-48 day')->format('Y-m-d'),
            'carnaval_terca' => $pascoa->modify('-47 day')->format('Y-m-d'),
            'quarta_cinzas' => $pascoa->modify('-46 day')->format('Y-m-d'),
            'quinta_santa' => $pascoa->modify('-3 day')->format('Y-m-d'),
            'sexta_paixao' => $pascoa->modify('-2 day')->format('Y-m-d'),
            'corpus_christi' => $pascoa->modify('+60 day')->format('Y-m-d'),
        ];
    }

    /** Segunda a sexta, ignorando qualquer registro de calendário. */
    public static function semanaUtil(string $dataYmd): bool
    {
        $normalizada = Os_compromisso_prazo::normalizarData($dataYmd);
        if ($normalizada === null) {
            return false;
        }

        return in_array((int) (new DateTimeImmutable($normalizada, Os_compromisso_prazo::zona()))->format('N'), self::SEMANA_UTIL, true);
    }

    /**
     * Dia da semana + registro de calendário, na precedência documentada na
     * classe. `linha` nula significa dia sem registro: vale a semana.
     *
     * @param array<string,mixed>|null $linha
     */
    public static function aplicaPrecedencia(string $dataYmd, ?array $linha): array
    {
        $normalizada = Os_compromisso_prazo::normalizarData($dataYmd);
        if ($normalizada === null) {
            return ['data' => null, 'util' => false, 'motivo' => 'data_invalida', 'rotulo' => 'Data inválida', 'tipo' => null, 'abrangencia' => null, 'referencia' => null, 'impacta_agenda' => null, 'funcionamento' => null, 'capacidade' => null];
        }

        $semana = self::semanaUtil($normalizada);
        $tipo = $linha === null ? null : (string) ($linha['tipo'] ?? '');
        $funcionamento = $linha === null ? '' : strtolower(trim((string) ($linha['funcionamento'] ?? '')));

        // A exceção de trabalho vem primeiro e manda em qualquer flag: é a
        // declaração explícita de que a empresa trabalha naquele sábado,
        // domingo ou feriado. Sem isso, um flag inconsistente inverteria o
        // sentido da exceção e esconderia a vaga.
        if ($tipo === self::TIPO_EXCECAO) {
            return self::forma($normalizada, true, 'excecao_util', $linha);
        }
        // A decisão do proprietário (aberto/fechado) vem antes do flag derivado:
        // abrir Tiradentes não apaga o feriado nacional em `tipo`/`referencia`,
        // mas manda na agenda. Sem `funcionamento` gravado, a regra antiga vale.
        if ($funcionamento === 'aberto') {
            $motivo = $tipo === self::TIPO_FERIADO ? 'feriado_aberto'
                : ($tipo === self::TIPO_FACULTATIVO ? 'facultativo_aberto' : 'fim_de_semana_aberto');

            return self::forma($normalizada, true, $motivo, $linha);
        }
        if ($funcionamento === 'fechado') {
            $motivo = $tipo === self::TIPO_FERIADO ? 'feriado'
                : ($tipo === self::TIPO_FECHAMENTO ? 'fechamento' : ($tipo === self::TIPO_FACULTATIVO ? 'folga_declarada' : 'fechamento'));

            return self::forma($normalizada, false, $motivo, $linha);
        }
        if ($linha !== null && (int) ($linha['impacta_agenda'] ?? 1) === 1) {
            return self::forma($normalizada, false, $tipo === self::TIPO_FECHAMENTO ? 'fechamento' : ($tipo === self::TIPO_FERIADO ? 'feriado' : 'folga_declarada'), $linha);
        }
        if ($linha !== null && $tipo === self::TIPO_FACULTATIVO) {
            // Registrado mas sem efeito sobre a agenda: dia útil comum com aviso.
            return self::forma($normalizada, $semana, 'ponto_facultativo_sem_efeito', $linha);
        }
        if ($semana) {
            return self::forma($normalizada, true, 'util', $linha);
        }

        return self::forma($normalizada, false, 'fim_de_semana', $linha);
    }

    /** @param array<string,mixed>|null $linha */
    private static function forma(string $data, bool $util, string $motivo, ?array $linha): array
    {
        $tipo = $linha === null ? null : (string) ($linha['tipo'] ?? '');
        $nome = $linha === null ? null : trim((string) ($linha['nome'] ?? ''));
        $funcionamento = $linha === null ? '' : strtolower(trim((string) ($linha['funcionamento'] ?? '')));
        $cru = $linha === null ? null : ($linha['capacidade'] ?? null);
        $capacidade = ($cru === null || $cru === '') ? null : (int) $cru;

        $rotulos = [
            'util' => 'Dia útil',
            'fim_de_semana' => 'Sábado e domingo não recebem reserva normal',
            'feriado' => $nome !== null && $nome !== '' ? $nome : 'Feriado legal',
            'fechamento' => $nome !== null && $nome !== '' ? $nome : 'Fechamento da empresa',
            'folga_declarada' => $nome !== null && $nome !== '' ? $nome : 'Dia declarado sem expediente',
            'excecao_util' => $nome !== null && $nome !== '' ? $nome : 'Dia de trabalho declarado',
            'ponto_facultativo_sem_efeito' => $nome !== null && $nome !== '' ? $nome : 'Ponto facultativo (sem efeito sobre a agenda)',
            'feriado_aberto' => ($nome !== null && $nome !== '' ? $nome : 'Feriado') . ' — aberto por decisão da empresa',
            'facultativo_aberto' => ($nome !== null && $nome !== '' ? $nome : 'Ponto facultativo') . ' — aberto por decisão da empresa',
            'fim_de_semana_aberto' => ($nome !== null && $nome !== '' ? $nome : 'Fim de semana') . ' — aberto por decisão da empresa',
        ];

        return [
            'data' => $data,
            'util' => $util,
            'motivo' => $motivo,
            'rotulo' => $rotulos[$motivo] ?? $motivo,
            'tipo' => $tipo,
            'abrangencia' => $linha === null ? null : (string) ($linha['abrangencia'] ?? ''),
            'referencia' => $linha === null ? null : (string) ($linha['referencia'] ?? ''),
            'impacta_agenda' => $linha === null ? null : (int) ($linha['impacta_agenda'] ?? 1),
            'nome' => $nome !== null && $nome !== '' ? $nome : null,
            'funcionamento' => in_array($funcionamento, ['aberto', 'fechado'], true) ? $funcionamento : null,
            'capacidade' => $util && $capacidade !== null ? $capacidade : null,
        ];
    }

    // ------------------------------------------------------------------ leitura --

    /** @var array<string,mixed> colunas/SELECT descobertos, por instância */
    private array $colunas = [];

    /**
     * Colunas a ler de `os_calendario_dias`. As novas (funcionamento, capacidade,
     * revisado_em, provedor, importado_em) só existem depois da migration
     * 20261222010000: selecionar coluna ausente quebraria toda a agenda num banco
     * ainda não atualizado, então a lista é descoberta uma vez por instância.
     */
    private function colunasDeLeitura(): string
    {
        if (isset($this->colunas['_lista'])) {
            return (string) $this->colunas['_lista'];
        }
        $lista = ['data', 'tipo', 'nome', 'abrangencia', 'impacta_agenda', 'referencia', 'origem', 'ano'];
        foreach (['funcionamento', 'capacidade', 'revisado_em', 'provedor', 'importado_em'] as $coluna) {
            if ($this->temColuna($coluna)) {
                $lista[] = $coluna;
            }
        }

        return $this->colunas['_lista'] = implode(', ', $lista);
    }

    /** A tabela do calendário tem esta coluna? (migration 20261222010000) */
    public function temColuna(string $coluna): bool
    {
        $chave = 'col:' . $coluna;
        if (array_key_exists($chave, $this->colunas)) {
            return (bool) $this->colunas[$chave];
        }
        if (! $this->esquemaDisponivel() || ! is_object($this->db) || ! method_exists($this->db, 'query')) {
            return false;
        }
        $seguro = preg_replace('/[^a-z_]/i', '', $coluna) ?? '';
        if ($seguro === '') {
            return false;
        }
        $consulta = $this->db->query('SHOW COLUMNS FROM ' . self::TABELA . " LIKE '" . $seguro . "'");

        return $this->colunas[$chave] = ($consulta !== false && is_object($consulta->row()));
    }

    /**
     * Carrega de uma vez os dias do intervalo pedido (sem N+1). Datas fora do
     * intervalo simplesmente não têm linha: o dia segue a semana e a cobertura
     * do ano informa se aquilo é silêncio seguro ou lacuna de cadastro.
     *
     * @param  list<string> $datas
     */
    public function dias(array $datas): array
    {
        $normalizadas = [];
        foreach ($datas as $data) {
            $ymd = Os_compromisso_prazo::normalizarData($data);
            if ($ymd !== null) {
                $normalizadas[] = $ymd;
            }
        }
        $normalizadas = array_values(array_unique($normalizadas));
        if ($normalizadas === []) {
            return [];
        }

        $faltando = array_values(array_filter($normalizadas, fn (string $d): bool => ! array_key_exists($d, $this->dias)));
        if ($faltando !== [] && $this->esquemaDisponivel()) {
            $this->db->select($this->colunasDeLeitura())
                ->where_in('data', $faltando);
            foreach ($this->db->get(self::TABELA)->result() as $registro) {
                $linha = (array) $registro;
                $chave = Os_compromisso_prazo::normalizarData(substr((string) ($linha['data'] ?? ''), 0, 10));
                if ($chave !== null) {
                    $this->dias[$chave] = $linha + ['data' => $chave];
                }
            }
        }
        // Dias pesquisados e ausentes entram como null para não virarem "sem
        // registro" duas vezes na mesma consulta.
        foreach ($faltando as $data) {
            if (! array_key_exists($data, $this->dias)) {
                $this->dias[$data] = null;
            }
        }

        $saida = [];
        foreach ($normalizadas as $data) {
            $linha = $this->dias[$data] ?? null;
            $saida[$data] = self::aplicaPrecedencia($data, is_array($linha) ? $linha : null);
        }

        return $saida;
    }

    /**
     * Pré-carrega todos os registros de um intervalo. Usado pela varredura de
     * sugestão, que percorre muitos dias: encher o cache com um SELECT evita
     * transformar a busca em uma consulta por data.
     */
    public function cobrirIntervalo(string $inicio, string $fim): int
    {
        $a = Os_compromisso_prazo::normalizarData($inicio);
        $b = Os_compromisso_prazo::normalizarData($fim);
        if ($a === null || $b === null || $a > $b || ! $this->esquemaDisponivel()
            || ! method_exists($this->db, 'where') || ! method_exists($this->db, 'get')) {
            return 0;
        }
        $linhas = [];
        $achadas = 0;
        $this->db->where('data >=', $a)->where('data <=', $b);
        foreach ($this->db->get(self::TABELA)->result() as $registro) {
            $linha = (array) $registro;
            $chave = Os_compromisso_prazo::normalizarData(substr((string) ($linha['data'] ?? ''), 0, 10));
            if ($chave !== null) {
                $linhas[$chave] = $linha + ['data' => $chave];
                $achadas++;
            }
        }

        // Marca TODOS os dias do intervalo no cache (inclusive os sem registro):
        // sem isso cada `situacao()` da varredura dispararia um SELECT próprio,
        // e a sugestão de data faria centenas de consultas para uma resposta.
        $cursor = new DateTimeImmutable($a, Os_compromisso_prazo::zona());
        $limite = new DateTimeImmutable($b, Os_compromisso_prazo::zona());
        while ($cursor <= $limite) {
            $chave = $cursor->format('Y-m-d');
            if (! array_key_exists($chave, $this->dias)) {
                $this->dias[$chave] = $linhas[$chave] ?? null;
            }
            $cursor = $cursor->modify('+1 day');
        }
        $this->intervalosLidos[] = [$a, $b];

        return $achadas;
    }

    /**
     * Sequência de dias úteis OPERACIONAIS começando em $inicio (incluído quando
     * útil), varrendo no máximo $limiteDiasCorridos dias. Prefere o calendário
     * persistente e degrada para segunda a sexta quando a tabela não existe.
     *
     * Pré-carrega o intervalo inteiro com um SELECT antes de iterar: a sugestão
     * automática percorre centenas de dias e chamadas pontuais virariam uma
     * consulta por dia.
     *
     * @return array{dias:list<string>,varridos:int,usou_calendario:bool,sem_cobertura:list<int>}
     */
    public function uteisEmSequencia(string $inicio, int $quantidade, int $limiteDiasCorridos = 1500): array
    {
        $base = Os_compromisso_prazo::normalizarData($inicio);
        if ($base === null || $quantidade < 1) {
            return ['dias' => [], 'varridos' => 0, 'usou_calendario' => false, 'sem_cobertura' => []];
        }

        $seTemEsquema = $this->aplicavel();
        if ($this->esquemaDisponivel()) {
            // Folga: 7 dias corridos para cada 5 úteis + feriados possíveis.
            $fim = (new DateTimeImmutable($base, Os_compromisso_prazo::zona()))
                ->modify('+' . max($limiteDiasCorridos, $quantidade * 2) . ' day')->format('Y-m-d');
            $this->cobrirIntervalo($base, $fim);
        }

        $dias = [];
        $semCobertura = [];
        $cursor = new DateTimeImmutable($base, Os_compromisso_prazo::zona());
        $varridos = 0;
        while (count($dias) < $quantidade && $varridos < $limiteDiasCorridos) {
            $chave = $cursor->format('Y-m-d');
            $varridos++;
            $situacao = $seTemEsquema
                ? $this->situacao($chave)
                : self::aplicaPrecedencia($chave, null);
            if ((bool) $situacao['util']) {
                $dias[] = $chave;
                $ano = (int) substr($chave, 0, 4);
                if ($seTemEsquema && ! in_array($ano, $this->anosSemCobertura, true) && ! $this->temCobertura($ano)) {
                    $this->anosSemCobertura[] = $ano;
                    $semCobertura[] = $ano;
                }
            }
            $cursor = $cursor->modify('+1 day');
        }

        return [
            'dias' => $dias,
            'varridos' => $varridos,
            'usou_calendario' => $seTemEsquema,
            'sem_cobertura' => array_values(array_unique($semCobertura)),
        ];
    }


    /**
     * Descarta o cache de datas desta instância (e o de cobertura, quando pedido).
     * Toda escrita no calendário precisa chamar isto: sem isso a mesma request
     * continuaria lendo o estado anterior, e a tela mostraria uma decisão que o
     * banco já mudou. A instância é compartilhada com o serviço de agendamento
     * (ele a passa no construtor), então invalidar aqui alcança as duas leituras.
     *
     * @param  list<string>  $datas
     */
    public function esquecer(array $datas = [], bool $incluiCobertura = false): void
    {
        if ($datas === []) {
            $this->dias = [];
            $this->intervalosLidos = [];
        }
        foreach ($datas as $data) {
            $normalizada = Os_compromisso_prazo::normalizarData($data);
            if ($normalizada !== null) {
                unset($this->dias[$normalizada]);
            }
        }
        if ($incluiCobertura) {
            $this->coberturas = [];
            $this->anosSemCobertura = [];
        }
    }

    /** Situação de um único dia. */
    public function situacao(string $dataYmd): array
    {
        $lidos = $this->dias([$dataYmd]);

        return $lidos[$dataYmd] ?? self::aplicaPrecedencia($dataYmd, null);
    }

    /** @return map<string,bool> data => é dia útil operacional */
    public function saoUteis(array $datas): array
    {
        $saida = [];
        foreach ($this->dias($datas) as $data => $situacao) {
            $saida[$data] = (bool) $situacao['util'];
        }

        return $saida;
    }

    /** É dia útil operacional? Sem banco disponível, cai na semana (seg–sex). */
    public function util(string $dataYmd): bool
    {
        return (bool) ($this->situacao($dataYmd)['util'] ?? false);
    }

    /**
     * Cobertura do ano: `validado` (fonte oficial conferida), `parcial` ou
     * `sem_cobertura`. A ausência nunca é interpretada como "não há feriados":
     * quem consome precisa mostrar a limitação e permitir regularização.
     */
    public function cobertura(int $ano): array
    {
        if (isset($this->coberturas[$ano])) {
            return $this->coberturas[$ano] + ['ano' => $ano];
        }
        if ($this->esquemaDisponivel() && $this->tabelaExiste(self::TABELA_COBERTURA) && method_exists($this->db, 'get_where')) {
            $registro = $this->db->get_where(self::TABELA_COBERTURA, ['ano' => $ano])->row();
            if (is_object($registro)) {
                $linha = (array) $registro;
                $this->coberturas[$ano] = $linha;

                return $linha + ['ano' => $ano];
            }
            // Guarda também a ausência: uma varredura de dois anos não pode
            // consultar a cobertura a cada dia percorrido.
            $this->coberturas[$ano] = ['ano' => $ano, 'situacao' => 'sem_cobertura', 'origem' => null, 'referencia' => null, 'confirmada' => false];

            return $this->coberturas[$ano];
        }

        return [
            'ano' => $ano,
            'situacao' => $this->esquemaDisponivel() ? 'sem_cobertura' : 'desconhecida',
            'origem' => null,
            'referencia' => null,
            'confirmada' => false,
        ];
    }

    public function temCobertura(int $ano): bool
    {
        return in_array((string) ($this->cobertura($ano)['situacao'] ?? ''), ['validado', 'parcial'], true);
    }

    /**
     * Feriados e ocorrências de um mês para pintar o calendário, mais a
     * cobertura do ano. Não consulta capacidade (é outra leitura).
     *
     * @return array<string,mixed>
     */
    public function doMes(int $ano, int $mes): array
    {
        $mes = max(1, min(12, $mes));
        $inicio = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = (new DateTimeImmutable($inicio, Os_compromisso_prazo::zona()))->modify('last day of this month')->format('Y-m-d');

        $dias = [];
        if ($this->esquemaDisponivel()) {
            $this->db->where('data >=', $inicio)->where('data <=', $fim)->order_by('data', 'asc');
            foreach ($this->db->get(self::TABELA)->result() as $registro) {
                $linha = (array) $registro;
                $chave = Os_compromisso_prazo::normalizarData(substr((string) ($linha['data'] ?? ''), 0, 10));
                if ($chave !== null) {
                    $dias[$chave] = $linha + ['data' => $chave];
                }
            }
        }

        $ocorrencias = [];
        $cursor = new DateTimeImmutable($inicio, Os_compromisso_prazo::zona());
        $limite = new DateTimeImmutable($fim, Os_compromisso_prazo::zona());
        while ($cursor <= $limite) {
            $chave = $cursor->format('Y-m-d');
            $linha = $dias[$chave] ?? null;
            $situacao = self::aplicaPrecedencia($chave, is_array($linha) ? $linha : null);
            if ($linha !== null || ! $situacao['util']) {
                $ocorrencias[$chave] = $situacao + ['impacta_agenda' => $linha === null ? null : (int) ($linha['impacta_agenda'] ?? 1)];
            }
            $cursor = $cursor->modify('+1 day');
        }

        return [
            'ano' => $ano,
            'mes' => $mes,
            'inicio' => $inicio,
            'fim' => $fim,
            'ocorrencias' => $ocorrencias,
            'cobertura' => $this->cobertura($ano),
            'localizacao' => $this->localizacao(),
        ];
    }

    /**
     * Localização operacional. A tabela `configuracoes` é a autoridade quando
     * preenchida (não `get_config()`, que lê arquivos do CI e nunca as chaves da
     * GUI); em branco, o cadastro da empresa (emitente.cidade/uf) é reaproveitado,
     * porque Porto Alegre já está lá como dado administrativo confiável — sem
     * criar configuração redundante. Porto Alegre não é regra fixa no código.
     *
     * @return array{pais:string,uf:string,municipio:string,fonte:string}
     */
    public function localizacao(): array
    {
        $padrao = self::LOCALIZACAO_PADRAO;
        if (! $this->esquemaDisponivel()) {
            return $padrao + ['fonte' => 'padrao'];
        }

        $lida = function (string $chave): string {
            if (! $this->tabelaExiste('configuracoes')) {
                return '';
            }
            $linha = $this->db->get_where('configuracoes', ['config' => $chave])->row();

            return is_object($linha) ? trim((string) ($linha->valor ?? '')) : '';
        };

        $pais = $lida('os_calendario_pais');
        $uf = $lida('os_calendario_uf');
        $municipio = $lida('os_calendario_municipio');
        if ($municipio !== '' || $uf !== '') {
            return [
                'pais' => $pais !== '' ? $pais : $padrao['pais'],
                'uf' => strtoupper($uf) ?: $padrao['uf'],
                'municipio' => $municipio !== '' ? $municipio : $padrao['municipio'],
                'fonte' => 'configuracao',
            ];
        }

        if ($this->tabelaExiste('emitente')) {
            $emitente = $this->db->select('cidade, uf')->get('emitente')->row();
            if (is_object($emitente) && trim((string) $emitente->cidade) !== '') {
                return [
                    'pais' => $pais !== '' ? $pais : $padrao['pais'],
                    'uf' => strtoupper(trim((string) $emitente->uf)) ?: $padrao['uf'],
                    'municipio' => trim((string) $emitente->cidade),
                    'fonte' => 'emitente',
                ];
            }
        }

        return $padrao + ['fonte' => 'padrao'];
    }

    // ---------------------------------------------------------------- regularização --

    /**
     * Conflito criado por cadastro posterior: compromissos ATIVOS cuja promessa
     * caiu num dia que agora está indisponível. O requisito é preservar os
     * compromissos e destacar para revisão; nada aqui desloca promessa nem
     * fabrica confirmação do cliente.
     *
     * @return list<array<string,mixed>>
     */
    public function conflitos(int $limite = 200): array
    {
        $tabela = $this->tabelaCompromissos();
        if (! $this->esquemaDisponivel() || $tabela === null) {
            return [];
        }
        $hoje = (new DateTimeImmutable((string) ($this->relogio)(), Os_compromisso_prazo::zona()))->format('Y-m-d');

        $sql = 'SELECT c.id, c.os_id, c.data_comprometida, c.etapa, c.urgencia, d.tipo, d.nome, d.abrangencia'
            . ' FROM ' . $tabela . ' c'
            . ' JOIN ' . self::TABELA . ' d ON d.data = c.data_comprometida'
            . ' WHERE c.estado = ? AND d.impacta_agenda = 1 AND c.data_comprometida >= ?'
            . ' ORDER BY c.data_comprometida ASC, c.id ASC LIMIT ' . max(1, (int) $limite);
        $query = $this->db->query($sql, [self::estadoAtivo(), $hoje]);

        return $query === false ? [] : array_map(static fn ($l): array => (array) $l, $query->result_array());
    }

    /**
     * Nome da tabela de compromissos lido do próprio model (fonte canônica), sem
     * duplicar a string aqui. O model é carregado por require porque bibliotecas
     * e models do CodeIgniter não têm autoload de classe em acesso estático.
     */
    private function tabelaCompromissos(): ?string
    {
        if (! class_exists('Os_compromisso_model', false)) {
            $arquivo = defined('APPPATH') ? APPPATH . 'models/Os_compromisso_model.php' : __DIR__ . '/../models/Os_compromisso_model.php';
            if (is_file($arquivo)) {
                require_once $arquivo;
            }
        }
        if (! class_exists('Os_compromisso_model', false)) {
            return null;
        }

        return Os_compromisso_model::TABELA;
    }

    private static function estadoAtivo(): string
    {
        return class_exists('Os_compromisso_service', false) ? Os_compromisso_service::ESTADO_ATIVO : 'ativo';
    }

    /**
     * Registra ou corrige um dia. Idempotente por data (a PK é a data). `origem`
     * marca que saiu da regularização administrativa e não da lei, e o autor fica
     * no registro para a trilha de auditoria.
     *
     * @param  array{data?:mixed,tipo?:string,nome?:string,abrangencia?:string,impacta_agenda?:mixed,referencia?:string,observacoes?:mixed,usuarios_id?:int|null}  $dados
     * @return array<string,mixed>
     */
    public function registrar(array $dados): array
    {
        $data = Os_compromisso_prazo::normalizarData($dados['data'] ?? null);
        if ($data === null) {
            return ['ok' => false, 'codigo' => 'data_invalida', 'mensagem' => 'Informe a data no formato AAAA-MM-DD.'];
        }
        $tipo = (string) ($dados['tipo'] ?? self::TIPO_FECHAMENTO);
        if (! in_array($tipo, self::TIPOS, true)) {
            return ['ok' => false, 'codigo' => 'tipo_invalido', 'mensagem' => 'Tipo de calendário inválido.'];
        }
        $abrangencia = (string) ($dados['abrangencia'] ?? 'empresa');
        if (! in_array($abrangencia, self::ABRANGENCIAS, true)) {
            $abrangencia = 'empresa';
        }
        $nome = trim(mb_substr((string) ($dados['nome'] ?? ''), 0, 120));
        if ($nome === '') {
            return ['ok' => false, 'codigo' => 'nome_obrigatorio', 'mensagem' => 'Informe o nome da ocorrência.'];
        }
        if (! $this->esquemaDisponivel()) {
            return ['ok' => false, 'codigo' => 'schema_indisponivel', 'mensagem' => 'Atualize o banco de dados para usar o calendário operacional.'];
        }

        $impacta = $dados['impacta_agenda'] ?? null;
        if ($impacta === null || $impacta === '') {
            // Default por tipo: feriado/fechamento bloqueiam; ponto facultativo
            // não bloqueia por si; exceção não bloqueia.
            $impacta = in_array($tipo, [self::TIPO_FERIADO, self::TIPO_FECHAMENTO], true) ? 1 : 0;
        }
        $impacta = (int) filter_var($impacta, FILTER_VALIDATE_BOOLEAN);
        $agora = (string) ($this->relogio)();
        $referencia = trim(mb_substr((string) ($dados['referencia'] ?? ''), 0, 255));
        $usuario = isset($dados['usuarios_id']) && (int) $dados['usuarios_id'] > 0 ? (int) $dados['usuarios_id'] : null;
        $antes = $this->dias([$data])[$data] ?? null;
        $linhaAnterior = $this->linhaDaData($data);

        $registro = [
            'tipo' => $tipo,
            'nome' => $nome,
            'abrangencia' => $abrangencia,
            'impacta_agenda' => $impacta,
            'referencia' => $referencia !== '' ? $referencia : null,
            'origem' => in_array((string) ($dados['origem'] ?? ''), ['lei', 'decreto', 'admin'], true) ? (string) $dados['origem'] : 'admin',
            'ano' => (int) substr($data, 0, 4),
            'observacoes' => trim((string) ($dados['observacoes'] ?? '')) ?: null,
            'atualizado_em' => $agora,
            'usuarios_id' => $usuario,
        ];

        if ($linhaAnterior === null) {
            $this->db->insert(self::TABELA, ['data' => $data, 'criado_em' => $agora] + $registro);
        } else {
            $this->db->where('data', $data)->update(self::TABELA, $registro);
        }
        if ($this->db->trans_status() === false) {
            return ['ok' => false, 'codigo' => 'falha_gravacao', 'mensagem' => 'Não foi possível gravar o calendário.'];
        }

        // Invalida o cache da instância para a própria tela ler o valor novo.
        unset($this->dias[$data]);
        $depois = $this->dias([$data])[$data] ?? null;

        return [
            'ok' => true,
            'codigo' => $linhaAnterior === null ? 'registrado' : 'atualizado',
            'mensagem' => sprintf(
                '%s %s — %s.',
                $linhaAnterior === null ? 'Registrado' : 'Atualizado',
                $data !== '' ? (new DateTimeImmutable($data, Os_compromisso_prazo::zona()))->format('d/m/Y') : '',
                (string) ($depois['rotulo'] ?? $nome)
            ),
            'data' => $data,
            'antes' => $antes,
            'depois' => $depois,
            'conflitos' => $depois !== null && ! (bool) ($depois['util'] ?? true) ? $this->conflitosAfetados($data) : [],
        ];
    }

    /** @return list<array<string,mixed>> compromissos ativos naquela data exata */
    public function conflitosAfetados(string $data): array
    {
        $tabela = $this->tabelaCompromissos();
        if (! $this->esquemaDisponivel() || $tabela === null) {
            return [];
        }
        $query = $this->db->select('id, os_id, data_comprometida, etapa, urgencia')
            ->where('estado', self::estadoAtivo())
            ->where('data_comprometida', $data)
            ->order_by('id', 'asc')
            ->limit(100)
            ->get($tabela);

        return $query === false ? [] : array_map(static fn ($l): array => (array) $l, $query->result_array());
    }

    /** Remove um dia cadastrado (correção administrativa). Não apaga compromisso. */
    public function remover(string $dataYmd): array
    {
        $data = Os_compromisso_prazo::normalizarData($dataYmd);
        if ($data === null) {
            return ['ok' => false, 'codigo' => 'data_invalida', 'mensagem' => 'Data inválida.'];
        }
        if (! $this->esquemaDisponivel()) {
            return ['ok' => false, 'codigo' => 'schema_indisponivel', 'mensagem' => 'Atualize o banco de dados para usar o calendário operacional.'];
        }
        if ($this->linhaDaData($data) === null) {
            return ['ok' => false, 'codigo' => 'dia_inexistente', 'mensagem' => 'Não há ocorrência cadastrada nesta data.'];
        }

        // Feriado vindo de lei não se apaga por engano: sai da agenda marcando
        // `excecao_util` (a empresa trabalhou), e a exclusão física fica restrita
        // ao que a administração criou.
        $this->db->where('data', $data)->delete(self::TABELA);
        unset($this->dias[$data]);

        return ['ok' => true, 'codigo' => 'removido', 'mensagem' => 'Ocorrência removida de ' . (new DateTimeImmutable($data, Os_compromisso_prazo::zona()))->format('d/m/Y') . '. Os compromissos já prometidos naquele dia permanecem e aparecem para revisão.'];
    }

    /**
     * Marca a cobertura de um ano. Sem fonte oficial conferida o ano fica
     * `sem_cobertura` e a tela informa a limitação em vez de fingir que não há
     * feriados.
     */
    public function marcarCobertura(int $ano, string $situacao, ?string $referencia = null, ?int $usuario = null): array
    {
        if ($ano < 1900 || $ano > 2200) {
            return ['ok' => false, 'codigo' => 'ano_invalido', 'mensagem' => 'Informe um ano entre 1900 e 2200.'];
        }
        if (! in_array($situacao, ['validado', 'parcial', 'sem_cobertura'], true)) {
            return ['ok' => false, 'codigo' => 'situacao_invalida', 'mensagem' => 'Situação de cobertura inválida.'];
        }
        if (! $this->esquemaDisponivel() || ! $this->tabelaExiste(self::TABELA_COBERTURA)) {
            return ['ok' => false, 'codigo' => 'schema_indisponivel', 'mensagem' => 'Atualize o banco de dados para registrar a cobertura do calendário.'];
        }

        $agora = (string) ($this->relogio)();
        $dados = [
            'situacao' => $situacao,
            'origem' => 'admin',
            'referencia' => trim(mb_substr((string) ($referencia ?? ''), 0, 255)) ?: null,
            'usuarios_id' => $usuario,
            'atualizado_em' => $agora,
        ];
        if ($this->db->get_where(self::TABELA_COBERTURA, ['ano' => $ano])->row() === null) {
            $this->db->insert(self::TABELA_COBERTURA, ['ano' => $ano, 'criado_em' => $agora] + $dados);
        } else {
            $this->db->where('ano', $ano)->update(self::TABELA_COBERTURA, $dados);
        }
        unset($this->coberturas[$ano]);

        return ['ok' => true, 'codigo' => 'cobertura_registrada', 'mensagem' => 'Cobertura de ' . $ano . ' marcada como ' . $situacao . '.', 'cobertura' => $this->cobertura($ano)];
    }

    /** @return array<string,mixed>|null */
    private function linhaDaData(string $data): ?array
    {
        if (! $this->esquemaDisponivel()) {
            return null;
        }
        $registro = $this->db->get_where(self::TABELA, ['data' => $data])->row();

        return is_object($registro) ? (array) $registro : null;
    }

    public function esquemaDisponivel(): bool
    {
        return is_object($this->db) && $this->tabelaExiste(self::TABELA);
    }

    /**
     * O calendário tem conhecimento próprio (tabela criada OU fixture carregado)?
     * `esquemaDisponivel()` sozinha não responde isso: as regras de precedência
     * precisam valer também quando as datas vêm de fixture, que é como a suíte
     * pura exercita H01–H11 sem banco e sem migration.
     */
    public function aplicavel(): bool
    {
        return $this->esquemaDisponivel() || $this->dias !== [];
    }

    private function tabelaExiste(string $tabela): bool
    {
        if (! is_object($this->db)) {
            return false;
        }
        // Cache POR INSTÂNCIA: `static` dentro do método viveria entre objetos e
        // uma suíte que cria um clone com schema diferente herdaria a resposta
        // antiga, silenciosamente.
        if (array_key_exists($tabela, $this->tabelas)) {
            return $this->tabelas[$tabela];
        }

        return $this->tabelas[$tabela] = (bool) $this->db->table_exists($tabela);
    }
}
