<?php
// Выводы простыми словами: что требует внимания, что хорошего, когда роботы заходили в последний раз.
// Эти же выводы попадают в summary.json (attention), чтобы их читали и сессии, и дашборд.
declare(strict_types=1);
require_once __DIR__ . '/probe.php';

const MONTHS_RU = ['', 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

function siteName(string $host): string { return Ctx::$config['names'][$host] ?? $host; }

function humanDate(?string $d): string
{
    if (!$d) return 'ни разу';
    if ($d >= today()) return 'сегодня';
    if ($d === daysAgo(1)) return 'вчера';
    return (int) substr($d, 8, 2) . ' ' . MONTHS_RU[(int) substr($d, 5, 2)];
}

function plural(int $n, string $one, string $few, string $many): string
{
    $a = $n % 100; $b = $n % 10;
    return $n . ' ' . ($a >= 11 && $a <= 14 ? $many : ($b === 1 ? $one : ($b >= 2 && $b <= 4 ? $few : $many)));
}

// все сохранённые дни журнала сайта, от старых к новым
function logDays(string $host): array
{
    $out = [];
    foreach (glob(Ctx::$data . "/$host/logs/*.json") ?: [] as $f) { try { $j = readJson($f); } catch (Throwable $e) { say("журнал $host: " . $e->getMessage()); continue; } if (validDay($j) && isset($j['date']) && is_string($j['date'])) $out[$j['date']] = $j; else say("журнал $host: негодный день " . basename($f) . ', пропущен'); }
    ksort($out);
    return $out;
}

// разбивка переходов из summary.json: сервис → [tag, unsplit]; негодный вид читается как пустой и страницу не роняет
function clickSplit(mixed $split): array
{
    $out = [];
    foreach (is_array($split) ? $split : [] as $who => $v) {
        foreach (['tag', 'unsplit'] as $k) $out[$who][$k] = is_array($v) && isCount($v[$k] ?? null) ? $v[$k] : 0;
    }
    return $out;
}

// когда робот в последний раз запрашивал страницы сайта: сервис → дата
function lastSeen(array $days): array
{
    $seen = [];
    foreach ($days as $d => $j) foreach ($j['rows'] as $r) if ($r['type'] === 'index') $seen[$r['who']] = $d;
    return $seen;
}

// нейросети за последние 7 полных дней: сервис → [user, search, train, click]; страницы, которые читали по просьбе людей;
// и разбивка переходов: сервис → [tag — только по метке, unsplit — из дней без разбивки]
function aiWeek(array $days): array
{
    $from = daysAgo(7); $by = []; $pages = []; $split = [];
    foreach ($days as $d => $j) {
        if ($d < $from || $d >= today()) continue;
        foreach ($j['rows'] as $r) {
            if (!in_array($r['type'], ['user', 'search', 'train', 'click'], true)) continue;
            $who = in_array($r['who'], ['OpenAI', 'Anthropic'], true) ? ['OpenAI' => 'ChatGPT', 'Anthropic' => 'Claude'][$r['who']] : $r['who'];
            $by[$who][$r['type']] = ($by[$who][$r['type']] ?? 0) + $r['n'];
            if ($r['type'] === 'click') {
                $split[$who] ??= ['tag' => 0, 'unsplit' => 0];
                // дни прежней версии и негодное поле — «не разделено»
                if (isCount($r['tag'] ?? null) && $r['tag'] <= $r['n']) $split[$who]['tag'] += $r['tag'];
                else $split[$who]['unsplit'] += $r['n'];
            }
            if (in_array($r['type'], ['user', 'click'], true) && $r['path'] !== null) $pages[$r['path']] = ($pages[$r['path']] ?? 0) + $r['n'];
        }
    }
    arsort($pages);
    return [$by, array_slice($pages, 0, 8, true), $split];
}

// чужой трафик под именем робота заметен: от 50 запросов за неделю (прогон сканера даёт сотни, единичные подделки — фон)
// и не меньше пятой части запросов с этой подписью (у крупного сайта десятки подделок среди тысяч настоящих — не новость)
const FAKE_MIN = 50;
const FAKE_SHARE = 0.2;

function buildAttention(array $sites): array
{
    $items = [];
    $add = function (string $level, string $title, string $text) use (&$items) { $items[] = ['level' => $level, 'title' => $title, 'text' => $text]; };
    $names = fn(array $hosts) => implode(', ', array_map('siteName', $hosts));

    // сбор не работает — об этом первым делом
    $src = ['logs' => 'журналы хостинга', 'probe' => 'проба роботов нейросетей', 'google' => 'Google', 'yandex' => 'Яндекс', 'bing' => 'Bing'];
    foreach ($src as $k => $name) {
        $h = Ctx::$health[$k] ?? null;
        if ($h && empty($h['ok'])) $add('high', "Не собираются данные: $name", 'Причина: ' . ($h['error'] ?? 'неизвестна') . '. Цифры этого источника на странице могут быть старыми или пустыми.');
    }

    try { probeAttention($sites, $add); } catch (Throwable $e) { say('проба: сбой — ' . $e->getMessage()); }
    try { securityAttention($sites, $add); } catch (Throwable $e) { say('безопасность: сбой — ' . $e->getMessage()); }

    // Яндекс: сайт подтверждён, а страниц в поиске нет
    $empty = []; $was = [];
    foreach ($sites as $host => $s) {
        $y = $s['yandex'] ?? null;
        if (!$y || $y['status'] !== 'подтверждён' || $s['urls'] < 2 || ($y['searchable'] ?? null) !== 0) continue;
        $empty[] = $host;
        // битая история одного сайта не должна ронять выводы по всем: без неё просто нет строки «раньше было»
        try { $rows = readJson(Ctx::$data . "/$host/yandex/history.json", []); } catch (Throwable $e) { say("выводы $host: " . $e->getMessage()); $rows = []; }
        $hist = array_filter(array_map(fn($p) => is_array($p) ? ($p['inSearch'] ?? null) : null, is_array($rows) ? $rows : []));
        if ($hist) $was[] = siteName($host) . ' — ' . max($hist) . ' (' . humanDate(array_search(max($hist), $hist)) . ')';
    }
    if ($empty) {
        $add('high', 'Яндекс не показывает в поиске ни одной страницы: ' . $names($empty),
            'Так отвечает Яндекс Вебмастер. ' . ($was ? 'Раньше страницы в поиске были: ' . implode(', ', $was) . '. ' : '')
            . 'Стоит открыть кабинет Вебмастера и проверить живую выдачу: это может быть и настоящим исключением страниц, и задержкой данных.');
    }

    foreach ($sites as $host => $s) {
        $n = siteName($host);
        if (isset($s['google']) && $s['google']['notIndexed'] > 0) {
            $g = $s['google'];
            $share = $g['checked'] ? $g['notIndexed'] / $g['checked'] : 0;
            $add($share >= 0.3 ? 'high' : 'mid', "$n: Google не взял в индекс " . plural($g['notIndexed'], 'страницу', 'страницы', 'страниц') . " из {$g['checked']}",
                'Google знает об этих страницах, но в поиске их нет. Список — в карточке сайта. Чаще всего помогают ссылки на страницу с других страниц сайта и время.');
        }
        $b = $s['bing'] ?? null;
        if ($b && $b['status'] === 'подтверждён' && $b['checked'] >= 10 && $b['crawled'] === 0) {
            $add('mid', "$n: Bing не обошёл ни одной страницы", "Проверено {$b['checked']} адресов, Bing не заходил ни на один. Через Bing страницы находят Copilot и ChatGPT, поэтому это важно для нейросетей.");
        }
        foreach (['yandex' => 'Яндекс Вебмастер', 'bing' => 'Bing Webmaster'] as $k => $cab) {
            if (($s[$k]['status'] ?? 'подтверждён') !== 'подтверждён') $add('mid', "$n: сайта нет в кабинете «{$cab}»", 'Пока сайт не добавлен и не подтверждён, данных по нему не будет. Добавить его — отдельное поручение, сборщик сам ничего не добавляет.');
        }
        if (!empty($s['logs']['distrust'])) {
            $add('mid', "$n: адресам журнала доверять нельзя — роботы посчитаны по подписи",
                'Ни один запрос робота не пришёл с подтверждённого адреса. ' . (!empty(Ctx::$health['ranges']['blind'])
                    ? 'Часть списков адресов не загружена или просрочена (строка «списки адресов роботов» в здоровье сборщика): подтвердить настоящих роботов нечем.'
                    : 'Обычно это прокси или CDN перед сайтом: проверить, какой адрес хостинг пишет в журнал.') . ' Заходы роботов по этому сайту могут быть завышены чужими.');
        }
        $foreign = [];
        foreach ($s['logs']['verify'] ?? [] as $sig => $v) {
            if ($v['fake'] >= FAKE_MIN && $v['fake'] >= FAKE_SHARE * array_sum($v)) $foreign[$sig] = $v['fake'];
        }
        if ($foreign) {
            arsort($foreign);
            $add('mid', "$n: под именем роботов приходит чужой трафик за неделю — " . implode(', ', array_map(fn($k, $v) => "$k: " . plural($v, 'запрос', 'запроса', 'запросов'), array_keys($foreign), $foreign)),
                'Под чужой подписью — это либо адрес не из списка владельца робота, либо запрос служебного файла, как у сканера. В заходы роботов они не идут; сборщик никого не блокирует.');
        }
        // поисковый робот давно не заходил (только если журналов хватает, чтобы судить)
        if ($s['logs']['history'] >= 5) {
            foreach (['Google', 'Яндекс'] as $bot) {
                $last = $s['logs']['lastSeen'][$bot] ?? null;
                if ($last === null || $last < daysAgo(5)) {
                    $foreign = $bot === 'Google' ? ($s['logs']['verify']['Googlebot']['fake'] ?? 0) : 0;
                    $add('mid', "$n: робот «{$bot}» не читал страницы " . ($last ? 'с ' . humanDate($last) : "за все {$s['logs']['history']} дней журналов"),
                        'Пока робот не заходит, новые и изменённые страницы в этот поиск не попадут.'
                        . ($foreign ? " Под чужой подписью Googlebot за неделю было запросов: $foreign — в заходы они не идут." : ''));
                }
            }
        }
    }

    // хорошие новости
    $in = count(array_filter(Ctx::$changes, fn($c) => str_contains($c['what'], 'вошла в индекс') || str_contains($c['what'], 'появилась в поиске') || str_contains($c['what'], 'обойдена')));
    if ($in) $add('good', 'За последний сбор в поиск добавилось: ' . plural($in, 'страница', 'страницы', 'страниц'), 'Какие именно — в разделе «Что изменилось».');
    foreach ($sites as $host => $s) {
        $user = array_sum(array_map(fn($v) => ($v['user'] ?? 0), $s['logs']['ai']));
        $click = array_sum(array_map(fn($v) => ($v['click'] ?? 0), $s['logs']['ai']));
        $split = clickSplit($s['logs']['aiSplit'] ?? null);
        $mark = array_filter(['только по метке' => array_sum(array_column($split, 'tag')), 'не разделено' => array_sum(array_column($split, 'unsplit'))]);
        // все переходы из старых дней — разбивать нечего, вывод остаётся как был
        if (empty($mark['только по метке']) && ($mark['не разделено'] ?? 0) >= $click) $mark = [];
        $mark = implode(', ', array_map(fn($k, $v) => "$k: $v", array_keys($mark), $mark));
        if ($user >= 10 || $click >= 1) {
            $add('good', siteName($host) . ': нейросети открывали страницы по просьбе людей ' . plural($user, 'раз', 'раза', 'раз') . ' за неделю'
                . ($click ? ', людей перешло из ответов: ' . $click . ($mark !== '' ? " ($mark)" : '') : '') . (!empty($s['logs']['distrust']) ? ' (по подписи, адреса не сверены)' : ''), 'Это значит, что сайт попадает в ответы нейросетей на живые вопросы.');
        }
    }
    usort($items, fn($a, $b) => array_search($a['level'], ['high', 'mid', 'good']) <=> array_search($b['level'], ['high', 'mid', 'good']));
    return $items;
}
