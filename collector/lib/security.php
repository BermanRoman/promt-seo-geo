<?php
// Безопасность по журналам доступа: попытки взлома, служебные адреса с ответом 200, скачки запросов, ошибки сервера,
// роботы нейросетей и поисковиков с вероятно поддельной подписью. Только наблюдение: сборщик никого не блокирует.
// Приватность — как в logs.php: без IP, сырых строк и параметров запросов.
declare(strict_types=1);

// Сайты статические: таких адресов на них нет, запрашивают их сканеры.
// Точные цели взлома: обычному роботу здесь делать нечего, поэтому подпись робота на таком запросе — вероятная подделка.
const PROBE_HARD = '~/\.(?!well-known(?:/|$))[^/]|/wp-(?:login|admin|includes|content|config|json)|/xmlrpc\.php|/(?:phpmyadmin|pma|adminer|phpunit|cgi-bin|actuator|server-status|boaform)(?:[/.]|$)|/(?:credentials|secrets?|config)\.(?:json|ya?ml|txt|env)|/(?:id_rsa|id_ed25519)|/etc/passwd|\.\./~i';
// Просто чужие расширения: сюда мог прийти и обычный робот по старой ссылке, поэтому запросы известных роботов не считаются.
// Список не полный: блок ловит типовые цели сканеров, а не любую утечку.
const PROBE_SOFT = '~\.(?:php\d?(?:[/;%].*)?|phtml|aspx?|jsp|cgi|env|sql|sqlite|bak|old|swp|ini|conf|ya?ml|log|pem|key|zip|rar|7z|tar|tgz|gz)$~i';
// Особенность REG.RU, включается строкой "loginStub": true в sites.json. Хостинг сам отвечает кодом 200 на всё, что начинается с /admin или /wp-login.php (даже на выдуманный адрес): страничка
// «обнови с ?attempt=1» против подбора паролей. Это не утечка: с её cookie сервер отдаёт обычные 403 и 404.
// Размер заглушки = 104 байта + имя сайта + адрес; запас — на параметры.
const LOGIN_STUB_BASE = 104;
const LOGIN_STUB_SPARE = 12;
// Пороги тревоги подобраны на небольших статических сайтах (самый шумный день — около 4 тысяч запросов, ответов 5xx нет).
const SPIKE_MIN = 10000;
const SPIKE_TIMES = 5;
const ERRORS_MIN = 20;
const PROBE_PATHS_KEPT = 30;
const OPEN_PATHS_KEPT = 50;

// 'hard', 'soft' или null — обычный адрес
function probeKind(string $path): ?string
{
    $p = rawurldecode($path);
    if (preg_match(PROBE_HARD, $p)) return 'hard';
    return preg_match(PROBE_SOFT, $p) ? 'soft' : null;
}

function emptySecurity(): array { return ['probes' => 0, 'paths' => [], 'open' => [], 'fake' => []]; }

function isLoginStub(string $host, string $path, string $target, int $bytes): bool
{
    if (empty(Ctx::$config['loginStub']) || !preg_match('~^/+(?:admin|wp-login\.php)~i', $path)) return false;
    $base = LOGIN_STUB_BASE + strlen($host);
    return $bytes >= $base + strlen($path) && $bytes <= $base + strlen($target) + LOGIN_STUB_SPARE;
}

// одна строка журнала; $sec — счётчики дня, $stub — ответила заглушка хостинга
function countSecurity(array &$sec, string $path, int $status, string $ua, array $allow = [], bool $stub = false): void
{
    $kind = probeKind($path);
    if ($kind === null || in_array($path, $allow, true)) return;
    // 304 тоже значит, что файл на сервере есть
    $open = in_array($status, [200, 206, 304], true) && !$stub;
    $a = agentOf($ua);
    if ($kind === 'soft' && $a && !$open) return;
    $p = substr((string) preg_replace('/[^\x21-\x7e]/', '?', $path), 0, 120);
    $sec['probes']++;
    $sec['paths'][$p] = ($sec['paths'][$p] ?? 0) + 1;
    if ($open && (isset($sec['open'][$p]) || count($sec['open']) < OPEN_PATHS_KEPT)) $sec['open'][$p] = ($sec['open'][$p] ?? 0) + 1;
    if ($kind === 'hard' && $a) $sec['fake'][$a[0]] = ($sec['fake'][$a[0]] ?? 0) + 1;
}

// для файла дня: из адресов остаются самые частые; открытых — не больше OPEN_PATHS_KEPT
function packSecurity(array $sec): array
{
    arsort($sec['paths']);
    $sec['paths'] = array_slice($sec['paths'], 0, PROBE_PATHS_KEPT, true);
    return $sec;
}

function median(array $v): float
{
    if (!$v) return 0.0;
    sort($v);
    $n = count($v); $m = intdiv($n, 2);
    return $n % 2 ? (float) $v[$m] : ($v[$m - 1] + $v[$m]) / 2;
}

// законные адреса сайта из sites.json; встроенно — отдача сводки чужой панели (web/feed.php) на хосте дашборда:
// её ответ 200 — не открытый служебный файл, а 404 без токена — не попытка взлома
function securityAllow(string $host): array
{
    $allow = (array) (Ctx::$config['securityAllow'][$host] ?? []);
    [$dash, $dir] = explode('/', (string) (Ctx::$config['dashboard'] ?? ''), 2) + [1 => ''];
    if ($host === $dash && $dir !== '') $allow[] = "/$dir/feed.php";
    return $allow;
}

// Итог сайта за 7 полных дней; открытые служебные адреса — ещё и за сегодня, чтобы не ждать сутки. $all — дни журнала от старых к новым.
// securityAllow в sites.json — адреса, которые на сайте лежат законно: {"хост": ["/файл.zip"]}.
function securityWeek(string $host, array $all): array
{
    $out = ['days' => 0, 'probes' => 0, 'paths' => [], 'open' => [], 'fake' => [], 'errors' => [], 'spikes' => []];
    $allow = securityAllow($host);
    $open = function (string $d, array $j) use (&$out, $allow): void {
        foreach ($j['security']['open'] ?? [] as $p => $n) if (!in_array($p, $allow, true)) $out['open'][$p] = ['n' => ($out['open'][$p]['n'] ?? 0) + $n, 'last' => $d];
    };
    $before = [];
    foreach ($all as $d => $j) {
        if ($d >= today()) { $open($d, $j); break; }
        if ($d >= daysAgo(7)) {
            $usual = median($before);
            if (count($before) >= 5 && $j['lines'] >= SPIKE_MIN && $j['lines'] >= SPIKE_TIMES * $usual) $out['spikes'][$d] = ['lines' => $j['lines'], 'usual' => (int) round($usual)];
            $e = $j['status']['5xx'] ?? 0;
            if ($e >= ERRORS_MIN) $out['errors'][$d] = $e;
            if (isset($j['security'])) {   // дни, собранные до появления блока, в счёт не идут
                $s = $j['security'];
                $out['days']++;
                $out['probes'] += $s['probes'];
                // имя робота из файла дня идёт в summary.txt — только из таблицы
                foreach (['paths' => $s['paths'], 'fake' => array_intersect_key($s['fake'], agentNames())] as $k => $by) foreach ($by as $x => $n) $out[$k][$x] = ($out[$k][$x] ?? 0) + $n;
                $open($d, $j);
            }
        }
        $before[] = $j['lines'];
        if (count($before) > 14) array_shift($before);
    }
    arsort($out['paths']); arsort($out['fake']);
    $out['paths'] = array_slice($out['paths'], 0, 5, true);
    return $out;
}

function securityAttention(array $sites, callable $add): void
{
    foreach ($sites as $host => $s) {
        $sec = $s['security'] ?? null;
        if (!$sec) continue;
        $n = siteName($host);
        if ($sec['open']) {
            $list = [];
            foreach (array_slice($sec['open'], 0, 5, true) as $p => $o) $list[] = "$p (последний раз " . humanDate($o['last']) . ')';
            $more = count($sec['open']) - count($list);
            $add('high', "$n: служебный адрес открыт", 'Сервер ответил, что файл есть: ' . implode(', ', $list) . ($more > 0 ? " и ещё $more" : '')
                . '. Проверить, что лежит по этому адресу. Если там ключи — сразу отозвать их. Если файл лежит законно — внести его в securityAllow.');
        }
        foreach ($sec['errors'] as $d => $e) $add('high', "$n: ошибки сервера " . humanDate($d) . ' — ' . $e, 'Сайт отвечал кодами 5xx: в это время страницы могли не открываться. Стоит посмотреть письма и панель хостинга.');
        foreach ($sec['spikes'] as $d => $x) $add('high', "$n: резкий скачок запросов " . humanDate($d) . " — {$x['lines']}",
            "Обычно около {$x['usual']} в день. Это может быть атака, сканер или собственная массовая проверка. Если сайт тормозит — включить защиту от ботов в панели хостинга (knowledge/security.md).");
    }
}
