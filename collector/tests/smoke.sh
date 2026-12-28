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
# запросы со страницами: в сводку и на дашборд не идут, их читает tools/page-queries.mjs
cat > "$T/data/$H/google/page-queries.json" <<J
{"period":["2026-01-01","2026-01-28"],"rows":[{"query":"приём платежей","page":"/","shows":90,"clicks":3,"position":5},{"query":"как выбрать сервис для приёма платежей","page":"/posts/a/","shows":40,"clicks":0,"position":8.2},{"query":"редкий запрос","page":"/posts/b/","shows":2,"clicks":0,"position":70},{"query":"приём платежей","page":"/posts/a/","shows":6,"clicks":0,"position":22},{"query":"без места","page":"/","shows":9,"clicks":0,"position":null},null,{"query":"кассаE\u001b[31mкрасным\u202eназад","page":"/posts/a/","shows":7,"clicks":0,"position":3},{"query":"две страницы","page":"/posts/a/","shows":50,"clicks":0,"position":6},{"query":"две страницы","page":"/","shows":49,"clicks":20,"position":2}]}
J
php collect.php logs >/dev/null
php collect.php dashboard >/dev/null
fail() { echo "✗ $1"; exit 1; }
S="$T/data/summary.txt"
test -s "$S" || fail "нет summary.txt"
test -s "$T/data/summary.json" || fail "нет summary.json"
grep -rq "GPTBot" "$T/data" || fail "робот нейросети не учтён"
if grep -q "Длинные запросы\|как выбрать сервис\|приём платежей\|редкий запрос\|можно ли принимать" "$S" "$T/data/summary.json"; then fail "запросы попали в сводку: им там не место"; fi
# дашборд зашифрован, поэтому открытый текст страницы берём у той же функции, что его собирает
PLAIN="$(php -r 'foreach (["util","security","logs","google","yandex","bing","insights","summary","dashboard"] as $m) require "lib/$m.php"; boot(getcwd()); echo dashboardContent(readJson(Ctx::$data . "/summary.json"));')"
echo "$PLAIN" | grep -q "<h2>Сайты</h2>" || fail "открытый текст дашборда не собран"
if echo "$PLAIN" | grep -q "Длинные запросы\|как выбрать сервис\|приём платежей"; then fail "запросы попали на дашборд: им там не место"; fi
Q="$(node tools/page-queries.mjs --data "$T/data")"
echo "$Q" | grep -q "^/posts/a/  запросов 4, показов 103, кликов 0, среднее место 8" || fail "разбор запросов: страница не собрана"
echo "$Q" | grep -q "как выбрать сервис для приёма платежей  ← близко к верху, кликов нет" || fail "разбор запросов: запрос у верха без кликов не помечен"
if echo "$Q" | grep -q "приём платежей  ←"; then fail "разбор запросов: запрос с кликами помечен"; fi
echo "$Q" | grep -q "Один запрос — несколько страниц" || fail "разбор запросов: запрос на двух страницах не показан"
echo "$Q" | grep -q "пропущено негодных строк 2" || fail "разбор запросов: строка без места или пустая не отсеяна"
if echo "$Q" | grep -q "без места"; then fail "разбор запросов: строка без места попала в разбор"; fi
if echo "$Q" | grep -q "две страницы  ←"; then fail "разбор запросов: запрос с кликами на другой странице помечен «кликов нет»"; fi
if printf '%s' "$Q" | LC_ALL=C grep -q "$(printf '\033')"; then fail "разбор запросов: управляющий символ из запроса попал в вывод"; fi
if node tools/page-queries.mjs --data "$T/data" --min abc >/dev/null; then fail "разбор запросов: нечисловой порог принят"; fi
if node tools/page-queries.mjs --data "$T/data" --site net.example.ru >/dev/null; then fail "разбор запросов: несуществующий сайт не отвергнут"; fi
if echo "$Q" | grep -q "^/posts/b/"; then fail "разбор запросов: страница с двумя показами напечатана"; fi
grep -rq '"probes": *2' "$T/data" || fail "попытки взлома не посчитаны (ждали 2)"
# приватность: в данных нет IP, сырых строк и параметров запросов
if grep -rqE "203\.0\.113|198\.51\.100|utm_source|Macintosh" "$T/data" "$T/out"; then fail "в данных остались IP, параметры или подпись браузера"; fi
test -s "$T/out/index.html" || fail "дашборд не собран"
if grep -q "GPTBot\|posts/a\|как выбрать сервис" "$T/out/index.html"; then fail "дашборд не зашифрован"; fi
echo "✓ сборщик: журнал разобран, сводка и зашифрованный дашборд собраны, запросы разложены по страницам, личных данных в выводе нет"
