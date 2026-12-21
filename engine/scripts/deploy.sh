#!/usr/bin/env bash
# Заливка собранного сайта на хостинг по SSH (rsync). Куда — из workspace/.env:
#   DEPLOY_HOST — алиас из ~/.ssh/config или user@host (ключ настраивает навык «Инфраструктура»);
#   DEPLOY_DIR  — папка сайта на сервере (например www/blog.example.ru).
# --delete убирает с сервера страницы, которых больше нет; файлы подтверждения прав, .well-known (сертификат) и папка дашборда сборщика индексации (если он настроен на этот сайт) не трогаются.
set -euo pipefail
cd "$(dirname "$0")/.."
WS="${WORKSPACE:-../workspace}"
env_val() { grep -E "^$1=" "$WS/.env" 2>/dev/null | head -1 | cut -d= -f2- || true; }
HOST="${DEPLOY_HOST:-$(env_val DEPLOY_HOST)}"
DIR="${DEPLOY_DIR:-$(env_val DEPLOY_DIR)}"
test -n "$HOST" -a -n "$DIR" || { echo "нет DEPLOY_HOST или DEPLOY_DIR в $WS/.env — сначала навык «Инфраструктура»"; exit 1; }
# опубликованные страницы без действующей приёмки (и не из baseline) не заливаем
node scripts/check-acceptance.mjs --published || { echo "заливка остановлена: приёмка"; exit 1; }
test -f dist/index.html || { echo "нет dist/ — сначала npm run build"; exit 1; }
# защита от пустого сайта: без материалов rsync --delete стёр бы сайт на сервере
test "$(find dist -name index.html | wc -l)" -gt 3 || { echo "в dist/ почти нет страниц — заливка остановлена"; exit 1; }
# без -t (в отличие от -a): у файлов, которые не изменились, на сервере остаются дата и ETag — браузеры и роботы получают 304, а не всё заново
# страницу сборщика индексации пересобирает сам сборщик: если он настроен на этот сайт, его папку не стираем
# (сайт узнаётся по его имени в DEPLOY_DIR; если папка названа иначе — DEPLOY_KEEP=dashboard в workspace/.env)
KEEP=()
KEEP_DIR="${DEPLOY_KEEP:-$(env_val DEPLOY_KEEP)}"
if [ -z "$KEEP_DIR" ] && [ -f "$WS/collector/sites.json" ]; then
  DASH="$(python3 -c 'import json,sys; v=json.load(open(sys.argv[1])).get("dashboard"); print(v if isinstance(v, str) else "")' "$WS/collector/sites.json")" || { echo "не читается $WS/collector/sites.json (нужен python3) — заливка остановлена, чтобы не стереть дашборд"; exit 1; }
  case "$DASH" in */?*) case "/$DIR/" in */"${DASH%%/*}"/*) KEEP_DIR="${DASH#*/}";; esac;; esac
fi
case "$KEEP_DIR" in "") ;; /*|*/|*..*|*[!A-Za-z0-9._/-]*) echo "неверный DEPLOY_KEEP или dashboard: $KEEP_DIR"; exit 1;; *) KEEP=(--exclude="/$KEEP_DIR/");; esac
rsync -rlpz --delete --checksum --exclude=".well-known/" ${KEEP[@]+"${KEEP[@]}"} --exclude="google*.html" --exclude="yandex_*.html" dist/ "$HOST:$DIR/"
echo "залито в $HOST:$DIR"
mkdir -p "$WS/.deploy" && date '+%Y-%m-%d %H:%M' > "$WS/.deploy/deployed"
# снимок залитой версии — база для node scripts/review-dist.mjs при следующем ревью
node scripts/review-dist.mjs --snapshot || echo "снимок залитой версии не сохранён (не мешает заливке)"
node scripts/post-deploy.mjs || echo "post-deploy: ошибка, публикация не затронута"
