<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Technical execution contract for MapOS e-mail delivery.
 *
 * Replaces the fixed version allowlist used by the host wrapper. The contract
 * is verifiable from the deployed tree and from the database, so a version
 * bump alone cannot re-enable the historical queue worker.
 */
class Email_execution_contract
{
    public const CONTRACT = 'mapos-email-immediate-terminal';
    public const CONTRACT_VERSION = 1;

    /**
     * Validate a decoded contract payload.
     *
     * @param mixed $payload
     * @return array{valid:bool,reason:string}
     */
    public static function validate($payload): array
    {
        if (! is_array($payload)) {
            return ['valid' => false, 'reason' => 'contract_missing'];
        }
        if (($payload['contract'] ?? null) !== self::CONTRACT) {
            return ['valid' => false, 'reason' => 'contract_unknown'];
        }
        if ((int) ($payload['contract_version'] ?? 0) < self::CONTRACT_VERSION) {
            return ['valid' => false, 'reason' => 'contract_version_old'];
        }
        foreach (['queue_dispatch' => 'disabled', 'queue_writers' => 'disabled', 'historical_queue' => 'audit_only', 'worker_routes' => 'inert', 'ledger_table' => 'email_status_notice_ledger'] as $field => $expected) {
            if (($payload[$field] ?? null) !== $expected) {
                return ['valid' => false, 'reason' => 'contract_field_' . $field];
            }
        }
        if ((int) ($payload['enabled_generations'] ?? -1) !== 0) {
            return ['valid' => false, 'reason' => 'contract_enabled_generations'];
        }
        return ['valid' => true, 'reason' => 'ok'];
    }

    /**
     * Read the contract file from the running application tree.
     *
     * @return array{valid:bool,reason:string}
     */
    public static function fromApplication(): array
    {
        $path = APPPATH . 'config/email_delivery_contract.json';
        if (! is_readable($path)) {
            return ['valid' => false, 'reason' => 'contract_missing'];
        }
        return self::validate(json_decode((string) file_get_contents($path), true));
    }
}
