# Adendo de promoção — MapOS 5.3.3 STAGING

## Mudança desta retoma
- O workflow de release de fork e o workflow de anexar ZIP foram ajustados para excluir `install/` dos pacotes destinados a atualizar instalações existentes.
- O updater oficial (`application/libraries/Github_updater.php`) não foi alterado; a proteção existente para pastas de ambiente, incluindo `install/`, permanece.
- Verificação de construção simulada de ZIP de runtime: zero membros `install/`; arquivo do updater presente.
- Limitação: a árvore candidata atual não rastreia nem contém o source `install/`, e o backup de runtime antigo é um tar vazio de 112 bytes. Portanto, o critério de preservar/testar o instalador canônico para instalação limpa permanece não comprovado e bloqueia certificação de pacote integral.

## Gates obrigatórios ainda abertos
1. Rotacionar e revogar credenciais MySQL comprometidas com consumidores parados/serializados, nova senha protegida e validação da antiga rejeitada.
2. Remover literais atuais do Compose versionado e preparar commit local somente após conexão, grants, backup/consumidores confirmados.
3. Fechar as 8 errors e 10 failures PHPUnit; classificar/corrigir fixtures de estoque, faturamento, mocks CI e expectativas válidas sem reintroduzir comportamento removido.
4. Confirmar origem/instalador canônico e testar build em candidato novo, incluindo vendor lock-built, instalador de fonte e ZIP de runtime sem install/.
5. Revalidar um alvo isolado após cada mudança; não reexecutar migrations antigas se delta de schema não existir.

## Preservação e escopo
- Branch `feature/mapos-533-fork-preserving-staging`, HEAD base `285a161f21267709b00216557f78907582c40bd2`.
- A integração upstream completa e o ensaio de promoção anterior são reusados; não repetidos.
- Não fazer push ou rewrite de histórico. A remediação de refs do repo público deve ser tratada em missão separada; rotação é prioritária.
- LIVE permanece read-only; nenhuma promoção, restart, migration, alteração de dados, usuário/permissão ou configuração LIVE.
- Antes de qualquer recreate STAGING, aguardar término de manutenção Docker compartilhada e verificar chains NAT/filter imediatamente antes da operação.
