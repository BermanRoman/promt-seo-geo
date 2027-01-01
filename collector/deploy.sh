#!/usr/bin/env bash
# Выкладка сборщика на хостинг в ~/collector (вне папки сайта). Одно SSH-соединение на всю выкладку.
# Хост — DEPLOY_HOST из workspace/.env; список сайтов — workspace/collector/sites.json.
#   bash deploy.sh             — код и список сайтов
#   bash deploy.sh --secrets   — ещё и ключи из workspace: Bing и Яндекс из .env, ключ Google (.secrets/gsc-collector.json, иначе gsc.json), ключ дашборда
#   bash deploy.sh --cron      — ещё и ночное задание cron (03:15 по часам сервера), если его нет
#   bash deploy.sh --run       — после выкладки сразу запустить сбор в фоне
# COLLECTOR_PHP=/usr/bin/php8.2 bash deploy.sh --cron — если php по умолчанию на хостинге старше 8.2
# Значения ключей не печатаются. На хостинге: папка 700, файлы ключей 600. При ошибке SSH не повторять в цикле.
set -euo pipefail
cd "$(dirname "$0")"
WS="${WORKSPACE:-../workspace}"
env_val() { grep -E "^$1=" "$WS/.env" 2>/dev/null | head -1 | cut -d= -f2- || true; }
HOST="${DEPLOY_HOST:-$(env_val DEPLOY_HOST)}"
test -n "$HOST" || { echo "нет DEPLOY_HOST в $WS/.env — сначала навык «Инфраструктура»"; exit 1; }
CFG="$WS/collector/sites.json"
test -f "$CFG" || { echo "нет $CFG — скопируйте sites.example.json и впишите свои сайты"; exit 1; }
PHP="${COLLECTOR_PHP:-php}"
command -v python3 >/dev/null || { echo "нужен python3 (читает sites.json)"; exit 1; }
cfg() { python3 -c 'import json,sys; v=json.load(open(sys.argv[1])).get(sys.argv[2]); print(v if isinstance(v, str) else sys.argv[3])' "$CFG" "$1" "$2"; }
DASH="$(cfg dashboard '')"; WWW="$(cfg wwwDir www)"
test -n "$WWW" || { echo "✗ wwwDir в sites.json пуст: выкладка ушла бы в корень сервера"; exit 1; }
# siteOptions проверяется до первого соединения: по нему решается, выкладывать отдачу сводки или удалять её
FEED="$(python3 - "$CFG" <<'PY'
import json, sys
c = json.load(open(sys.argv[1]))
o = c.get("siteOptions", {})
sites = c.get("sites")
if not isinstance(o, dict) or any(not isinstance(v, dict) for v in o.values()):
    print("bad: siteOptions — объект вида {\"сайт\": {признак: значение}}"); sys.exit()
if not isinstance(sites, list) or any(k not in sites for k in o):
    print("bad: в siteOptions есть сайт, которого нет в sites"); sys.exit()
if any("feed" in v and not isinstance(v["feed"], bool) for v in o.values()):
    print("bad: признак feed — только true или false без кавычек"); sys.exit()
print("yes" if any(v.get("feed") is True for v in o.values()) else "no")
PY
)"
case "$FEED" in yes|no) ;; *) echo "✗ sites.json: ${FEED#bad: }"; exit 1;; esac
case "$DASH$WWW$PHP" in *[!A-Za-z0-9._/-]*|*..*) echo "✗ в dashboard, wwwDir и COLLECTOR_PHP допустимы только буквы, цифры, точка, дефис и /"; exit 1;; esac
# без подпапки страница дашборда легла бы на место главной страницы сайта
if [ -n "$DASH" ]; then case "$DASH" in /*|*/|*//*) BAD=1;; */?*) BAD=;; *) BAD=1;; esac; [ -z "$BAD" ] || { echo "✗ dashboard в sites.json — в виде сайт/папка, например blog.example.ru/dashboard"; exit 1; }; fi
SOCK="$(mktemp -d)/s"
SSH=(ssh -o ControlMaster=auto -o ControlPath="$SOCK" -o ControlPersist=120 -o ConnectTimeout=25 -o BatchMode=yes)
TMP=""
cleanup() { [ -n "$TMP" ] && rm -rf "$TMP"; "${SSH[@]}" -O exit "$HOST" 2>/dev/null || true; rm -rf "$(dirname "$SOCK")"; }
trap cleanup EXIT

if command -v php >/dev/null; then for f in collect.php lib/*.php web/*.php; do php -l "$f" >/dev/null; done
  # таблица подписей пробы: битая не должна уехать на хостинг
  php -r 'require "lib/logs.php"; [, $e, $w] = probeUaLoad("lib/user-agents.json"); if ($e !== null) { fwrite(STDERR, "✗ $e\n"); exit(1); } if ($w !== null) echo "! $w\n";'
fi
"${SSH[@]}" "$HOST" 'mkdir -p ~/collector/secrets ~/collector/data ~/collector/feed && chmod 700 ~/collector ~/collector/secrets ~/collector/data ~/collector/feed'
rsync -az --delete -e "${SSH[*]}" --exclude=data/ --exclude=secrets/ --exclude=feed/ --exclude=web/ --exclude=sites.json --exclude=tools/ --exclude=tests/ --exclude=fonts/ --exclude='*.sh' --exclude='*.md' --exclude='sites.example.json' --exclude=.DS_Store ./ "$HOST:collector/"
rsync -az -e "${SSH[*]}" "$CFG" "$HOST:collector/sites.json"
# rsync переносит права локальной папки: закрываем всё для посторонних
"${SSH[@]}" "$HOST" 'chmod -R go-rwx ~/collector'
if [ -n "$DASH" ]; then
  # шрифт дашборда лежит рядом со страницей (страницу каждую ночь пересобирает сборщик)
  D="$WWW/$DASH"   # wwwDir без / в начале — от домашней папки на хостинге
  "${SSH[@]}" "$HOST" "mkdir -p '$D/fonts'"
  rsync -az -e "${SSH[*]}" fonts/ "$HOST:$D/fonts/"
  "${SSH[@]}" "$HOST" "chmod 755 '$D' '$D/fonts' && chmod 644 '$D'/fonts/*"
  # отдача сводки чужой панели — только если хоть у одного сайта есть "feed": true; данные и токен остаются вне www
  if [ "$FEED" = yes ]; then
    rsync -az -e "${SSH[*]}" web/feed.php "$HOST:$D/feed.php"
    "${SSH[@]}" "$HOST" "chmod 644 '$D/feed.php'"
    echo "отдача сводки выложена: $DASH/feed.php (токен и имя сайта — в ~/collector/secrets/feed.env на хостинге, README)"
  else
    # "feed" снят у всех сайтов — отдача убирается, иначе панель с токеном продолжала бы получать последнюю сводку
    "${SSH[@]}" "$HOST" "rm -f '$D/feed.php'"
    echo "отдачи сводки нет: ни у одного сайта нет \"feed\": true ($DASH/feed.php удалён, если был)"
  fi
elif [ "$FEED" = yes ]; then
  echo "! у сайта стоит \"feed\": true, но строки dashboard в sites.json нет: файл выгрузки пишется, а отдавать его нечем (README, «Отдача сводки другой панели»)"
fi
echo "код выложен в $HOST:collector"

if [[ " $* " == *" --secrets "* ]]; then
  TMP="$(mktemp -d)"; chmod 700 "$TMP"
  # выкладывается только то, что нашлось: отсутствующий ключ не затирает рабочий на хостинге
  grep -E '^(BING_WEBMASTER_KEY|YANDEX_WEBMASTER_TOKEN)=' "$WS/.env" > "$TMP/env" 2>/dev/null || true
  [ -s "$TMP/env" ] || { rm -f "$TMP/env"; echo "в $WS/.env нет BING_WEBMASTER_KEY и YANDEX_WEBMASTER_TOKEN — ключи Bing и Яндекса не выложены"; }
  # отдельный ключ Google с правом «Ограниченный» лучше общего: на хостинге не должно лежать больше прав, чем нужно для чтения
  if [ -f "$WS/.secrets/gsc-collector.json" ]; then cp "$WS/.secrets/gsc-collector.json" "$TMP/gsc.json"
  elif [ -f "$WS/.secrets/gsc.json" ]; then cp "$WS/.secrets/gsc.json" "$TMP/gsc.json"; echo "Google: выложен общий ключ gsc.json с полными правами — надёжнее отдельный gsc-collector.json (README, «Ключи»)"
  else echo "нет ключа Google в $WS/.secrets/ — ключ Google не выложен"; fi
  [ -f "$WS/.secrets/collector-dashboard.json" ] && cp "$WS/.secrets/collector-dashboard.json" "$TMP/dashboard.json" || echo "нет ключа дашборда — node tools/make-dashboard-key.mjs"
  if [ -n "$(ls -A "$TMP")" ]; then
    chmod 600 "$TMP"/*
    rsync -az -e "${SSH[*]}" "$TMP/" "$HOST:collector/secrets/"
    "${SSH[@]}" "$HOST" 'chmod 700 ~/collector/secrets && chmod 600 ~/collector/secrets/*'
    echo "выложено (права 600): $(ls "$TMP" | tr '\n' ' ')"
  else echo "ключей не нашлось — на хостинге ничего не изменено"; fi
fi

if [[ " $* " == *" --cron "* ]]; then
  "${SSH[@]}" "$HOST" "L='15 3 * * * cd \$HOME/collector && $PHP collect.php all >> data/cron.log 2>&1'; (crontab -l 2>/dev/null | grep -v 'collect.php all'; echo \"\$L\") | crontab - && crontab -l | grep -c collector"
  echo "cron: ночной сбор в 03:15 по часам сервера"
fi

if [[ " $* " == *" --run "* ]]; then
  "${SSH[@]}" "$HOST" "cd ~/collector && nohup $PHP collect.php all >> data/cron.log 2>&1 < /dev/null & echo 'сбор запущен в фоне'"
fi
"${SSH[@]}" "$HOST" "$PHP -v | head -1; for f in ~/collector/collect.php ~/collector/lib/*.php; do $PHP -l \"\$f\" | grep -v 'No syntax' || true; done"
