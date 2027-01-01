<?php
// Яндекс Вебмастер (API v4), только чтение: сводка, диагностика, страницы в поиске, события, популярные запросы.
// Команд записи (добавление сайта, sitemap, переобход) здесь нет.
declare(strict_types=1);

function yandexCall(string $path): array
{
    $token = secret('YANDEX_WEBMASTER_TOKEN');
    if ($token === null) throw new ApiError('нет токена Яндекс Вебмастера');
    if (preg_match('~^/user/(\d+)~', $path, $u)) Ctx::$hide['uid'] = $u[1];
    [$code, $j] = http('GET', 'https://api.webmaster.yandex.net/v4' . $path, ["Authorization: OAuth $token"], null, 30);
    // в тексте ошибки нет пути запроса: в нём user_id
    if ($code !== 200) throw new ApiError("Яндекс $code: " . trim(($j['error_code'] ?? '') . ' ' . ($j['error_message'] ?? $j['raw'] ?? '')), $code);
    return $j;
}

// часть снимка: ошибка одной части не роняет остальные (свежий сайт отвечает 404 HOST_NOT_LOADED на сводку)
function yandexPart(callable $f): array
{
    try { return $f(); } catch (ApiError $e) { return ['error' => $e->getMessage()]; }
}

function collectYandex(?string $only): void
{
    try {
        $uid = yandexCall('/user')['user_id'];
        $hosts = yandexCall("/user/$uid/hosts")['hosts'] ?? [];
    } catch (ApiError $e) {
        say('Яндекс: ' . $e->getMessage());
        health('yandex', $e->getMessage());
        healthFeeds('yandex', $e->getMessage());
        return;
    }
    $byUrl = [];
    foreach ($hosts as $h) $byUrl[rtrim($h['ascii_host_url'] ?? '', '/')] = $h;
    $errors = []; $absent = [];
    foreach (sites($only) as $host) {
        $dir = Ctx::$data . "/$host/yandex";
        $h = $byUrl["https://$host"] ?? null;
        if (!$h || empty($h['verified'])) {
            $absent[] = $host;
            writeJson("$dir/latest.json", ['date' => today(), 'status' => $h ? 'не подтверждён' : 'нет в кабинете']);
            if (feedOn($host)) healthHost('yandex', $host, null);
            continue;
        }
        $hp = "/user/$uid/hosts/" . $h['host_id'];
        $from = daysAgo(7); $to = today();
        $summary = yandexPart(fn() => yandexCall("$hp/summary"));
        $diag = yandexPart(fn() => yandexCall("$hp/diagnostics"));
        $inSearch = yandexPart(fn() => yandexCall("$hp/search-urls/in-search/history?date_from=" . daysAgo(60) . "&date_to=$to"));
        $events = yandexPart(fn() => yandexCall("$hp/search-urls/events/samples?offset=0&limit=100"));
        $queries = yandexPart(fn() => yandexCall("$hp/search-queries/popular?order_by=TOTAL_SHOWS&date_from=$from&date_to=$to"
            . '&query_indicator=TOTAL_SHOWS&query_indicator=TOTAL_CLICKS&query_indicator=AVG_SHOW_POSITION&query_indicator=AVG_CLICK_POSITION'));

        $problems = [];
        foreach (($diag['problems'] ?? []) as $name => $p) if (($p['state'] ?? '') === 'PRESENT') $problems[$name] = $p['severity'] ?? '';

        // события «появилась в поиске / исключена»: в changes идут только новые с прошлого сбора
        $state = readJson("$dir/state.json", []);
        $first = !isset($state['seen']);
        $seen = array_flip($state['seen'] ?? []);
        $samples = [];
        foreach (($events['samples'] ?? []) as $s) {
            $when = substr($s['event_date'] ?? '', 0, 19);
            $p = pathOf($s['url'] ?? '/');
            $what = ($s['event'] ?? '') === 'APPEARED_IN_SEARCH' ? 'появилась в поиске' : 'исключена из поиска' . (!empty($s['excluded_url_status']) ? ": {$s['excluded_url_status']}" : '');
            $samples[] = ['date' => substr($when, 0, 10), 'path' => $p, 'what' => $what];
            $id = substr($when, 0, 10) . "|$p|" . ($s['event'] ?? '');
            if (!$first && !isset($seen[$id])) change($host, 'yandex', $p, $what);
            $seen[$id] = true;
        }
        // уже виденные события: в changes идут только новые, даже если Яндекс догрузил их за прошлый день
        if (!isset($events['error'])) { $state['seen'] = array_slice(array_keys($seen), -500); unset($state['lastEvent']); writeJson("$dir/state.json", $state); }

        $hist = readJson("$dir/history.json", []);
        foreach (($inSearch['history'] ?? []) as $pt) $hist[substr($pt['date'], 0, 10)]['inSearch'] = $pt['value'];
        if (!isset($summary['error'])) {
            $hist[today()] = ($hist[today()] ?? []) + [];
            $hist[today()]['searchable'] = $summary['searchable_pages_count'] ?? null;
            $hist[today()]['excluded'] = $summary['excluded_pages_count'] ?? null;
            $hist[today()]['sqi'] = $summary['sqi'] ?? null;
        }
        ksort($hist);
        writeJson("$dir/history.json", $hist);

        $snapshot = [
            'date' => today(), 'status' => 'подтверждён',
            'summary' => isset($summary['error']) ? $summary : [
                'searchable' => $summary['searchable_pages_count'] ?? null, 'excluded' => $summary['excluded_pages_count'] ?? null,
                'sqi' => $summary['sqi'] ?? null, 'siteProblems' => $summary['site_problems'] ?? [],
            ],
            'problems' => isset($diag['error']) ? $diag : $problems,
            'events' => isset($events['error']) ? $events : $samples,
            'queries' => isset($queries['error']) ? $queries : array_map(fn($q) => [
                'query' => $q['query_text'] ?? '', 'shows' => $q['indicators']['TOTAL_SHOWS'] ?? 0, 'clicks' => $q['indicators']['TOTAL_CLICKS'] ?? 0,
                'position' => isset($q['indicators']['AVG_SHOW_POSITION']) ? round($q['indicators']['AVG_SHOW_POSITION'], 1) : null,
            ], $queries['queries'] ?? []),
            'period' => [$from, $to],
        ];
        writeJson("$dir/latest.json", $snapshot);
        $partErrors = [];
        foreach (['summary' => $summary, 'diagnostics' => $diag, 'in-search' => $inSearch, 'events' => $events, 'queries' => $queries] as $k => $v) {
            // свежий сайт, который Вебмастер ещё не загрузил, — не сбой
            if (isset($v['error']) && !str_contains($v['error'], 'HOST_NOT_LOADED')) $partErrors[] = "$k: {$v['error']}";
        }
        // ошибка скрытого сайта с выгрузкой остаётся за ним и в общее здоровье источника не попадает
        if ($partErrors && !quietSite($host)) $errors[] = "$host — " . implode(', ', $partErrors);
        if (feedOn($host)) healthHost('yandex', $host, $partErrors ? implode(', ', $partErrors) : null);
        say("Яндекс $host: в поиске " . ($snapshot['summary']['searchable'] ?? '—') . ', проблем ' . count($problems) . ($partErrors ? '; частей с ошибкой ' . count($partErrors) : ''));
    }
    if ($absent) say('Яндекс: нет в кабинете или не подтверждены: ' . implode(', ', $absent));
    health('yandex', $errors ? implode('; ', $errors) : null, ['absent' => $absent]);
}
