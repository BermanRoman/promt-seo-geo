<?php
// Google Search Console, только чтение: индексация адресов (URL Inspection), статистика запросов по дням, запросы со страницами.
// Ключ — сервисный аккаунт; сборщику хватает права «Ограниченный», область доступа webmasters.readonly.
// Ресурс sc-domain один на все поддомены, поэтому квота проверок (2000 адресов в сутки) общая на все сайты.
declare(strict_types=1);

function googleToken(): string
{
    static $tok = null;
    if ($tok !== null) return $tok;
    if (!is_file(Ctx::$gscKey)) throw new ApiError('нет ключа Search Console');
    $key = json_decode((string) file_get_contents(Ctx::$gscKey), true);
    $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $now = time();
    $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
        'iss' => $key['client_email'], 'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
        'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
    ]));
    if (!openssl_sign($unsigned, $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) throw new ApiError('ключ Search Console не подписывает запрос');
    [$code, $j] = http('POST', 'https://oauth2.googleapis.com/token', [], http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . $b64($sig),
    ]));
    if ($code !== 200 || empty($j['access_token'])) throw new ApiError("вход в Google не удался ($code)");
    return $tok = $j['access_token'];
}

function googleCall(string $method, string $url, ?array $body = null): array
{
    $h = ['Authorization: Bearer ' . googleToken()];
    if ($body !== null) $h[] = 'Content-Type: application/json';
    [$code, $j] = http($method, $url, $h, $body === null ? null : json_encode($body));
    if ($code !== 200) throw new ApiError("Google $code: " . ($j['error']['message'] ?? $j['raw'] ?? ''), $code);
    return $j;
}

// ранг адреса в очереди: новые, затем изменённые, затем не в индексе, затем самые давние из проиндексированных;
// null — этой ночью не проверять
function googleRank(?array $s, ?string $lastmod): ?string
{
    if (!$s || empty($s['checked'])) return '0';
    if ($s['checked'] >= today()) return null;
    if ($lastmod !== null && $lastmod > $s['checked']) return '1';
    if (($s['verdict'] ?? '') !== 'PASS') return '2' . $s['checked'];
    if ($s['checked'] <= daysAgo((int) (Ctx::$config['recheckDays'] ?? 7))) return '3' . $s['checked'];
    return null;
}

// Квота Google считается по тихоокеанским суткам и общая на все поддомены и на ручные проверки из скриптов сайтов.
// Расход записывается: повторный запуск в те же сутки не выходит за предел, запас в 200 проверок остаётся на ручные.
function googleBudget(?int $max): array
{
    $pt = (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    $q = readJson(Ctx::$data . '/google-quota.json', []);
    if (($q['date'] ?? '') !== $pt) $q = ['date' => $pt, 'used' => 0];
    $left = max(0, 1800 - $q['used']);
    return [min($max ?? (int) (Ctx::$config['googleNightly'] ?? 1800), $left), $q];
}

// Проверки сайта с потолком ("googleNightly" в siteOptions) распределяются по общей очереди: каждая $every-я — его.
// Блоком впереди остальных они не встают; когда общая очередь кончилась, идут подряд до потолка.
function googleMix(array $queue, array $own, int $every): array
{
    $out = []; $i = $j = 0; $a = count($queue); $b = count($own);
    while ($i < $a || $j < $b) {
        $out[] = $j < $b && ($i >= $a || (count($out) + 1) % $every === 0) ? $own[$j++] : $queue[$i++];
    }
    return $out;
}

// Проверка адресов одной общей очередью по всем сайтам: порядок «новые → изменённые → не в индексе → давние»
// соблюдается по ресурсу в целом, большой сайт не оставляет остальные без проверок.
function googleInspectAll(array $hosts, string $property, ?int $max): array
{
    [$budget, $quota] = googleBudget($max);
    $urls = []; $state = []; $queue = []; $own = []; $done = []; $errors = [];
    foreach ($hosts as $host) {
        $urls[$host] = siteUrls($host);
        $state[$host] = pruneState(readJson(Ctx::$data . "/$host/google/urls.json", []), $urls[$host]);
        $done[$host] = 0;
        foreach ($urls[$host] as $url => $lastmod) {
            $rank = googleRank($state[$host][pathOf($url)] ?? null, $lastmod);
            if ($rank === null) continue;
            if (siteOpt($host, 'googleNightly') === null) $queue[] = [$rank, $host, $url];
            else $own[$host][] = [$rank, $host, $url];
        }
    }
    $byRank = fn($a, $b) => strcmp($a[0], $b[0]);
    usort($queue, $byRank);
    $waiting = count($queue);
    foreach ($own as $host => $items) {
        usort($items, $byRank);
        $cap = (int) siteOpt($host, 'googleNightly');
        $waiting += min(count($items), max(0, $cap - ($quota['hosts'][$host] ?? 0)));
        // шаг — из обычного числа проверок за ночь: при потолке 40 и 360 проверках сайту достаётся каждая девятая
        $queue = googleMix($queue, $items, max(2, intdiv((int) (Ctx::$config['googleTypical'] ?? 360), $cap)));
    }
    // отсчёт времени — после чтения карт: медленная сетевая карта не укорачивает проверки
    $deadline = microtime(true) + (int) (Ctx::$config['googleMinutes'] ?? 40) * 60;
    $stopped = null; $fails = 0; $ownFails = []; $siteErrors = []; $n = 0;
    foreach ($queue as [$rank, $host, $url]) {
        if ($budget <= 0) { $stopped = 'квота на ночь исчерпана'; break; }
        if (microtime(true) > $deadline) { $stopped = 'вышло время'; break; }
        // свой потолок сайта — на квотные сутки; сайт, отключённый из-за своих сбоев, до конца ночи пропускается
        $cap = siteOpt($host, 'googleNightly');
        if ($cap !== null && (isset($siteErrors[$host]) || ($quota['hosts'][$host] ?? 0) >= $cap)) continue;
        try {
            $r = googleCall('POST', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
                ['inspectionUrl' => $url, 'siteUrl' => $property, 'languageCode' => 'ru']);
        } catch (ApiError $e) {
            // квота общая: дальше этой ночью не идём
            if ($e->getCode() === 429) { $stopped = $e->getMessage(); $errors[] = $stopped; break; }
            // сбои сайта с потолком считаются отдельно и отключают только его
            if ($cap !== null) {
                $ownFails[$host] = ($ownFails[$host] ?? 0) + 1;
                if ($e->getCode() === 403 || $ownFails[$host] >= 3) $siteErrors[$host] = $e->getMessage();
                continue;
            }
            // отказ в доступе или три сбоя подряд — дальше этой ночью не идём
            if ($e->getCode() === 403 || ++$fails >= 3) { $stopped = $e->getMessage(); $errors[] = $stopped; break; }
            continue;
        }
        if ($cap === null) $fails = 0; else $ownFails[$host] = 0;
        $budget--; $quota['used']++; $done[$host]++; $n++;
        if ($cap !== null) $quota['hosts'][$host] = ($quota['hosts'][$host] ?? 0) + 1;
        $x = $r['inspectionResult']['indexStatusResult'] ?? [];
        $p = pathOf($url);
        $old = $state[$host][$p] ?? null;
        $new = [
            'checked' => today(),
            'verdict' => $x['verdict'] ?? '—',
            'coverage' => $x['coverageState'] ?? '',
            'crawled' => substr($x['lastCrawlTime'] ?? '', 0, 10),
            'canonicalOk' => empty($x['googleCanonical']) || $x['googleCanonical'] === $url,
            'robots' => $x['robotsTxtState'] ?? '',
            'fetch' => $x['pageFetchState'] ?? '',
            'lastmod' => $urls[$host][$url],
        ];
        if ($old && !empty($old['checked']) && ($old['verdict'] ?? '') !== $new['verdict']) {
            change($host, 'google', $p, $new['verdict'] === 'PASS' ? 'вошла в индекс' : "выпала из индекса: {$new['coverage']}");
        }
        $state[$host][$p] = $new;
        if ($n % 25 === 0) {
            writeJson(Ctx::$data . "/$host/google/urls.json", $state[$host]);
            writeJson(Ctx::$data . '/google-quota.json', $quota);
        }
    }
    writeJson(Ctx::$data . '/google-quota.json', $quota);
    foreach ($hosts as $host) {
        ksort($state[$host]);
        writeJson(Ctx::$data . "/$host/google/urls.json", $state[$host]);
        // срез на сегодня в историю
        $cov = []; $indexed = 0; $checked = 0;
        foreach ($state[$host] as $s) {
            if (empty($s['checked'])) continue;
            $checked++;
            if ($s['verdict'] === 'PASS') $indexed++;
            $k = $s['coverage'] ?: $s['verdict'];
            $cov[$k] = ($cov[$k] ?? 0) + 1;
        }
        arsort($cov);
        $hist = readJson(Ctx::$data . "/$host/google/history.json", []);
        $hist[today()] = ['urls' => count($urls[$host]), 'checked' => $checked, 'indexed' => $indexed, 'coverage' => $cov];
        writeJson(Ctx::$data . "/$host/google/history.json", $hist);
    }
    return [$done, $stopped, $errors, max(0, $waiting - $n), $siteErrors];
}

// строки статистики поиска по одному сайту (страницы этого хоста внутри общего ресурса)
function googleAnalytics(string $host, string $property, string $from, string $to, array $dims, int $limit, array $more = []): array
{
    return googleCall('POST', 'https://searchconsole.googleapis.com/webmasters/v3/sites/' . rawurlencode($property) . '/searchAnalytics/query', [
        'startDate' => $from, 'endDate' => $to, 'dimensions' => $dims, 'rowLimit' => $limit,
        'dimensionFilterGroups' => [['filters' => [['dimension' => 'page', 'operator' => 'contains', 'expression' => "//$host/"], ...$more]]],
    ])['rows'] ?? [];
}

// Запросы за 28 дней вместе со страницей, которая по ним показывалась: один запрос к Google на сайт за ночь.
// Строка — пара «запрос и страница» со своими цифрами; один запрос может стоять у нескольких страниц.
// Длина запроса не ограничена: отбор по числу слов прятал главное. В сводку и на дашборд это не выводится,
// файл — материал для доработки страниц (tools/page-queries.mjs). Google отдаёт строки по убыванию кликов:
// при упоре в предел выдачи первыми теряются запросы без кликов.
function googlePageQueries(string $host, string $property): int
{
    $from = daysAgo(30); $to = daysAgo(3); $out = [];
    $rows = googleAnalytics($host, $property, $from, $to, ['query', 'page'], 25000);
    if (count($rows) >= 25000) say("Google $host: запросов больше предела выдачи, список неполный: потеряны запросы без кликов");
    foreach ($rows as $r) {
        $out[] = ['query' => $r['keys'][0], 'page' => pathOf($r['keys'][1]), 'shows' => $r['impressions'], 'clicks' => $r['clicks'], 'position' => round($r['position'], 1)];
    }
    usort($out, fn($a, $b) => [$b['shows'], $a['query'], $a['page']] <=> [$a['shows'], $b['query'], $b['page']]);
    // пустой ответ не затирает прошлый срез: период в файле показывает, за какие дни данные
    $file = Ctx::$data . "/$host/google/page-queries.json";
    if (!$out && (readJson($file, [])['rows'] ?? [])) { say("Google $host: запросов не отдал, прежний файл оставлен"); return 0; }
    writeJson($file, ['period' => [$from, $to], 'rows' => $out]);
    // файл прежней версии (только запросы от шести слов) больше не читается
    @unlink(Ctx::$data . "/$host/google/long.json");
    return count($out);
}

// Статистика запросов дозаписью: новые дни и перепроверка последних десяти (данные Google отстают на 2–3 дня).
// Один запрос даёт итоги по дням; запросы и страницы берутся только за дни, где были показы.
function googleQueries(string $host, string $property): int
{
    $dir = Ctx::$data . "/$host/google";
    $totals = readJson("$dir/totals.json", []);
    $end = daysAgo(3);
    // последние 10 дней перезапрашиваются каждую ночь: день, который Google ещё не закрыл, сначала приходит пустым
    $start = $totals ? min(date('Y-m-d', strtotime(max(array_keys($totals))) + 86400), daysAgo(12)) : daysAgo(30);
    if ($start > $end) return 0;
    $q = fn(string $from, string $to, array $dims, int $limit) => googleAnalytics($host, $property, $from, $to, $dims, $limit);
    $byDay = [];
    foreach ($q($start, $end, ['date'], 1000) as $r) $byDay[$r['keys'][0]] = $r;
    $n = 0;
    for ($d = $start; $d <= $end; $d = date('Y-m-d', strtotime($d) + 86400)) {
        $r = $byDay[$d] ?? null;
        $totals[$d] = ['clicks' => $r['clicks'] ?? 0, 'impressions' => $r['impressions'] ?? 0, 'position' => isset($r['position']) ? round($r['position'], 1) : null];
        if (!$r || !$r['impressions']) continue;
        $row = fn(array $x) => ['key' => $x['keys'][0], 'clicks' => $x['clicks'], 'impressions' => $x['impressions'], 'position' => round($x['position'], 1)];
        writeJson("$dir/days/$d.json", [
            'date' => $d,
            'queries' => array_map($row, $q($d, $d, ['query'], 1000)),
            'pages' => array_map(fn($x) => ['key' => pathOf($x['keys'][0])] + $row($x), $q($d, $d, ['page'], 1000)),
        ]);
        $n++;
    }
    ksort($totals);
    writeJson("$dir/totals.json", $totals);
    return $n;
}

function collectGoogle(?string $only, ?int $max): void
{
    // сайты с "googleNightly": 0 не опрашиваются вовсе: ни проверка адресов, ни запросы
    $hosts = array_values(array_filter(sites($only), fn($h) => !googleOff($h)));
    if (!$hosts) { say('Google: эти сайты не опрашиваются'); return; }
    $property = Ctx::$config['googleProperty'];
    try {
        $sites = googleCall('GET', 'https://www.googleapis.com/webmasters/v3/sites')['siteEntry'] ?? [];
        $me = array_values(array_filter($sites, fn($s) => $s['siteUrl'] === $property))[0] ?? null;
        if (!$me) throw new ApiError("сервисный аккаунт не добавлен в Search Console (ресурс $property)");
    } catch (ApiError $e) {
        say('Google: ' . $e->getMessage());
        health('google', $e->getMessage());
        healthFeeds('google', $e->getMessage());
        return;
    }
    [$done, $stopped, $errors, $left, $siteErrors] = googleInspectAll($hosts, $property, $max);
    // ошибка скрытого сайта с выгрузкой остаётся за ним и в общее здоровье источника не попадает
    $byHost = [];
    $fail = function (string $host, string $message) use (&$errors, &$byHost): void {
        $byHost[$host][] = $message;
        if (!quietSite($host)) $errors[] = "$host: $message";
    };
    foreach ($siteErrors as $host => $message) $fail($host, $message);
    $cut = null; $read = [];
    foreach ($hosts as $host) {
        try {
            $days = googleQueries($host, $property);
            $read[$host] = true;
            say("Google $host: проверено адресов {$done[$host]}, обновлено дней статистики $days");
        } catch (ApiError $e) {
            say("Google $host: " . $e->getMessage());
            $fail($host, $e->getMessage());
            if ($e->getCode() === 429 || ($e->getCode() === 403 && !quietSite($host))) { $cut = $e->getMessage(); break; }
        }
    }
    // запросы со страницами — отдельным кругом: их сбой не оставляет другие сайты без статистики дней
    foreach ($hosts as $host) {
        try {
            say("Google $host: запросов со страницами " . googlePageQueries($host, $property));
        } catch (ApiError $e) {
            say("Google $host, запросы со страницами: " . $e->getMessage());
            $fail($host, 'запросы со страницами: ' . $e->getMessage());
            if ($e->getCode() === 429 || ($e->getCode() === 403 && !quietSite($host))) break;
        }
    }
    if ($stopped) say("Google: проверка адресов остановлена — $stopped; в очереди осталось $left");
    foreach ($hosts as $host) {
        if (!feedOn($host)) continue;
        // до сайта не дошли из-за общей остановки — это тоже не успех
        $missed = $cut !== null && !isset($read[$host]) ? [$cut] : [];
        $all = array_merge($byHost[$host] ?? [], $missed);
        healthHost('google', $host, $all ? implode('; ', $all) : null);
    }
    health('google', $errors ? implode('; ', $errors) : null, ['permission' => $me['permissionLevel'] ?? '', 'note' => $stopped ? "$stopped; в очереди осталось $left" : null]);
}
