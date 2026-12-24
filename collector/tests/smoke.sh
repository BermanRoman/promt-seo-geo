#!/usr/bin/env bash
# Проверка сборщика без хостинга и без ключей: выдуманный журнал → разбор, сводка, зашифрованный дашборд.
# Поисковики не опрашиваются. Запуск: bash collector/tests/smoke.sh (нужны php 8.2+ и node).
set -euo pipefail
cd "$(dirname "$0")/.."
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
H=blog.example.ru; D="$(date '+%d/%b/%Y')"
mkdir -p "$T/logs" "$T/www/$H" "$T/data" "$T/ws/.secrets" "$T/out"
cat > "$T/sites.json" <<J
{"googleProperty":"sc-domain:example.ru","sites":["$H"],"dashboard":"$H/dashboard","names":{"$H":"Блог"}}
J
echo "<urlset><url><loc>https://$H/</loc></url><url><loc>https://$H/posts/a/</loc></url></urlset>" > "$T/www/$H/sitemap-0.xml"
UA='Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/143.0 Safari/537.36'
{
  echo "203.0.113.5 - - [$D:10:00:00 +0300] \"GET /posts/a/ HTTP/1.1\" 200 5120 \"-\" \"$UA\""
  echo "203.0.113.5 - - [$D:10:00:01 +0300] \"GET /_astro/a.css HTTP/1.1\" 200 900 \"-\" \"$UA\""
  echo "198.51.100.7 - - [$D:10:05:00 +0300] \"GET /posts/a/ HTTP/1.1\" 200 5120 \"-\" \"Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)\""
  echo "198.51.100.8 - - [$D:10:06:00 +0300] \"GET / HTTP/1.1\" 200 4000 \"-\" \"Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)\""
  echo "198.51.100.9 - - [$D:10:07:00 +0300] \"GET /.env HTTP/1.1\" 404 150 \"-\" \"curl/8.0\""
  echo "198.51.100.9 - - [$D:10:07:01 +0300] \"GET /wp-login.php HTTP/1.1\" 404 150 \"-\" \"curl/8.0\""
  echo "203.0.113.6 - - [$D:11:00:00 +0300] \"GET /posts/a/?utm_source=chatgpt.com HTTP/1.1\" 200 5120 \"https://chatgpt.com/\" \"$UA\""
} > "$T/logs/$H.access.log"
printf 'DASHBOARD_PASSWORD=proverka-sborshchika-2026\n' > "$T/ws/.env"
WORKSPACE="$T/ws" node tools/make-dashboard-key.mjs >/dev/null
export COLLECTOR_CONFIG="$T/sites.json" COLLECTOR_DATA="$T/data" COLLECTOR_LOGS="$T/logs" COLLECTOR_WWW="$T/www" COLLECTOR_ENV="$T/none" COLLECTOR_GSC_KEY="$T/none.json" COLLECTOR_DASH_KEY="$T/ws/.secrets/collector-dashboard.json" COLLECTOR_DASH_OUT="$T/out/index.html"
mkdir -p "$T/data/$H/google"
cat > "$T/data/$H/google/long.json" <<J
{"period":["$(date -v-30d +%F 2>/dev/null || date -d "30 days ago" +%F)","$(date +%F)"],"min":6,"rows":[{"query":"как выбрать сервис для приёма платежей на сайте","page":"/posts/a/","shows":40,"clicks":0,"position":8.2},{"query":"приём платежей","page":"/","shows":90,"clicks":3,"position":5}]}
J
mkdir -p "$T/data/$H/bing" "$T/data/$H/yandex"
cat > "$T/data/$H/bing/latest.json" <<J
{"date":"$(date +%F)","status":"подтверждён","queries":[{"date":"$(date +%F)","key":"сколько стоит приём платежей для небольшого магазина","impressions":3,"clicks":0,"position":4},{"date":"","key":"сколько стоит приём платежей для небольшого магазина","impressions":4,"clicks":1,"position":null}]}
J
cat > "$T/data/$H/yandex/latest.json" <<J
{"date":"$(date +%F)","status":"подтверждён","summary":{"searchable":2},"problems":[],"queries":[{"query":"можно ли принимать оплату на сайте без кассы","shows":5,"clicks":0,"position":7.1}]}
J
php collect.php logs >/dev/null
php collect.php dashboard >/dev/null
fail() { echo "✗ $1"; exit 1; }
S="$T/data/summary.txt"
test -s "$S" || fail "нет summary.txt"
test -s "$T/data/summary.json" || fail "нет summary.json"
grep -rq "GPTBot" "$T/data" || fail "робот нейросети не учтён"
grep -q "как выбрать сервис для приёма платежей на сайте (Google, /posts/a/)" "$S" || fail "длинный запрос не попал в сводку"
grep -q "7 / 1 / 4 — сколько стоит приём платежей для небольшого магазина (Bing)" "$S" || fail "Bing: даты одного запроса не сложены"
grep -q "можно ли принимать оплату на сайте без кассы (Яндекс)" "$S" || fail "длинный запрос Яндекса не попал в сводку"
if grep -q "— приём платежей (" "$S"; then fail "короткий запрос попал в длинные"; fi
grep -rq '"probes": *2' "$T/data" || fail "попытки взлома не посчитаны (ждали 2)"
# приватность: в данных нет IP, сырых строк и параметров запросов
if grep -rqE "203\.0\.113|198\.51\.100|utm_source|Macintosh" "$T/data" "$T/out"; then fail "в данных остались IP, параметры или подпись браузера"; fi
test -s "$T/out/index.html" || fail "дашборд не собран"
if grep -q "GPTBot\|posts/a\|как выбрать сервис" "$T/out/index.html"; then fail "дашборд не зашифрован"; fi
echo "✓ сборщик: журнал разобран, длинные запросы отобраны, сводка и зашифрованный дашборд собраны, личных данных в выводе нет"
