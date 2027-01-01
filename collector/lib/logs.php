<?php
// Заходы роботов по журналам доступа: поисковые роботы и роботы нейросетей, переходы людей из ответов нейросетей.
// Правила приватности автора (как в llm-visits.mjs): в файлах только агрегаты — без IP, сырых строк и параметров запросов.
// Разные адреса считаются числом за день и живут только в памяти прогона. Пути страниц — только у ответов 200; блок security хранит и адреса попыток взлома (без параметров).
// Роботы определяются по User-Agent (его можно подделать); запрос робота не равен визиту человека, индексации или цитированию.
declare(strict_types=1);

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
const SERVICE_FILES = ['/robots.txt', '/llms.txt', '/llms-full.txt', '/sitemap-index.xml', '/sitemap-0.xml'];
const NOT_HUMAN = '~bot|crawl|spider|curl|wget|python|scrapy|headless|okhttp|go-http|java/|libwww|monitor|preview|scan|fetch|http-?client|facebookexternalhit|whatsapp|telegram~i';
const LOG_VERSION = 5;   // 3 — добавлен блок security; 4 — в нём узнаётся заглушка входа хостинга; 5 — люди считаются только с загрузкой оформления
const PEOPLE_VERSION = 5;
const ASSET = '~\.(css|js|mjs|woff2?|ttf|png|jpe?g|webp|avif|svg|gif|ico)$~i';
const MONTHS = ['Jan' => '01', 'Feb' => '02', 'Mar' => '03', 'Apr' => '04', 'May' => '05', 'Jun' => '06',
    'Jul' => '07', 'Aug' => '08', 'Sep' => '09', 'Oct' => '10', 'Nov' => '11', 'Dec' => '12'];

function agentOf(string $ua): ?array
{
    foreach (AGENTS as $a) if (stripos($ua, $a[0]) !== false) return $a;
    return null;
}

// Человек пришёл из ответа нейросети: хост реферера или utm_source. Вхождение строки в путь не считается.
function aiSource(string $target, string $referer): ?string
{
    $h = parse_url($referer, PHP_URL_HOST);
    if (is_string($h)) {
        $h = preg_replace('/^www\./', '', strtolower($h));
        foreach (SOURCE_HOSTS as $s => $name) if ($h === $s || str_ends_with($h, ".$s")) return $name;
    }
    $q = strpos($target, '?');
    if ($q !== false) {
        parse_str(explode('#', substr($target, $q + 1))[0], $params);
        $v = isset($params['utm_source']) && is_string($params['utm_source']) ? strtolower(trim($params['utm_source'])) : '';
        if ($v !== '') return SOURCE_HOSTS[$v] ?? UTM_SHORT[$v] ?? null;
    }
    return null;
}

function parseLogFile(string $file, array &$days, array &$seen, array $paths, string $host): void
{
    $allow = securityAllow($host);
    $fh = gzopen($file, 'rb');   // читает и сжатые ротации, и обычный текущий журнал
    if (!$fh) throw new RuntimeException('не читается ' . basename($file));
    $re = '/^(\S+) \S+ \S+ \[(\d+)\/(\w+)\/(\d+):(\d\d:\d\d:\d\d)[^\]]*\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+) "([^"]*)" "([^"]*)"/';
    while (($l = gzgets($fh)) !== false) {
        $seen['lines']++;
        if (!preg_match($re, $l, $m) || !isset(MONTHS[$m[3]])) continue;
        $seen['parsed']++;
        $d = sprintf('%s-%s-%02d', $m[4], MONTHS[$m[3]], (int) $m[2]);
        $t = $m[5];
        if (!isset($days[$d])) $days[$d] = ['lines' => 0, 'first' => $t, 'last' => $t, 'total' => 0, 'status' => [], 'rows' => [], 'ips' => [], 'other' => [], 'files' => [], 'people' => 0, 'visitors' => [], 'security' => emptySecurity()];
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
        if ($m[6] !== 'GET' || !str_ends_with($path, '/')) {
            // браузер человека вместе со страницей грузит оформление (стили, шрифты, картинки); скрипт с подписью браузера берёт только HTML
            if ($m[6] === 'GET' && ($m[8] === '200' || $m[8] === '304') && preg_match(ASSET, $path) && strlen($ua) > 20 && !preg_match(NOT_HUMAN, $ua) && !agentOf($ua)) $seen['assets'][$host][$m[1]] = true;
            // не страницы: только число по роботу; служебные файлы (robots, llms, карты) — отдельно
            $a = agentOf($ua);
            if ($a) {
                $f['total']++;
                $f['other'][$a[0]] = ($f['other'][$a[0]] ?? 0) + 1;
                if ($m[6] === 'GET' && in_array($path, SERVICE_FILES, true)) $f['files'][$path][$a[0]] = ($f['files'][$path][$a[0]] ?? 0) + 1;
            }
            unset($f);
            continue;
        }
        $rec = null;
        $src = preg_match('/bot|crawl|spider/i', $ua) ? null : aiSource($target, $m[10]);
        if ($src !== null) $rec = [$src, 'browser', 'click'];
        elseif ($a = agentOf($ua)) $rec = [$a[1], $a[0], $a[2]];
        if ($rec === null) {
            // люди — оценка по журналу: успешное открытие страницы из карты сайта не роботом; в счёт идут только посетители,
            // которые за срок журналов загрузили и оформление (см. collectLogs). Точнее считает Метрика
            if ($m[8] === '200' && isset($paths[$path]) && strlen($ua) > 20 && !preg_match(NOT_HUMAN, $ua)) $f['visitors'][$m[1]] = ($f['visitors'][$m[1]] ?? 0) + 1;
            unset($f);
            continue;
        }
        $f['total']++;
        $ok = $m[8] === '200' ? 1 : 0;
        $p = $ok && strlen($path) <= 200 ? $path : null;   // путь строки с ответом не 200 — null («прочие»)
        $key = "$rec[0]|$rec[1]|$rec[2]|" . ($p ?? '');
        if (!isset($f['rows'][$key])) $f['rows'][$key] = ['who' => $rec[0], 'ua' => $rec[1], 'type' => $rec[2], 'path' => $p, 'ok' => 0, 'n' => 0];
        $f['rows'][$key]['n']++;
        $f['rows'][$key]['ok'] += $ok;
        $f['ips']["$rec[0]|$rec[2]"][$m[1]] = true;
        unset($f);
    }
    gzclose($fh);
}

function collectLogs(?string $only): void
{
    $updated = 0; $kept = 0; $noFiles = []; $seen = ['lines' => 0, 'parsed' => 0];
    // имя файла журнала у хостингов разное: шаблон logPattern в sites.json, {host} — имя сайта
    $pattern = (string) (Ctx::$config['logPattern'] ?? '{host}.access.log*');
    // "logs": false — сайт на другом сервере: журналы хостинга с его именем чужие или старые, не читаются
    $hosts = array_values(array_filter(sites($only), fn($h) => siteOpt($h, 'logs', true)));
    if (!$hosts) { say('журналы: у этих сайтов разбор выключен'); return; }
    foreach ($hosts as $host) {
        $files = glob(Ctx::$logs . '/' . str_replace('{host}', $host, $pattern)) ?: [];
        if (!$files) { $noFiles[] = $host; continue; }
        $days = [];
        $paths = array_flip(array_map('pathOf', array_keys(siteUrls($host))));
        foreach ($files as $file) parseLogFile($file, $days, $seen, $paths, $host);
        $real = $seen['assets'][$host] ?? [];
        foreach ($days as $d => $f) {
            $f['visitors'] = array_intersect_key($f['visitors'], $real);
            $f['people'] = array_sum($f['visitors']);
            $store = Ctx::$data . "/$host/logs/$d.json";
            $old = readJson($store);
            // свежий день заменяет сохранённый, только если покрывает не меньший интервал и строк не меньше:
            // старейший файл ротации может начинаться с середины дня
            if ($old && !($f['first'] <= $old['first'] && $f['last'] >= $old['last'] && $f['lines'] >= $old['lines'])) { $kept++; continue; }
            if ($old && $old['lines'] === $f['lines'] && $old['last'] === $f['last'] && ($old['v'] ?? 1) >= LOG_VERSION) continue;   // день не изменился
            // тот же день, только без нового блока: дописываем его, прежние цифры не пересчитываем по сегодняшней карте сайта
            if ($old && ($old['v'] ?? 1) >= PEOPLE_VERSION && $old['lines'] === $f['lines'] && $old['last'] === $f['last']) {
                writeJson($store, ['v' => LOG_VERSION, 'security' => packSecurity($f['security'])] + $old);
                $updated++;
                continue;
            }
            $rows = array_values($f['rows']);
            usort($rows, fn($a, $b) => $b['n'] <=> $a['n']);
            ksort($f['status']);
            writeJson($store, [
                'v' => LOG_VERSION, 'people' => $f['people'], 'visitors' => count($f['visitors']),
                'date' => $d, 'lines' => $f['lines'], 'first' => $f['first'], 'last' => $f['last'], 'total' => $f['total'],
                'status' => $f['status'],
                'uniq' => array_map('count', $f['ips']),
                'rows' => $rows, 'other' => $f['other'], 'files' => $f['files'],
                'security' => packSecurity($f['security']),
            ]);
            $updated++;
        }
    }
    say("журналы: обновлено дней $updated" . ($kept ? ", сохранено прежних (свежие данные неполнее) $kept" : '') . ($noFiles ? '; нет журналов: ' . implode(', ', $noFiles) : ''));
    // формат журнала сменился — источник не должен молча отдавать пустоту
    $error = null;
    if ($noFiles && count($noFiles) === count($hosts)) $error = 'журналов нет ни у одного сайта';
    elseif ($seen['lines'] > 0 && $seen['parsed'] < $seen['lines'] / 2) $error = "формат журнала не распознан: разобрано {$seen['parsed']} строк из {$seen['lines']}";
    health('logs', $error, ['lines' => $seen['lines'], 'parsed' => $seen['parsed']]);
}
