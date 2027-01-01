<?php
// Проба: пускает ли хостинг роботов нейросетей и поисковиков. Только GET главной и robots.txt своих сайтов с подписями роботов
// и с подписью обычного браузера (контрольный запрос). Хранится только код ответа и «пусто/не пусто»: без тела и IP.
// Запрос идёт с самого хостинга, поэтому проверяется фильтр по подписи, а не фильтр по адресу.
declare(strict_types=1);

// Параметр-метка в адресе: по ней разбор журналов выбрасывает запросы пробы
const PROBE_MARK = 'collector-probe=1';
const PROBE_PATHS = ['/robots.txt', '/'];
// У этих имён из таблицы AGENTS своих заходов нет (это правила robots.txt); робота Meta открывать не просим (навык infrastructure, шаг 8)
const PROBE_SKIP = ['Google-Extended', 'Applebot-Extended', 'YandexAdditional', 'meta-externalagent'];
const PROBE_CONTROL = 'browser';
const PROBE_BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
// поисковые роботы из той же таблицы AGENTS: без них блокировка поиска осталась бы незамеченной
const PROBE_SEARCH = ['Googlebot', 'YandexBot', 'bingbot'];
const PROBE_ATTEMPTS = 2;
const PROBE_PAUSE_MS = 500;
const PROBE_TIMEOUT = 8;
const PROBE_CONNECT = 5;
const PROBE_BYTES = 2 * 1024 * 1024;
const PROBE_SECONDS = 600;        // на весь шаг
const PROBE_SITE_SECONDS = 150;   // на один сайт: зависший сайт не отнимает ночь у остальных
const PROBE_DAYS = 30;            // сколько дней хранить
const PROBE_GAP = 12 * 3600;      // две «ночи» — пробы не ближе этого
const PROBE_STALE = 3;            // ночей без пробы, после которых об этом говорится
const PROBE_LOG_CAP = 300;        // столько строк пробы в день на сайт журнал не считает; остальные — обычные запросы
const PROBE_FILE_BYTES = 8 * 1024 * 1024;
const PROBE_PAST = 10;            // сколько прежних запусков того же дня помнить

function probeUa(string $agent): string { return $agent === PROBE_CONTROL ? PROBE_BROWSER : "Mozilla/5.0 (compatible; $agent/1.0)"; }

// Запрос пробы в журнале: ровно те адрес, метод и подпись, с которыми ходит она сама. Всё прочее — обычные запросы
function isProbeRequest(string $method, string $target, string $ua): bool
{
    static $uas = null;
    $uas ??= array_flip(array_map('probeUa', [PROBE_CONTROL, ...probeAgents()]));
    if ($method !== 'GET' || !isset($uas[$ua])) return false;
    foreach (PROBE_PATHS as $p) if ($target === $p . '?' . PROBE_MARK) return true;
    return false;
}

// подписи — из таблицы AGENTS (logs.php), отдельного списка строк нет
function probeAgents(): array
{
    $out = [];
    foreach (AGENTS as [$sig, , $type]) {
        if ((in_array($type, ['user', 'search', 'train'], true) && !in_array($sig, PROBE_SKIP, true)) || in_array($sig, PROBE_SEARCH, true)) $out[] = $sig;
    }
    return $out;
}

// подписи одного сайта: без исключённых владельцем в siteOptions.<сайт>.probeSkip
function probeAgentsFor(string $host): array { return array_values(array_diff(probeAgents(), (array) siteOpt($host, 'probeSkip', []))); }

function probeOn(string $host): bool { return siteOpt($host, 'probe', true) !== false; }

// календарная дата n дней назад: без вычитания по 86 400 секунд, которое сбивается при переводе часов
function probeDate(int $n): string { return (new DateTimeImmutable(today() . ' 12:00'))->modify(-$n . ' days')->format('Y-m-d'); }

// подложенные ответы для проверок без сети: задана переменная — в сеть не ходим ни при каких условиях
function probeStub(): ?array
{
    $file = (string) getenv('COLLECTOR_PROBE_STUB');
    if ($file === '') return null;
    $j = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($j)) throw new RuntimeException('не читается файл COLLECTOR_PROBE_STUB');
    return $j;
}

// исход запроса: «200», «403», «503»…, «000» — нет ответа или обрыв, «пусто» — 200 без тела
function probeFetch(string $host, string $path, string $agent): string
{
    $stub = probeStub();
    if ($stub !== null) {
        static $calls = [];
        usleep(1000 * (int) ($stub['*sleep'] ?? 0));
        foreach (["$host|$path|$agent", "$host|$path|*", "$host|*|$agent", "$host|*|*", "*|*|$agent"] as $key) {
            if (!array_key_exists($key, $stub)) continue;
            $v = $stub[$key];
            if (!is_array($v)) return (string) $v;
            $n = $calls["$host|$path|$agent"] = ($calls["$host|$path|$agent"] ?? -1) + 1;
            return (string) $v[$n % count($v)];
        }
        return '200';
    }
    usleep(PROBE_PAUSE_MS * 1000);
    $len = 0;
    $ch = curl_init("https://$host$path?" . PROBE_MARK);
    curl_setopt_array($ch, [
        CURLOPT_USERAGENT => probeUa($agent),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => PROBE_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => PROBE_CONNECT,
        // тело не сохраняется: считается только длина
        CURLOPT_WRITEFUNCTION => function ($ch, string $part) use (&$len): int {
            $len += strlen($part);
            return $len > PROBE_BYTES ? 0 : strlen($part);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($code === 200 && $len === 0) return 'пусто';
    if ($ok === false && $len <= PROBE_BYTES) return '000';
    return $code === 0 ? '000' : (string) $code;
}

function probeCount(array &$cell, string $outcome): void
{
    $cell += ['n' => 0, 'ok' => 0, 'other' => []];
    $cell['n']++;
    if ($outcome === '200') $cell['ok']++;
    else $cell['other'][$outcome] = ($cell['other'][$outcome] ?? 0) + 1;
}

// такой ответ контрольному запросу — нормальная работа сайта, с ним можно сравнивать (404 — только у robots.txt: файла может не быть)
function probeNormal(string $path, string $outcome): bool
{
    return $outcome === '200' || preg_match('/^3\d\d$/', $outcome) === 1 || ($outcome === '404' && $path === '/robots.txt');
}

// один сайт; null — не хватило времени и записывать нечего
function probeHost(string $host, float $deadline): ?array
{
    $control = []; $agents = []; $first = []; $partial = false; $alive = false;
    // срок проверяется перед каждым запросом: шаг выходит за него не больше чем на один запрос
    $ask = function (string $path, string $agent) use ($host, $deadline, &$partial): ?string {
        if (microtime(true) >= $deadline) { $partial = true; return null; }
        return probeFetch($host, $path, $agent);
    };
    $askControl = function () use ($ask, &$control, &$first, &$alive): void {
        foreach (PROBE_PATHS as $p) {
            if (($o = $ask($p, PROBE_CONTROL)) === null) return;
            $control[$p] ??= [];
            $first[$p] ??= $o;
            probeCount($control[$p], $o);
            if (probeNormal($p, $o)) $alive = true;
        }
    };
    // контрольный запрос — в начале и в конце
    $askControl();
    if (!$control) return null;
    if ($alive) {
        $passes = fn(string $p, string $o): bool => $o === '200' || $o === ($first[$p] ?? null);
        for ($try = 0; $try < PROBE_ATTEMPTS && !$partial; $try++) {
            foreach (probeAgentsFor($host) as $sig) {
                foreach (PROBE_PATHS as $p) {
                    if (($o = $ask($p, $sig)) === null) break 2;
                    $agents[$sig][$p] ??= [];
                    probeCount($agents[$sig][$p], $o);
                    if ($passes($p, $o) || !isset($first[$p]) || !probeNormal($p, $first[$p])) continue;
                    // отказ: тут же браузер и та же подпись — случайный сбой отличается от отказа по подписи
                    if (($c = $ask($p, PROBE_CONTROL)) === null) break 2;
                    if (!$passes($p, $c)) $agents[$sig][$p]['ctl'] = ($agents[$sig][$p]['ctl'] ?? 0) + 1;
                    if (($o = $ask($p, $sig)) === null) break 2;
                    probeCount($agents[$sig][$p], $o);
                }
            }
        }
        if (!$agents && probeAgentsFor($host)) return null;
    }
    $askControl();
    return ['at' => time(), 'control' => $control, 'agents' => $agents] + ($partial ? ['partial' => true] : []);
}

function probeFile(string $date): string { return Ctx::$data . "/_probe/$date.json"; }

// сайты за день: [] — файла нет; null — файл есть, но не читается, слишком велик или не того вида
function probeRead(string $date): ?array
{
    $file = probeFile($date);
    if (!file_exists($file)) return [];
    clearstatcache(true, $file);
    if (!is_file($file) || filesize($file) > PROBE_FILE_BYTES) { say("проба: _probe/$date.json не читается (не файл или больше 8 МБ)"); return null; }
    try { $j = readJson($file); }
    catch (Throwable $e) { say('проба: ' . $e->getMessage()); return null; }
    return is_array($j) && is_array($j['sites'] ?? null) ? $j['sites'] : null;
}

function probeDates(): array
{
    $out = [];
    foreach (glob(Ctx::$data . '/_probe/*.json') ?: [] as $f) if (preg_match('/^\d{4}-\d\d-\d\d$/D', $d = basename($f, '.json'))) $out[] = $d;
    rsort($out);
    return $out;
}

// старше срока и из будущего (часы сервера уходили вперёд) — удаляются; вместе с ними отложенные битые файлы
function probePrune(): void
{
    foreach (glob(Ctx::$data . '/_probe/*.json*') ?: [] as $f) {
        if (!preg_match('/^(\d{4}-\d\d-\d\d)\.json(\.bad-\d+)?$/D', basename($f), $m)) continue;
        if ($m[1] <= probeDate(PROBE_DAYS) || $m[1] > probeDate(-1)) @unlink($f);
    }
}

// исходы одной клетки: [исход => сколько раз]; негодная клетка — пусто
function probeOutcomes(mixed $cell): array
{
    if (!is_array($cell) || !isCount($cell['ok'] ?? null) || !is_array($cell['other'] ?? null)) return [];
    $out = $cell['ok'] ? ['200' => $cell['ok']] : [];
    foreach ($cell['other'] as $code => $n) if (isCount($n) && $n > 0 && preg_match('/^(\d{3}|пусто)$/Du', (string) $code)) $out[(string) $code] = $n;
    return $out;
}

// Разбор одного запуска по сайту. Отказ подписи считается только там, где браузер проходит: и в начале с концом, и рядом с отказом.
// refused — отказ во всех попытках на пути; flaky — только в части; limited — ответы 429 (частота, а не подпись)
function probeJudge(array $rec, string $host): array
{
    $base = []; $unclear = []; $down = []; $closed = false; $redirect = null;
    foreach (PROBE_PATHS as $p) {
        $c = probeOutcomes($rec['control'][$p] ?? null);
        $codes = array_map('strval', array_keys($c));
        if (count($codes) === 1 && probeNormal($p, $codes[0])) {
            $base[$p] = $codes[0];
            if ($p === '/' && $codes[0][0] === '3') $redirect = $codes[0];
            continue;
        }
        $unclear[] = $p;
        if ($p === '/' && $codes && !array_filter($codes, fn($o) => probeNormal($p, $o))) {
            $down = $c;
            $closed = !array_diff($codes, ['401', '403']);
        }
    }
    $refused = []; $flaky = []; $limited = []; $status = []; $checked = 0;
    foreach (probeAgentsFor($host) as $sig) {
        $cells = [];
        foreach (PROBE_PATHS as $p) if ($o = probeOutcomes($rec['agents'][$sig][$p] ?? null)) $cells[$p] = $o;
        if (!$cells) continue;
        if (count($cells) === count(PROBE_PATHS)) $checked++;
        $bad = false; $judged = 0;
        foreach ($base as $p => $normal) {
            if (!isset($cells[$p])) continue;
            $fails = []; $passed = 0;
            foreach ($cells[$p] as $code => $n) {
                if ((string) $code === '200' || (string) $code === $normal) $passed += $n;
                else $fails[$code] = $n;
            }
            if (!$fails) { $judged++; continue; }
            $bad = true;
            if (!empty($rec['agents'][$sig][$p]['ctl'])) { if (!in_array($p, $unclear, true)) $unclear[] = $p; continue; }
            $hard = array_diff_key($fails, [429 => 1]);
            $total = array_sum($fails) + $passed;
            if (!$hard) $group = &$limited;
            elseif (!$passed && $total >= 2) $group = &$refused;
            else $group = &$flaky;
            foreach ($hard ?: $fails as $code => $n) $group[$sig][$code] = ($group[$sig][$code] ?? 0) + $n;
            unset($group);
        }
        // для счёта ночей: refused — отказ; clean — прошла везде; остальное ночь не считает и не обнуляет
        if (isset($refused[$sig])) $status[$sig] = 'refused';
        elseif (!$bad && $judged === count(PROBE_PATHS)) $status[$sig] = 'clean';
    }
    // главная не открывается браузеру — это про сайт, а не про роботов
    if ($down) { $refused = $flaky = $limited = []; $status = array_filter($status, fn($s) => $s === 'clean'); }
    return ['refused' => $refused, 'flaky' => $flaky, 'limited' => $limited, 'status' => $status, 'down' => $down, 'closed' => $closed,
        'redirect' => $redirect, 'unclear' => $unclear, 'checked' => $checked, 'total' => count(probeAgentsFor($host))];
}

// короткая запись запуска для счёта ночей: её хранит следующий запуск того же дня
function probeBrief(array $rec, string $host): array
{
    $j = probeJudge($rec, $host);
    $home = probeOutcomes($rec['control']['/'] ?? null);
    return ['at' => is_int($rec['at'] ?? null) ? $rec['at'] : 0, 'status' => $j['status'],
        'down' => $j['down'] ? true : (array_filter(array_map('strval', array_keys($home)), fn($o) => probeNormal('/', $o)) ? false : null)];
}

function probePast(mixed $rec): array
{
    return array_values(array_filter(is_array($rec) && is_array($rec['past'] ?? null) ? $rec['past'] : [],
        fn($b) => is_array($b) && is_int($b['at'] ?? null) && is_array($b['status'] ?? null)));
}

// Итог дня по подписи (или по недоступности): ['refused', время первого отказа], ['clean', 0] или ['skip', 0].
// Отказ любого запуска за день не теряется из-за удачного повтора
function probeNight(array $runs, ?string $sig): array
{
    $at = null; $clean = false;
    foreach ($runs as $r) {
        $s = $sig === null ? (($r['down'] ?? null) === true ? 'refused' : (($r['down'] ?? null) === false ? 'clean' : null)) : ($r['status'][$sig] ?? null);
        if ($s === 'refused') $at = min($at ?? $r['at'], $r['at']);
        elseif ($s === 'clean') $clean = true;
    }
    return $at !== null ? ['refused', $at] : [$clean ? 'clean' : 'skip', 0];
}

// Сколько ночей подряд: дни без пробы и дни со сбоем контроля пропускаются, обнуляет только день без отказа
function probeNights(array $days, ?string $sig): int
{
    $n = 0; $last = null;
    foreach ($days as $runs) {
        [$state, $at] = probeNight($runs, $sig);
        if ($state === 'clean' && $n) break;
        if ($state !== 'refused' || ($last !== null && $last - $at < PROBE_GAP)) continue;
        $n++; $last = $at;
    }
    return $n;
}

// когда сайт пробовали в последний раз: [дата, запись] или null
function probeLast(string $host): ?array
{
    foreach (probeDates() as $d) {
        if ($d > probeDate(-1)) continue;
        $rec = (probeRead($d) ?? [])[$host] ?? null;
        if (is_array($rec)) return [$d, $rec];
    }
    return null;
}

// больше PROBE_STALE ночей без пробы: по дате последней, а у ни разу не пробованного — по числу прошедших ночей проб
function probeStale(?array $last): bool
{
    return $last ? $last[0] < probeDate(PROBE_STALE) : count(array_filter(probeDates(), fn($d) => $d < today())) > PROBE_STALE;
}

// Итог сайта для сводки: последняя проба (сегодня или вчера) и сколько ночей подряд повторяется отказ
function probeSite(string $host): array
{
    if (!probeOn($host)) return ['state' => 'off'];
    $last = probeLast($host);
    if (!$last || $last[0] < probeDate(1)) return ['state' => 'none', 'stale' => probeStale($last)];
    [$date, $rec] = $last;
    if (!probeOutcomes($rec['control']['/'] ?? null) && !probeOutcomes($rec['control']['/robots.txt'] ?? null)) return ['state' => 'broken'];
    $j = probeJudge($rec, $host);
    // дни от свежего к старым; в каждом — прежние запуски и последний
    $days = [array_merge(probePast($rec), [probeBrief($rec, $host)])];
    $repeated = $j['refused'] || $j['down'];
    foreach (probeDates() as $d) {
        if (!$repeated || $d >= $date || $d <= probeDate(PROBE_DAYS)) continue;
        $prev = (probeRead($d) ?? [])[$host] ?? null;
        if (is_array($prev)) $days[] = array_merge(probePast($prev), [probeBrief($prev, $host)]);
    }
    $refused = [];
    foreach ($j['refused'] as $sig => $codes) $refused[$sig] = ['codes' => $codes, 'nights' => max(1, probeNights($days, $sig))];
    $earlier = [];
    foreach (probePast($rec) as $b) foreach ($b['status'] as $sig => $s) if ($s === 'refused' && !isset($refused[$sig]) && isset(agentNames()[$sig])) $earlier[$sig] = true;
    $state = $j['down'] ? ($j['closed'] ? 'closed' : 'down') : ($refused ? 'refused' : ($j['flaky'] ? 'flaky' : ($j['limited'] ? 'limited'
        : ($j['redirect'] ? 'redirect' : ($j['unclear'] || $j['checked'] < $j['total'] ? 'unclear' : 'ok')))));
    return ['state' => $state, 'date' => $date, 'checked' => $j['checked'], 'total' => $j['total'], 'partial' => !empty($rec['partial']),
        'refused' => $refused, 'flaky' => $j['flaky'], 'limited' => $j['limited'], 'redirect' => $j['redirect'], 'earlier' => array_keys($earlier),
        'down' => $j['down'], 'downNights' => $j['down'] ? max(1, probeNights($days, null)) : 0, 'unclear' => $j['unclear']];
}

// «403 ×2, 503 ×1»
function probeCodes(array $codes): string
{
    return implode(', ', array_map(fn($c, int $n) => ((string) $c === '000' ? 'нет ответа' : (preg_match('/^(\d{3}|пусто)$/Du', (string) $c) ? $c : '?')) . " ×$n", array_keys($codes), $codes));
}

// «GPTBot: 403 ×8; …» — имена только из таблицы: запись могла прийти из старого summary.json
function probeList(array $by): string
{
    return implode('; ', array_map(fn($sig, array $codes) => "$sig: " . probeCodes($codes), array_keys(array_intersect_key($by, agentNames())), array_intersect_key($by, agentNames())));
}

// одна строка о сайте для summary.txt и дашборда; негодная запись не роняет сводку
function probeText(mixed $p): string
{
    try { return probeLine($p); }
    catch (Throwable) { return 'данные пробы не читаются'; }
}

function probeLine(mixed $p): string
{
    $state = is_array($p) ? ($p['state'] ?? null) : null;
    if ($state === 'off') return 'проба выключена';
    if ($state === 'none') return 'свежей пробы нет' . (!empty($p['stale']) ? ' больше ' . PROBE_STALE . ' ночей' : '');
    if ($state === 'broken') return 'запись пробы не читается: дождаться следующей ночи или запустить probe';
    if (!in_array($state, ['ok', 'down', 'closed', 'refused', 'flaky', 'limited', 'redirect', 'unclear'], true) || !isset($p['checked'], $p['total'])
        || !is_int($p['checked']) || !is_int($p['total'])) return 'данные пробы не читаются';
    $keys = in_array($state, ['down', 'closed'], true) ? ['down'] : ['refused', 'flaky', 'limited', 'unclear'];
    foreach ($keys as $k) if (!is_array($p[$k] ?? null)) return 'данные пробы не читаются';
    if ($state === 'down') return 'сайт недоступен: контрольный браузерный запрос главной не проходит (' . probeCodes($p['down']) . ')';
    if ($state === 'closed') return 'сайт закрыт для всех запросов без браузера или под паролем (' . probeCodes($p['down']) . '); так задумано — поставьте "probe": false';
    $parts = [];
    if ($p['refused']) $parts[] = 'отказы роботам — ' . implode('; ', array_map(
        fn($sig, array $r) => "$sig: " . probeCodes($r['codes']) . ($r['nights'] > 1 ? ' (' . plural($r['nights'], 'ночь', 'ночи', 'ночей') . ' подряд)' : ' (одна ночь)'),
        array_keys(array_intersect_key($p['refused'], agentNames())), array_intersect_key($p['refused'], agentNames())));
    if ($p['flaky']) $parts[] = 'плавающие отказы (часть попыток) — ' . probeList($p['flaky']);
    if ($p['limited']) $parts[] = 'хостинг ограничивает частоту, это не блокировка — ' . probeList($p['limited']);
    if ($p['redirect']) $parts[] = 'главная перенаправляет (' . (int) $p['redirect'] . '), страницу проба не видела; впишите в sites конечный адрес';
    if ($p['unclear']) $parts[] = 'не судим по ' . implode(' и ', array_intersect($p['unclear'], PROBE_PATHS)) . ': контрольный браузерный запрос проходит не всегда';
    if ($p['checked'] < $p['total']) $parts[] = "проверено {$p['checked']} из {$p['total']}" . (!empty($p['partial']) ? ': не хватило времени' : '');
    $earlier = array_filter((array) ($p['earlier'] ?? []), fn($s) => is_string($s) && isset(agentNames()[$s]));
    if ($earlier) $parts[] = 'сегодня раньше отказ получали: ' . implode(', ', $earlier);
    if (!$parts) return "хостинг отдаёт роботам нейросетей и поисковиков: все {$p['total']} подписей";
    return implode('; ', $parts);
}

// выводы для «Что требует внимания»
function probeAttention(array $sites, callable $add): void
{
    foreach ($sites as $host => $s) {
        try { probeSiteAttention((string) $host, $s['probe'] ?? null, $add); }
        catch (Throwable $e) { say("проба $host: вывод не собран — " . $e->getMessage()); }
    }
}

// «важно» — только отказ роботам живых ответов и поиска две ночи подряд; роботов обучения часто закрывают намеренно
function probeSiteAttention(string $host, mixed $p, callable $add): void
{
    if (!is_array($p) || probeText($p) === 'данные пробы не читаются') return;
    $n = siteName($host);
    $state = $p['state'];
    if ($state === 'down' || $state === 'closed') {
        $add($p['downNights'] >= 2 ? 'high' : 'mid', $n . ($state === 'down' ? ': сайт недоступен для контрольного запроса' : ': сайт закрыт для запросов без браузера или под паролем'),
            'Главная не открылась даже с подписью обычного браузера: ' . probeCodes($p['down']) . '. '
            . ($state === 'down' ? 'Проверить, работает ли сайт.' : 'Если так задумано — "probe": false в siteOptions. Если нет — проверить защиту в панели хостинга.'));
        return;
    }
    if (!empty($p['redirect'])) $add('mid', "$n: главная перенаправляет — проба страницу не видела", 'Впишите в sites конечный адрес сайта.');
    $what = ' Что делать: настройка защиты от ботов в панели хостинга или обращение в поддержку (навык infrastructure, шаг 8).';
    $refused = array_intersect_key($p['refused'] ?? [], agentNames());
    $train = fn(string $sig) => agentNames()[$sig][2] === 'train';
    foreach ([
        [fn($sig, $r) => $r['nights'] >= 2 && !$train($sig), 'high', 'хостинг не пускает роботов', 'Отказ во всех попытках две ночи подряд или дольше, а браузер проходит.'],
        [fn($sig, $r) => $r['nights'] >= 2 && $train($sig), 'mid', 'хостинг не пускает роботов обучения', 'Их часто закрывают намеренно: тогда впишите имена в probeSkip.'],
        [fn($sig, $r) => $r['nights'] < 2, 'mid', 'разовый отказ роботам', 'Пока это одна ночь. Повторится — станет заметнее.'],
    ] as [$match, $level, $title, $tail]) {
        $part = array_filter($refused, fn($r, $sig) => $match($sig, $r), ARRAY_FILTER_USE_BOTH);
        if (!$part) continue;
        $search = array_intersect(array_keys($part), PROBE_SEARCH)
            ? ' Про поисковых роботов: защита, сверяющая их адреса, может отказывать пробе и пускать настоящих — сверьте с заходами в сверке адресов.' : '';
        $add($level, "$n: $title — " . implode(', ', array_keys($part)), probeList(array_map(fn($r) => $r['codes'], $part)) . '. ' . $tail . $search . $what);
    }
    if (!empty($p['flaky'])) $add('mid', "$n: плавающие отказы роботам", probeList($p['flaky']) . '. Часть попыток проходит, часть нет.' . $what);
    if (!empty($p['limited'])) $add('mid', "$n: хостинг ограничивает частоту запросов", probeList($p['limited']) . '. Ответ 429 — это про частоту, а не про блокировку робота.');
}

function collectProbe(?string $only): void
{
    $all = sites($only);
    $hosts = array_values(array_filter($all, 'probeOn'));
    if (!$hosts) { health('probe', null, ['note' => $all ? 'проба выключена' : 'в sites.json нет сайтов']); say($all ? 'проба: у этих сайтов выключена' : 'проба: в sites.json нет сайтов'); return; }
    probePrune();
    $date = today();   // одна дата на весь запуск, даже если он перейдёт за полночь
    $notes = [];
    // битый файл этого дня не затирается молча
    if (probeRead($date) === null) {
        if (!@rename(probeFile($date), probeFile($date) . '.bad-' . date('His'))) throw new RuntimeException("_probe/$date.json не читается и не откладывается");
        $notes[] = "файл пробы за $date не читался — отложен как .bad";
    }
    // первыми — те, кто дольше всех без пробы
    $seen = array_fill_keys($hosts, 0);
    foreach (probeDates() as $d) {
        if ($d > probeDate(-1)) continue;
        foreach (probeRead($d) ?? [] as $h => $rec) if (($seen[$h] ?? null) === 0) $seen[$h] = is_int($rec['at'] ?? null) ? $rec['at'] : (int) strtotime($d);
        if (!in_array(0, $seen, true)) break;
    }
    usort($hosts, fn($a, $b) => $seen[$a] <=> $seen[$b]);
    $until = microtime(true) + PROBE_SECONDS;
    $done = 0; $skipped = []; $down = [];
    foreach ($hosts as $host) {
        $rec = probeHost($host, min($until, microtime(true) + PROBE_SITE_SECONDS));
        if ($rec === null) { $skipped[] = $host; continue; }
        // пишем после каждого сайта; запуск по одному сайту не стирает остальные
        $day = probeRead($date) ?? [];
        if (is_array($day[$host] ?? null)) {
            $past = probePast($day[$host]);
            $past[] = probeBrief($day[$host], $host);
            $rec['past'] = array_slice($past, -PROBE_PAST);
        }
        $day[$host] = $rec;
        writeJson(probeFile($date), ['date' => $date, 'sites' => $day]);
        $done++;
        $j = probeJudge($rec, $host);
        if ($j['down']) $down[] = $host;
        say("проба $host: " . ($j['down'] ? ($j['closed'] ? 'сайт закрыт для запросов без браузера' : 'сайт недоступен')
            : ($j['refused'] ? 'отказы: ' . implode(', ', array_keys($j['refused'])) : ($j['flaky'] ? 'плавающие отказы: ' . implode(', ', array_keys($j['flaky'])) : 'отказов нет, подписей ' . $j['checked']))));
    }
    $stale = array_values(array_filter($skipped, fn($h) => probeStale(probeLast($h))));
    if ($skipped) $notes[] = 'не хватило времени: ' . implode(', ', $skipped);
    if ($stale) $notes[] = 'без пробы больше ' . PROBE_STALE . ' ночей: ' . implode(', ', $stale);
    if ($down) $notes[] = 'главная не открывается браузеру: ' . implode(', ', $down);
    $error = !$done ? 'не проверен ни один сайт' : (count($down) === $done && $done > 1 ? 'с хостинга не открывается ни один сайт' : null);
    health('probe', $error, ['note' => implode('; ', $notes)]);
}
