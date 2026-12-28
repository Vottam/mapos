<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_calendario_operacional.php';
require_once APPPATH . 'libraries/Os_calendario_provedores.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';

/**
 * §6 — confronto do calendário de Porto Alegre/RS com FONTES OFICIAIS.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário de acurácia normativa. A tabela esperada foi
 * transcrita das fontes oficiais conferidas em 2026-12-21 e confere com os 40 registros
 * já semeados no STAGING (leitura somente-leitura de `os_calendario_dias`: 20 datas por
 * ano em 2026 e 2027, mesma contagem). Não é fixture inventada — é a lei, com referência.
 *
 * Fontes:
 *  - Planalto, Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002):
 *    1/1, 21/4, 1/5, 7/9, 2/11, 15/11, 25/12.
 *  - Planalto, Lei federal nº 6.802/1980 (12/10) e nº 14.759/2023 (20/11).
 *  - Constituição do RS, art. 6º, § 1º (EC estadual nº 11/1995) + Decreto estadual
 *    nº 36.180/1995: 20/9 é data magna e feriado civil no Estado.
 *  - Assembleia Legislativa do RS, Decreto estadual nº 58.607/2026 (calendário de
 *    feriados/pontos facultativos): confirma nacionais + "Feriado Estadual: 20 de
 *    setembro" + municipais de Porto Alegre (2/2 e Corpus Christi).
 *  - SAPL/Procuradoria-Geral do Município de POA, Lei nº 3.033/1967 (alterada pelas
 *    Leis nº 3.550/1971, nº 4.453/1978, nº 11.971/2015, nº 13.591/2023).
 *  - Prefeitura de POA (GCS, 24/03/2025): "Aniversário de Porto Alegre não é feriado
 *    municipal".
 *
 * O teste falha se o motor divergir da lei — o oposto de cobertura por publicidade.
 */
final class CalendarioFonteOficialTest extends TestCase
{
    /** [MM-DD => [natureza, abrangência, base da referência legal]] */
    private const FIXOS = [
        '01-01' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '02-02' => ['feriado_legal', 'municipal', 'Lei municipal de Porto Alegre nº 3.033/1967'],
        '04-21' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '05-01' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '09-07' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '09-20' => ['feriado_legal', 'estadual', 'Constituição do RS'],
        '10-12' => ['feriado_legal', 'nacional', 'Lei federal nº 6.802/1980'],
        '10-28' => ['ponto_facultativo', 'municipal', 'Decreto municipal de Porto Alegre nº 10.149/1991'],
        '11-02' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '11-15' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '11-20' => ['feriado_legal', 'nacional', 'Lei federal nº 14.759/2023'],
        '12-24' => ['ponto_facultativo', 'municipal', 'Decreto municipal de Porto Alegre nº 10.149/1991'],
        '12-25' => ['feriado_legal', 'nacional', 'Lei federal nº 662/1949'],
        '12-31' => ['ponto_facultativo', 'municipal', 'Decreto municipal de Porto Alegre nº 10.149/1991'],
    ];

    /** Datas móveis conferidas por ano (computus), [MM-DD => natureza, abrangência]. */
    private const MOVEIS_POR_ANO = [
        2026 => ['02-16' => ['ponto_facultativo', 'municipal'], '02-17' => ['ponto_facultativo', 'municipal'], '02-18' => ['ponto_facultativo', 'municipal'], '04-02' => ['ponto_facultativo', 'municipal'], '04-03' => ['feriado_legal', 'municipal'], '06-04' => ['feriado_legal', 'municipal']],
        2027 => ['02-08' => ['ponto_facultativo', 'municipal'], '02-09' => ['ponto_facultativo', 'municipal'], '02-10' => ['ponto_facultativo', 'municipal'], '03-25' => ['ponto_facultativo', 'municipal'], '03-26' => ['feriado_legal', 'municipal'], '05-27' => ['feriado_legal', 'municipal']],
    ];

    private function camada(): Os_calendario_funcionamento
    {
        return new Os_calendario_funcionamento([
            'db' => null,
            'calendario' => new Os_calendario_operacional(['db' => null]),
        ]);
    }

    /** @return array<string,array<string,mixed>> data => linha do motor local */
    private function linhasDoMotor(int $ano): array
    {
        $saida = [];
        foreach ($this->camada()->feriadosLocais($ano, ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre'])['feriados'] as $linha) {
            $this->assertArrayNotHasKey((string) $linha['data'], $saida, 'o motor não pode emitir a mesma data duas vezes');
            $saida[(string) $linha['data']] = $linha;
        }

        return $saida;
    }

    public function testConjuntoDePortoAlegreBateComAsFontesOficiais(): void
    {
        foreach ([2026, 2027] as $ano) {
            $linhas = $this->linhasDoMotor($ano);

            foreach (self::FIXOS as $md => [$natureza, $abrangencia, $base]) {
                $data = sprintf('%04d-%s', $ano, $md);
                $this->assertArrayHasKey($data, $linhas, "falta {$data} para {$ano}");
                $esta = $linhas[$data];
                $this->assertSame($natureza, (string) $esta['natureza'], "natureza divergente em {$data}");
                $this->assertSame($abrangencia, (string) $esta['abrangencia'], "abrangência divergente em {$data}");
                $this->assertStringContainsString($base, (string) $esta['referencia'], "a referência de {$data} precisa citar {$base}");
            }

            foreach (self::MOVEIS_POR_ANO[$ano] as $md => [$natureza, $abrangencia]) {
                $data = sprintf('%04d-%s', $ano, $md);
                $this->assertArrayHasKey($data, $linhas, "falta a data móvel {$data} para {$ano}");
                $this->assertSame($natureza, (string) $linhas[$data]['natureza'], "natureza divergente em {$data}");
                $this->assertSame($abrangencia, (string) $linhas[$data]['abrangencia'], "abrangência divergente em {$data}");
            }

            // Nada além do que a lei sustenta (nem mais, nem menos).
            $esperadas = array_merge(
                array_map(static fn ($md): string => sprintf('%04d-%s', $ano, $md), array_keys(self::FIXOS)),
                array_map(static fn ($md): string => sprintf('%04d-%s', $ano, $md), array_keys(self::MOVEIS_POR_ANO[$ano]))
            );
            sort($esperadas);
            $reais = array_keys($linhas);
            sort($reais);
            $this->assertSame($esperadas, $reais, "o motor não pode afirmar data sem fonte para {$ano}");
            $this->assertCount(20, $reais, "Porto Alegre tem 20 datas oficiais por ano (mesma contagem semeada no STAGING)");

            // Feriado legal é o que bloqueia agenda; facultativo não.
            $legais = array_filter($linhas, static fn (array $l): bool => $l['natureza'] === 'feriado_legal');
            // Conferido na base semeada do STAGING (leitura somente-leitura):
            // 9 nacional + 1 estadual + 3 municipal = 13 legais; 7 pontos facultativos.
            $this->assertCount(13, $legais, "13 feriados legais (9 nacional + 1 estadual + 3 municipal) para {$ano}");
            $facultativos = array_filter($linhas, static fn (array $l): bool => $l['natureza'] === 'ponto_facultativo');
            $this->assertCount(7, $facultativos, "7 pontos facultativos para {$ano}");
            $nacionais = array_filter($linhas, static fn (array $l): bool => $l['abrangencia'] === 'nacional');
            $this->assertCount(9, $nacionais);
        }
    }

    /** As datas móveis batem com o computus verificado na suíte de calendário. */
    public function testMoveisDerivamDoComputusEConferemComAsFontes(): void
    {
        foreach ([2026, 2027] as $ano) {
            $moveis = Os_calendario_operacional::moveisDoAno($ano);
            $esperado = self::MOVEIS_POR_ANO[$ano];
            $this->assertSame(sprintf('%04d-%s', $ano, array_key_first($esperado)), $moveis['carnaval_segunda']);
            foreach (['carnaval_segunda', 'carnaval_terca', 'quarta_cinzas', 'quinta_santa', 'sexta_paixao', 'corpus_christi'] as $chave) {
                $this->assertArrayHasKey($chave, $moveis, "o motor precisa conhecer {$chave} de {$ano}");
            }
            // Sexta da Paixão é sempre a immediately anterior ao domingo de Páscoa.
            $pascoa = Os_calendario_operacional::computus($ano);
            $this->assertSame($pascoa->modify('-2 day')->format('Y-m-d'), $moveis['sexta_paixao']);
            $this->assertSame($pascoa->modify('-3 day')->format('Y-m-d'), $moveis['quinta_santa']);
        }
    }

    /** Datas que circulam como feriado e NÃO são: o motor não as inventa. */
    public function testDatasQueNaoSaoFeriadoLegalNaoSaoAfirmadas(): void
    {
        foreach ([2026, 2027] as $ano) {
            $linhas = $this->linhasDoMotor($ano);

            // 8/12 — Imaculada Conceição: era feriado municipal em 1967 e saiu da lista
            // vigente conferida na origem (a relação atual cita 2/2, Finados, Sexta da
            // Paixão e Corpus Christi).
            $this->assertArrayNotHasKey(sprintf('%04d-12-08', $ano), $linhas, '8/12 não é feriado municipal vigente em Porto Alegre');

            // Páscoa (domingo): não consta do art. 1º da Lei nº 662/1949 (redação da Lei
            // nº 10.607/2002) — é repouso semanal (CLT art. 9º, "a"), e domingo já é
            // fechado pela regra de fim de semana.
            $pascoa = Os_calendario_operacional::computus($ano)->format('Y-m-d');
            $this->assertArrayNotHasKey($pascoa, $linhas, 'Páscoa não pode ser promovida a feriado legal');

            // 26/3 — aniversário de Porto Alegre: a Prefeitura desmente (GCS 24/03/2025).
            // Em 2027 a data coincide com a Sexta-feira da Paixão (2027-03-26), que É
            // feriado legal por lei municipal; a asserção correta é sobre a ORIGEM.
            $aniversario = sprintf('%04d-03-26', $ano);
            if (array_key_exists($aniversario, $linhas)) {
                $this->assertSame(Os_calendario_operacional::moveisDoAno($ano)['sexta_paixao'], $aniversario, "{$aniversario} só pode existir por ser Sexta da Paixão");
                $this->assertStringContainsString('Sexta-feira da Paixão', (string) $linhas[$aniversario]['nome']);
            }

            // Quinta-feira Santa: facultativa, nunca feriado legal.
            $quinta = Os_calendario_operacional::moveisDoAno($ano)['quinta_santa'];
            $this->assertArrayHasKey($quinta, $linhas);
            $this->assertSame('ponto_facultativo', (string) $linhas[$quinta]['natureza']);
            $this->assertSame(Os_calendario_operacional::TIPO_FACULTATIVO, $this->camadaTipo($linhas[$quinta]['natureza']), 'facultativo não vira feriado legal na classificação persistida');
        }
    }

    private function camadaTipo(string $natureza): string
    {
        $ref = new ReflectionMethod($this->camada(), 'tipoDaNatureza');
        $ref->setAccessible(true);

        return (string) $ref->invoke($this->camada(), $natureza);
    }

    /** O provedor externo não consegue promover Páscoa a feriado legal. */
    public function testProvedorNaoPromovePascoaAFeriadoLegal(): void
    {
        $provedores = new Os_calendario_provedores();
        foreach ([2026, 2027, 2028] as $ano) {
            $pascoa = Os_calendario_operacional::computus($ano);
            $this->assertNotSame('feriado_legal', $provedores->naturezaDoRegistro('nager', ['date' => $pascoa->format('Y-m-d'), 'type' => 'National'], $pascoa->format('Y-m-d'), 'Easter Sunday'));
            $this->assertNotSame('feriado_legal', $provedores->naturezaDoRegistro('brasilapi', ['date' => $pascoa->format('Y-m-d'), 'type' => 'national'], $pascoa->format('Y-m-d'), 'Páscoa'), 'nome em português também não promove');
        }

        // Sexta da Paixão e Corpus Christi TÊM lei municipal: continuam legais.
        $moveis = Os_calendario_operacional::moveisDoAno(2028);
        foreach (['sexta_paixao' => 'Paixão de Cristo', 'corpus_christi' => 'Corpus Christi'] as $chave => $nome) {
            $this->assertSame('feriado_legal', $provedores->naturezaDoRegistro('brasilapi', ['date' => $moveis[$chave], 'type' => 'local'], $moveis[$chave], $nome), "{$nome} é feriado legal pela Lei nº 3.033/1967 (redação nº 4.453/1978)");
        }
    }

    /** Feriado estadual só é afirmado para a UF com norma conhecida. */
    public function testEstadualSoExisteParaUfComNorma(): void
    {
        $f = $this->camada();
        $rs = $f->feriadosLocais(2026, ['uf' => 'RS', 'municipio' => 'Porto Alegre']);
        $estaduais = array_values(array_filter($rs['feriados'], static fn (array $l): bool => $l['abrangencia'] === 'estadual'));
        $this->assertCount(1, $estaduais, 'RS tem exatamente um feriado estadual com norma');
        $this->assertSame('2026-09-20', (string) $estaduais[0]['data']);
        $this->assertStringContainsString('Constituição do RS', (string) $estaduais[0]['referencia']);
        $this->assertTrue((bool) $rs['tem_estadual']);
        $this->assertTrue((bool) $rs['tem_municipal']);

        $outro = $f->feriadosLocais(2026, ['uf' => 'SC', 'municipio' => 'Florianópolis']);
        $this->assertSame([], array_values(array_filter($outro['feriados'], static fn (array $l): bool => $l['abrangencia'] === 'estadual')));
        $this->assertFalse((bool) $outro['tem_estadual']);
        $this->assertFalse((bool) $outro['tem_municipal']);
        // Federal permanece integral em qualquer localidade.
        $federais = array_filter($outro['feriados'], static fn (array $l): bool => $l['abrangencia'] === 'nacional');
        $this->assertCount(9, $federais, 'a lei federal independe do município configurado (Lei 662/1949 + 6.802/1980 + 14.759/2023)');
    }

    /** Cobertura: Porto Alegre fecha validado; localidade sem fonte declara lacuna. */
    public function testCoberturaRefleteONormaConhecida(): void
    {
        $f = $this->camada();
        $poa = $f->feriadosLocais(2026, ['uf' => 'RS', 'municipio' => 'Porto Alegre']);
        $this->assertSame('validado', (string) Os_calendario_provedores::avaliarCobertura($poa['feriados'], 'RS', $poa)['situacao']);

        $flora = $f->feriadosLocais(2026, ['uf' => 'SC', 'municipio' => 'Florianópolis']);
        $aval = Os_calendario_provedores::avaliarCobertura($flora['feriados'], 'SC', $flora);
        $this->assertNotSame('validado', (string) $aval['situacao']);
        $this->assertNotEmpty($aval['faltando'], 'a lacuna precisa ser declarada, não escondida');
        $this->assertStringContainsString('estadual', implode(',', $aval['faltando']));
        $this->assertStringContainsString('municipal', implode(',', $aval['faltando']));
    }
}
