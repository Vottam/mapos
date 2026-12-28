# Deploy do STAGING a partir do Git — regra permanente

Estado desde 2026-12-28 (baseline `e0a34882`).

## Regra

1. **Toda alteração no STAGING nasce de um commit local.** Não existe mais
   "copiar o arquivo para `/opt/mapos-staging`": o runtime é a árvore de um
   commit, não uma cópia editada à mão.
2. **Antes de implantar, a árvore servida tem de estar limpa.**
   `git -C /opt/mapos-staging status --porcelain --untracked-files=all` vazio.
   Se houver divergência, ela é o defeito — commite (ou descarte) primeiro.
3. **O deploy é o script `scripts/deploy-staging-from-git.sh <ref> apply`.**
   Ele lê o delta dos objetos do commit (`git show ref:arquivo`), aplica no
   runtime, alinha HEAD/index com `git reset --mixed` e exige `git status`
   vazio no fim. `check` mostra o delta sem escrever.
4. **Ancestralidade obrigatória:** o commit alvo precisa descender do HEAD
   atual do runtime (merge-base). Implantação é linha reta, auditável.
5. **Sem restart:** o `mapos_staging_php-fpm` roda com
   `opcache.validate_timestamps=On` (revalidate 2s), então PHP novo entra
   sozinho. Arquivos estáticos (CSS/JS) só trocam de cache no navegador quando
   o pin de versão sobe — use `php scripts/bump-asset-version.php --versao=...`.
6. **Sem migration, sem banco, sem push, sem LIVE** no mesmo passo. Migration é
   decisão separada, com backup e autorização próprias.

## Por que a regra existe

Entre 2026-12-16 e 2026-12-28 o `/opt/mapos-staging` serviu **168 caminhos**
(77 modificados + 91 novos) que não existiam em nenhum commit: o HEAD era
`d6ee8feb` e a árvore servida era outra coisa. Duas missões seguidas (HOM23/24/25)
gastaram o tempo delas tentando descobrir quais bytes eram "o candidato", e a
divergência acabou bloqueando a publicação. O baseline `e0a34882` (2026-12-28)
registrou o runtime servido como commit — 4033/4033 arquivos de aplicação com
sha256 idêntico ao que o FPM e o Nginx serviam — e desde então o delta é rastreável.

## Verificação mínima depois de cada deploy

```bash
git -C /opt/mapos-staging rev-parse HEAD          # == commit implantado
git -C /opt/mapos-staging status --porcelain      # vazio
docker exec mapos_staging_php-fpm php -l /var/www/html/caminho/alterado.php
curl -sk https://stagingos.mastertrend.tec.br/index.php/login | grep -o 'v=[a-z0-9-]*' | head -1
```

## O que fica FORA do Git (e por quê)

- `application/.env`, `docker/.env.staging` — credenciais (ignorados no `.gitignore`);
- `docker/data-staging/` — dados persistentes do banco/storage;
- `application/logs/*`, `application/storage/`, `application/cache/` — runtime;
- `application/vendor/` gerado por composer (`platform_check.php`) — o deploy por
  delta preserva o que já está em disco, então o vendor ignorado continua servido.
  Trocar o vendor é operação de `composer install`, não de deploy de código.
