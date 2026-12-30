# Adendo rollback — remediação 5.3.3

Atualizado em 2026-12-13 (missão FINAL_CHECKPOINT_COMPLETION): o código desta
retoma está COMITADO localmente — não há mais "patch não commitado".

## Delta de código (agora commitado localmente)
- Candidato em `/opt/mapos-staging`, branch `feature/mapos-533-fork-preserving-staging`, HEAD local `8d984f14` (worktree limpo, sem push). Cadeia: base `285a161f21267709b00216557f78907582c40bd2` → `75e3a4ba` (M-4) → `0a825ce3` → `cbd157a3` → `426b777d` → `abb29e1d` → `bc99e63a` → `8d984f14`.
- Rollback seletivo: `git revert --no-commit 8d984f14 bc99e63a abb29e1d 426b777d cbd157a3 0a825ce3` e commit próprio; OU `git checkout 75e3a4ba -- <path>` por arquivo listado no delta. Proibido: `git reset --hard` / `git clean -fdx` sobre o worktree compartilhado (missão M-4 e artefatos de runtime preexistentes).
- Histórico documental anterior: patch de trabalho e snapshots `backups/source-prepatch/` permanecem em `/root/hermes-audits/KVM4_MAPOS_STAGING_533_FINAL_REMEDIATION_RESUME_20261212/`.
- Snapshots desta missão: `/root/hermes-audits/KVM4_MAPOS_STAGING_533_FINAL_CHECKPOINT_COMPLETION_20261212/backups/` (Os.php pré-escopo-de-anotação, bootstrap pré-harness-v4, imprimirOsTermica pré-cs-fixer, `.bak` legados arquivados com SHA-256).
- Reverter `0a825ce3` reabre o IDOR de anotação em os/excluirAnotacao; o harness é mutação-prova (MUT-2 falha sem o guard).

## Pacote
- Recriar a partir do commit aprovado e do processo canônico de release. ZIP instalado deve omitir `install/` e manter `Github_updater.php`; NUNCA substituir `application/vendor` do destino — o LIVE tem 293 arquivos de runtime ausentes do `git archive` (autoload fatal provado em laboratório); montar sobre o vendor existente.
- A pasta fonte canônica do instalador não está presente nesta árvore; não concluir que instalação limpa permanece pronta sem recuperar a fonte oficial validada e executar teste isolado.

## Credenciais
- Credencial comprometida não é caminho de rollback.
- ROTACIONADAS e CERTIFICADAS em 2026-12-13: novo par aceito (mapos_staging/root, TCP e socket); literais antigos rejeitados com ERROR 1045; segredo novo persistente em `/root/hermes-secrets/mapos-staging/mysql-staging.env` (0600, root-only) e `docker/.env.staging` (0600, ignorado). Sem segredo em Git/log/memória.
- Falha de consumidor após a rotação se resolve com NOVA rotação controlada (ALTER USER + envs externos + recreate somente do FPM com chains verificadas), nunca revalidando o literal antigo.
- Dump pré-rotação verificado: `staging-db-pre-rotation.sql.gz` em `/root/hermes-audits/KVM4_MAPOS_STAGING_533_FINAL_REMEDIATION_RESUME_20261212/backups/`, modo 0600, SHA em `evidence/staging-db-pre-rotation.sha256`. Restore somente em banco NOVO de ensaio sob corrupção verificada; jamais por cima do `mapos_staging` ativo nem para reverter senha.

LIVE nunca é alvo de restore/rollback deste runbook.

## Resultado da promoção definitiva LIVE — 2026-12-13

O candidato `c5a85030d0476b77dff2fff878b4997256873d89` foi publicado e validado. O checkpoint de rollback está em `/root/hermes-audits/KVM4_MAPOS_533_DEFINITIVE_LIVE_PROMOTION_20261213/backup/`:

- `production-package-5.2.2-mastertrend-3fceb638/` é a cópia integral do package anterior, byte-idêntica ao package servido antes da janela.
- `mapos-pre-533.sql.gz` é o dump consistente anterior ao cutover, gzip e SHA-256 verificados e restaurado em banco descartável isolado.
- Cópias dos 31 arquivos substituídos, `.env`, Compose LIVE, `default.conf` endurecido, template nginx e estado da cerca de e-mail foram mantidas sob permissões restritas.

Rollback de código sem perda de transações: fechar HTTP via Nginx, restaurar os 31 arquivos do `backup/delta-before/` preservando metadata/inodes, manter/restaurar o template seguro, reiniciar somente o PHP-FPM e confirmar nginx `default.conf` SHA `0aef98b6…`, `nginx -t`, chains/DNAT, login autenticado e smoke. Não restaurar o Nginx vulnerável pré-hardening.

Ponto de não retorno: qualquer transação comercial após a reabertura. Após esse ponto, não restaurar o dump cegamente; reverter apenas código/configuração compatível e preservar banco. Avaliar dados comerciais somente com estratégia de reconciliação que preserve todas as transações pós-checkpoint.

Nenhum rollback foi executado; código atual 5.3.3, banco LIVE e dados comerciais continuam em operação.

## Rollback específico 5.3.4 → 5.3.3 (STAGING)

A 5.3.4 não toca o banco, então o rollback é só de arquivos e do overlay de
dependências.

1. `git -C /opt/mapos-staging reset --hard c6909a8d8cb9f99de84c56c14651e4c7796ad5f8`
   (ref de recuperação preservada também em
   `backup/mapos-staging-533-pre-534-20261216T012500Z`).
2. Restaurar os 7 caminhos do overlay de vendor a partir de
   `/root/hermes-audits/KVM4_MAPOS_STAGING_534_FORK_PRESERVING_UPDATE_20261216T003300Z/backups/vendor-before/`
   (`guzzlehttp/guzzle`, `guzzlehttp/promises`, `guzzlehttp/psr7` e os 4 arquivos
   de `composer/`), conferindo contra `evidence/vendor-before-manifest.sha256`.
3. Verificar `application/.env` (SHA-256 esperado `6e2f97c18ec4752f…`, dono
   `root:tape 660`) e `application/config/github_updater.php` contra o blob
   `c6909a8d` — a proteção do fork é config, não banco.
4. `docker exec mapos_staging_php-fpm supervisorctl restart php-fpm` (não
   reiniciar MySQL nem nginx; `install/` não existe no runtime e não deve ser
   recriado).
5. Confirmar `Versão: 5.3.3` no dashboard autenticado e o ledger `20261119000000`
   inalterado.

Rollback completo do checkpoint pré-deploy (bundle + tar de arquivos + storage +
dump do banco) está em `docs/mapos-rollback-runbook.md` na seção 5.3.3 e vale
igual para esta versão, usando os artefatos da missão 5.3.4.


## Adendo — rollback da correção de e-mail 5.3.4 (LIVE, 2026-12-30)

Rollback **nunca** reativa fila histórica, nunca cria o gate
`email_queue_worker.enabled`, nunca roda `email/process`/`email/retry` e nunca reabre
registros `sending`.

1. Reverter `.env` servido **in-place** (mesmo inode): `EMAIL_SMTP_PORT=2525` e
   `STAGING_EMAIL_EXTERNAL_DELIVERY=FORBIDDEN`
   (backup: `backups/application.env.before`, SHA-256 `7729b88b…`).
2. `docker exec mapos_v521_cutover_php supervisorctl restart php-fpm`.
3. Reverter os 24 arquivos do docroot pelos hashes do checkpoint
   (`evidence/live-docroot-pre.sha256`), preservando
   `application/config/email_queue_fence.json` (`d851c04d…`).
4. Migration: `docker exec mapos_v521_cutover_php php /var/www/html/index.php tools migrate 20261224020000`
   (down remove apenas `classification`/`smtp_code`; nenhuma linha do ledger é apagada).
5. `systemctl disable --now postfix-mapos`; opcional remover `/etc/postfix-mapos`,
   `/var/spool/postfix-mapos`, `/var/lib/postfix-mapos`.
6. Restaurar `/etc/opendkim/TrustedHosts` de `backup/opendkim-TrustedHosts.before`
   (SHA-256 `8812aaf0…`) e reiniciar `opendkim`. Opcional: reverter o compose
   (`backup/docker-compose.live-cutover.yml.before`) e recriar o php-fpm — atenção:
   sem o IP fixo o PHP pode receber outro endereço a cada recreate/reboot.
7. Checkpoint Borg pré-promoção: `mapos-promo-pre-email-20261230T012408Z` (runtime +
   secrets + Postfix/OpenDKIM + wrapper + compose), `mapos-db-20261230T012614Z`,
   `mapos-files-20261230T012614Z`; pós-promoção: `mapos-promo-post-email-20261230T015500Z`
   e `mapos-promo-post-db-20261230T015500Z`.
