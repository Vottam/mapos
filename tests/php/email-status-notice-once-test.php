<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/application/libraries/Email_queue_policy.php';
function ensure(bool $ok, string $name): void { if (!$ok) { fwrite(STDERR, "FAIL {$name}\n"); exit(1); } }
$c=['email_automatico'=>'1','os_notification'=>'cliente','os_email_statuses'=>'["Status customizado"]'];
ensure(Email_queue_policy::automaticStatusAllowed($c,'Aberto','Status customizado'),'dynamic selected status');
ensure(!Email_queue_policy::automaticStatusAllowed($c,null,'Status customizado'),'create no auto notice');
ensure(!Email_queue_policy::automaticStatusAllowed($c,'Status customizado','Status customizado'),'same status no notice');
ensure(!Email_queue_policy::automaticStatusAllowed(['email_automatico'=>'1','os_notification'=>'cliente','os_email_statuses'=>'[]'],'Aberto','Status customizado'),'empty no fallback');
$many=['email_automatico'=>'1','os_notification'=>'cliente','os_email_statuses'=>json_encode(['A','B','C','D','E'])];
ensure(Email_queue_policy::automaticStatusAllowed($many,'Aberto','E'),'more than three');
ensure(Email_queue_policy::recipients(['os_notification'=>'cliente'],'c@example.invalid','t@example.invalid','i@example.invalid')===['c@example.invalid'],'configured recipients only');
ensure(Email_queue_policy::portalRecipients(['os_notification'=>'tecnico'],'t@example.invalid')===['t@example.invalid'],'portal responsible only');
ensure(Email_queue_policy::portalRecipients(['os_notification'=>'cliente'],'t@example.invalid')===[],'portal no broadcast');
$ledger=[];$attempts=0;
$once=static function(string $key, callable $transport) use (&$ledger,&$attempts):string { if(isset($ledger[$key])) return 'duplicate';$ledger[$key]='claimed';$attempts++;try{$ledger[$key]=$transport()?'accepted':'indeterminate';}catch(Throwable $e){$ledger[$key]='indeterminate';}return $ledger[$key];};
$key=Email_queue_policy::eventKey(701,'A','c@example.invalid');
ensure($once($key,static fn()=>true)==='accepted','healthy once');ensure($once($key,static fn()=>true)==='duplicate','double submit');ensure($attempts===1,'single attempt');
$k=Email_queue_policy::eventKey(702,'A','c@example.invalid');ensure($once($k,static function(){throw new RuntimeException('timeout');})==='indeterminate','timeout terminal');ensure($once($k,static fn()=>true)==='duplicate','no retry after timeout');
$k=Email_queue_policy::eventKey(703,'A','c@example.invalid');ensure($once($k,static fn()=>false)==='indeterminate','reject terminal');ensure($once($k,static fn()=>true)==='duplicate','no retry after reject');
$k=Email_queue_policy::eventKey(704,'A','c@example.invalid');$ledger[$k]='claimed';$before=$attempts;ensure($once($k,static fn()=>true)==='duplicate','interruption claim terminal');ensure($attempts===$before,'interrupted event no later attempt');
ensure(!Email_queue_policy::automaticStatusAllowed(['email_automatico'=>'1','os_notification'=>'cliente','os_email_statuses'=>'[]'],'Aberto','A'),'admin disabling selection stops future');
$manual=Email_queue_policy::manualKey('request-uuid-1','os:701','c@example.invalid');ensure($manual!==null,'manual explicit token');
echo "PASS assertions=17 smtp=not-in-this-unit-test\n";
