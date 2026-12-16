# Adendo de promoção — MapOS 5.3.3 STAGING

Estado em 2026-12-13: os gates 1–3 e 5 abaixo foram FECHADOS pela missão
KVM4_MAPOS_STAGING_533_FINAL_CHECKPOINT_COMPLETION (commits locais
0a825ce3..8d984f14). Evidências canônicas em
`/root/hermes-audits/KVM4_MAPOS_STAGING_533_FINAL_CHECKPOINT_COMPLETION_20261212/`
(REPORT.md, CREDENTIAL_ROTATION_ATTESTATION.md, PHPUNIT_RESULTS.xml,
PHPUNIT_RECONCILIATION.tsv, COMMERCIAL_REGRESSION_MATRIX.tsv,
FINAL_CANDIDATE_DELTA.tsv, SHA256SUMS).

## Mudança desta retoma
- O workflow de release de fork e o workflow de anexar ZIP foram ajustados para excluir `install/` dos pacotes destinados a atualizar instalações existentes.
- O updater oficial (`application/libraries/Github_updater.php`) não foi alterado; a proteção existente para pastas de ambiente, incluindo `install/`, permanece.
- Verificação de construção simulada de ZIP de runtime: zero membros `install/`; arquivo do updater presente.
- Limitação: a árvore candidata atual não rastreia nem contém o source `install/`, e o backup de runtime antigo é um tar vazio de 112 bytes. Portanto, o critério de preservar/testar o instalador canônico para instalação limpa permanece não comprovado e bloqueia certificação de pacote integral.

## Gates obrigatórios — situação
1. [FECHADO 2026-12-13] Rotação MySQL aplicada e certificada: novo par aceito
   (app/root, TCP e socket); literais comprometidos antigos rejeitados com
   ERROR 1045 em todos os vetores; consumers (application/.env,
   docker/.env.staging, env do FPM, compose interpolado) alinhados por hash;
   grants do app reduzidos a `mapos_staging.*`.
2. [FECHADO 2026-12-13] Literais removidos da árvore versionada (commit
   cbd157a3); varredura automatizada das linhas adicionadas em cada commit sem
   segredo novo; `git grep` das duas senhas literais antigas em HEAD = 0 ocorrências.
3. [FECHADO 2026-12-13] PHPUnit OK (95 testes, 521 assertions, 0 errors,
   0 failures, 0 deprecations) na árvore == `git archive HEAD`; expectativas
   obsoletas convertidas em guardas POSITIVAS da política MasterTrend
   (ebec9d22) com mutação-prova.
4. [ABERTO, por decisão] Confirmar origem/instalador canônico e testar build em
   candidato novo, incluindo instalador de fonte; ZIP de runtime sem install/
   já verificado. Instalação limpa segue não certificável desta árvore.
5. [FECHADO 2026-12-13] Migrations 51/51 byte-identicas ao LIVE servido; ledger
   20261119000000 == máximo; `tools migrate` = NO-OP. Não executar migrations
   na promoção.

## Delta do candidato vs LIVE SERVIDO (não vs /srv/mapos-prod/app legado)
- Árvore efetiva do LIVE: `/srv/mapos-prod/cutover-v522-live-20261108T232728Z/production-package-5.2.2-mastertrend-3fceb638` (montada ro nos dois containers; confirmado por `docker inspect` em 2026-12-13).
- 18 arquivos PHP de runtime MODIFIED, 10 assets MODIFIED, template nginx endurecido (MATERIAL_SECURITY_DELTA), 0 arquivos LIVE ausentes no candidato, vendor comum 2827/2827 idêntico — preservar os 293 arquivos extras do LIVE (vendor do git archive puro causa autoload fatal; provado em laboratório).
- Lista exata por arquivo: FINAL_CANDIDATE_DELTA.tsv da auditoria acima.

## Passos da janela de promoção (quando autorizados)
1. Preflight de autenticação + chains DOCKER/DOCKER-*/DOCKER-USER verificadas
   imediatamente antes de qualquer recreate; nunca competir com manutenção
   Docker compartilhada.
2. Backup nominal (dump `mapos` em `mapos_clean_mysql` com gzip validado e SHA;
   manifest do package atual registrado).
3. Pacote a partir de `git archive HEAD` do candidato SEM substituir
   `application/vendor` do destino; copiar exatamente os 18 PHP + 10 assets.
4. Nginx: renderizar `docker/etc/nginx/default.normalized.template.conf`
   (envsubst), `nginx -t`, reload/recreate somente do nginx do LIVE
   (single-file bind mount: reload simples pode não trocar o inode).
5. Migrations: NO-OP. Smoke autenticado completo (login, dashboard,
   os/visualizar, imprimir PDF `%PDF-`, imprimirTermica, conecte) e cerca de
   e-mail reafirmada. Erro material → rollback imediato trocando o mount para o
   package 5.2.2 imutável; nunca arvore nova com ledger incompatível.

## Preservação e escopo
- Branch `feature/mapos-533-fork-preserving-staging`; cadeia `285a161f21267709b00216557f78907582c40bd2` → `75e3a4ba` (M-4) → `0a825ce3` → `cbd157a3` → `426b777d` → `abb29e1d` → `bc99e63a` → `8d984f14` (HEAD).
- A integração upstream completa e o ensaio de promoção anterior são reusados; não repetidos.
- Não fazer push ou rewrite de histórico. A remediação de refs do repo público deve ser tratada em missão separada; os segredos já estão revogados no banco.
- LIVE permanece read-only; nenhuma promoção, restart, migration, alteração de dados, usuário/permissão ou configuração LIVE.
- Antes de qualquer recreate STAGING, aguardar término de manutenção Docker compartilhada e verificar chains NAT/filter imediatamente antes da operação.

## Resultado da promoção definitiva LIVE — 2026-12-13

A promoção autorizada foi executada a partir do release de código imutável `c5a85030d0476b77dff2fff878b4997256873d89` (branch `feature/mapos-533-fork-preserving-staging` no momento do cutover). Evidências completas: `/root/hermes-audits/KVM4_MAPOS_533_DEFINITIVE_LIVE_PROMOTION_20261213/`.

- LIVE declarado/efetivo: 5.3.3; package montado permanece no caminho histórico `production-package-5.2.2-mastertrend-3fceb638` (nome do package não é a versão efetiva).
- Delta aplicado arquivo por arquivo: 21 PHP + 10 assets; nginx `default.conf` endurecido já existente foi preservado; o template foi alinhado ao hardening. Sem substituir `application/vendor`, `.env`, banco ou dados.
- Schema e ledger preservados; migrations executadas: 0. Backup LIVE pré-promoção com restore isolado validado está retido por no mínimo 30 dias; rollback de código disponível.
- Smoke autenticado, rotas comerciais read-only, PDF, impressões HTML, API contratual, segurança HTTP e fila suspensa certificados. Fila, fence 427 e ID 453 permanecem inalterados; e-mail/replay/retry proibidos nesta promoção.
- Contagem da delta final reconciliada com os artefatos mais recentes: 21 PHP + 10 assets (31 caminhos); os inventários antigos de 9/18 PHP são snapshots anteriores.
- Durante o freeze, `docker stop` removeu a DNAT de 8105. Foi recriado somente o Nginx LIVE pelo Compose autoritativo, após verificação das chains; publicação local/HTTPS restaurada e configuração segura confirmada.
- `install/` e aviso do instalador ausentes no runtime; a origem do instalador para instalação limpa continua fora do escopo e não é certificada.
- A operação comercial foi reaberta após os gates. Eventos não comerciais de sessão/log foram registrados; agregados de negócio, schema, ledger, fila e storage permaneceram iguais.

## 5.3.4 (STAGING, 2026-12-16)

Atualização de manutenção da série 5 aplicada primeiro no STAGING
(`https://stagingos.mastertrend.tec.br`), commit local
`e61fd971` na branch `feature/mapos-533-fork-preserving-staging`.

- Delta oficial `v5.3.3..v5.3.4`: 3 commits, 8 arquivos rastreados,
  **nenhuma migration** e nenhuma variável nova obrigatória no `.env`.
- Integração por `cherry-pick` da tag oficial, com duas adaptações do fork:
  `composer.lock` reconciliado (mantém os pacotes do fork, atualiza apenas
  Guzzle 7.18.0 / Promises 2.6.2 / PSR-7 2.13.7) e `CHANGELOG.md`/`README.md`
  recompostos para não perder o histórico do fork.
- O `application/vendor` do STAGING é um overlay de runtime (fora do versionamento
  de código): os 7 caminhos do delta de dependências foram aplicados por cópia e
  verificados hash a hash, e o commit `e4fa373a` registra os 32 arquivos de vendor
  correspondentes para rastreabilidade.
- `application/config/github_updater.php` ganhou o inventário de proteções do fork
  em `ignored_files` (API v1, helpers/libraries personalizados, logos MasterTrend,
  `docs/api-autenticacao.md`). Essa lista vale tanto para a sobrescrita do zip
  quanto para a limpeza de obsoletos (`removerObsoletos()`).
- Gates obrigatórios antes de qualquer promoção LIVE da série 5:
  `composer install/validate`, `composer audit`, PHPUnit no PHP 8.5 alvo, `npm run
  test:js`, lint PHP, E2E autenticado no origin do STAGING, verificação de
  `git status` limpo e manifesto SHA-256 de todos os arquivos rastreados contra o
  commit. A 5.3.4 não exige migration: confirmar o ledger (`tools migrate` como
  NO-OP) e não rodar migrations por hábito.
- O hardening nginx do LIVE (só `^/index.php` ao FPM) continua sendo gate G1-G5 da
  promoção: na promoção NÃO recriar a exposição, o template endurecido vai junto.
- Para a série 6, a limpeza de obsoletos da release move arquivos listados em
  `arquivos-removidos.txt` que não estejam em `ignored_files`. Antes de promover
  qualquer 6.x, revalidar a lista de proteções do fork contra a lista oficial da
  release e o inventário de customizações.
