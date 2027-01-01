<?php
// Заходы роботов по журналам доступа: поисковые роботы и роботы нейросетей, переходы людей из ответов нейросетей.
// Правила приватности автора (как в llm-visits.mjs): в файлах только агрегаты — без IP, сырых строк и параметров запросов.
// Разные адреса считаются числом за день и живут только в памяти прогона. Пути страниц — только у ответов 200; блок security хранит и адреса попыток взлома (без параметров).
// Роботы определяются по User-Agent (его можно подделать), а где владелец публикует адреса — сверяются по ним (ranges.php):
// запрос под чужой подписью (не тот адрес или путь сканера) в заходы робота не идёт. Запрос робота не равен визиту человека, индексации или цитированию.
declare(strict_types=1);
require_once __DIR__ . '/probe.php';

// [подпись в User-Agent, сервис, тип]. Порядок важен: точная подпись раньше общей.
// user — нейросеть читает страницу во время разговора с человеком; search — индекс для ответов с поиском;
// train — сбор для обучения; index — робот обычного поисковика; misc — общий робот без ясной цели.
const AGENTS = [
    ['ChatGPT-User', 'ChatGPT', 'user'], ['OAI-SearchBot', 'ChatGPT', 'search'], ['GPTBot', 'OpenAI', 'train'],
    ['Perplexity-User', 'Perplexity', 'user'], ['PerplexityBot', 'Perplexity', 'search'],
    ['Claude-User', 'Claude', 'user'], ['Claude-SearchBot', 'Claude', 'search'], ['ClaudeBot', 'Anthropic', 'train'],
    ['MistralAI-User', 'Mistral', 'user'], ['DuckAssistBot', 'DuckDuckGo AI', 'user'],
    ['YandexAdditional', 'Алиса/Нейро', 'search'],
    ['GoogleOther', 'Google (GoogleOther)', 'misc'],
    ['Google-Extended', 'Google AI', 'train'],
    ['meta-externalagent', 'Meta AI', 'train'], ['Applebot-Extended', 'Apple AI', 'train'],
    ['Amazonbot', 'Amazon', 'train'], ['Bytespider', 'ByteDance', 'train'], ['CCBot', 'Common Crawl', 'train'],
    ['Google-InspectionTool', 'Google', 'index'], ['Googlebot', 'Google', 'index'],
    ['YandexBot', 'Яндекс', 'index'], ['YandexRenderResourcesBot', 'Яндекс', 'index'], ['YandexMobileBot', 'Яндекс', 'index'],
    ['YandexImages', 'Яндекс', 'index'], ['YandexWebmaster', 'Яндекс', 'index'],
    ['bingbot', 'Bing', 'index'], ['BingPreview', 'Bing', 'index'],
    ['Applebot', 'Apple', 'index'], ['DuckDuckBot', 'DuckDuckGo', 'index'], ['Mail.RU_Bot', 'Mail.ru', 'index'],
];
// Хост реферера (сам домен или поддомен) → сервис
const SOURCE_HOSTS = [
    'chatgpt.com' => 'ChatGPT', 'chat.openai.com' => 'ChatGPT', 'perplexity.ai' => 'Perplexity', 'claude.ai' => 'Claude',
    'gemini.google.com' => 'Gemini', 'copilot.microsoft.com' => 'Copilot', 'alice.yandex.ru' => 'Алиса',
    'chat.deepseek.com' => 'DeepSeek', 'giga.chat' => 'GigaChat', 'grok.com' => 'Grok',
];
const UTM_SHORT = [
    'chatgpt' => 'ChatGPT', 'openai' => 'ChatGPT', 'perplexity' => 'Perplexity', 'claude' => 'Claude', 'gemini' => 'Gemini',
    'copilot' => 'Copilot', 'alice' => 'Алиса', 'deepseek' => 'DeepSeek', 'gigachat' => 'GigaChat', 'grok' => 'Grok',
];
const SERVICE_FILES = ['/robots.txt', '/llms.txt', '/llms-full.txt', '/sitemap.xml', '/sitemap-index.xml', '/sitemap-0.xml'];
const NOT_HUMAN = '~bot|crawl|spider|curl|wget|python|scrapy|headless|okhttp|go-http|java/|libwww|monitor|preview|scan|fetch|http-?client|facebookexternalhit|whatsapp|telegram~i';
// 3 — добавлен блок security; 4 — в нём узнаётся заглушка входа хостинга; 5 — люди считаются только с загрузкой оформления;
// 6 — сверка роботов по адресам (блок verify), чужие подписи не в счёте, filesMiss — служебные файлы с ответом 404.
// 7 — у строк переходов людей поле tag: сколько из них только по метке, без реферера нейросети; в переходы идут только
// ответы 200 и 304 не от программ (NOT_HUMAN), поэтому с рядами прежних версий их напрямую не сравнить
// Дни версий ниже 6, которых в журналах уже нет, остаются как есть: без verify они читаются как посчитанные «по подписи»
const LOG_VERSION = 7;
const PEOPLE_VERSION = 5;
// столько разных путей на день и тип хранится поимённо, остальные — в строке без пути: поток выдуманных адресов не раздувает файл дня
const LOG_PATHS_CAP = 2000;
const ASSET = '~\.(css|js|mjs|woff2?|ttf|png|jpe?g|webp|avif|svg|gif|ico)$~i';
const MONTHS = ['Jan' => '01', 'Feb' => '02', 'Mar' => '03', 'Apr' => '04', 'May' => '05', 'Jun' => '06',
    'Jul' => '07', 'Aug' => '08', 'Sep' => '09', 'Oct' => '10', 'Nov' => '11', 'Dec' => '12'];

function agentOf(string $ua): ?array
{
    foreach (AGENTS as $a) if (stripos($ua, $a[0]) !== false) return $a;
    return null;
}

// Человек пришёл из ответа нейросети: хост реферера или utm_source. Вхождение строки в путь не считается.
// [сервис, только по метке]. Метка остаётся в ссылке, скопированной из ответа и вставленной куда угодно,
// поэтому переход без реферера нейросети считается отдельно.
function aiSource(string $target, string $referer): ?array
{
    $h = parse_url($referer, PHP_URL_HOST);
    if (is_string($h)) {
        $h = preg_replace('/^www\./', '', strtolower($h));
        foreach (SOURCE_HOSTS as $s => $name) if ($h === $s || str_ends_with($h, ".$s")) return [$name, false];
    }
    $q = strpos($target, '?');
    if ($q !== false) {
        // без parse_str: на тысячах параметров он сыплет предупреждениями с путём на сервере
        $v = '';
        foreach (explode('&', explode('#', substr($target, $q + 1))[0]) as $pair) {
            $kv = explode('=', $pair, 2);
            if (urldecode($kv[0]) === 'utm_source') $v = strtolower(trim(urldecode($kv[1] ?? '')));
        }
        $name = $v !== '' ? (SOURCE_HOSTS[$v] ?? UTM_SHORT[$v] ?? null) : null;
        if ($name !== null) return [$name, true];
    }
    return null;
}

// подпись робота на пути со служебным «точечным» именем (/.env, /.git/config) — сканер, а не робот
function scannerPath(string $path): bool
{
    return (bool) preg_match('~/\.(?!well-known(?:/|$))~', rawurldecode($path));
}

// счётчики заходов роботов: сам день или отложенные запросы подписи, чей адрес не из списка
function emptyBots(): array { return ['total' => 0, 'rows' => [], 'ips' => [], 'other' => [], 'files' => [], 'filesMiss' => []]; }

// отложенное возвращается в день, когда журналу сайта нельзя доверять
function mergeBots(array &$f, array $b): void
{
    $f['total'] += $b['total'];
    foreach ($b['rows'] as $k => $r) {
        if (!isset($f['rows'][$k])) { $f['rows'][$k] = $r; continue; }
        $f['rows'][$k]['n'] += $r['n'];
        $f['rows'][$k]['ok'] += $r['ok'];
    }
    foreach ($b['ips'] as $k => $ips) $f['ips'][$k] = ($f['ips'][$k] ?? []) + $ips;
    foreach ($b['other'] as $k => $n) $f['other'][$k] = ($f['other'][$k] ?? 0) + $n;
    foreach (['files', 'filesMiss'] as $key) foreach ($b[$key] as $p => $by) foreach ($by as $k => $n) $f[$key][$p][$k] = ($f[$key][$p][$k] ?? 0) + $n;
}

function isCount(mixed $n): bool { return is_int($n) && $n >= 0 && $n < 1000000000; }

function agentNames(): array { return array_column(AGENTS, null, 0); }

// блок verify сохранённого дня; null — блока нет или он испорчен (день читается как несверенный). Чужие имена отбрасываются
function savedVerify(mixed $day): ?array
{
    $v = is_array($day) ? ($day['verify'] ?? null) : null;
    if (!is_array($v)) return null;
    $out = [];
    foreach (array_intersect_key($v, agentNames()) as $sig => $c) {
        foreach (['ok', 'fake', 'none'] as $k) {
            if (!is_array($c) || !isCount($c[$k] ?? null)) return null;
            $out[$sig][$k] = $c[$k];
        }
    }
    return $out;
}

// files или filesMiss сохранённого дня: только служебные файлы, подписи из таблицы и целые числа
function savedFiles(mixed $day, string $block): array
{
    $out = [];
    $files = is_array($day) && is_array($day[$block] ?? null) ? $day[$block] : [];
    foreach (array_intersect_key($files, array_flip(SERVICE_FILES)) as $path => $by) {
        if (!is_array($by)) continue;
        foreach (array_intersect_key($by, agentNames()) as $sig => $n) if (isCount($n)) $out[$path][$sig] = $n;
    }
    return $out;
}

// отпечаток условий, при которых сверялся сохранённый день: у каждой подписи — свой (у перенесённых чисел он прежний)
function savedCond(mixed $day): array
{
    $c = is_array($day) && is_array($day['cond'] ?? null) ? $day['cond'] : [];
    $lists = [];
    foreach (is_array($c['lists'] ?? null) ? array_intersect_key($c['lists'], agentNames()) : [] as $sig => $p) {
        if (is_array($p) && is_bool($p['trust'] ?? null) && is_string($p['list'] ?? null) && is_string($p['extra'] ?? null)) {
            $lists[$sig] = ['trust' => $p['trust'], 'list' => $p['list'], 'extra' => $p['extra']];
        }
    }
    ksort($lists);
    return ['trust' => ($c['trust'] ?? null) !== false, 'lists' => $lists];
}

// сохранённый день годен для чтения: иначе один испорченный файл отключал бы сводку и блок безопасности сайта
function validDay(mixed $j): bool
{
    if (!is_array($j) || !is_int($j['lines'] ?? null) || !is_array($j['rows'] ?? null) || !is_array($j['status'] ?? []) || !is_int($j['status']['5xx'] ?? 0)) return false;
    foreach ($j['rows'] as $r) {
        if (!is_array($r) || !is_string($r['who'] ?? null) || !is_string($r['ua'] ?? null) || !is_string($r['type'] ?? null) || !isCount($r['n'] ?? null)
            || !array_key_exists('path', $r) || !(is_string($r['path']) || $r['path'] === null)) return false;
    }
    if (isset($j['people']) && ($j['v'] ?? 1) >= PEOPLE_VERSION && !is_int($j['visitors'] ?? null)) return false;
    if (!array_key_exists('security', $j)) return true;   // дни до появления блока
    $s = $j['security'];
    if (!is_array($s) || !is_int($s['probes'] ?? null)) return false;
    foreach (['paths', 'open', 'fake'] as $k) if (!is_array($s[$k] ?? null) || array_filter($s[$k], fn($n) => !is_int($n))) return false;
    return true;
}

// прежние числа подписи переносятся в пересчитанный день: списка сейчас нет или новый список дал бы меньше подтверждённых
function keepChecked(array $new, array $old, array $lost): array
{
    $gone = array_flip($lost);
    $rows = array_filter($new['rows'], fn($r) => !isset($gone[$r['ua']]));
    foreach (is_array($old['rows'] ?? null) ? $old['rows'] : [] as $r) {
        if (is_array($r) && is_string($r['ua'] ?? null) && isset($gone[$r['ua']]) && isCount($r['n'] ?? null)) $rows[] = $r;
    }
    usort($rows, fn($a, $b) => $b['n'] <=> $a['n']);
    $new['rows'] = $rows;
    $was = ['verify' => savedVerify($old) ?? [], 'files' => savedFiles($old, 'files'), 'filesMiss' => savedFiles($old, 'filesMiss')];
    foreach ($lost as $sig) {
        unset($new['other'][$sig], $new['verify'][$sig]);
        if (isCount($old['other'][$sig] ?? null)) $new['other'][$sig] = $old['other'][$sig];
        if (isset($was['verify'][$sig])) $new['verify'][$sig] = $was['verify'][$sig];
        foreach (['files', 'filesMiss'] as $block) {
            foreach (SERVICE_FILES as $path) {
                unset($new[$block][$path][$sig]);
                if (isset($was[$block][$path][$sig])) $new[$block][$path][$sig] = $was[$block][$path][$sig];
                if (empty($new[$block][$path])) unset($new[$block][$path]);
            }
        }
        $key = agentNames()[$sig][1] . '|' . agentNames()[$sig][2];
        unset($new['uniq'][$key]);
        if (isCount($old['uniq'][$key] ?? null)) $new['uniq'][$key] = $old['uniq'][$key];
    }
    ksort($new['verify']);
    $new['total'] = array_sum(array_column($rows, 'n')) + array_sum($new['other']);
    return $new;
}

function parseLogFile(string $file, array &$days, array &$seen, array $paths, string $host, array $ranges = []): void
{
    $allow = securityAllow($host);
    $fh = gzopen($file, 'rb');   // читает и сжатые ротации, и обычный текущий журнал
    if (!$fh) throw new RuntimeException('не читается ' . basename($file));
    $re = '/^(\S+) \S+ \S+ \[(\d+)\/(\w+)\/(\d+):(\d\d:\d\d:\d\d)[^\]]*\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+) "([^"]*)" "([^"]*)"/';
    while (($l = gzgets($fh)) !== false) {
        $match = preg_match($re, $l, $m);
        // собственная проба сборщика не считается никем — но не больше потолка в день: сверх него это чужой поток под её видом
        if ($match && isProbeRequest($m[6], $m[7], $m[11])) {
            $key = "$m[4]-$m[3]-$m[2]";
            $seen['probe'][$key] = ($seen['probe'][$key] ?? 0) + 1;
            if ($seen['probe'][$key] <= PROBE_LOG_CAP) continue;
        }
        $seen['lines']++;
        if (!$match || !isset(MONTHS[$m[3]])) continue;
        $seen['parsed']++;
        $d = sprintf('%s-%s-%02d', $m[4], MONTHS[$m[3]], (int) $m[2]);
        $t = $m[5];
        if (!isset($days[$d])) $days[$d] = ['lines' => 0, 'first' => $t, 'last' => $t, 'status' => [], 'people' => 0, 'visitors' => [], 'security' => emptySecurity(), 'verify' => [], 'held' => [], 'paths' => []] + emptyBots();
        $f = &$days[$d];
        $f['lines']++;
        if ($t < $f['first']) $f['first'] = $t;
        if ($t > $f['last']) $f['last'] = $t;
        $cls = $m[8][0] . 'xx';
        $f['status'][$cls] = ($f['status'][$cls] ?? 0) + 1;
        $target = $m[7];
        $path = explode('#', explode('?', $target)[0])[0];
        $ua = $m[11];
        countSecurity($f['security'], $path, (int) $m[8], $ua, $allow, isLoginStub($host, $path, $target, (int) $m[9]));
        $page = $m[6] === 'GET' && str_ends_with($path, '/');
        $a = agentOf($ua);   // подпись робота — не переход человека, даже с меткой или реферером нейросети
        // переход человека — открытая страница (200 или 304) и тот же отсев программ, что при счёте людей
        $src = $page && !$a && ($m[8] === '200' || $m[8] === '304') && strlen($ua) > 20 && !preg_match(NOT_HUMAN, $ua) ? aiSource($target, $m[10]) : null;
        // сверка: ok — адрес из списка владельца, none — списка нет, fake — чужой адрес или путь сканера
        $held = null;
        if ($a) {
            $sig = $a[0];
            $scan = scannerPath($path);
            $in = !$scan && isset($ranges[$sig]) ? inRanges($m[1], $ranges[$sig]) : null;
            $verdict = $scan ? 'fake' : ($in === null ? 'none' : ($in ? 'ok' : 'fake'));
            $f['verify'][$sig] ??= ['ok' => 0, 'fake' => 0, 'none' => 0];
            $f['verify'][$sig][$verdict]++;
            if ($in !== null) $seen[$verdict] = ($seen[$verdict] ?? 0) + 1;   // доверие к адресам журнала — по сайту
            if ($scan) { unset($f); continue; }   // сканер не робот и не человек
            if ($verdict === 'fake') $held = $sig;
        }
        if (!$page) {
            // браузер человека вместе со страницей грузит оформление (стили, шрифты, картинки); скрипт с подписью браузера берёт только HTML
            if ($m[6] === 'GET' && ($m[8] === '200' || $m[8] === '304') && preg_match(ASSET, $path) && strlen($ua) > 20 && !preg_match(NOT_HUMAN, $ua) && !$a) $seen['assets'][$host][$m[1]] = true;
            // не страницы: только число по роботу; служебные файлы (robots, llms, карты) — отдельно
            if ($a) {
                if ($held !== null) { $f['held'][$held] ??= emptyBots(); $bots = &$f['held'][$held]; } else $bots = &$f;
                $bots['total']++;
                $bots['other'][$a[0]] = ($bots['other'][$a[0]] ?? 0) + 1;
                if ($m[6] === 'GET' && in_array($path, SERVICE_FILES, true)) {
                    $bots['files'][$path][$a[0]] = ($bots['files'][$path][$a[0]] ?? 0) + 1;
                    if ($m[8] === '404') $bots['filesMiss'][$path][$a[0]] = ($bots['filesMiss'][$path][$a[0]] ?? 0) + 1;
                }
                unset($bots);
            }
            unset($f);
            continue;
        }
        $rec = null;
        if ($src !== null) $rec = [$src[0], 'browser', 'click'];
        elseif ($a) $rec = [$a[1], $a[0], $a[2]];
        if ($rec === null) {
            // люди — оценка по журналу: успешное открытие страницы из карты сайта не роботом; в счёт идут только посетители,
            // которые за срок журналов загрузили и оформление (см. collectLogs). Точнее считает Метрика
            if ($m[8] === '200' && isset($paths[$path]) && strlen($ua) > 20 && !preg_match(NOT_HUMAN, $ua)) $f['visitors'][$m[1]] = ($f['visitors'][$m[1]] ?? 0) + 1;
            unset($f);
            continue;
        }
        if ($held !== null) { $f['held'][$held] ??= emptyBots(); $bots = &$f['held'][$held]; } else $bots = &$f;
        $bots['total']++;
        $ok = $m[8] === '200' || ($src !== null && $m[8] === '304') ? 1 : 0;
        $p = $ok && strlen($path) <= 200 ? $path : null;   // путь строки с ответом не 200 — null («прочие»)
        if ($p !== null && !isset($f['paths'][$rec[2]][$p])) {
            if (count($f['paths'][$rec[2]] ?? []) >= LOG_PATHS_CAP) $p = null;
            else $f['paths'][$rec[2]][$p] = true;
        }
        $key = "$rec[0]|$rec[1]|$rec[2]|" . ($p ?? '');
        if (!isset($bots['rows'][$key])) $bots['rows'][$key] = ['who' => $rec[0], 'ua' => $rec[1], 'type' => $rec[2], 'path' => $p, 'ok' => 0, 'n' => 0];
        $bots['rows'][$key]['n']++;
        $bots['rows'][$key]['ok'] += $ok;
        if ($src !== null) $bots['rows'][$key]['tag'] = ($bots['rows'][$key]['tag'] ?? 0) + (int) $src[1];
        $bots['ips']["$rec[0]|$rec[2]"][$m[1]] = true;
        unset($bots, $f);
    }
    gzclose($fh);
}

// один день сайта: 'kept' — сохранённый полнее, 'same' — пересчитывать нечего, 'updated' — записан
function writeDay(string $host, string $d, array $f, bool $trust, array $prints): string
{
    $store = Ctx::$data . "/$host/logs/$d.json";
    $old = readJson($store);
    if ($old !== null && !is_array($old)) throw new RuntimeException("испорчен файл дня $d");
    // свежий день заменяет сохранённый, только если покрывает не меньший интервал и строк не меньше:
    // старейший файл ротации может начинаться с середины дня
    if ($old && !($f['first'] <= ($old['first'] ?? '') && $f['last'] >= ($old['last'] ?? '') && $f['lines'] >= ($old['lines'] ?? 0))) return 'kept';
    $same = $old && ($old['lines'] ?? null) === $f['lines'] && ($old['last'] ?? null) === $f['last'];
    $was = savedCond($old);
    $saved = $same && validDay($old) ? savedVerify($old) : null;   // сверка того же самого дня
    // пропавшим считается только официальный список: убранный владельцем extraRanges — его решение, день пересчитывается без него
    $lost = $saved === null ? [] : array_keys(array_intersect_key(array_diff_key($was['lists'], $prints), RANGE_BOTS));
    // записанный при доверии день не уходит «в по подписи» из-за того, что сейчас нет списка
    if ($lost && $was['trust']) $trust = true;
    if (!$trust) {
        foreach ($f['held'] as $sig => $b) {
            mergeBots($f, $b);
            $f['verify'][$sig]['fake'] -= $b['total'];   // пути сканеров остаются чужими
            $f['verify'][$sig]['none'] += $b['total'];
        }
    }
    $lists = [];
    foreach ($prints as $sig => $p) $lists[$sig] = ['trust' => $trust] + $p;
    foreach ($lost as $sig) $lists[$sig] = $was['lists'][$sig];
    ksort($lists);
    // перенесённые из недоверия числа оставляют дню пометку недоверия, пока их не пересчитают
    $cond = ['trust' => $trust && !array_filter($lost, fn($sig) => !$was['lists'][$sig]['trust']), 'lists' => $lists];
    // день не изменился и сверялся бы так же
    if ($saved !== null && ($old['v'] ?? 1) >= LOG_VERSION && $cond === $was) return 'same';
    // владелец задним числом убрал адрес из списка: на момент запроса он там был, подтверждённое не отнимается.
    // Понижает только смена extraRanges — это решение владельца сайта
    $keep = $lost;
    foreach ($saved ?? [] as $sig => $v) {
        if (isset($was['lists'][$sig], $prints[$sig]) && $was['lists'][$sig]['extra'] === $prints[$sig]['extra'] && $v['ok'] > ($f['verify'][$sig]['ok'] ?? 0)) $keep[] = $sig;
    }
    $people = $f['people']; $visitors = count($f['visitors']);
    // тот же день: роботы пересчитываются, а людей по сегодняшней карте сайта не пересчитываем
    if ($same && ($old['v'] ?? 1) >= PEOPLE_VERSION) { $people = $old['people'] ?? 0; $visitors = $old['visitors'] ?? 0; }
    $rows = array_values($f['rows']);
    usort($rows, fn($a, $b) => $b['n'] <=> $a['n']);
    ksort($f['status']);
    ksort($f['verify']);
    $new = [
        'v' => LOG_VERSION, 'people' => $people, 'visitors' => $visitors,
        'date' => $d, 'lines' => $f['lines'], 'first' => $f['first'], 'last' => $f['last'], 'total' => $f['total'],
        'status' => $f['status'],
        'uniq' => array_map('count', $f['ips']),
        'rows' => $rows, 'other' => $f['other'], 'files' => $f['files'], 'filesMiss' => $f['filesMiss'],
        'verify' => $f['verify'], 'cond' => $cond,
        'security' => packSecurity($f['security']),
    ];
    writeJson($store, $keep ? keepChecked($new, $old, $keep) : $new);
    return 'updated';
}

function collectLogs(?string $only): void
{
    $done = ['updated' => 0, 'kept' => 0, 'same' => 0]; $noFiles = []; $errors = []; $distrust = []; $past = []; $lines = 0; $parsed = 0;
    // имя файла журнала у хостингов разное: шаблон logPattern в sites.json, {host} — имя сайта
    $pattern = (string) (Ctx::$config['logPattern'] ?? '{host}.access.log*');
    // "logs": false — сайт на другом сервере: журналы хостинга с его именем чужие или старые, не читаются
    $hosts = array_values(array_filter(sites($only), fn($h) => siteOpt($h, 'logs', true)));
    [$ranges, $problems, $prints, $blind] = loadRanges();
    if (!$hosts) { rangesHealth($problems, $blind, [], []); say('журналы: у этих сайтов разбор выключен'); return; }
    // сайт за сайтом: память освобождается, а сбой одного не отнимает дни у остальных
    foreach ($hosts as $host) {
        try {
            $files = glob(Ctx::$logs . '/' . str_replace('{host}', $host, $pattern)) ?: [];
            if (!$files) { $noFiles[] = $host; continue; }
            $days = []; $seen = ['lines' => 0, 'parsed' => 0, 'ok' => 0, 'fake' => 0];
            $paths = array_flip(array_map('pathOf', array_keys(siteUrls($host))));
            foreach ($files as $file) parseLogFile($file, $days, $seen, $paths, $host, $ranges);
            $lines += $seen['lines']; $parsed += $seen['parsed'];
            // хостинг за прокси или CDN пишет в журнал не адрес отправителя: тогда «чужими» оказались бы все
            $trust = $seen['ok'] > 0 || $seen['fake'] < RANGE_MIN_FAKE;
            // подтверждение из прежних дней: список пропал или настоящий робот ушёл из журналов — доверие остаётся
            $past[$host] = !$trust && confirmedBefore($host) ? 1 : 0;
            if ($past[$host]) $trust = true;
            $distrust[$host] = $trust ? 0 : $seen['fake'];
            if (!$trust) say("диапазоны $host: журналу нельзя доверять — ни одного адреса из списков, чужих {$seen['fake']}; роботы посчитаны по подписи");
            $real = $seen['assets'][$host] ?? [];
            foreach ($days as $d => $f) {
                $f['visitors'] = array_intersect_key($f['visitors'], $real);
                $f['people'] = array_sum($f['visitors']);
                try { $done[writeDay($host, $d, $f, $trust, $prints)]++; }
                catch (Throwable $e) { $errors[] = "$host $d: " . $e->getMessage(); }
            }
        } catch (Throwable $e) { $errors[] = "$host: " . $e->getMessage(); }
        unset($days, $seen, $real, $f);
    }
    rangesHealth($problems, $blind, $distrust, $past);
    say("журналы: обновлено дней {$done['updated']}" . ($done['kept'] ? ", сохранено прежних (свежие данные неполнее) {$done['kept']}" : '') . ($noFiles ? '; нет журналов: ' . implode(', ', $noFiles) : ''));
    if ($errors) throw new RuntimeException(implode('; ', $errors));
    // формат журнала сменился — источник не должен молча отдавать пустоту
    $error = null;
    if ($noFiles && count($noFiles) === count($hosts)) $error = 'журналов нет ни у одного сайта';
    elseif ($lines > 0 && $parsed < $lines / 2) $error = "формат журнала не распознан: разобрано $parsed строк из $lines";
    // на разбор журналов таблица подписей пробы не влияет, но о её поломке сказать нужно
    [, $uaError, $uaWarning] = probeUaLoad(probeUaFile());
    health('logs', $error, ['lines' => $lines, 'parsed' => $parsed, 'note' => $uaError !== null ? "$uaError; журналы разобраны" : (string) $uaWarning]);
}
