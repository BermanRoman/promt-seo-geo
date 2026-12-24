<?php
// Сводка по всем сайтам (summary.json, summary.txt) и изменения с прошлого сбора (changes/<дата>.json).
declare(strict_types=1);

const SOURCE_NAMES = ['google' => 'Google', 'yandex' => 'Яндекс', 'bing' => 'Bing'];
const TYPE_NAMES = ['index' => 'поисковики', 'search' => 'ИИ-поиск', 'user' => 'ИИ по запросу человека', 'train' => 'обучение ИИ', 'misc' => 'прочие', 'click' => 'переходы из ИИ'];

function logWindow(string $host, int $days): array
{
    $out = [];
    for ($i = $days; $i >= 1; $i--) {
        $d = daysAgo($i);
        $j = readJson(Ctx::$data . "/$host/logs/$d.json");
        if ($j) $out[$d] = $j;
    }
    return $out;
}

function siteSummary(string $host): array
{
    $dir = Ctx::$data . "/$host";
    $s = ['urls' => count(siteUrls($host))];

    $g = readJson("$dir/google/urls.json");
    if ($g !== null) {
        $checked = array_filter($g, fn($x) => !empty($x['checked']));
        $bad = array_filter($checked, fn($x) => $x['verdict'] !== 'PASS');
        $cov = [];
        foreach ($checked as $x) { $k = $x['coverage'] ?: $x['verdict']; $cov[$k] = ($cov[$k] ?? 0) + 1; }
        arsort($cov);
        $tot = array_slice(readJson("$dir/google/totals.json", []), -28, null, true);
        $s['google'] = [
            'checked' => count($checked), 'indexed' => count($checked) - count($bad), 'notIndexed' => count($bad),
            'unchecked' => max(0, $s['urls'] - count($checked)), 'coverage' => $cov,
            'notIndexedPaths' => array_slice(array_keys($bad), 0, 40),
            'canonicalOther' => array_keys(array_filter($checked, fn($x) => empty($x['canonicalOk']))),
            'impressions28' => array_sum(array_column($tot, 'impressions')), 'clicks28' => array_sum(array_column($tot, 'clicks')),
            'statsTo' => $tot ? array_key_last($tot) : null,
        ];
    }

    $y = readJson("$dir/yandex/latest.json");
    if ($y !== null) {
        $s['yandex'] = ['status' => $y['status'], 'date' => $y['date']];
        if ($y['status'] === 'подтверждён') {
            $sum = $y['summary'];
            $s['yandex'] += [
                'searchable' => $sum['searchable'] ?? null, 'excluded' => $sum['excluded'] ?? null, 'sqi' => $sum['sqi'] ?? null,
                'problems' => isset($y['problems']['error']) ? [] : array_keys($y['problems']),
                'error' => $sum['error'] ?? null,
                'shows7' => isset($y['queries']['error']) ? null : array_sum(array_column($y['queries'], 'shows')),
                'clicks7' => isset($y['queries']['error']) ? null : array_sum(array_column($y['queries'], 'clicks')),
            ];
        }
    }

    $b = readJson("$dir/bing/latest.json");
    if ($b !== null) {
        $s['bing'] = ['status' => $b['status'], 'date' => $b['date']];
        if ($b['status'] === 'подтверждён') {
            $u = readJson("$dir/bing/urls.json", []);
            $hist = readJson("$dir/bing/history.json", []);
            $crawled = count(array_filter($u, fn($x) => !empty($x['crawled'])));
            $known = count(array_filter($u, fn($x) => empty($x['crawled']) && !empty($x['discovered'])));
            $s['bing'] += [
                'checked' => count($u), 'crawled' => $crawled, 'discovered' => $known, 'unknown' => count($u) - $crawled - $known,
                'unchecked' => max(0, $s['urls'] - count($u)),
                'inIndex' => $hist ? end($hist)['inIndex'] : null, 'inIndexDate' => $hist ? array_key_last($hist) : null,
                'impressions' => array_sum(array_column($b['queries'] ?? [], 'impressions')), 'clicks' => array_sum(array_column($b['queries'] ?? [], 'clicks')),
            ];
        }
    }

    $win = logWindow($host, 7);
    $types = []; $bots = [];
    foreach ($win as $day) {
        foreach ($day['rows'] as $r) {
            $types[$r['type']] = ($types[$r['type']] ?? 0) + $r['n'];
            $k = $r['type'] === 'click' ? "{$r['who']} (переход человека)" : $r['ua'];
            $bots[$k] = ($bots[$k] ?? 0) + $r['n'];
        }
    }
    arsort($bots);
    $all = logDays($host);
    [$ai, $aiPages] = aiWeek($all);
    $s['logs'] = ['history' => count($all), 'lastSeen' => lastSeen($all), 'ai' => $ai, 'aiPages' => $aiPages, 'days' => count($win), 'from' => $win ? array_key_first($win) : null, 'to' => $win ? array_key_last($win) : null,
        'pagesByType' => $types, 'pagesByBot' => array_slice($bots, 0, 15, true)];
    $long = longQueries($host);
    $s['longQueries'] = ['min' => longMin(), 'collected' => longCollected($host), 'total' => count($long), 'rows' => array_slice($long, 0, 20)];
    try { $s['security'] = securityWeek($host, $all); }
    catch (Throwable $e) { $s['security'] = null; say("безопасность $host: сбой — " . $e->getMessage()); }
    return $s;
}

function writeChanges(): array
{
    $file = Ctx::$data . '/changes/' . today() . '.json';
    $all = readJson($file, []);
    $seen = [];
    foreach ($all as $c) $seen[implode('|', $c)] = true;
    foreach (Ctx::$changes as $c) if (!isset($seen[implode('|', $c)])) { $all[] = $c; $seen[implode('|', $c)] = true; }
    if ($all) writeJson($file, $all);
    return $all;
}

function buildSummary(): void
{
    $changes = writeChanges();
    $sum = ['generated' => date('c'), 'sites' => [], 'health' => Ctx::$health, 'changes' => $changes,
        'note' => 'Роботы определены по User-Agent. Запрос робота не равен визиту человека, индексации или цитированию. Статистика Google отстаёт на 2–3 дня.'];
    foreach (Ctx::$config['sites'] as $host) $sum['sites'][$host] = siteSummary($host);
    $sum['attention'] = buildAttention($sum['sites']);
    writeJson(Ctx::$data . '/summary.json', $sum);

    $n = fn($v) => $v === null ? '—' : (string) $v;
    $t = ['Сводка индексации на ' . date('d.m.Y H:i') . ' ' . (string) (Ctx::$config['timezoneLabel'] ?? 'МСК'), ''];
    $pad = fn(string $v, int $w) => $v . str_repeat(' ', max(0, $w - mb_strlen($v)));
    $t[] = $pad('сайт', 26) . $pad('адресов', 9) . $pad('Google в инд./пров.', 21) . $pad('Яндекс в поиске', 17) . $pad('Bing обойд./пров.', 19) . 'роботы за 7 дн.: поиск / ИИ / переходы';
    foreach ($sum['sites'] as $host => $s) {
        $g = isset($s['google']) ? "{$s['google']['indexed']}/{$s['google']['checked']}" : 'нет данных';
        $y = !isset($s['yandex']) ? 'нет данных' : ($s['yandex']['status'] !== 'подтверждён' ? $s['yandex']['status'] : $n($s['yandex']['searchable']));
        $b = !isset($s['bing']) ? 'нет данных' : ($s['bing']['status'] !== 'подтверждён' ? $s['bing']['status'] : "{$s['bing']['crawled']}/{$s['bing']['checked']}");
        $p = $s['logs']['pagesByType'];
        $ai = ($p['search'] ?? 0) + ($p['user'] ?? 0) + ($p['train'] ?? 0);
        $t[] = $pad($host, 26) . $pad((string) $s['urls'], 9) . $pad($g, 21) . $pad($y, 17) . $pad($b, 19) . ($p['index'] ?? 0) . ' / ' . $ai . ' / ' . ($p['click'] ?? 0);
    }
    $t[] = '';
    $t[] = 'Что требует внимания:';
    foreach ($sum['attention'] as $it) $t[] = '  ' . ['high' => '[важно]', 'mid' => '[посмотреть]', 'good' => '[хорошо]'][$it['level']] . ' ' . $it['title'];
    $t[] = '';
    $t[] = 'Длинные запросы (от ' . longMin() . ' слов), по которым сайт уже показывается: показы / клики / место — по пять на сайт';
    foreach ($sum['sites'] as $host => $s) {
        if (!$s['longQueries']['total']) { $t[] = "  $host: " . ($s['longQueries']['collected'] ? 'нет' : 'нет данных'); continue; }
        $t[] = "  $host: всего {$s['longQueries']['total']}";
        foreach (array_slice($s['longQueries']['rows'], 0, 5) as $r) {
            $t[] = "    {$r['shows']} / {$r['clicks']} / " . $n($r['position']) . ' — ' . $r['query'] . ' (' . SOURCE_NAMES[$r['source']] . ($r['page'] !== null ? ", {$r['page']}" : '') . ')';
        }
    }
    $t[] = '';
    $t[] = 'Безопасность за 7 дней (попытки взлома по журналам, сборщик никого не блокирует):';
    foreach ($sum['sites'] as $host => $s) {
        $c = $s['security'];
        if (!$c || (!$c['days'] && !$c['open'])) { $t[] = "  $host: ещё нет данных"; continue; }
        $t[] = "  $host: попыток {$c['probes']}" . ($c['days'] < 7 ? " (дней с данными: {$c['days']})" : '')
            . ($c['paths'] ? '; чаще всего ' . implode(', ', array_keys($c['paths'])) : '')
            . ($c['fake'] ? '; вероятно, поддельная подпись: ' . implode(', ', array_map(fn($k, $v) => "$k — $v", array_keys($c['fake']), $c['fake'])) : '')
            . ($c['open'] ? '; ОТКРЫТО: ' . implode(', ', array_keys($c['open'])) : '');
    }
    $t[] = '';
    $t[] = 'Здоровье сборщика:';
    foreach (['logs' => 'журналы', 'google' => 'Google', 'yandex' => 'Яндекс', 'bing' => 'Bing', 'dashboard' => 'дашборд'] as $k => $name) {
        $h = Ctx::$health[$k] ?? null;
        if (!$h) { $t[] = "  $name: ещё не собирался"; continue; }
        $line = "  $name: " . (!empty($h['ok']) ? 'в порядке' : 'ОШИБКА — ' . $h['error']) . ', последний успех ' . (isset($h['lastOk']) ? substr($h['lastOk'], 0, 16) : 'не было');
        if (!empty($h['absent'])) $line .= '; нет в кабинете: ' . implode(', ', $h['absent']);
        if (!empty($h['note'])) $line .= '; ' . $h['note'];
        $t[] = $line;
    }
    $t[] = '';
    $t[] = 'Изменения за сегодня: ' . (count($changes) ?: 'нет');
    foreach (array_slice($changes, 0, 60) as $c) $t[] = "  {$c['source']} {$c['site']}{$c['path']} — {$c['what']}";
    if (count($changes) > 60) $t[] = '  … и ещё ' . (count($changes) - 60);
    $t[] = '';
    $t[] = $sum['note'];
    writeFileAtomic(Ctx::$data . '/summary.txt', implode("\n", $t) . "\n");
    say('сводка: summary.json, summary.txt; изменений ' . count($changes));
}
