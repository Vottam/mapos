# Adendo rollback — remediação 5.3.3

## Delta de código ainda local
- Candidato em `/opt/mapos-staging`, branch `feature/mapos-533-fork-preserving-staging`, base HEAD `285a161f21267709b00216557f78907582c40bd2`.
- Patch completo antes da consolidação: `/root/hermes-audits/KVM4_MAPOS_STAGING_533_FINAL_REMEDIATION_RESUME_20261212/evidence/candidate-working-diff.patch`.
- Snapshot source anterior para os arquivos já modificados está em `backups/source-prepatch/`; comparar explicitamente antes de reverter. Três arquivos untracked preexistentes no checkout devem permanecer intocados.
- Não há commit; rollback de código local pode reverter somente o patch revisado, sem `reset --hard`/`clean`.

## Pacote
- Recriar a partir do commit anterior aprovado e do processo canônico de release com vendor do lock. Verificar hash/lista de membros. ZIP instalado deve omitir `install/` e manter `Github_updater.php`.
- A pasta fonte canônica do instalador não está presente nesta árvore; não concluir que instalação limpa permanece pronta sem recuperar a fonte oficial validada e executar teste isolado.

## Credenciais
- Credencial comprometida não é caminho de rollback.
- A tentativa de gerar segredo durante esta retoma não foi aplicada e o arquivo temporário foi removido. A configuração antiga permanece ativa; não existe migração parcial no banco ou containers causada por esta tarefa.
- Dump pré-rotação verificado: `backups/staging-db-pre-rotation.sql.gz`, modo 0600, SHA em `evidence/staging-db-pre-rotation.sha256`. Restore somente em recuperação autorizada por corrupção verificada, não para reverter senha após futura rotação.
- Na janela futura, documentar hash da configuração pré-mudança, manter credenciais novas recuperáveis de forma persistente, usar ALTER USER e FPM em sequência controlada e validar a credencial antiga recusada antes de fechar.

LIVE nunca é alvo de restore/rollback deste runbook.
