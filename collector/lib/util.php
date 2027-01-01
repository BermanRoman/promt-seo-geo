<?php
// Общие функции сборщика: пути, файлы, HTTP, журнал прогона, список адресов сайта.
declare(strict_types=1);


final class Ctx
{
    public static string $home;
    public static string $data;
    public static string $logs;
    public static string $www;
    public static string $envFile;
    public static string $gscKey;
    public static array $config;
    public static array $changes = [];
    public static array $health = [];
    public static array $hide = [];
    public static float $started;
}

function boot(string $home): void
{
    $userHome = getenv('HOME') ?: dirname($home);
    Ctx::$home = $home;
    Ctx::$data = getenv('COLLECTOR_DATA') ?: "$home/data";
    Ctx::$envFile = getenv('COLLECTOR_ENV') ?: "$home/secrets/env";
    Ctx::$gscKey = getenv('COLLECTOR_GSC_KEY') ?: "$home/secrets/gsc.json";
    $configFile = getenv('COLLECTOR_CONFIG') ?: "$home/sites.json";
    if (!is_file($configFile)) throw new RuntimeException('нет sites.json — скопируйте sites.example.json и впишите свои сайты');
    Ctx::$config = json_decode((string) file_get_contents($configFile), true, 16, JSON_THROW_ON_ERROR);
    $tz = (string) (Ctx::$config['timezone'] ?? 'Europe/Moscow');
    if (!in_array($tz, timezone_identifiers_list(), true)) throw new RuntimeException("неизвестный часовой пояс в sites.json: $tz");
    date_default_timezone_set($tz);
    $dash = Ctx::$config['dashboard'] ?? '';
    // без подпапки страница дашборда легла бы на место главной страницы сайта
    if ($dash !== '' && (!is_string($dash) || !preg_match('~^[A-Za-z0-9.-]+/[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$~', $dash) || str_contains($dash, '..'))) throw new RuntimeException('dashboard в sites.json — в виде сайт/папка, например blog.example.ru/dashboard');
    if (isset(Ctx::$config['logPattern']) && !str_contains((string) Ctx::$config['logPattern'], '{host}')) throw new RuntimeException('в logPattern нет {host}: все сайты читали бы один журнал');
    // имя сайта идёт в пути файлов (data/<сайт>/, feed/<сайт>.json): только имя хоста строчными, без схемы, слэшей и «..»
    $sites = Ctx::$config['sites'] ?? null;
    if (!is_array($sites)) throw new RuntimeException('sites в sites.json — список имён сайтов');
    foreach ($sites as $s) {
        if (!is_string($s) || !preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D', $s) || str_contains($s, '..')) {
            throw new RuntimeException('имя сайта в sites.json — как blog.example.ru: строчные латинские буквы, цифры, точка и дефис, без https:// и слэшей');
        }
    }
    $opts = Ctx::$config['siteOptions'] ?? [];
    if (!is_array($opts)) throw new RuntimeException('siteOptions в sites.json — объект вида {"сайт": {признак: значение}}');
    foreach ($opts as $s => $o) {
        if (!is_array($o) || !in_array($s, $sites, true)) throw new RuntimeException('siteOptions в sites.json: запись «' . preg_replace('/[^a-z0-9.-]/', '?', mb_substr((string) $s, 0, 60)) . '» — не объект или такого сайта нет в sites');
    }
    foreach ($opts as $s => $o) {
        // строка "false" или null не выключили бы пробу, а владелец считал бы её выключенной
        if (array_key_exists('probe', $o) && !is_bool($o['probe'])) throw new RuntimeException("siteOptions $s: probe — только true или false без кавычек");
        if (!array_key_exists('probeSkip', $o)) continue;
        $skip = $o['probeSkip'];
        if (!is_array($skip) || !array_is_list($skip) || array_filter($skip, fn($x) => !is_string($x) || !in_array($x, array_column(AGENTS, 0), true))) {
            throw new RuntimeException("siteOptions $s: probeSkip — список подписей роботов из таблицы AGENTS (lib/logs.php), например [\"Bytespider\"]");
        }
    }
    if (isset(Ctx::$config['extraRanges'])) checkExtraRanges(Ctx::$config['extraRanges']);
    // папки журналов и сайтов у хостингов разные: logsDir и wwwDir в sites.json — от домашней папки или полным путём
    $dir = fn(string $key, string $default) => ($v = (string) (Ctx::$config[$key] ?? $default)) !== '' && $v[0] === '/' ? $v : "$userHome/$v";
    Ctx::$logs = getenv('COLLECTOR_LOGS') ?: $dir('logsDir', 'logs');
    Ctx::$www = getenv('COLLECTOR_WWW') ?: $dir('wwwDir', 'www');
    Ctx::$started = microtime(true);
    if (!is_dir(Ctx::$data)) mkdir(Ctx::$data, 0700, true);
    // битый файл здоровья не должен останавливать весь сбор: откладываем его и начинаем заново
    $file = Ctx::$data . '/health.json';
    try {
        $h = readJson($file, []);
        if (!is_array($h)) throw new RuntimeException('в health.json не объект');
        Ctx::$health = $h;
    } catch (Throwable $e) {
        $bad = $file . '.bad-' . date('Ymd-His');
        @rename($file, $bad);
        Ctx::$health = [];
        say('health.json не читается — отложен как ' . basename($bad) . ', здоровье начато заново');
    }
}

function today(): string { return date('Y-m-d'); }
function daysAgo(int $n): string { return date('Y-m-d', time() - $n * 86400); }
function elapsed(): float { return microtime(true) - Ctx::$started; }

function readJson(string $file, mixed $default = null): mixed
{
    if (!is_file($file)) return $default;
    $text = (string) file_get_contents($file);
    $v = json_decode($text, true);
    // битый файл — не «данных нет»: иначе следующая запись затёрла бы накопленную историю
    if ($v === null && trim($text) !== 'null') throw new RuntimeException('не читается ' . basename(dirname($file)) . '/' . basename($file));
    return $v ?? $default;
}

// запись через временный файл: оборванный прогон не оставляет половину JSON
function writeJson(string $file, mixed $value): void
{
    // битые байты в строке (parse_url портит кириллицу в адресе) заменяются знаком подстановки; любая другая ошибка — исключение, а не пустой файл
    writeFileAtomic($file, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
}

function writeFileAtomic(string $file, string $body, int $mode = 0600): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $tmp = $file . '.tmp' . getmypid();
    if (file_put_contents($tmp, $body) !== strlen($body)) { @unlink($tmp); throw new RuntimeException('не записывается ' . basename($file) . ' (место на диске?)'); }
    chmod($tmp, $mode);
    if (!@rename($tmp, $file)) { @unlink($tmp); throw new RuntimeException('не записывается ' . basename($file) . ' (нет прав или на месте файла папка)'); }
}

function say(string $line): void
{
    echo date('Y-m-d H:i:s') . ' ' . $line . "\n";
}

// ключи из файла вида ИМЯ=значение; значения никуда не печатаются
function secret(string $name): ?string
{
    static $env = null;
    if ($env === null) {
        $env = [];
        if (is_file(Ctx::$envFile)) {
            foreach (file(Ctx::$envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) $env[$m[1]] = trim($m[2], " \t\"'");
            }
        }
    }
    if (($env[$name] ?? '') === '') return null;
    Ctx::$hide[$name] = $env[$name];
    return $env[$name];
}

final class ApiError extends RuntimeException
{
    public function __construct(string $message, int $code = 0)
    {
        parent::__construct(redact($message), $code);
    }
}

// значения ключей и идентификаторов вычищаются из любого текста ошибки
function redact(string $text): string
{
    foreach (Ctx::$hide as $v) if ($v !== '') $text = str_replace($v, '***', $text);
    return (string) preg_replace('~(apikey|access_token|oauth_token)=[^&\s"]+~i', '$1=***', $text);
}

// Состояние адресов обрезается по карте сайта, только если карта прочиталась правдоподобно:
// при сбое чтения или резком сокращении списка прежние проверки сохраняются.
function pruneState(array $state, array $urls): array
{
    $paths = array_flip(array_map('pathOf', array_keys($urls)));
    $kept = array_intersect_key($state, $paths);
    return count($state) > 4 && count($kept) < count($state) / 2 ? $state : $kept;
}

// HTTP-запрос. В текст ошибки адрес не попадает: в адресе Bing лежит ключ.
// Возвращает [код ответа, разобранный JSON или ['raw' => начало текста]].
function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 60): array
{
    for ($try = 1; ; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'index-collector/1.0',
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $text = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_errno($ch) ? curl_error($ch) : null;
        // один повтор при обрыве связи или сбое сервера; ответы 4xx не повторяются
        if (($err !== null || $code >= 500) && $try < 2) { sleep(5); continue; }
        if ($err !== null) throw new ApiError('сервис не отвечает: ' . preg_replace('~https?://\S+~', '', $err));
        $json = $text === '' || $text === false ? [] : json_decode((string) $text, true);
        if (!is_array($json)) $json = ['raw' => mb_substr((string) $text, 0, 200)];
        return [$code, $json];
    }
}

// особые признаки сайта из sites.json → siteOptions
function siteOpt(string $host, string $key, mixed $default = null): mixed
{
    return Ctx::$config['siteOptions'][$host][$key] ?? $default;
}

// выгрузка для чужой панели включается только значением true: строки "true" и "false", единица и прочее её не включают
function feedOn(string $host): bool
{
    return siteOpt($host, 'feed') === true;
}

// Адреса сайта из sitemap: [адрес => lastmod или null]. На хостинге — с диска, без HTTP;
// при локальной проверке (папки сайта нет) — с живого сайта. "sitemap": "remote" — всегда с живого сайта.
function siteUrls(string $host): array
{
    if (siteOpt($host, 'sitemap') === 'remote') return remoteSiteUrls($host);
    $dir = Ctx::$www . "/$host";
    $load = function (string $name) use ($dir, $host): ?string {
        if (is_dir($dir)) return is_file("$dir/$name") ? (string) file_get_contents("$dir/$name") : null;
        [$code, $j] = httpText("https://$host/$name");
        return $code === 200 ? $j : null;
    };
    $files = [];
    $index = $load('sitemap-index.xml');
    if ($index !== null && preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', $index, $m)) {
        foreach ($m[1] as $loc) $files[] = basename((string) parse_url($loc, PHP_URL_PATH));
    }
    if (!$files) $files = ['sitemap-0.xml', 'sitemap.xml'];
    $urls = [];
    foreach (array_unique($files) as $f) {
        $xml = $load($f);
        if ($xml === null) continue;
        $urls = sitemapEntries($xml, $host) + $urls;
    }
    if (!$urls) $urls["https://$host/"] = null;   // сайта без карты проверяем только главную
    ksort($urls);
    return $urls;
}

// адреса одной карты; чужие хосты отбрасываются
function sitemapEntries(string $xml, string $host): array
{
    $urls = [];
    if (!preg_match_all('~<url>(.*?)</url>~s', $xml, $m)) return $urls;
    foreach ($m[1] as $u) {
        if (!preg_match('~<loc>\s*([^<\s]+)\s*</loc>~', $u, $l)) continue;
        $loc = html_entity_decode($l[1], ENT_XML1);
        if (!str_starts_with($loc, "https://$host/")) continue;
        $urls[$loc] = preg_match('~<lastmod>\s*([^<\s]+)\s*</lastmod>~', $u, $lm) ? substr($lm[1], 0, 10) : null;
    }
    return $urls;
}

const SITEMAP_SECONDS = 20;
const SITEMAP_BYTES = 5 * 1024 * 1024;
const SITEMAP_CHILDREN = 5;

// Ответ чужого сервера: не дольше отведённого и не больше предела, читается потоком и обрывается. Иначе — код 0.
function httpLimited(string $url, float $seconds, int $limit): array
{
    if ($seconds <= 0) return [0, ''];
    $text = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_TIMEOUT_MS => max(1, (int) ($seconds * 1000)), CURLOPT_USERAGENT => 'index-collector/1.0',
        CURLOPT_WRITEFUNCTION => function ($ch, string $part) use (&$text, $limit): int {
            if (strlen($text) + strlen($part) > $limit) return 0;   // обрыв
            $text .= $part;
            return strlen($part);
        }]);
    $ok = curl_exec($ch);
    return $ok === false ? [0, ''] : [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $text];
}

// Сайт на другом сервере: карта только по HTTPS с него самого, с индексом карт; папка www на хостинге не читается.
// Прочитанный целиком список запоминается: пустая, недоступная или неполная карта не сбрасывает счёт адресов.
// Пока удачного чтения не было, проверяется то, что прочиталось, или одна главная.
function remoteSiteUrls(string $host): array
{
    static $memo = [];
    if (isset($memo[$host])) return $memo[$host];
    $urls = []; $complete = true; $fetched = 0;
    $until = microtime(true) + SITEMAP_SECONDS;   // общий срок на все карты сайта
    $get = function (string $path) use ($host, $until): ?string {
        [$code, $text] = httpLimited("https://$host$path", $until - microtime(true), SITEMAP_BYTES);
        return $code === 200 && preg_match('~<(sitemapindex|urlset)\b~', $text) ? $text : null;
    };
    $walk = function (string $xml, int $depth) use (&$walk, &$urls, &$complete, &$fetched, $get, $host): void {
        if (!str_contains($xml, '<sitemapindex')) { $urls += sitemapEntries($xml, $host); return; }
        preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', $xml, $m);
        foreach ($m[1] as $loc) {
            $loc = html_entity_decode($loc, ENT_XML1);
            if (!str_starts_with($loc, "https://$host/")) continue;
            $child = $depth < 2 && $fetched++ < SITEMAP_CHILDREN ? $get(substr($loc, strlen("https://$host"))) : null;
            if ($child === null) $complete = false;
            else $walk($child, $depth + 1);
        }
    };
    $root = $get('/sitemap-index.xml') ?? $get('/sitemap.xml');
    if ($root === null) $complete = false;
    else $walk($root, 0);

    $file = Ctx::$data . "/$host/sitemap.json";
    if ($complete && $urls) {
        ksort($urls);
        writeJson($file, ['read' => today(), 'urls' => $urls]);
    } else {
        // битый сохранённый список не роняет сбор и сводку остальных сайтов
        try { $last = readJson($file, []); }
        catch (RuntimeException $e) { say("карта $host: сохранённый список не читается"); $last = []; }
        if (!is_array($last) || !is_array($last['urls'] ?? null)) $last = [];
        say("карта $host: " . ($root === null ? 'недоступна' : ($complete ? 'пустая' : 'прочиталась не вся'))
            . (!empty($last['urls']) ? ', взят список от ' . ($last['read'] ?? '?') : ''));
        if (!empty($last['urls'])) $urls = $last['urls'];
        if (!$urls) $urls["https://$host/"] = null;
        ksort($urls);
    }
    return $memo[$host] = $urls;
}

function httpText(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'index-collector/1.0']);
    $text = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, (string) $text];
}

function pathOf(string $url): string
{
    return (string) (parse_url($url, PHP_URL_PATH) ?: '/');
}

// событие для changes: что изменилось с прошлого сбора
function change(string $host, string $source, string $path, string $what): void
{
    Ctx::$changes[] = ['site' => $host, 'source' => $source, 'path' => $path, 'what' => $what];
}

// здоровье источника: дата последнего успеха и текст последней ошибки
function health(string $source, ?string $error, array $extra = []): void
{
    $h = Ctx::$health[$source] ?? [];
    $h['at'] = date('c');
    if ($error === null) { $h['ok'] = true; $h['lastOk'] = date('c'); $h['error'] = null; }
    else { $h['ok'] = false; $h['error'] = healthText($error); }
    Ctx::$health[$source] = $extra + $h;
    healthSave($source);
}

// текст ошибки — одной строкой: блок «Здоровье» в summary.txt заканчивается пустой строкой
function healthText(string $error): string
{
    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $error)), 0, 300);
}

// Пишется только свой источник: идущий ночной сбор не затирает запись, которую тем временем сделал ручной запуск
function healthSave(string $source): void
{
    $file = Ctx::$data . '/health.json';
    $disk = Ctx::$health;
    try { $d = readJson($file, []); if (is_array($d)) $disk = $d; } catch (Throwable) {}
    $disk[$source] = Ctx::$health[$source];
    Ctx::$health = $disk;
    writeJson($file, $disk);
}

// Скрытый на дашборде сайт с выгрузкой ("feed") — чужой: его сбои не показываются владельцу как сбой источника
function quietSite(string $host): bool
{
    return feedOn($host) && in_array($host, Ctx::$config['dashboardHide'] ?? [], true);
}

// "googleNightly": 0 — сайт в Google не опрашивается
function googleOff(string $host): bool
{
    $cap = siteOpt($host, 'googleNightly');
    return $cap !== null && $cap <= 0;
}

// Здоровье источника по одному сайту с выгрузкой — health.json → <источник>.hosts.<хост>; общие поля источника не меняются
function healthHost(string $source, string $host, ?string $error): void
{
    $h = Ctx::$health[$source]['hosts'][$host] ?? [];
    $h['at'] = date('c');
    $h['ok'] = $error === null;
    if ($error === null) $h['lastOk'] = date('c');
    $h['error'] = $error === null ? null : healthText($error);
    Ctx::$health[$source]['hosts'][$host] = $h;
    healthSave($source);
}

// общий сбой источника — сбой и для каждого сайта с выгрузкой, который по нему опрашивается
function healthFeeds(string $source, string $error): void
{
    if (!in_array($source, ['google', 'yandex', 'bing'], true)) return;
    foreach (Ctx::$config['sites'] as $host) {
        if (feedOn($host) && !($source === 'google' && googleOff($host))) healthHost($source, $host, $error);
    }
}

function sites(?string $only): array
{
    $all = Ctx::$config['sites'];
    if ($only === null) return $all;
    if (!in_array($only, $all, true)) throw new RuntimeException("сайта $only нет в sites.json");
    return [$only];
}
