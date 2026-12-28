<?php

declare(strict_types=1);

require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
require_once APPPATH . 'models/Os_compromisso_model.php';

use PHPUnit\Framework\TestCase;

/**
 * §7/§8 — contrato da promessa canônica entre controller, model e view.
 *
 * CLASSE DE EVIDÊNCIA: teste unitário de contrato (sem banco). A suíte MySQL
 * `MigracaoDataFinalDbTest` cobre o dado real; `OsFormularioPromessaViewTest` cobre o
 * HTML. Esta fecha o meio do caminho — a função que o controller da listagem chama
 * para decidir QUAL linha é a promessa de cada OS — porque foi justamente aí que a
 * duplicidade de datas se materializaria se a precedência fosse reimplementada em cada
 * superfície (listagem, visualização, agenda, impressão).
 *
 * Regras fixadas aqui:
 *  - vigente tem precedência sobre qualquer linha histórica;
 *  - OS encerrada exibe a ÚLTIMA promessa pertinente, sem que isso a reative;
 *  - uma OS nunca aparece com duas datas (regra §6-G);
 *  - consulta em lote, uma única vez, sem N+1 por OS;
 *  - banco sem a tabela degrada para "sem promessa", nunca para 500.
 */
final class OsTelaPromessaContratoTest extends TestCase
{
    /** @param list<array<string,mixed>> $linhas */
    private function lote(array $linhas): array
    {
        $db = new class($linhas) {
            /** @param list<array<string,mixed>> $linhas */
            public function __construct(private array $linhas)
            {
            }

            public function select(): self { return $this; }
            public function from(string $t): self { return $this; }
            public function where_in(string $c, array $v): self
            {
                $this->linhas = array_values(array_filter(
                    $this->linhas,
                    static fn (array $l): bool => in_array((int) $l['os_id'], array_map('intval', $v), true)
                ));

                return $this;
            }
            public function order_by(string $c, string $dir = 'asc'): self
            {
                usort($this->linhas, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

                return $this;
            }
            public function get(): self { return $this; }
            public function result(): array { return array_map(static fn (array $l): object => (object) $l, $this->linhas); }
            /** O model também usa esta forma: select()->from()->where_in()->order_by()->get(). */
            public function __call($nome, $args) { return $this; }
        };

        // O construtor real do model já aceita injeção de `db`; só o detector de
        // schema é substituído, para o teste exercitar a consulta e a precedência de
        // verdade, não uma cópia da lógica.
        $modelo = new class(['db' => $db]) extends Os_compromisso_model {
            public function esquemaPronto(): bool { return true; }
        };

        return $modelo->promessaVigentePorOsLote([1, 2, 3, 4, 5]);
    }

    public function testVigenteTemPrecedenciaSobreHistorico(): void
    {
        $mapa = $this->lote([
            // OS 1: histórico encerrado + vigente
            ['id' => 10, 'os_id' => 1, 'estado' => 'renegociado', 'data_comprometida' => '2028-01-05'],
            ['id' => 11, 'os_id' => 1, 'estado' => 'ativo', 'data_comprometida' => '2028-01-12'],
            // OS 2: só histórica (encerrada)
            ['id' => 20, 'os_id' => 2, 'estado' => 'cumprido', 'data_comprometida' => '2028-02-01'],
            ['id' => 21, 'os_id' => 2, 'estado' => 'cumprido', 'data_comprometida' => '2028-02-08'],
        ]);

        $this->assertSame('2028-01-12', (string) $mapa[1]['data_comprometida'], 'a vigente vence a corrente histórica');
        $this->assertSame('ativo', (string) $mapa[1]['estado']);
        $this->assertSame('2028-02-08', (string) $mapa[2]['data_comprometida'], '§7: OS encerrada exibe a ÚLTIMA promessa');
        $this->assertArrayNotHasKey(3, $mapa, 'OS sem compromisso não ganha data inventada');
    }

    public function testUmaOsNuncaApareceComDuasPromessas(): void
    {
        // Corrente de renegociação completa: 4 linhas para a mesma OS.
        $mapa = $this->lote([
            ['id' => 1, 'os_id' => 3, 'estado' => 'renegociado', 'data_comprometida' => '2028-03-01'],
            ['id' => 2, 'os_id' => 3, 'estado' => 'renegociado', 'data_comprometida' => '2028-03-04'],
            ['id' => 3, 'os_id' => 3, 'estado' => 'cancelado', 'data_comprometida' => '2028-03-09'],
            ['id' => 4, 'os_id' => 3, 'estado' => 'ativo', 'data_comprometida' => '2028-03-15'],
        ]);

        $this->assertCount(1, $mapa, 'uma OS deve renderizar exatamente uma data');
        $this->assertSame('2028-03-15', (string) $mapa[3]['data_comprometida']);
    }

    /** §7-D: linha sem data não é promessa; não pode virar "Sem data" fantasma. */
    public function testLinhaSemDataNaoParticipaDaDerivacao(): void
    {
        $mapa = $this->lote([
            ['id' => 1, 'os_id' => 4, 'estado' => 'ativo', 'data_comprometida' => '2028-04-01'],
            ['id' => 2, 'os_id' => 5, 'estado' => 'cumprido', 'data_comprometida' => ''],
            ['id' => 3, 'os_id' => 5, 'estado' => 'cancelado', 'data_comprometida' => null],
        ]);

        $this->assertArrayHasKey(4, $mapa);
        $this->assertArrayNotHasKey(5, $mapa, 'compromisso sem data não é promessa exibível');
    }

    /** Lote vazio e schema ausente degradam para mapa vazio, nunca para exceção. */
    public function testDegradacaoSemEsquemaEDeIdsInvalidos(): void
    {
        $db = new class {
            public int $consultas = 0;
            public function select(): static { $this->consultas++; return $this; }
            public function __call($n, $a) { return $this; }
            public function get(): static { return $this; }
            public function result(): array { return []; }
        };
        $modelo = new class(['db' => $db]) extends Os_compromisso_model {
            public function esquemaPronto(): bool { return false; }
        };

        $this->assertSame([], $modelo->promessaVigentePorOsLote([1, 2, 3]), 'sem tabela não se exibem datas');
        $this->assertSame(0, $db->consultas, 'sem schema não se consulta nada (não é erro silencioso, é no-op)');
        $this->assertSame([], $modelo->promessaVigentePorOsLote([]), 'sem ids, nenhuma consulta');
        $this->assertSame([], $modelo->promessaVigentePorOsLote([0, -3, 'x', null]), 'ids inválidos são descartados');
    }

    /** Uma única consulta para o lote inteiro: a listagem não pode virar N+1. */
    public function testConsultaUnicaParaOTerceiroLote(): void
    {
        $contagem = 0;
        $db = new class($contagem) {
            /** @param int $c */
            public function __construct(public int &$c)
            {
            }

            public function select(): static { return $this; }
            public function from(string $t): static { return $this; }
            public function where_in(string $c, array $v): static { return $this; }
            public function order_by(string $c, string $d = 'asc'): static { return $this; }
            public function get(): static { $this->c++; return $this; }
            public function result(): array
            {
                return [
                    (object) ['id' => 1, 'os_id' => 1, 'estado' => 'ativo', 'data_comprometida' => '2028-05-01'],
                    (object) ['id' => 2, 'os_id' => 2, 'estado' => 'cumprido', 'data_comprometida' => '2028-05-02'],
                ];
            }
        };
        $modelo = new class(['db' => $db]) extends Os_compromisso_model {
            public function esquemaPronto(): bool { return true; }
        };

        $mapa = $modelo->promessaVigentePorOsLote([1, 2]);
        $this->assertCount(2, $mapa);
        $this->assertSame(1, $db->c, 'o lote inteiro deve custar exatamente uma consulta');
    }

    /** Os_promessaParaExibicao (helper) e o lote do model concordam. */
    public function testViewEModelChegamAOMesmoResultado(): void
    {
        require_once APPPATH . 'helpers/os_helper.php';
        require_once APPPATH . 'helpers/status_helper.php';
        require_once APPPATH . 'helpers/general_helper.php';

        $vigente = ['id' => 4, 'os_id' => 3, 'estado' => 'ativo', 'data_comprometida' => '2028-03-15'];
        $linhas = [
            ['id' => 1, 'data_comprometida' => '2028-03-01'],
            ['id' => 4, 'data_comprometida' => '2028-03-15'],
        ];
        $esta = osPromessaParaExibicao($vigente, $linhas);
        $daModelo = $this->lote([
            ['id' => 1, 'os_id' => 3, 'estado' => 'renegociado', 'data_comprometida' => '2028-03-01'],
            ['id' => 4, 'os_id' => 3, 'estado' => 'ativo', 'data_comprometida' => '2028-03-15'],
        ])[3];

        $this->assertSame((string) $esta['data_comprometida'], (string) $daModelo['data_comprometida'],
            'não pode existir duas regras para escolher a data exibida');
    }
}
