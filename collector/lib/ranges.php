<?php
// Сверка роботов по адресам: официальные списки диапазонов их владельцев. Только GET перечисленных файлов по https, без перенаправлений.
// Адрес посетителя никуда не отправляется и не сохраняется: сравнение идёт на хостинге, в памяти прогона.
declare(strict_types=1);

const RANGE_FILES = [
    'openai-gptbot' => 'https://openai.com/gptbot.json',
    'openai-searchbot' => 'https://openai.com/searchbot.json',
    'openai-chatgpt-user' => 'https://openai.com/chatgpt-user.json',
    'anthropic' => 'https://claude.com/crawling/bots.json',
    'perplexity-bot' => 'https://www.perplexity.ai/perplexitybot.json',
    'perplexity-user' => 'https://www.perplexity.ai/perplexity-user.json',
    'google-common' => 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json',
    'bing' => 'https://www.bing.com/toolbox/bingbot.json',
    'apple' => 'https://search.developer.apple.com/applebot.json',
];
// подпись → файлы владельца. Подписи без записи (Яндекс, Amazon, Meta, Bytespider, CCBot, Mistral, DuckDuckGo, Mail.ru) — «списка нет».
// Claude-User здесь нет намеренно: по стороннему замеру он приходит из блока вне файла Anthropic (см. extraRanges в README)
const RANGE_BOTS = [
    'GPTBot' => ['openai-gptbot'], 'OAI-SearchBot' => ['openai-searchbot'], 'ChatGPT-User' => ['openai-chatgpt-user'],
    'ClaudeBot' => ['anthropic'], 'Claude-SearchBot' => ['anthropic'],
    'PerplexityBot' => ['perplexity-bot'], 'Perplexity-User' => ['perplexity-user'],
    // по документации Google эти трое — common crawlers; у Google-Extended своего обходчика и подписи в запросах нет
    'Googlebot' => ['google-common'], 'GoogleOther' => ['google-common'], 'Google-InspectionTool' => ['google-common'],
    'bingbot' => ['bing'], 'BingPreview' => ['bing'],
    'Applebot' => ['apple'], 'Applebot-Extended' => ['apple'],
];
const RANGE_DAYS = 7;          // как часто обновлять список
// старше — список не используется: шесть пропущенных еженедельных обновлений значат, что файл переехал,
// а не временный сбой, и настоящие роботы с новых адресов всё чаще выглядели бы чужими
const RANGE_MAX_DAYS = 45;
const RANGE_SECONDS = 10;
const RANGE_BYTES = 2 * 1024 * 1024;
const RANGE_COUNT = 5000;      // диапазонов в одном файле
const RANGE_MIN_FAKE = 20;     // столько чужих адресов на сайте без единого из списков — журналу сайта не доверяем
const TRUST_DAYS = 30;         // подтверждённый адрес в сохранённых днях держит доверие столько: три срока хранения журналов на хостинге
const EXTRA_COUNT = 32;        // пределы extraRanges: диапазонов на подпись и самые широкие маски
const EXTRA_MIN4 = 16;
const EXTRA_MIN6 = 32;

// «адрес/маска» → [двоичный адрес, длина маски] или null. Слишком широкие маски не принимаются: они подтвердили бы кого угодно
function cidrParse(mixed $c, int $min4 = 8, int $min6 = 16): ?array
{
    if (!is_string($c) || !preg_match('~^([0-9a-fA-F:.]{2,45})/(\d{1,3})$~D', $c, $m) || !filter_var($m[1], FILTER_VALIDATE_IP)) return null;
    $bin = (string) inet_pton($m[1]);
    $bits = (int) $m[2];
    $full = strlen($bin) * 8;
    return $bits < ($full === 32 ? $min4 : $min6) || $bits > $full ? null : [$bin, $bits];
}

function cidrMask(int $bytes, int $bits): string
{
    return str_pad(str_repeat("\xff", intdiv($bits, 8)) . ($bits % 8 ? chr((0xff << (8 - $bits % 8)) & 0xff) : ''), $bytes, "\0");
}

// набор для быстрой проверки: длина адреса → маска → сеть
function rangeSet(array $cidrs): array
{
    $set = [];
    foreach ($cidrs as $c) {
        if (($p = cidrParse($c)) === null) continue;
        [$bin, $bits] = $p;
        $set[strlen($bin)][$bits][$bin & cidrMask(strlen($bin), $bits)] = true;
    }
    return $set;
}

// null — в первом поле не адрес (имя хоста, «-», адрес с портом, мусор): проверить нельзя
function inRanges(string $ip, array $set): ?bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return null;
    $bin = (string) inet_pton($ip);
    // IPv4 в записи IPv6 (::ffff:192.0.2.1)
    if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) $bin = substr($bin, 12);
    foreach ($set[strlen($bin)] ?? [] as $bits => $nets) if (isset($nets[$bin & cidrMask(strlen($bin), $bits)])) return true;
    return false;
}

// весь список или ничего: отброшенная строка сделала бы настоящего робота «чужим»
function rangeList(mixed $list, int $max = RANGE_COUNT, int $min4 = 8, int $min6 = 16): ?array
{
    if (!is_array($list) || !$list || count($list) > $max) return null;
    foreach ($list as $c) if (cidrParse($c, $min4, $min6) === null) return null;
    return array_values($list);
}

// файл владельца: prefixes[] с ipv4Prefix и/или ipv6Prefix
function rangeParse(string $text): ?array
{
    $j = json_decode($text, true);
    if (!is_array($j) || !is_array($j['prefixes'] ?? null)) return null;
    $list = [];
    foreach ($j['prefixes'] as $p) {
        $found = is_array($p) ? array_intersect_key($p, ['ipv4Prefix' => 1, 'ipv6Prefix' => 1]) : [];
        if (!$found) return null;
        array_push($list, ...array_values($found));
    }
    return rangeList($list);
}

function rangeDownload(string $url): ?array
{
    if (getenv('COLLECTOR_RANGES_OFFLINE')) return null;   // тесты идут без сети
    [$code, $text] = httpLimited($url, RANGE_SECONDS, RANGE_BYTES);
    return $code === 200 ? rangeParse($text) : null;
}

function rangePrint(array $list): string
{
    sort($list);
    return $list ? substr(md5(implode(' ', $list)), 0, 12) : '';
}

// [наборы по подписям, неполадки, отпечатки наборов, каких списков нет]. Сбой загрузки — остаётся прежний список; списка нет — у подписи «списка нет»
function loadRanges(): array
{
    $dir = getenv('COLLECTOR_RANGES') ?: Ctx::$data . '/_ranges';
    $lists = []; $bad = ['missing' => [], 'stale' => [], 'expired' => [], 'unsaved' => []];
    foreach (RANGE_FILES as $name => $url) {
        $file = "$dir/$name.json";
        // битый или непомерный кэш скачивается заново
        try { $c = is_file($file) && is_readable($file) && filesize($file) <= RANGE_BYTES ? readJson($file) : null; } catch (Throwable) { $c = null; }
        $list = is_array($c) ? rangeList($c['ranges'] ?? null) : null;
        $at = $list !== null && is_int($c['fetched'] ?? null) ? $c['fetched'] : 0;
        $age = $at > time() ? PHP_INT_MAX : time() - $at;   // время из будущего — возраст неизвестен
        $failed = false;
        if ($list === null || $age >= RANGE_DAYS * 86400) {
            $new = rangeDownload($url);
            if ($new !== null) {
                $list = $new; $age = 0;
                try { writeJson($file, ['fetched' => time(), 'source' => $url, 'ranges' => $new]); }
                catch (Throwable $e) { $bad['unsaved'][] = $name; say("диапазоны: $name не сохранён — " . $e->getMessage()); }
            } else $failed = true;
        }
        if ($list === null) { $bad['missing'][] = $name; continue; }
        if ($age > RANGE_MAX_DAYS * 86400) { $bad['expired'][] = $name; continue; }
        if ($failed) $bad['stale'][] = $name;
        $lists[$name] = $list;
    }
    $extra = (array) (Ctx::$config['extraRanges'] ?? []);
    $sets = []; $prints = [];
    foreach (AGENTS as [$sig]) {
        $files = RANGE_BOTS[$sig] ?? [];
        $add = $extra[$sig] ?? [];
        // без официального списка свои диапазоны объявили бы настоящего робота чужим
        if (($files && count(array_intersect_key($lists, array_flip($files))) < count($files)) || (!$files && !$add)) continue;
        $official = $files ? array_merge(...array_map(fn($f) => $lists[$f], $files)) : [];
        $sets[$sig] = rangeSet(array_merge($official, $add));
        // отпечатки раздельно: смену списка владельцем и смену extraRanges пересчёт различает
        $prints[$sig] = ['list' => rangePrint($official), 'extra' => rangePrint($add)];
    }
    $problems = [];
    foreach (['expired' => 'списки старше ' . RANGE_MAX_DAYS . ' дней не используются (роботы идут по подписи)', 'missing' => 'нет списка (роботы идут по подписи)',
        'stale' => 'не обновились, взят прежний список', 'unsaved' => 'скачаны, но не сохраняются'] as $k => $text) {
        if ($bad[$k]) $problems[] = "$text: " . implode(', ', $bad[$k]);
    }
    return [$sets, $problems, $prints, array_merge($bad['expired'], $bad['missing'])];
}

// есть ли подтверждённый адрес в сохранённых днях сайта за TRUST_DAYS: доверие не теряется от пропажи списка или ротации журналов
function confirmedBefore(string $host): bool
{
    for ($i = 0; $i <= TRUST_DAYS; $i++) {
        try { $day = readJson(Ctx::$data . "/$host/logs/" . daysAgo($i) . '.json'); } catch (Throwable) { continue; }
        foreach (savedVerify($day) ?? [] as $v) if ($v['ok']) return true;
    }
    return false;
}

// состояние сверки в health. $distrust и $past — только разобранные сейчас сайты, о прочих остаётся прежняя запись:
// запуск с --site не переписывает общий вывод по одному сайту. Неполадки списков идут первыми: строка ошибки обрезается
function rangesHealth(array $problems, array $blind, array $distrust, array $past): void
{
    $merge = function (string $key, array $seen): array {
        $map = Ctx::$health['ranges'][$key] ?? [];
        $map = $seen + (is_array($map) ? $map : []);
        return array_filter($map, fn($n, $h) => $n && in_array($h, Ctx::$config['sites'], true) && siteOpt($h, 'logs', true), ARRAY_FILTER_USE_BOTH);
    };
    $names = fn(array $list) => implode(', ', array_slice($list, 0, 3)) . (count($list) > 3 ? ' и ещё ' . (count($list) - 3) : '');
    $distrust = $merge('distrust', $distrust);
    $past = $merge('past', $past);
    $all = $problems;
    if ($distrust) {
        $all[] = 'без подтверждённых адресов, по подписи: ' . $names(array_map(fn($h, $n) => "$h (чужих $n)", array_keys($distrust), $distrust))
            . ($blind ? ' — нет списков' : ' — прокси или CDN?');
    }
    $note = $past && !$blind ? 'в текущих журналах нет подтверждённых адресов, доверие по прежним дням (если включали прокси или CDN — проверить): ' . $names(array_keys($past)) : '';
    health('ranges', $all ? implode('; ', $all) : null, ['distrust' => $distrust, 'past' => $past, 'blind' => (bool) $blind, 'note' => $note]);
}

// extraRanges из sites.json: только известные подписи и узкие диапазоны — широкий подтвердил бы любого из чужого облака
function checkExtraRanges(mixed $extra): void
{
    if (!is_array($extra)) throw new RuntimeException('extraRanges в sites.json — объект вида {"Claude-User": ["адрес/маска"]}');
    $known = array_column(AGENTS, 0);
    foreach ($extra as $sig => $list) {
        if (!in_array($sig, $known, true)) throw new RuntimeException('extraRanges в sites.json: неизвестная подпись робота «' . preg_replace('/[^A-Za-z0-9._-]/', '?', substr((string) $sig, 0, 40)) . '»');
        if (rangeList($list, EXTRA_COUNT, EXTRA_MIN4, EXTRA_MIN6) === null) {
            throw new RuntimeException("extraRanges в sites.json, $sig: нужен список от 1 до " . EXTRA_COUNT . ' диапазонов вида адрес/маска (IPv4 — маска '
                . EXTRA_MIN4 . '–32, IPv6 — ' . EXTRA_MIN6 . '–128)');
        }
    }
}
