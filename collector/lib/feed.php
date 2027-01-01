<?php
// Сводка по одному сайту для чужой панели ("feed": true в siteOptions): feed/<хост>.json, отдаёт web/feed.php по токену.
// Только агрегаты этого хоста: без других сайтов, текстов ошибок, ключей и IP. Формат меняется только вместе с принимающей
// стороной: приёмник вправе отбросить файл с любым лишним или неверным полем целиком.
declare(strict_types=1);

const FEED_FORMAT = 'collector-indexing-feed';
const FEED_DAYS = 90;

function feedNumber(mixed $v): ?int
{
    return is_int($v) || is_float($v) ? max(0, (int) round($v)) : null;
}

function feedPath(mixed $p): bool
{
    return is_string($p) && str_starts_with($p, '/') && !str_contains($p, '?') && !str_contains($p, '#') && mb_strlen($p) <= 300;
}

function feedEngine(string $name, array $s): array
{
    $numbers = [
        'google' => ['checked', 'indexed', 'notIndexed', 'unchecked', 'impressions28', 'clicks28'],
        'yandex' => ['searchable', 'excluded', 'sqi', 'shows7', 'clicks7'],
        'bing' => ['checked', 'crawled', 'unchecked', 'inIndex', 'impressions', 'clicks'],
    ][$name];
    // date — день самой цифры, а не опроса: у подтверждённого в Bing это день последней точки статистики обхода (отстаёт).
    // Яндекс отдаёт число в поиске текущим значением без своей даты — день опроса и есть день цифры
    $date = $name === 'bing' && $s['status'] === 'подтверждён' ? ($s['inIndexDate'] ?? null) : ($s['date'] ?? null);
    $out = $name === 'google' ? [] : ['status' => $s['status'], 'date' => $date];
    foreach ($numbers as $k) if (array_key_exists($k, $s)) $out[$k] = feedNumber($s[$k]);
    if ($name === 'google') {
        $coverage = [];
        foreach (array_slice($s['coverage'], 0, 40, true) as $reason => $n) $coverage[mb_substr((string) $reason, 0, 200)] = feedNumber($n);
        $out['coverage'] = (object) $coverage;
        $out['notIndexedPaths'] = array_slice(array_values(array_filter($s['notIndexedPaths'], 'feedPath')), 0, 40);
        $out['statsTo'] = $s['statsTo'];
    }
    return $out;
}

function feedSeries(string $host, string $engine, string $field): object
{
    $out = [];
    foreach (readJson(Ctx::$data . "/$host/$engine/history.json", []) as $day => $point) {
        if ($day >= daysAgo(FEED_DAYS) && $day <= today() && ($v = feedNumber($point[$field] ?? null)) !== null) $out[$day] = $v;
    }
    ksort($out);
    return (object) $out;
}

function feedOf(string $host, array $sum): array
{
    // состояние источника — по этому хосту, а не по всему сбору; записи ещё нет — сбоя не было
    $sources = [];
    foreach (['google', 'yandex', 'bing'] as $k) {
        $h = $sum['health'][$k]['hosts'][$host] ?? null;
        $sources[$k] = ['ok' => $h === null || !empty($h['ok']), 'lastOk' => $h['lastOk'] ?? null];
    }
    // «не опрашивается»: раздела google у такого сайта в файле нет, поле state приёмник пока пропускает.
    // lastOk — время сводки: с пустым панель поднимает тревогу «старые данные Google»
    if (googleOff($host)) $sources['google'] = ['ok' => true, 'lastOk' => $sum['generated'], 'state' => 'не опрашивается'];
    $site = $sum['sites'][$host];
    $one = ['urls' => $site['urls']];
    foreach (['google', 'yandex', 'bing'] as $k) if (isset($site[$k])) $one[$k] = feedEngine($k, $site[$k]);
    $one['history'] = ['google' => googleOff($host) ? new stdClass() : feedSeries($host, 'google', 'indexed'), 'yandex' => feedSeries($host, 'yandex', 'inSearch'),
        'bing' => feedSeries($host, 'bing', 'inIndex')];
    $changes = [];
    foreach ($sum['changes'] as $c) {
        if ($c['site'] !== $host || !feedPath($c['path'])) continue;
        $changes[] = ['site' => $host, 'source' => $c['source'], 'path' => $c['path'], 'what' => mb_substr($c['what'], 0, 300)];
    }
    return ['format' => FEED_FORMAT, 'version' => 1, 'generated' => $sum['generated'], 'sources' => $sources,
        'hosts' => [$host => $one], 'changes' => array_slice($changes, 0, 2000)];
}

function buildFeeds(array $sum): void
{
    $dir = getenv('COLLECTOR_FEED') ?: Ctx::$home . '/feed';
    // признак снят или сайт убран из списка — его файл удаляется, иначе прежний токен продолжал бы получать последнюю сводку
    foreach (glob("$dir/*.json") ?: [] as $file) {
        $name = basename($file, '.json');
        if (!in_array($name, Ctx::$config['sites'], true) || !feedOn($name)) {
            if (@unlink($file)) say("выгрузка для панели: $name больше не выгружается, файл удалён");
        }
    }
    foreach (Ctx::$config['sites'] as $host) {
        if (!feedOn($host)) continue;
        // цифры сайта не обновились (сводка взяла прежние) или сайта в сводке нет — прежний файл выгрузки остаётся как есть:
        // его generated честно показывает приёмнику, что данные старые
        if (in_array($host, $sum['stale'] ?? [], true) || !is_array($sum['sites'][$host] ?? null)) {
            say("выгрузка для панели: $host не обновлён — данные сайта в этой сводке не пересчитаны");
            continue;
        }
        try {
            writeJson("$dir/$host.json", feedOf($host, $sum));
            say("выгрузка для панели: feed/$host.json");
        } catch (Throwable $e) {
            say("выгрузка для панели: $host — сбой, прежний файл оставлен: " . $e->getMessage());
        }
    }
}
