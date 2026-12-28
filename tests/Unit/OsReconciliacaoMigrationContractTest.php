<?php

use PHPUnit\Framework\TestCase;

/**
 * Contrato da migration aditiva, auditável, idempotente e reversível (OPS-05 / T28 / T29).
 */
final class OsReconciliacaoMigrationContractTest extends TestCase
{
    public function testMigrationExisteEExibeUpDownAditivoAuditavelEReversivel(): void
    {
        $raiz = dirname(__DIR__, 2);
        $arquivo = $raiz . '/application/database/migrations/20261224010000_add_os_independent_states_and_delivery.php';
        $this->assertFileExists($arquivo);
        $src = file_get_contents($arquivo);

        $this->assertStringContainsString('extends CI_Migration', $src);
        $this->assertStringContainsString('public function up(', $src);
        $this->assertStringContainsString('public function down(', $src);
        $this->assertStringContainsString('os_entrega_historico', $src);
        $this->assertStringContainsString('os_reconciliacao_status_log', $src);
        $this->assertStringContainsString('os_reconciliacao_config_log', $src);
        $this->assertStringContainsString('reversao_json', $src);
        $this->assertStringContainsString('revisao_status_pendente', $src);
        $this->assertStringContainsString('status_legado_original', $src);
        $this->assertStringContainsString('entrega_legado', $src);
        $this->assertStringContainsString('uq_os_reconciliacao_versao_os', $src);
        // Garante que a migration NÃO fabrica lançamentos, não mexe em estoque nem apaga os_historico.
        $this->assertStringNotContainsString("insert('lancamentos'", $src);
        $this->assertStringNotContainsString("delete('os_historico'", $src);
        $this->assertStringNotContainsString("update('produtos'", $src);
        $this->assertStringNotContainsString("delete('garantias'", $src);
    }
}
