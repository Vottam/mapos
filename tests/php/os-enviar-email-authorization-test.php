<?php

declare(strict_types=1);

/**
 * Regressão M-4 — autorização de os/enviar_email.
 *
 * Exercita o código real de autorização do painel sem servidor web, sem banco e
 * sem transporte de e-mail:
 *
 *  - Barreira 1 (gate de rota): application/config/permissions_map.php lido do
 *    disco, avaliado pelos métodos reais MY_Controller::regraDaRota() e
 *    MY_Controller::regraPermite(), com o blob de permissão no formato real
 *    (PHP serializado, semantics de Permission::checkPermission: só o valor
 *    exatamente 1 autoriza).
 *  - Barreira 2 (guarda do método): o corpo real de Os::enviar_email(), com
 *    os_model / mapos_model / usuarios_model falsificados em memória e o
 *    Email_model REAL protegido pelo email_fence_helper REAL. O $db é um spy:
 *    nenhum INSERT chega a disco e nenhuma conexão de rede é aberta.
 *
 * Casos:
 *   view-only  só vOs (auditor read-only)              -> DENIED nas duas barreiras
 *   editor     com eOs (capacidade legítima)           -> permitido, 0 e-mails reais (fence)
 *   no-perm    nenhuma flag de OS                      -> DENIED
 *   no-session sem grupo de permissão                  -> DENIED
 *   foreign-os OS inexistente / de outro registro      -> permitido atè o gate, 0 envio
 *   get-verb   acesso por GET com link                 -> DENIED (POST-only)
 *
 * A prova de enfileiramento roda o mesmo caminho com o fence do processo
 * temporariamente em ALLOW e $db falsificada, para mostrar que quando a
 * autorização passa exatamente UMA mensagem sintética (.invalid) seria
 * enfileirada, e que sem autorização nenhuma mensagem é criada.
 */

$raiz = getenv('MAPOS_ROOT') ? rtrim((string) getenv('MAPOS_ROOT'), '/') : dirname(__DIR__, 2);

if (! defined('BASEPATH')) {
    define('BASEPATH', $raiz . '/application/vendor/codeigniter/framework/system/');
}
if (! defined('APPPATH')) {
    define('APPPATH', $raiz . '/application/');
}
if (! defined('FCPATH')) {
    define('FCPATH', $raiz . '/');
}

$GLOBALS['LOG_INFO'] = [];
$GLOBALS['INSERTS_TOTAL'] = 0;

/* ------------------------------------------------------------------ *
 *  Falsificações mínimas do CodeIgniter 3.
 * ------------------------------------------------------------------ */

final class TestRedirect extends Exception
{
    public function __construct(public string $target)
    {
        parent::__construct('redirect: '.$target);
    }
}

if (! function_exists('redirect')) {
    function redirect($uri = '', $method = 'auto', $code = 302)
    {
        throw new TestRedirect((string) $uri);
    }
}

if (! function_exists('base_url')) {
    function base_url($uri = '')
    {
        return 'http://mapos.test/'.ltrim((string) $uri, '/');
    }
}

if (! function_exists('site_url')) {
    function site_url($uri = '')
    {
        return 'http://mapos.test/index.php/'.ltrim((string) $uri, '/');
    }
}

if (! function_exists('log_info')) {
    function log_info($task)
    {
        $GLOBALS['LOG_INFO'][] = (string) $task;
    }
}

if (! function_exists('log_message')) {
    function log_message($level, $message)
    {
        $GLOBALS['LOG_MESSAGES'][] = $level.': '.(string) $message;
    }
}

class CI_Controller
{
    public $load;
    public $config;
    public $session;
    public $input;
    public $uri;
    public $permission;
    public $router;
    public $output;
}

class CI_Model
{
    public $db;
}

/**
 * Query builder falso: só anota o que teria sido gravado. Nenhum socket,
 * nenhum arquivo, nenhuma tabela real.
 */
final class SpyDB extends CI_Model
{
    public array $inserts = [];

    public function insert($table, $data = [])
    {
        $GLOBALS['INSERTS_TOTAL']++;
        $this->inserts[] = ['table' => $table, 'data' => $data];

        return true;
    }

    public function affected_rows()
    {
        return 1;
    }
}

/* ------------------------------------------------------------------ *
 *  Carregamento das classes reais do painel (depois dos stubs do CI).
 * ------------------------------------------------------------------ */

require_once APPPATH . 'helpers/general_helper.php';
require_once APPPATH . 'helpers/email_fence_helper.php';
require_once APPPATH . 'libraries/Permission.php';
require_once APPPATH . 'core/MY_Controller.php';
require_once APPPATH . 'models/Email_model.php';
require_once APPPATH . 'controllers/Os.php';

/** Mesma semântica do Permission real, sem tocar no banco. */
final class PermissionProbe extends Permission
{
    public function __construct(private array $blob)
    {
    }

    public function checkPermission($idPermissao = null, $atividade = null)
    {
        if ($idPermissao == null || $atividade == null) {
            return false;
        }
        if ($this->blob === [] || ! array_key_exists($atividade, $this->blob)) {
            return false;
        }

        return $this->blob[$atividade] == 1;
    }
}

/** MY_Controller com o construtor do framework pulado; gate de rota preservado. */
final class GateProbe extends MY_Controller
{
    public function __construct(array $blob, array $mapa)
    {
        $this->permission = new PermissionProbe($blob);
        $this->session = new class($blob) {
            public function __construct(private array $blob)
            {
            }

            public function userdata($chave)
            {
                if ($chave === 'permissao') {
                    return $this->blob === [] ? null : 99;
                }

                return null;
            }
        };
        $this->config = new class($mapa) {
            public function __construct(private array $mapa)
            {
            }

            public function load($file, $fail = false, $js = false)
            {
                return false;
            }

            public function item($key)
            {
                return $key === 'permissions_map' ? $this->mapa : null;
            }
        };
        $this->input = new class {
            public function is_ajax_request()
            {
                return false;
            }
        };
    }

    /** @return array{regra:mixed,allowed:bool} */
    public function probe(string $controller, string $metodo): array
    {
        $mapa = (array) $this->config->item('permissions_map');
        $regra = $this->regraDaRota($mapa, $controller, $metodo);

        return ['regra' => $regra, 'allowed' => $this->regraPermite($regra)];
    }
}

/** Email_model real com o $db injetado, sem o construtor do CI. */
final class Email_model_spy extends Email_model
{
    public function __construct(SpyDB $db)
    {
        $this->db = $db;
    }
}

/** Os com as dependências de tela trocadas; enviar_email() é o corpo real. */
final class OsMailProbe extends Os
{
    public array $views = [];
    public SpyDB $spy;

    /** Props dinâmicas do CI no runtime real; declaradas para o teste isolado. */
    public $os_model;
    public $mapos_model;
    public $usuarios_model;
    public $email_model;
    public $produtos_model;
    public $equipamentos_model;

    public function __construct(array $blob, string $verb, ?string $segment3, bool $osExiste)
    {
        $this->spy = new SpyDB();

        $this->permission = new PermissionProbe($blob);
        $this->session = new class {
            public array $flash = [];

            public function userdata($chave)
            {
                return ['id_admin' => '7', 'nome_admin' => 'Tecnico de Teste', 'permissao' => 99][$chave] ?? null;
            }

            public function set_flashdata($chave, $valor)
            {
                $this->flash[$chave] = (string) $valor;
            }
        };
        $this->input = new class($verb) {
            public function __construct(private string $verb)
            {
            }

            public function method()
            {
                return $this->verb;
            }
        };
        $this->uri = new class($segment3) {
            public function __construct(private ?string $segment3)
            {
            }

            public function segment($n)
            {
                return $n === 3 ? $this->segment3 : false;
            }
        };

        $spy = $this->spy;
        $probe = $this;
        $this->load = new class($spy, $probe) {
            public function __construct(private SpyDB $spy, private OsMailProbe $probe)
            {
            }

            public function model($nome)
            {
                if ($nome === 'email_model') {
                    $this->probe->email_model = new Email_model_spy($this->spy);

                    return;
                }
                if (! isset($this->probe->{$nome})) {
                    $this->probe->{$nome} = null;
                }
            }

            public function view($view, $data = [], $return = false)
            {
                $this->probe->views[] = $view;

                return $return ? '<p>email-fake</p>' : null;
            }

            public function helper($helper)
            {
            }
        };

        $this->os_model = new class($osExiste) {
            public function __construct(private bool $osExiste)
            {
            }

            public function getById($id)
            {
                if (! $this->osExiste) {
                    return null;
                }

                return (object) [
                    'idOs' => (int) $id,
                    'email' => 'cliente-de-teste@example.invalid',
                    'nomeCliente' => 'Cliente de Teste',
                    'usuarios_id' => 7,
                ];
            }

            public function getProdutos($id)
            {
                return [];
            }

            public function getServicos($id)
            {
                return [];
            }
        };

        $this->mapos_model = new class {
            public function getEmitente()
            {
                return (object) ['email' => 'emitente-de-teste@example.invalid', 'nome' => 'Emitente de Teste'];
            }
        };

        $this->usuarios_model = new class {
            public function getById($id)
            {
                return (object) ['email' => 'tecnico-de-teste@example.invalid'];
            }
        };

        $this->data = ['configuration' => [
            'os_notification' => 'cliente',
            'email_automatico' => '0',
            'per_page' => 10,
        ]];
    }
}

/* ------------------------------------------------------------------ *
 *  Carregamento das classes reais do painel.
 * ------------------------------------------------------------------ */

require_once APPPATH . 'helpers/general_helper.php';
require_once APPPATH . 'helpers/email_fence_helper.php';
require_once APPPATH . 'libraries/Permission.php';
require_once APPPATH . 'core/MY_Controller.php';
require_once APPPATH . 'models/Email_model.php';
require_once APPPATH . 'controllers/Os.php';

/* ------------------------------------------------------------------ *
 *  Grupos de permissão sintéticos.
 * ------------------------------------------------------------------ */

function blob(array $ligadas): array
{
    $todas = ['vCliente', 'vProduto', 'vServico', 'vOs', 'vVenda', 'vGarantia', 'vArquivo', 'vLancamento', 'vCobranca',
        'aCliente', 'aProduto', 'aServico', 'aOs', 'aVenda', 'aGarantia', 'aArquivo', 'aLancamento', 'aCobranca',
        'eCliente', 'eProduto', 'eServico', 'eOs', 'eVenda', 'eGarantia', 'eArquivo', 'eLancamento', 'eCobranca',
        'dCliente', 'dProduto', 'dServico', 'dOs', 'dVenda', 'dGarantia', 'dArquivo', 'dLancamento', 'dCobranca',
        'rCliente', 'rProduto', 'rServico', 'rOs', 'rVenda', 'rFinanceiro',
        'cUsuario', 'cPermissao', 'cEmitente', 'cSistema', 'cEmail', 'cAuditoria', 'cBackup'];

    $out = [];
    foreach ($todas as $flag) {
        $out[$flag] = in_array($flag, $ligadas, true) ? 1 : 0;
    }

    return $out;
}

$mapaArquivo = $raiz . '/application/config/permissions_map.php';
$mapaLido = (static function (string $arquivo): array {
    $config = [];
    require $arquivo;

    return (array) ($config['permissions_map'] ?? []);
})($mapaArquivo);

$VIEW_ONLY = blob(['vCliente', 'vProduto', 'vServico', 'vOs', 'vVenda', 'vGarantia', 'vArquivo', 'vLancamento', 'vCobranca',
    'rCliente', 'rProduto', 'rServico', 'rOs', 'rVenda', 'rFinanceiro']);
$EDITOR = $VIEW_ONLY;
$EDITOR['eOs'] = 1;
$NONE = blob([]);
$NO_SESSION = [];

/* ------------------------------------------------------------------ *
 *  Execução dos casos.
 * ------------------------------------------------------------------ */

$casos = [
    ['view-only', $VIEW_ONLY, 'post', '1285', true],
    ['editor', $EDITOR, 'post', '1285', true],
    ['no-perm', $NONE, 'post', '1285', true],
    ['no-session', $NO_SESSION, 'post', '1285', true],
    ['foreign-os', $EDITOR, 'post', '999999', false],
    ['get-verb', $EDITOR, 'get', '1285', true],
];

$linhas = [];
$falhaFatal = false;

foreach ($casos as [$nome, $b, $verb, $idOs, $osExiste]) {
    $gate = (new GateProbe($b, $mapaLido))->probe('Os', 'enviar_email');

    $controller = new OsMailProbe($b, $verb, $idOs, $osExiste);
    $destino = null;
    $erro = null;
    try {
        $controller->enviar_email();
    } catch (TestRedirect $e) {
        $destino = $e->target;
    } catch (Throwable $e) {
        $erro = get_class($e).': '.$e->getMessage();
        $falhaFatal = true;
    }

    $flashErro = $controller->session->flash['error'] ?? null;

    $linhas[] = [
        'case' => $nome,
        'route_rule' => $gate['regra'],
        'route_gate_allows' => $gate['allowed'],
        'method_guard_denied' => is_string($flashErro) && str_contains($flashErro, 'permissão'),
        'reached_send_path' => in_array('os/emails/os', $controller->views, true),
        'email_queue_inserts' => count($controller->spy->inserts),
        'recipients' => array_map(static fn ($i) => $i['data']['to'] ?? null, $controller->spy->inserts),
        'redirect' => $destino,
        'flash_error' => $flashErro,
        'runtime_error' => $erro,
    ];
}

/* ------------------------------------------------------------------ *
 *  Contrato mapa <-> método.
 * ------------------------------------------------------------------ */

$corpoMetodo = (static function (string $arquivo): string {
    $src = file($arquivo);
    $inicio = null;
    foreach ($src as $i => $l) {
        if (preg_match('/^    public function enviar_email\s*\(/', $l)) {
            $inicio = $i;
            break;
        }
    }
    if ($inicio === null) {
        return '';
    }
    $fim = count($src);
    for ($i = $inicio + 1; $i < count($src); $i++) {
        if (preg_match('/^    (public|private|protected) function /', $src[$i])) {
            $fim = $i;
            break;
        }
    }

    return implode('', array_slice($src, $inicio, $fim - $inicio));
})($raiz . '/application/controllers/Os.php');

$contrato = [
    'map_rule_is_eOs' => ($mapaLido['Os']['enviar_email'] ?? null) === 'eOs',
    'method_checks_eOs' => str_contains($corpoMetodo, "userdata('permissao'), 'eOs'"),
    'method_does_not_check_vOs' => ! str_contains($corpoMetodo, "'vOs'"),
    'method_requires_post' => (bool) preg_match("/input->method\(\)\s*!==\s*'post'/", $corpoMetodo),
];

/* ------------------------------------------------------------------ *
 *  Auditoria de contornos: nenhuma rota mapeada só com flags de
 *  visualização/relatório pode enfileirar e-mail.
 * ------------------------------------------------------------------ */

/**
 * Extrai o corpo de um método por balanceamento de chaves (regex não-anchored
 * falha em corpos aninhados). Retorna null quando o método não existe no arquivo.
 */
function corpoDoMetodo(string $src, string $metodo): ?string
{
    if (! preg_match('/(public|private|protected)\s+function\s+'.preg_quote($metodo, '/').'\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $abre = strpos($src, '{', $m[0][1] + strlen($m[0][0]));
    if ($abre === false) {
        return null;
    }
    $nivel = 0;
    for ($i = $abre; $i < strlen($src); $i++) {
        if ($src[$i] === '{') {
            $nivel++;
        } elseif ($src[$i] === '}') {
            $nivel--;
            if ($nivel === 0) {
                return substr($src, $abre, $i - $abre + 1);
            }
        }
    }

    return null;
}

$rotasDeVisualizacaoComEmail = [];
$rotasAuditadas = 0;
$rotasDeLeituraNoMapa = 0;
$corposLidos = 0;
foreach ($mapaLido as $nomeController => $metodos) {
    $arquivo = APPPATH . 'controllers/' . $nomeController . '.php';
    if (! is_file($arquivo) || ! is_array($metodos)) {
        continue;
    }
    $src = file_get_contents($arquivo);
    foreach ($metodos as $nomeMetodo => $regra) {
        $rotasAuditadas++;
        if (is_string($regra)) {
            $flags = [$regra];
        } elseif (is_array($regra)) {
            $flags = array_values($regra['todas'] ?? $regra);
        } else {
            continue;
        }
        $flags = array_values(array_filter($flags, 'is_string'));
        if ($flags === []) {
            continue;
        }
        $soLeitura = true;
        foreach ($flags as $f) {
            if (! preg_match('/^[vr]/', $f)) {
                $soLeitura = false;
                break;
            }
        }
        if (! $soLeitura) {
            continue;
        }
        $rotasDeLeituraNoMapa++;
        $corpo = corpoDoMetodo($src, (string) $nomeMetodo);
        if ($corpo === null) {
            continue;
        }
        $corposLidos++;
        if (preg_match('/email_queue|enviarOsPorEmail|email_model->add|->send\(|send_queue/', $corpo)) {
            $rotasDeVisualizacaoComEmail[] = strtolower((string) $nomeController).'/'.$nomeMetodo;
        }
    }
}

/* ------------------------------------------------------------------ *
 *  Prova de enfileiramento no caminho autorizado (sem disco, sem rede).
 *
 *  O fence do STAGING é duplamente fail-closed: bloqueia tanto por
 *  STAGING_EMAIL_EXTERNAL_DELIVERY=FORBIDDEN quanto por APP_ENVIRONMENT
 *  != production. Para separar a AUTORIZAÇÃO do FENCE, a prova abaixo roda
 *  o mesmo caminho com as duas variáveis forçadas no processo de teste; o
 *  único destino possível continua sendo o SpyDB em memória, pois nenhuma
 *  conexão de banco é aberta e MY_Email/SMTP nunca são carregados.
 * ------------------------------------------------------------------ */

$envAnterior = ['APP_ENVIRONMENT' => getenv('APP_ENVIRONMENT'), 'STAGING_EMAIL_EXTERNAL_DELIVERY' => getenv('STAGING_EMAIL_EXTERNAL_DELIVERY')];
putenv('APP_ENVIRONMENT=production');
$_ENV['APP_ENVIRONMENT'] = 'production';
putenv('STAGING_EMAIL_EXTERNAL_DELIVERY=ALLOW');
$_ENV['STAGING_EMAIL_EXTERNAL_DELIVERY'] = 'ALLOW';
$GLOBALS['INSERTS_TOTAL'] = 0;

$autorizado = new OsMailProbe($EDITOR, 'post', '1285', true);
try {
    $autorizado->enviar_email();
} catch (TestRedirect $e) {
}
$provaPermitido = [
    'inserts' => count($autorizado->spy->inserts),
    'table' => $autorizado->spy->inserts[0]['table'] ?? null,
    'to' => $autorizado->spy->inserts[0]['data']['to'] ?? null,
    'status' => $autorizado->spy->inserts[0]['data']['status'] ?? null,
];

$naoPermitido = new OsMailProbe($VIEW_ONLY, 'post', '1285', true);
try {
    $naoPermitido->enviar_email();
} catch (TestRedirect $e) {
}
$provaNegado = ['inserts' => count($naoPermitido->spy->inserts)];

$semGrupo = new OsMailProbe($NONE, 'post', '1285', true);
try {
    $semGrupo->enviar_email();
} catch (TestRedirect $e) {
}
$provaSemGrupo = ['inserts' => count($semGrupo->spy->inserts)];

// Restauração imediata: o processo de teste não pode continuar simulando produção.
foreach ($envAnterior as $chave => $valor) {
    if ($valor === false) {
        putenv($chave);
        unset($_ENV[$chave]);
    } else {
        putenv($chave.'='.$valor);
        $_ENV[$chave] = $valor;
    }
}
$fenceRestaurado = mapos_email_external_delivery_forbidden();


/* ------------------------------------------------------------------ *
 *  Asserções.
 * ------------------------------------------------------------------ */

$erros = [];

$esperado = [
    'view-only' => ['route_gate_allows' => false, 'method_guard_denied' => true, 'reached_send_path' => false, 'email_queue_inserts' => 0],
    'editor' => ['route_gate_allows' => true, 'method_guard_denied' => false, 'reached_send_path' => true, 'email_queue_inserts' => 0],
    'no-perm' => ['route_gate_allows' => false, 'method_guard_denied' => true, 'reached_send_path' => false, 'email_queue_inserts' => 0],
    'no-session' => ['route_gate_allows' => false, 'method_guard_denied' => true, 'reached_send_path' => false, 'email_queue_inserts' => 0],
    'foreign-os' => ['route_gate_allows' => true, 'method_guard_denied' => false, 'reached_send_path' => false, 'email_queue_inserts' => 0],
    'get-verb' => ['route_gate_allows' => true, 'method_guard_denied' => false, 'reached_send_path' => false, 'email_queue_inserts' => 0],
];

foreach ($esperado as $nome => $espera) {
    $linha = null;
    foreach ($linhas as $l) {
        if ($l['case'] === $nome) {
            $linha = $l;
            break;
        }
    }
    if ($linha === null) {
        $erros[] = "caso '$nome' ausente";
        continue;
    }
    if ($linha['runtime_error'] !== null) {
        $erros[] = "caso '$nome': erro em runtime ".$linha['runtime_error'];
    }
    foreach ($espera as $campo => $valor) {
        if ($linha[$campo] !== $valor) {
            $erros[] = sprintf("caso '%s': %s esperado %s, obtido %s", $nome, $campo, var_export($valor, true), var_export($linha[$campo], true));
        }
    }
}

foreach ($contrato as $campo => $valor) {
    if ($valor !== true) {
        $erros[] = "contrato: $campo falso";
    }
}

if ($rotasDeVisualizacaoComEmail !== []) {
    $erros[] = 'rotas de visualizacao que enfileiram email: '.implode(',', $rotasDeVisualizacaoComEmail);
}

if ($provaPermitido['inserts'] !== 1 || $provaPermitido['table'] !== 'email_queue') {
    $erros[] = 'caminho autorizado nao enfileirou 1 mensagem: '.json_encode($provaPermitido);
}
if ($provaNegado['inserts'] !== 0) {
    $erros[] = 'caminho negado enfileirou '.(int) $provaNegado['inserts'].' mensagem(ns)';
}

foreach ([$provaPermitido['to']] as $destino) {
    if (! is_string($destino) || stripos($destino, '.invalid') === false) {
        $erros[] = 'destino nao sintetico: '.var_export($destino, true);
    }
}
foreach ($linhas as $l) {
    foreach ($l['recipients'] as $r) {
        if (is_string($r) && stripos($r, '.invalid') === false) {
            $erros[] = 'destino nao sintetico em '.$l['case'].': '.$r;
        }
    }
}
foreach ($GLOBALS['LOG_INFO'] as $entrada) {
    if (preg_match('/@[a-z0-9.-]+\.[a-z]{2,}/i', $entrada, $m) && stripos($m[0], '.invalid') === false) {
        $erros[] = 'log com destino real: '.$entrada;
    }
}
if ($GLOBALS['INSERTS_TOTAL'] > 1) {
    $erros[] = 'mais de um INSERT simulado no processo de teste: '.$GLOBALS['INSERTS_TOTAL'];
}

fwrite(STDOUT, json_encode([
    'php' => PHP_VERSION,
    'fence_effective_at_start' => [
        'APP_ENVIRONMENT' => getenv('APP_ENVIRONMENT') ?: '(unset)',
        'STAGING_EMAIL_EXTERNAL_DELIVERY' => getenv('STAGING_EMAIL_EXTERNAL_DELIVERY') ?: '(unset)',
    ],
    'cases' => $linhas,
    'contract' => $contrato,
    'bypass_audit_coverage' => [
        'map_routes_scanned' => $rotasAuditadas,
        'read_only_routes' => $rotasDeLeituraNoMapa,
        'read_only_bodies_read' => $corposLidos,
    ],
    'view_only_routes_that_enqueue_email' => $rotasDeVisualizacaoComEmail,
    'enqueue_proof_authorized_fence_off' => $provaPermitido,
    'enqueue_proof_view_only_fence_off' => $provaNegado,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

if ($falhaFatal || $erros !== []) {
    foreach ($erros as $e) {
        fwrite(STDERR, "FAIL $e\n");
    }
    exit(1);
}

fwrite(STDOUT, 'PASS os/enviar_email authorization regression ('.count($esperado)." cases + contract + bypass audit + enqueue proof)\n");
exit(0);
