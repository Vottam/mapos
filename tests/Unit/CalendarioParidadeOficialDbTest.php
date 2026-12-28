<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_calendario_operacional.php';
require_once APPPATH . 'libraries/Os_calendario_provedores.php';
require_once APPPATH . 'libraries/Os_calendario_funcionamento.php';

use PHPUnit\Framework\TestCase;

/**
 * §6 — paridade do motor local com o calendário OFICIAL já semeado no STAGING.
 *
 * CLASSE DE EVIDÊNCIA: teste de integração SOMENTE-LEITURA. Lê os registros de
 * `os_calendario_dias` do clone (mesmos bytes do dump que originou o STAGING) e
 * confronta com a saída do motor local. Nenhuma escrita: a comparação é feita em
 * memória, então o clone termina a suíte exatamente como começou (a paridade
 * host/container/banco com o STAGING é preservada).
 *
 * Por que isto existe: o requisito §6 manda "utilizar fontes oficiais para confrontar
 * a precisão do calendário de Porto Alegre/RS" e §2 manda "não repetir auditorias já
 * concluídas". A base semeada 2026/2027 é o artefato já validado em fonte oficial pela
 * missão anterior; confrontar o motor novo contra ela prova que a evolução não
 * reclassificou nem duplicou nenhum dia certificado.
 */
final class CalendarioParidadeOficialDbTest extends TestCase
{
    /** @var object|null */
    private $db;

    /** Anos efetivamente semeados no clone/STAGING. */
    private const ANOS = [2026, 2027];

    protected function setUp(): void
    {
        if (getenv('MAPOS_LAB_DB') !== '1') {
            $this->markTestSkipped('Requer MAPOS_LAB_DB=1 e o clone MySQL (leitura somente).');
        }
        try {
            $this->db = $this->conectar();
        } catch (Throwable $e) {
            $this->markTestSkipped('Laboratório indisponível: ' . $e->getMessage());
        }
        if (! $this->db->table_exists('os_calendario_dias')) {
            $this->markTestSkipped('Clone sem os_calendario_dias.');
        }
    }

    protected function tearDown(): void
    {
        if (is_object($this->db) && class_exists('Os_compromisso_prazo', false)) {
            Os_compromisso_prazo::restaurarFuso();
        }
    }

    private function conectar(): object
    {
        defined('VIEWPATH') or define('VIEWPATH', APPPATH . 'views/');
        require_once BASEPATH . 'database/DB.php';
        $db = &DB([
            'dsn' => '', 'hostname' => getenv('LAB_DB_HOSTNAME'), 'username' => getenv('LAB_DB_USERNAME'),
            'password' => getenv('LAB_DB_PASSWORD'), 'database' => getenv('LAB_DB_DATABASE'),
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => true,
            'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci',
            'swap_pre' => '', 'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => false,
        ]);
        if (! is_object($db)) {
            throw new RuntimeException('conexão indisponível');
        }

        return $db;
    }

    /** @return array<string,array<string,mixed>> data => linha oficial persistida */
    private function calendarioOficial(): array
    {
        $saida = [];
        foreach ($this->db->query('SELECT data, tipo, abrangencia, nome, impacta_agenda, referencia, origem, ano FROM os_calendario_dias ORDER BY data')->result_array() as $linha) {
            $saida[(string) $linha['data']] = $linha;
        }

        return $saida;
    }

    /** Mesma regra do produto, sem ampliar a superfície pública dele. */
    private function tipoDaNatureza(string $natureza): string
    {
        $camada = new Os_calendario_funcionamento(['db' => null]);
        $metodo = (new ReflectionClass($camada))->getMethod('tipoDaNatureza');
        $metodo->setAccessible(true);

        return (string) $metodo->invoke($camada, $natureza);
    }

    /** @return array<string,array<string,mixed>> */
    private function motor(int $ano): array
    {
        $camada = new Os_calendario_funcionamento(['db' => null, 'calendario' => new Os_calendario_operacional(['db' => null])]);
        $saida = [];
        foreach ($camada->feriadosLocais($ano, ['pais' => 'Brasil', 'uf' => 'RS', 'municipio' => 'Porto Alegre'])['feriados'] as $linha) {
            $saida[(string) $linha['data']] = $linha;
        }

        return $saida;
    }

    public function testMotorReproduzMesmoConjuntoOficialSemearado(): void
    {
        $oficial = $this->calendarioOficial();
        $this->assertNotEmpty($oficial, 'o clone precisa trazer a base oficial semeada');

        // Contagem por ano: a mesma que o STAGING serve (20 datas/ano).
        $porAno = [];
        foreach ($oficial as $linha) {
            $porAno[(int) $linha['ano']][] = $linha;
        }
        foreach (self::ANOS as $ano) {
            $this->assertArrayHasKey($ano, $porAno, "o clone deveria ter o ano {$ano} semeado");
            $linhasOficiais = $porAno[$ano];
            $linhasMotor = $this->motor($ano);
            $this->assertCount(count($linhasOficiais), $linhasMotor, "o motor não pode acrescentar nem perder datas em {$ano}");

            $oficiaisPorData = [];
            foreach ($linhasOficiais as $linha) {
                $oficiaisPorData[substr((string) $linha['data'], 0, 10)] = $linha;
            }
            $datasOficiais = array_keys($oficiaisPorData);
            $datasMotor = array_keys($linhasMotor);
            sort($datasOficiais);
            sort($datasMotor);
            $this->assertSame($datasOficiais, $datasMotor, "conjunto de datas de {$ano} precisa ser idêntico ao oficial semeado");

            $classificadas = $oficiaisPorData;
            $divergencias = [];
            foreach ($datasOficiais as $data) {
                $esperada = $classificadas[$data];
                $gerada = $linhasMotor[$data];
                $tipoGerado = $this->tipoDaNatureza((string) $gerada['natureza']);
                if ($tipoGerado !== (string) $esperada['tipo']) {
                    $divergencias[] = "{$data} tipo: oficial={$esperada['tipo']} motor={$tipoGerado}";
                }
                if ((string) $gerada['abrangencia'] !== (string) $esperada['abrangencia']) {
                    $divergencias[] = "{$data} abrangência: oficial={$esperada['abrangencia']} motor={$gerada['abrangencia']}";
                }
                $impactaOficial = (int) $esperada['impacta_agenda'] === 1;
                $impactaMotor = $tipoGerado === Os_calendario_operacional::TIPO_FERIADO;
                if ($impactaOficial !== $impactaMotor) {
                    $divergencias[] = "{$data} impacta_agenda: oficial=" . var_export($impactaOficial, true) . " motor=" . var_export($impactaMotor, true);
                }
            }
            $this->assertSame([], $divergencias, "a evolução do calendário não pode reclassificar dia certificado ({$ano})");
        }
    }

    /** O oficial semeado tem exatamente a contagem legal que a fonte diz. */
    public function testContagemDoCalendarioOficialSemeado(): void
    {
        $oficial = $this->calendarioOficial();
        $legais = array_filter($oficial, static fn (array $l): bool => $l['tipo'] === 'feriado_legal');
        $facultativos = array_filter($oficial, static fn (array $l): bool => $l['tipo'] === 'ponto_facultativo');
        $nacionais = array_filter($oficial, static fn (array $l): bool => $l['abrangencia'] === 'nacional');
        $estaduais = array_filter($oficial, static fn (array $l): bool => $l['abrangencia'] === 'estadual');
        $municipais = array_filter($oficial, static fn (array $l): bool => $l['abrangencia'] === 'municipal');

        $total = count($oficial);
        $this->assertGreaterThan(0, $total);
        // Por ano: 13 legais (9 nacional + 1 estadual + 3 municipal) e 7 facultativos.
        $anos = array_unique(array_map(static fn (array $l): int => (int) $l['ano'], array_values($oficial)));
        natsort($anos);
        $anos = array_values($anos);
        $nAnos = count($anos);

        // Uniformidade por ano, medida em inteiros. A versão anterior comparava
        // `$total / $nAnos` com `(float) round($total / $nAnos)`: em PHP, a divisão
        // exata de dois ints devolve int (40/2 === 20) enquanto round() devolve
        // float (20.0), então assertSame() falhava por tipo, não por semântica.
        // A contagem por data é a semântica que importa, e passa a ser aferida
        // diretamente: todo ano tem de ter exatamente a mesma quantidade de dias.
        $porAno = [];
        foreach ($oficial as $linha) {
            $porAno[(int) $linha['ano']] = ($porAno[(int) $linha['ano']] ?? 0) + 1;
        }
        $contagens = array_values($porAno);
        $this->assertCount($nAnos, $contagens, 'cada ano semeado precisa ser contado');
        $this->assertSame(array_fill(0, $nAnos, $contagens[0]), $contagens, 'contagem uniforme por ano');
        $this->assertSame($total, array_sum($contagens), 'a soma por ano não pode perder nem duplicar registros');
        // 20/ano é a contagem oficial semeada (13 legais + 7 facultativos).
        $this->assertSame(20 * $nAnos, $total, 'o oficial semeado tem 20 datas por ano');
        $this->assertSame(13 * $nAnos, count($legais), 'feriados legais por ano: 13 pela lei');
        $this->assertSame(7 * $nAnos, count($facultativos), 'pontos facultativos por ano: 7');
        $this->assertSame(9 * $nAnos, count($nacionais));
        $this->assertSame(1 * $nAnos, count($estaduais));
        // Finados (2/11) é nacional e também figura na lei municipal, mas a linha
        // operacional fica em `nacional`; por isso 10 municipais = 3 legais + 7 facultativos.
        $this->assertSame(10 * $nAnos, count($municipais), '10 datas municipais por ano');

        // Feriado legal municipal é só o que a Lei nº 3.033/1967 sustenta: 3 por ano
        // (2/2, Sexta da Paixão, Corpus Christi). Finados é nacional E municipal, por
        // isso a contagem de abrangência municipal é maior que a de legal municipal.
        $legaisMunicipais = array_filter($legais, static fn (array $l): bool => $l['abrangencia'] === 'municipal');
        $this->assertSame(3 * $nAnos, count($legaisMunicipais), '3 feriados legais municipais por ano');

        // Todo feriado legal bloqueia agenda e nenhum facultativo bloqueia.
        foreach ($legais as $linha) {
            $this->assertSame(1, (int) $linha['impacta_agenda'], "{$linha['data']} legal precisa impactar a agenda");
        }
        foreach ($facultativos as $linha) {
            $this->assertSame(0, (int) $linha['impacta_agenda'], "{$linha['data']} facultativo não pode bloquear a agenda");
        }
    }
}
