<?php
// Дашборд: статическая страница из summary.json и историй. Пересобирается после каждого сбора и шифруется (dashlock.php).
// Графики — SVG без библиотек. Цвета типов роботов закреплены за типом, а не за порядком.
declare(strict_types=1);
require_once __DIR__ . '/dashlock.php';


function h(mixed $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE); }

// день в истории: только ГГГГ-ММ-ДД и не позже сегодня — чужой ключ не ломает ось графика
function isDay(mixed $d): bool { return is_string($d) && preg_match('/^\d{4}-\d\d-\d\d$/', $d) && $d <= today(); }

// части страницы, которые не собрались из-за битых данных: страница всё равно выходит, сбой попадает в здоровье
function dashFail(?string $what = null): array
{
    static $fails = [];
    if ($what !== null) $fails[] = $what;
    return $fails;
}

// Ряды для графиков (рисует dashboard.js): посещения по дням и индексация по дням, до 90 дней.
// Порядок рядов закреплён: цвет идёт за рядом, а не за местом.
const TRAFFIC_SERIES = ['Люди', 'Поисковики', 'Нейросети: по просьбе людей', 'Нейросети: свой поиск', 'Нейросети: обучение', 'Переходы из нейросетей'];
const INDEX_SERIES = ['Google: в индексе', 'Яндекс: в поиске', 'Bing: в индексе'];

function seriesTraffic(array $hosts): array
{
    $from = daysAgo(90); $out = [];
    foreach ($hosts as $host) foreach (logDays($host) as $d => $j) {
        if (!isDay($d) || $d < $from || $d >= today()) continue;   // сегодняшний день ещё не полный
        $row = $out[$d] ?? [null, 0, 0, 0, 0, 0];
        if (isset($j['people']) && ($j['v'] ?? 1) >= PEOPLE_VERSION) $row[0] = ($row[0] ?? 0) + $j['visitors'];   // посетители за день, а не открытия страниц: один адрес с сотней открытий не раздувает линию. Прежний счёт завышал, его не показываем
        foreach ($j['rows'] as $r) {
            $i = ['index' => 1, 'user' => 2, 'search' => 3, 'train' => 4, 'click' => 5][$r['type']] ?? null;
            if ($i !== null) $row[$i] += $r['n'];
        }
        $out[$d] = $row;
    }
    ksort($out);
    return $out;
}

function seriesIndex(string $host): array
{
    $dir = Ctx::$data . "/$host"; $from = daysAgo(90); $out = [];
    foreach (readJson("$dir/google/history.json", []) as $d => $p) if (isDay($d) && $d >= $from) $out[$d][0] = $p['indexed'] ?? null;
    foreach (readJson("$dir/yandex/history.json", []) as $d => $p) if (isDay($d) && $d >= $from && isset($p['inSearch'])) $out[$d][1] = $p['inSearch'];
    foreach (readJson("$dir/bing/history.json", []) as $d => $p) if (isDay($d) && $d >= $from) $out[$d][2] = $p['inIndex'] ?? null;
    ksort($out);
    return array_map(fn($r) => [$r[0] ?? null, $r[1] ?? null, $r[2] ?? null], $out);
}

function dashChart(array $views): string
{
    return '<div class="chart" data-chart="' . h(json_encode($views, JSON_UNESCAPED_UNICODE)) . '"></div>';
}

function dashBar(string $label, ?int $part, ?int $whole, string $text, string $note = ''): string
{
    $pct = $part !== null && $whole ? min(100, round(100 * $part / $whole)) : 0;
    return '<div class="row"><div class="rl">' . h($label) . '</div><div class="rv"><b>' . $text . '</b>' . ($note !== '' ? ' <span class="note">' . $note . '</span>' : '')
        . ($whole ? '<span class="bar"><i style="width:' . $pct . '%"></i></span>' : '') . '</div></div>';
}

function dashDelta(array $hist, string $field): string
{
    $pts = array_filter(array_map(fn($p) => $p[$field] ?? null, $hist), fn($v) => $v !== null);
    $week = array_filter($pts, fn($d) => $d >= daysAgo(8), ARRAY_FILTER_USE_KEY);
    if (count($week) < 2) return '';
    $d = end($week) - reset($week);
    return $d === 0 ? 'за неделю без изменений' : ($d > 0 ? "+$d за неделю" : "−" . abs($d) . ' за неделю');
}

function dashCard(string $host, array $s): string
{
    $dir = Ctx::$data . "/$host";
    // числа из summary.json идут в разметку без экранирования — приводим к числам
    $s['urls'] = (int) ($s['urls'] ?? 0);
    foreach (['indexed', 'unchecked'] as $k) if (isset($s['google'])) $s['google'][$k] = (int) ($s['google'][$k] ?? 0);
    foreach (['crawled', 'checked', 'unchecked'] as $k) if (isset($s['bing'][$k])) $s['bing'][$k] = (int) $s['bing'][$k];
    if (isset($s['bing']['inIndex'])) $s['bing']['inIndex'] = (int) $s['bing']['inIndex'];
    $o = '<article class="site"><h3><a href="https://' . h($host) . '/" target="_blank" rel="noopener">' . h(siteName($host)) . '</a></h3>';

    if (isset($s['google'])) {
        $g = $s['google'];
        $note = $g['unchecked'] ? 'ещё не проверено ' . $g['unchecked'] : dashDelta(readJson("$dir/google/history.json", []), 'indexed');
        $o .= dashBar('Google', $g['indexed'], $s['urls'], "{$g['indexed']} из {$s['urls']}", $note);
    } else $o .= dashBar('Google', null, null, $s['googleState'] ?? 'нет данных');

    $y = $s['yandex'] ?? null;
    if (!$y) $o .= dashBar('Яндекс', null, null, 'нет данных');
    elseif ($y['status'] !== 'подтверждён') $o .= dashBar('Яндекс', null, null, h($y['status']));
    else {
        $n = $y['searchable'];
        $o .= $s['urls'] > 1 ? dashBar('Яндекс', (int) $n, $s['urls'], h($n ?? '—') . " из {$s['urls']}", dashDelta(readJson("$dir/yandex/history.json", []), 'inSearch'))
            : dashBar('Яндекс', null, null, h($n ?? '—') . ' в поиске');
    }

    $b = $s['bing'] ?? null;
    if (!$b) $o .= dashBar('Bing', null, null, 'нет данных');
    elseif ($b['status'] !== 'подтверждён') $o .= dashBar('Bing', null, null, h($b['status']));
    else {
        // Bing по отдельному адресу отдаёт только дату обхода, а число страниц в индексе — одной цифрой на сайт (в неё входят и адреса вне карты сайта)
        $crawl = "обойдено {$b['crawled']} из {$b['checked']}" . ($b['unchecked'] ? ", проверено пока {$b['checked']} из {$s['urls']}" : '');
        $o .= $b['inIndex'] === null ? dashBar('Bing', $b['crawled'], $b['checked'] ?: null, "{$b['crawled']} из {$b['checked']}", $crawl)
            : dashBar('Bing', (int) $b['inIndex'], $s['urls'] ?: null, "{$b['inIndex']} в индексе", $crawl);
    }

    if (!dashBrief() && isset($s['probe']) && !in_array($s['probe']['state'] ?? 'off', ['off', 'none'], true)) {
        $o .= '<p class="line">Проба роботов: ' . h(probeText($s['probe'])) . '</p>';
    }

    // под чужой подписью — все роботы сайта, не только нейросети
    $fake = (int) array_sum(array_column($s['logs']['verify'] ?? [], 'fake'));
    if (!dashBrief() && !empty($s['logs']['verify'])) $o .= '<p class="line">Запросов под чужой подписью робота за неделю: <b>' . $fake . '</b>'
        . (!empty($s['logs']['unverifiedDays']) ? ' <span class="note">(часть дней без сверки)</span>' : '') . '</p>';

    if (!empty($s['logs']['distrust'])) $o .= '<div class="att mid"><p class="tt">Адресам журнала доверять нельзя</p><p>Ни один робот не пришёл с адреса из списков владельцев (прокси или CDN?). Роботы посчитаны по подписи.</p></div>';

    $o .= dashChart([
        ['name' => 'Посещения', 'series' => TRAFFIC_SERIES, 'data' => seriesTraffic([$host])],
        ['name' => 'Индексация', 'series' => INDEX_SERIES, 'data' => seriesIndex($host)],
    ]);

    if (!empty($s['google']['notIndexedPaths'])) {
        $state = readJson("$dir/google/urls.json", []);
        $by = [];
        foreach ($s['google']['notIndexedPaths'] as $p) $by[$state[$p]['coverage'] ?: 'Причина не названа'][] = $p;
        $d = '<h4>Не в индексе Google</h4>';
        foreach ($by as $reason => $paths) {
            $d .= '<p class="reason">' . h($reason) . ' — ' . count($paths) . '</p><ul>';
            foreach ($paths as $p) $d .= '<li><a href="https://' . h($host . $p) . '" target="_blank" rel="noopener">' . h($p) . '</a></li>';
            $d .= '</ul>';
        }
        $o .= '<details><summary>Подробнее</summary>' . $d . '</details>';
    }
    return $o . '</article>';
}

// причины Яндекса — человеческими словами
function yandexWords(string $what): string
{
    return strtr($what, ['LOW_QUALITY' => 'Яндекс счёл страницу малополезной', 'REDIRECT_NOTSEARCHABLE' => 'страница перенаправляет на другую',
        'DUPLICATE' => 'дубль другой страницы', 'NOT_CANONICAL' => 'канонической указана другая страница', 'HTTP_ERROR' => 'страница отвечала ошибкой',
        'ROBOTS_TXT' => 'закрыта в robots.txt', 'CLEAN_PARAMS' => 'убрана по Clean-param', 'NO_INDEX' => 'стоит запрет индексации']);
}

function dashAiTable(array $sites): string
{
    $tot = []; $checked = []; $split = []; $old = false;
    foreach ($sites as $s) {
        foreach ($s['logs']['ai'] as $who => $v) foreach ($v as $type => $n) $tot[$who][$type] = ($tot[$who][$type] ?? 0) + $n;
        foreach (clickSplit($s['logs']['aiSplit'] ?? null) as $who => $v) foreach ($v as $k => $n) $split[$who][$k] = ($split[$who][$k] ?? 0) + $n;
        if (!empty($s['logs']['unverifiedDays'])) $old = true;
        foreach ($s['logs']['verify'] ?? [] as $sig => $v) foreach (AGENTS as [$name, $who]) {
            if ($name !== $sig) continue;
            $who = ['OpenAI' => 'ChatGPT', 'Anthropic' => 'Claude'][$who] ?? $who;
            foreach (['ok', 'none'] as $k) $checked[$who][$k] = ($checked[$who][$k] ?? 0) + (int) $v[$k];
        }
    }
    if (!$tot) return '<p>За неделю нейросети на сайты не заходили.</p>';
    uasort($tot, fn($a, $b) => [($b['user'] ?? 0) + ($b['click'] ?? 0), array_sum($b)] <=> [($a['user'] ?? 0) + ($a['click'] ?? 0), array_sum($a)]);
    $brief = dashBrief();
    $o = '<div class="scroll"><table><tr><th>Нейросеть</th><th class="num">Открывала по просьбе людей</th><th class="num">Люди перешли из ответа</th><th class="num">Обходила для своего поиска</th><th class="num">Собирала для обучения</th>' . ($brief ? '' : '<th>Сверка адресов, все запросы</th>') . '</tr>';
    foreach ($tot as $who => $v) {
        $o .= '<tr><td>' . h($who) . '</td>';
        foreach (['user', 'click', 'search', 'train'] as $t) {
            // пометка «только по метке» — в той же ячейке, и только когда такие переходы есть; остаётся и при dashboardBrief
            $note = $t === 'click' && !empty($split[$who]['tag'])
                ? ' <span class="note">из них только по метке ' . $split[$who]['tag'] . (!empty($split[$who]['unsplit']) ? ', не разделено ' . $split[$who]['unsplit'] : '') . '</span>' : '';
            $o .= '<td class="num">' . ($v[$t] ?? 0 ?: '<span class="zero">0</span>') . $note . '</td>';
        }
        $c = $checked[$who] ?? [];
        $mark = array_filter([!empty($c['ok']) ? "подтверждено {$c['ok']}" : '', !empty($c['none']) ? "по подписи {$c['none']}" : '']);
        // только переходы людей: сверять нечего
        $o .= $brief ? '</tr>' : '<td class="note">' . h($mark ? implode(', ', $mark) : (array_diff_key($v, ['click' => 0]) ? 'по подписи' : '—')) . '</td></tr>';
    }
    return $o . '</table></div>' . ($old && !$brief ? '<p class="note">Часть дней без сверки: они посчитаны по подписи.</p>' : '');
}

// "dashboardBrief": true в sites.json — страница без служебных подробностей: даты данных, строки пробы роботов,
// счёта чужих подписей и столбца сверки адресов. В сводке summary.txt и в выводах «требует внимания» всё это остаётся.
function dashBrief(): bool
{
    return !empty(Ctx::$config['dashboardBrief']);
}

// что искал сканер — словами, а не адресами (дословные адреса — только в файлах дня logs/*.json и в summary.json)
function probeWords(string $path): string
{
    $p = rawurldecode($path);
    foreach (['~/\.git|/\.svn|/\.hg~i' => 'исходный код', '~wp-|xmlrpc~i' => 'вход в WordPress', '~phpmyadmin|/pma|adminer|\.sql~i' => 'базу данных',
        '~\.env|credential|secret|\.aws|\.ssh|\.pem$|\.key$|config|\.ya?ml$|\.ini$~i' => 'файлы с ключами', '~\.(?:bak|old|swp|zip|rar|7z|tar|tgz|gz)$~i' => 'резервные копии',
        '~\.(?:php\d?|phtml|aspx?|jsp|cgi)$|cgi-bin|phpunit~i' => 'уязвимые скрипты'] as $re => $name) if (preg_match($re, $p)) return $name;
    return 'служебные файлы';
}

function dashSecurity(array $sites): string
{
    $rows = array_filter(array_map(fn($s) => $s['security'] ?? null, $sites), fn($c) => $c && $c['days']);
    if (!$rows) return '<p>Данные появятся после ближайшего ночного сбора.</p>';
    uasort($rows, fn($a, $b) => $b['probes'] <=> $a['probes']);
    $o = '<ul class="sec">';
    $quiet = [];
    foreach ($rows as $host => $c) {
        if (!$c['probes']) { $quiet[] = siteName($host); continue; }
        $what = implode(', ', array_slice(array_unique(array_map('probeWords', array_keys($c['paths']))), 0, 3));
        $fake = $c['fake'] ? ' Вероятно, под чужим именем: ' . implode(', ', array_keys($c['fake'])) . '.' : '';
        $o .= '<li><span class="sn">' . h(siteName($host)) . '</span><b>' . h(number_format($c['probes'], 0, '', "\u{00A0}")) . '</b><span class="sw">Искали ' . h($what) . '.' . h($fake) . '</span></li>';
    }
    $o .= '</ul>';
    if ($quiet) $o .= '<p class="note">Попыток не было: ' . h(implode(', ', $quiet)) . '.</p>';
    $days = max(array_column($rows, 'days'));
    if ($days < 7) $o .= '<p class="note">Данные пока за ' . plural($days, 'день', 'дня', 'дней') . ' из семи.</p>';
    return $o;
}

function dashboardContent(array $sum): string
{
    // сайты из dashboardHide собираются как прежде, но на странице не показываются: ни карточкой, ни в общих цифрах, ни в изменениях
    $hide = Ctx::$config['dashboardHide'] ?? [];
    $own = array_filter($sum['sites'], fn($host) => !(feedOn($host) && in_array($host, $hide, true)), ARRAY_FILTER_USE_KEY);
    $sum['sites'] = array_diff_key($sum['sites'], array_flip($hide));
    $sum['changes'] = array_values(array_filter($sum['changes'] ?? [], fn($c) => !in_array($c['site'], $hide, true)));
    $o = '<h1>Индексация сайтов</h1>';
    // дата сводки: по ней видно, что ночной сбор остановился; «устарело» дописывает dashboard.js по часам читателя
    $at = strtotime((string) ($sum['generated'] ?? '')) ?: null;
    if (!dashBrief()) $o .= '<p class="note" id="asof"' . ($at ? ' data-at="' . $at . '"' : '') . '>Данные на ' . ($at ? h(date('d.m.Y H:i', $at) . ' ' . (string) (Ctx::$config['timezoneLabel'] ?? 'МСК')) : 'неизвестную дату') . '.</p>';
    $sumErr = Ctx::$health['summary']['error'] ?? null;
    if ($sumErr) $o .= '<div class="att high"><p class="tt">Сводка собрана не полностью</p><p>' . h($sumErr) . '</p></div>';

    $o .= '<section><h2>Сайты</h2><div class="grid">';
    foreach ($sum['sites'] as $host => $s) {
        try { $o .= dashCard($host, $s); }
        catch (Throwable $e) {
            dashFail(siteName($host) . ': ' . $e->getMessage());
            $o .= '<article class="site"><h3>' . h(siteName($host)) . '</h3><p class="note">Данные этого сайта не читаются: ' . h($e->getMessage()) . '.</p></article>';
        }
    }
    $o .= '</div></section>';

    $o .= '<section><h2>Нейросети за неделю</h2>' . dashAiTable($sum['sites']) . '</section>';

    $o .= '<section><h2>Запросы страниц роботами по дням, все сайты</h2>';
    try { $o .= dashChart([['name' => 'Посещения', 'series' => TRAFFIC_SERIES, 'data' => seriesTraffic(array_keys($sum['sites']))]]); }
    catch (Throwable $e) { dashFail('общий график: ' . $e->getMessage()); $o .= '<p class="note">График не собран: ' . h($e->getMessage()) . '.</p>'; }
    $o .= '</section>';

    $o .= '<section><h2>Что изменилось за последний сбор</h2>';
    if ($sum['changes']) {
        // таблица: сайты в порядке карточек, название — только в первой строке своего сайта
        $ch = array_slice($sum['changes'], 0, 80);
        $order = array_flip(array_keys($sum['sites']));
        usort($ch, fn($a, $b) => [$order[$a['site']] ?? 99, $a['source'], $a['path']] <=> [$order[$b['site']] ?? 99, $b['source'], $b['path']]);
        $o .= '<div class="scroll"><table class="changes"><tr><th>Сайт</th><th>Страница</th><th>Что произошло</th><th>Поисковик</th></tr>';
        $prev = null;
        foreach ($ch as $c) {
            $src = ['google' => 'Google', 'yandex' => 'Яндекс', 'bing' => 'Bing'][$c['source']] ?? $c['source'];
            $what = preg_replace('/ (Google|Bing|Яндексом?)$/u', '', yandexWords($c['what']));
            $o .= '<tr' . ($c['site'] !== $prev && $prev !== null ? ' class="grp"' : '') . '><td>' . ($c['site'] !== $prev ? '<b>' . h(siteName($c['site'])) . '</b>' : '') . '</td>'
                . '<td><a href="https://' . h($c['site'] . $c['path']) . '" target="_blank" rel="noopener">' . h($c['path']) . '</a></td><td>' . h(mb_strtoupper(mb_substr($what, 0, 1)) . mb_substr($what, 1)) . '</td><td>' . h($src) . '</td></tr>';
            $prev = $c['site'];
        }
        $o .= '</table></div>';
    } else $o .= '<p>С прошлого сбора ничего не изменилось.</p>';
    $o .= '</section>';

    $o .= '<section><h2>Безопасность за неделю</h2>' . dashSecurity($sum['sites']) . '</section>';

    // «Что требует внимания» — внизу, только важное; остальные выводы остаются в summary.txt
    // выводы считаются заново без скрытых сайтов с выгрузкой ("feed" — чужой сайт): в summary.json они есть и по ним
    $att = array_filter(buildAttention($own), fn($a) => $a['level'] === 'high');
    $o .= '<section><h2>Что требует внимания</h2>';
    if (!$att) $o .= '<p>Важных проблем нет.</p>';
    foreach ($att as $it) $o .= '<div class="att high"><p class="tt">' . h($it['title']) . '</p><p>' . h($it['text']) . '</p></div>';
    return $o . '</section>';
}

function buildDashboard(): void
{
    // дашборд необязателен: без строки dashboard в sites.json остаётся сводка в data/
    if (empty(Ctx::$config['dashboard']) && !getenv('COLLECTOR_DASH_OUT')) { say('дашборд: не настроен, пропуск'); return; }
    $keyPath = getenv('COLLECTOR_DASH_KEY') ?: Ctx::$home . '/secrets/dashboard.json';
    $keyFile = readJson($keyPath);
    if (!$keyFile) throw new RuntimeException('нет ключа шифрования — страница не собрана');
    $sum = readJson(Ctx::$data . '/summary.json');
    if (!$sum) throw new RuntimeException('нет summary.json');
    // сводка от прежней версии кода — пересобрать, прежде чем рисовать
    if (!isset($sum['attention'])) { buildSummary(); $sum = readJson(Ctx::$data . '/summary.json'); }
    $out = getenv('COLLECTOR_DASH_OUT') ?: Ctx::$www . '/' . Ctx::$config['dashboard'] . '/index.html';
    if (!is_dir(dirname($out))) mkdir(dirname($out), 0755, true);
    // открытый текст на диск не пишется: в файл уходит только зашифрованная страница
    writeFileAtomic($out, lockPage(dashboardContent($sum), $keyFile), 0644);
    $fails = dashFail();
    health('dashboard', $fails ? 'страница вышла не полностью — ' . implode('; ', $fails) : null);
    say('дашборд: страница обновлена' . ($fails ? ', не собрано: ' . implode('; ', $fails) : ''));
}
