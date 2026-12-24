<?php
// Дашборд: статическая страница из summary.json и историй. Пересобирается после каждого сбора и шифруется (dashlock.php).
// Графики — SVG без библиотек. Цвета типов роботов закреплены за типом, а не за порядком.
declare(strict_types=1);
require_once __DIR__ . '/dashlock.php';


function h(mixed $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE); }

// Ряды для графиков (рисует dashboard.js): посещения по дням и индексация по дням, до 90 дней.
// Порядок рядов закреплён: цвет идёт за рядом, а не за местом.
const TRAFFIC_SERIES = ['Люди', 'Поисковики', 'Нейросети: по просьбе людей', 'Нейросети: свой поиск', 'Нейросети: обучение', 'Переходы из нейросетей'];
const INDEX_SERIES = ['Google: в индексе', 'Яндекс: в поиске', 'Bing: в индексе'];

function seriesTraffic(array $hosts): array
{
    $from = daysAgo(90); $out = [];
    foreach ($hosts as $host) foreach (logDays($host) as $d => $j) {
        if ($d < $from || $d >= today()) continue;   // сегодняшний день ещё не полный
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
    foreach (readJson("$dir/google/history.json", []) as $d => $p) if ($d >= $from) $out[$d][0] = $p['indexed'] ?? null;
    foreach (readJson("$dir/yandex/history.json", []) as $d => $p) if ($d >= $from && isset($p['inSearch'])) $out[$d][1] = $p['inSearch'];
    foreach (readJson("$dir/bing/history.json", []) as $d => $p) if ($d >= $from) $out[$d][2] = $p['inIndex'] ?? null;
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
    $o = '<article class="site"><h3><a href="https://' . h($host) . '/" target="_blank" rel="noopener">' . h(siteName($host)) . '</a></h3>';

    if (isset($s['google'])) {
        $g = $s['google'];
        $note = $g['unchecked'] ? 'ещё не проверено ' . $g['unchecked'] : dashDelta(readJson("$dir/google/history.json", []), 'indexed');
        $o .= dashBar('Google', $g['indexed'], $s['urls'], "{$g['indexed']} из {$s['urls']}", $note);
    } else $o .= dashBar('Google', null, null, 'нет данных');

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
    $tot = [];
    foreach ($sites as $s) foreach ($s['logs']['ai'] as $who => $v) foreach ($v as $type => $n) $tot[$who][$type] = ($tot[$who][$type] ?? 0) + $n;
    if (!$tot) return '<p>За неделю нейросети на сайты не заходили.</p>';
    uasort($tot, fn($a, $b) => [($b['user'] ?? 0) + ($b['click'] ?? 0), array_sum($b)] <=> [($a['user'] ?? 0) + ($a['click'] ?? 0), array_sum($a)]);
    $o = '<div class="scroll"><table><tr><th>Нейросеть</th><th class="num">Открывала по просьбе людей</th><th class="num">Люди перешли из ответа</th><th class="num">Обходила для своего поиска</th><th class="num">Собирала для обучения</th></tr>';
    foreach ($tot as $who => $v) {
        $o .= '<tr><td>' . h($who) . '</td>';
        foreach (['user', 'click', 'search', 'train'] as $t) $o .= '<td class="num">' . ($v[$t] ?? 0 ?: '<span class="zero">0</span>') . '</td>';
        $o .= '</tr>';
    }
    return $o . '</table></div>';
}

// что искал сканер — словами, а не адресами (адреса остаются в summary.txt)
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

// длинные запросы: по пять на сайт, название сайта — только в первой строке
function dashLong(array $sites): string
{
    $o = ''; $min = longMin();
    foreach ($sites as $host => $s) {
        foreach (array_slice($s['longQueries']['rows'] ?? [], 0, 5) as $i => $r) {
            $page = $r['page'] !== null ? '<a href="https://' . h($host . $r['page']) . '" target="_blank" rel="noopener">' . h($r['page']) . '</a>' : '<span class="zero">—</span>';
            $o .= '<tr' . ($i === 0 && $o !== '' ? ' class="grp"' : '') . '><td>' . ($i === 0 ? '<b>' . h(siteName($host)) . '</b>' : '') . '</td><td>' . h($r['query']) . '</td>'
                . '<td class="num">' . $r['shows'] . '</td><td class="num">' . ($r['clicks'] ?: '<span class="zero">0</span>') . '</td><td class="num">' . h($r['position'] ?? '—') . '</td>'
                . '<td>' . $page . '</td><td>' . h(SOURCE_NAMES[$r['source']] ?? $r['source']) . '</td></tr>';
        }
    }
    if ($o === '') return '<p>Запросов от ' . plural($min, 'слова', 'слов', 'слов') . ' пока нет.</p>';
    return '<div class="scroll"><table class="long"><tr><th>Сайт</th><th>Запрос</th><th class="num">Показы</th><th class="num">Клики</th><th class="num">Место</th><th>Страница</th><th>Поисковик</th></tr>' . $o . '</table></div>'
        . '<p class="note">Запросы от ' . plural($min, 'слова', 'слов', 'слов') . ': так же люди спрашивают нейросети. Много показов и мало кликов — на странице стоит дать прямой ответ. Google — за 28 дней, Яндекс — за 7, Bing — за 35. Список неполный: редкие запросы поисковики не раскрывают.</p>';
}

function dashboardContent(array $sum): string
{
    // сайты из dashboardHide собираются как прежде, но на странице не показываются: ни карточкой, ни в общих цифрах, ни в изменениях
    $hide = Ctx::$config['dashboardHide'] ?? [];
    $sum['sites'] = array_diff_key($sum['sites'], array_flip($hide));
    $sum['changes'] = array_values(array_filter($sum['changes'] ?? [], fn($c) => !in_array($c['site'], $hide, true)));
    $o = '<h1>Индексация сайтов</h1>';

    $o .= '<section><h2>Сайты</h2><div class="grid">';
    foreach ($sum['sites'] as $host => $s) $o .= dashCard($host, $s);
    $o .= '</div></section>';

    $o .= '<section><h2>Нейросети за неделю</h2>' . dashAiTable($sum['sites']) . '</section>';

    $o .= '<section><h2>Запросы страниц роботами по дням, все сайты</h2>'
        . dashChart([['name' => 'Посещения', 'series' => TRAFFIC_SERIES, 'data' => seriesTraffic(array_keys($sum['sites']))]]) . '</section>';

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

    $o .= '<section><h2>Длинные запросы</h2>' . dashLong($sum['sites']) . '</section>';

    $o .= '<section><h2>Безопасность за неделю</h2>' . dashSecurity($sum['sites']) . '</section>';

    // «Что требует внимания» — внизу, только важное; остальные выводы остаются в summary.txt
    $att = array_filter($sum['attention'] ?? [], fn($a) => $a['level'] === 'high');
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
    if (!isset($sum['attention']) || !isset(reset($sum['sites'])['longQueries'])) { buildSummary(); $sum = readJson(Ctx::$data . '/summary.json'); }
    $out = getenv('COLLECTOR_DASH_OUT') ?: Ctx::$www . '/' . Ctx::$config['dashboard'] . '/index.html';
    if (!is_dir(dirname($out))) mkdir(dirname($out), 0755, true);
    // открытый текст на диск не пишется: в файл уходит только зашифрованная страница
    writeFileAtomic($out, lockPage(dashboardContent($sum), $keyFile), 0644);
    health('dashboard', null);
    say('дашборд: страница обновлена');
}
