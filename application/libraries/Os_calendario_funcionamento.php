<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Camada administrativa do calendário operacional inteligente.
 *
 * Este é o ponto onde as DUAS informações distintas se encontram sem se
 * estragar:
 *
 *   1. CLASSIFICAÇÃO OFICIAL do dia (feriado nacional/estadual/municipal, ponto
 *      facultativo, fechamento, exceção) — vem do motor local semeado em fonte
 *      oficial ou de uma importação de provedor, e vive em `tipo`, `abrangencia`
 *      e `referencia` de `os_calendario_dias`.
 *
 *   2. DECISÃO OPERACIONAL da empresa (ABERTO / FECHADO e capacidade do dia) —
 *      vive em `funcionamento` e `capacidade`, é do proprietário, e manda na
 *      agenda.
 *
 * Exemplo pedido pelo requisito: 21/04 Tiradentes é feriado nacional
 * (`tipo=feriado_legal`, `abrangencia=nacional`, referência legal preservada) e a
 * oficina decide trabalhar (`funcionamento=aberto`). Importar de novo NÃO apaga a
 * decisão; registrar o feriado NÃO fecha a empresa por conta própria.
 *
 * A precedência efetiva de um dia passa por `aplicaPrecedencia()` do
 * Os_calendario_operacional, que recebeu a decisão administrativa como primeiro
 * filtro. Esta classe não reimplementa regra de dia útil: ela escreve o fato e o
 * calendário o lê.
 *
 * Regras duras desta camada:
 *   - Importação é IDEMPOTENTE e NUNCA toca `funcionamento`, `capacidade`,
 *     `revisado_em`, `revisado_por` nem `observacoes` de uma linha existente.
 *   - Um dia fechado não tem capacidade: `capacidade` só vale com
 *     `funcionamento=aberto` (ou sem decisão, em dia útil).
 *   - Reduzir capacidade/fechar um dia com reservas NÃO desloca nada: os
 *     compromissos afetados são devolvidos para o operador renegociar.
 *   - Nenhuma chamada externa acontece aqui no caminho da reserva de OS.
 */
class Os_calendario_funcionamento
{
    public const ABERTO = 'aberto';

    public const FECHADO = 'fechado';

    public const SITUACOES = [self::ABERTO, self::FECHADO];

    /** Tabela de origem bruta por provedor. */
    public const TABELA_FONTES = 'os_calendario_fontes';

    public const TABELA_IMPORTACOES = 'os_calendario_importacoes';

    public const CHAVE_PROVEDOR = 'os_calendario_provedor';

    public const CHAVE_ALTERNATIVO = 'os_calendario_provedor_alternativo';

    public const CHAVE_AUTOMATICA = 'os_calendario_importacao_automatica';

    public const CHAVE_IBGE = 'os_calendario_ibge_municipio';

    /** Fuso operacional do calendário/OS; default America/Sao_Paulo. */
    public const CHAVE_FUSO = 'os_calendario_fuso';

    /** @var object|null CI_DB_query_builder */
    private $db;

    /** @var Os_calendario_operacional|null */
    private $calendario = null;

    /** @var Os_calendario_provedores|null */
    private $provedores = null;

    /** @var callable(): string */
    private $relogio;

    /** @var array<string,mixed>|null cache de configuração lida uma vez */
    private ?array $config = null;

    /** @var array<string,mixed>|null localização efetiva da última operação (motor local) */
    private ?array $localizacaoAtual = null;

    /** @var array<string,bool> existência de tabela por instância */
    private array $tabelas = [];

    /** @var bool */
    private $temColunasNovas = false;

    /** @param array{db?:mixed,calendario?:object,provedores?:object,relogio?:callable,config?:array<string,mixed>}|null $opcoes */
    public function __construct($opcoes = null)
    {
        // CI3 não faz autoload de library em acesso estático: `Os_calendario_*::X`
        // numa classe ainda não carregada estoura em runtime, não em `php -l`.
        foreach (['Os_compromisso_prazo', 'Os_calendario_operacional', 'Os_calendario_provedores'] as $classe) {
            if (! class_exists($classe, false)) {
                $arquivo = defined('APPPATH') ? APPPATH . 'libraries/' . $classe . '.php' : __DIR__ . '/' . $classe . '.php';
                if (is_file($arquivo)) {
                    require_once $arquivo;
                }
            }
        }

        $opcoes = is_array($opcoes) ? $opcoes : [];
        $ci = function_exists('get_instance') ? get_instance() : null;
        $this->db = $opcoes['db'] ?? (is_object($ci) && isset($ci->db) ? $ci->db : null);
        $this->relogio = $opcoes['relogio'] ?? static fn (): string => (new DateTimeImmutable('now', Os_compromisso_prazo::zona()))->format('Y-m-d H:i:s');

        if (isset($opcoes['calendario']) && is_object($opcoes['calendario'])) {
            $this->calendario = $opcoes['calendario'];
        }
        if (isset($opcoes['provedores']) && is_object($opcoes['provedores'])) {
            $this->provedores = $opcoes['provedores'];
        }
        if (isset($opcoes['config']) && is_array($opcoes['config'])) {
            $this->config = $opcoes['config'];
        }
    }

    // ------------------------------------------------------------- capacidade --

    /**
     * Capacidade EFETIVA de um dia: a excepcional quando definida e o dia estiver
     * aberto, senão a padrão configurada. Nunca altera o global; nunca devolve um
     * número inventado quando a configuração está ausente ou inválida.
     *
     * @return array{capacidade:int, origem:string, valida:bool, erro:?string, padrao:?int, excepcional:?int}
     */
    public function capacidadeDoDia(?array $linha, ?int $padrao = null, bool $padraoValida = true): array
    {
        if ($padrao === null) {
            $padrao = $this->capacidadePadrao();
            $padraoValida = $padrao !== null;
        }
        $excepcional = $linha === null ? null : $this->intColuna($linha, 'capacidade');

        // Dia fechado não tem capacidade normal, mesmo com excepcional preenchida
        // por engano: a exceção de urgência continua passando pelo serviço.
        if ($this->estaFechado($linha)) {
            return [
                'capacidade' => 0, 'origem' => 'fechado', 'valida' => $padraoValida,
                'erro' => $padraoValida ? null : 'Capacidade diária padrão ausente ou inválida.',
                'padrao' => $padrao, 'excepcional' => $excepcional,
            ];
        }
        if ($excepcional !== null && $excepcional >= 1) {
            return [
                'capacidade' => $excepcional, 'origem' => 'excepcional', 'valida' => true,
                'erro' => null, 'padrao' => $padrao, 'excepcional' => $excepcional,
            ];
        }

        return [
            'capacidade' => $padrao ?? 0, 'origem' => $padraoValida ? 'padrao' : 'indefinida',
            'valida' => $padraoValida, 'erro' => $padraoValida ? null : 'Capacidade diária padrão ausente ou inválida; revise Configurações > Ordens de serviço.',
            'padrao' => $padrao, 'excepcional' => $excepcional,
        ];
    }

    /** Capacidade padrão global (`os_capacidade_diaria`). Null quando ausente/inválida. */
    public function capacidadePadrao(): ?int
    {
        $valor = trim((string) ($this->conf('os_capacidade_diaria') ?? ''));
        if (preg_match('/^\d+$/', $valor) !== 1 || (int) $valor < 1) {
            return null;
        }

        return (int) $valor;
    }

    /** A linha do dia está FECHADA por decisão administrativa? Sem coluna nova, não. */
    public function estaFechado(?array $linha): bool
    {
        return $linha !== null && $this->temColunasNovas() && (string) ($linha['funcionamento'] ?? '') === self::FECHADO;
    }

    /** A linha do dia está ABERTA por decisão administrativa? */
    public function estaAberto(?array $linha): bool
    {
        return $linha !== null && $this->temColunasNovas() && (string) ($linha['funcionamento'] ?? '') === self::ABERTO;
    }

    /**
     * Condição operacional efetiva de um dia, para a grade e para as telas:
     * a decisão do proprietário quando existe, senão a regra conservadora do
     * tipo (feriado legal/fechamento = fechado; ponto facultativo e dia comum =
     * aberto nos dias úteis, fechado no fim de semana).
     *
     * @return array{condicao:string,origem:string,rotulo:string}
     */
    public function condicao(?array $linha, array $situacao): array
    {
        $decidida = $this->temColunasNovas() ? (string) ($linha['funcionamento'] ?? '') : '';
        if (in_array($decidida, self::SITUACOES, true)) {
            return [
                'condicao' => $decidida,
                'origem' => 'decisao',
                'rotulo' => $decidida === self::ABERTO ? 'Aberto' : 'Fechado',
            ];
        }

        $util = (bool) ($situacao['util'] ?? false);
        $motivo = (string) ($situacao['motivo'] ?? '');
        if (! $util && in_array($motivo, ['feriado', 'fechamento', 'folga_declarada'], true)) {
            return ['condicao' => self::FECHADO, 'origem' => 'padrao_conservador', 'rotulo' => 'Fechado (padrão do tipo)'];
        }
        if ($util) {
            return ['condicao' => self::ABERTO, 'origem' => 'padrao_conservador', 'rotulo' => 'Aberto (padrão do dia útil)'];
        }

        return ['condicao' => self::FECHADO, 'origem' => 'padrao_conservador', 'rotulo' => 'Fechado (fim de semana)'];
    }

    /** A linha já foi revisada por alguém? (para não pedir confirmação repetida) */
    public function revisada(?array $linha): bool
    {
        return $linha !== null && $this->temColunasNovas() && trim((string) ($linha['revisado_em'] ?? '')) !== '';
    }

    /**
     * Grade ANUAL: cada data especial do ano com classificação oficial +
     * condição operacional + capacidade excepcional, mais os fins de semana e a
     * indicação do que ainda não foi revisado. Uma consulta por tabela, sem N+1.
     *
     * @return array{ano:int,localizacao:array<string,mixed>,cobertura:array<string,mixed>,
     *   capacidade_padrao:?int,datas:list<array<string,mixed>>,revisadas:int,pendentes:int,
     *   sabados_domingos:int,integridade:list<string>}
     */
    public function gradeAno(int $ano, int $limite = 400): array
    {
        $calendario = $this->calendario();
        $inicio = sprintf('%04d-01-01', $ano);
        $fim = sprintf('%04d-12-31', $ano);
        $datas = [];
        $linhas = [];

        if ($calendario !== null && $calendario->esquemaDisponivel()) {
            $this->db->where('data >=', $inicio)->where('data <=', $fim)->order_by('data', 'asc');
            foreach ($this->db->get(Os_calendario_operacional::TABELA, max(1, $limite))->result() as $registro) {
                $linha = (array) $registro;
                $chave = Os_compromisso_prazo::normalizarData(substr((string) ($linha['data'] ?? ''), 0, 10));
                if ($chave !== null) {
                    $linhas[$chave] = $linha + ['data' => $chave];
                }
            }
        }

        $capacidade = $this->capacidadePadrao();
        $cursor = new DateTimeImmutable($inicio, Os_compromisso_prazo::zona());
        $limiteData = new DateTimeImmutable($fim, Os_compromisso_prazo::zona());
        $revisadas = 0;
        $pendentes = 0;
        $fimDeSemana = 0;
        while ($cursor <= $limiteData) {
            $chave = $cursor->format('Y-m-d');
            $linha = $linhas[$chave] ?? null;
            $dia = (int) $cursor->format('N');
            $situacao = $calendario !== null
                ? Os_calendario_operacional::aplicaPrecedencia($chave, $linha)
                : ['util' => $dia <= 5, 'motivo' => $dia <= 5 ? 'util' : 'fim_de_semana', 'rotulo' => '', 'tipo' => null, 'abrangencia' => null, 'nome' => null];
            $condicao = $this->condicao($linha, $situacao);
            $cap = $this->capacidadeDoDia($linha, $capacidade, $capacidade !== null);

            $ehEspecial = $linha !== null;
            if ($ehEspecial) {
                if ($this->revisada($linha)) {
                    $revisadas++;
                } else {
                    $pendentes++;
                }
            }
            if ($dia >= 6) {
                $fimDeSemana++;
            }

            // A grade mostra datas especiais + fins de semana (que a regra já
            // aprovada trata como fechados para reserva normal). Exibir todos os
            // 365 dias só polui a tela; o dia comum herda a semana.
            if ($ehEspecial || $dia >= 6) {
                $datas[] = [
                    'data' => $chave,
                    'dia_semana' => (int) $dia,
                    'nome_dia' => [1 => 'segunda-feira', 2 => 'terça-feira', 3 => 'quarta-feira', 4 => 'quinta-feira', 5 => 'sexta-feira', 6 => 'sábado', 7 => 'domingo'][$dia],
                    'nome' => (string) ($linha['nome'] ?? ($dia >= 6 ? 'Fim de semana' : '')),
                    'tipo' => (string) ($linha['tipo'] ?? ($dia >= 6 ? 'fim_de_semana' : '')),
                    'classificacao' => Os_calendario_operacional::ROTULOS[(string) ($linha['tipo'] ?? '')] ?? ($dia >= 6 ? 'Sábado/domingo' : 'Dia comum'),
                    'abrangencia' => (string) ($linha['abrangencia'] ?? ($dia >= 6 ? 'empresa' : '')),
                    'referencia' => (string) ($linha['referencia'] ?? ''),
                    'fonte' => (string) ($linha['provedor'] ?? $linha['origem'] ?? 'motor_local'),
                    'importado_em' => (string) ($linha['importado_em'] ?? ''),
                    'condicao' => $condicao['condicao'],
                    'condicao_rotulo' => $condicao['rotulo'],
                    'condicao_origem' => $condicao['origem'],
                    'capacidade' => $cap['capacidade'],
                    'capacidade_origem' => $cap['origem'],
                    'capacidade_excepcional' => $cap['excepcional'],
                    'capacidade_padrao' => $capacidade,
                    'revisado' => $this->revisada($linha),
                    'revisado_em' => (string) ($linha['revisado_em'] ?? ''),
                    'especial' => $ehEspecial,
                    'util' => (bool) ($situacao['util'] ?? true),
                    'impacta_agenda' => $linha === null ? null : (int) ($linha['impacta_agenda'] ?? 1),
                ];
            }
            $cursor = $cursor->modify('+1 day');
        }

        return [
            'ano' => $ano,
            'localizacao' => $calendario !== null ? $calendario->localizacao() : Os_calendario_operacional::LOCALIZACAO_PADRAO,
            'cobertura' => $calendario !== null ? $calendario->cobertura($ano) : ['ano' => $ano, 'situacao' => 'desconhecida'],
            'capacidade_padrao' => $capacidade,
            'datas' => $datas,
            'revisadas' => $revisadas,
            'pendentes' => $pendentes,
            'sabados_domingos' => $fimDeSemana,
            'integridade' => $this->integridade($ano),
        ];
    }

    /**
     * Auditoria de integridade do calendário do ano: contradições que o operador
     * precisa enxergar, em vez de o sistema resolver calado.
     *
     * @return list<string>
     */
    public function integridade(int $ano): array
    {
        $avisos = [];
        if (! $this->temColunasNovas() || ! $this->esquemaDisponivel()) {
            return $avisos;
        }

        $linhas = $this->db->query('SELECT data, nome, tipo, funcionamento, capacidade, impacta_agenda FROM '
            . Os_calendario_operacional::TABELA . ' WHERE ano = ? ORDER BY data ASC', [$ano])->result_array() ?: [];
        foreach ($linhas as $linha) {
            $funcionamento = (string) ($linha['funcionamento'] ?? '');
            $capacidade = $this->intColuna($linha, 'capacidade');
            $data = $this->rotuloData((string) $linha['data']);
            if ($funcionamento === self::FECHADO && $capacidade !== null) {
                $avisos[] = $data . ' — ' . (string) $linha['nome'] . ': dia fechado com capacidade excepcional preenchida. A capacidade será ignorada enquanto estiver fechado.';
            }
            if ($capacidade !== null && $capacidade < 1) {
                $avisos[] = $data . ' — ' . (string) $linha['nome'] . ': capacidade excepcional precisa ser 1 ou mais; o dia voltou a usar a padrão.';
            }
            if ($funcionamento === self::ABERTO && (string) $linha['tipo'] === 'fechamento_extraordinario') {
                $avisos[] = $data . ' — ' . (string) $linha['nome'] . ': aberto por decisão, mas o registro diz fechamento. Confira qual dos dois vale.';
            }
        }

        return array_slice($avisos, 0, 30);
    }

    // ------------------------------------------------------------ gravação --

    /**
     * Grava a decisão operacional de uma data. NÃO mexe em `tipo`, `abrangencia`,
     * `referencia` nem `nome`: a classificação oficial sobrevive à decisão de
     * trabalhar no feriado. Data sem registro cria uma linha de exceção da
     * empresa (é assim que se abre um sábado ou se fecha um dia comum).
     *
     * @param  array{data?:mixed,funcionamento?:string,capacidade?:mixed,observacoes?:mixed,usuarios_id?:int|null,motivo?:string}  $entrada
     * @return array<string,mixed>
     */
    public function definirFuncionamento(array $entrada): array
    {
        $calendario = $this->calendario();
        if ($calendario === null || ! $this->esquemaDisponivel()) {
            return ['ok' => false, 'codigo' => 'schema_indisponivel', 'mensagem' => 'Atualize o banco de dados para usar o calendário inteligente.'];
        }
        // Sem as colunas do modelo híbrido a decisão não teria onde ser gravada:
        // falha explícita em vez de um UPDATE que o banco recusaria.
        if (! $this->temColunasNovas()) {
            return ['ok' => false, 'codigo' => 'schema_desatualizado', 'mensagem' => 'Atualize o banco de dados (Configurações > Atualizações) para registrar o funcionamento por dia.'];
        }
        $data = Os_compromisso_prazo::normalizarData($entrada['data'] ?? null);
        if ($data === null) {
            return ['ok' => false, 'codigo' => 'data_invalida', 'mensagem' => 'Informe a data no formato AAAA-MM-DD.'];
        }
        $condicao = strtolower(trim((string) ($entrada['funcionamento'] ?? '')));
        if (! in_array($condicao, self::SITUACOES, true)) {
            return ['ok' => false, 'codigo' => 'funcionamento_invalido', 'mensagem' => 'Escolha Aberto ou Fechado.'];
        }

        $linha = $this->linhaDaData($data);
        $capacidade = $this->normalizarCapacidade($entrada['capacidade'] ?? null, $condicao);
        if (is_string($capacidade)) {
            return ['ok' => false, 'codigo' => 'capacidade_invalida', 'mensagem' => $capacidade];
        }
        $agora = (string) ($this->relogio)();
        $usuario = isset($entrada['usuarios_id']) && (int) $entrada['usuarios_id'] > 0 ? (int) $entrada['usuarios_id'] : null;
        $motivo = trim(mb_substr((string) ($entrada['motivo'] ?? ''), 0, 255));
        $observacoes = trim(mb_substr((string) ($entrada['observacoes'] ?? ''), 0, 2000));

        $grava = [
            'funcionamento' => $condicao,
            'capacidade' => $capacidade,
            'revisado_em' => $agora,
            'revisado_por' => $usuario,
            'atualizado_em' => $agora,
        ];

        if ($linha === null) {
            // Sem registro oficial: a data existe só pela decisão da empresa.
            $fechado = $condicao === self::FECHADO;
            $grava += [
                'tipo' => $fechado ? Os_calendario_operacional::TIPO_FECHAMENTO : Os_calendario_operacional::TIPO_EXCECAO,
                'nome' => mb_substr($motivo !== '' ? $motivo : ($fechado ? 'Fechamento da empresa' : 'Dia de trabalho declarado'), 0, 120),
                'abrangencia' => 'empresa',
                // Aberto num dia oficial não bloqueia; fechado bloqueia a reserva
                // normal. A classificação oficial continua em `tipo`.
                'impacta_agenda' => $fechado ? 1 : 0,
                'referencia' => $motivo !== '' ? $motivo : null,
                'origem' => Os_calendario_provedores::ADMIN,
                'provedor' => Os_calendario_provedores::ADMIN,
                'ano' => (int) substr($data, 0, 4),
                'criado_em' => $agora,
                'observacoes' => $observacoes !== '' ? $observacoes : null,
            ];
            $this->db->insert(Os_calendario_operacional::TABELA, ['data' => $data] + $grava);
        } else {
            $atualizar = $grava;
            $atualizar['atualizado_em'] = $agora;
            if ($observacoes !== '') {
                $atualizar['observacoes'] = $observacoes;
            }
            // `impacta_agenda` acompanha a decisão operacional, porque é a coluna
            // que a reserva normal consulta. O tipo oficial NÃO muda: abrir
            // Tiradentes não deixa de ser feriado nacional.
            if ($this->temColuna('impacta_agenda')) {
                $atualizar['impacta_agenda'] = $condicao === self::FECHADO ? 1 : 0;
            }
            $this->db->where('data', $data)->update(Os_calendario_operacional::TABELA, $atualizar);
        }
        if ($this->db->trans_status() === false) {
            return ['ok' => false, 'codigo' => 'falha_gravacao', 'mensagem' => 'Não foi possível gravar a decisão do calendário.'];
        }

        $this->esquecer([$data]);
        $depois = $this->linhaDaData($data);
        $cap = $this->capacidadeDoDia($depois);

        return [
            'ok' => true,
            'codigo' => 'definido',
            'mensagem' => $this->rotuloData($data) . ' agora está ' . ($condicao === self::ABERTO ? 'aberto' : 'fechado')
                . ($condicao === self::ABERTO && $capacidade !== null ? ' com capacidade de ' . $capacidade . ' OS' : '') . '.',
            'data' => $data,
            'funcionamento' => $condicao,
            'capacidade' => $cap['capacidade'],
            'capacidade_origem' => $cap['origem'],
            'classificacao' => Os_calendario_operacional::ROTULOS[(string) ($depois['tipo'] ?? '')] ?? (string) ($depois['tipo'] ?? ''),
            'conflitos' => $condicao === self::FECHADO ? $this->compromissosDaData($data) : [],
            'reducao' => $capacidade !== null ? $this->ocupacaoAcimaDaCapacidade($data, $capacidade) : [],
        ];
    }

    /**
     * Remove a decisão operacional de uma data (volta a herdar a regra do tipo)
     * sem apagar o feriado oficial. É o "desfazer" do proprietário.
     */
    public function limparFuncionamento(string $dataYmd): array
    {
        $data = Os_compromisso_prazo::normalizarData($dataYmd);
        if ($data === null || ! $this->esquemaDisponivel()) {
            return ['ok' => false, 'codigo' => 'data_invalida', 'mensagem' => 'Data inválida.'];
        }
        $linha = $this->linhaDaData($data);
        if ($linha === null) {
            return ['ok' => false, 'codigo' => 'dia_inexistente', 'mensagem' => 'Não há ocorrência cadastrada nesta data.'];
        }
        // Linha criada só pela decisão da empresa (sem classificação oficial) sai
        // inteira; linha de lei continua existindo sem decisão administrativa.
        $criadaPelaEmpresa = (string) ($linha['origem'] ?? '') === Os_calendario_provedores::ADMIN
            && (string) ($linha['abrangencia'] ?? '') === 'empresa';
        if ($criadaPelaEmpresa) {
            $this->db->where('data', $data)->delete(Os_calendario_operacional::TABELA);
        } else {
            // Ao desfazer a decisão, o flag volta a ser o DERIVADO do tipo oficial:
            // sem isso um feriado que foi aberto ficaria liberado para sempre
            // (impacta_agenda=0 persistido pela decisão desfeita).
            $tipo = (string) ($linha['tipo'] ?? '');
            $this->db->where('data', $data)->update(Os_calendario_operacional::TABELA, [
                'funcionamento' => null, 'capacidade' => null, 'revisado_em' => null, 'revisado_por' => null,
                'impacta_agenda' => in_array($tipo, [Os_calendario_operacional::TIPO_FERIADO, Os_calendario_operacional::TIPO_FECHAMENTO], true) ? 1 : 0,
                'atualizado_em' => (string) ($this->relogio)(),
            ]);
        }
        if ($this->db->trans_status() === false) {
            return ['ok' => false, 'codigo' => 'falha_gravacao', 'mensagem' => 'Não foi possível desfazer a decisão.'];
        }
        $this->esquecer([$data]);

        return ['ok' => true, 'codigo' => 'limpo', 'mensagem' => $this->rotuloData($data) . ' voltou a seguir a regra do tipo de dia.', 'apagada' => $criadaPelaEmpresa];
    }

    // ------------------------------------------------------------ importação --

    /**
     * Importa os feriados de um ano. Nunca depende de rede no caminho da reserva:
     * isto é acionado pela tela de Provedores ou pelo motor de manutenção.
     *
     * Estratégia pedida pelo requisito, nesta ordem:
     *   1. provedor principal; 2. validar abrangência e resposta; 3. completar com
     *   a alternativa quando a cobertura for insuficiente; 4. confrontar com as
     *   regras locais (o que a lei federal diz manda sobre a classificação);
     *   5. persistir; 6. devolver para revisão administrativa.
     *
     * Preservação: `INSERT` só entra em data nova; em data existente são
     * atualizados SOMENTE os campos de classificação/procedência, nunca
     * `funcionamento`, `capacidade`, `revisado_*` nem `observacoes`.
     *
     * @return array<string,mixed>
     */
    public function importar(int $ano, array $opcoes = []): array
    {
        if (! $this->esquemaDisponivel()) {
            return ['ok' => false, 'codigo' => 'schema_indisponivel', 'mensagem' => 'Atualize o banco de dados antes de importar feriados.'];
        }
        if ($ano < 1900 || $ano > 2199) {
            return ['ok' => false, 'codigo' => 'ano_invalido', 'mensagem' => 'Informe um ano entre 1900 e 2199.'];
        }

        $calendario = $this->calendario();
        $local = $calendario !== null ? $calendario->localizacao() : Os_calendario_operacional::LOCALIZACAO_PADRAO;
        $this->localizacaoAtual = $local;
        $principal = (string) ($opcoes['provedor'] ?? $this->conf(self::CHAVE_PROVEDOR) ?? 'brasilapi');
        $alternativo = (string) ($opcoes['alternativo'] ?? $this->conf(self::CHAVE_ALTERNATIVO) ?? '');
        $forcarLocal = ! empty($opcoes['somente_motor_local']) || in_array($principal, ['', Os_calendario_provedores::MOTOR_LOCAL, 'local'], true);
        $endpoint = trim((string) ($this->conf('os_calendario_endpoint_' . $principal) ?? ''));
        if ($endpoint !== '') {
            $local['endpoint'] = $endpoint;
        } else {
            unset($local['endpoint']);
        }
        $local = $local + $this->credenciaisDoProvedor($principal);

        $coletados = [];
        $historico = [];
        $defeitoPrincipal = null;

        if ($forcarLocal) {
            $coletados[] = $this->feriadosLocais($ano, $local);
            $historico[] = Os_calendario_provedores::MOTOR_LOCAL . ':ok';
        } else {
            $consultaPrincipal = $local;
            $consultaPrincipal['chave'] = (string) ($this->credenciaisDoProvedor($principal)['chave'] ?? '');
            $tentativa = $this->provedores()->coletar($principal, $ano, $consultaPrincipal);
            $historico[] = $principal . ':' . ($tentativa['ok'] ?? false ? 'ok(' . (int) $tentativa['encontrados'] . ')' : 'falha(' . (string) $tentativa['defeito'] . ')');
            if (! ($tentativa['ok'] ?? false)) {
                $defeitoPrincipal = ['provedor' => $principal, 'defeito' => (string) $tentativa['defeito'], 'mensagem' => (string) $tentativa['mensagem']];
            } else {
                $coletados[] = ['feriados' => $tentativa['feriados'], 'provedor' => $principal];
                // Cobertura insuficiente do principal → complementa com alternativa.
                $precisaCompletar = $this->coberturaInsuficiente($tentativa, (string) ($local['uf'] ?? ''));
                if ($precisaCompletar && $alternativo !== '' && $alternativo !== $principal && Os_calendario_provedores::existe($alternativo)) {
                    $consultaAlternativa = $local;
                    $consultaAlternativa['endpoint'] = trim((string) ($this->conf('os_calendario_endpoint_' . $alternativo) ?? '')) ?: null;
                    $consultaAlternativa['chave'] = (string) ($this->credenciaisDoProvedor($alternativo)['chave'] ?? '');
                    $segunda = $this->provedores()->coletar($alternativo, $ano, $consultaAlternativa);
                    $historico[] = $alternativo . ':' . ($segunda['ok'] ?? false ? 'ok(' . (int) $segunda['encontrados'] . ')' : 'falha(' . (string) $segunda['defeito'] . ')');
                    if ($segunda['ok'] ?? false) {
                        $coletados[] = ['feriados' => $segunda['feriados'], 'provedor' => $alternativo];
                    }
                }
            }
            // Rede caiu: o motor local continua sendo a fonte, não o vazio.
            if ($coletados === []) {
                $coletados[] = $this->feriadosLocais($ano, $local);
                $historico[] = Os_calendario_provedores::MOTOR_LOCAL . ':fallback';
            }
        }

        $todos = [];
        foreach ($coletados as $bloco) {
            $todos = Os_calendario_provedores::consolidar($todos, $bloco['feriados'])['feriados'];
        }
        $todos = $this->confrontarComRegrasLocais($todos, $ano, (string) ($local['uf'] ?? ''), (string) ($local['municipio'] ?? ''), $local);

        $agora = (string) ($this->relogio)();
        $usuario = isset($opcoes['usuarios_id']) && (int) $opcoes['usuarios_id'] > 0 ? (int) $opcoes['usuarios_id'] : null;
        // Linha operacional = consolidada (uma por data). Origem bruta = TODAS as
        // linhas coletadas: perder a segunda fonte violaria o requisito de
        // "consolidar feriados duplicados sem perder a origem dos dados".
        $brutas = [];
        foreach ($coletados as $bloco) {
            foreach ((array) ($bloco['feriados'] ?? []) as $linha) {
                $brutas[] = $linha;
            }
        }
        $resumo = $this->persistir($ano, $todos, $agora, $brutas);
        $cobertura = Os_calendario_provedores::avaliarCobertura($todos, strtoupper((string) ($local['uf'] ?? '')), $this->feriadosLocais($ano, $local));
        // `provedor` efetivo = a fonte que supply os dados. Anotar o provedor
        // configurado quando a rede falhou, quando o operador forçou o motor local
        // ou quando foi o alternativo que trouxe o lote seria registro de auditoria
        // falso: o histórico precisa dizer com qual dado o calendário ficou.
        $fonteUsada = '';
        foreach ($coletados as $bloco) {
            $candidato = (string) ($bloco['feriados'][0]['provedor'] ?? $bloco['provedor'] ?? '');
            if ($candidato !== '') {
                $fonteUsada = $candidato;
                break;
            }
        }
        if ($fonteUsada === '') {
            $fonteUsada = $forcarLocal ? Os_calendario_provedores::MOTOR_LOCAL : $principal;
        }
        // Decisão do operador vale mais que cobertura de API: ano em que a
        // oficina já revisou tudo não pode ser tratado como "sem cobertura".
        $situacao = $resumo['revisoes_preservadas'] > 0 && $cobertura['situacao'] === 'parcial' ? 'parcial' : $cobertura['situacao'];

        $this->marcarCobertura($ano, $situacao, $fonteUsada, $historico, $agora, $usuario);
        $registro = [
            'ano' => $ano,
            'provedor' => $fonteUsada,
            'provedores' => implode(', ', $historico),
            'situacao' => $defeitoPrincipal === null ? 'concluida' : 'concluida_com_falha',
            'encontrados' => count($todos),
            'inseridos' => $resumo['inseridos'],
            'atualizados' => $resumo['atualizados'],
            'preservados' => $resumo['revisoes_preservadas'],
            'descartados' => $resumo['descartados'],
            'cobertos' => json_encode($cobertura, JSON_UNESCAPED_UNICODE),
            'mensagem' => mb_substr((string) ($defeitoPrincipal['mensagem'] ?? 'Importação concluída.'), 0, 255),
            'usuarios_id' => $usuario,
            'criado_em' => $agora,
        ];
        $this->db->insert(self::TABELA_IMPORTACOES, $registro);

        return [
            'ok' => true,
            'codigo' => $defeitoPrincipal === null ? 'importado' : 'importado_parcial',
            'mensagem' => sprintf(
                '%d datas processadas em %d — %d novas, %d classificacoes atualizadas, %d decisoes do propietario preservadas.',
                count($todos), $ano, $resumo['inseridos'], $resumo['atualizados'], $resumo['revisoes_preservadas']
            ),
            'ano' => $ano,
            'provedor' => $fonteUsada,
            'provedor_configurado' => $principal,
            'historico' => $historico,
            'cobertura' => $cobertura,
            'defeito' => $defeitoPrincipal,
            'conflitos' => $resumo['conflitos'],
            'inseridos' => $resumo['inseridos'],
            'atualizados' => $resumo['atualizados'],
            'revisoes_preservadas' => $resumo['revisoes_preservadas'],
            'descartados' => $resumo['descartados'],
            'importacao_id' => (int) $this->db->insert_id(),
            'compromissos_afetados' => $resumo['compromissos_afetados'],
        ];
    }

    /** Última importação registrada do ano (ou a mais recente de qualquer ano). */
    public function ultimaImportacao(?int $ano = null): ?array
    {
        if (! $this->esquemaDisponivel() || ! $this->tabelaExiste(self::TABELA_IMPORTACOES)) {
            return null;
        }
        $consulta = $this->db->order_by('id', 'desc')->limit(1);
        if ($ano !== null) {
            $consulta->where('ano', $ano);
        }

        $linha = $consulta->get(self::TABELA_IMPORTACOES)->row();

        return is_object($linha) ? (array) $linha : null;
    }

    /** @return list<array<string,mixed>> */
    public function historicoImportacoes(int $limite = 20): array
    {
        if (! $this->esquemaDisponivel() || ! $this->tabelaExiste(self::TABELA_IMPORTACOES)) {
            return [];
        }

        return array_map(static fn ($l): array => (array) $l,
            $this->db->order_by('id', 'desc')->limit(max(1, $limite))->get(self::TABELA_IMPORTACOES)->result_array());
    }

    /** Fusos oferecidos na tela: identificador => rótulo legível. */
    public const FUSOS_COMUNS = [
        'America/Sao_Paulo' => 'Brasília (America/Sao_Paulo)',
        'America/Boa_Vista' => 'Boa Vista (America/Boa_Vista)',
        'America/Manaus' => 'Manaus (America/Manaus)',
        'America/Porto_Velho' => 'Porto Velho (America/Porto_Velho)',
        'America/Recife' => 'Recife (America/Recife)',
        'America/Rio_Branco' => 'Rio Branco (America/Rio_Branco)',
        'America/Fort_Nelson' => 'Vancouver/BC interno (America/Fort_Nelson)',
        'America/New_York' => 'Nova York (America/New_York)',
        'Europe/Lisbon' => 'Lisboa (Europe/Lisbon)',
        'UTC' => 'UTC (sem deslocamento)',
    ];

    // ------------------------------------------------------------- configuração --

    /** Estado consolidado para a tela de Provedores. */
    public function estadoProvedores(): array
    {
        $calendario = $this->calendario();
        $local = $calendario !== null ? $calendario->localizacao() : Os_calendario_operacional::LOCALIZACAO_PADRAO;
        $principal = (string) ($this->conf(self::CHAVE_PROVEDOR) ?: 'brasilapi');
        $alternativo = (string) ($this->conf(self::CHAVE_ALTERNATIVO) ?? '');
        $importacao = $this->ultimaImportacao();

        $provedores = [];
        foreach (Os_calendario_provedores::catalogo() as $id => $def) {
            $provedores[$id] = $def + [
                'id' => $id,
                'selecionado' => $id === $principal,
                'alternativo' => $id !== $principal && $id === $alternativo,
            ];
        }

        // O motor local só pode afirmar o que a LOCALIDADE configurada tem em fonte
        // oficial. Anunciar 'municipal' para um município sem lei cadastrada seria a
        // mesma falta de honestidade que o requisito §6 proíbe para API externa.
        // A comparação usa chave normalizada própria: o nome exibido mantém o acento.
        $chaveMunicipio = Os_calendario_provedores::normalizarMunicipio((string) ($local['municipio'] ?? ''));
        $ufLocal = strtoupper(trim((string) ($local['uf'] ?? '')));
        $abrangencias = ['nacional'];
        $temEstadual = isset(Os_calendario_provedores::LEIS_ESTADUAIS[$ufLocal]);
        $temMunicipal = isset(Os_calendario_provedores::LEIS_MUNICIPAIS[$chaveMunicipio]);
        if ($temEstadual) {
            $abrangencias[] = 'estadual';
        }
        if ($temMunicipal) {
            $abrangencias[] = 'municipal';
        }
        $limite = 'Sempre cobre o Brasil (lei federal).';
        if (! $temEstadual) {
            $limite .= ' Não conhece a lei estadual de ' . ($ufLocal !== '' ? $ufLocal : 'uma UF não informada') . '.';
        }
        if (! $temMunicipal) {
            $limite .= ' Não conhece lei municipal de ' . ($chaveMunicipio !== '' ? (string) ($local['municipio'] ?? '') : 'município não informado') . '.';
        }

        $motor = [
            'id' => Os_calendario_provedores::MOTOR_LOCAL,
            'rotulo' => 'Motor local (sem internet)',
            'host' => null,
            'precisa_chave' => false,
            'custo' => 'gratuita',
            'uf_param' => false,
            'docs' => null,
            'termos' => 'Dados do próprio sistema, lastreados em fonte oficial.',
            'abrangencias' => $abrangencias,
            'estadual' => $temEstadual,
            'municipal' => $temMunicipal,
            'limite' => $limite,
            'observacao' => $temMunicipal
                ? 'Fonte oficial local cadastrada; funciona sem nenhuma API.'
                : 'Para esta localidade o motor conhece só a lei federal — estadual/municipal precisam de importação ou revisão manual.',
            'selecionado' => $principal === Os_calendario_provedores::MOTOR_LOCAL,
            'alternativo' => false,
        ];
        array_unshift($provedores, $motor);
        $provedores = array_values($provedores);

        return [
            'principal' => $principal,
            'alternativo' => $alternativo,
            'automatica' => (string) ($this->conf(self::CHAVE_AUTOMATICA) ?? '1') !== '0',
            'provedores' => $provedores,
            'localizacao' => $local + [
                'ibge' => (string) ($this->conf(self::CHAVE_IBGE) ?? ''),
                'fuso' => Os_compromisso_prazo::fuso(),
                'fuso_configurado' => (string) ($this->conf(self::CHAVE_FUSO) ?? ''),
                'fuso_efetivo' => Os_compromisso_prazo::fuso(),
            ],
            'fusos' => self::FUSOS_COMUNS,
            'motor_local' => $motor,
            'motor_local_disponivel' => true,
            'ultima_importacao' => $importacao,
            'cobertura' => $calendario !== null ? [
                (int) date('Y') => $calendario->cobertura((int) date('Y')),
                (int) date('Y') + 1 => $calendario->cobertura((int) date('Y') + 1),
            ] : [],
            'seguranca' => [
                'https_obrigatorio' => true,
                'hosts_permitidos' => array_column(Os_calendario_provedores::catalogo(), 'host'),
                'credenciais_na_tela' => false,
            ],
        ];
    }

    /**
     * Testa a conexão de um provedor sem gravar nada: é a resposta de
     * "Testar conexão" da central, e o contrato real (HTTP, JSON, abrangência
     * efetiva) que se vê antes de apontar o calendário para ele.
     */
    public function testarConexao(string $id, ?int $ano = null): array
    {
        $ano = $ano ?? (int) substr((string) ($this->relogio)(), 0, 4);
        $calendario = $this->calendario();
        $local = $calendario !== null ? $calendario->localizacao() : Os_calendario_operacional::LOCALIZACAO_PADRAO;
        $endpoint = trim((string) ($this->conf('os_calendario_endpoint_' . $id) ?? ''));
        if ($endpoint !== '') {
            $local['endpoint'] = $endpoint;
        }
        $chave = $this->credenciaisDoProvedor($id);
        $local['chave'] = (string) ($chave['chave'] ?? '');
        if ($id === Os_calendario_provedores::MOTOR_LOCAL) {
            $locais = $this->feriadosLocais($ano, $local);

            return [
                'ok' => $locais['feriados'] !== [], 'provedor' => $id, 'ano' => $ano,
                'encontrados' => count($locais['feriados']),
                'abrangencias' => array_values(array_unique(array_column($locais['feriados'], 'abrangencia'))),
                'mensagem' => 'Motor local consultado sem nenhuma chamada externa.',
                'defeito' => null, 'status' => null, 'rede' => false,
            ];
        }
        $resultado = $this->provedores()->coletar($id, $ano, $local + $this->credenciaisDoProvedor($id));
        $resultado['rede'] = true;
        $resultado['abrangencias_esperadas'] = array_values((array) (Os_calendario_provedores::definicao($id)['abrangencias'] ?? []));

        return $resultado;
    }

    /** Grava a configuração da central (validada, sem aceitar endpoint arbitrário). */
    public function salvarConfiguracao(array $entrada): array
    {
        if (! $this->esquemaDisponivel() || ! $this->tabelaExiste('configuracoes')) {
            return ['ok' => false, 'codigo' => 'schema_indisponivel', 'mensagem' => 'Não foi possível acessar a tabela de configurações.'];
        }
        $atual = $this->estadoProvedores();
        $erros = [];
        $principal = trim((string) ($entrada['provedor'] ?? $atual['principal'] ?? 'brasilapi'));
        $alternativo = array_key_exists('provedor_alternativo', $entrada)
            ? trim((string) $entrada['provedor_alternativo'])
            : trim((string) ($atual['alternativo'] ?? ''));
        $validos = array_keys(Os_calendario_provedores::catalogo());
        $validos[] = Os_calendario_provedores::MOTOR_LOCAL;
        if (! in_array($principal, $validos, true)) {
            $erros['provedor'] = 'Escolha um provedor conhecido.';
        }
        if ($alternativo !== '' && ! in_array($alternativo, $validos, true)) {
            $erros['provedor_alternativo'] = 'A alternativa precisa ser um provedor conhecido.';
        }
        if ($alternativo !== '' && $alternativo === $principal) {
            $erros['provedor_alternativo'] = 'A alternativa precisa ser diferente do provedor principal.';
        }

        $endpoint = trim((string) ($entrada['endpoint'] ?? ''));
        if ($endpoint !== '' && Os_calendario_provedores::existe($principal)) {
            $guarda = $this->provedores()->validarEndpoint($endpoint, (string) Os_calendario_provedores::definicao($principal)['host']);
            if (! ($guarda['ok'] ?? false)) {
                $erros['endpoint'] = (string) ($guarda['erro_detalhe']['url'] ?? 'Endpoint recusado pela política de segurança.');
            }
        }
        $ibge = trim((string) ($entrada['ibge_municipio'] ?? ''));
        if ($ibge !== '' && preg_match('/^\d{7}$/', $ibge) !== 1) {
            $erros['ibge_municipio'] = 'O código IBGE do município tem 7 dígitos.';
        }
        $pais = trim(mb_substr((string) ($entrada['pais'] ?? ''), 0, 60));
        $uf = strtoupper(trim(mb_substr((string) ($entrada['uf'] ?? ''), 0, 2)));
        $municipio = trim(mb_substr((string) ($entrada['municipio'] ?? ''), 0, 80));
        if ($uf !== '' && preg_match('/^[A-Z]{2}$/', $uf) !== 1) {
            $erros['uf'] = 'Use a sigla de dois caracteres da UF.';
        }
        $fuso = trim((string) ($entrada['fuso'] ?? ''));
        if ($fuso !== '' && ! in_array($fuso, timezone_identifiers_list(), true)) {
            $erros['fuso'] = 'Selecione um fuso horário válido (ex.: America/Sao_Paulo).';
        }
        if ($erros !== []) {
            return ['ok' => false, 'codigo' => 'dados_invalidos', 'mensagem' => 'Confira os campos destacados.', 'erros' => $erros];
        }

        $valores = [
            self::CHAVE_PROVEDOR => $principal,
            self::CHAVE_ALTERNATIVO => $alternativo,
            self::CHAVE_AUTOMATICA => (string) ($entrada['importacao_automatica'] ?? '') === '0' ? '0' : '1',
        ];
        if ($fuso !== '') {
            $valores[self::CHAVE_FUSO] = $fuso;
        }
        if ($ibge !== '') {
            $valores[self::CHAVE_IBGE] = $ibge;
        }
        if ($pais !== '') {
            $valores['os_calendario_pais'] = $pais;
        }
        if ($uf !== '') {
            $valores['os_calendario_uf'] = $uf;
        }
        if ($municipio !== '') {
            $valores['os_calendario_municipio'] = $municipio;
        }
        if ($endpoint !== '') {
            $valores['os_calendario_endpoint_' . $principal] = $endpoint;
        }

        // Aplica imediatamente: a mesma request que salvou o fuso não pode numerar o
        // dia no fuso antigo (o calendário visual e a reserva precisam concordar).
        if (array_key_exists(self::CHAVE_FUSO, $valores)) {
            Os_compromisso_prazo::definirFuso($valores[self::CHAVE_FUSO]);
        }
        foreach ($valores as $chave => $valor) {
            if (is_object($this->db->get_where('configuracoes', ['config' => $chave])->row())) {
                $this->db->where('config', $chave)->update('configuracoes', ['valor' => $valor]);
            } else {
                $this->db->insert('configuracoes', ['config' => $chave, 'valor' => $valor]);
            }
            unset($this->config[$chave]);
        }
        if ($this->db->trans_status() === false) {
            return ['ok' => false, 'codigo' => 'falha_gravacao', 'mensagem' => 'Não foi possível salvar a configuração dos provedores.'];
        }

        return ['ok' => true, 'codigo' => 'salvo', 'mensagem' => 'Provedores do calendário atualizados.', 'valores' => $valores];
    }

    /**
     * Guarda a chave de um provedor que a exija. Credencial NUNCA volta para a
     * tela nem para log: fica na tabela `configuracoes` com o mesmo tratamento do
     * campo `segredo` da aba (em branco, mantém a atual).
     */
    public function salvarCredencial(string $id, string $valor): array
    {
        $def = Os_calendario_provedores::definicao($id);
        if ($def === null) {
            return ['ok' => false, 'codigo' => 'provedor_desconhecido', 'mensagem' => 'Provedor desconhecido.'];
        }
        if (empty($def['precisa_chave'])) {
            return ['ok' => false, 'codigo' => 'sem_credencial', 'mensagem' => $def['rotulo'] . ' é público e não exige credencial; nada foi guardado.'];
        }
        $valor = trim($valor);
        if ($valor === '' || mb_strlen($valor) > 255) {
            return ['ok' => false, 'codigo' => 'credencial_invalida', 'mensagem' => 'Credencial vazia ou longa demais.'];
        }
        $chave = 'os_calendario_chave_' . $id;
        if (is_object($this->db->get_where('configuracoes', ['config' => $chave])->row())) {
            $this->db->where('config', $chave)->update('configuracoes', ['valor' => $valor]);
        } else {
            $this->db->insert('configuracoes', ['config' => $chave, 'valor' => $valor]);
        }

        return ['ok' => true, 'codigo' => 'credencial_guardada', 'mensagem' => 'Credencial de ' . $def['rotulo'] . ' guardada. Ela não aparece na tela nem nos registros do sistema.'];
    }

    /** @return array<string,string> só o nome da chave, nunca o valor */
    public function credenciaisDoProvedor(string $id): array
    {
        $def = Os_calendario_provedores::definicao($id);
        if ($def === null) {
            // Provedor que não existe no catálogo não tem credencial: devolver lista
            // vazia impede que um chamador confunda "sem chave" com "chave vazia".
            return [];
        }
        if (empty($def['precisa_chave'])) {
            return ['chave' => ''];
        }

        return ['chave' => (string) ($this->conf('os_calendario_chave_' . $id) ?? '')];
    }

    // ----------------------------------------------------- fechamentos extra --

    /**
     * Fecha um dia que NÃO é feriado oficial (recesso, férias coletivas,
     * manutenção, outro motivo). A data não precisa ter registro: um fechamento
     * administrativo nasce com abrangência `empresa`. Promessas existentes são
     * preservadas e devolvidas para renegociação autorizada.
     *
     * @param  array{data?:mixed,motivo?:string,categoria?:string,observacoes?:mixed,usuarios_id?:int|null}  $entrada
     */
    public function fecharDia(array $entrada): array
    {
        $categorias = ['recesso', 'ferias_coletivas', 'manutencao', 'fechamento_excepcional', 'outro'];
        $categoria = (string) ($entrada['categoria'] ?? 'fechamento_excepcional');
        if (! in_array($categoria, $categorias, true)) {
            $categoria = 'fechamento_excepcional';
        }
        $motivo = trim(mb_substr((string) ($entrada['motivo'] ?? ''), 0, 120));
        if ($motivo === '') {
            return ['ok' => false, 'codigo' => 'motivo_obrigatorio', 'mensagem' => 'Informe o motivo do fechamento.', 'erros' => ['motivo' => 'Preencha este campo.']];
        }

        return $this->definirFuncionamento($entrada + [
            'funcionamento' => self::FECHADO,
            'capacidade' => null,
            'motivo' => $motivo,
            'observacoes' => (string) ($entrada['observacoes'] ?? '') . ($categoria !== 'fechamento_excepcional' ? ' [categoria: ' . $categoria . ']' : ''),
        ]);
    }

    /** Compromissos ativos de uma data (preservados, nunca deslocados). */
    public function compromissosDaData(string $dataYmd, int $limite = 50): array
    {
        $data = Os_compromisso_prazo::normalizarData($dataYmd);
        if ($data === null || ! $this->esquemaDisponivel()) {
            return [];
        }
        if (! class_exists('Os_compromisso_model', false)) {
            $arquivo = defined('APPPATH') ? APPPATH . 'models/Os_compromisso_model.php' : __DIR__ . '/../models/Os_compromisso_model.php';
            if (is_file($arquivo)) {
                require_once $arquivo;
            }
        }
        if (! class_exists('Os_compromisso_model', false)) {
            return [];
        }
        $tabela = Os_compromisso_model::TABELA;
        $query = $this->db->select('id, os_id, data_comprometida, etapa, urgencia, estado')
            ->where('estado', 'ativo')->where('data_comprometida', $data)
            ->order_by('id', 'asc')->limit(max(1, $limite))->get($tabela);

        return $query === false ? [] : array_map(static fn ($l): array => (array) $l, $query->result_array());
    }

    /**
     * Reservas que ficariam acima da nova capacidade excepcional. Nada é movido:
     * o operador decide, e a urgência continua podendo exceder.
     *
     * @return array{data:string,capacidade:int,ocupacao:int,excedente:int,compromissos:list<array<string,mixed>>}
     */
    public function ocupacaoAcimaDaCapacidade(string $dataYmd, int $capacidade): array
    {
        $compromissos = $this->compromissosDaData($dataYmd, 200);
        $legado = 0;
        if (class_exists('Os_compromisso_model', false)) {
            $modelo = new Os_compromisso_model(['db' => $this->db]);
            $legado = (int) ($modelo->contarLegadoPorData([$dataYmd])[$dataYmd] ?? 0);
        }
        $ocupacao = count($compromissos) + $legado;

        return [
            'data' => $dataYmd,
            'capacidade' => $capacidade,
            'ocupacao' => $ocupacao,
            'excedente' => max(0, $ocupacao - $capacidade),
            'compromissos' => $ocupacao > $capacidade ? array_slice($compromissos, $capacidade) : [],
        ];
    }

    /**
     * Aviso administrativo discreto: a partir de NOVEMBRO, se o ano seguinte ainda
     * não tem calendário revisado. Não é e-mail, não é Telegram, não aparece
     * depois de preparado.
     *
     * @return array{mostrar:bool,ano:int,motivo:?string,mensagem:?string,revisado:bool}
     */
    public function avisoRevisaoAnual(?string $hoje = null): array
    {
        $referencia = Os_compromisso_prazo::normalizarData((string) ($hoje ?? substr((string) ($this->relogio)(), 0, 10)));
        if ($referencia === null) {
            return ['mostrar' => false, 'ano' => 0, 'motivo' => 'data_invalida', 'mensagem' => null, 'revisado' => false];
        }
        $mes = (int) substr($referencia, 5, 2);
        $proximo = (int) substr($referencia, 0, 4) + 1;
        if ($mes < 11) {
            return ['mostrar' => false, 'ano' => $proximo, 'motivo' => null, 'mensagem' => null, 'revisado' => false];
        }

        $calendario = $this->calendario();
        $cobertura = $calendario !== null ? $calendario->cobertura($proximo) : ['situacao' => 'desconhecida'];
        $situacao = (string) ($cobertura['situacao'] ?? 'desconhecida');
        $temDias = $this->temDiasDoAno($proximo);
        $revisado = $this->temDiasRevisados($proximo);

        // O aviso trata de PRONTIDÃO OPERACIONAL: o ano tem datas registradas e uma
        // cobertura conferida. Exigir decisão para cada dia nunca silenciaria,
        // porque o default conservador (feriado fechado, útil aberto) já é um plano
        // válido — e a grade mostra os dias pendentes sem pedir confirmação repetida.
        if ($temDias && in_array($situacao, ['validado', 'parcial'], true)) {
            return ['mostrar' => false, 'ano' => $proximo, 'motivo' => null, 'mensagem' => null, 'revisado' => $revisado];
        }

        $motivo = ! $temDias ? 'sem_calendario' : 'sem_cobertura';

        return [
            'mostrar' => true,
            'ano' => $proximo,
            'motivo' => $motivo,
            'revisado' => $revisado,
            'mensagem' => sprintf(
                'O calendário de %d ainda não tem %s. Configure em Configurações > Ordens de serviço > Calendário operacional.',
                $proximo,
                $motivo === 'sem_calendario' ? 'datas importadas' : 'cobertura de feriados conferida'
            ),
        ];
    }

    /** O ano tem datas registradas no calendário? */
    public function temDiasDoAno(int $ano): bool
    {
        if (! $this->esquemaDisponivel()) {
            return false;
        }
        $this->db->where('ano', $ano);

        return (int) $this->db->count_all_results(Os_calendario_operacional::TABELA) > 0;
    }

    /** O ano tem pelo menos uma decisão administrativa registrada? */
    public function temDiasRevisados(int $ano): bool
    {
        if (! $this->temColunasNovas() || ! $this->esquemaDisponivel()) {
            return false;
        }
        $this->db->where('ano', $ano)->where('revisado_em is not null');

        return (int) $this->db->count_all_results(Os_calendario_operacional::TABELA) > 0;
    }

    // ------------------------------------------------------------------ motor --

    /**
     * Localização que o motor local deve usar: a passada pelo chamador (que vem da
     * configuração) ou, na ausência, a do calendário. `Os_calendario_operacional`
     * resolve a ordem configuracoes > emitente > padrão, então uma só fonte de verdade.
     *
     * @return array<string,mixed>
     */
    private function localizacaoParaMotor(?array $localizacao): array
    {
        if (is_array($localizacao) && (($localizacao['uf'] ?? '') !== '' || ($localizacao['municipio'] ?? '') !== '')) {
            return $localizacao;
        }
        if ($localizacao === null && $this->localizacaoAtual !== null) {
            return $this->localizacaoAtual;
        }
        $calendario = $this->calendario();

        return $calendario !== null ? $calendario->localizacao() : Os_calendario_operacional::LOCALIZACAO_PADRAO;
    }

    /**
     * Feriados do motor local para o ano. Federal é sempre afirmado (lei única);
     * estadual e municipal entram SOMENTE quando a localidade configurada tem fonte
     * oficial conhecida — mudar a localização no Configurações muda o que o motor
     * afirma, e o que ele não conhece é declarado como lacuna, nunca inventado.
     *
     * @return array{feriados:list<array<string,mixed>>,provedor:string,uf:string,municipio:string,tem_estadual:bool,tem_municipal:bool}
     */
    public function feriadosLocais(int $ano, ?array $localizacao = null): array
    {
        $local = $this->localizacaoParaMotor($localizacao);
        $uf = strtoupper(trim((string) ($local['uf'] ?? '')));
        $municipio = Os_calendario_provedores::normalizarMunicipio((string) ($local['municipio'] ?? ''));

        $fixos = [
            '01-01' => ['Confraternização Universal', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
            '04-21' => ['Tiradentes', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
            '05-01' => ['Dia Mundial do Trabalho', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
            '09-07' => ['Independência do Brasil', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
            '10-12' => ['Nossa Senhora Aparecida, Padroeira do Brasil', 'nacional', 'Lei federal nº 6.802/1980'],
            '11-02' => ['Finados', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
            '11-15' => ['Proclamação da República', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
            '11-20' => ['Dia Nacional de Zumbi e da Consciência Negra', 'nacional', 'Lei federal nº 14.759/2023'],
            '12-25' => ['Natal', 'nacional', 'Lei federal nº 662/1949, art. 1º (Lei nº 10.607/2002)'],
        ];

        $feriados = [];
        foreach ($fixos as $md => $dados) {
            $feriados[] = $this->linhaLocal(sprintf('%04d-%s', $ano, $md), $dados[0], $dados[1], 'feriado_legal', $dados[2]);
        }
        $moveis = Os_calendario_operacional::moveisDoAno($ano);
        foreach (Os_calendario_provedores::MOVEIS_NACIONAIS as $chave => $dados) {
            if (! empty($moveis[$chave])) {
                $feriados[] = $this->linhaLocal($moveis[$chave], $dados[0], 'nacional', $dados[1], $dados[2]);
            }
        }

        $temEstadual = isset(Os_calendario_provedores::LEIS_ESTADUAIS[$uf]);
        if ($temEstadual) {
            foreach (Os_calendario_provedores::LEIS_ESTADUAIS[$uf] as $md => $dados) {
                $feriados[] = $this->linhaLocal(sprintf('%04d-%s', $ano, $md), $dados[0], 'estadual', 'feriado_legal', $dados[1]);
            }
        }

        $temMunicipal = isset(Os_calendario_provedores::LEIS_MUNICIPAIS[$municipio]);
        if ($temMunicipal) {
            foreach (Os_calendario_provedores::LEIS_MUNICIPAIS[$municipio] as $dados) {
                [$chave, $nome, $natureza, $referencia] = $dados;
                if (str_contains($chave, '-')) {
                    $feriados[] = $this->linhaLocal(sprintf('%04d-%s', $ano, $chave), $nome, 'municipal', $natureza, $referencia);
                } elseif (! empty($moveis[$chave])) {
                    $feriados[] = $this->linhaLocal($moveis[$chave], $nome, 'municipal', $natureza, $referencia);
                }
            }
        }

        usort($feriados, static fn (array $a, array $b): int => [$a['data'], $a['nome']] <=> [$b['data'], $b['nome']]);

        return [
            'feriados' => $feriados,
            'provedor' => Os_calendario_provedores::MOTOR_LOCAL,
            'uf' => $uf,
            'municipio' => $municipio,
            'tem_estadual' => $temEstadual,
            'tem_municipal' => $temMunicipal,
        ];
    }

    /** @return array<string,mixed> */
    private function linhaLocal(string $data, string $nome, string $abrangencia, string $natureza, string $referencia): array
    {
        return [
            'data' => $data, 'nome' => $nome, 'abrangencia' => $abrangencia, 'natureza' => $natureza,
            'tipo_provedor' => $natureza, 'referencia' => $referencia,
            'fonte_url' => null, 'provedor' => Os_calendario_provedores::MOTOR_LOCAL,
        ];
    }

    /**
     * Confronto com a regra local: o que a lei federal diz manda sobre a
     * classificação sugerida pelo provedor, e o que o provedor não conhece
     * (municipal) continua vindo do motor local. `a_revisar` nunca é promovido a
     * feriado legal por conta própria.
     *
     * @param  list<array<string,mixed>>  $feriados
     * @return list<array<string,mixed>>
     */
    public function confrontarComRegrasLocais(array $feriados, int $ano, string $uf = '', string $municipio = '', ?array $localizacao = null): array
    {
        // A referência local é a da LOCALIDADE CONFIGURADA, não um padrão fixo.
        if ($localizacao === null && ($uf !== '' || $municipio !== '')) {
            $localizacao = ['uf' => $uf, 'municipio' => $municipio];
        }
        $locais = [];
        foreach ($this->feriadosLocais($ano, $localizacao)['feriados'] as $local) {
            $locais[$local['data']] = $local;
        }
        $saida = [];
        foreach ($feriados as $linha) {
            $referencia = $locais[$linha['data']] ?? null;
            // 1) Data que o provedor marcou como feriado legal mas que a lei não
            //    conhece, e o provedor não tem autoridade para tal: vira revisão.
            if ((string) $linha['natureza'] === 'feriado_legal' && $referencia === null && (string) $linha['provedor'] !== Os_calendario_provedores::MOTOR_LOCAL) {
                $linha['natureza'] = 'a_revisar';
            }
            // 2) O motor local conhece a lei: sua natureza e referência prevalecem.
            if ($referencia !== null && in_array((string) $referencia['natureza'], ['feriado_legal', 'ponto_facultativo'], true)
                && (string) $linha['natureza'] === 'a_revisar') {
                $linha['natureza'] = $referencia['natureza'];
            }
            // 3) Municipal nunca chega de provedor sem prova: vem do local.
            if ((string) $linha['abrangencia'] === 'municipal' && $referencia === null && (string) $linha['provedor'] !== Os_calendario_provedores::MOTOR_LOCAL) {
                $linha['abrangencia'] = 'indeterminada';
            }
            $saida[] = $linha;
        }
        // 4) Datas que só o motor local conhece entram com a classificação oficial.
        foreach ($locais as $data => $local) {
            $ja = false;
            foreach ($saida as $linha) {
                if ((string) $linha['data'] === $data) {
                    $ja = true;
                    break;
                }
            }
            if (! $ja) {
                $saida[] = $local;
            }
        }

        usort($saida, static fn (array $a, array $b): int => [$a['data'], $a['nome']] <=> [$b['data'], $b['nome']]);

        return $saida;
    }

    /**
     * Persiste o consolidado SEM tocar decisão administrativa. `INSERT` em data
     * nova; em data existente só classificação/procedência.
     *
     * @return array{inseridos:int,atualizados:int,revisoes_preservadas:int,descartados:int,conflitos:list<string>,compromissos_afetados:list<array<string,mixed>>}
     */
    private function persistir(int $ano, array $feriados, string $agora, array $brutas = []): array
    {
        $resumo = ['inseridos' => 0, 'atualizados' => 0, 'revisoes_preservadas' => 0, 'descartados' => 0, 'conflitos' => [], 'compromissos_afetados' => []];
        $colunas = $this->colunasDe('os_calendario_dias');
        $porData = [];
        foreach ($feriados as $linha) {
            $data = (string) $linha['data'];
            // Duas fontes, uma data: consolida em uma única linha do calendário
            // operacional. A PK por data já impede a mesma data repetida.
            if (isset($porData[$data])) {
                $resumo['descartados']++;
                continue;
            }
            $porData[$data] = $linha;
        }

        // Fontes brutas primeiro: uma linha por (data, provedor), para TODAS as
        // coletas. A linha operacional continua única por data (PK), mas a
        // procedência de cada fonte sobrevive à consolidação.
        $registradas = [];
        foreach ($brutas === [] ? array_values($porData) : $brutas as $linha) {
            $dataBruta = (string) ($linha['data'] ?? '');
            $provedorBruto = (string) ($linha['provedor'] ?? '');
            if ($dataBruta === '' || $provedorBruto === '') {
                continue;
            }
            $chaveFonte = $dataBruta . '|' . $provedorBruto;
            if (isset($registradas[$chaveFonte])) {
                continue;
            }
            $registradas[$chaveFonte] = true;
            $this->gravarFonte($dataBruta, $linha, $agora, $ano);
        }

        foreach ($porData as $data => $linha) {
            $tipo = $this->tipoDaNatureza((string) $linha['natureza']);
            $atual = $this->linhaDaData($data);

            $classificacao = [
                'tipo' => $tipo,
                'nome' => mb_substr((string) $linha['nome'], 0, 120),
                'abrangencia' => in_array((string) $linha['abrangencia'], Os_calendario_operacional::ABRANGENCIAS, true) ? (string) $linha['abrangencia'] : 'nacional',
                'referencia' => mb_substr((string) ($linha['referencia'] ?? ''), 0, 255) ?: null,
                'origem' => (string) $linha['provedor'] === Os_calendario_provedores::MOTOR_LOCAL ? 'lei' : 'provedor',
                'ano' => $ano,
                'atualizado_em' => $agora,
            ];
            if ($this->temColunasNovas()) {
                $classificacao['provedor'] = mb_substr((string) $linha['provedor'], 0, 32);
                $classificacao['fonte_url'] = mb_substr((string) ($linha['fonte_url'] ?? ''), 0, 255) ?: null;
                $classificacao['importado_em'] = $agora;
            }

            if ($atual === null) {
                if (! isset($colunas['data'])) {
                    $resumo['descartados']++;
                    continue;
                }
                $novo = $classificacao + [
                    'data' => $data,
                    'impacta_agenda' => $tipo === Os_calendario_operacional::TIPO_FERIADO ? 1 : 0,
                    'criado_em' => $agora,
                ];
                $this->db->insert(Os_calendario_operacional::TABELA, $novo);
                $resumo['inseridos']++;
                continue;
            }

            $jaRevisado = $this->revisada($atual);
            if ($jaRevisado) {
                $resumo['revisoes_preservadas']++;
            }
            // Nunca sobrescrever `funcionamento`, `capacidade`, `revisado_*`,
            // `observacoes` nem o flag que o administrador possa ter ajustado.
            $update = array_intersect_key($classificacao, $colunas);
            unset($update['impacta_agenda']);
            if ($this->estaFechado($atual) || $this->estaAberto($atual)) {
                // A condição operacional vigente manda sobre o flag derivado.
                unset($update['impacta_agenda']);
            }
            if ($update !== []) {
                $this->db->where('data', $data)->update(Os_calendario_operacional::TABELA, $update);
            }
            $resumo['atualizados']++;
            if (mb_strtolower((string) $atual['nome']) !== mb_strtolower((string) $linha['nome'])) {
                $resumo['conflitos'][] = $data . ': «' . $atual['nome'] . '» (existente) × «' . $linha['nome'] . '» (' . $linha['provedor'] . ')';
            }
        }
        return $resumo;
    }

    /**
     * Invalida o cache da instância de calendário que ESTA camada usa. Como o
     * serviço de agendamento passa a própria instância no construtor, a
     * invalidação alcança a leitura que a reserva de OS vai fazer na sequência.
     *
     * @param  list<string>  $datas
     */
    private function esquecer(array $datas = [], bool $incluiCobertura = false): void
    {
        $calendario = $this->calendario;
        if ($calendario !== null && method_exists($calendario, 'esquecer')) {
            $calendario->esquecer($datas, $incluiCobertura);
        }
    }

    private function gravarFonte(string $data, array $linha, string $agora, int $ano): void
    {
        if (! $this->tabelaExiste(self::TABELA_FONTES)) {
            return;
        }
        $registro = [
            'data' => $data,
            'provedor' => mb_substr((string) $linha['provedor'], 0, 32),
            'nome' => mb_substr((string) $linha['nome'], 0, 120),
            'abrangencia' => (string) $linha['abrangencia'],
            'natureza' => (string) $linha['natureza'],
            'tipo_original' => mb_substr((string) ($linha['tipo_provedor'] ?? ''), 0, 32) ?: null,
            'fonte_url' => mb_substr((string) ($linha['fonte_url'] ?? ''), 0, 255) ?: null,
            'ano' => $ano,
            'importado_em' => $agora,
        ];
        $existente = $this->db->get_where(self::TABELA_FONTES, ['data' => $data, 'provedor' => $registro['provedor']])->row();
        if (is_object($existente)) {
            $this->db->where('data', $data)->where('provedor', $registro['provedor'])->update(self::TABELA_FONTES, $registro);
        } else {
            $this->db->insert(self::TABELA_FONTES, $registro);
        }
    }

    private function marcarCobertura(int $ano, string $situacao, string $provedor, array $historico, string $agora, ?int $usuario): void
    {
        if (! $this->tabelaExiste(Os_calendario_operacional::TABELA_COBERTURA)) {
            return;
        }
        $dados = [
            'situacao' => in_array($situacao, ['validado', 'parcial', 'sem_cobertura'], true) ? $situacao : 'parcial',
            'origem' => 'importacao',
            'referencia' => mb_substr(implode('; ', $historico), 0, 255),
            'usuarios_id' => $usuario,
            'atualizado_em' => $agora,
        ];
        if ($this->temColunasNovas()) {
            $dados['provedor'] = mb_substr($provedor, 0, 32);
            $dados['importado_em'] = $agora;
        }
        if (is_object($this->db->get_where(Os_calendario_operacional::TABELA_COBERTURA, ['ano' => $ano])->row())) {
            $this->db->where('ano', $ano)->update(Os_calendario_operacional::TABELA_COBERTURA, array_intersect_key($dados, $this->colunasDe(Os_calendario_operacional::TABELA_COBERTURA)));
        } else {
            $this->db->insert(Os_calendario_operacional::TABELA_COBERTURA, $dados + ['ano' => $ano, 'criado_em' => $agora]);
        }
        $this->esquecer([], true);
    }

    /** O principal cobre o essencial? Se não, a alternativa é consultada. */
    private function coberturaInsuficiente(array $tentativa, string $uf): bool
    {
        $abrangencias = (array) ($tentativa['abrangencias'] ?? []);
        if (! in_array('nacional', $abrangencias, true)) {
            return true;
        }

        return $uf !== '' && ! in_array('estadual', $abrangencias, true);
    }

    private function tipoDaNatureza(string $natureza): string
    {
        return match ($natureza) {
            'feriado_legal' => Os_calendario_operacional::TIPO_FERIADO,
            'ponto_facultativo' => Os_calendario_operacional::TIPO_FACULTATIVO,
            'fechamento_extraordinario' => Os_calendario_operacional::TIPO_FECHAMENTO,
            'excecao_operacional' => Os_calendario_operacional::TIPO_EXCECAO,
            default => Os_calendario_operacional::TIPO_FACULTATIVO,
        };
    }

    /**
     * Capacidade excepcional do dia. `null`/vazio = herda a padrão. Dia fechado
     * não guarda capacidade (a entrada é descartada sem erro, porque fechar e
     * limitar ao mesmo tempo é contraditório e a decisão de fechar é a que vale).
     *
     * @return int|string|null  int = valor; string = mensagem de erro
     */
    private function normalizarCapacidade($bruto, string $condicao)
    {
        if ($condicao === self::FECHADO) {
            return null;
        }
        if ($bruto === null || $bruto === '' || (is_string($bruto) && trim($bruto) === '')) {
            return null;
        }
        $texto = trim((string) $bruto);
        if (preg_match('/^\d+$/', $texto) !== 1) {
            return 'A capacidade excepcional do dia precisa ser um número inteiro.';
        }
        $valor = (int) $texto;
        if ($valor < 1) {
            return 'A capacidade excepcional precisa ser 1 ou mais; para fechar o dia use Fechado.';
        }
        if ($valor > 999) {
            return 'A capacidade excepcional de um dia não pode passar de 999.';
        }

        return $valor;
    }

    // ----------------------------------------------------------------- apoio --

    public function calendario()
    {
        if ($this->calendario === null) {
            $this->calendario = new Os_calendario_operacional(['db' => $this->db]);
        }

        return $this->calendario;
    }

    public function provedores()
    {
        if ($this->provedores === null) {
            $this->provedores = new Os_calendario_provedores();
        }

        return $this->provedores;
    }

    public function esquemaDisponivel(): bool
    {
        return is_object($this->db) && $this->tabelaExiste(Os_calendario_operacional::TABELA);
    }

    /** As colunas do modelo híbrido existem? (migration 20261222010000 aplicada) */
    public function temColunasNovas(): bool
    {
        if ($this->temColunasNovas) {
            return true;
        }
        if (! $this->esquemaDisponivel()) {
            return false;
        }

        return $this->temColunasNovas = $this->temColuna('funcionamento');
    }

    public function temColuna(string $coluna, string $tabela = Os_calendario_operacional::TABELA): bool
    {
        return isset($this->colunasDe($tabela)[$coluna]);
    }

    /** @var array<string,array<string,bool>> */
    private array $colunas = [];

    /** @return array<string,bool> */
    private function colunasDe(string $tabela): array
    {
        if (isset($this->colunas[$tabela])) {
            return $this->colunas[$tabela];
        }
        if (! $this->tabelaExiste($tabela) || ! is_object($this->db)) {
            return $this->colunas[$tabela] = [];
        }
        $saida = [];
        foreach ((array) $this->db->query('SHOW COLUMNS FROM ' . $tabela)->result_array() as $linha) {
            $saida[(string) ($linha['Field'] ?? '')] = true;
        }

        return $this->colunas[$tabela] = $saida;
    }

    /** @return array<string,mixed>|null */
    private function linhaDaData(string $data): ?array
    {
        if (! $this->esquemaDisponivel()) {
            return null;
        }
        $registro = $this->db->get_where(Os_calendario_operacional::TABELA, ['data' => $data])->row();

        return is_object($registro) ? (array) $registro : null;
    }

    private function tabelaExiste(string $tabela): bool
    {
        if (! is_object($this->db)) {
            return false;
        }
        if (! array_key_exists($tabela, $this->tabelas)) {
            $this->tabelas[$tabela] = (bool) $this->db->table_exists($tabela);
        }

        return $this->tabelas[$tabela];
    }

    /** Valor de `configuracoes` — a autoridade do MapOS, não `get_config()`. */
    private function conf(string $chave): ?string
    {
        if ($this->config === null) {
            $this->config = [];
            if (is_object($this->db) && $this->tabelaExiste('configuracoes')) {
                foreach ($this->db->get('configuracoes')->result() as $linha) {
                    $this->config[(string) $linha->config] = (string) $linha->valor;
                }
            }
        }

        return array_key_exists($chave, $this->config) ? (string) $this->config[$chave] : null;
    }

    /** @param array<string,mixed> $linha */
    private function intColuna(array $linha, string $coluna): ?int
    {
        if (! array_key_exists($coluna, $linha) || $linha[$coluna] === null || $linha[$coluna] === '') {
            return null;
        }

        return (int) $linha[$coluna];
    }

    private function rotuloData(string $data): string
    {
        $normalizada = Os_compromisso_prazo::normalizarData($data);
        if ($normalizada === null) {
            return $data;
        }

        return (new DateTimeImmutable($normalizada, Os_compromisso_prazo::zona()))->format('d/m/Y');
    }
}
