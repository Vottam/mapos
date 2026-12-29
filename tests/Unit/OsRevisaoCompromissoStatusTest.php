<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class OsRevisaoCompromissoStatusTest extends TestCase
{
    protected function setUp(): void
    {
        if (! defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__, 2) . '/application/');
        }
        require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
        require_once APPPATH . 'libraries/Os_revisao_compromisso_status.php';
    }

    public function testIngressoEmEtapasHomologadasExigeRevisaoEStatusTerminalNao(): void
    {
        foreach ([['Aberto', 'Orçamento'], ['Em Andamento', 'Aguardando Peças']] as [$anterior, $novo]) {
            self::assertTrue(Os_revisao_compromisso_status::exigeRevisao($anterior, $novo));
        }
        foreach (['Finalizado', 'Cancelado', 'Sem Conserto'] as $terminal) {
            self::assertFalse(Os_revisao_compromisso_status::exigeRevisao('Aberto', $terminal));
        }
        self::assertFalse(Os_revisao_compromisso_status::exigeRevisao('Orçamento', 'Orçamento'));
        self::assertFalse(Os_revisao_compromisso_status::exigeRevisao('Aberto', 'Em Andamento'));
    }

    public function testDataPersistidaIgualSubmetidaNaoEAlteracaoMesmoEmFormatoDiferente(): void
    {
        self::assertFalse(Os_revisao_compromisso_status::promessaAlterada('2026-03-27', '2026-03-27'));
        self::assertFalse(Os_revisao_compromisso_status::promessaAlterada('2026-03-27 00:00:00', '2026-03-27'));
        self::assertTrue(Os_revisao_compromisso_status::promessaAlterada('2026-03-27', '2026-03-28'));
        self::assertTrue(Os_revisao_compromisso_status::promessaAlterada(null, '2026-03-27'));
        self::assertFalse(Os_revisao_compromisso_status::promessaAlterada('2026-03-27', null));
        self::assertFalse(Os_revisao_compromisso_status::promessaAlterada('2026-03-27', ''));
    }

    public function testRegularizacaoLegadaDesligaModalMesmoEmStatusIntermediario(): void
    {
        foreach (['Finalizado', 'Cancelado', 'Sem Conserto', 'Em Andamento', 'Orçamento', 'Aguardando Peças'] as $destino) {
            self::assertFalse(Os_revisao_compromisso_status::exigeRevisao('Entregue', $destino, true));
        }
    }
}
