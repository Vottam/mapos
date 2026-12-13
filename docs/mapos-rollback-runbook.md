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
