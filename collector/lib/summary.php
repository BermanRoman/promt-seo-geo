<?php
// Сводка по всем сайтам (summary.json, summary.txt) и изменения с прошлого сбора (changes/<дата>.json).
declare(strict_types=1);

const TYPE_NAMES = ['index' => 'поисковики', 'search' => 'ИИ-поиск', 'user' => 'ИИ по запросу человека', 'train' => 'обучение ИИ', 'misc' => 'прочие', 'click' => 'переходы из ИИ'];

function logWindow(string $host, int $days, int &$bad = 0): array
{
    $out = [];
    for ($i = $days; $i >= 1; $i--) {
        $d = daysAgo($i);
        $j = readJson(Ctx::$data . "/$host/logs/$d.json");
        if (validDay($j)) $out[$d] = $j;
        elseif ($j !== null) $bad++;   // мусор вместо дня в окно не идёт
    }
    return $out;
}

// «переходов 5, из них только по метке 2»; дни без разбивки названы отдельно
function clickText(int $n, int $tag, int $unsplit): string
{
    if ($unsplit >= $n) return "переходов $n, не разделено";
    return "переходов $n, из них только по метке $tag" . ($unsplit ? ", не разделено $unsplit" : '');
}

// подпись робота нейросети (ИИ-поиск, чтение по просьбе человека, обучение)
function aiAgent(string $sig): bool
{
    foreach (AGENTS as $a) if ($a[0] === $sig) return in_array($a[2], ['user', 'search', 'train'], true);
    return false;
}

const SERVICE_GROUPS = ['/llms.txt' => '/llms.txt', '/llms-full.txt' => '/llms-full.txt', '/robots.txt' => 'robots.txt',
    '/sitemap.xml' => 'карты сайта', '/sitemap-index.xml' => 'карты сайта', '/sitemap-0.xml' => 'карты сайта'];

// сверка адресов за окно: по подписям, дни без сверки (собраны прежней версией) и служебные файлы у роботов нейросетей
function verifyWindow(array $win): array
{
    $by = []; $old = 0; $files = []; $distrust = false;
    foreach (SERVICE_GROUPS as $name) $files[$name] = ['n' => 0, 'miss' => 0];
    foreach ($win as $day) {
        $verify = savedVerify($day);
        if ($verify === null) $old++;
        elseif (!savedCond($day)['trust']) $distrust = true;
        foreach ($verify ?? [] as $sig => $v) foreach ($v as $k => $n) $by[$sig][$k] = ($by[$sig][$k] ?? 0) + $n;
        foreach (['files' => 'n', 'filesMiss' => 'miss'] as $block => $field) foreach (savedFiles($day, $block) as $path => $bots) {
            foreach ($bots as $sig => $n) if (aiAgent($sig)) $files[SERVICE_GROUPS[$path]][$field] += $n;
        }
    }
    ksort($by);
    return ['verify' => $by, 'unverifiedDays' => $old, 'service' => $files, 'distrust' => $distrust];
}

// «12 (ChatGPT-User — 8, GPTBot — 4)»
function botCounts(array $by, string $verdict): string
{
    $list = array_filter(array_map(fn($v) => $v[$verdict], $by));
    arsort($list);
    return array_sum($list) . ($list ? ' (' . implode(', ', array_map(fn($k, $n) => "$k — $n", array_keys($list), $list)) . ')' : '');
}

// строки summary.txt о роботах нейросетей одного сайта
function verifyLines(string $host, array $logs): array
{
    $by = $logs['verify'] ?? [];
    $ai = array_filter($by, fn($k) => aiAgent((string) $k), ARRAY_FILTER_USE_KEY);
    $other = array_sum(array_column(array_diff_key($by, $ai), 'fake'));
    $out = ["  $host: подтверждено по адресу " . array_sum(array_column($ai, 'ok')) . '; под чужой подписью ' . botCounts($ai, 'fake')
        . '; по подписи, без сверки ' . botCounts($ai, 'none') . ($other ? "; под чужой подписью поисковых роботов $other" : '')
        . (!empty($logs['unverifiedDays']) ? "; часть дней без сверки: {$logs['unverifiedDays']}" : '')];
    if (!empty($logs['distrust'])) $out[] = '    ВНИМАНИЕ: адресам журнала этого сайта доверять нельзя (ни одного подтверждённого адреса) — роботы посчитаны по подписи';
    if (!empty($logs['badDays'])) $out[] = "    негодных файлов дней пропущено: {$logs['badDays']}";
    if (!empty($logs['service'])) $out[] = '    служебные файлы у роботов нейросетей: ' . implode(', ', array_map(
        fn($k, $v) => "$k — {$v['n']}" . ($v['miss'] ? " (ответ 404: {$v['miss']})" : ''), array_keys($logs['service']), $logs['service']));
    return $out;
}

function siteSummary(string $host): array
{
    $dir = Ctx::$data . "/$host";
    $s = ['urls' => count(siteUrls($host))];

    // сайт с "googleNightly": 0 — не «нет данных», а не опрашивается
    if (googleOff($host)) $s['googleState'] = 'не опрашивается';
    $g = googleOff($host) ? null : readJson("$dir/google/urls.json");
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

    $hasLogs = (bool) siteOpt($host, 'logs', true);
    $badDays = 0;
    $win = $hasLogs ? logWindow($host, 7, $badDays) : [];
    $types = []; $bots = [];
    foreach ($win as $day) {
        foreach ($day['rows'] as $r) {
            $types[$r['type']] = ($types[$r['type']] ?? 0) + $r['n'];
            $k = $r['type'] === 'click' ? "{$r['who']} (переход человека)" : $r['ua'];
            $bots[$k] = ($bots[$k] ?? 0) + $r['n'];
        }
    }
    arsort($bots);
    $all = $hasLogs ? logDays($host) : [];
    [$ai, $aiPages, $aiSplit] = aiWeek($all);
    $s['logs'] = ['history' => count($all), 'lastSeen' => lastSeen($all), 'ai' => $ai, 'aiSplit' => $aiSplit, 'aiPages' => $aiPages, 'days' => count($win), 'from' => $win ? array_key_first($win) : null, 'to' => $win ? array_key_last($win) : null,
        'pagesByType' => $types, 'pagesByBot' => array_slice($bots, 0, 15, true), 'badDays' => $badDays] + verifyWindow($win);

    try { $s['probe'] = probeSite($host); }
    catch (Throwable $e) { say("проба $host: сбой — " . $e->getMessage()); }

    try { $s['security'] = $hasLogs ? securityWeek($host, $all) : null; }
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

// Адрес из чужого запроса в сводке, которую читают агенты: только буквы, цифры и знаки пути, не длиннее 60 знаков.
// Сами адреса попыток взлома в сводку не выводятся вовсе — только что искали (probeWords); дословно они лежат в файлах дня
function plainPath(string $p): string
{
    $p = (string) preg_replace('~[^A-Za-z0-9._/-]+~', '?', $p);
    return strlen($p) > 60 ? substr($p, 0, 60) . '…' : $p;
}

// строки блока «Здоровье сборщика» в summary.txt
function healthLines(): array
{
    $out = [];
    foreach (['logs' => 'журналы', 'ranges' => 'списки адресов роботов', 'probe' => 'проба роботов нейросетей', 'google' => 'Google', 'yandex' => 'Яндекс', 'bing' => 'Bing', 'summary' => 'сводка', 'dashboard' => 'дашборд'] as $k => $name) {
        $h = Ctx::$health[$k] ?? null;
        if (!$h) { $out[] = "  $name: ещё не собирался"; continue; }
        $line = "  $name: " . (!empty($h['ok']) ? 'в порядке' : 'ОШИБКА — ' . $h['error']) . ', последний успех ' . (isset($h['lastOk']) ? substr($h['lastOk'], 0, 16) : 'не было');
        if (!empty($h['absent'])) $line .= '; нет в кабинете: ' . implode(', ', $h['absent']);
        if (!empty($h['note'])) $line .= '; ' . $h['note'];
        // сбои скрытых сайтов с выгрузкой в общее состояние не входят — здесь отдельно
        foreach ($h['hosts'] ?? [] as $host => $x) if (quietSite($host) && empty($x['ok'])) $line .= "; сбой только по $host — {$x['error']}";
        $out[] = $line;
    }
    return $out;
}

// Дашборд собирается после сводки: без этого его строка в сводке показывала бы прошлую ночь, а сбой был бы виден через сутки
function refreshSummaryHealth(): void
{
    $sum = readJson(Ctx::$data . '/summary.json');
    if ($sum) { $sum['health'] = Ctx::$health; writeJson(Ctx::$data . '/summary.json', $sum); }
    $file = Ctx::$data . '/summary.txt';
    $txt = is_file($file) ? file_get_contents($file) : false;
    if ($txt === false) return;
    $head = "Здоровье сборщика:\n";
    $from = strpos($txt, $head);
    if ($from === false) { say('сводка: блока «Здоровье сборщика» в summary.txt нет — здоровье не дописано'); return; }
    $to = strpos($txt, "\n\n", $from);
    // блок в самом конце файла: его конец — конец файла
    $tail = $to === false ? "\n" : substr($txt, $to);
    writeFileAtomic($file, substr($txt, 0, $from) . $head . implode("\n", healthLines()) . $tail);
}

function buildSummary(): void
{
    // битый файл одного сайта не роняет сводку остальных: по этому сайту остаются прежние цифры, а сбой назван по имени
    $bad = [];
    try { $changes = writeChanges(); }
    catch (Throwable $e) {
        $file = Ctx::$data . '/changes/' . today() . '.json';
        @rename($file, $file . '.bad-' . date('His'));
        $bad[] = 'изменения за сегодня: ' . $e->getMessage() . ' (файл отложен)';
        $changes = writeChanges();
    }
    $old = [];
    try { $prev = readJson(Ctx::$data . '/summary.json', []); if (is_array($prev) && is_array($prev['sites'] ?? null)) $old = $prev['sites']; } catch (Throwable) {}
    $sites = []; $stale = [];
    foreach (Ctx::$config['sites'] as $host) {
        try { $sites[$host] = siteSummary($host); }
        catch (Throwable $e) {
            $bad[] = "$host: " . $e->getMessage();
            say("сводка $host: сбой — " . $e->getMessage());
            if (is_array($old[$host] ?? null)) { $sites[$host] = $old[$host]; $stale[] = $host; }
        }
    }
    health('summary', $bad ? 'не обновлено — ' . implode('; ', $bad) : null);
    $sum = ['generated' => date('c'), 'sites' => $sites, 'health' => Ctx::$health, 'changes' => $changes,
        'note' => 'Роботы определены по User-Agent; где владелец робота публикует свои адреса, запросы под чужой подписью (адрес не из списка или путь сканера) в заходы не идут. Запрос робота не равен визиту человека, индексации или цитированию. Статистика Google отстаёт на 2–3 дня.'];
    if ($stale) $sum['stale'] = $stale;
    $sum['attention'] = buildAttention($sum['sites']);
    writeJson(Ctx::$data . '/summary.json', $sum);

    $n = fn($v) => $v === null ? '—' : (string) $v;
    $t = ['Сводка индексации на ' . date('d.m.Y H:i') . ' ' . (string) (Ctx::$config['timezoneLabel'] ?? 'МСК'), ''];
    $pad = fn(string $v, int $w) => $v . str_repeat(' ', max(0, $w - mb_strlen($v)));
    $t[] = $pad('сайт', 26) . $pad('адресов', 9) . $pad('Google в инд./пров.', 21) . $pad('Яндекс в поиске', 17) . $pad('Bing обойд./пров.', 19) . 'роботы за 7 дн.: поиск / ИИ / переходы';
    foreach ($sum['sites'] as $host => $s) {
        $g = isset($s['google']) ? "{$s['google']['indexed']}/{$s['google']['checked']}" : ($s['googleState'] ?? 'нет данных');
        $y = !isset($s['yandex']) ? 'нет данных' : ($s['yandex']['status'] !== 'подтверждён' ? $s['yandex']['status'] : $n($s['yandex']['searchable']));
        $b = !isset($s['bing']) ? 'нет данных' : ($s['bing']['status'] !== 'подтверждён' ? $s['bing']['status'] : "{$s['bing']['crawled']}/{$s['bing']['checked']}");
        $p = $s['logs']['pagesByType'];
        $ai = ($p['search'] ?? 0) + ($p['user'] ?? 0) + ($p['train'] ?? 0);
        $t[] = $pad($host, 26) . $pad((string) $s['urls'], 9) . $pad($g, 21) . $pad($y, 17) . $pad($b, 19) . (siteOpt($host, 'logs', true) ? ($p['index'] ?? 0) . ' / ' . $ai . ' / ' . ($p['click'] ?? 0) : 'журналы на другом сервере');
    }
    foreach ($bad as $b) $t[] = "  ДАННЫЕ НЕ ОБНОВЛЕНЫ — $b";
    $t[] = '';
    $clicks = [];
    foreach ($sum['sites'] as $host => $s) {
        $total = (int) array_sum(array_map(fn($v) => $v['click'] ?? 0, $s['logs']['ai'] ?? []));
        $split = $s['logs']['aiSplit'] ?? null;
        $parts = clickSplit($split);
        if ($total) $clicks[] = "  $host: " . clickText($total, (int) array_sum(array_column($parts, 'tag')), is_array($split) ? (int) array_sum(array_column($parts, 'unsplit')) : $total);
    }
    if ($clicks) array_push($t, 'Переходы людей из нейросетей за 7 дней:', ...[...$clicks, '']);
    $t[] = 'Роботы нейросетей за 7 дней, сверка адресов (все запросы, не только страницы):';
    foreach ($sum['sites'] as $host => $s) {
        if (!siteOpt($host, 'logs', true)) continue;
        if (empty($s['logs']['days'])) { $t[] = "  $host: ещё нет данных" . (!empty($s['logs']['badDays']) ? " (негодных файлов дней: {$s['logs']['badDays']})" : ''); continue; }
        array_push($t, ...verifyLines($host, $s['logs']));
    }
    $t[] = '';
    $t[] = 'Пускает ли хостинг роботов нейросетей и поисковиков (проба по подписи с самого хостинга):';
    foreach ($sum['sites'] as $host => $s) if (isset($s['probe'])) $t[] = "  $host: " . probeText($s['probe']);
    $t[] = '';
    $t[] = 'Что требует внимания:';
    foreach ($sum['attention'] as $it) $t[] = '  ' . ['high' => '[важно]', 'mid' => '[посмотреть]', 'good' => '[хорошо]'][$it['level']] . ' ' . $it['title'];
    $t[] = '';
    $t[] = 'Безопасность за 7 дней (попытки взлома по журналам, сборщик никого не блокирует):';
    foreach ($sum['sites'] as $host => $s) {
        $c = $s['security'];
        if (!siteOpt($host, 'logs', true)) { $t[] = "  $host: журналы на другом сервере, здесь не разбираются"; continue; }
        if (!$c || (!$c['days'] && !$c['open'])) { $t[] = "  $host: ещё нет данных"; continue; }
        $t[] = "  $host: попыток {$c['probes']}" . ($c['days'] < 7 ? " (дней с данными: {$c['days']})" : '')
            . ($c['paths'] ? '; чаще всего искали: ' . implode(', ', array_unique(array_map('probeWords', array_keys($c['paths'])))) : '')
            . ($c['fake'] ? '; вероятно, поддельная подпись: ' . implode(', ', array_map(fn($k, $v) => "$k — $v", array_keys($c['fake']), $c['fake'])) : '')
            . ($c['open'] ? '; ОТКРЫТО: ' . implode(', ', array_map('plainPath', array_keys($c['open']))) : '');
    }
    $t[] = '';
    $t[] = 'Здоровье сборщика:';
    foreach (healthLines() as $line) $t[] = $line;
    $t[] = '';
    $t[] = 'Изменения за сегодня: ' . (count($changes) ?: 'нет');
    foreach (array_slice($changes, 0, 60) as $c) $t[] = "  {$c['source']} {$c['site']}{$c['path']} — {$c['what']}";
    if (count($changes) > 60) $t[] = '  … и ещё ' . (count($changes) - 60);
    $t[] = '';
    $t[] = $sum['note'];
    writeFileAtomic(Ctx::$data . '/summary.txt', implode("\n", $t) . "\n");
    say('сводка: summary.json, summary.txt; изменений ' . count($changes));
    // сбой выгрузки для панели не портит сводку и дашборд
    try { buildFeeds($sum); }
    catch (Throwable $e) { say('выгрузка для панели: сбой — ' . $e->getMessage()); }
}
