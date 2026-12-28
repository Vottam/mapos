<?php

require_once APPPATH . 'models/Os_model.php';
require_once APPPATH . 'controllers/Os.php';

// O audit_helper (log_info) e o url_helper não são carregados nos testes.
if (! function_exists('log_info')) {
    function log_info($task)
    {
    }
}

if (! function_exists('base_url')) {
    function base_url($uri = '')
    {
        return 'http://mapos.test/' . ltrim((string) $uri, '/');
    }
}

if (! function_exists('site_url')) {
    function site_url($uri = '')
    {
        return 'http://mapos.test/index.php/' . ltrim((string) $uri, '/');
    }
}

/**
 * Tela da OS (#2842): regras puras (itens, totais, desconto, faturamento,
 * WhatsApp), o model (histórico, itens da OS, PIX) e os endpoints JSON que a
 * tela chama sem recarregar.
 */
final class OsTelaTest extends MaposTestCase
{
    // --- Funções puras (os_helper) -------------------------------------

    public function testNumeroAceitaPontoVirgulaEMilhar(): void
    {
        $this->assertSame(49.9, osNumero('49.9'));
        $this->assertSame(49.9, osNumero('49,90'));
        $this->assertSame(1234.5, osNumero('1.234,50'));
        $this->assertSame(10.0, osNumero(10));
        $this->assertNull(osNumero(''));
        $this->assertNull(osNumero('abc'));
        $this->assertNull(osNumero(['1']));
    }

    public function testItemDoFormulario(): void
    {
        $produto = (object) ['idProdutos' => 5, 'estoque' => 4, 'precoCompra' => 0];

        [$dados, $erros] = osItemDoFormulario(['quantidade' => '2', 'preco' => '49,90'], 'produto', $produto, true);
        $this->assertSame([], $erros);
        $this->assertSame(['produtos_id' => 5, 'quantidade' => 2, 'preco' => 49.9, 'subTotal' => 99.8, 'custo_unitario' => 0.0, 'custo_total' => 0.0], $dados);

        [, $erros] = osItemDoFormulario(['quantidade' => '5', 'preco' => '1'], 'produto', $produto, true);
        $this->assertSame('Estoque insuficiente: há 4 em estoque.', $erros['quantidade']);

        [, $erros] = osItemDoFormulario(['quantidade' => '5', 'preco' => '1'], 'produto', $produto, false);
        $this->assertSame([], $erros, 'Sem controle de estoque, a quantidade não é limitada.');

        [, $erros] = osItemDoFormulario(['quantidade' => '1.5', 'preco' => '-1'], 'produto', null);
        $this->assertSame('Escolha um produto da lista.', $erros['produto']);
        $this->assertArrayHasKey('quantidade', $erros);
        $this->assertArrayHasKey('preco', $erros);

        [$dados, $erros] = osItemDoFormulario(['quantidade' => '1,5', 'preco' => '80'], 'servico', (object) ['idServicos' => 3]);
        $this->assertSame([], $erros, 'Serviço aceita quantidade fracionada (horas).');
        $this->assertSame(['servicos_id' => 3, 'quantidade' => 1.5, 'preco' => 80.0, 'subTotal' => 120.0], $dados);
    }

    // --- Desconto individual por item (#2880) --------------------------

    public function testDescontoDoItemEmReaisEPorcentagem(): void
    {
        $this->assertSame([['tipo_desconto' => null, 'desconto' => 0.0, 'subTotal' => 160.0], []], osDescontoDoItem(160.0, null, ''), 'Vazio é sem desconto.');
        $this->assertSame([['tipo_desconto' => null, 'desconto' => 0.0, 'subTotal' => 160.0], []], osDescontoDoItem(160.0, 'real', '0'));
        $this->assertSame([['tipo_desconto' => 'real', 'desconto' => 20.0, 'subTotal' => 140.0], []], osDescontoDoItem(160.0, 'real', '20'));
        $this->assertSame([['tipo_desconto' => 'real', 'desconto' => 20.5, 'subTotal' => 139.5], []], osDescontoDoItem(160.0, 'real', '20,50'));
        $this->assertSame([['tipo_desconto' => 'porcento', 'desconto' => 10.0, 'subTotal' => 144.0], []], osDescontoDoItem(160.0, 'porcento', '10'));
        // O arredondamento é em centavos, sobre o desconto em reais.
        $this->assertSame(66.66, osDescontoDoItem(99.99, 'porcento', '33,33')[0]['subTotal']);
        // Brinde: 100% e o valor inteiro são aceitos, o item fica com subTotal 0.
        $this->assertSame(0.0, osDescontoDoItem(160.0, 'porcento', '100')[0]['subTotal']);
        $this->assertSame(0.0, osDescontoDoItem(160.0, 'real', '160')[0]['subTotal']);
    }

    public function testDescontoDoItemRecusaValoresInvalidos(): void
    {
        $this->assertArrayHasKey('descontoItem', osDescontoDoItem(160.0, 'real', '160,01')[1], 'Passa do valor do item.');
        $this->assertArrayHasKey('descontoItem', osDescontoDoItem(160.0, 'porcento', '100,01')[1]);
        $this->assertArrayHasKey('descontoItem', osDescontoDoItem(160.0, 'real', '-5')[1]);
        $this->assertArrayHasKey('descontoItem', osDescontoDoItem(160.0, 'real', 'abc')[1]);
        $this->assertSame([], osDescontoDoItem(160.0, 'real', ['5'])[1], 'Valor que não é texto nem número vale como vazio.');
    }

    public function testDescontoDoItemExigeTipoQuandoHaValor(): void
    {
        $this->assertArrayHasKey('tipoDescontoItem', osDescontoDoItem(160.0, 'outro', '10')[1]);
        $this->assertArrayHasKey('tipoDescontoItem', osDescontoDoItem(160.0, null, '10')[1]);
        $this->assertSame([], osDescontoDoItem(160.0, 'outro', '0')[1], 'Sem desconto o tipo não importa.');
    }

    public function testItemDoFormularioComDesconto(): void
    {
        $produto = (object) ['idProdutos' => 5, 'estoque' => 10, 'precoCompra' => 40];

        [$dados, $erros] = osItemDoFormulario(['quantidade' => '2', 'preco' => '80', 'tipoDescontoItem' => 'porcento', 'descontoItem' => '10'], 'produto', $produto, true);
        $this->assertSame([], $erros);
        $this->assertSame(['produtos_id' => 5, 'quantidade' => 2, 'preco' => 80.0, 'subTotal' => 144.0, 'custo_unitario' => 40.0, 'custo_total' => 80.0, 'desconto' => 10.0, 'tipo_desconto' => 'porcento'], $dados);

        [$dados] = osItemDoFormulario(['quantidade' => '1,5', 'preco' => '100', 'tipoDescontoItem' => 'real', 'descontoItem' => '20'], 'servico', (object) ['idServicos' => 3]);
        $this->assertSame(130.0, $dados['subTotal']);

        // O desconto é sobre o item: mais que preço x quantidade é recusado.
        [$dados, $erros] = osItemDoFormulario(['quantidade' => '1', 'preco' => '50', 'tipoDescontoItem' => 'real', 'descontoItem' => '60'], 'produto', $produto, true);
        $this->assertSame([], $dados);
        $this->assertArrayHasKey('descontoItem', $erros);

        // Sem desconto a linha não ganha as chaves (as colunas ficam no padrão).
        [$dados] = osItemDoFormulario(['quantidade' => '1', 'preco' => '50', 'tipoDescontoItem' => 'real', 'descontoItem' => '0'], 'produto', $produto, true);
        $this->assertArrayNotHasKey('desconto', $dados);
    }

    public function testValorDoItemEDescontosDosItens(): void
    {
        $semDesconto = (object) ['preco' => 50.0, 'precoVenda' => 80.0, 'quantidade' => 2.0, 'subTotal' => 0, 'desconto' => 0];
        $this->assertSame(100.0, osValorDoItem($semDesconto), 'Sem desconto vale preço x quantidade, mesmo com subTotal vazio.');

        $semPreco = (object) ['preco' => 0, 'precoVenda' => 80.0, 'quantidade' => 0, 'subTotal' => 0, 'desconto' => 0];
        $this->assertSame(80.0, osValorDoItem($semPreco), 'Serviço sem preço usa o do cadastro e sem quantidade conta 1.');

        $comDesconto = (object) ['preco' => 80.0, 'quantidade' => 2.0, 'subTotal' => 140.0, 'desconto' => 20.0, 'tipo_desconto' => 'real'];
        $this->assertSame(140.0, osValorDoItem($comDesconto));
        $this->assertSame(20.0, osDescontoDosItens([$semDesconto, $comDesconto]));
        $this->assertSame(0.0, osDescontoDosItens([]));

        $this->assertSame('R$ 20,00', osDescontoItemTexto($comDesconto));
        $porcento = (object) ['preco' => 80.0, 'quantidade' => 2.0, 'subTotal' => 144.0, 'desconto' => 10.0, 'tipo_desconto' => 'porcento'];
        $this->assertSame('10% (R$ 16,00)', osDescontoItemTexto($porcento));
        $this->assertSame('', osDescontoItemTexto($semDesconto));
        $this->assertSame('<br><small>Desconto: 10% (R$ 16,00)</small>', osDescontoItemNota($porcento));
        $this->assertSame('', osDescontoItemNota($semDesconto));
    }

    public function testTotaisComDescontoDosItensEDescontoGeral(): void
    {
        // Os totais de produtos e serviços já vêm com o desconto dos itens;
        // o desconto geral incide sobre esse bruto.
        $totais = osTotais(300.0, 130.0, 387, 'porcento', 10, 70.0);
        $this->assertSame(430.0, $totais['bruto']);
        $this->assertSame(43.0, $totais['desconto']);
        $this->assertSame(387.0, $totais['total']);
        $this->assertSame(70.0, $totais['descontoItens']);

        $this->assertSame(0.0, osTotais(100.0, 0.0)['descontoItens']);
    }

    public function testTotaisDoModelComDescontoIndividual(): void
    {
        $this->criarBanco();
        $model = $this->model();
        // OS 1: produto 3 × 100 com 10% (270) e serviço 1 × 50 com R$ 20 (30).
        $this->db->query("UPDATE produtos_os SET desconto = 10, tipo_desconto = 'porcento', subTotal = 270 WHERE idProdutos_os = 1");
        $this->db->query("UPDATE servicos_os SET desconto = 20, tipo_desconto = 'real', subTotal = 30 WHERE idServicos_os = 1");

        $totais = $model->totais($model->getById(1));
        $this->assertSame(270.0, $totais['produtos']);
        $this->assertSame(30.0, $totais['servicos']);
        $this->assertSame(300.0, $totais['total']);
        $this->assertSame(50.0, $totais['descontoItens']);
        $this->assertSame(0.0, $totais['desconto'], 'O desconto geral é outro.');

        $this->assertSame(100.0, $model->totais($model->getById(2))['total'], 'A OS 2 não muda.');
        $this->assertSame(0.0, $model->totais($model->getById(2))['descontoItens']);
    }

    public function testDescontoPorItemDisponivelSoComAsColunas(): void
    {
        $this->criarBanco();
        $this->assertTrue($this->model()->descontoPorItemDisponivel());

        $this->db->query('ALTER TABLE servicos_os DROP COLUMN desconto');
        $this->assertFalse($this->model()->descontoPorItemDisponivel(), 'Banco sem a migration continua funcionando, sem esse desconto.');
        $this->assertSame(350.0, $this->model()->totais($this->model()->getById(1))['total']);
    }

    public function testTotais(): void
    {
        $semDesconto = osTotais(100.0, 50.0);
        $this->assertSame(150.0, $semDesconto['total']);
        $this->assertSame(0.0, $semDesconto['desconto']);
        $this->assertNull($semDesconto['tipo']);

        $comDesconto = osTotais(100.0, 50.0, 135, 'porcento', 10);
        $this->assertSame(135.0, $comDesconto['total']);
        $this->assertSame(15.0, $comDesconto['desconto']);
        $this->assertSame('porcento', $comDesconto['tipo']);
        $this->assertSame(10.0, $comDesconto['informado']);

        // Depois de faturar sem desconto, valor_desconto guarda o próprio total.
        $this->assertSame(0.0, osTotais(100.0, 50.0, 150)['desconto']);
    }

    public function testDescontoCalculadoNoServidor(): void
    {
        $this->assertSame([['tipo_desconto' => 'porcento', 'desconto' => 10.0, 'valor_desconto' => 135.0], []], osCalcularDesconto(150.0, 'porcento', '10'));
        $this->assertSame([['tipo_desconto' => 'real', 'desconto' => 15.5, 'valor_desconto' => 134.5], []], osCalcularDesconto(150.0, 'real', '15,50'));
        $this->assertSame([['tipo_desconto' => null, 'desconto' => 0.0, 'valor_desconto' => 0.0], []], osCalcularDesconto(150.0, 'real', '0'));

        $this->assertArrayHasKey('desconto', osCalcularDesconto(150.0, 'porcento', '101')[1]);
        $this->assertArrayHasKey('desconto', osCalcularDesconto(150.0, 'real', '150')[1], 'Desconto que zera o total não pode ser gravado.');
        $this->assertArrayHasKey('desconto', osCalcularDesconto(0.0, 'real', '5')[1]);
        $this->assertArrayHasKey('tipoDesconto', osCalcularDesconto(150.0, 'outro', '5')[1]);
    }

    public function testFaturaUsaOsValoresDoServidor(): void
    {
        $os = (object) ['clientes_id' => 3, 'nomeCliente' => 'Ana'];
        $totais = ['bruto' => 150.0, 'desconto' => 15.0, 'total' => 135.0];
        $post = ['descricao' => 'Fatura de OS Nº: 9', 'vencimento' => '2026-10-10', 'formaPgto' => 'Pix', 'valor' => '1', 'clientes_id' => '99'];

        [$dados, $erros] = osFaturaDoFormulario($post, $os, $totais, 7);
        $this->assertSame([], $erros);
        $this->assertSame(150.0, $dados['valor']);
        $this->assertSame(135.0, $dados['valor_desconto']);
        $this->assertSame(3, $dados['clientes_id'], 'O cliente vem da OS, não do POST.');
        $this->assertSame('Ana', $dados['cliente_fornecedor']);
        $this->assertSame(0, $dados['baixado']);
        $this->assertNull($dados['data_pagamento']);

        [, $erros] = osFaturaDoFormulario(['recebido' => '1', 'recebimento' => ''] + $post, $os, $totais, 7);
        $this->assertArrayHasKey('recebimento', $erros);

        [$dados] = osFaturaDoFormulario(['recebido' => '1', 'recebimento' => '2026-10-09'] + $post, $os, $totais, 7);
        $this->assertSame(1, $dados['baixado']);
        $this->assertSame('2026-10-09', $dados['data_pagamento']);

        [, $erros] = osFaturaDoFormulario(['formaPgto' => 'Escambo', 'vencimento' => '10/10/2026', 'descricao' => ''] + $post, $os, $totais, 7);
        $this->assertSame(['descricao', 'vencimento', 'formaPgto'], array_keys($erros));

        [, $erros] = osFaturaDoFormulario($post, $os, ['bruto' => 0.0, 'desconto' => 0.0, 'total' => 0.0], 7);
        $this->assertArrayHasKey('_geral', $erros);
    }

    public function testWhatsApp(): void
    {
        $this->assertSame('5511999998888', osTelefoneWhatsApp('(11) 99999-8888'));
        $this->assertSame('551133334444', osTelefoneWhatsApp('11 3333-4444'));
        $this->assertSame('5511999998888', osTelefoneWhatsApp('+55 11 99999-8888'));
        $this->assertNull(osTelefoneWhatsApp('123'));
        $this->assertNull(osTelefoneWhatsApp(null));

        // Texto da OS gravado pelo formulário (escapado, com <br>): sai sem
        // entidades e com as quebras de linha (na v4 vinha &amp;lt;).
        $texto = osTextoWhatsApp('Olá {CLIENTE_NOME}, OS {NUMERO_OS}: {DEFEITO_OS}', [
            '{CLIENTE_NOME}' => 'Ana & Cia',
            '{NUMERO_OS}' => '9',
            '{DEFEITO_OS}' => osTextoParaGravar("Tela <quebrada>\nNão liga"),
        ]);
        $this->assertSame("Olá Ana & Cia, OS 9: Tela <quebrada>\nNão liga", $texto);
    }

    public function testVencimentoDaGarantiaEOpcoesDeCobranca(): void
    {
        // Nova regra aprovada (Seção 13 / T20 / T48): garantia inicia pela entrega física efetiva,
        // não pela promessa nem pelo faturamento; garantias históricas legadas são preservadas.
        $this->assertSame('2026-11-09', osVencimentoGarantia('2026-10-10', '30', 'Finalizado', '2026-10-10'));
        $this->assertSame('2026-11-09', osVencimentoGarantia('2026-10-10', '30', 'Sem Conserto', '2026-10-10'));
        $this->assertSame('2026-11-09', osVencimentoGarantia('2026-10-10', '30', 'Cancelado', '2026-10-10'));
        $this->assertNull(osVencimentoGarantia('2026-10-10', '30', 'Finalizado', null), 'Sem entrega efetiva, a promessa não inicia garantia em OS nova.');
        $this->assertNull(osVencimentoGarantia('2026-10-10', '30', 'Aberto', null), 'A garantia não corre sem entrega efetiva.');
        $this->assertNull(osVencimentoGarantia('2026-10-10', '', 'Faturado', null));
        $this->assertSame('2026-11-09', osVencimentoGarantia('2026-10-10', '30', 'Entregue', null), 'Garantia histórica legada preservada.');

        $opcoes = osOpcoesDeCobranca([
            'asaas' => ['name' => 'Asaas', 'library_name' => 'Asaas', 'payment_methods' => [['name' => 'Boleto', 'value' => 'boleto'], ['name' => 'Link', 'value' => 'link']]],
            'ruim' => ['name' => 'X', 'library_name' => '../Hack', 'payment_methods' => [['name' => 'B', 'value' => 'b']]],
        ]);
        $this->assertSame(['Asaas|boleto' => 'Asaas — Boleto', 'Asaas|link' => 'Asaas — Link'], $opcoes);
    }

    // --- Model ---------------------------------------------------------

    private function criarBanco(bool $historico = true): void
    {
        $this->db->query('CREATE TABLE clientes (idClientes INTEGER PRIMARY KEY AUTOINCREMENT, nomeCliente TEXT, celular TEXT, telefone TEXT, contato TEXT, email TEXT, documento TEXT)');
        $this->db->query('CREATE TABLE usuarios (idUsuarios INTEGER PRIMARY KEY AUTOINCREMENT, nome TEXT, telefone TEXT, email TEXT, situacao INTEGER)');
        $this->db->query('CREATE TABLE garantias (idGarantias INTEGER PRIMARY KEY AUTOINCREMENT, refGarantia TEXT, textoGarantia TEXT)');
        $this->db->query('CREATE TABLE os (idOs INTEGER PRIMARY KEY AUTOINCREMENT, clientes_id INTEGER, usuarios_id INTEGER, garantias_id INTEGER, status TEXT, faturado INTEGER DEFAULT 0,
            desconto REAL DEFAULT 0, valor_desconto REAL DEFAULT 0, tipo_desconto TEXT, valorTotal REAL, lancamento INTEGER, dataInicial TEXT, dataFinal TEXT, garantia TEXT,
            dataEntrega TEXT, garantia_modelo TEXT, descricaoProduto TEXT, defeito TEXT, observacoes TEXT, laudoTecnico TEXT)');
        $this->db->query('CREATE TABLE produtos (idProdutos INTEGER PRIMARY KEY AUTOINCREMENT, descricao TEXT, precoCompra REAL, precoVenda REAL, estoque INTEGER, garantia_dias INTEGER, garantia_dias_custom INTEGER, supplier_warranty_days INTEGER, supplier_warranty_start_date TEXT, supplier_warranty_pass_through INTEGER)');
        $this->db->query('CREATE TABLE servicos (idServicos INTEGER PRIMARY KEY AUTOINCREMENT, nome TEXT, preco REAL, garantia_dias INTEGER, garantia_dias_custom INTEGER, supplier_warranty_days INTEGER, supplier_warranty_start_date TEXT, supplier_warranty_pass_through INTEGER)');
        $this->db->query('CREATE TABLE produtos_os (idProdutos_os INTEGER PRIMARY KEY AUTOINCREMENT, quantidade INTEGER, preco REAL, custo_unitario REAL DEFAULT 0, custo_total REAL DEFAULT 0, os_id INTEGER, produtos_id INTEGER, subTotal REAL, desconto REAL DEFAULT 0, tipo_desconto TEXT, garantia_dias_snapshot INTEGER)');
        $this->db->query('CREATE TABLE servicos_os (idServicos_os INTEGER PRIMARY KEY AUTOINCREMENT, quantidade REAL, preco REAL, os_id INTEGER, servicos_id INTEGER, subTotal REAL, desconto REAL DEFAULT 0, tipo_desconto TEXT, servico TEXT, garantia_dias_snapshot INTEGER)');
        $this->db->query('CREATE TABLE cobrancas (idCobrancas INTEGER PRIMARY KEY AUTOINCREMENT, os_id INTEGER, valor REAL, status TEXT)');
        $this->db->query('CREATE TABLE anexos (idAnexos INTEGER PRIMARY KEY AUTOINCREMENT, os_id INTEGER, anexo TEXT, thumb TEXT, path TEXT, date TEXT)');
        $this->db->query('CREATE TABLE emitente (idEmitente INTEGER PRIMARY KEY AUTOINCREMENT, nome TEXT, cnpj TEXT, rua TEXT, numero TEXT, bairro TEXT, cidade TEXT, estado TEXT, email TEXT, telefone TEXT, url_logo TEXT)');
        $this->db->query("INSERT INTO emitente (nome, cidade, telefone) VALUES ('MasterTrend', 'São Paulo', '1133334444')");
        $this->db->query('CREATE TABLE anotacoes_os (idAnotacoes INTEGER PRIMARY KEY AUTOINCREMENT, anotacao TEXT, data_hora TEXT, os_id INTEGER)');
        $this->db->query('CREATE TABLE lancamentos (idLancamentos INTEGER PRIMARY KEY AUTOINCREMENT, descricao TEXT, valor REAL, tipo_desconto TEXT, desconto REAL, valor_desconto REAL,
            clientes_id INTEGER, cliente_fornecedor TEXT, data_vencimento TEXT, data_pagamento TEXT, baixado INTEGER, forma_pgto TEXT, tipo TEXT, observacoes TEXT, usuarios_id INTEGER)');
        if ($historico) {
            $this->db->query('CREATE TABLE os_historico (idHistorico INTEGER PRIMARY KEY AUTOINCREMENT, os_id INTEGER, status_anterior TEXT, status_novo TEXT, usuarios_id INTEGER, data_hora TEXT)');
        }

        $this->db->query("INSERT INTO clientes (nomeCliente, celular) VALUES ('Ana', '11999998888')");
        $this->db->query("INSERT INTO usuarios (nome, situacao) VALUES ('Técnico', 1)");
        $this->db->query("INSERT INTO os (clientes_id, usuarios_id, status) VALUES (1, 1, 'Aberto'), (1, 1, 'Aberto')");
        $this->db->query("INSERT INTO produtos (descricao, precoCompra, precoVenda, estoque) VALUES ('Tela', 40, 100, 10)");
        $this->db->query("INSERT INTO servicos (nome, preco) VALUES ('Mão de obra', 50)");
        // OS 1: produto (3 × 100, custo 3 × 40) e serviço; OS 2: um produto.
        $this->db->query('INSERT INTO produtos_os (quantidade, preco, custo_unitario, custo_total, os_id, produtos_id, subTotal) VALUES (3, 100, 40, 120, 1, 1, 300), (1, 100, 40, 40, 2, 1, 100)');
        $this->db->query('INSERT INTO servicos_os (quantidade, preco, os_id, servicos_id, subTotal) VALUES (1, 50, 1, 1, 50)');
    }

    private function model(bool $editavel = true): Os_model
    {
        $model = new class() extends Os_model {
            public bool $editavel = true;

            public function __construct()
            {
            }

            public function isEditable($id = null)
            {
                return $this->editavel;
            }
        };
        $model->db = $this->db;
        $model->editavel = $editavel;

        return $model;
    }

    public function testItensSoDaPropriaOs(): void
    {
        $this->criarBanco();
        $model = $this->model();

        $this->assertNotNull($model->getProdutoDaOs(1, 1));
        $this->assertNull($model->getProdutoDaOs(1, 2), 'O item 2 é da OS 2.');
        $this->assertNotNull($model->getServicoDaOs(1, 1));
        $this->assertNull($model->getServicoDaOs(2, 1));
    }

    public function testTotaisDoModel(): void
    {
        $this->criarBanco();
        $model = $this->model();

        $totais = $model->totais($model->getById(1));
        $this->assertSame(300.0, $totais['produtos']);
        $this->assertSame(50.0, $totais['servicos']);
        $this->assertSame(350.0, $totais['total']);
    }

    public function testHistorico(): void
    {
        $this->criarBanco();
        $model = $this->model();

        $model->registrarStatus(1, null, 'Aberto', 1);
        $model->registrarStatus(1, 'Aberto', 'Aberto', 1);
        $model->registrarStatus(1, 'Aberto', 'Em Andamento', null);

        $historico = $model->getHistorico(1);
        $this->assertCount(2, $historico, 'Status igual ao anterior não registra.');
        $this->assertSame('Em Andamento', $historico[0]->status_novo);
        $this->assertNull($historico[0]->autor, 'Sem usuário: aberta pelo cliente.');
        $this->assertSame('Técnico', $historico[1]->autor);
        $this->assertSame([], $model->getHistorico(2));
    }

    public function testSemATabelaDoHistoricoNadaQuebra(): void
    {
        $this->criarBanco(false);
        $model = $this->model();

        $this->assertFalse($model->historicoDisponivel());
        $model->registrarStatus(1, null, 'Aberto', 1);
        $this->assertSame([], $model->getHistorico(1));
    }

    /**
     * O copia e cola sai do servidor (na v4 o navegador decodificava a imagem
     * do QR com o jsQR): BR Code com o valor da OS e CRC16 válido.
     */
    public function testPixPayloadValido(): void
    {
        $this->criarBanco();
        $model = $this->model();
        $emitente = (object) ['nome' => 'Assistência Teste', 'cidade' => 'São Paulo'];

        $payload = $model->getPixPayload(1, '11999998888', $emitente);

        $this->assertNotNull($payload);
        $this->assertStringStartsWith('000201', $payload);
        $this->assertStringContainsString('5406350.00', $payload, 'Valor da OS (350,00) no campo 54.');
        $this->assertMatchesRegularExpression('/6304[0-9A-F]{4}$/', $payload);
        $this->assertSame(substr($payload, -4), $this->crc16(substr($payload, 0, -4)));

        $this->assertNull($model->getPixPayload(1, '', $emitente), 'Sem chave PIX não há código.');
        $this->db->query('DELETE FROM produtos_os');
        $this->db->query('DELETE FROM servicos_os');
        $this->assertNull($model->getPixPayload(1, '11999998888', $emitente), 'OS sem valor não tem PIX.');
    }

    private function crc16(string $dados): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($dados); $i < $n; $i++) {
            $crc ^= ord($dados[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }

    // --- Views --------------------------------------------------------

    /**
     * Renderiza uma view como o CI_Loader faz: variáveis compartilhadas entre
     * a view e os $this->load->view() que ela chama, e $this->security para o
     * token CSRF.
     */
    private function renderizar(string $view, array $variaveis): string
    {
        $carregador = new class($variaveis) {
            public object $load;

            public object $security;

            public function __construct(private array $variaveis)
            {
                $this->load = $this;
                $this->security = new class() {
                    public function get_csrf_token_name()
                    {
                        return 'MAPOS_TOKEN';
                    }

                    public function get_csrf_hash()
                    {
                        return 'hash-csrf';
                    }
                };
            }

            public function view(string $nome, array $mais = [], bool $retornar = false)
            {
                $this->variaveis = array_merge($this->variaveis, $mais);
                $arquivo = APPPATH . 'views' . DIRECTORY_SEPARATOR . $nome . '.php';
                $html = (function () use ($arquivo) {
                    extract($this->variaveis);
                    ob_start();

                    try {
                        include $arquivo;
                    } catch (Throwable $erro) {
                        ob_end_clean();

                        throw $erro;
                    }

                    return (string) ob_get_clean();
                })();

                if ($retornar) {
                    return $html;
                }

                echo $html;
            }
        };

        return $carregador->view($view, [], true);
    }

    private function dadosDaTela(bool $editavel): array
    {
        $xss = '<script>alert(1)</script>';

        return [
            'os' => (object) [
                'idOs' => 9, 'faturado' => $editavel ? 0 : 1, 'lancamento' => $editavel ? null : 10, 'faturado_real' => ! $editavel, 'status' => $editavel ? 'Em Andamento' : 'Finalizado', 'nomeCliente' => 'Ana ' . $xss, 'nome' => 'Técnico',
                'clientes_id' => 3, 'celular_cliente' => '11999998888', 'telefone_cliente' => '', 'dataInicial' => '2026-10-01', 'dataFinal' => '2026-10-10',
                'garantia' => '90', 'refGarantia' => 'Termo 90', 'garantias_id' => 2, 'descricaoProduto' => 'Notebook<br>' . "\n" . '&lt;b&gt;', 'defeito' => '<p>Não <b>liga</b></p>' . $xss,
                'observacoes' => '', 'laudoTecnico' => null,
            ],
            'totais' => osTotais(300.0, 50.0, 315, 'porcento', 10),
            'produtos' => [(object) ['idProdutos_os' => 1, 'descricao' => 'Tela ' . $xss, 'quantidade' => '3', 'preco' => '100', 'subTotal' => '300']],
            'servicos' => [(object) ['idServicos_os' => 2, 'nome' => 'Mão de obra', 'quantidade' => '', 'preco' => '0', 'precoVenda' => '50']],
            'anexos' => [
                (object) ['idAnexos' => 4, 'anexo' => 'abc.jpg', 'thumb' => 'thumb_abc.jpg', 'url' => 'http://mapos.test/assets/anexos/10-2026/OS-9'],
                (object) ['idAnexos' => 5, 'anexo' => 'def.pdf', 'thumb' => '', 'url' => 'http://mapos.test/assets/anexos/10-2026/OS-9'],
            ],
            'anotacoes' => [(object) ['idAnotacoes' => 6, 'anotacao' => '[Ana] Ligar ' . $xss, 'data_hora' => '2026-10-02 10:30:00']],
            'historico' => [
                (object) ['status_novo' => 'Em Andamento', 'status_anterior' => 'Aberto', 'autor' => 'Ana', 'usuarios_id' => 1, 'data_hora' => '2026-10-02 11:00:00'],
                (object) ['status_novo' => 'Aberto', 'status_anterior' => null, 'autor' => null, 'usuarios_id' => null, 'data_hora' => '2026-10-01 09:00:00'],
            ],
            'historico_disponivel' => true,
            'cobranca' => null,
            'whatsapp' => $editavel ? ['telefone' => '5511999998888', 'texto' => "Olá Ana\nOS 9"] : null,
            'pix' => $editavel ? ['payload' => '000201PIX6304ABCD', 'qr' => 'data:image/png;base64,AAAA', 'chave' => '(11) 99999-8888'] : null,
            'garantia_ate' => null,
            'controle_estoque' => true,
            'gateways' => $editavel ? ['Asaas|boleto' => 'Asaas — Boleto'] : [],
            'pode' => [
                'editar' => $editavel, 'faturar' => $editavel, 'excluir' => $editavel, 'cobrar' => $editavel, 'ver_cobranca' => true, 'ver_cliente' => true,
            ],
        ];
    }

    public function testTelaRenderizaTodasAsAbasEscapando(): void
    {
        foreach ([true, false] as $editavel) {
            foreach (OS_ABAS as $aba) {
                $html = $this->renderizar('os/visualizar', ['aba' => $aba] + $this->dadosDaTela($editavel));

                $contexto = $aba . ($editavel ? ' (editável)' : ' (faturada)');
                $this->assertStringContainsString('data-os-parte="abas"', $html, $contexto);
                $this->assertStringNotContainsString('<script>alert(1)</script>', $html, $contexto);
                $this->assertStringNotContainsString('<script', $html, 'Nenhum script inline: ' . $contexto);
                $this->assertStringNotContainsString(' onclick', $html, $contexto);
                $this->assertSame($editavel, str_contains($html, 'data-os-acao="'), 'Formulários só com a OS editável: ' . $contexto);
            }
        }

        $resumo = $this->renderizar('os/visualizar', ['aba' => 'resumo'] + $this->dadosDaTela(true));
        $this->assertStringContainsString('Ana &lt;script&gt;', $resumo);
        $this->assertStringContainsString('000201PIX6304ABCD', $resumo);
        $this->assertStringContainsString('Calculado pelos produtos e serviços', $resumo);
        $this->assertStringContainsString('https://wa.me/5511999998888?text=Ol%C3%A1%20Ana%0AOS%209', $resumo);
        $this->assertStringContainsString('data-modal-abrir="faturar-os"', $resumo);
        $this->assertStringContainsString('id="form-faturar"', $resumo);
        $this->assertStringContainsString('Laudo técnico', $resumo);
        $this->assertStringContainsString('Não informado', $resumo);
        $this->assertStringContainsString('O status operacional atual', $resumo);
        $this->assertStringContainsString('os/editar/', $resumo);

        $produtos = $this->renderizar('os/visualizar', ['aba' => 'produtos'] + $this->dadosDaTela(true));
        $this->assertStringContainsString('Tela &lt;script&gt;', $produtos);
        $this->assertStringContainsString('data-valor-id="1"', $produtos);
        $this->assertStringContainsString('os/autoCompleteProduto', $produtos);

        $faturada = $this->renderizar('os/visualizar', ['aba' => 'resumo'] + $this->dadosDaTela(false));
        $this->assertStringContainsString('Faturado (a receber)', $faturada);
        $this->assertStringContainsString('Equipamento e serviço', $faturada);
        $this->assertStringNotContainsString('os/editar/', $faturada);
        $this->assertStringNotContainsString('data-modal-abrir="excluir-', $faturada);
    }

    public function testTelaMostraODescontoIndividualDosItens(): void
    {
        // Política vigente (ebec9d22): a tela da OS não oferece desconto por
        // item — nem no formulário de adicionar, nem em modal por linha. Item
        // herdado com desconto continua visível na coluna "Desconto" e na
        // legenda dos totais; a interface de edição migrou para vendas
        // (os/partes/desconto-item-*). O endpoint os/descontoProduto fica só
        // para remover desconto herdado (valor 0).
        $dados = ['aba' => 'produtos'] + $this->dadosDaTela(true);
        $dados['produtos'] = [
            (object) ['idProdutos_os' => 1, 'descricao' => 'Tela <script>alert(1)</script>', 'quantidade' => '2', 'preco' => '80', 'subTotal' => '144', 'desconto' => '10', 'tipo_desconto' => 'porcento'],
            (object) ['idProdutos_os' => 2, 'descricao' => 'Cabo', 'quantidade' => '1', 'preco' => '20', 'subTotal' => '20', 'desconto' => '0', 'tipo_desconto' => null],
        ];
        $dados['totais'] = osTotais(164.0, 50.0, 0, null, 0, 16.0);

        $html = $this->renderizar('os/visualizar', $dados);

        $this->assertStringContainsString('10% (R$ 16,00)', $html, 'O item herdado com desconto aparece na coluna Desconto.');
        $this->assertStringContainsString('Nos itens: R$ 16,00', $this->renderizar('os/partes/totais', $dados));
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<script', $html);

        // Nenhuma interface de edição de desconto por item na OS.
        $this->assertStringNotContainsString('name="descontoItem"', $html);
        $this->assertStringNotContainsString('name="tipoDescontoItem"', $html);
        $this->assertStringNotContainsString('desconto-item-produto', $html);
        $this->assertStringNotContainsString('os/descontoProduto', $html);

        // Sem nenhum item com desconto, a coluna não aparece.
        $dados['produtos'] = [$dados['produtos'][1]];
        $this->assertStringNotContainsString('>Desconto</th>', $this->renderizar('os/partes/produtos', $dados));

        // Faturada: também sem interface de desconto.
        $faturada = $this->renderizar('os/visualizar', ['aba' => 'produtos'] + $this->dadosDaTela(false));
        $this->assertStringNotContainsString('descontoItem', $faturada);

        // A interface de desconto por item vive nas vendas (modal + botão).
        $fonteProdutosVenda = (string) file_get_contents(APPPATH . 'views/vendas/partes/produtos.php');
        $this->assertStringContainsString('osBotaoDescontoDoItem($p', $fonteProdutosVenda, 'A venda mantém o botão de desconto do item.');
        $fonteVisualizarVenda = (string) file_get_contents(APPPATH . 'views/vendas/visualizar.php');
        $this->assertStringContainsString('os/partes/desconto-item-modal', $fonteVisualizarVenda, 'O modal de desconto por item é só da venda.');
        $this->assertStringNotContainsString('os/partes/desconto-item-modal', (string) file_get_contents(APPPATH . 'views/os/visualizar.php'), 'A tela da OS não inclui o modal.');
    }

    public function testImpressoesEEmailUsamOValorComDescontoDoItem(): void
    {
        // Contrato vigente: impressões e e-mails usam o valor calculado no
        // servidor (osValorDoItem(), ou o subTotal gravado) e nunca preço ×
        // quantidade vindos do navegador. A nota "Desconto: ..." por item (#2880)
        // não é exibida nas impressões da OS desde o baseline LIVE 5.2.2
        // (9af89eb4, capturado em ebec9d22); o helper continua coberto como
        // função pura em testValorDoItemEDescontosDosItens e é usado nas vendas.
        foreach (['os/imprimirOs', 'os/imprimirOsTermica', 'os/emails/os', 'conecte/imprimirOs'] as $view) {
            $fonte = (string) file_get_contents(APPPATH . 'views/' . $view . '.php');
            $this->assertStringContainsString('osValorDoItem($s)', $fonte, $view . ' soma o serviço pelo valor com desconto.');
            $this->assertStringNotContainsString('$preco * ($s->quantidade ?: 1)', $fonte, $view . ' não multiplica o preço cru do item.');
        }

        $this->assertStringContainsString('osValorDoItem($p)', (string) file_get_contents(APPPATH . 'views/os/imprimirOs.php'), 'os/imprimirOs usa o valor com desconto também no produto.');

        foreach (['os/imprimirOsTermica', 'os/emails/os', 'conecte/imprimirOs', 'conecte/imprimirVenda', 'vendas/imprimirVenda', 'vendas/imprimirVendaTermica', 'vendas/imprimirVendaOrcamento'] as $view) {
            $fonte = (string) file_get_contents(APPPATH . 'views/' . $view . '.php');
            $this->assertMatchesRegularExpression('/\$totalProdutos \+?= \$totalProdutos \+ (\$p->subTotal|osValorDoItem\(\$p\))/', $fonte, $view . ' soma o produto pelo valor líquido gravado.');
            $this->assertStringNotContainsString('* $p->quantidade', $fonte, $view . ' não recalcula o produto a partir da quantidade.');
        }

        // A cobrança nos gateways usa o total da OS: CobrancaValorTest (#3014).
    }

    public function testTrechosDosEndpointsRenderizamSozinhos(): void
    {
        $dados = ['aba' => 'produtos'] + $this->dadosDaTela(true);
        foreach (['abas', 'totais', 'desconto', 'pix', 'produtos', 'servicos', 'anexos', 'anotacoes', 'historico'] as $parte) {
            $this->assertNotSame('', trim($this->renderizar('os/partes/' . $parte, $dados)), $parte);
        }

        $vazio = ['produtos' => [], 'servicos' => [], 'anexos' => [], 'anotacoes' => [], 'historico' => []] + $dados;
        $this->assertStringContainsString('Nenhum produto na OS', $this->renderizar('os/partes/produtos', $vazio));
        $this->assertStringContainsString('Histórico disponível a partir desta versão', $this->renderizar('os/partes/historico', $vazio));
        $this->assertStringContainsString('Atualizar banco', $this->renderizar('os/partes/historico', ['historico_disponivel' => false] + $vazio));
    }

    public function testAnexoSemArquivoNoDiscoMostraEstadoAusenteEmVezDeImagemQuebrada(): void
    {
        $raiz = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mapos-anexos-view-' . bin2hex(random_bytes(4));
        $anterior = $_ENV['STORAGE_PATH'] ?? null;
        $_ENV['STORAGE_PATH'] = $raiz;
        mkdir($raiz . '/anexos/10-2026/OS-9/thumbs', 0750, true);
        file_put_contents($raiz . '/anexos/10-2026/OS-9/presente.jpg', 'x');
        file_put_contents($raiz . '/anexos/10-2026/OS-9/thumbs/thumb_presente.jpg', 'x');

        try {
            $dados = $this->dadosDaTela(true);
            $dados['anexos'] = [
                (object) ['idAnexos' => 4, 'anexo' => 'presente.jpg', 'thumb' => 'thumb_presente.jpg', 'path' => 'anexos/10-2026/OS-9'],
                (object) ['idAnexos' => 5, 'anexo' => 'sumiu.jpg', 'thumb' => 'thumb_sumiu.jpg', 'path' => 'anexos/10-2026/OS-9'],
                (object) ['idAnexos' => 6, 'anexo' => 'sem-miniatura.pdf', 'thumb' => 'thumb_nao_existe.png', 'path' => 'anexos/10-2026/OS-9'],
            ];
            file_put_contents($raiz . '/anexos/10-2026/OS-9/sem-miniatura.pdf', 'x');

            $html = $this->renderizar('os/partes/anexos', $dados);

            $this->assertStringContainsString('os/anexo/4/thumb', $html, 'O anexo presente mostra a miniatura.');
            $this->assertStringContainsString('os/downloadanexo/4', $html);

            $this->assertSame(1, substr_count($html, 'Arquivo não encontrado'), 'Só o anexo sem arquivo vira estado ausente.');
            $this->assertStringNotContainsString('os/anexo/5', $html, 'Sem link nem miniatura para o arquivo que não existe.');
            $this->assertStringNotContainsString('os/downloadanexo/5', $html);
            $this->assertStringContainsString('excluir-anexo', $html, 'O registro órfão ainda pode ser excluído.');

            $this->assertStringNotContainsString('os/anexo/6/thumb', $html, 'Miniatura que não existe cai no ícone de arquivo.');
            $this->assertStringContainsString('os/downloadanexo/6', $html);
        } finally {
            if ($anterior === null) {
                unset($_ENV['STORAGE_PATH']);
            } else {
                $_ENV['STORAGE_PATH'] = $anterior;
            }
            foreach (['/anexos/10-2026/OS-9/thumbs/thumb_presente.jpg', '/anexos/10-2026/OS-9/presente.jpg', '/anexos/10-2026/OS-9/sem-miniatura.pdf', '/anexos/10-2026/OS-9/thumbs', '/anexos/10-2026/OS-9', '/anexos/10-2026', '/anexos', '/.htaccess', ''] as $item) {
                $caminho = $raiz . $item;
                is_dir($caminho) ? @rmdir($caminho) : @unlink($caminho);
            }
        }
    }

    // --- Endpoints JSON ------------------------------------------------

    /**
     * Controller com as dependências do CodeIgniter trocadas por fakes. O loader
     * é o MaposTestLoader do harness (model()/library()/helper()/view() reais do
     * contrato do CI): as partes da tela não são renderizadas de verdade — o
     * teste confere quais foram pedidas por trechosDaOs().
     */
    private function controller(Os_model $model, array $post, bool $permitido = true, array $configuracao = ['control_estoque' => '1']): object
    {
        $controller = new class() extends Os {
            public $os_model;

            public $produtos_model;

            public $servicos_model;

            public $mapos_model;

            public $equipamentos_model;

            public $email_model;

            public $form_validation;

            public $load;

            public $input;

            public $output;

            public $permission;

            public $session;

            public $db;

            /** Partes pedidas por trechosDaOs(), na ordem do contrato. */
            public array $partes = [];

            public function __construct()
            {
            }
        };

        // O POST do teste é a superglobal: o controller normaliza $_POST (preço
        // com vírgula, os_id) e o validador do harness lê de lá, como no CI real.
        $_POST = $post;

        $controller->os_model = $model;
        $controller->db = $this->db;
        $controller->data = ['configuration' => $configuracao];
        $controller->load = new class($controller, function ($chave = null) {
            return $chave === null ? $_POST : ($_POST[$chave] ?? null);
        }) extends MaposTestLoader {
            /** Dono local: $controller do pai é privado e invisível aqui. */
            public $dono;

            public function view($nome, $dados = [], $retornar = false)
            {
                if (preg_match('#^os/partes/([a-z_]+)$#', (string) $nome, $m) && $this->dono !== null) {
                    $this->dono->partes[] = $m[1];
                }

                return '<p>trecho</p>';
            }
        };
        $controller->load->dono = $controller;
        // O construtor real do controller é omitido, então o model de equipamentos
        // (usado por dadosDaTela) é injetado direto, como o loader faria.
        $controller->equipamentos_model = new class() {
            public function getByOs(int $osId): ?object
            {
                return null;
            }

            public function listarPorOs(int $osId): array
            {
                return [];
            }
        };
        $controller->produtos_model = new class($this->db) {
            public array $chamadas = [];

            public function __construct(private $db)
            {
            }

            public function updateEstoque($produto, $quantidade, $operacao)
            {
                $this->chamadas[] = [(int) $produto, (int) $quantidade, $operacao];
            }

            public function getById($id)
            {
                return $this->db->get_where('produtos', ['idProdutos' => (int) $id])->row();
            }
        };
        $controller->servicos_model = new class($this->db) {
            public function __construct(private $db)
            {
            }

            public function getById($id)
            {
                return $this->db->get_where('servicos', ['idServicos' => (int) $id])->row();
            }
        };
        // Como o CI_Input, lê a superglobal: o controller normaliza $_POST
        // (preço com vírgula, os_id) e essa normalização precisa ser visível.
        $controller->input = new class() {
            public function post($chave = null)
            {
                return $chave === null ? $_POST : ($_POST[$chave] ?? null);
            }

            public function get($chave = null)
            {
                return $chave === null ? [] : null;
            }
        };
        $controller->output = new class() {
            public int $status = 200;

            public string $corpo = '';

            public function set_status_header($status)
            {
                $this->status = $status;

                return $this;
            }

            public function set_content_type($tipo, $charset = null)
            {
                return $this;
            }

            public function set_output($corpo)
            {
                $this->corpo = $corpo;

                return $this;
            }
        };
        $controller->permission = new class($permitido) {
            public function __construct(private bool $permitido)
            {
            }

            public function checkPermission($grupo, $permissao)
            {
                return $this->permitido;
            }
        };
        $controller->session = new class() {
            public array $flash = [];

            public function userdata($chave)
            {
                return ['id_admin' => '7', 'nome_admin' => 'Ana', 'permissao' => '1'][$chave] ?? null;
            }

            public function set_flashdata($chave, $valor)
            {
                $this->flash[$chave] = $valor;
            }
        };

        // No CI real, os models resolvem permission/session/data pela
        // superinstância (CI_Model::__get → get_instance()). O Os_model usa
        // $this->permission em isEditable()/osEditavelNaTransacao(), então os
        // mesmos fakes do controller são publicados na instância de teste.
        $ci = maposTestInstance();
        $ci->permission = $controller->permission;
        $ci->session = $controller->session;
        $ci->data = ['configuration' => $configuracao + ['control_editos' => '1']];

        return $controller;
    }

    private function resposta(object $controller): array
    {
        return [$controller->output->status, json_decode($controller->output->corpo, true)];
    }

    public function testExcluirProdutoDevolveAoEstoqueAQuantidadeDoBanco(): void
    {
        $this->criarBanco();
        $this->db->query("UPDATE os SET desconto = 10, valor_desconto = 315, tipo_desconto = 'porcento' WHERE idOs = 1");
        // A quantidade do POST é ignorada: vem do banco.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'quantidade' => '99', 'produto' => '42']);

        $controller->excluirProduto();

        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        $this->assertTrue($corpo['result']);
        // Contrato atual (trechosDaOs): as partes da tela voltam na ordem do loop
        // do controller, sem bloco 'totais' na resposta (o cliente reconsultou as
        // partes). A mensagem combinada com o desconto saiu do endpoint; o
        // zeroing do desconto geral é conferido direto no banco.
        $this->assertSame('Produto excluído da OS.', $corpo['message']);
        $this->assertSame(['produtos', 'servicos', 'anexos', 'anotacoes', 'historico', 'abas', 'totais', 'desconto', 'pix', 'compromissos', 'entrega'], array_keys($corpo['html']));
        $this->assertSame(50.0, $this->model()->totais($this->model()->getById(1))['total'], 'Só o serviço de R$ 50,00 resta.');
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) AS n FROM produtos_os WHERE os_id = 1')->row()->n);
        $this->assertSame(13, (int) $this->db->query('SELECT estoque FROM produtos WHERE idProdutos = 1')->row()->estoque, 'Os 3 voltam ao estoque (10 + 3), não os 99 do POST.');
        $this->assertSame(0.0, (float) $this->db->query('SELECT valor_desconto FROM os WHERE idOs = 1')->row()->valor_desconto, 'O desconto geral é zerado com o novo total.');
    }

    public function testItemDeOutraOsOuOsInexistenteDa404(): void
    {
        $this->criarBanco();

        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '2']);
        $controller->excluirProduto();
        $this->assertSame(404, $this->resposta($controller)[0]);
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) AS n FROM produtos_os')->row()->n, 'Nada foi apagado.');

        $controller = $this->controller($this->model(), ['idOs' => '99', 'idItem' => '1']);
        $controller->excluirServico();
        $this->assertSame(404, $this->resposta($controller)[0]);
    }

    public function testOsNaoEditavelESemPermissaoDao403(): void
    {
        $this->criarBanco();

        // Sem a capacidade eOs a resposta é 403 e nada é apagado.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1'], false);
        $controller->excluirServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(403, $status);
        $this->assertFalse($corpo['result']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS n FROM servicos_os')->row()->n);

        $controller = $this->controller($this->model(), ['idOs' => '1', 'anotacao' => 'Oi'], false);
        $controller->adicionarAnotacao();
        $this->assertSame(403, $this->resposta($controller)[0]);
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) AS n FROM anotacoes_os')->row()->n);

        // OS que não pode mais ser alterada: o contrato atual do endpoint é 409
        // (conflito de estado), não o 403 antigo. A checagem é do controller,
        // via isEditable(), antes de qualquer gravação.
        $controller = $this->controller($this->model(false), ['idOs' => '1', 'idItem' => '1']);
        $controller->excluirServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(409, $status, (string) json_encode($corpo));
        $this->assertFalse($corpo['result']);
        $this->assertSame('Esta OS não pode mais ser alterada.', $corpo['message']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS n FROM servicos_os')->row()->n, 'Nada foi apagado.');
    }

    public function testAdicionarProduto(): void
    {
        $this->criarBanco();

        // O contrato POST da tela é idOsProduto (views/os/visualizar.php); o
        // controller não usa 'idOs' aqui.
        $controller = $this->controller($this->model(), ['idOsProduto' => '1', 'idProduto' => '1', 'quantidade' => '20', 'preco' => '100']);
        $controller->adicionarProduto();
        [$status, $corpo] = $this->resposta($controller);
        // Estoque insuficiente é decidido na transação do model: o UPDATE
        // condicional não afeta linha e o contrato é 409 com a mensagem do model.
        $this->assertSame(409, $status, (string) json_encode($corpo));
        $this->assertSame('Estoque insuficiente para esta quantidade.', $corpo['message']);
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) AS n FROM produtos_os')->row()->n, 'Nada foi gravado.');
        $this->assertSame(10, (int) $this->db->query('SELECT estoque FROM produtos WHERE idProdutos = 1')->row()->estoque);

        $controller = $this->controller($this->model(), ['idOsProduto' => '1', 'idProduto' => '1', 'quantidade' => '2', 'preco' => '89,90', 'os_id' => '2']);
        $controller->adicionarProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        $this->assertSame('Produto adicionado à OS.', $corpo['message']);
        $linha = $this->db->query('SELECT * FROM produtos_os ORDER BY idProdutos_os DESC LIMIT 1')->row();
        $this->assertSame(1, (int) $linha->os_id, 'A OS vem de idOsProduto conferido, não de outro campo do POST.');
        $this->assertSame(179.8, (float) $linha->subTotal);
        $this->assertSame(40.0, (float) $linha->custo_unitario);
        $this->assertSame(80.0, (float) $linha->custo_total);
        $this->assertSame(8, (int) $this->db->query('SELECT estoque FROM produtos WHERE idProdutos = 1')->row()->estoque, 'Débito de 2 no estoque.');

        $controller = $this->controller($this->model(), ['idOsServico' => '1', 'idServico' => '77', 'quantidade' => '1', 'preco' => '10']);
        $controller->adicionarServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status);
        $this->assertSame('Serviço não encontrado.', $corpo['message']);
    }

    public function testAdicionarProdutoComDescontoDoItem(): void
    {
        // Política comercial MasterTrend (ebec9d22): novos descontos por item não
        // são aceitos em OS. O endpoint recusa 422 antes de qualquer gravação e
        // só permite 0 explícito (remover). O cálculo puro de desconto do item
        // continua coberto em osDescontoDoItem()/osItemDoFormulario() acima e no
        // fluxo de vendas.
        $this->criarBanco();
        $this->db->query("UPDATE os SET desconto = 10, valor_desconto = 315, tipo_desconto = 'porcento' WHERE idOs = 1");

        $controller = $this->controller($this->model(), ['idOsProduto' => '1', 'idProduto' => '1', 'quantidade' => '2', 'preco' => '80', 'tipoDescontoItem' => 'porcento', 'descontoItem' => '10']);
        $controller->adicionarProduto();

        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertFalse($corpo['result']);
        $this->assertSame('O desconto por item não é mais aplicado a OS. Use o desconto geral da OS.', $corpo['message']);
        $this->assertSame(['descontoItem' => 'O desconto por item não é mais aplicado a OS. Use o desconto geral da OS.'], $corpo['erros']);
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) AS n FROM produtos_os')->row()->n, 'Nada foi gravado.');
        $this->assertSame(315.0, (float) $this->db->query('SELECT valor_desconto FROM os WHERE idOs = 1')->row()->valor_desconto, 'O desconto geral da OS não foi tocado.');
        $this->assertSame([], $controller->produtos_model->chamadas, 'O estoque não foi mexido.');

        // Desconto zerado é a única passagem: adiciona sem desconto por item.
        $controller = $this->controller($this->model(), ['idOsProduto' => '1', 'idProduto' => '1', 'quantidade' => '2', 'preco' => '80', 'tipoDescontoItem' => 'porcento', 'descontoItem' => '0']);
        $controller->adicionarProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        $linha = $this->db->query('SELECT * FROM produtos_os ORDER BY idProdutos_os DESC LIMIT 1')->row();
        $this->assertSame(160.0, (float) $linha->subTotal, '2 × 80 sem desconto por item.');
        $this->assertSame(0.0, (float) $linha->desconto);
    }

    public function testAdicionarServicoComDescontoInvalidoDa422ENaoGrava(): void
    {
        $this->criarBanco();

        $controller = $this->controller($this->model(), ['idOs' => '1', 'idServico' => '1', 'quantidade' => '1', 'preco' => '50', 'tipoDescontoItem' => 'real', 'descontoItem' => '51']);
        $controller->adicionarServico();

        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('descontoItem', $corpo['erros']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS n FROM servicos_os')->row()->n);
    }

    public function testAdicionarComDescontoSemAMigrationPedeAtualizarOBanco(): void
    {
        $this->criarBanco();
        $this->db->query('ALTER TABLE produtos_os DROP COLUMN desconto');

        // Política comercial primeiro: desconto novo (não zero) é recusado 422
        // antes de qualquer checagem de schema. A mensagem "Atualizar banco" não
        // é mais o caminho deste POST.
        $controller = $this->controller($this->model(), ['idOsProduto' => '1', 'idProduto' => '1', 'quantidade' => '1', 'preco' => '50', 'tipoDescontoItem' => 'real', 'descontoItem' => '5']);
        $controller->adicionarProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertSame('O desconto por item não é mais aplicado a OS. Use o desconto geral da OS.', $corpo['message']);
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) AS n FROM produtos_os')->row()->n);

        // Sem desconto, adicionar continua funcionando no banco antigo.
        $controller = $this->controller($this->model(), ['idOsProduto' => '1', 'idProduto' => '1', 'quantidade' => '1', 'preco' => '50']);
        $controller->adicionarProduto();
        $this->assertSame(200, $this->resposta($controller)[0]);
        $this->assertSame(3, (int) $this->db->query('SELECT COUNT(*) AS n FROM produtos_os')->row()->n);
    }

    public function testDescontoDoProdutoJaNaOs(): void
    {
        $this->criarBanco();
        $this->db->query("UPDATE produtos_os SET desconto = 10, tipo_desconto = 'porcento', subTotal = 270 WHERE idProdutos_os = 1");
        $this->db->query("UPDATE os SET desconto = 10, valor_desconto = 315, tipo_desconto = 'porcento' WHERE idOs = 1");

        // Política comercial (ebec9d22): aplicar desconto NOVO em item da OS é
        // recusado, mesmo com o item já existente. O POST tenta 30 em reais.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '30', 'subTotal' => '1', 'preco' => '1']);
        $controller->descontoProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertSame('Novos descontos por item não são aceitos. Use o desconto geral da OS.', $corpo['message']);
        $linha = $this->db->query('SELECT * FROM produtos_os WHERE idProdutos_os = 1')->row();
        $this->assertSame(270.0, (float) $linha->subTotal, 'Nada foi alterado.');
        $this->assertSame(10.0, (float) $linha->desconto);

        // A única passagem permitida é 0 explícito: remove o desconto herdado e
        // o item volta a preço x quantidade. O subTotal do POST é ignorado.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '0', 'subTotal' => '1', 'preco' => '1']);
        $controller->descontoProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        $this->assertSame('Desconto do item removido.', $corpo['message']);
        $linha = $this->db->query('SELECT * FROM produtos_os WHERE idProdutos_os = 1')->row();
        $this->assertSame(300.0, (float) $linha->subTotal);
        $this->assertSame(0.0, (float) $linha->desconto);
        $this->assertNull($linha->tipo_desconto);
        $this->assertSame(['produtos', 'servicos', 'anexos', 'anotacoes', 'historico', 'abas', 'totais', 'desconto', 'pix', 'compromissos', 'entrega'], array_keys($corpo['html']));
        $this->assertSame(315.0, (float) $corpo['totais']['total'], 'Bruto 350 com o desconto geral de 10% recalculado.');
        $this->assertSame(0.0, (float) $corpo['totais']['descontoItens']);
    }

    public function testDescontoDoServicoUsaOPrecoDoCadastroQuandoAOsNaoTem(): void
    {
        $this->criarBanco();
        // Serviço antigo: sem preço nem quantidade na OS; o valor vem do cadastro (R$ 50).
        $this->db->query('UPDATE servicos_os SET preco = 0, quantidade = 0, subTotal = 0, desconto = 20, tipo_desconto = \'real\' WHERE idServicos_os = 1');

        // Aplicar desconto novo no serviço é recusado pela política (422).
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'porcento', 'descontoItem' => '20']);
        $controller->descontoServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertSame('Novos descontos por item não são aceitos. Use o desconto geral da OS.', $corpo['message']);

        // A remoção (0) continua calculando sobre o preço do cadastro quando a
        // linha da OS não tem preço nem quantidade: bruto = 1 × 50, item volta a 50.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '0']);
        $controller->descontoServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        $linha = $this->db->query('SELECT * FROM servicos_os WHERE idServicos_os = 1')->row();
        $this->assertSame(50.0, (float) $linha->subTotal);
        $this->assertSame(0.0, (float) $linha->desconto);
        // 300 de produtos e 50 de serviço.
        $this->assertSame(350.0, (float) $corpo['totais']['total']);
        $this->assertSame(0.0, (float) $corpo['totais']['descontoItens']);
    }

    public function testDescontoDoItemValidaEProtege(): void
    {
        $this->criarBanco();
        // Item 1 já tem desconto herdado para permitir a passagem do zero.
        $this->db->query("UPDATE produtos_os SET desconto = 10, tipo_desconto = 'real', subTotal = 290 WHERE idProdutos_os = 1");

        // Valor em branco: o modal exige o campo (0 tira o desconto).
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '']);
        $controller->descontoProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status);
        $this->assertSame('Informe o desconto, ou 0 para tirar.', $corpo['erros']['descontoItem']);

        // Qualquer valor novo é recusado pela política comercial, inclusive acima
        // do valor do item: a proteção precede a validação aritmética.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '300,01']);
        $controller->descontoProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status);
        $this->assertSame('Novos descontos por item não são aceitos. Use o desconto geral da OS.', $corpo['message']);

        // Item de outra OS e item inexistente: com a passagem permitida (0) a
        // posse do item é conferida no model e responde 404.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '2', 'tipoDescontoItem' => 'real', 'descontoItem' => '0']);
        $controller->descontoProduto();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(404, $status, (string) json_encode($corpo));
        $controller = $this->controller($this->model(), ['idOs' => '2', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '0']);
        $controller->descontoServico();
        $this->assertSame(404, $this->resposta($controller)[0]);

        // Sem permissão e OS que não pode mais ser alterada.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '0'], false);
        $controller->descontoProduto();
        $this->assertSame(403, $this->resposta($controller)[0]);
        $controller = $this->controller($this->model(false), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '0']);
        $controller->descontoProduto();
        $this->assertSame(409, $this->resposta($controller)[0], 'OS travada: conflito de estado, não permissão.');

        $this->assertSame(10.0, (float) $this->db->query('SELECT desconto FROM produtos_os WHERE idProdutos_os = 1')->row()->desconto, 'Nada foi gravado.');
    }

    public function testDescontoDoItemSemAMigrationPedeAtualizarOBanco(): void
    {
        $this->criarBanco();
        $this->db->query('ALTER TABLE servicos_os DROP COLUMN desconto');

        // A política recusa desconto novo antes de qualquer checagem de schema.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '5']);
        $controller->descontoServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertSame('Novos descontos por item não são aceitos. Use o desconto geral da OS.', $corpo['message']);

        // A remoção (0) chega ao model e depende das colunas da migration #2880:
        // sem elas o contrato é pedir a atualização do banco.
        $controller = $this->controller($this->model(), ['idOs' => '1', 'idItem' => '1', 'tipoDescontoItem' => 'real', 'descontoItem' => '0']);
        $controller->descontoServico();
        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertStringContainsString('atualiza', $corpo['message']);
    }

    public function testDescontoIgnoraOResultadoDoNavegador(): void
    {
        $this->criarBanco();
        $controller = $this->controller($this->model(), ['idOs' => '1', 'tipoDesconto' => 'porcento', 'desconto' => '10', 'resultado' => '1']);

        $controller->adicionarDesconto();

        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        // trechosDaOs() devolve todas as partes da tela, na ordem do contrato.
        $this->assertSame(['produtos', 'servicos', 'anexos', 'anotacoes', 'historico', 'abas', 'totais', 'desconto', 'pix', 'compromissos', 'entrega'], array_keys($corpo['html']));
        $os = $this->db->query('SELECT * FROM os WHERE idOs = 1')->row();
        $this->assertSame(315.0, (float) $os->valor_desconto, 'O desconto é calculado no servidor (10% de 350); o "resultado" do navegador é ignorado.');
        $this->assertSame('porcento', $os->tipo_desconto);
    }

    public function testAnotacao(): void
    {
        $this->criarBanco();

        $controller = $this->controller($this->model(), ['idOs' => '1', 'anotacao' => '   ']);
        $controller->adicionarAnotacao();
        $this->assertSame(422, $this->resposta($controller)[0]);

        $controller = $this->controller($this->model(), ['idOs' => '1', 'anotacao' => 'Cliente avisado']);
        $controller->adicionarAnotacao();
        $this->assertSame(200, $this->resposta($controller)[0]);
        $anotacao = $this->db->query('SELECT * FROM anotacoes_os')->row();
        $this->assertSame('[Ana] Cliente avisado', $anotacao->anotacao);

        $controller = $this->controller($this->model(), ['idOs' => '2', 'idItem' => (string) $anotacao->idAnotacoes]);
        $controller->excluirAnotacao();
        $this->assertSame(404, $this->resposta($controller)[0], 'A anotação é da OS 1.');
    }

    public function testFaturarGravaLancamentoVinculoEHistorico(): void
    {
        $this->criarBanco();
        $this->db->query('UPDATE os SET valor_desconto = 315 WHERE idOs = 1');
        // O form-faturar da tela posta os_id (e idOs) — contrato do endpoint.
        $controller = $this->controller($this->model(), [
            'os_id' => '1',
            'idOs' => '1',
            'descricao' => 'Fatura de OS Nº: 1',
            'vencimento' => '2026-10-15',
            'formaPgto' => 'Pix',
            'recebido' => '1',
            'recebimento' => '2026-10-10',
            'valor' => '1',
        ]);

        $controller->faturar();

        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(200, $status, (string) json_encode($corpo));
        $this->assertStringEndsWith('os/visualizar/1', $corpo['redirecionar']);

        $lancamento = $this->db->query('SELECT * FROM lancamentos')->row();
        $this->assertSame(350.0, (float) $lancamento->valor);
        $this->assertSame(35.0, (float) $lancamento->desconto);
        $this->assertSame(315.0, (float) $lancamento->valor_desconto);
        $this->assertSame(1, (int) $lancamento->baixado);
        $this->assertSame('2026-10-10', $lancamento->data_pagamento);
        $this->assertSame('receita', $lancamento->tipo);
        $this->assertSame(7, (int) $lancamento->usuarios_id, 'O usuário vem da sessão, não do POST.');

        $os = $this->db->query('SELECT * FROM os WHERE idOs = 1')->row();
        $this->assertSame(1, (int) $os->faturado);
        $this->assertSame('Aberto', $os->status, 'Faturar preserva o status operacional anterior (OPS-03 / T04).');
        $this->assertSame((int) $lancamento->idLancamentos, (int) $os->lancamento, 'os.lancamento passa a ser preenchido.');
        $this->assertNull($os->dataEntrega, 'Faturar não registra entrega física automaticamente.');
        $this->assertNull($this->db->query('SELECT * FROM os_historico')->row(), 'Faturar não grava transição de status Faturado em os_historico.');
    }

    public function testFaturarComErroDeCampoNaoGrava(): void
    {
        $this->criarBanco();
        $controller = $this->controller($this->model(), ['os_id' => '1', 'descricao' => '', 'vencimento' => '', 'formaPgto' => 'Pix']);

        $controller->faturar();

        [$status, $corpo] = $this->resposta($controller);
        $this->assertSame(422, $status, (string) json_encode($corpo));
        $this->assertSame(['descricao', 'vencimento'], array_keys($corpo['erros']));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) AS n FROM lancamentos')->row()->n);
        $this->assertSame(0, (int) $this->db->query('SELECT faturado FROM os WHERE idOs = 1')->row()->faturado);
    }
}
