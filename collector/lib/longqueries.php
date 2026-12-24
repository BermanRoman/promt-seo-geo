<?php
// Длинные запросы: вопросы целой фразой, по которым сайт уже показывается в поиске. Так же люди спрашивают нейросети,
// поэтому это список вопросов, на которые странице стоит отвечать прямо. Число слов — longQueryWords в sites.json (по умолчанию 6).
// Источники: Google за 28 дней (со страницей), Яндекс за 7 дней, Bing за 35 дней. Только чтение уже собранного.
declare(strict_types=1);

function longMin(): int { return max(2, (int) (Ctx::$config['longQueryWords'] ?? 6)); }

function wordCount(string $query): int { return count(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY)); }

// длинные запросы Bing: запрос → [shows, clicks, pos (сумма мест по показам), posShows]. Bing отдаёт запрос отдельной строкой на каждую дату.
function bingLong(string $host): array
{
    $min = longMin(); $out = [];
    foreach (readJson(Ctx::$data . "/$host/bing/latest.json", [])['queries'] ?? [] as $r) {
        // строка без даты остаётся: возраст неизвестен, но показы настоящие
        if (wordCount($r['key']) < $min || !$r['impressions'] || (($r['date'] ?? '') !== '' && $r['date'] < daysAgo(35))) continue;
        $b = $out[$r['key']] ?? ['shows' => 0, 'clicks' => 0, 'pos' => 0.0, 'posShows' => 0];
        $b['shows'] += $r['impressions']; $b['clicks'] += $r['clicks'];
        if ($r['position'] !== null) { $b['pos'] += (float) $r['position'] * $r['impressions']; $b['posShows'] += $r['impressions']; }
        $out[$r['key']] = $b;
    }
    return $out;
}

// есть ли по сайту хоть один собранный источник запросов
function longCollected(string $host): bool
{
    $dir = Ctx::$data . "/$host";
    return is_file("$dir/google/long.json") || isset(readJson("$dir/yandex/latest.json", [])['queries']) || isset(readJson("$dir/bing/latest.json", [])['queries']);
}

// строки по убыванию показов: source, query, shows, clicks, position, page (страница известна только у Google)
function longQueries(string $host): array
{
    $dir = Ctx::$data . "/$host"; $min = longMin(); $rows = [];
    $g = readJson("$dir/google/long.json", []);
    // данные Google отстают на три дня; если период кончился раньше чем 13 дней назад, сбор не шёл дней десять — за свежее не выдаём
    if (($g['period'][1] ?? '') >= daysAgo(13)) foreach ($g['rows'] ?? [] as $r) {
        if (wordCount($r['query']) >= $min) $rows[] = ['source' => 'google'] + $r;
    }
    $y = readJson("$dir/yandex/latest.json", [])['queries'] ?? [];
    foreach (isset($y['error']) ? [] : $y as $r) {
        if (wordCount($r['query']) >= $min && $r['shows'] > 0) $rows[] = ['source' => 'yandex', 'query' => $r['query'], 'page' => null, 'shows' => $r['shows'], 'clicks' => $r['clicks'], 'position' => $r['position']];
    }
    $bing = bingLong($host);
    // Bing отдаёт основному домену и запросы его поддоменов: у основного остаются только те, которых нет у поддоменов из списка
    foreach (Ctx::$config['sites'] as $other) if (str_ends_with($other, ".$host")) $bing = array_diff_key($bing, bingLong($other));
    foreach ($bing as $query => $b) {
        $rows[] = ['source' => 'bing', 'query' => (string) $query, 'page' => null, 'shows' => $b['shows'], 'clicks' => $b['clicks'], 'position' => $b['posShows'] ? round($b['pos'] / $b['posShows'], 1) : null];
    }
    usort($rows, fn($a, $b) => [$b['shows'], $a['clicks'], $a['query']] <=> [$a['shows'], $b['clicks'], $b['query']]);
    return $rows;
}
