<?php

declare(strict_types=1);

require_once APPPATH . 'helpers/componente_helper.php';
require_once APPPATH . 'helpers/icone_helper.php';

use PHPUnit\Framework\TestCase;

/**
 * Contrato do modal de conflito de disponibilidade (requisito §3).
 *
 * A parte é renderizada SEMPRE que o serviço recusa a data no salvamento. Estes
 * testes travam a frase exigida pelo proprietário, a preservação dos dados, a
 * sugestão do servidor (sugerir, nunca deslocar sozinho) e os atributos que o
 * módulo JS lê para montar o calendário. O HTML vem da biblioteca real de
 * componentes, não de um mock.
 */
final class OsCompromissoConflitoViewTest extends TestCase
{
    private function render(array $props): string
    {
        $padrao = [
            'id' => 'compromisso-conflito',
            'dataConflito' => '2028-01-10',
            'mensagem' => 'O dia 2028-01-10 atingiu a capacidade diária (3).',
            'sugestao' => '2028-01-11',
            'sugestaoComVaga' => true,
            'urlCalendario' => 'https://mapos.test/index.php/mapos/calendarioDisponibilidade',
            'osId' => 0,
            'aberto' => true,
            'motivo' => 'sem_capacidade',
        ];
        $dados = array_replace($padrao, $props);
        extract($dados, EXTR_SKIP);
        ob_start();
        include APPPATH . 'views/os/partes/compromisso-conflito.php';

        return (string) ob_get_clean();
    }

    public function testSemCapacidadeUsaAFraseExigidaEConfirmaPreservacao(): void
    {
        $html = $this->render([]);
        self::assertStringContainsString('As vagas para o dia 10/01/2028 foram preenchidas.', $html);
        self::assertStringContainsString('Por favor, selecione outra data para continuar.', $html);
        self::assertStringContainsString('Todos os dados preenchidos foram preservados.', $html);
        self::assertStringContainsString('sem vaga', $html);
    }

    public function testDiaNaoUtilTemTextoProprioEaNaoFalaEmVagas(): void
    {
        $html = $this->render(['motivo' => 'dia_feriado', 'dataConflito' => '2028-01-01', 'mensagem' => 'Reveillon é feriado.', 'feriado_nome' => 'Confraternização universal']);
        self::assertStringContainsString('é feriado no calendário da empresa', $html);
        self::assertStringContainsString('Confraternização universal', $html);
        self::assertStringNotContainsString('foram preenchidas', $html);
    }

    /**
     * §10 da homologação: o screenshot do proprietário mostrava "As vagas deste dia
     * foram preenchidas" para uma recusa que era data passada. Cada causa tem de ter
     * título e frase próprios, e nenhuma causa que não é capacidade pode falar em vagas.
     */
    public function testDataPassadaNuncaApareceComoFaltaDeVagas(): void
    {
        $html = $this->render(['motivo' => 'data_passada', 'dataConflito' => '2027-12-20', 'mensagem' => 'A primeira promessa não pode estar no passado.']);
        self::assertStringContainsString('A data informada está no passado', $html);
        self::assertStringContainsString('urgência não autoriza prometer um dia que já passou', $html);
        self::assertStringNotContainsString('As vagas deste dia foram preenchidas', $html);
        self::assertStringNotContainsString('foram preenchidas', $html);
        self::assertStringContainsString('no passado', $html, 'rotulo textual da causa');
    }

    public function testUrgenciaNecessariaEFechamentoTemFrasesProprios(): void
    {
        $urgencia = $this->render(['motivo' => 'urgencia_necessaria', 'dataConflito' => '2028-01-10']);
        self::assertStringContainsString('disponível somente para serviços urgentes', $urgencia);
        self::assertStringNotContainsString('foram preenchidas', $urgencia);

        $fechado = $this->render(['motivo' => 'dia_fechado', 'dataConflito' => '2028-01-10', 'feriado_nome' => 'Inventário']);
        self::assertStringContainsString('A oficina não terá funcionamento nesta data', $fechado);
        self::assertStringContainsString('Inventário', $fechado);
        self::assertStringNotContainsString('foram preenchidas', $fechado);

        $cobertura = $this->render(['motivo' => 'cobertura_insuficiente', 'dataConflito' => '2028-01-10']);
        self::assertStringContainsString('ainda não preparado para esta data', $cobertura);
        self::assertStringNotContainsString('foram preenchidas', $cobertura);
    }

    /** Só a causa de capacidade usa a frase de vagas — ela continua exata. */
    public function testFraseDeVagasSoApareceNaCausaDeCapacidade(): void
    {
        foreach (['dia_folga', 'dia_nao_util', 'data_passada'] as $motivo) {
            $html = $this->render(['motivo' => $motivo]);
            self::assertStringNotContainsString('As vagas deste dia foram preenchidas', $html, $motivo);
        }
        $capacidade = $this->render(['motivo' => 'sem_capacidade']);
        self::assertStringContainsString('As vagas deste dia foram preenchidas', $capacidade);
    }

    public function testSugestaoDoServidorEOferecidaComoConfirmacaoHumana(): void
    {
        $html = $this->render([]);
        self::assertStringContainsString('Usar a próxima data disponível: 11/01/2028', $html);
        self::assertStringContainsString('data-conflito-usar-sugestao', $html);
        // confirmar é obrigatório: o botão vem desabilitado até o operador escolher
        self::assertMatchesRegularExpression('/data-conflito-confirmar[^>]*disabled/', $html);
        // fechar sem confirmar devolve o foco ao formulário
        self::assertStringContainsString('Manter meus dados e fechar', $html);
    }

    public function testSemSugestaoComVagaNaoOfereceData(): void
    {
        $html = $this->render(['sugestao' => null, 'sugestaoComVaga' => false]);
        self::assertStringNotContainsString('Usar a próxima data disponível', $html);
    }

    public function testAtributosQueOModuloJsLeEstaoPresentes(): void
    {
        $html = $this->render(['osId' => 1285, 'urlCalendario' => 'https://mapos.test/index.php/mapos/calendarioDisponibilidade']);
        foreach (['data-module="os/compromisso-conflito"', 'data-conflito-url', 'data-conflito-mes="2028-01"', 'data-conflito-os="1285"', 'data-conflito-data="2028-01-10"', 'data-conflito-sugestao="2028-01-11"', 'data-conflito-calendario'] as $esperado) {
            self::assertStringContainsString($esperado, $html, $esperado);
        }
        self::assertStringContainsString('aria-live="polite"', $html);
        self::assertStringContainsString('A disponibilidade será conferida de novo no salvamento.', $html);
    }

    public function testMensagemDoServidorNuncaViraHtml(): void
    {
        $html = $this->render(['mensagem' => '<img src=x onerror=alert(1)>']);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img', $html);
    }
}
