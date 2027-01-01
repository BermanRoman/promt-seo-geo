<?php
// Отдаёт чужой панели готовую сводку индексации одного сайта. Лежит рядом с дашбордом, данные и токен — вне www.
// Только GET с заголовком X-Feed-Token; всё остальное — 404 с тем же телом, что у несуществующего адреса сайта.
// ~/collector/secrets/feed.env: строки FEED_TOKEN=… и FEED_HOST=<сайт из sites.json с "feed": true>. Один токен — один сайт.
// Написано под PHP 5.3 и новее: веб-PHP домена бывает старше того, что запускает cron, и на strict_types и типах падает с показом пути.
// Не использовать: declare(strict_types), типы скаляров, ??, intdiv, dirname с уровнем, hash_equals без запасного варианта.

ini_set('display_errors', '0');
header_remove('X-Powered-By');

define('PER_MINUTE', 10);

function status($code)
{
    if (function_exists('http_response_code')) { http_response_code($code); return; }
    $names = array(404 => 'Not Found', 429 => 'Too Many Requests');
    $proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
    header($proto . ' ' . $code . ' ' . $names[$code], true, $code);
}

function same($a, $b)   // сравнение без утечки по времени
{
    if (function_exists('hash_equals')) return hash_equals($a, $b);
    if (strlen($a) !== strlen($b)) return false;
    $diff = 0;
    for ($i = 0; $i < strlen($a); $i++) $diff |= ord($a[$i]) ^ ord($b[$i]);
    return $diff === 0;
}

function privateHeaders()
{
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
}

// 404 — как у несуществующего адреса: страница ошибки сайта (ErrorDocument /404.html) уровнем выше, без своих заголовков.
function refuse($code = 404)
{
    status($code);
    if ($code !== 404) { privateHeaders(); exit; }
    $page = dirname(dirname(__FILE__)) . '/404.html';   // путь не из запроса
    if (is_file($page)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($page);
    }
    exit;
}

function tooMany()
{
    header('Retry-After: 60');
    refuse(429);
}

if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') refuse();
// ~/collector ищется вверх от папки скрипта: wwwDir и папка дашборда бывают вложенными. Путь не из запроса.
$base = getenv('COLLECTOR_HOME');
if (!$base) {
    $up = dirname(__FILE__);
    for ($i = 0; $i < 8 && !$base; $i++) {
        $up = dirname($up);
        if (is_file($up . '/collector/secrets/feed.env')) $base = $up . '/collector';
    }
    if (!$base) refuse();
}

$secret = @file_get_contents("$base/secrets/feed.env");
if (!is_string($secret) || !preg_match('/^FEED_TOKEN=([A-Za-z0-9_-]{32,256})\s*$/m', $secret, $m)) refuse();
$given = isset($_SERVER['HTTP_X_FEED_TOKEN']) ? $_SERVER['HTTP_X_FEED_TOKEN'] : '';
if (!is_string($given) || !same($m[1], $given)) refuse();
// имя сайта — из файла ключей, из запроса оно не берётся
if (!preg_match('/^FEED_HOST=([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)\s*$/m', $secret, $hm) || strpos($hm[1], '..') !== false) refuse();

// Предел частоты — только для верного токена: чужие запросы ничего не пишут и не могут закрыть отдачу панели.
$counter = @fopen("$base/feed/.rate", 'c+');
if (!$counter || !flock($counter, LOCK_EX)) tooMany();   // счётчик не работает — отказ, а не пропуск
$minute = (int) floor(time() / 60);
$parts = explode(' ', (string) stream_get_contents($counter));
$used = (int) $parts[0] === $minute ? (isset($parts[1]) ? (int) $parts[1] : 0) : 0;
if ($used >= PER_MINUTE) tooMany();
$line = "$minute " . ($used + 1);
if (!ftruncate($counter, 0) || !rewind($counter) || @fwrite($counter, $line) !== strlen($line) || !fflush($counter)) tooMany();
fclose($counter);

$body = @file_get_contents("$base/feed/" . $hm[1] . '.json');
if (!is_string($body) || $body === '') refuse();
privateHeaders();
header('Content-Type: application/json; charset=utf-8');
echo $body;
