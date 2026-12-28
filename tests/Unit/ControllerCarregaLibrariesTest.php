<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * §7/§18 — contrato de carregamento de libraries nos controllers.
 *
 * CLASSE DE EVIDÊNCIA: teste estático de contrato (sem browser, sem banco).
 *
 * Por que esta suíte existe: o smoke autenticado do STAGING devolveu HTTP 500 em
 * `mapos/calendarioOperacional` com "Class Os_calendario_operacional not found",
 * enquanto TODA a suíte PHPUnit estava verde. A razão é estrutural, não de sorte:
 * libraries do CI3 não têm autoload de classe, e os testes instanciam
 * `Os_compromisso_service`, cujo construtor carrega todas as classes irmãs. O
 * controller, ao fazer `new Os_calendario_operacional()` direto, depende apenas do
 * próprio require — e ele só carregava `Os_calendario_funcionamento`. O require interno
 * das dependências acontece no construtor do funcionamento, que roda DEPOIS da linha que
 * quebrou.
 *
 * Teste que exercita service nunca pega esse recorte. Esta suíte pega: para cada
 * controller, toda `new <Classe>` de library precisa ter um require explícito do arquivo
 * da própria classe no mesmo arquivo.
 */
final class ControllerCarregaLibrariesTest extends TestCase
{
    /** @return array<string,string> nome => caminho */
    private function libraries(): array
    {
        $mapa = [];
        foreach ((array) glob(APPPATH . 'libraries/*.php') as $arquivo) {
            $mapa[basename($arquivo, '.php')] = $arquivo;
        }
        $this->assertNotEmpty($mapa, 'nenhuma library encontrada — caminho APPPATH errado?');

        return $mapa;
    }

    /** @return list<string> */
    private function controllers(): array
    {
        return array_values((array) glob(APPPATH . 'controllers/*.php'));
    }

    public function testCadaNewDeLibraryTemRequireExplícitoNoController(): void
    {
        $bibliotecas = $this->libraries();
        $violacoes = [];

        foreach ($this->controllers() as $arquivo) {
            $fonte = (string) file_get_contents($arquivo);
            $instanciadas = [];
            if (preg_match_all('/\bnew\s+([A-Z][A-Za-z0-9_]*)\s*\(/', $fonte, $m)) {
                $instanciadas = $m[1];
            }
            foreach (array_unique($instanciadas) as $classe) {
                if (! isset($bibliotecas[$classe])) {
                    continue; // model/controller/objeto do CI: fora deste contrato
                }
                $nome = preg_quote($classe, '/');
                // Dois mecanismos são considerados carga válida e equivalente:
                //   (a) require/require_once do arquivo da própria classe;
                //   (b) $this->load->library('<Classe>') — o loader do CI3 inclui
                //       application/libraries/<Classe>.php (usado por Mine.php).
                $carregada = preg_match('/require(_once)?\s*\(?\s*[^\)]*' . $nome . '\.php/', $fonte)
                    || preg_match('/load\s*->\s*library\s*\(\s*[\'"]' . $nome . '[\'"]/', $fonte);
                if (! $carregada) {
                    $violacoes[] = basename($arquivo) . ": new {$classe} sem require nem load->library";
                }
            }
        }

        $this->assertSame([], $violacoes,
            "controller instancia library sem carregá-la — funciona em teste (bootstrap já carregou) e quebra em produção:\n"
            . implode("\n", $violacoes));
    }

    /** O arquivo exigido precisa existir (require de caminho inexistente é fatal). */
    public function testBibliotecasRequisitadasExistem(): void
    {
        $faltando = [];
        foreach ($this->controllers() as $arquivo) {
            $fonte = (string) file_get_contents($arquivo);
            if (preg_match_all('/require_once\s+APPPATH\s*\.\s*[\'"]libraries\/([A-Za-z0-9_]+)\.php[\'"]/', $fonte, $m)) {
                foreach ($m[1] as $nome) {
                    if (! is_file(APPPATH . 'libraries/' . $nome . '.php')) {
                        $faltando[] = basename($arquivo) . ": libraries/{$nome}.php";
                    }
                }
            }
        }
        $this->assertSame([], $faltando, 'require aponta para library inexistente: ' . implode(', ', $faltando));
    }

    /**
     * Regressão viva: os dois métodos do calendário operacional precisam das DUAS
     * classes, na ordem em que são instanciadas.
     */
    public function testCalendarioOperacionalCarregaAmbasAsClasses(): void
    {
        $fonte = (string) file_get_contents(APPPATH . 'controllers/Mapos.php');

        $this->assertStringContainsString("libraries/Os_calendario_operacional.php'", $fonte,
            'mapos/calendarioOperacional instancia Os_calendario_operacional: precisa carregar');
        $this->assertStringContainsString("libraries/Os_calendario_funcionamento.php'", $fonte);

        // a carga vem antes da primeira instanciação, não depois
        $posRequire = strpos($fonte, "libraries/Os_calendario_operacional.php'");
        $posNew = strpos($fonte, 'new Os_calendario_operacional(');
        $this->assertNotFalse($posRequire);
        $this->assertNotFalse($posNew);
        $this->assertLessThan($posNew, $posRequire,
            'require depois do new não evita o fatality — é a ordem que causou o 500');
    }
}
