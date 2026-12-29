<?php

declare(strict_types=1);

if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2) . '/application/');
if (!defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2) . '/application/');

require_once APPPATH . 'libraries/Email_execution_contract.php';

$assertions = 0;
function check(bool $condition, string $label): void {
    global $assertions;
    $assertions++;
    if (! $condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
}

$contractFile = APPPATH . 'config/email_delivery_contract.json';
check(is_readable($contractFile), 'contract file present');
$payload = json_decode((string) file_get_contents($contractFile), true);
check(is_array($payload), 'contract parses');
check(Email_execution_contract::validate($payload)['valid'] === true, 'shipped contract valid');

check(Email_execution_contract::validate(null)['reason'] === 'contract_missing', 'null rejected');
check(Email_execution_contract::validate(['contract' => 'other'])['reason'] === 'contract_unknown', 'unknown rejected');

$enabled = $payload; $enabled['queue_dispatch'] = 'enabled';
check(Email_execution_contract::validate($enabled)['valid'] === false, 'enabled dispatch rejected');

$generations = $payload; $generations['enabled_generations'] = 1;
check(Email_execution_contract::validate($generations)['reason'] === 'contract_enabled_generations', 'active generation rejected');

$old = $payload; $old['contract_version'] = 0;
check(Email_execution_contract::validate($old)['reason'] === 'contract_version_old', 'old version rejected');

// The version number must not be what grants readiness.
$bumped = $payload; $bumped['min_app_version'] = '9.9.9';
check(Email_execution_contract::validate($bumped)['valid'] === true, 'version field is not part of the contract');

// Historical queue writer/worker entry points must be inert in code.
$emailLib = (string) file_get_contents(APPPATH . 'libraries/MY_Email.php');
check(preg_match('/public function send_queue\(\): void\s*\{\s*return;/', $emailLib) === 1, 'send_queue inert');
check(preg_match('/public function retry_queue\(\): void\s*\{\s*return;/', $emailLib) === 1, 'retry_queue inert');
check(strpos($emailLib, 'INSERT IGNORE INTO email_queue') === false, 'no queue insert in library');

$emailController = (string) file_get_contents(APPPATH . 'controllers/Email.php');
check(strpos($emailController, 'send_queue()') !== false && strpos($emailController, 'retry_queue()') !== false, 'worker routes still route to inert methods');

$model = (string) file_get_contents(APPPATH . 'models/Email_model.php');
check(strpos($model, 'INSERT IGNORE INTO email_queue') === false, 'no queue insert in model');

echo "PASS assertions=$assertions contract=email-immediate-terminal version_allowlist=replaced\n";
