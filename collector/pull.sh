#!/usr/bin/env bash
# Забрать собранные данные с хостинга одним SSH-соединением и показать сводку. Поисковики при этом не опрашиваются.
#   bash pull.sh            — сводка, изменения и здоровье (несколько килобайт)
#   bash pull.sh --full     — вся история по всем сайтам в workspace/данные/индексация/
set -euo pipefail
cd "$(dirname "$0")"
WS="${WORKSPACE:-../workspace}"
env_val() { grep -E "^$1=" "$WS/.env" 2>/dev/null | head -1 | cut -d= -f2- || true; }
HOST="${DEPLOY_HOST:-$(env_val DEPLOY_HOST)}"
test -n "$HOST" || { echo "нет DEPLOY_HOST в $WS/.env — сначала навык «Инфраструктура»"; exit 1; }
OUT="$WS/данные/индексация"
mkdir -p "$OUT"
if [[ " $* " == *" --full "* ]]; then
  rsync -az --exclude=.lock -e "ssh -o ConnectTimeout=25 -o BatchMode=yes" "$HOST:collector/data/" "$OUT/"
else
  rsync -az -e "ssh -o ConnectTimeout=25 -o BatchMode=yes" --include='summary.*' --include='health.json' --include='changes/' --include='changes/*' --include='cron.log' --exclude='*' "$HOST:collector/data/" "$OUT/"
fi
[ -f "$OUT/summary.txt" ] && cat "$OUT/summary.txt" || echo "сводки ещё нет: первый сбор не закончился"
echo; echo "последние строки журнала сбора:"; tail -n 8 "$OUT/cron.log" 2>/dev/null || true
