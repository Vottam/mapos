<?php

declare(strict_types=1);

require_once APPPATH . 'helpers/configuracoes_helper.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Capacidade diária como configuração administrativa, validada no backend.
 *
 * Cobre T07, T08 e T61. O contrato real de `configuracaoDadosDoFormulario()` é
 * respeitado aqui: a aba valida TODOS os seus campos (a tela posta o formulário
 * inteiro), e `config` pode vir preenchido mesmo com erros — quem impede a
 * gravação é o controller, que só salva quando `erros === []`. Por isso as
 * asserções são por chave, nunca "o array inteiro de erros vazio" com payload
 * incompleto.
 */
final class OsCapacidadeConfiguracaoTest extends TestCase
{
    /**
     * Payload válido da aba `os`, com os campos obrigatórios dela vindos da
     * própria definição (`configuracaoCampos`): se a tela ganhar outro campo
     * obrigatório, o teste acompanha em vez de quebrar por deriva.
     *
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function payloadOs(array $extra = []): array
    {
        $campos = configuracaoCampos('os');
        $status = array_keys($campos['os_status_list']['opcoes']);
        $payload = [
            'control_editos' => '1',
            'os_status_list' => array_slice($status, 0, 3),
            'control_2vias' => '0',
            'os_capacidade_diaria' => '3',
            'os_notification' => array_key_first($campos['os_notification']['opcoes']),
            'email_automatico' => '0',
            'os_email_statuses' => [],
            'notifica_whats' => 'teste',
        ];

        return $extra + $payload;
    }

    public function testCampoExisteNaAbaOs(): void
    {
        $campos = configuracaoCampos('os');
        $this->assertArrayHasKey('os_capacidade_diaria', $campos);
        $campo = $campos['os_capacidade_diaria'];
        $this->assertSame('config', $campo['destino']);
        $this->assertSame('numero', $campo['tipo']);
        $this->assertSame('Capacidade diária de ordens de serviço', $campo['rotulo']);
        $this->assertTrue($campo['obrigatorio']);
        $this->assertSame(1, $campo['min']);
        $this->assertStringContainsString('Serviços urgentes podem exceder', $campo['ajuda']);
        $this->assertLessThanOrEqual(64, strlen('os_capacidade_diaria'), 'a chave precisa caber em configuracoes.config varchar(64)');
    }

    #[DataProvider('valoresInvalidos')]
    public function testBackendRecusaValoresInvalidos(string $valor, string $erroEsperado): void
    {
        [$config, , $erros] = configuracaoDadosDoFormulario('os', $this->payloadOs(['os_capacidade_diaria' => $valor]));
        $this->assertArrayHasKey('os_capacidade_diaria', $erros, '"' . $valor . '" deveria ser recusado');
        $this->assertStringContainsString($erroEsperado, $erros['os_capacidade_diaria']);
        // o controller não grava enquanto houver erro
        $this->assertNotSame([], $erros);
    }

    public static function valoresInvalidos(): array
    {
        return [
            'zero' => ['0', 'Use um valor igual ou maior que 1.'],
            'negativo' => ['-2', 'Use só números inteiros.'],
            'flutuante' => ['2.5', 'Use só números inteiros.'],
            'texto' => ['abc', 'Use só números inteiros.'],
            'so_espacos' => ['   ', 'Preencha este campo.'],
            'acima_de_5_digitos' => ['123456', 'Use no máximo 5 dígitos.'],
        ];
    }

    public function testBackendAceitaInteiroPositivo(): void
    {
        foreach (['1', '2', '3', '5', '20', '99999'] as $valor) {
            [$config, , $erros] = configuracaoDadosDoFormulario('os', $this->payloadOs(['os_capacidade_diaria' => $valor]));
            $this->assertSame([], $erros, 'valor ' . $valor . ' deveria ser aceito; veio ' . json_encode($erros, JSON_UNESCAPED_UNICODE));
            $this->assertSame($valor, $config['os_capacidade_diaria']);
        }
    }

    public function testCampoAusenteViraErroDeObrigatoriedade(): void
    {
        $payload = $this->payloadOs();
        unset($payload['os_capacidade_diaria']);
        [, , $erros] = configuracaoDadosDoFormulario('os', $payload);
        $this->assertSame('Preencha este campo.', $erros['os_capacidade_diaria'] ?? null);
    }

    public function testOutrosCamposNumericosPreservamContratoAnterior(): void
    {
        // EMAIL_SMTP_PORT nunca foi obrigatório e precisa continuar aceitando vazio.
        [$config, $env, $erros] = configuracaoDadosDoFormulario('email', [
            'EMAIL_PROTOCOL' => 'smtp',
            'EMAIL_SMTP_HOST' => 'smtp.example.invalid',
            'EMAIL_SMTP_PORT' => '',
            'EMAIL_SMTP_CRYPTO' => 'tls',
            'EMAIL_SMTP_USER' => '',
            'EMAIL_SMTP_PASS' => '',
        ]);
        $this->assertSame([], $erros, 'porta em branco não pode ser recusada: ' . json_encode($erros, JSON_UNESCAPED_UNICODE));
        $this->assertSame('', $env['EMAIL_SMTP_PORT']);

        [, $env2, $erros2] = configuracaoDadosDoFormulario('email', [
            'EMAIL_PROTOCOL' => 'smtp', 'EMAIL_SMTP_PORT' => '587', 'EMAIL_SMTP_CRYPTO' => 'tls',
        ]);
        $this->assertSame([], $erros2);
        $this->assertSame('587', $env2['EMAIL_SMTP_PORT']);

        // garantia_padrao_produto_dias aceita 0 (não declara min) — comportamento antigo
        [$config3, , $erros3] = configuracaoDadosDoFormulario('vendas', [
            'garantia_padrao_produto_dias' => '0',
            'garantia_padrao_servico_dias' => '90',
            'control_estoque' => '1',
            'control_edit_vendas' => '0',
        ]);
        $this->assertSame([], $erros3, 'garantia 0 não pode regredir: ' . json_encode($erros3, JSON_UNESCAPED_UNICODE));
        $this->assertSame('0', $config3['garantia_padrao_produto_dias']);
    }

    public function testPreservacaoDasConfiguracoesDeEmail(): void
    {
        // T61: o campo novo não altera nem move as chaves de notificação; nada de
        // status hardcode — continuam vindo do que o proprietário selecionou.
        [$config, $env, $erros] = configuracaoDadosDoFormulario('os', $this->payloadOs([
            'email_automatico' => '1',
            'os_notification' => 'cliente',
            'os_email_statuses' => ['Finalizado'],
        ]));
        $this->assertSame([], $erros);
        $this->assertSame('3', $config['os_capacidade_diaria']);
        $this->assertSame('1', $config['email_automatico']);
        $this->assertSame('cliente', $config['os_notification']);
        $this->assertSame('["Finalizado"]', $config['os_email_statuses']);
        $this->assertSame([], array_diff_key($env, ['IMPRIMIR_ANEXOS' => true]), 'a aba os não escreve .env além do que já escrevia');
    }

    /** T01/T04/T07 — a lista operacional definitiva tem exatamente sete estados. */
    public function testListaDeStatusNaoGanhaStatusNovo(): void
    {
        // A feature não cria status comercial: as opções continuam as mesmas.
        $campos = configuracaoCampos('os');
        $opcoes = array_keys($campos['os_status_list']['opcoes']);
        $this->assertNotEmpty($opcoes);
        $this->assertNotContains('renegociado', $opcoes);
        $this->assertNotContains('urgente', $opcoes);
        $this->assertContains('Finalizado', $opcoes);
        $this->assertContains('Aberto', $opcoes);
        $this->assertContains('Orçamento', $opcoes);
        $this->assertContains('Sem Conserto', $opcoes);
        $this->assertNotContains('Faturado', $opcoes, 'Faturado não é mais status operacional selecionável.');
        $this->assertNotContains('Entregue', $opcoes, 'Entregue não é mais status operacional selecionável.');
        $this->assertNotContains('Negociação', $opcoes, 'Negociação deixou de ser status operacional.');
        $this->assertNotContains('Aprovado', $opcoes, 'Aprovado deixou de ser status operacional.');
        $this->assertCount(7, $opcoes, 'A lista operacional definitiva possui exatamente os 7 estados aprovados.');
        $this->assertSame(OS_STATUS_OPERACIONAIS_IDS, $opcoes, 'A configuração e a constante devem ter exatamente a mesma lista e ordem.');
    }
}
