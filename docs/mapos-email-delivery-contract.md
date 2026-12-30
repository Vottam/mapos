# Contrato de entrega de e-mail — MapOS 5.3.4 MasterTrend

Política definitiva homologada pelo proprietário e implantada no LIVE em 2026-12-30
(missão `KVM4_MAPOS_534_EMAIL_DEFINITIVE_LIVE_PROMOTION`).

## 1. Modelo de entrega

- Tentativa **única e síncrona** no evento legítimo (mudança de status, faturamento,
  entrega, cadastro de cliente, cobrança, recuperação de senha, API, portal).
- Resultado **terminal** gravado em `email_status_notice_ledger`
  (`state`, `classification`, `smtp_code`, `created_at`, `finished_at`).
- Classificações: `accepted`, `server_rejected`, `pre_acceptance_failure`,
  `post_acceptance_indeterminate`, `invalid_message`.
- **Sem fila persistente despachável**: nenhum writer grava `email_queue`
  (`Email_model::add('email_queue')`/`enqueueEvent()` rejeitam e registram log).
- **Sem retry automático tardio** e **sem replay histórico**; a fila histórica
  (`email_queue`, 286 registros `sent`) é somente auditoria.
- Operações comerciais (faturamento, entrega, status) são independentes do
  resultado do e-mail.
- `indeterminate` (falha depois de possível aceitação SMTP) nunca é apresentado
  como "não enviado": o operador é avisado do risco de duplicação em nova
  tentativa manual explícita.

## 2. Contrato técnico

- `application/config/email_delivery_contract.json`:
  `contract=mapos-email-immediate-terminal`, `contract_version=1`,
  `queue_dispatch=disabled`, `queue_writers=disabled`, `historical_queue=audit_only`,
  `worker_routes=inert`, `ledger_table=email_status_notice_ledger`,
  `enabled_generations=0`.
- `Email_execution_contract` substitui a antiga allowlist fixa de versão do wrapper
  (`['5.2.2','5.3.3']`).
- Rotas legadas `email/process` e `email/retry` são inertes (apenas `log_message`).
- `email_queue_fence.json` (SHA-256 `d851c04d…`) é preservado byte a byte.
- Worker histórico permanece bloqueado por três camadas: wrapper
  `/usr/local/bin/mapos-live-email-queue.sh` sem caminho de despacho (fail-closed),
  gate `email_queue_worker.enabled` ausente e rotas inertes no código.

## 3. Transporte SMTP (LIVE)

- Instância Postfix **dedicada** do MapOS: `config_directory=/etc/postfix-mapos`,
  `queue_directory=/var/spool/postfix-mapos`, `data_directory=/var/lib/postfix-mapos`,
  `syslog_name=postfix/mapos-immediate`. O MTA global (`/etc/postfix`) não é alterado.
- Listener exclusivo `172.26.0.1:2526` (bridge do MapOS), `mynetworks=172.26.0.0/16`,
  `smtpd_sasl_auth_enable=no`, `check_sender_access regexp:/etc/postfix/mapos_sender_access`
  (envelope sender `mastertrendtec@mastertrend.info`).
- Política de expiração: `maximal_queue_lifetime=0`, `bounce_queue_lifetime=0`,
  `delay_warning_time=0`, `queue_run_delay=1s`, `smtp_data_*_timeout=5s`,
  `notify_classes=`, `bounce_size_limit=1`.
- Milters reais: rspamd `127.0.0.1:11332` + OpenDKIM `127.0.0.1:8891`.
- Persistência: unidade `postfix-mapos.service` (habilitada, `Type=forking`, espera a
  bridge `172.26.0.1` antes de iniciar).
- Domínio próprio (`mastertrend.info`): transport `dovecot` (pipe `dovecot/deliver`),
  o mesmo transporte local do MTA compartilhado. Motivo: relay para a própria instância
  na porta 25 dispara "loops back to myself" (myhostname igual ao MTA compartilhado) e o
  listener `172.26.0.1:2525` vê o cliente do host já mascarado pelo Docker
  (`72.61.133.138`), fora do `mynetworks` do listener.
- Saída externa direta ao MX remoto; `smtp_tls_security_level=may`.

## 4. OpenDKIM / identidade de rede (LIVE)

- `InternalHosts`/`ExternalIgnoreList` = `/etc/opendkim/TrustedHosts`.
- Entrada do PHP LIVE corrigida para o IP efetivo e **fixado** pelo Compose:
  `ipv4_address: 172.26.0.4` (php-fpm) e `172.26.0.3` (nginx) em
  `docker-compose.live-cutover.yml`. A linha obsoleta `172.26.0.5` foi removida;
  nenhuma sub-rede inteira foi autorizada (escopo `/32` do container PHP).
- A identidade estável evita perda de assinatura após recreate/reboot (o IP dinâmico já
  havia trocado `.3`/`.4` num reboot).

## 5. Configuração de ambiente (LIVE)

- `APP_ENVIRONMENT=production`
- `EMAIL_PROTOCOL=smtp`, `EMAIL_SMTP_HOST=172.26.0.1`, `EMAIL_SMTP_PORT=2526`
- `STAGING_EMAIL_EXTERNAL_DELIVERY=ALLOW` (contenção desligada só depois do transporte
  pronto; `email_fence_helper` continua fail-closed para qualquer env != production)
- `email_automatico=1`, `os_notification=cliente`,
  `os_email_statuses=["Orçamento","Finalizado","Faturado"]` — inalterados.

## 6. STAGING e laboratórios

- STAGING: `APP_ENVIRONMENT=development`, `STAGING_EMAIL_EXTERNAL_DELIVERY=FORBIDDEN`
  (variável de ambiente do container), `EMAIL_PROTOCOL`/`EMAIL_SMTP_HOST` vazios,
  `email_queue=0`, `email_status_notice_ledger=0`, rotas `process`/`retry` inertes.
- Laboratórios: rede isolada, sink SMTP controlado, destinatários sintéticos.
- A ativação do LIVE não altera a política do STAGING nem libera envio externo nele.

## 7. Limites conhecidos

- `250` do MTA dedicado é aceitação do primeiro salto, não entrega final.
- O servidor de destino pode aceitar e entregar depois, fora do controle da MasterTrend.
- Timeout pós-DATA é indeterminado e pode duplicar em retentativa manual explícita.
- DMARC publicado é `p=none` (monitoramento); SPF autoriza `ip4:72.61.133.138`;
  DKIM `s=default` alinhado por `adkim=s`.
