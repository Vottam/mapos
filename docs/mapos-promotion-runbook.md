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

## Fechamento do ciclo 5.3.4 e HOTFIX-01 — 2026-12-29

- Homologação final do proprietário: STAGING e LIVE aprovados; uso normal em produção autorizado. Relatório de promoção e evidências: `/root/hermes-audits/KVM4_MAPOS_534_FINAL_LIVE_PROMOTION_AFTER_HOTFIX01_20261229T0338Z/FINAL_REPORT.md`.
- STAGING final: `feature/mapos-staging-534-adendo-installed` @ `0061b0c1c0f5d2eeaae890f9320bde9bd1e64785`; asset pin `mapos-534-commitment-validation-20261228-r1`.
- Release homologada local: `release/mapos-534-live-final`, construída sobre o commit de código `0061b0c1c0f5d2eeaae890f9320bde9bd1e64785` e contendo a única exceção LIVE documentada (guard CLI na migration `20261221120000_add_calendario_operacional.php`, preservado a partir de `08ba8f669589362a9d97250d03d828052eca1f38`). `08ba8f66` é proveniência apenas do guard da migration anterior ao HOTFIX-01; não representa integralmente o LIVE homologado. A tag local de release MasterTrend é `v5.3.4-mastertrend.1`; o package servido do LIVE não contém `.git` e é rastreado pelo manifesto/hash da promoção.
- Ledger final LIVE: `20261224020000`, 3 linhas, 51 tabelas. Migrations da promoção: `20261224010000` e `20261224020000`, ensaiadas em banco descartável com rollback. Referências de backup: diretório de auditoria acima (backup/checkpoint e evidências Borg); archives pós `mapos-final01-post-filesclean-20261229T043215Z` e `mapos-final01-post-dbclean-20261229T043215Z`. Rollback de código por manifesto/hash e sequência de migration/recuperação documentados na mesma auditoria; não modificar esses archives nesta manutenção documental.
- Manifesto pós-promoção: 4.218 arquivos, candidato e runtime equivalentes; 58 modificados, 10 novos, zero removidos. Particularidades/exceções de fork e LIVE estão em `/root/hermes-audits/KVM4_MAPOS_534_CONSOLIDATED_FINAL_LIVE_PROMOTION_20261228T0709Z/evidence/DELTA_EXCEPTIONS.md`.
- HOTFIX-01 está concluído e homologado. Suspeita anterior de perda de dados de entrega foi esclarecida pelo proprietário após inventário físico e regularização das OS; não há investigação extraordinária HOTFIX-03 pendente por essa suspeita. Os 41 registros em revisão manual não são automaticamente regressão/inconsistência de entrega. HOTFIX-02 continua melhoria futura, fora desta release: preferências globais independentes para exibir OS entregues e faturadas.
- Contenção da fila de e-mails e fence permanecem conforme política existente; zero despacho externo na promoção. Não reabrir nem alterar nesta fase.
- Fork remoto: `origin/master=f4fcbc4d517baff401c8b76b8949fff74d0f2662`, default `master` e visibilidade pública (repositório público no GitHub). `origin/master` é ancestral confirmado das refs locais de STAGING/release: `origin/master...0061b0c1` = `0/42` e `origin/master...08ba8f66` = `0/42` (42 commits exclusivos da ponta local, não divergência lateral). O `master` local `4d230b881d0747b027ec114c746ff910f1330471` está 68 commits atrás de `origin/master` e não deve ser usado como fonte de push. O avanço de `origin/master` para a release é fast-forward, sem branch de integração e sem force-push; após autorização explícita, publicar a ref de release e a tag `v5.3.4-mastertrend.1` com refspec explícito. Nenhum push executado nesta tarefa; segredos, env, dados e credenciais continuam fora do versionamento.
- Atualizações futuras: tag upstream fixa → fetch → diff sem pull indiscriminado → integrar numa branch isolada preservando customizações → backup/rollback → validar e homologar no STAGING → LIVE só com autorização explícita. Regressões futuras corrigir primeiro no STAGING. Não iniciar HOTFIX-02 ou v6 durante o encerramento.


## Adendo — promoção LIVE da correção de e-mail 5.3.4 (2026-12-30)

Missão `KVM4_MAPOS_534_EMAIL_DEFINITIVE_LIVE_PROMOTION`; evidências em
`/root/hermes-audits/KVM4_MAPOS_534_EMAIL_DEFINITIVE_LIVE_PROMOTION_20261230T012408Z/`.
Contrato vigente: `docs/mapos-email-delivery-contract.md`.

Commit de código promovido: `489728557e5fa34ca246c50f54731a677621b030`
(linhagem `93e172cc` → `bc0d0a47` → `d6dd6871` → `43afa9c2` / merge `8772e13b`).

### Delta aplicado no docroot servido (24 arquivos)

- Manifesto certificado (20 arquivos) **+ 5 arquivos de e-mail descobertos fora do manifesto**
  por varredura da árvore completa (todos com diff integralmente de escopo de e-mail):
  `application/models/Cobrancas_model.php`, `application/views/os/visualizar.php`
  (input `email_manual_nonce`), `application/libraries/Gateways/{Asaas,GerencianetSdk,MercadoPago}.php`.
- 4 arquivos MIXED (`Os.php`, `Mine.php`, `Cobrancas.php`, `api/v1/OsController.php`)
  aplicados por patch de escopo (`diff LIVE→candidato`); resultado hash-idêntico ao candidato.
- **Não** promovidos (diferenças legítimas/fora de escopo): `application/database/migrations/20261221120000_add_calendario_operacional.php`
  (LIVE tem o guard CLI, mais novo que o STAGING), `composer.json`, `DESIGN.md`, `install.bat`,
  e o módulo de calendário operacional (HOTFIX/HOM ainda só no STAGING).
- Escrita atômica por arquivo (tmp na mesma pasta + `rename`), owner/mode preservados;
  paridade host↔container por SHA-256 nos 24 arquivos.

### Banco (LIVE)

- Migration `20261229010000_add_email_delivery_classification.php` aplicada
  (`classification`, `smtp_code` em `email_status_notice_ledger`; aditiva, sem tocar linhas).
- Ledger de migrations: `20261229010000`. Dados comerciais inalterados
  (os=368, lançamentos=221, clientes=218, produtos=165, vendas=13, `email_queue` sent=286).

### Transporte e identidade

- Instância Postfix dedicada instalada em `/etc/postfix-mapos` (spool/data próprios),
  listener `172.26.0.1:2526`, unidade `postfix-mapos.service` habilitada no boot.
- `transport.mapos`: domínio próprio entregue pelo serviço `dovecot` (pipe
  `/usr/libexec/dovecot/deliver`), igual ao MTA compartilhado. Não usar `[127.0.0.1]:25`
  (loop detection) nem `172.26.0.1:2525` (cliente do host é mascarado para `72.61.133.138`).
- OpenDKIM `TrustedHosts`: `172.26.0.5` (obsoleto) → `172.26.0.4` (IP real do PHP),
  escopo `/32`. Compose LIVE ganhou `ipv4_address` fixo (php `.4`, nginx `.3`).
- `.env` servido editado **in-place** (mesmo inode): `EMAIL_SMTP_PORT=2526`,
  `STAGING_EMAIL_EXTERNAL_DELIVERY=ALLOW`.
- `supervisorctl restart php-fpm` no container (OPcache). Downtime total medido da janela:
  4,51 s (recreate do php-fpm para fixar IP); restart de PHP-FPM ≈ 0 s.

### Certificação de produção

- Canário controlado (destinatário MasterTrend): ledger `accepted/accepted/250`,
  `email_queue` inalterada (0 inserções), `postqueue` e spool vazios, nenhum deferred.
- Caixa local controlada: entrega confirmada, `DKIM-Signature d=mastertrend.info s=default`
  com `SIGNATURE_VALID=True` contra o TXT publicado, `Date`/`To` RFC 5322 presentes.
- Destinatário externo controlado (precedente autorizado): `relay=gmail-smtp-in…`,
  `dsn=2.0.0 status=sent (250 2.0.0 OK)`, TLS 1.3, DKIM assinado.
- Deduplicação do nonce comprovada (`duplicate_or_invalid`, nenhum reenvio);
  após 60 s e após restart da instância dedicada: fila vazia, nenhum reenvio.
- Fila histórica preservada (286 `sent`), gate `email_queue_worker.enabled` ausente,
  fence `d851c04d…` e wrapper inalterados; MTA global sem mensagens MapOS.
