<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validação de fronteira das ações de compromisso (renegociar / tentativa).
 *
 * A função é pura e serve web, API e testes: o que ela aceita é exatamente o que
 * o serviço recebe. O serviço ainda revalida dia útil, capacidade e data passada —
 * esta camada só garante que a tela não manda lixo nem finge acordo do cliente.
 */
final class OsCompromissoEntradaTest extends TestCase
{
    private const ETAPAS = ['diagnostico', 'orcamento', 'conserto', 'entregas_ok'];

    public function testOsInvalidaRecusada(): void
    {
        foreach ([[], ['os_id' => 'abc'], ['os_id' => 0], ['os_id' => -3], ['os_id' => '12x']] as $post) {
            $r = osEntradaDeCompromissoDoPost($post, true, self::ETAPAS);
            $this->assertNull($r['os_id'], json_encode($post));
            $this->assertArrayHasKey('os_id', $r['erros']);
        }
    }

    public function testRenegociacaoExigeAcordoExplicito(): void
    {
        // F03: ausência, 0, 'não', 'on' sem valor 1 e vazio não viram acordo.
        foreach ([null, 0, '0', 'não', 'true', '', 'sim'] as $acordo) {
            $r = osEntradaDeCompromissoDoPost([
                'os_id' => '10', 'motivo' => 'Aguardando peças', 'data' => '2028-02-14', 'acordo_cliente' => $acordo,
            ], true, self::ETAPAS);
            $this->assertArrayHasKey('acordo_cliente', $r['erros'], 'acordo=' . var_export($acordo, true));
        }
    }

    public function testAcordoNaoConfirmadoNaoVFabricadoNaEntrada(): void
    {
        // A camada anterior devolvia acordo_cliente = 1 sempre que `exigeAcordo`,
        // mesmo com a caixa desmarcada: um chamador que esquecesse de checar
        // `erros` reescrevia a promessa do cliente com concordância inventada.
        foreach ([null, 0, '0', 'não', 'true', '', 'sim', 'on'] as $acordo) {
            $r = osEntradaDeCompromissoDoPost([
                'os_id' => '10', 'motivo' => 'Aguardando peças', 'data' => '2028-02-14', 'acordo_cliente' => $acordo,
            ], true, self::ETAPAS);
            $this->assertNull($r['entrada']['acordo_cliente'], 'acordo=' . var_export($acordo, true) . ' não pode virar 1');
            $this->assertArrayHasKey('acordo_cliente', $r['erros']);
        }
        // caminho sem exigência (regularização/urgência) também nunca injeta 1
        $livre = osEntradaDeCompromissoDoPost(['os_id' => 7, 'data' => '2028-02-14'], false, self::ETAPAS);
        $this->assertNull($livre['entrada']['acordo_cliente']);
    }

    /** @return array<string,array{mixed}> */
    public static function valoresDeAcordo(): array
    {
        return [
            'string 1' => ['1'],
            'inteiro 1' => [1],
            'booleano true' => [true],
        ];
    }

    #[DataProvider('valoresDeAcordo')]
    public function testAcordoValidoAceito(mixed $acordo): void
    {
        $r = osEntradaDeCompromissoDoPost([
            'os_id' => '10', 'motivo' => 'Complexidade técnica', 'data' => '2028-02-14', 'acordo_cliente' => $acordo,
        ], true, self::ETAPAS);
        $this->assertSame([], $r['erros']);
        $this->assertSame(10, $r['os_id']);
        $this->assertSame('2028-02-14', $r['entrada']['data']);
        $this->assertSame(1, $r['entrada']['acordo_cliente'], 'o serviço só recebe o sentinela canônico');
    }

    public function testDataAceitaIsoEBrasileira(): void
    {
        foreach (['2028-02-14', '14/02/2028'] as $data) {
            $r = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'peças', 'data' => $data, 'acordo_cliente' => '1'], true, self::ETAPAS);
            $this->assertSame('2028-02-14', $r['entrada']['data'], $data);
            $this->assertSame([], $r['erros']);
        }
    }

    public function testDataInvalidaNaoPassa(): void
    {
        foreach (['', '  ', 'ontem', '2028-13-01', '30/02/2028', '2028-02-14T10:00'] as $data) {
            $r = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'peças', 'data' => $data, 'acordo_cliente' => '1'], true, self::ETAPAS);
            // '2028-02-14T10:00' é aceito como prefixo ISO real; os demais não
            if ($data === '2028-02-14T10:00') {
                $this->assertSame('2028-02-14', $r['entrada']['data']);
                continue;
            }
            $this->assertArrayHasKey('data', $r['erros'], $data);
            $this->assertNull($r['entrada']['data'] ?? null);
        }
    }

    public function testMotivoObrigatorioELimitado(): void
    {
        $vazio = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => '   ', 'data' => '2028-02-14', 'acordo_cliente' => '1'], true, self::ETAPAS);
        $this->assertArrayHasKey('motivo', $vazio['erros']);

        $longo = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => str_repeat('a', 256), 'data' => '2028-02-14', 'acordo_cliente' => '1'], true, self::ETAPAS);
        $this->assertArrayHasKey('motivo', $longo['erros']);

        $ok = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => str_repeat('a', 255), 'data' => '2028-02-14', 'acordo_cliente' => '1'], true, self::ETAPAS);
        $this->assertSame([], $ok['erros']);
    }

    public function testEtapaSoAceitaAsRegraDoServico(): void
    {
        $valida = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'x', 'data' => '2028-02-14', 'acordo_cliente' => '1', 'etapa' => 'conserto'], true, self::ETAPAS);
        $this->assertSame('conserto', $valida['entrada']['etapa']);
        $this->assertSame([], $valida['erros']);

        $invalida = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'x', 'data' => '2028-02-14', 'acordo_cliente' => '1', 'etapa' => 'invente'], true, self::ETAPAS);
        $this->assertArrayHasKey('etapa', $invalida['erros']);

        // ausente/vazio é opcional e vai como null (o serviço mantém a etapa atual)
        $ausente = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'x', 'data' => '2028-02-14', 'acordo_cliente' => '1'], true, self::ETAPAS);
        $this->assertNull($ausente['entrada']['etapa']);
        $this->assertSame([], $ausente['erros']);
    }

    public function testTentativaDeContatoNaoExigeAcordoNemData(): void
    {
        // T34: registrar tentativa não é renegociação; não pode exigir acordo.
        $r = osEntradaDeCompromissoDoPost(['os_id' => 7, 'observacoes' => 'Liguei três vezes, sem resposta.'], false, self::ETAPAS);
        $this->assertSame([], $r['erros']);
        $this->assertNull($r['entrada']['acordo_cliente']);
        $this->assertNull($r['entrada']['data']);
        $this->assertSame('Liguei três vezes, sem resposta.', $r['entrada']['observacao']);
        $this->assertSame('', $r['entrada']['motivo']);
    }

    public function testUrgenteSomenteValor1(): void
    {
        $ligado = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'x', 'urgente' => '1'], false, self::ETAPAS);
        $this->assertTrue($ligado['entrada']['urgente']);
        foreach (['0', 'true', 'sim', 2, null] as $valor) {
            $r = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => 'x', 'urgente' => $valor], false, self::ETAPAS);
            $this->assertFalse($r['entrada']['urgente'], var_export($valor, true));
        }
    }

    public function testErrosNaoDeixamEntradaParcialUtil(): void
    {
        $r = osEntradaDeCompromissoDoPost(['os_id' => 1, 'motivo' => '', 'data' => 'lixo'], true, self::ETAPAS);
        $this->assertNotSame([], $r['erros']);
        $this->assertArrayHasKey('data', $r['erros']);
        $this->assertArrayHasKey('motivo', $r['erros']);
    }
}
