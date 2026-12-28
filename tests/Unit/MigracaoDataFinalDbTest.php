<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'libraries/Os_compromisso_service.php';
require_once APPPATH . 'models/Os_compromisso_model.php';
require_once APPPATH . 'database/migrations/20261222020000_migrate_data_final_para_compromisso.php';

use PHPUnit\Framework\TestCase;

/**
 * §6 — ensaio da migration de dados legados no clone MySQL REAL, com auto-limpeza.
 *
 * CLASSE DE EVIDÊNCIA: teste de integração contra MySQL 8.4 no clone do STAGING
 * (mesmos bytes do dump que originou o staging). Não é fixture: as 274 OS e as
 * datas `dataFinal` são as do próprio clone, e a reconciliação é feita sobre elas.
 *
 * Por que é um teste e não um script descartável: o `down()` da migration é parte
 * da prova exigida (§6 "demonstrar que nenhuma data válida foi perdida" + rollback
 * disponível). Rodar up→up→down dentro de um teste com teardown auto-restaura o
 * clone ao estado original e, ao mesmo tempo, certifica que o rollback funciona.
 * Um shell script teria que restaurar por dump, o que não prova nada sobre o
 * `down()` e ainda corre o risco de deixar o clone diferente do STAGING.
 *
 * O que é medido (todas as asserções vêm de contagem/consulta real):
 *  - inventário: quantas OS têm data legada, quantas já têm compromisso
 *  - regra A/G: OS de oficina sem compromisso vira exatamente 1 linha `ativo`
 *  - regra E:   OS encerrada sem compromisso vira 1 linha `histórico` (sem reserva)
 *  - regra B/C: compromisso pré-existente permanece byte-idêntico
 *  - regra D:   OS sem data não ganha linha
 *  - regra F:   nenhuma linha fabrica data técnica, acordo, autor ou sobre-reserva
 *  - idempotência: segunda execução não duplica, não sobrescreve, não desloca
 *  - §16: a migration não reescreve NENHUMA coluna de `os` (dados, financeiro,
 *         garantia, entrega ficam byte-idênticos)
 *  - rollback: down() remove exatamente e somente o que up() criou
 */
final class MigracaoDataFinalDbTest extends TestCase
{
    private const MARCADOR = Migration_migrate_data_final_para_compromisso::MARCADOR;

    /** @var object|null */
    private $db;

    /** @var array<string,mixed>|null */
    private ?array $snapshot = null;

    /** @var list<array<string,mixed>> estados de os_compromissos para restaurar */
    private array $restoreComp = [];

    private int $restoreNextId = 0;

    /** @var list<string> */
    private array $fotografiasDeOsvaziadas = [];

    protected function setUp(): void
    {
        if (getenv('MAPOS_LAB_DB') !== '1') {
            $this->markTestSkipped('Requer MAPOS_LAB_DB=1 e o clone MySQL.');
        }
        defined('VIEWPATH') or define('VIEWPATH', APPPATH . 'views/');
        require_once BASEPATH . 'database/DB.php';
        $db = &DB([
            'dsn' => '', 'hostname' => getenv('LAB_DB_HOSTNAME'), 'username' => getenv('LAB_DB_USERNAME'),
            'password' => getenv('LAB_DB_PASSWORD'), 'database' => getenv('LAB_DB_DATABASE'),
            'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false, 'db_debug' => true,
            'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci',
            'swap_pre' => '', 'encrypt' => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => false,
        ]);
        $this->db = is_object($db) ? $db : null;
        if (! is_object($this->db)) {
            $this->markTestSkipped('Laboratório indisponível.');
        }
        if (! $this->db->table_exists('os_compromissos') || ! $this->db->field_exists('dataFinal', 'os')) {
            $this->markTestSkipped('Clone sem modelo de compromissos ou sem coluna legada.');
        }
        $this->snapshot = $this->fotografar();
        $this->restoreNextId = 1 + (int) ($this->db->query('SELECT COALESCE(MAX(id),0) m FROM os_compromissos')->row()->m ?? 0);
    }

    protected function tearDown(): void
    {
        if (! is_object($this->db)) {
            return;
        }
        // Auto-limpeza determinística: remove o que o teste criou (marcador) e
        // devolve AUTO_INCREMENT ao valor original, para o clone terminar a suíte
        // exatamente como começou — inclusive para as suítes seguintes.
        $this->db->query('DELETE FROM os_compromissos WHERE observacoes = ' . $this->db->escape(self::MARCADOR));
        if ($this->restoreNextId > 0) {
            $this->db->query('ALTER TABLE os_compromissos AUTO_INCREMENT = ' . $this->restoreNextId);
        }
    }

    /** @return array<string,mixed> fotografia comparável das tabelas tocadas */
    private function fotografar(): array
    {
        $os = [];
        foreach ($this->db->query('SELECT idOs, status, dataFinal, dataEntrega, garantia, faturado, valor_desconto, desconto, clientes_id, urgente FROM os ORDER BY idOs')->result_array() as $linha) {
            $os[(int) $linha['idOs']] = $linha;
        }
        $comp = [];
        foreach ($this->db->query('SELECT id, os_id, etapa, estado, urgencia, sobre_reserva, data_comprometida, data_efetiva, resolvido_em, acordo_cliente, motivo, observacoes, usuarios_id, parent_id, origem, verificado, criado_em FROM os_compromissos ORDER BY id')->result_array() as $linha) {
            $comp[(int) $linha['id']] = $linha;
        }
        $hist = (int) $this->db->query('SELECT COUNT(*) n FROM os_compromisso_historico')->row()->n;
        $financeiro = (string) $this->db->query('SELECT COALESCE(SUM(CAST(valor_desconto AS DECIMAL(20,4))),0) v FROM os')->row()->v;

        return ['os' => $os, 'comp' => $comp, 'hist' => $hist, 'financeiro' => $financeiro];
    }

    /** A migration sob ensaio, com o handle MySQL real injetado. */
    private function migracao(): Migration_migrate_data_final_para_compromisso
    {
        $m = new Migration_migrate_data_final_para_compromisso();
        $m->db = $this->db;

        return $m;
    }

    /** @return array<string,array<string,mixed>> as OS sem compromisso e com data válida */
    private function candidatas(): array
    {
        $linhas = $this->db->query(
            'SELECT o.idOs, o.status, o.dataFinal FROM os o
             WHERE o.dataFinal IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM os_compromissos oc WHERE oc.os_id = o.idOs)
               AND o.dataFinal >= "2000-01-01"
             ORDER BY o.idOs'
        )->result_array();

        $saida = [];
        foreach ($linhas as $l) {
            $saida[(int) $l['idOs']] = $l;
        }

        return $saida;
    }

    /** @return list<string> */
    private function statusDeOficina(): array
    {
        require_once APPPATH . 'helpers/painel_helper.php';

        return array_values(array_unique(array_merge((array) PAINEL_OS_ANDAMENTO, (array) PAINEL_OS_ORCAMENTO)));
    }

    /** @return list<string> */
    private function statusEncerrados(): array
    {
        return ['Entregue', 'Finalizado', 'Faturado', 'Cancelado', 'Sem Conserto'];
    }

    /** @return array<int,array<string,mixed>> linhas criadas pela migration */
    private function criadas(): array
    {
        $saida = [];
        foreach ($this->db->query('SELECT * FROM os_compromissos WHERE observacoes = ' . $this->db->escape(self::MARCADOR) . ' ORDER BY id')->result_array() as $l) {
            $saida[(int) $l['os_id']] = $l;
        }

        return $saida;
    }

    public function testInventarioMedidoNaoEPresumido(): void
    {
        // O teste se recusa a rodar contra um clone vazio: sem datas legadas não há
        // o que provar, e um "PASS" sobre 0 linhas seria falso.
        $candidatas = $this->candidatas();
        $this->assertNotEmpty($candidatas, 'o clone precisa trazer dataFinal legado para o ensaio ter sentido');

        $comData = array_filter($this->snapshot['os'], static fn (array $o): bool => ($o['dataFinal'] ?? '') !== '' && $o['dataFinal'] !== null);
        $this->assertGreaterThan(0, count($comData));

        // Nenhuma presunção de baseline: a contagem vem do clone atual, não de um
        // número fixo registrado em documentação anterior.
        $this->assertSame(count($this->snapshot['os']), (int) $this->db->query('SELECT COUNT(*) n FROM os')->row()->n);

        $destinoAtivo = array_filter($candidatas, fn (array $l): bool => in_array((string) $l['status'], $this->statusDeOficina(), true));
        $destinoHistorico = array_filter($candidatas, fn (array $l): bool => in_array((string) $l['status'], $this->statusEncerrados(), true));
        $foraDeAmbos = array_filter($candidatas, fn (array $l): bool => ! in_array((string) $l['status'], $this->statusDeOficina(), true)
            && ! in_array((string) $l['status'], $this->statusEncerrados(), true));

        $this->assertNotEmpty($destinoAtivo, 'deve haver OS de oficina com data legada');
        $this->assertNotEmpty($destinoHistorico, 'deve haver OS encerrada com data legada');
        // Se algum status do fork estiver fora dos dois conjuntos, a migration não
        // pode silenciosamente criar reserva: o caso precisa ser visível aqui.
        $this->assertSame([], array_keys($foraDeAmbos), 'status fora dos dois universos conhecidos: ' . implode(',', array_unique(array_column(array_values($foraDeAmbos), 'status'))));
    }

    public function testMigracaoAplicaRegrasPorStatusEContraConcreto(): void
    {
        $candidatas = $this->candidatas();
        $esperadoAtivo = array_filter($candidatas, fn (array $l): bool => in_array((string) $l['status'], $this->statusDeOficina(), true));
        $esperadoHistorico = array_filter($candidatas, fn (array $l): bool => in_array((string) $l['status'], $this->statusEncerrados(), true));

        $this->migracao()->up();

        $criadas = $this->criadas();
        $this->assertCount(count($esperadoAtivo) + count($esperadoHistorico), $criadas,
            'a migration criou ' . count($criadas) . ' linhas; esperadas ' . (count($esperadoAtivo) + count($esperadoHistorico)));

        // Regra A/G: OS de oficina -> exatamente uma linha ativa, com a data legada.
        foreach ($esperadoAtivo as $id => $linha) {
            $nova = $criadas[$id] ?? null;
            $this->assertIsArray($nova, "OS $id deveria ter recebido compromisso");
            $this->assertSame('ativo', (string) $nova['estado'], "OS $id de oficina precisa reservar vaga");
            $this->assertSame((string) $linha['dataFinal'], (string) $nova['data_comprometida'], "OS $id: data migrada != data legada");
            $this->assertSame('legado', (string) $nova['origem'], "OS $id: origem deve identificar a procedência legacy");
        }

        // Regra E: OS encerrada -> linha histórica, SEM reserva ativa.
        foreach ($esperadoHistorico as $id => $linha) {
            $nova = $criadas[$id] ?? null;
            $this->assertIsArray($nova, "OS encerrada $id deveria guardar a referência histórica");
            $this->assertSame('historico', (string) $nova['estado'], "OS $id encerrada não pode reativar reserva");
            $this->assertSame((string) $linha['dataFinal'], (string) $nova['data_comprometida']);
        }

        // Regra F: nada fabricado.
        foreach ($criadas as $id => $nova) {
            $this->assertNull($nova['data_efetiva'], "OS $id: data técnica não existia no legado");
            $this->assertNull($nova['resolvido_em'], "OS $id: resolução não pode ser inventada");
            $this->assertNull($nova['acordo_cliente'], "OS $id: acordo do cliente não pode ser presumido");
            $this->assertNull($nova['usuarios_id'], "OS $id: autor não pode ser fabricado");
            $this->assertSame(0, (int) $nova['verificado'], "OS $id: linha legada fora do denominador de qualidade");
            $this->assertSame(0, (int) $nova['sobre_reserva'], "OS $id: sobre-reserva é fato da reserva, não da previsão");
            $this->assertNull($nova['parent_id'], "OS $id: renegociação inexistente não pode ser simulada");
        }
    }

    public function testCompromissoNaoPodeContarDuasVezes(): void
    {
        // §6-G/§7: "não duplicar a reserva por manter a coluna velha". Depois de
        // migrar, nenhuma data pode aparecer como legado E como estruturada.
        $this->migracao()->up();
        $criadas = $this->criadas();
        $this->assertNotEmpty($criadas);

        $datas = array_values(array_unique(array_map(static fn (array $l): string => (string) $l['data_comprometida'], array_values($criadas))));
        $modelo = new Os_compromisso_model(['db' => $this->db]);

        // O fallback legado tem de devolver zero para todas as datas migradas: a OS
        // agora tem compromisso estruturado e passa a ser contada por ele.
        $legado = $modelo->contarLegadoPorData($datas);
        $comDuplaContagem = array_filter($legado, static fn (int $n): bool => $n > 0);
        $this->assertSame([], $comDuplaContagem, 'datas ainda contadas como legado: ' . implode(',', array_keys($comDuplaContagem)));

        // E a contagem estruturada é exatamente uma por OS migrada ativa.
        $porOs = [];
        foreach ($criadas as $id => $linha) {
            if ((string) $linha['estado'] === 'ativo') {
                $porOs[(string) $linha['data_comprometida']][] = $id;
            }
        }
        foreach ($porOs as $data => $ids) {
            $contados = (int) $this->db->query('SELECT COUNT(*) n FROM os_compromissos WHERE estado = "ativo" AND data_comprometida = ' . $this->db->escape((string) $data))->row()->n;
            $this->assertSame(count($ids), $contados, "data $data: compromisso ativo contado diferente do conjunto migrado");
        }
    }

    public function testIdempotenciaSegundaExecucao(): void
    {
        $this->migracao()->up();
        $primeira = $this->fotografar();

        $this->migracao()->up();
        $segunda = $this->fotografar();

        // Nenhuma linha nova.
        $this->assertSame(array_keys($primeira['comp']), array_keys($segunda['comp']), 'segunda execução duplicou compromissos');
        foreach ($primeira['comp'] as $id => $linha) {
            // Sobrescrita, deslocamento de data e indicadores fabricados caem aqui.
            $this->assertSame($linha, $segunda['comp'][$id], "compromisso $id foi alterado pela segunda execução");
        }
        $this->assertSame($primeira['hist'], $segunda['hist'], 'segunda execução não pode escrever histórico');
        $this->assertSame($primeira['os'], $segunda['os'], 'segunda execução não pode tocar em `os`');
    }

    public function testNenhumaDataValidaPerdidaENenhumDadoDeTerceirosAlterado(): void
    {
        $antes = $this->snapshot;
        $this->migracao()->up();
        $depois = $this->fotografar();

        // §6: reconciliação por OS e data antes/depois, sem perda.
        $perdidas = [];
        $porOs = [];
        foreach ($depois['comp'] as $linha) {
            $porOs[(int) $linha['os_id']][] = (string) $linha['data_comprometida'];
        }
        foreach ($antes['os'] as $id => $linha) {
            $data = (string) ($linha['dataFinal'] ?? '');
            if ($data === '' || $data < '2000-01-01') {
                continue; // regra D: sem data não há o que preservar
            }
            if (! in_array($data, $porOs[$id] ?? [], true)) {
                $perdidas[] = $id;
            }
        }
        $this->assertSame([], $perdidas, 'datas legadas sem compromisso correspondente: OS ' . implode(',', array_slice($perdidas, 0, 10)));

        // Compromissos pré-existentes (do operador) permanecem byte-idênticos.
        foreach ($antes['comp'] as $id => $linha) {
            $this->assertSame($linha, $depois['comp'][$id] ?? null, "compromisso $id do operador foi alterado");
        }

        // §16 e preservação: nenhuma coluna de `os` é reescrita pela migration —
        // nem data, nem financeiro, nem garantia, nem entrega, nem urgência.
        $this->assertSame($antes['os'], $depois['os'], 'a migration alterou linhas de `os`');
        $this->assertSame($antes['financeiro'], $depois['financeiro'], 'valor financeiro alterado');
        $this->assertSame($antes['hist'], $depois['hist'], 'histórico de transições inflado');
    }

    public function testRollbackRemoveSomenteOQueAMigracaoCriou(): void
    {
        $antes = $this->snapshot;
        $migracao = $this->migracao();

        $migracao->up();
        $meio = $this->fotografar();
        $this->assertGreaterThan(count($antes['comp']), count($meio['comp']), 'up() não criou nada: ensaio sem efeito');

        $migracao->down();
        $depois = $this->fotografar();

        $this->assertSame(array_keys($antes['comp']), array_keys($depois['comp']), 'down() removeu demais ou de menos');
        foreach ($antes['comp'] as $id => $linha) {
            $this->assertSame($linha, $depois['comp'][$id] ?? null, "compromisso $id foi destruído pelo rollback");
        }
        $this->assertSame($antes['os'], $depois['os'], 'rollback tocou em `os`');
        $this->assertSame([], $this->criadas(), 'sobrou linha com o marcador após down()');
    }

    public function testMigrationNaoDependeDeHelperAutoloadParaDecidir(): void
    {
        // Regressão encontrada nesta missão: `painel_helper` NÃO está no autoload,
        // então um guard `defined('PAINEL_OS_ANDAMENTO')` silencioso faria a
        // migration criar zero linhas e ainda parecer bem-sucedida. O contrato agora
        // é hard-stop, nunca lista vazia. Prova: a lista canônica é obtida pelo
        // caminho real e é não-vazia em qualquer circunstância.
        $status = $this->statusDeOficina();
        $this->assertNotEmpty($status);
        $this->assertContains('Aberto', $status);
        $this->assertContains('Orçamento', $status);

        $migracao = $this->migracao();
        $metodo = (new ReflectionClass($migracao))->getMethod('statusQueOcupam');
        $metodo->setAccessible(true);
        $estaVazia = $metodo->invoke($migracao) === [];
        $this->assertFalse($estaVazia, 'a migration não pode retornar universo vazio em silêncio');
    }
}
