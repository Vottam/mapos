<?php

/**
 * Valor efetivo dos payloads dos gateways (#3014).
 *
 * O total cobrado tem de ser o total que a tela mostra e que o model calcula.
 * Estes testes exercem o codigo real de MercadoPago, Asaas e GerencianetSdk
 * (application/libraries/Gateways) e interceptam o TRANSPORTE de cada SDK —
 * o HttpClient do Mercado Pago, o requester da Efi e o Connection do Asaas —
 * para ler o corpo que sairia para a internet. Nenhuma chamada de rede existe
 * aqui e nenhuma credencial real e usada: os tokens sao literais de teste e o
 * laboratorio roda com --network=none.
 *
 * A assersao de cada caso e quadrupla:
 *   A = total comercial esperado (numero escrito a mao no data provider);
 *   B = total calculado pelo model (Os_model/Vendas_model::totais);
 *   C = total apresentado pela aplicacao (dinheiro(), a expressao da view);
 *   D = valor no payload interceptado e o total gravado em cobrancas (centavos).
 */

require_once APPPATH . 'models/Os_model.php';
require_once APPPATH . 'models/Vendas_model.php';
require_once APPPATH . 'models/Cobrancas_model.php';
require_once APPPATH . 'models/Clientes_model.php';
require_once APPPATH . 'libraries/Gateways/BasePaymentGateway.php';
require_once APPPATH . 'libraries/Gateways/MercadoPago.php';
require_once APPPATH . 'libraries/Gateways/Asaas.php';
require_once APPPATH . 'libraries/Gateways/GerencianetSdk.php';

use PHPUnit\Framework\Attributes\DataProvider;

// log_info() e chamado por todas as gateways ao gravar a cobranca. O audit_helper
// real exige session/input/Audit_model; o OsTelaTest ja declara um no-op, entao o
// guard evita redeclaracao fatal em qualquer ordem de carregamento.
if (! function_exists('log_info')) {
    function log_info($task)
    {
    }
}

final class GatewayPayloadTest extends MaposTestCase
{
    /** @var list<array<string,mixed>> corpos que iriam ao gateway */
    private array $transporte = [];

    /** Resposta que o transporte falso do Mercado Pago devolve (status muda o fluxo). */
    public string $mpStatus = 'pending';

    public string $mpMetodoPagamento = 'bolbradesco';

    /** @var array<string,mixed>|null */
    private ?array $gatewaysConfig = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transporte = [];
        $this->mpStatus = 'pending';
        $this->mpMetodoPagamento = 'bolbradesco';
        // setHttpClient nao aceita null; um fake inofensivo evita qualquer cURL real.
        MercadoPago\MercadoPagoConfig::setHttpClient($this->httpClientMercadoPago());
        MercadoPago\MercadoPagoConfig::setAccessToken('token-de-teste-nao-secreto');
    }

    // ---------------------------------------------------------------- schema

    private function criarBanco(): void
    {
        $this->db->query('CREATE TABLE clientes (idClientes INTEGER PRIMARY KEY AUTOINCREMENT, nomeCliente TEXT, celular TEXT, telefone TEXT, contato TEXT, email TEXT, documento TEXT, rua TEXT, numero TEXT, bairro TEXT, cep TEXT, cidade TEXT, estado TEXT, complemento TEXT, asaas_id TEXT)');
        $this->db->query('CREATE TABLE usuarios (idUsuarios INTEGER PRIMARY KEY AUTOINCREMENT, nome TEXT, telefone TEXT, email TEXT, situacao INTEGER)');
        $this->db->query('CREATE TABLE garantias (idGarantias INTEGER PRIMARY KEY AUTOINCREMENT, refGarantia TEXT, textoGarantia TEXT)');
        $this->db->query('CREATE TABLE os (idOs INTEGER PRIMARY KEY AUTOINCREMENT, clientes_id INTEGER, usuarios_id INTEGER, garantias_id INTEGER, status TEXT, faturado INTEGER DEFAULT 0, valorTotal REAL DEFAULT 0, desconto REAL DEFAULT 0, valor_desconto REAL DEFAULT 0, tipo_desconto TEXT)');
        $this->db->query('CREATE TABLE produtos (idProdutos INTEGER PRIMARY KEY AUTOINCREMENT, descricao TEXT, precoCompra REAL, precoVenda REAL, estoque INTEGER)');
        $this->db->query('CREATE TABLE servicos (idServicos INTEGER PRIMARY KEY AUTOINCREMENT, nome TEXT, preco REAL)');
        $this->db->query('CREATE TABLE produtos_os (idProdutos_os INTEGER PRIMARY KEY AUTOINCREMENT, quantidade REAL, preco REAL, os_id INTEGER, produtos_id INTEGER, subTotal REAL, desconto REAL DEFAULT 0, tipo_desconto TEXT)');
        $this->db->query('CREATE TABLE servicos_os (idServicos_os INTEGER PRIMARY KEY AUTOINCREMENT, quantidade REAL, preco REAL, os_id INTEGER, servicos_id INTEGER, subTotal REAL, desconto REAL DEFAULT 0, tipo_desconto TEXT)');
        $this->db->query('CREATE TABLE vendas (idVendas INTEGER PRIMARY KEY AUTOINCREMENT, clientes_id INTEGER, usuarios_id INTEGER, lancamentos_id INTEGER, status TEXT, valorTotal REAL DEFAULT 0, desconto REAL DEFAULT 0, valor_desconto REAL DEFAULT 0, tipo_desconto TEXT)');
        $this->db->query('CREATE TABLE itens_de_vendas (idItens INTEGER PRIMARY KEY AUTOINCREMENT, subTotal REAL, quantidade REAL, preco REAL, vendas_id INTEGER, produtos_id INTEGER, desconto REAL DEFAULT 0, tipo_desconto TEXT)');
        $this->db->query('CREATE TABLE lancamentos (idLancamentos INTEGER PRIMARY KEY AUTOINCREMENT, vendas_id INTEGER, data_vencimento TEXT)');
        $this->db->query('CREATE TABLE cobrancas (idCobranca INTEGER PRIMARY KEY AUTOINCREMENT, charge_id TEXT, created_at TEXT, expire_at TEXT, message TEXT, payment_method TEXT, payment_url TEXT, status TEXT, total TEXT, barcode TEXT, link TEXT, payment_gateway TEXT, payment TEXT, pdf TEXT, vendas_id INTEGER, os_id INTEGER, clientes_id INTEGER)');

        $this->db->query("INSERT INTO clientes (nomeCliente, celular, telefone, email, documento, rua, numero, bairro, cep, cidade, estado, complemento, asaas_id) VALUES ('Ana Teste','11999998888','1133334444','ana@example.test','12345678901','Rua A','10','Centro','01000000','Sao Paulo','SP','ap 1','C-EXISTENTE')");
        $this->db->query("INSERT INTO usuarios (nome, situacao, telefone, email) VALUES ('Tecnico', 1, '1155556666', 'tec@example.test')");
        $this->db->query("INSERT INTO produtos (descricao, precoVenda) VALUES ('Tela', 100), ('Fonte', 79.90)");
        $this->db->query("INSERT INTO servicos (nome, preco) VALUES ('Mao de obra', 100), ('Hora tecnica', 80)");
    }

    /** @param list<array<string,mixed>> $produtos @param list<array<string,mixed>> $servicos */
    private function criarOs(array $produtos, array $servicos, array $colunas = []): int
    {
        $this->db->insert('os', $colunas + ['clientes_id' => 1, 'usuarios_id' => 1, 'status' => 'Aberto']);
        $id = (int) $this->db->insert_id();
        foreach ($produtos as $p) {
            $this->db->insert('produtos_os', $p + ['os_id' => $id, 'produtos_id' => 1]);
        }
        foreach ($servicos as $s) {
            $this->db->insert('servicos_os', $s + ['os_id' => $id, 'servicos_id' => 1]);
        }

        return $id;
    }

    /** @param list<array<string,mixed>> $itens */
    private function criarVenda(array $itens, array $colunas = []): int
    {
        $this->db->insert('vendas', $colunas + ['clientes_id' => 1, 'usuarios_id' => 1, 'status' => 'Aberto']);
        $id = (int) $this->db->insert_id();
        foreach ($itens as $i) {
            $this->db->insert('itens_de_vendas', $i + ['vendas_id' => $id, 'produtos_id' => 1]);
        }

        return $id;
    }

    // ------------------------------------------------------- superinstancia

    /** Instancia os models reais sobre o SQLite do teste (sem construtor do CI). */
    private function criarCi(): object
    {
        $ci = new stdClass();
        foreach (['Os_model', 'vendas_model', 'cobrancas_model', 'clientes_model'] as $classe) {
            $objeto = (new ReflectionClass($classe))->newInstanceWithoutConstructor();
            $objeto->db = $this->db;
            $ci->{$classe} = $objeto;
        }
        $ci->session = new class() {
            /** @var array<string,mixed> */
            public array $flash = [];

            public function set_flashdata($nome, $valor = null): void
            {
                if (is_array($nome)) {
                    $this->flash = array_merge($this->flash, $nome);
                } else {
                    $this->flash[$nome] = $valor;
                }
            }

            public function userdata($chave)
            {
                return null;
            }
        };
        $ci->config = new class($this->configGateways()) {
            public function __construct(private array $gateways)
            {
            }

            public function item($chave)
            {
                return $this->gateways[$chave] ?? null;
            }
        };

        return $ci;
    }

    /** @return array<string,mixed> */
    private function configGateways(): array
    {
        if ($this->gatewaysConfig === null) {
            $config = [];
            (static function () use (&$config) {
                include APPPATH . 'config/payment_gateways.php';
            })();
            $this->gatewaysConfig = $config['payment_gateways'];
        }

        return $this->gatewaysConfig;
    }

    /** B e C: o total do model, que e o mesmo numero que a view imprimiu no E2E. */
    private function totaisDaAplicacao(int $id, string $tipo): array
    {
        $ci = $this->criarCi();
        $model = $tipo === 'os' ? $ci->Os_model : $ci->vendas_model;
        $entity = $model->getById($id);
        $this->assertIsObject($entity, "documento $tipo#$id nao existe no banco de teste");

        return [$entity, $model->totais($entity)];
    }

    /**
     * Gateways reais com models reais e transporte falso. O construtor do CI e
     * pulado (leria credenciais de producao); os metodos sob teste sao os
     * herdados de BasePaymentGateway, sem alteracao.
     */
    private function gateway(string $nome): object
    {
        // A subclasse apenas declara $ci: as gateways reais usam o estilo CI3
        // (propriedade dinamica), deprecado no PHP 8.2+. Nenhum metodo e alterado.
        $gateway = self::reflexo($nome)->newInstanceWithoutConstructor();
        $gateway->ci = $this->criarCi();
        $config = $this->configGateways();

        if ($nome === 'MercadoPago') {
            (new ReflectionProperty($nome, 'mercadoPagoConfig'))->setValue($gateway, $config['MercadoPago']);
            MercadoPago\MercadoPagoConfig::setAccessToken('token-de-teste-nao-secreto');
            MercadoPago\MercadoPagoConfig::setHttpClient($this->httpClientMercadoPago());
        } elseif ($nome === 'Asaas') {
            (new ReflectionProperty($nome, 'asaasConfig'))->setValue($gateway, $config['Asaas']);
            (new ReflectionProperty($nome, 'asaasApi'))->setValue($gateway, $this->asaasEspiao());
        } elseif ($nome === 'GerencianetSdk') {
            (new ReflectionProperty($nome, 'gerenciaNetConfig'))->setValue($gateway, $config['GerencianetSdk']);
            (new ReflectionProperty($nome, 'gerenciaNetApi'))->setValue($gateway, new Efi\EfiPay(
                ['client_id' => 'fake', 'client_secret' => 'fake', 'sandbox' => true, 'timeout' => 5],
                $this->requesterEfi()
            ));
        } else {
            $this->fail('gateway desconhecida: ' . $nome);
        }

        return $gateway;
    }

    /** Chamado pelos transportes falsos. @param array<string,mixed> $entrada */
    public function registrarTransporte(array $entrada): void
    {
        $this->transporte[] = $entrada;
    }

    /** @return list<array<string,mixed>> */
    private function transporte(): array
    {
        return $this->transporte;
    }

    /** @return array<string,mixed> corpo JSON que o transporte falso devolve ao SDK */
    public function respostaMercadoPago(): array
    {
        return [
            'id' => 900001,
            'status' => $this->mpStatus,
            'payment_method_id' => $this->mpMetodoPagamento,
            'date_of_expiration' => '2026-12-20T10:00:00.000-03:00',
            'transaction_details' => ['external_resource_url' => 'https://mp.example.test/boleto'],
        ];
    }

    private function httpClientMercadoPago(): MercadoPago\Net\MPHttpClient
    {
        return new class($this) implements MercadoPago\Net\MPHttpClient {
            public function __construct(private GatewayPayloadTest $teste)
            {
            }

            public function send(MercadoPago\Net\MPRequest $request): MercadoPago\Net\MPResponse
            {
                $this->teste->registrarTransporte([
                    'sdk' => 'MercadoPago',
                    'uri' => $request->getUri(),
                    'method' => $request->getMethod(),
                    'body' => json_decode((string) $request->getPayload(), true),
                ]);

                return new MercadoPago\Net\MPResponse(201, $this->teste->respostaMercadoPago());
            }
        };
    }

    /** Espia no Connection real do SDK: post()/get() nunca chegam ao cURL. */
    private function asaasEspiao(): object
    {
        $connection = new class($this) extends CodePhix\Asaas\Connection {
            public function __construct(private GatewayPayloadTest $teste)
            {
                parent::__construct('chave-de-teste-nao-secreta', 'homologacao');
            }

            public function post($url, $params)
            {
                $this->teste->registrarTransporte(['sdk' => 'Asaas', 'uri' => $url, 'method' => 'POST', 'body' => $params]);

                return json_decode('{"id":"A-1","status":"PENDING","invoiceUrl":"https://asaas.example.test/i","bankSlipUrl":"https://asaas.example.test/b","dueDate":"2026-12-20","endDate":"2026-12-20","billingType":"BOLETO","url":"https://asaas.example.test/link","description":"desc"}');
            }

            public function get($url, $option = false, $custom = false)
            {
                return json_decode('{"data":[]}');
            }
        };

        return new class($connection) {
            public function __construct(private $connection)
            {
            }

            public function Cobranca()
            {
                return new CodePhix\Asaas\Cobranca($this->connection);
            }

            public function LinkPagamento()
            {
                return new CodePhix\Asaas\LinkPagamento($this->connection);
            }

            public function Cliente()
            {
                return new CodePhix\Asaas\Cliente($this->connection);
            }
        };
    }

    private function requesterEfi(): object
    {
        return new class($this) {
            public function __construct(private GatewayPayloadTest $teste)
            {
            }

            public function send(string $method, string $route, string $scope, array $body)
            {
                $this->teste->registrarTransporte(['sdk' => 'GerencianetSdk', 'uri' => $route, 'method' => $method, 'body' => $body]);

                return ['code' => 200, 'data' => ['charge_id' => 'E-1', 'status' => 'new', 'barcode' => '1 234', 'link' => 'https://efi.example.test/l', 'expire_at' => '2026-12-20', 'pdf' => ['charge' => 'https://efi.example.test/p'], 'payment' => 'boleto', 'payment_url' => 'https://efi.example.test/pay', 'message' => 'desc']];
            }
        };
    }

    /**
     * Reflexo de uma subclasse que so declara $ci (as gateways reais atribuem a
     * propriedade sem declarar, estilo CI3, deprecado no PHP 8.2+). Nenhum metodo
     * e sobrescrito: o codigo executado e o da aplicacao.
     */
    private static function reflexo(string $nome): \ReflectionClass
    {
        $classe = 'PayloadTestDuplicata_' . $nome;
        if (! class_exists($classe, false)) {
            eval('class ' . $classe . ' extends \\' . $nome . ' { public $ci; }');
        }

        return new \ReflectionClass($classe);
    }

    /** Chama o metodo protected da gateway real. */
    private function chamar(object $gateway, string $metodo, array $args)
    {
        return (new ReflectionMethod($gateway, $metodo))->invokeArgs($gateway, $args);
    }

    /** D: o valor monetario no ultimo corpo interceptado, na unidade do gateway. */
    private function valorDoPayload(string $sdk): float
    {
        $ultimo = end($this->transporte);
        $this->assertIsArray($ultimo, 'nenhum payload foi interceptado');
        $this->assertSame($sdk, $ultimo['sdk']);

        return match ($sdk) {
            'MercadoPago' => (float) ($ultimo['body']['transaction_amount'] ?? -1),
            'Asaas' => (float) ($ultimo['body']['value'] ?? -1),
            'GerencianetSdk' => (int) ($ultimo['body']['items'][0]['value'] ?? -1) / 100,
        };
    }

    /** D: o total gravado em cobrancas, sempre em centavos. */
    private function totalGravadoEmCentavos(): int
    {
        $linha = $this->db->query('SELECT total FROM cobrancas ORDER BY idCobranca DESC LIMIT 1')->row();
        $this->assertIsObject($linha, 'a cobranca nao foi gravada');

        return (int) $linha->total;
    }

    // ---------------------------------------------------------- oraculo A=B=C=D

    /**
     * @param list<array<string,mixed>> $itens
     * @param array<string,mixed>       $colunas
     */
    private function certificar(string $sdk, float $esperado, string $tipo, int $id, array $itens = [], array $colunas = [], string $metodo = 'boleto'): void
    {
        [, $totais] = $this->totaisDaAplicacao($id, $tipo);
        $centavos = (int) round($esperado * 100);
        $rotulo = $sdk . '/' . $tipo . '/' . $metodo;

        $this->assertSame(round($esperado, 2), $totais['total'], 'A (esperado a mao) == B (total do model) em ' . $rotulo . '.');
        $this->assertSame('R$ ' . number_format($esperado, 2, ',', '.'), dinheiro($totais['total']), 'C (total que a aplicacao apresenta) em ' . $rotulo . '.');

        $gateway = $this->gateway($sdk);
        try {
            $result = $this->chamar($gateway, $metodo === 'boleto' ? 'gerarCobrancaBoleto' : 'gerarCobrancaLink', [$id, $tipo]);
        } catch (Exception $e) {
            $this->fail(sprintf('%s lancou "%s" em vez de cobrar %s.', $rotulo, $e->getMessage(), dinheiro($esperado)));
        }

        $this->assertSame(round($esperado, 2), round($this->valorDoPayload($sdk), 2), 'D (payload) difere do total da aplicacao em ' . $rotulo . '.');
        $this->assertSame($centavos, $this->totalGravadoEmCentavos(), 'D (cobrancas.total em centavos) em ' . $rotulo . '.');
        $this->assertSame($centavos, (int) ($result['total'] ?? -1), 'D (retorno da gateway) em ' . $rotulo . '.');
    }

    /** @return array<string, array{0: float, 1: list<array<string,mixed>>, 2: list<array<string,mixed>>, 3: array<string,mixed>}> */
    public static function cenariosOs(): array
    {
        return [
            // A: 79,90 x 2 + 100,00 x 1,5 = 159,80 + 150,00 = 309,80
            'sem desconto com quantidade fracionada e centavos' => [309.80, [['quantidade' => 2, 'preco' => 79.90, 'subTotal' => 159.80]], [['quantidade' => 1.5, 'preco' => 100, 'subTotal' => 150]], []],
            // A: 300,00 - 30,00
            'desconto global em reais' => [270.00, [['quantidade' => 3, 'preco' => 100, 'subTotal' => 300]], [], ['desconto' => 30, 'tipo_desconto' => 'real', 'valor_desconto' => 270]],
            // A: 300,00 - 10%
            'desconto global em porcento' => [270.00, [['quantidade' => 3, 'preco' => 100, 'subTotal' => 300]], [], ['desconto' => 10, 'tipo_desconto' => 'porcento', 'valor_desconto' => 270]],
            // A: 99,99 - round(33,33% de 99,99) = 99,99 - 33,33 = 66,66
            'arredondamento monetario em porcento' => [66.66, [['quantidade' => 1, 'preco' => 99.99, 'subTotal' => 99.99]], [], ['desconto' => 33.33, 'tipo_desconto' => 'porcento', 'valor_desconto' => 66.66]],
            // A: item legado 160,00 com desconto 20,00 (subTotal 140,00); -10% = 126,00
            'desconto por item legado mais desconto global' => [126.00, [['quantidade' => 2, 'preco' => 80, 'subTotal' => 140, 'desconto' => 20, 'tipo_desconto' => 'real']], [], ['desconto' => 10, 'tipo_desconto' => 'porcento', 'valor_desconto' => 126]],
            // A: preco de linha zerado cai no cadastro (100,00 x 2)
            'preco de linha zerado usa o cadastro' => [200.00, [['quantidade' => 2, 'preco' => 0, 'subTotal' => 0]], [], []],
            // A: quantidade nula vale 1 (legado)
            'quantidade nula vale um' => [100.00, [['quantidade' => null, 'preco' => 100, 'subTotal' => null]], [], []],
            // A: servico sem preco na linha cai no preco do cadastro (100,00 x 3)
            'servico sem preco usa o cadastro' => [300.00, [], [['quantidade' => 3, 'preco' => null, 'subTotal' => null]], []],
            // A: OS faturada (politica ebec9d22): desconto em reais, total em valor_desconto
            'os faturada com desconto em reais' => [140.00, [['quantidade' => 1, 'preco' => 150, 'subTotal' => 150]], [], ['desconto' => 10, 'tipo_desconto' => 'real', 'valor_desconto' => 140, 'faturado' => 1]],
            // A: OS 1134 do staging: 120+399+25 + 200+190 = 934,00
            'os faturada sem desconto com varios itens' => [934.00, [['quantidade' => 1, 'preco' => 120, 'subTotal' => 120], ['quantidade' => 1, 'preco' => 399, 'subTotal' => 399], ['quantidade' => 1, 'preco' => 25, 'subTotal' => 25]], [['quantidade' => 1, 'preco' => 200, 'subTotal' => 200], ['quantidade' => 1, 'preco' => 190, 'subTotal' => 190]], ['faturado' => 1, 'valor_desconto' => 0]],
        ];
    }

    #[DataProvider('cenariosOs')]
    public function testMercadoPagoPayloadDaOs(float $esperado, array $produtos, array $servicos, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('MercadoPago', $esperado, 'os', $this->criarOs($produtos, $servicos, $colunas), $produtos, $colunas);
    }

    #[DataProvider('cenariosOs')]
    public function testAsaasPayloadDaOs(float $esperado, array $produtos, array $servicos, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('Asaas', $esperado, 'os', $this->criarOs($produtos, $servicos, $colunas), $produtos, $colunas);
    }

    #[DataProvider('cenariosOs')]
    public function testGerencianetPayloadDaOs(float $esperado, array $produtos, array $servicos, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('GerencianetSdk', $esperado, 'os', $this->criarOs($produtos, $servicos, $colunas), $produtos, $colunas);
    }

    /** @return array<string, array{0: float, 1: list<array<string,mixed>>, 2: array<string,mixed>}> */
    public static function cenariosVenda(): array
    {
        return [
            'venda sem desconto' => [300.00, [['quantidade' => 3, 'preco' => 100, 'subTotal' => 300]], []],
            'venda com desconto em reais' => [270.00, [['quantidade' => 3, 'preco' => 100, 'subTotal' => 300]], ['desconto' => 30, 'tipo_desconto' => 'real', 'valor_desconto' => 270]],
            'venda com desconto em porcento' => [270.00, [['quantidade' => 3, 'preco' => 100, 'subTotal' => 300]], ['desconto' => 10, 'tipo_desconto' => 'porcento', 'valor_desconto' => 270]],
            // A: subTotal legado 140,00 - 10% = 126,00
            'venda com desconto por item' => [126.00, [['quantidade' => 2, 'preco' => 80, 'subTotal' => 140, 'desconto' => 20, 'tipo_desconto' => 'real']], ['desconto' => 10, 'tipo_desconto' => 'porcento', 'valor_desconto' => 126]],
            'venda com centavos fracionados' => [66.66, [['quantidade' => 1, 'preco' => 99.99, 'subTotal' => 99.99]], ['desconto' => 33.33, 'tipo_desconto' => 'porcento', 'valor_desconto' => 66.66]],
        ];
    }

    #[DataProvider('cenariosVenda')]
    public function testMercadoPagoPayloadDaVenda(float $esperado, array $itens, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('MercadoPago', $esperado, 'venda', $this->criarVenda($itens, $colunas), $itens, $colunas);
    }

    #[DataProvider('cenariosVenda')]
    public function testAsaasPayloadDaVenda(float $esperado, array $itens, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('Asaas', $esperado, 'venda', $this->criarVenda($itens, $colunas), $itens, $colunas);
    }

    #[DataProvider('cenariosVenda')]
    public function testGerencianetPayloadDaVenda(float $esperado, array $itens, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('GerencianetSdk', $esperado, 'venda', $this->criarVenda($itens, $colunas), $itens, $colunas);
    }

    #[DataProvider('cenariosVenda')]
    public function testAsaasLinkDaVenda(float $esperado, array $itens, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('Asaas', $esperado, 'venda', $this->criarVenda($itens, $colunas), $itens, $colunas, 'link');
    }

    #[DataProvider('cenariosVenda')]
    public function testGerencianetLinkDaVenda(float $esperado, array $itens, array $colunas = []): void
    {
        $this->criarBanco();
        $this->certificar('GerencianetSdk', $esperado, 'venda', $this->criarVenda($itens, $colunas), $itens, $colunas, 'link');
    }

    // ------------------------------------------------------- particularidades

    public function testMercadoPagoNaoGeraLinkPelaApi(): void
    {
        $this->criarBanco();
        $id = $this->criarVenda([['quantidade' => 1, 'preco' => 100, 'subTotal' => 100]]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Mercado Pago não suporta gerar link pela API, apenas pelo painel!');
        $this->chamar($this->gateway('MercadoPago'), 'gerarCobrancaLink', [$id, 'venda']);
    }

    /**
     * A Efi recebe centavos inteiros e o Mercado Pago/Asaas recebem reais. 19,99
     * e o classico de ponto flutuante: nao pode sair 1998 nem mais de duas casas.
     */
    public function testContratoDeCentavosDeCadaGateway(): void
    {
        $this->criarBanco();
        $id = $this->criarOs([['quantidade' => 1, 'preco' => 19.99, 'subTotal' => 19.99]], []);

        $this->chamar($this->gateway('MercadoPago'), 'gerarCobrancaBoleto', [$id, 'os']);
        $mp = $this->transporte()[0]['body']['transaction_amount'];
        $this->assertSame(19.99, (float) $mp, 'Mercado Pago: transaction_amount.');
        $this->assertLessThanOrEqual(2, strlen(explode('.', (string) $mp)[1] ?? ''), 'Mercado Pago: no maximo duas casas decimais no payload.');
        $this->assertSame(1999, $this->totalGravadoEmCentavos());

        $this->chamar($this->gateway('Asaas'), 'gerarCobrancaBoleto', [$id, 'os']);
        $asaas = end($this->transporte)['body']['value'];
        $this->assertSame(19.99, (float) $asaas, 'Asaas: value.');
        $this->assertLessThanOrEqual(2, strlen(explode('.', (string) $asaas)[1] ?? ''), 'Asaas: no maximo duas casas decimais no payload.');

        $this->chamar($this->gateway('GerencianetSdk'), 'gerarCobrancaBoleto', [$id, 'os']);
        $this->assertSame(1999, end($this->transporte)['body']['items'][0]['value'], 'Efi/Gerencianet: centavos inteiros.');
    }

    /** Valor com tres casas: o payload sai em centavos, nao com fracao de centavo. */
    public function testValorComFracaoDeCentavoSaiArredondado(): void
    {
        $this->criarBanco();
        // 3 itens x 10,00 - desconto porcento 33,333% = 10,0001 -> centavo 1000.
        $id = $this->criarOs([['quantidade' => 3, 'preco' => 10, 'subTotal' => 30]], [], ['desconto' => 66.667, 'tipo_desconto' => 'porcento', 'valor_desconto' => 10]);
        [, $totais] = $this->totaisDaAplicacao($id, 'os');
        $esperado = $totais['total'];

        foreach (['MercadoPago', 'Asaas', 'GerencianetSdk'] as $sdk) {
            $this->transporte = [];
            $this->chamar($this->gateway($sdk), 'gerarCobrancaBoleto', [$id, 'os']);
            $enviado = $this->valorDoPayload($sdk);
            $this->assertSame(round($esperado, 2), round($enviado, 2), $sdk . ': payload em centavos.');
            $this->assertSame((int) round($enviado * 100), (int) round($esperado * 100), $sdk . ': o payload fecha em centavos inteiros.');
        }
    }

    /** A descricao enviada diz o tipo real do documento. */
    public function testDescricaoDoDocumentoNoPayload(): void
    {
        $this->criarBanco();
        $idOs = $this->criarOs([['quantidade' => 1, 'preco' => 100, 'subTotal' => 100]], []);
        $idVenda = $this->criarVenda([['quantidade' => 1, 'preco' => 100, 'subTotal' => 100]]);

        $this->chamar($this->gateway('MercadoPago'), 'gerarCobrancaBoleto', [$idOs, 'os']);
        $this->chamar($this->gateway('MercadoPago'), 'gerarCobrancaBoleto', [$idVenda, 'venda']);
        $this->assertSame('OS #' . $idOs, $this->transporte()[0]['body']['description'], 'Mercado Pago: OS.');
        $this->assertSame('Venda #' . $idVenda, $this->transporte()[1]['body']['description'], 'Mercado Pago: uma venda nao pode ser descrita como OS.');

        $this->chamar($this->gateway('Asaas'), 'gerarCobrancaBoleto', [$idVenda, 'venda']);
        $this->assertSame('Venda #' . $idVenda, end($this->transporte)['body']['description'], 'Asaas: venda.');

        $this->chamar($this->gateway('GerencianetSdk'), 'gerarCobrancaBoleto', [$idVenda, 'venda']);
        $this->assertSame('Venda #' . $idVenda, end($this->transporte)['body']['items'][0]['name'], 'Gerencianet: venda.');
    }

    /** Cliente Asaas: reusa o asaas_id gravado. */
    public function testAsaasReutilizaClienteExistente(): void
    {
        $this->criarBanco();
        $id = $this->criarOs([['quantidade' => 1, 'preco' => 100, 'subTotal' => 100]], []);
        $this->chamar($this->gateway('Asaas'), 'gerarCobrancaBoleto', [$id, 'os']);

        $this->assertSame(['/payments'], array_column($this->transporte(), 'uri'), 'cliente ja tem asaas_id: nenhuma chamada a /customers.');
        $this->assertSame('C-EXISTENTE', $this->transporte()[0]['body']['customer']);
    }

    /** Cliente Asaas: cria e grava o asaas_id quando nao existe. */
    public function testAsaasCriaClienteQuandoNaoHaAsaasId(): void
    {
        $this->criarBanco();
        $this->db->query('UPDATE clientes SET asaas_id = NULL');
        $id = $this->criarOs([['quantidade' => 1, 'preco' => 100, 'subTotal' => 100]], []);

        $result = $this->chamar($this->gateway('Asaas'), 'gerarCobrancaBoleto', [$id, 'os']);

        $this->assertSame('/customers', $this->transporte()[0]['uri']);
        $this->assertSame('Ana Teste', $this->transporte()[0]['body']['name']);
        $this->assertSame('/payments', $this->transporte()[1]['uri']);
        $this->assertSame('A-1', $this->transporte()[1]['body']['customer'], 'o cliente criado e usado na cobranca');
        $this->assertSame('A-1', $result['charge_id']);
        $this->assertSame(10000, $this->totalGravadoEmCentavos());
        $this->assertSame('A-1', $this->db->query('SELECT asaas_id FROM clientes WHERE idClientes = 1')->row()->asaas_id);
    }

    public function testGatewayRecusaDocumentoInexistente(): void
    {
        $this->criarBanco();
        foreach (['MercadoPago', 'Asaas', 'GerencianetSdk'] as $sdk) {
            $this->transporte = [];
            try {
                $this->chamar($this->gateway($sdk), 'gerarCobrancaBoleto', [9999, 'os']);
                $this->fail($sdk . ' deveria recusar uma OS inexistente.');
            } catch (Exception $e) {
                $this->assertStringContainsString('não existe', $e->getMessage(), $sdk);
                $this->assertSame([], $this->transporte(), $sdk . ' nao deve falar com a API');
            }
        }
    }

    public function testGatewayRecusaOsSemValor(): void
    {
        $this->criarBanco();
        $id = $this->criarOs([], []);
        foreach (['MercadoPago', 'Asaas', 'GerencianetSdk'] as $sdk) {
            $this->transporte = [];
            try {
                $this->chamar($this->gateway($sdk), 'gerarCobrancaBoleto', [$id, 'os']);
                $this->fail($sdk . ' deveria recusar valor zero.');
            } catch (Exception $e) {
                $this->assertMatchesRegularExpression('/Valor inválido|negativo ou zero/', $e->getMessage(), $sdk);
                $this->assertSame([], $this->transporte(), $sdk . ' nao deve falar com a API');
            }
        }
    }

    /** Cadastro incompleto nao pode virar chamada de gateway. */
    public function testGatewayRecusaClienteSemCadastro(): void
    {
        $this->criarBanco();
        $this->db->query("UPDATE clientes SET email = '', rua = '', documento = ''");
        $id = $this->criarOs([['quantidade' => 1, 'preco' => 100, 'subTotal' => 100]], []);

        foreach (['MercadoPago', 'Asaas', 'GerencianetSdk'] as $sdk) {
            $this->transporte = [];
            try {
                $this->chamar($this->gateway($sdk), 'gerarCobrancaBoleto', [$id, 'os']);
                $this->fail($sdk . ' deveria recusar cadastro incompleto.');
            } catch (Exception $e) {
                $this->assertStringContainsString('preencher os seguintes dados', $e->getMessage(), $sdk);
                $this->assertSame([], $this->transporte(), $sdk . ' nao deve falar com a API');
            }
        }
    }

    public function testTipoDeDocumentoInvalidoLanca(): void
    {
        $this->criarBanco();
        foreach (['MercadoPago', 'Asaas', 'GerencianetSdk'] as $sdk) {
            $this->transporte = [];
            try {
                $this->chamar($this->gateway($sdk), 'gerarCobrancaBoleto', [1, 'outro']);
                $this->fail($sdk . ' deveria recusar tipo de documento invalido.');
            } catch (Exception $e) {
                $this->assertStringContainsString('Tipo de entidade', $e->getMessage(), $sdk);
                $this->assertSame([], $this->transporte(), $sdk . ' nao deve falar com a API');
            }
        }
    }

    /**
     * Captura do Mercado Pago. `cobrancas.total` esta em CENTAVOS em todas as
     * gateways (a listagem divide por 100), mas a captura usava um heuristic
     * "> 1000" para escolher a unidade: uma cobranca de R$ 10,00 (1000 centavos)
     * seria capturada como R$ 1.000,00.
     */
    public function testCapturaMercadoPagoUsaOValorGravadoEmCentavos(): void
    {
        $this->criarBanco();
        $gateway = $this->gateway('MercadoPago');
        $this->mpStatus = 'authorized';
        $this->mpMetodoPagamento = 'pix';
        $this->db->insert('cobrancas', ['charge_id' => '777', 'status' => 'authorized', 'total' => '1000', 'payment_method' => 'boleto', 'os_id' => 1, 'clientes_id' => 1]);

        $this->chamar($gateway, 'confirmarPagamento', [1]);

        $captura = null;
        foreach ($this->transporte() as $envio) {
            if (($envio['method'] ?? '') === 'PUT') {
                $captura = $envio['body']['transaction_amount'] ?? null;
            }
        }
        $this->assertSame(10.0, (float) $captura, 'R$ 10,00 capturados, nao R$ 1.000,00.');
    }
}
