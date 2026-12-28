#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Deploy controlado do MapOS STAGING a partir de um commit local do Git.
#
# Por que existe: entre 2026-12-16 e 2026-12-28 o STAGING serviu 168 caminhos
# (77 modificados, 91 novos) que NÃO existiam em nenhum commit. O runtime e o
# repositório divergiam em silêncio, e cada missão seguinte gastou tempo
# descobrindo se o arquivo em disco era o commit da branch — até que a
# divergência bloqueou HOM23/24/25. Este script fecha essa porta:
#
#   1. a árvore servida precisa estar LIMPA (`git status` vazio);
#   2. o commit alvo precisa DESCENDER do HEAD atual (linha reta, rastreável);
#   3. o delta é aplicado a partir dos OBJETOS do commit (`git show ref:arquivo`),
#      nunca de um diretório copiado à mão;
#   4. o HEAD/index da árvore servida é alinhado com `git reset --mixed`;
#   5. no fim, `git status` tem de continuar vazio: runtime == commit, provado.
#
# O que ele NÃO faz: migrations, banco, restart de serviço (o php-fpm do staging
# roda com opcache.validate_timestamps=On, então o PHP novo entra sozinho em ~2s),
# push remoto, nem qualquer toque no LIVE.
#
# Uso:
#   scripts/deploy-staging-from-git.sh <ref> check   # só mostra o delta
#   scripts/deploy-staging-from-git.sh <ref> apply   # aplica e verifica
#   MAPOS_STAGING_DIR=/caminho/alvo scripts/deploy-staging-from-git.sh <ref> check
# ---------------------------------------------------------------------------
set -euo pipefail

TARGET="${MAPOS_STAGING_DIR:-/opt/mapos-staging}"
REF="${1:-}"
MODE="${2:-apply}"

if [ -z "$REF" ]; then
  echo "uso: $0 <ref-do-git> [check|apply]" >&2
  exit 2
fi

if [ ! -d "$TARGET/.git" ] && ! git -C "$TARGET" rev-parse --git-dir >/dev/null 2>&1; then
  echo "ALVO_INVALIDO: $TARGET não é um repositório Git" >&2
  exit 1
fi

cd "$TARGET"

if ! git rev-parse --verify "${REF}^{commit}" >/dev/null 2>&1; then
  echo "REF_INVALIDA: $REF" >&2
  exit 1
fi
REF_SHA="$(git rev-parse "${REF}^{commit}")"
HEAD_SHA="$(git rev-parse HEAD)"

# 1. A árvore servida precisa estar limpa. Divergência Git x runtime é
#    exatamente o defeito que este procedimento existe para impedir.
DIRTY="$(git status --porcelain --untracked-files=all)"
if [ -n "$DIRTY" ]; then
  COUNT="$(printf '%s\n' "$DIRTY" | wc -l | tr -d ' ')"
  echo "ABORTADO: árvore servida com $COUNT caminho(s) fora do Git." >&2
  echo "Commite (ou descarte) antes de implantar; nunca copie arquivos por cima do runtime." >&2
  printf '%s\n' "$DIRTY" | head -20 >&2
  exit 3
fi

# 2. HEAD precisa ser ancestral do commit alvo.
if ! git merge-base --is-ancestor "$HEAD_SHA" "$REF_SHA"; then
  echo "ABORTADO: $REF_SHA não descende de $HEAD_SHA (ancestralidade obrigatória)." >&2
  exit 4
fi

# 3. Delta linear (sem renames para manter o mapeamento arquivo a arquivo).
DELTA="$(git diff --name-status --no-renames "$HEAD_SHA" "$REF_SHA")"
TOTAL="$(printf '%s\n' "$DELTA" | grep -c . || true)"
echo "DELTA de $HEAD_SHA para $REF_SHA ($TOTAL arquivos):"
printf '%s\n' "$DELTA"

if [ "$MODE" = "check" ]; then
  echo "CHECK_OK head=$HEAD_SHA ref=$REF_SHA arquivos=$TOTAL"
  exit 0
fi

# 4. Aplicar o delta a partir dos OBJETOS do commit.
while IFS=$'\t' read -r status path; do
  [ -n "${status:-}" ] || continue
  [ -n "${path:-}" ] || continue
  case "$status" in
    D)
      rm -f -- "$TARGET/$path"
      ;;
    A|M|T)
      mkdir -p -- "$(dirname "$TARGET/$path")"
      git show "$REF_SHA:$path" > "$TARGET/$path"
      MODE_BITS="$(git ls-tree "$REF_SHA" -- "$path" | awk '{print $1}')"
      if [ "$MODE_BITS" = "100755" ]; then
        chmod 755 -- "$TARGET/$path"
      else
        chmod 644 -- "$TARGET/$path"
      fi
      ;;
    *)
      echo "ABORTADO: status inesperado '$status' em $path" >&2
      exit 6
      ;;
  esac
done <<< "$DELTA"

# 5. Alinhar HEAD/index sem reescrever a árvore.
git reset --mixed "$REF_SHA" >/dev/null

# 6. Prova final: runtime == commit.
DIRTY2="$(git status --porcelain --untracked-files=all)"
if [ -n "$DIRTY2" ]; then
  echo "FALHA: árvore divergente após o deploy:" >&2
  printf '%s\n' "$DIRTY2" | head -20 >&2
  exit 5
fi

echo "DEPLOY_OK head=$(git rev-parse HEAD) arquivos=$TOTAL status=limpo"
