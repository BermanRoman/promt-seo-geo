<?php
// Bing Webmaster, только чтение: GetUserSites, GetFeeds, GetCrawlStats, GetQueryStats, GetPageStats, GetUrlInfo.
// Bing отвечает ThrottleHost примерно после 10 частых запросов, поэтому: один поток, пауза перед каждым запросом,
// при отказе — повтор с нарастающей задержкой, после трёх отказов подряд сбор Bing на эту ночь прекращается.
// Адреса проверяются по кругу: недобранное переносится на следующую ночь.
declare(strict_types=1);

final class BingStop extends RuntimeException {}

function bingCall(string $name, array $params = []): mixed
{
    static $last = 0.0;
    $key = secret('BING_WEBMASTER_KEY');
    if ($key === null) throw new ApiError('нет ключа Bing Webmaster');
    $pause = (float) (Ctx::$config['bingPause'] ?? 2);
    $waits = [30, 60, 120];
    for ($try = 0; ; $try++) {
        $gap = $pause - (microtime(true) - $last);
        if ($gap > 0) usleep((int) ($gap * 1e6));
        [$code, $j] = http('GET', "https://ssl.bing.com/webmaster/api.svc/json/$name?" . http_build_query(['apikey' => $key] + $params), [], null, 90);
        $last = microtime(true);
        $msg = (string) ($j['Message'] ?? $j['raw'] ?? '');
        if ($code === 200 && !array_key_exists('ErrorCode', $j)) return array_key_exists('d', $j) ? ($j['d'] ?? []) : $j;
        if (stripos($msg, 'throttle') !== false || $code === 429) {
            if ($try >= count($waits)) throw new BingStop('Bing ограничил частоту запросов, сбор перенесён на следующую ночь');
            sleep($waits[$try]);
            continue;
        }
        throw new ApiError("Bing $name $code: " . mb_substr($msg, 0, 120), $code);   // ключ в текст ошибки не попадает
    }
}

function bingDate(?string $v): string
{
    return preg_match('~/Date\((-?\d+)~', (string) $v, $m) && (int) $m[1] > 0 ? gmdate('Y-m-d', intdiv((int) $m[1], 1000)) : '';
}

function bingQueue(array $urls, array $state): array
{
    $today = today();
    $weekAgo = daysAgo((int) (Ctx::$config['recheckDays'] ?? 7));
    $q = [];
    foreach ($urls as $url => $lastmod) {
        $s = $state[pathOf($url)] ?? null;
        if (!$s || empty($s['checked'])) $rank = '0';
        elseif ($s['checked'] >= $today) continue;
        elseif (empty($s['crawled'])) $rank = '1' . $s['checked'];   // ещё не обойдена — проверяем чаще
        elseif ($s['checked'] <= $weekAgo) $rank = '2' . $s['checked'];
        else continue;
        $q[$url] = $rank;
    }
    asort($q, SORT_STRING);
    return array_keys($q);
}

function collectBing(?string $only, ?int $max): void
{
    try {
        $mine = [];
        foreach (bingCall('GetUserSites') as $s) $mine[rtrim($s['Url'], '/')] = $s;
    } catch (ApiError | BingStop $e) {
        say('Bing: ' . $e->getMessage());
        health('bing', $e->getMessage());
        healthFeeds('bing', $e->getMessage());
        return;
    }
    $budget = $max ?? (int) (Ctx::$config['bingNightly'] ?? 150);
    $list = sites($only);
    // каждую ночь обход начинается со следующего сайта (или с того, на котором Bing остановил сбор):
    // при ограничении частоты последние сайты списка не остаются без данных навсегда
    $rot = readJson(Ctx::$data . '/bing-state.json', ['start' => 0]);
    if ($only === null && $list) { $k = $rot['start'] % count($list); $list = array_merge(array_slice($list, $k), array_slice($list, 0, $k)); }
    // поровну на подтверждённые сайты, чтобы большой сайт не съел всю ночь
    $verified = count(array_filter($list, fn($h) => !empty($mine["https://$h"]['IsVerified'])));
    $share = max(5, intdiv($budget, max(1, $verified)));
    $stoppedAt = null;
    $errors = []; $absent = []; $stopped = null;
    foreach ($list as $host) {
        $dir = Ctx::$data . "/$host/bing";
        $me = $mine["https://$host"] ?? null;
        if (!$me || empty($me['IsVerified'])) {
            $absent[] = $host;
            writeJson("$dir/latest.json", ['date' => today(), 'status' => $me ? 'не подтверждён' : 'нет в кабинете']);
            if (feedOn($host)) healthHost('bing', $host, null);
            continue;
        }
        if ($stopped) continue;
        $site = $me['Url'];
        try {
            $feeds = bingCall('GetFeeds', ['siteUrl' => $site]);
            $crawl = bingCall('GetCrawlStats', ['siteUrl' => $site]);
            $queries = bingCall('GetQueryStats', ['siteUrl' => $site]);
            $pages = bingCall('GetPageStats', ['siteUrl' => $site]);

            $hist = readJson("$dir/history.json", []);
            foreach ($crawl as $c) {
                $d = bingDate($c['Date'] ?? null);
                if ($d === '') continue;
                $hist[$d] = ['crawled' => $c['CrawledPages'] ?? 0, 'inIndex' => $c['InIndex'] ?? 0, 'inLinks' => $c['InLinks'] ?? 0,
                    'errors' => $c['CrawlErrors'] ?? 0, 'code2xx' => $c['Code2xx'] ?? 0, 'code4xx' => $c['Code4xx'] ?? 0, 'code5xx' => $c['Code5xx'] ?? 0];
            }
            ksort($hist);
            writeJson("$dir/history.json", $hist);

            $stat = fn(array $rows, string $k) => array_map(fn($r) => ['date' => bingDate($r['Date'] ?? null), 'key' => $k === 'Query' ? ($r[$k] ?? '') : pathOf($r[$k] ?? '/'),
                'impressions' => $r['Impressions'] ?? 0, 'clicks' => $r['Clicks'] ?? 0, 'position' => $r['AvgImpressionPosition'] ?? null], $rows);
            writeJson("$dir/latest.json", [
                'date' => today(), 'status' => 'подтверждён',
                'feeds' => array_map(fn($f) => ['url' => $f['Url'] ?? '', 'status' => $f['Status'] ?? '', 'urls' => $f['UrlCount'] ?? null, 'read' => bingDate($f['LastCrawled'] ?? null)], $feeds),
                'queries' => $stat($queries, 'Query'), 'pages' => $stat($pages, 'Page'),
            ]);

            $urls = siteUrls($host);
            $file = "$dir/urls.json";
            $state = pruneState(readJson($file, []), $urls);
            $done = 0; $bad = 0; $left = min($share, $budget);
            foreach (bingQueue($urls, $state) as $url) {
                if ($left <= 0) break;
                $p = pathOf($url);
                $old = $state[$p] ?? null;
                try {
                    $x = bingCall('GetUrlInfo', ['siteUrl' => $site, 'url' => $url]);
                    $bad = 0;
                } catch (ApiError $e) {
                    // Bing не ответил по одному адресу (бывает 400 UnknownError): адрес помечается и уходит в конец очереди,
                    // три отказа подряд — сбой сайта
                    $left--; $budget--;
                    if (++$bad >= 3) throw $e;
                    $state[$p] = ['checked' => today(), 'error' => $e->getMessage()] + ($old ?? ['crawled' => '', 'discovered' => '']);
                    continue;
                }
                $left--; $budget--; $done++;
                $new = ['checked' => today(), 'status' => $x['HttpStatus'] ?? null, 'crawled' => bingDate($x['LastCrawledDate'] ?? null),
                    'discovered' => bingDate($x['DiscoveryDate'] ?? null), 'page' => !empty($x['IsPage']), 'size' => $x['DocumentSize'] ?? 0];
                if ($old && !empty($old['checked']) && empty($old['crawled']) && $new['crawled'] !== '') change($host, 'bing', $p, 'обойдена Bing');
                $state[$p] = $new;
                if ($done % 20 === 0) writeJson($file, $state);
            }
            ksort($state);
            writeJson($file, $state);
            if (feedOn($host)) healthHost('bing', $host, null);
            say("Bing $host: проверено адресов $done, в индексе по статистике обхода " . (end($hist)['inIndex'] ?? '—'));
        } catch (BingStop $e) {
            if (isset($file, $state)) writeJson($file, $state);
            $stopped = $e->getMessage();
            $stoppedAt = $host;
            say("Bing $host: $stopped");
        } catch (ApiError $e) {
            if (isset($file, $state)) writeJson($file, $state);
            if (!quietSite($host)) $errors[] = "$host: " . $e->getMessage();
            if (feedOn($host)) healthHost('bing', $host, $e->getMessage());
            say("Bing $host: " . $e->getMessage());
        }
        unset($file, $state);
    }
    if ($only === null) {
        $all = Ctx::$config['sites'];
        $rot['start'] = $stoppedAt !== null ? (int) array_search($stoppedAt, $all, true) : ($rot['start'] + 1) % max(1, count($all));
        writeJson(Ctx::$data . '/bing-state.json', $rot);
    }
    if ($absent) say('Bing: нет в кабинете или не подтверждены: ' . implode(', ', $absent));
    health('bing', $errors ? implode('; ', $errors) : null, ['absent' => $absent, 'note' => $stopped]);
}
