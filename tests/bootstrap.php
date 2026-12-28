<?php

/**
 * Bootstrap da suíte de testes.
 *
 * Sobe o mínimo do CodeIgniter 3 necessário para exercitar classes de
 * application/ sem servidor web e sem banco externo: as constantes de path,
 * o Query Builder e o SQLite em memória.
 *
 * Diferenças em relação ao CI real, todas deliberadas e restritas ao teste:
 *
 * - get_instance() devolve uma instância falsa. O caminho de erro do
 *   Query Builder (display_error -> Lang -> get_instance()->load) exige a
 *   superinstância, que só existe sob requisição HTTP.
 * - O driver SQLite não conhece FOR UPDATE (MySQL), que o fork usa dentro das
 *   transações de OS e vendas. maposTestDatabase() devolve um proxy que remove
 *   a cláusula antes de executar. A produção roda mysqli e mantém o bloqueio;
 *   nenhuma asserção desta suíte depende de bloqueio de linha.
 * - library('form_validation') devolve um validador mínimo que lê as regras do
 *   application/config/form_validation.php real e aplica apenas os operadores
 *   usados pelos grupos exercitados. Não é o CI_Form_validation completo: o
 *   original precisa de lang, hooks e da instância real do framework.
 * - O $_ENV é populado com valores de teste; nenhuma credencial real é lida.
 */

if (! defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/application/');
}
if (! defined('BASEPATH')) {
    define('BASEPATH', APPPATH . 'vendor/codeigniter/framework/system/');
}
if (! defined('FCPATH')) {
    define('FCPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
if (! defined('ENVIRONMENT')) {
    define('ENVIRONMENT', 'testing');
}

// Chaves lidas pelo application/config/config.php sem fallback. Valores de
// teste: nenhum segredo real, nada vem de arquivo.
foreach ([
    'APP_BASEURL' => 'http://mapos.test/',
    'APP_NAME' => 'Map-OS Test',
    'APP_SUBNAME' => '',
    'APP_CHARSET' => 'UTF-8',
    'APP_TIMEZONE' => 'America/Sao_Paulo',
    'APP_COMPRESS_OUTPUT' => 'false',
    'APP_PROXY_IPS' => '',
    'APP_ENCRYPTION_KEY' => 'test-key-not-a-secret',
    'APP_CSRF_PROTECTION' => 'false',
    'APP_CSRF_TOKEN_NAME' => 'MAPOS_TOKEN',
    'APP_CSRF_COOKIE_NAME' => 'MAPOS_COOKIE',
    'APP_CSRF_EXPIRE' => '7200',
    'APP_CSRF_REGENERATE' => 'true',
    'APP_SESS_DRIVER' => 'database',
    'APP_SESS_COOKIE_NAME' => 'mapos_test_session',
    'APP_SESS_EXPIRATION' => '7200',
    'APP_SESS_MATCH_IP' => 'false',
    'APP_SESS_REGENERATE_DESTROY' => 'true',
    'APP_SESS_SAVE_PATH' => '',
    'APP_SESS_TIME_TO_UPDATE' => '300',
    'APP_COOKIE_HTTPONLY' => 'true',
    'APP_COOKIE_SECURE' => 'false',
    'APP_COOKIE_PATH' => '/',
    'GLOBAL_XSS_FILTERING' => 'false',
    'API_ENABLED' => 'false',
    'API_TOKEN_EXPIRE_TIME' => '3600',
    'API_JWT_KEY' => 'test-key-not-a-secret',
    'IMPRIMIR_ANEXOS' => 'false',
    'WHOOPS_ERROR_PAGE_ENABLED' => 'false',
    'DB_DSN' => '',
    'DB_HOSTNAME' => '',
    'DB_USERNAME' => '',
    'DB_PASSWORD' => '',
    'DB_DATABASE' => ':memory:',
    'DB_DRIVER' => 'sqlite3',
    'DB_PREFIX' => '',
    'DB_CHARSET' => 'utf8',
    'DB_COLLATION' => 'utf8_general_ci',
    'EMAIL_PROTOCOL' => '',
    'EMAIL_SMTP_HOST' => '',
    'EMAIL_SMTP_PORT' => '',
    'EMAIL_SMTP_CRYPTO' => '',
    'EMAIL_SMTP_USER' => '',
    'EMAIL_SMTP_PASS' => '',
    'EMAIL_VALIDATE' => 'false',
] as $chave => $valor) {
    $_ENV[$chave] ??= $valor;
    putenv($chave . '=' . $valor);
}

if (! class_exists('CI_Controller', false)) {
    class CI_Controller {}
}
if (! class_exists('MY_Controller', false)) {
    /**
     * Base real dos controllers é application/core/MY_Controller.php. O harness
     * só precisa do contrato usado pelos métodos sob teste: permite() delega à
     * Permission, exatamente como no arquivo real (linha 423).
     */
    class MY_Controller extends CI_Controller
    {
        public $data = [];

        protected function permite(string $permissao): bool
        {
            return (bool) $this->permission->checkPermission($this->session->userdata('permissao'), $permissao);
        }
    }
}
if (! class_exists('CI_Model', false)) {
    /**
     * Modelo base do teste: $db injetável e $load via __get, como o CI_Model
     * real faz com get_instance()->load.
     */
    class CI_Model
    {
        /** @var object */
        public $db;

        public function __construct()
        {
        }

        /**
         * Resolve $load e as propriedades da superinstância sob demanda. Não
         * memoiza em $this: atribuir a um nome não declarado criaria propriedade
         * dinâmica (deprecada no PHP 8.2+) e, se declarada, desligaria o __get.
         */
        public function __get($chave)
        {
            if ($chave === 'load') {
                return maposTestLoader();
            }

            $ci = get_instance();

            return $ci ? ($ci->{$chave} ?? null) : null;
        }
    }
}
if (! class_exists('CI_Migration', false)) {
    class CI_Migration
    {
        /** @var object */
        public $db;
    }
}

require_once APPPATH . 'vendor/autoload.php';
require_once BASEPATH . 'core/Common.php';
require_once BASEPATH . 'database/DB.php';

/**
 * Aquecimento do cache de citação de identificadores do CodeIgniter 3.
 *
 * CAUSA RAIZ (medida, não hipótese): `CI_DB_driver::escape_identifiers()` monta seu
 * `static $preg_ec` uma única vez POR PROCESSO, a partir do `_escape_char` do objeto
 * que chamou primeiro (application/vendor/codeigniter/framework/system/database/
 * DB_driver.php:1417-1436). O harness cria SQLite (`maposTestDatabase()`) e depois a
 * integração MySQL cria um handle `CI_DB_mysqli_driver` legítimo — a classe e o
 * `_escape_char` estão corretos — mas a citação continua sendo a do SQLite. O SQL
 * ``SELECT ... FROM "os_compromissos"`` contra MySQL 8.4 devolve 1064, e o
 * `db_debug=true` derruba o processo (`Premature end of PHP process`).
 *
 * Instanciar o driver MySQLi aqui fixa o cache no delimitador correto. Nenhuma
 * conexão é aberta: o construtor do CI3 apenas copia os parâmetros, sem `initialize()`.
 * O inverso continua válido porque o SQLite aceita crase em identificadores, então a
 * suíte pura mantém o comportamento (medido em evidence/RUNNER-ISOLATION-FIX.md).
 *
 * Isto é correção de HARNESS de teste. Nenhuma regra comercial, nenhuma suíte de
 * feature e nenhum arquivo do framework são alterados.
 */
if (! isset($GLOBALS['__mapos_test_db'])) {
    require_once BASEPATH . 'database/DB_driver.php';
    require_once BASEPATH . 'database/DB_query_builder.php';
    if (! class_exists('CI_DB', false)) {
        eval('class CI_DB extends CI_DB_query_builder {}');
    }
    require_once BASEPATH . 'database/drivers/mysqli/mysqli_driver.php';
    if (class_exists('CI_DB_mysqli_driver', false)) {
        $__mapos_warm = new CI_DB_mysqli_driver(['database' => 'mapos_harness_warm', 'char_set' => 'utf8', 'dbcollat' => 'utf8_general_ci']);
        // Força a montagem do estático com a crase ANTES de qualquer SQLite.
        $__mapos_warm->protect_identifiers('os_compromissos');
        unset($__mapos_warm);
    }
}

if (! function_exists('log_message')) {
    function log_message($level, $message, $php_error = false): void
    {
    }
}

if (! function_exists('show_error')) {
    function show_error($message, $status_code = 500, $heading = 'Erro')
    {
        throw new RuntimeException($heading . ': ' . $message);
    }
}

/**
 * Validador mínimo para os grupos de application/config/form_validation.php.
 *
 * Só os operadores usados pelos grupos exercitados pela suíte. A fonte das
 * regras é o arquivo real de configuração: se uma regra mudar no app, o teste
 * acompanha — não há lista duplicada no harness.
 */
class MaposTestFormValidation
{
    /** @var array<string,string> */
    private array $erros = [];

    private ?string $grupo = null;

    public function __construct(private array $regras)
    {
    }

    public function set_data(array $dados): void
    {
        $_POST = array_merge($_POST, $dados);
    }

    public function run($grupo = ''): bool
    {
        $this->erros = [];
        $this->grupo = is_string($grupo) && $grupo !== '' ? $grupo : 'default';

        $conjunto = $this->regras[$this->grupo] ?? null;
        if ($conjunto === null) {
            // Sem grupo configurado o CI real validaria 'default'; no harness a
            // ausência é um erro de teste explícito, nunca um "passou de favor".
            throw new RuntimeException('Grupo de validação ausente no config: ' . $this->grupo);
        }

        foreach ($conjunto as $regra) {
            $campo = $regra['field'];
            $rotulo = $regra['label'] ?? $campo;
            $valor = $_POST[$campo] ?? null;
            $valor = is_scalar($valor) ? (string) $valor : '';

            foreach (explode('|', (string) ($regra['rules'] ?? '')) as $op) {
                $op = trim($op);
                if ($op === '' || $op === 'trim' || $op === 'strip_tags') {
                    continue;
                }
                if (preg_match('/^([a-z_]+)(?:\[(.+)\])?$/', $op, $m)) {
                    $nome = $m[1];
                    $par = $m[2] ?? null;
                    if (! $this->aplicar($nome, $valor, $par)) {
                        $this->erros[$campo] = $rotulo . ': regra ' . $op . ' falhou.';
                        break;
                    }
                }
            }
        }

        return $this->erros === [];
    }

    private function aplicar(string $nome, string $valor, ?string $par): bool
    {
        switch ($nome) {
            case 'required':
                return trim($valor) !== '';
            case 'integer':
                return (string) (int) $valor === trim($valor) || is_numeric($valor) && (float) $valor === floor((float) $valor);
            case 'numeric':
                return is_numeric($valor);
            case 'greater_than':
                return is_numeric($valor) && (float) $valor > (float) $par;
            case 'greater_than_equal_to':
                return is_numeric($valor) && (float) $valor >= (float) $par;
            case 'less_than':
                return is_numeric($valor) && (float) $valor < (float) $par;
            case 'max_length':
                return mb_strlen($valor) <= (int) $par;
            case 'min_length':
                return mb_strlen($valor) >= (int) $par;
            case 'valid_email':
                return filter_var($valor, FILTER_VALIDATE_EMAIL) !== false;
            case 'alpha_numeric':
                return (bool) preg_match('/^[a-z0-9]+$/i', $valor);
            case 'xss_clean':
                return true;
            default:
                throw new RuntimeException('Operador de validação não implementado no harness: ' . $nome);
        }
    }

    public function error_array(): array
    {
        return $this->erros;
    }

    public function error_string($campo = '')
    {
        return $campo === '' ? implode(' ', $this->erros) : ($this->erros[$campo] ?? '');
    }
}

/**
 * Loader dos controllers sob teste.
 *
 * $controller é o dono: model() e library() publicam os fakes/validadores nele,
 * exatamente como o CI_Loader faz com a superinstância.
 */
class MaposTestLoader
{
    /** @var array<string,bool> */
    private array $helpers = [];

    /** @var list<string> */
    public array $models = [];

    /** @var list<string> */
    public array $libraries = [];

    /** Propriedades criadas por model()/library(), para o teste conferir. */
    public array $publicados = [];

    /**
     * @param object|null       $controller dono das propriedades
     * @param callable|null     $post       fn(?string): leitura do POST
     * @param callable|null     $modelo     fn(string $nome): ?object fake/real
     */
    public function __construct(
        private $controller = null,
        private $post = null,
        private $modelo = null,
    ) {
    }

    public function helper($helpers): void
    {
        foreach ((array) $helpers as $nome) {
            if (isset($this->helpers[$nome])) {
                continue;
            }
            $arquivo = APPPATH . 'helpers/' . $nome . '_helper.php';
            if (is_file($arquivo)) {
                require_once $arquivo;
            }
            $this->helpers[$nome] = true;
        }
    }

    public function model($nome): void
    {
        $nome = (string) $nome;
        $this->models[] = $nome;
        if ($this->controller === null) {
            return;
        }
        $propriedade = strtolower($nome[0]) . substr($nome, 1);
        if (isset($this->controller->{$propriedade})) {
            return; // o teste já injetou o fake
        }
        $objeto = $this->modelo ? ($this->modelo)($nome) : null;
        if ($objeto === null) {
            // O CI_Loader real capitaliza o nome do model (ucfirst); o sistema de
            // arquivos é case-sensitive, então 'mapos_model' vira Mapos_model.php.
            $candidatos = [ucfirst($nome), $nome];
            foreach ($candidatos as $candidato) {
                $arquivo = APPPATH . 'models/' . $candidato . '.php';
                if (! is_file($arquivo)) {
                    continue;
                }
                require_once $arquivo;
                if (! class_exists($candidato, false)) {
                    continue;
                }
                $objeto = new $candidato();
                if (property_exists($candidato, 'db')) {
                    $objeto->db = maposTestDb();
                }
                break;
            }
        }
        if ($objeto !== null) {
            $this->controller->{$propriedade} = $objeto;
            $this->publicados[] = $propriedade;
        }
    }

    public function library($libs, $name = '', $params = null): void
    {
        foreach ((array) $libs as $lib) {
            $lib = (string) $lib;
            $this->libraries[] = $lib;
            if (strtolower($lib) === 'form_validation' && $this->controller !== null) {
                $this->controller->form_validation = $this->formValidation();
            }
        }
    }

    private function formValidation(): MaposTestFormValidation
    {
        $regras = [];
        $arquivo = APPPATH . 'config/form_validation.php';
        if (is_file($arquivo)) {
            // CI3 carrega config por include e lê a variável $config do escopo
            // (o arquivo não tem return). O include isolado numa closure não
            // contamina o escopo do harness.
            $config = [];
            (static function () use ($arquivo, &$config): void {
                include $arquivo;
            })();
            if (is_array($config)) {
                $regras = $config;
            }
        }
        $validador = new MaposTestFormValidation($regras);
        if (is_callable($this->post)) {
            // O validador lê $_POST; sincroniza com o POST do controller.
            $todo = ($this->post)(null);
            if (is_array($todo)) {
                $_POST = array_merge($_POST, $todo);
            }
        }

        return $validador;
    }

    public function vars($dados): void
    {
    }

    public function view($nome, $dados = [], $retornar = false)
    {
        $html = '<p>trecho</p>';
        if ($retornar) {
            return $html;
        }
        echo $html;
    }

    public function get_package_paths($append = null): array
    {
        return [FCPATH, APPPATH];
    }
}

/** Loader de um model isolado (sem controller): só helpers. */
function maposTestLoader(): MaposTestLoader
{
    static $loader = null;

    return $loader ??= new MaposTestLoader();
}

class MaposTestCiInstance
{
    public $load;

    /** Propriedades que o controller publica para os models (contrato CI real). */
    public $permission;

    public $session;

    public $data = [];

    /**
     * O config form_validation.php usa get_instance()->uri->segment(3) ao ser
     * carregado; no harness o segmento é nulo (nenhum teste depende dele).
     */
    public $uri;

    public function __construct()
    {
        $this->load = maposTestLoader();
        $this->uri = new class() {
            public function segment($n)
            {
                return null;
            }
        };
    }
}

$GLOBALS['__mapos_test_ci'] = null;

function maposTestInstance()
{
    return $GLOBALS['__mapos_test_ci'] ??= new MaposTestCiInstance();
}

if (! function_exists('get_instance')) {
    function get_instance()
    {
        return maposTestInstance();
    }
}

/**
 * Conexão de teste em SQLite na memória.
 *
 * FOR UPDATE (MySQL) é removido pelo proxy: o SQLite rejeita a cláusula e
 * bloqueio de linha não é o objeto destes testes.
 */
class MaposTestDbProxy
{
    public function __construct(private $db)
    {
    }

    public function __get($chave)
    {
        return $this->db->{$chave};
    }

    public function __set($chave, $valor): void
    {
        $this->db->{$chave} = $valor;
    }

    public function __isset($chave): bool
    {
        return isset($this->db->{$chave});
    }

    public function __call($metodo, $args)
    {
        if (($metodo === 'query' || $metodo === 'simple_query') && isset($args[0]) && is_string($args[0])) {
            $args[0] = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', $args[0]);
        }

        return $this->db->{$metodo}(...$args);
    }

    /** A conexão real, para asserções de baixo nível. */
    public function conexao()
    {
        return $this->db;
    }
}

$GLOBALS['__mapos_test_db'] = null;

function maposTestDb()
{
    return $GLOBALS['__mapos_test_db'];
}

function maposTestDatabase()
{
    $db = &DB([
        'dsn' => '', 'hostname' => '', 'username' => '', 'password' => '',
        'database' => ':memory:', 'dbdriver' => 'sqlite3', 'dbprefix' => '',
        'pconnect' => false, 'db_debug' => true, 'cache_on' => false,
        'cachedir' => '', 'char_set' => '', 'dbcollat' => '', 'swap_pre' => '',
        'encrypt' => false, 'compress' => false, 'stricton' => false,
        'failover' => [], 'port' => '',
    ]);
    $proxy = new MaposTestDbProxy($db);
    $GLOBALS['__mapos_test_db'] = $proxy;
    maposTestLoader()->publicados = [];

    return $proxy;
}

require_once APPPATH . 'helpers/general_helper.php';
require_once APPPATH . 'helpers/financeiro_helper.php';
require_once APPPATH . 'helpers/os_helper.php';
require_once APPPATH . 'helpers/vendas_helper.php';
require_once APPPATH . 'helpers/layout_helper.php';
require_once APPPATH . 'helpers/armazenamento_helper.php';
require_once APPPATH . 'helpers/listagem_helper.php';
require_once APPPATH . 'helpers/status_helper.php';
require_once APPPATH . 'helpers/clientes_helper.php';
require_once APPPATH . 'helpers/garantia_helper.php';
require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';
require_once APPPATH . 'helpers/js_helper.php';
require_once APPPATH . 'libraries/Permission.php';
require_once __DIR__ . '/MaposTestCase.php';

if (! function_exists('html_escape')) {
    function html_escape($var, bool $double_encode = true): string
    {
        return htmlspecialchars((string) $var, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $double_encode);
    }
}

require_once __DIR__ . '/../application/helpers/escape_helper.php';
require_once __DIR__ . '/../application/helpers/clientes_helper.php';
