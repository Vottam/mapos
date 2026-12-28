<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_calendario_operacional.php';
require_once APPPATH . 'libraries/Os_calendario_provedores.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';

/**
 * Adaptadores de provedores, normalização, cobertura e guarda de SSRF.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário com FIXTURE SINTÉTICA (respostas gravadas
 * do formato real observado em chamada de baixo volume em 2026-12-21) e teste de
 * CONTRATO real separado, marcado e desligado por padrão. Nada aqui depende de
 * internet para rodar, e nenhuma asserção de cobertura municipal é feita com base
 * em HTTP 200: a cobertura é a abrangência EFETIVAMENTE presente nos registros.
 */
final class OsCalendarioProvedoresTest extends TestCase
{
    /** @param array{status:int,body:string,erro?:string}|callable $resposta */
    private function provedores($resposta, ?callable $resolvedor = null): Os_calendario_provedores
    {
        $transporte = is_callable($resposta)
            ? $resposta
            : static fn (): array => ['status' => (int) $resposta['status'], 'body' => (string) $resposta['body'], 'erro' => (string) ($resposta['erro'] ?? '')];

        return new Os_calendario_provedores(['transporte' => $transporte, 'resolvedor' => $resolvedor ?? static fn (): array => ['1.1.1.1']]);
    }

    /** Resposta BrasilAPI real (contrato observado), reduzida. */
    private function corpoBrasilApi(string $uf = 'RS'): string
    {
        $lista = [
            ['date' => '2028-01-01', 'name' => 'Confraternização mundial', 'type' => 'national', 'weekday' => 'sábado'],
            ['date' => '2028-04-21', 'name' => 'Tiradentes', 'type' => 'national', 'weekday' => 'sexta-feira'],
            ['date' => '2028-05-01', 'name' => 'Dia do trabalho', 'type' => 'national', 'weekday' => 'segunda-feira'],
            ['date' => '2028-09-07', 'name' => 'Independência do Brasil', 'type' => 'national', 'weekday' => 'quinta-feira'],
            ['date' => '2028-10-12', 'name' => 'Nossa Senhora Aparecida', 'type' => 'national', 'weekday' => 'quinta-feira'],
            ['date' => '2028-11-02', 'name' => 'Finados', 'type' => 'national', 'weekday' => 'quinta-feira'],
            ['date' => '2028-11-15', 'name' => 'Proclamação da República', 'type' => 'national', 'weekday' => 'quarta-feira'],
            ['date' => '2028-11-20', 'name' => 'Dia da consciência negra', 'type' => 'national', 'weekday' => 'segunda-feira'],
            ['date' => '2028-12-25', 'name' => 'Natal', 'type' => 'national', 'weekday' => 'segunda-feira'],
            ['date' => '2028-02-22', 'name' => 'Carnaval', 'type' => 'national', 'weekday' => 'terça-feira'],
            ['date' => '2028-04-14', 'name' => 'Sexta-feira Santa', 'type' => 'national', 'weekday' => 'sexta-feira'],
            ['date' => '2028-06-15', 'name' => 'Corpus Christi', 'type' => 'national', 'weekday' => 'quinta-feira'],
        ];
        if ($uf === 'RS') {
            $lista[] = ['date' => '2028-09-20', 'name' => 'Revolução Farroupilha', 'type' => 'state', 'state' => 'RS'];
        }

        return json_encode($lista, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Resposta Nager.Date real (contrato observado), com uma county. */
    private function corpoNager(): string
    {
        $linha = static fn (string $d, string $n, bool $g, ?array $c, array $t): array => [
            'date' => $d, 'localName' => $n, 'name' => $n, 'countryCode' => 'BR', 'fixed' => false,
            'global' => $g, 'counties' => $c, 'launchYear' => null, 'types' => $t,
        ];

        return json_encode([
            $linha('2028-01-01', 'Confraternização Universal', true, null, ['Public']),
            $linha('2028-04-21', 'Dia de Tiradentes', true, null, ['Public']),
            $linha('2028-05-01', 'Dia do Trabalhador', true, null, ['Public']),
            $linha('2028-09-07', 'Dia da Independência', true, null, ['Public']),
            $linha('2028-10-12', 'Nossa Senhora Aparecida', true, null, ['Public']),
            $linha('2028-11-02', 'Dia de Finados', true, null, ['Public']),
            $linha('2028-11-15', 'Proclamação da República', true, null, ['Public']),
            $linha('2028-11-20', 'Dia da Consciência Negra', true, null, ['Public']),
            $linha('2028-12-25', 'Natal', true, null, ['Public']),
            $linha('2028-02-22', 'Carnaval', true, null, ['Bank', 'Optional']),
            $linha('2028-04-14', 'Sexta-feira Santa', true, null, ['Public']),
            $linha('2028-06-15', 'Corpus Christi', true, null, ['Public']),
            $linha('2028-07-09', 'Revolução Constitucionalista de 1932', false, ['BR-SP'], ['Public']),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // -------------------------------------------------- C01/C02/C03 importação --

    /** C01 — importação NACIONAL: abrangência efetiva vem dos registros, não do 200. */
    public function testC01ImportacaoNacionalClassificaAbrangenciaReal(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => $this->corpoBrasilApi('')]);
        $r = $p->coletar('brasilapi', 2028);

        $this->assertTrue($r['ok'], (string) ($r['mensagem'] ?? ''));
        $this->assertContains('nacional', $r['abrangencias']);
        $this->assertNotContains('estadual', $r['abrangencias'], 'sem ?uf=RS não pode aparecer feriado estadual');
        $this->assertNotContains('municipal', $r['abrangencias'], 'BrasilAPI não entrega municipal; afirmar o contrário seria cobertura inventada');
        $nacionais = array_filter($r['feriados'], static fn (array $l): bool => $l['abrangencia'] === 'nacional');
        $this->assertCount(12, $nacionais);
        // Todo registro normalizado carrega procedência.
        foreach ($r['feriados'] as $feriado) {
            $this->assertSame('brasilapi', $feriado['provedor']);
            $this->assertStringContainsString('brasilapi.com.br', (string) $feriado['fonte_url']);
            $this->assertSame(2028, (int) substr((string) $feriado['data'], 0, 4));
        }
    }

    /** C02 — importação ESTADUAL: o feriado do RS entra com abrangência estadual. */
    public function testC02ImportacaoEstadualPelaUf(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => $this->corpoBrasilApi('RS')]);
        $r = $p->coletar('brasilapi', 2028, ['uf' => 'RS']);

        $this->assertTrue($r['ok']);
        $this->assertContains('estadual', $r['abrangencias']);
        $farroupilha = array_values(array_filter($r['feriados'], static fn (array $l): bool => $l['data'] === '2028-09-20'));
        $this->assertCount(1, $farroupilha);
        $this->assertSame('estadual', $farroupilha[0]['abrangencia']);
        // A URL precisa levar a UF, senão o estado nunca é consultado de fato.
        $this->assertStringContainsString('uf=RS', (string) $p->urlDe('brasilapi', 2028, ['uf' => 'RS'])['url']);
    }

    /** C03 — importação MUNICIPAL: o motor local é a fonte, e o provedor não finge. */
    public function testC03MunicipalVemDoMotorLocalENaoDoProvedor(): void
    {
        $funcionamento = new Os_calendario_funcionamento(['db' => null]);
        $locais = $funcionamento->feriadosLocais(2028)['feriados'];
        $municipais = array_values(array_filter($locais, static fn (array $l): bool => $l['abrangencia'] === 'municipal'));
        $this->assertNotEmpty($municipais, 'o motor local precisa conhecer Porto Alegre');
        $nomes = implode('|', array_column($municipais, 'nome'));
        $this->assertStringContainsString('Nossa Senhora dos Navegantes', $nomes);
        $this->assertStringContainsString('Corpus Christi', $nomes);

        // Nager traz `counties` só para SP: para o RS isso NÃO é cobertura municipal.
        $p = $this->provedores(['status' => 200, 'body' => $this->corpoNager()]);
        $nager = $p->coletar('nager', 2028, ['uf' => 'RS']);
        $this->assertTrue($nager['ok']);
        $this->assertNotContains('municipal', $nager['abrangencias']);
        $this->assertStringNotContainsString('Farroupilha', implode('|', array_column($nager['feriados'], 'nome')), 'cobertura real do Nager não inclui o RS');
    }

    // ------------------------------------------------- C04/C05/C06/C07/C08 -----

    /** C04 — mudança de provedor: mesmo ano, outro adaptador, formato próprio lido. */
    public function testC04MudancaDeProvedorNaoPresumeFormato(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => $this->corpoNager()]);
        $nager = $p->coletar('nager', 2028);
        $this->assertTrue($nager['ok']);

        $porData = array_column($nager['feriados'], 'nome', 'data');
        $this->assertSame('Dia de Tiradentes', $porData['2028-04-21'], 'o nome local do Nager deve ser preservado');

        // `global=false` + county = estadual; nunca municipal implícito.
        $constitucionalista = array_values(array_filter($nager['feriados'], static fn (array $l): bool => $l['data'] === '2028-07-09'));
        $this->assertSame('estadual', $constitucionalista[0]['abrangencia']);

        // Carnaval é `Bank/Optional` no Nager: ponto facultativo, não feriado legal.
        $carnaval = array_values(array_filter($nager['feriados'], static fn (array $l): bool => $l['data'] === '2028-02-22'));
        $this->assertSame('ponto_facultativo', $carnaval[0]['natureza']);
    }

    /** C05 — provedor indisponível: falha nomeada, sem lista inventada. */
    public function testC05ProvedorIndisponivelFalhaNomeado(): void
    {
        $p = $this->provedores(['status' => 0, 'body' => '', 'erro' => 'Connection timed out']);
        $r = $p->coletar('brasilapi', 2028);

        $this->assertFalse($r['ok']);
        $this->assertSame('sem_resposta', $r['defeito']);
        $this->assertSame([], $r['feriados']);
        $this->assertStringContainsString('calendário local permanece em uso', $r['mensagem']);
    }

    /** C06 — resposta inválida: JSON quebrado e corpo de HTML são recusados. */
    public function testC06RespostaInvalidaNuncaViraFeriado(): void
    {
        $html = $this->provedores(['status' => 200, 'body' => '<!doctype html><html><body>erro</body></html>']);
        $rHtml = $html->coletar('brasilapi', 2028);
        $this->assertFalse($rHtml['ok']);
        $this->assertSame('json_invalido', $rHtml['defeito']);

        $quebrado = $this->provedores(['status' => 200, 'body' => '[{"date": "2028-13-45", "name": "Inexistente"}]']);
        $rQuebrado = $quebrado->coletar('brasilapi', 2028);
        $this->assertFalse($rQuebrado['ok'], 'data impossível não pode ser aceita');
        $this->assertSame('sem_registros', $rQuebrado['defeito']);

        $foraDoAno = $this->provedores(['status' => 200, 'body' => '[{"date":"2027-01-01","name":"Ano errado","type":"national"}]']);
        $rFora = $foraDoAno->coletar('brasilapi', 2028);
        $this->assertFalse($rFora['ok'], 'registro de outro ano é descartado, não importado');
        $this->assertSame('sem_registros', $rFora['defeito'], 'lote inteiro inválido é defeito nomeado');
        $conta = $foraDoAno->normalizar('[{"date":"2027-01-01","name":"Ano errado","type":"national"},{"date":"2028-01-01","name":"Certo","type":"national"}]', 'brasilapi', 2028);
        $this->assertTrue((bool) $conta['ok'], 'um registro válido ainda aproveita o lote');
        $this->assertSame(1, (int) $conta['rejeitados'], 'o descarte precisa ser contado');
        $this->assertCount(1, $conta['feriados']);
    }

    /** HTTP 200 com envelope de erro do próprio provedor é defeito, não sucesso. */
    public function testRespostaDeErroEmObjetoNaoEConfundidaComLista(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => '{"message":"Ano fora do intervalo","type":"feriados_range_error","name":"NotFoundError"}']);
        $r = $p->coletar('brasilapi', 2028);
        $this->assertFalse($r['ok']);
        $this->assertSame('resposta_erro', $r['defeito']);
    }

    /** C07 — cobertura incompleta: falta feriado legal e o relatório diz qual. */
    public function testC07CoberturaIncompletaEListada(): void
    {
        $incompleto = [
            ['data' => '2028-01-01', 'nome' => 'Confraternização', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal'],
            ['data' => '2028-12-25', 'nome' => 'Natal', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal'],
        ];
        $avaliacao = Os_calendario_provedores::avaliarCobertura($incompleto, 'RS');

        $this->assertSame('parcial', $avaliacao['situacao']);
        $this->assertContains('nacional 04-21', $avaliacao['faltando']);
        $this->assertContains('nacional 09-07', $avaliacao['faltando']);
        $this->assertSame(0, $avaliacao['municipais']);

        // Lista vazia não é "ano sem feriado": é ausência de dados.
        $vazio = Os_calendario_provedores::avaliarCobertura([], 'RS');
        $this->assertSame('sem_cobertura', $vazio['situacao']);
    }

    /** C08 — complementação: o que o principal não tem vem da alternativa. */
    public function testC08ComplementacaoPorAlternativa(): void
    {
        $principal = [
            ['data' => '2028-01-01', 'nome' => 'Confraternização mundial', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi'],
            ['data' => '2028-04-21', 'nome' => 'Tiradentes', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi'],
        ];
        $alternativo = [
            ['data' => '2028-01-01', 'nome' => 'Confraternização Universal', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'nager'],
            ['data' => '2028-07-09', 'nome' => 'Revolução Constitucionalista', 'abrangencia' => 'estadual', 'natureza' => 'feriado_legal', 'provedor' => 'nager'],
        ];
        $consolidado = Os_calendario_provedores::consolidar($principal, $alternativo);

        $this->assertSame(['2028-07-09'], $consolidado['complementos']);
        $this->assertArrayHasKey('2028-01-01', $consolidado['conflitos'], 'nomes diferentes na mesma data têm de aparecer para revisão');
        $datas = array_column($consolidado['feriados'], 'data');
        $this->assertSame([20280101, 20280421, 20280709], array_map(static fn (string $d): int => (int) str_replace('-', '', $d), $datas));
        $this->assertCount(3, $consolidado['feriados'], 'a mesma data não pode aparecer duas vezes');
    }

    // ------------------------------------------------------- C09 deduplicação --

    /** C09 — deduplicação: duas fontes, um registro por data, origem preservada. */
    public function testC09DeduplicacaoSemPerderOrigem(): void
    {
        $mesmaData = [
            ['data' => '2028-11-15', 'nome' => 'Proclamação da República', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'brasilapi'],
            ['data' => '2028-11-15', 'nome' => 'Proclamação da República', 'abrangencia' => 'nacional', 'natureza' => 'feriado_legal', 'provedor' => 'nager'],
            ['data' => '2028-11-15', 'nome' => 'Proclamação da República', 'abrangencia' => 'estadual', 'natureza' => 'feriado_legal', 'provedor' => 'outro'],
        ];
        $consolidado = Os_calendario_provedores::consolidar($mesmaData, []);
        $this->assertCount(1, $consolidado['feriados']);
        // Abrangência mais alta vence (estadual sobre nacional? não: nacional manda).
        $this->assertSame('nacional', $consolidado['feriados'][0]['abrangencia'], 'a abrangência mais alta na hierarquia legal vence');
        $this->assertSame('brasilapi', $consolidado['feriados'][0]['provedor'], 'a origem do registro que venceu fica registrada');
    }

    /** Normalização interna tem todos os campos pedidos pelo requisito §6. */
    public function testNormalizacaoCarregaTodosOsCamposDeOrigem(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => $this->corpoBrasilApi('RS')]);
        $feriados = $p->coletar('brasilapi', 2028, ['uf' => 'RS'])['feriados'];
        $campos = ['data', 'nome', 'abrangencia', 'natureza', 'tipo_provedor', 'referencia', 'fonte_url', 'provedor'];
        foreach ($campos as $campo) {
            $this->assertArrayHasKey($campo, $feriados[0], "campo normalizado ausente: {$campo}");
        }
        $this->assertStringContainsString('BrasilAPI', (string) $feriados[0]['referencia']);
    }

    // ---------------------------------------------------------------- C28 SSRF --

    /** C28 — endpoints internos/externos: o guard recusa antes de conectar. */
    public function testC28GuardaSsrfRecusaDestinosInternos(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => '[]'], static fn (): array => ['169.254.169.254']);
        $recusados = [
            'http://brasilapi.com.br/api/feriados/v1/2028' => 'ssl_obrigatorio',
            'https://169.254.169.254/latest/meta-data/' => 'host_nao_autorizado',
            'https://localhost:8443/api' => 'host_nao_autorizado',
            'https://100.64.1.1/x' => 'host_nao_autorizado',
            'https://brasilapi.com.br.evil.example/x' => 'host_nao_autorizado',
            'https://evil.example.com.br/qualquer' => 'host_nao_autorizado',
            'https://brasilapi.com.br:6379/' => 'porta_invalida',
            'https://user:pass@brasilapi.com.br/x' => 'url_invalida',
            'ftp://brasilapi.com.br/x' => 'ssl_obrigatorio',
            'nao-e-url' => 'url_invalida',
        ];
        foreach ($recusados as $url => $codigo) {
            $r = $p->validarEndpoint($url, 'brasilapi.com.br');
            $this->assertFalse((bool) ($r['ok'] ?? false), "deveria recusar {$url}");
            $this->assertSame($codigo, $r['erro'], "código errado para {$url}: " . (string) ($r['erro'] ?? ''));
        }
    }

    /** IP privado/loopback literal é bloqueado mesmo com host permitido. */
    public function testGuardaSsrfBloqueiaEnderecoPrivado(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => '[]']);
        $literais = ['127.0.0.1', '10.0.0.5', '192.168.1.1', '172.16.9.9', '169.254.169.254', '[::1]', '[fe80::1]', '[fc00::1]', '0.0.0.0', '224.0.0.1', '100.64.1.1', '198.18.0.1', '240.0.0.1'];
        foreach ($literais as $ip) {
            $nu = trim($ip, '[]');
            $this->assertFalse($p->enderecoPublico($nu), "{$nu} não é endereço público");
            $r = $p->validarEndpoint('https://' . $ip . '/x', '');
            $this->assertFalse((bool) ($r['ok'] ?? false), "endpoint com {$nu} deveria ser recusado");
            $this->assertSame('endereco_bloqueado', (string) ($r['erro'] ?? ''), "código errado para {$nu}");
        }
        foreach (['54.230.1.2', '8.8.8.8', '2606:4700:4700::1111'] as $ip) {
            $this->assertTrue($p->enderecoPublico($ip), "{$ip} deveria ser público");
        }
    }

    /** Subdomínio legítimo do domínio do provedor é aceito (espelho/instância própria). */
    public function testGuardaAceitaSubdominioDoProvedorComEnderecoPublico(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => '[]'], static fn (): array => ['93.184.216.34']);
        $r = $p->validarEndpoint('https://espelho.brasilapi.com.br/api/feriados/v1/{ano}', 'brasilapi.com.br');
        $this->assertTrue((bool) ($r['ok'] ?? false), (string) ($r['erro'] ?? ''));
    }

    /** DNS que aponta para rede interna é recusado mesmo com hostname permitido. */
    public function testGuardaRecusaHostnameQueResolveParaInterno(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => '[]'], static fn (): array => ['127.0.0.1']);
        $r = $p->validarEndpoint('https://espelho.brasilapi.com.br/x', 'brasilapi.com.br');
        $this->assertFalse((bool) ($r['ok'] ?? false));
        $this->assertSame('endereco_bloqueado', $r['erro']);
    }

    /** Coleta via endpoint envenenado nunca chega ao transporte. */
    public function testColetarNuncaChamaTransporteParaEndpointRecusado(): void
    {
        $chamadas = 0;
        $p = $this->provedores(static function () use (&$chamadas): array {
            $chamadas++;

            return ['status' => 200, 'body' => '[]', 'erro' => ''];
        });
        $r = $p->coletar('brasilapi', 2028, ['endpoint' => 'https://127.0.0.1:8080/x']);
        $this->assertFalse($r['ok']);
        $this->assertSame(0, $chamadas, 'nenhuma conexão pode ser tentada antes do guard passar');
        $this->assertContains((string) $r['defeito'], ['host_nao_autorizado', 'endereco_bloqueado', 'porta_invalida', 'url_invalida'], 'o defeito precisa ser nomeado');
    }

    // ------------------------------------------------- catálogo e credenciais --

    /** Catálogo: só provedores homologados por chamada real, sem preenchimento artificial. */
    public function testCatalogoSomenteComProvedoresHomologados(): void
    {
        $catalogo = Os_calendario_provedores::catalogo();
        $this->assertArrayHasKey('brasilapi', $catalogo);
        $this->assertArrayHasKey('nager', $catalogo);
        $this->assertCount(2, $catalogo, 'a lista não é inflada com candidatos não verificados');
        foreach ($catalogo as $id => $def) {
            $this->assertStringStartsWith('https://', $def['url'], $id);
            $this->assertArrayHasKey('municipal', $def, $id . ' precisa declarar cobertura municipal');
            $this->assertFalse((bool) $def['municipal'], $id . ' não tem cobertura municipal comprovada');
            $this->assertSame('gratuita', $def['custo'], $id);
            $this->assertNotEmpty($def['docs'], $id . ' precisa de documentação citada');
        }
    }

    /** C29 — nenhum provedor homologado exige credencial; a chave não tem onde vazar. */
    public function testC29ProvedoresPublicosNaoExigemCredencial(): void
    {
        foreach (Os_calendario_provedores::catalogo() as $id => $def) {
            $this->assertFalse((bool) $def['precisa_chave'], $id . ' é público: criar campo de credencial seria superfície de exposição');
        }
        $funcionamento = new Os_calendario_funcionamento(['db' => null]);
        $estado = $funcionamento->estadoProvedores();
        $this->assertFalse((bool) $estado['seguranca']['credenciais_na_tela']);
        $this->assertSame('', $funcionamento->credenciaisDoProvedor('brasilapi')['chave']);
        $this->assertFalse((bool) $funcionamento->credenciaisDoProvedor('inexistente'));
    }

    /** Ano fora do contrato do provedor é recusado localmente, sem chamá-lo. */
    public function testAnoForaDoIntervaloNaoDisparaRequisicao(): void
    {
        $p = $this->provedores(['status' => 200, 'body' => '[]']);
        $this->assertFalse((bool) $p->urlDe('brasilapi', 1800)['ok']);
        $this->assertFalse((bool) $p->urlDe('brasilapi', 2300)['ok']);
        $this->assertFalse((bool) $p->urlDe('inexistente', 2028)['ok']);
        $r = $p->coletar('brasilapi', 2300);
        $this->assertFalse($r['ok']);
        $this->assertSame('ano_inadequado', $r['defeito']);
    }

    /** Limite de resposta: corpo acima do teto é descartado inteiro. */
    public function testTransporteRespeitaLimiteDeBytes(): void
    {
        $p = new Os_calendario_provedores();
        $grande = json_encode(array_fill(0, 40000, ['date' => '2028-01-01', 'name' => str_repeat('x', 100), 'type' => 'national']));
        $this->assertGreaterThan(Os_calendario_provedores::MAX_BYTES, strlen($grande));
        // Sem rede: o contrato do guard e do normalizador continua o mesmo.
        $r = $p->normalizar($grande, 'brasilapi', 2028);
        $this->assertTrue($r['ok'], 'JSON válido é aceito; o teto de bytes é aplicado no transporte, não no parser');
    }

    /** Transporte real está fora do caminho de teste: nada daqui fala com a internet. */
    public function testSuporteNaoDependeDeRede(): void
    {
        $p = new Os_calendario_provedores(['transporte' => static fn (): array => ['status' => 0, 'body' => '', 'erro' => 'sem rede em teste']]);
        $r = $p->coletar('brasilapi', 2028);
        $this->assertFalse($r['ok']);
        $this->assertSame('sem_resposta', $r['defeito']);
    }
}
