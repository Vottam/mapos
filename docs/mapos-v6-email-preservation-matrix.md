# Matriz de preservação — política de e-mail na integração MapOS 6

Baseline canônica para a retomada da integração MapOS 6: commit
`489728557e5fa34ca246c50f54731a677621b030` (correção de e-mail 5.3.4, promovida ao
LIVE em 2026-12-30) + tag local `v5.3.4-mastertrend.2-email-live`.
Nenhuma integração V6 foi iniciada nesta missão.

## Arquivos que a V6 deve herdar da correção de e-mail (não descartar no merge)

| arquivo | papel | invariante |
|---|---|---|
| `application/libraries/Email_delivery_service.php` | serviço central (portas comerciais + tentativa única) | nenhuma porta pode enfileirar |
| `application/libraries/MY_Email.php` (`send_immediate_once`, `send_status_notice_once`, `latestStatusTransitionIdentity`) | transporte imediato terminal | `accepted/indeterminate/rejected_*` + Date/To RFC 5322 |
| `application/libraries/Email_execution_contract.php` | contrato machine-readable | substitui allowlist de versão |
| `application/libraries/Email_queue_policy.php` | elegibilidade comercial + chaves de idempotência | `automaticEventAllowed` (status-portal/status-create/faturamento/entrega) |
| `application/config/email_delivery_contract.json` | contrato | `queue_dispatch=disabled`, `queue_writers=disabled`, `historical_queue=audit_only`, `worker_routes=inert`, `enabled_generations=0` |
| `application/database/migrations/20261229010000_add_email_delivery_classification.php` | ledger terminal | aditiva; nunca apaga linhas |
| `application/models/Email_model.php` | rejeita INSERT em `email_queue` | fail-closed com log |
| `application/controllers/{Os,Mine,Cobrancas}.php`, `api/v1/OsController.php` | produtores | usam o serviço central; `manualNonce`/`idempotency_key` |
| `application/models/Cobrancas_model.php` | cobrança manual | usa `Email_delivery_service::manual` |
| `application/libraries/Gateways/{Asaas,GerencianetSdk,MercadoPago}.php` | e-mail de cobrança | sem `email_queue` |
| `application/views/os/visualizar.php` | UI | input `email_manual_nonce` |
| `tests/php/email-*.php`, `tests/php/queue_fence_test.php` | contrato executável | 5 suítes + 7 cenários de fence |

## Invariantes que a V6 precisa manter

1. Nenhuma escrita nova em `email_queue`; a tabela é auditoria (286 `sent` no LIVE).
2. Nenhum worker, cron, daemon ou rota de retry/replay (`email/process`, `email/retry` inertes).
3. `email_queue_fence.json` preservado byte a byte (`d851c04d…`).
4. Gate `application/cache/email_queue_worker.enabled` sempre ausente.
5. STAGING/laboratórios: `STAGING_EMAIL_EXTERNAL_DELIVERY=FORBIDDEN`, `APP_ENVIRONMENT != production`,
   SMTP vazio, `email_queue=0`, ledger=0; a proteção deve continuar efetiva mesmo que uma
   configuração comercial mudar.
6. LIVE: transporte só pela instância dedicada `/etc/postfix-mapos` (`172.26.0.1:2526`),
   `maximal_queue_lifetime=0`, `bounce_queue_lifetime=0`, `delay_warning_time=0`,
   milters rspamd+OpenDKIM, `check_sender_access` por `mastertrendtec@mastertrend.info`.
7. OpenDKIM `InternalHosts`: apenas `172.26.0.4` (PHP LIVE, IP fixo no compose) — não
   reabrir para sub-redes amplas.
8. Configuração comercial (`email_automatico`, `os_notification`, `os_email_statuses`)
   governa o envio automático; o resultado do e-mail nunca altera faturamento/entrega/status.

## Pendências herdadas (não são pré-requisito da V6)

- Allowlist obsoleta `['5.2.2','5.3.3']` no wrapper `/usr/local/bin/mapos-live-email-queue.sh`
  (o wrapper não despacha; dívida documental).
- Advisories `fpdi`/`phpdotenv` (fora do delta de e-mail).
- Módulo de calendário operacional (HOTFIX/HOM) permanece apenas no STAGING; migração
  `20261221120000` no LIVE tem guard CLI adicional que o STAGING não tem — reconciliar na V6.
