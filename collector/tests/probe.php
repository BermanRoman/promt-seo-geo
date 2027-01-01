<?php
// Проба роботов: без сети, на подложенных ответах (COLLECTOR_PROBE_STUB). Запускается из smoke.sh.
declare(strict_types=1);

$code = dirname(__DIR__);
foreach (['util', 'security', 'ranges', 'logs', 'insights', 'summary', 'dashboard'] as $m) require "$code/lib/$m.php";
date_default_timezone_set('Europe/Moscow');

$tmp = sys_get_temp_dir() . '/collector-probe-' . getmypid();
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));

const H = 'a.example.ru';
const H2 = 'b.example.ru';

function eq(mixed $got, mixed $want, string $what): void
{
    if ($got !== $want) { echo "✗ проба: $what — получено " . json_encode($got, JSON_UNESCAPED_UNICODE) . ', ждали ' . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n"; exit(1); }
}
function has(string $text, string $part, string $what): void { eq(str_contains($text, $part), true, "$what: нет «{$part}» в «" . mb_substr($text, 0, 1500) . '»'); }
function hasNot(string $text, string $part, string $what): void { eq(str_contains($text, $part), false, "$what: лишнее «{$part}» в «" . mb_substr($text, 0, 1500) . '»'); }

foreach (['data/_probe', 'logs', 'www/' . H, 'www/' . H2] as $d) mkdir("$tmp/$d", 0700, true);
foreach ([H, H2] as $h) file_put_contents("$tmp/www/$h/sitemap-0.xml", "<urlset><url><loc>https://$h/</loc></url></urlset>");
$env = ['CONFIG' => "$tmp/sites.json", 'DATA' => "$tmp/data", 'LOGS' => "$tmp/logs", 'WWW' => "$tmp/www", 'ENV' => "$tmp/none", 'GSC_KEY' => "$tmp/none.json",
    'RANGES' => "$tmp/no-ranges", 'RANGES_OFFLINE' => '1', 'FEED' => "$tmp/feed", 'PROBE_STUB' => "$tmp/stub.json"];
foreach ($env as $k => $v) putenv("COLLECTOR_$k=$v");

function conf(array $extra = [], array $sites = [H, H2]): void { global $tmp; file_put_contents("$tmp/sites.json", json_encode(['sites' => $sites] + $extra)); }
function stub(array $rules): void { global $tmp; file_put_contents("$tmp/stub.json", json_encode((object) $rules, JSON_UNESCAPED_UNICODE)); }
function cli(string $args): array
{
    global $code;
    $out = [];
    exec('php ' . escapeshellarg("$code/collect.php") . " $args 2>&1", $out, $rc);
    return [$rc, implode("\n", $out)];
}
function run(string $args = 'probe'): void
{
    [$rc, $text] = cli($args);
    eq([$rc, preg_match('/Warning|Fatal|Deprecated/', $text)], [0, 0], "запуск $args: $text");
}
function txt(): string { global $tmp; return (string) file_get_contents("$tmp/data/summary.txt"); }
function sum(): array { global $tmp; return json_decode(file_get_contents("$tmp/data/summary.json"), true); }
function probeHealth(): array { global $tmp; return json_decode(file_get_contents("$tmp/data/health.json"), true)['probe'] ?? []; }
function line(string $host): string { preg_match('/Пускает ли хостинг.*?\n\n/su', txt(), $m); preg_match('/^  ' . preg_quote($host) . ': (.*)$/mu', $m[0] ?? '', $l); return $l[1] ?? ''; }
function attention(string $host, string $level): string
{
    return implode(' | ', array_column(array_filter(sum()['attention'], fn($a) => $a['level'] === $level && str_starts_with($a['title'], "$host:")), 'title'));
}
function ago(int $n): string { return (new DateTimeImmutable(date('Y-m-d') . ' 12:00'))->modify(-$n . ' days')->format('Y-m-d'); }
function dayFile(int $n): string { global $tmp; return "$tmp/data/_probe/" . ago($n) . '.json'; }
function day(int $n): array { return json_decode(file_get_contents(dayFile($n)), true)['sites']; }
// сегодняшняя проба становится пробой n ночей назад: переносится и файл, и время внутри
function night(int $n = 1): void
{
    $j = json_decode(file_get_contents(dayFile(0)), true);
    foreach ($j['sites'] as &$rec) {
        $rec['at'] -= $n * 86400;
        foreach ($rec['past'] ?? [] as $i => $b) $rec['past'][$i]['at'] -= $n * 86400;
    }
    file_put_contents(dayFile($n), json_encode($j));
    unlink(dayFile(0));
}
function fresh(): void { global $tmp; exec('rm -rf ' . escapeshellarg("$tmp/data/_probe")); mkdir("$tmp/data/_probe"); }

conf();

// подписи берутся из таблицы AGENTS
$agents = probeAgents();
eq(count($agents), 16, 'число подписей');
eq(array_values(array_intersect($agents, ['Google-Extended', 'Applebot-Extended', 'YandexAdditional', 'meta-externalagent', 'GoogleOther'])), [], 'лишние подписи');
eq(array_values(array_intersect(['Googlebot', 'YandexBot', 'bingbot'], $agents)), ['Googlebot', 'YandexBot', 'bingbot'], 'поисковые роботы');
// своих запросов за проход, даже когда отказывает всё, меньше потолка журнала
eq((4 + count($agents) * 2 * PROBE_ATTEMPTS * 3) < PROBE_LOG_CAP, true, 'потолок журнала меньше одного прохода');

// все проходят
stub([]);
run();
eq(line(H), 'хостинг отдаёт роботам нейросетей и поисковиков: все 16 подписей', 'все проходят');
eq(day(0)[H]['agents']['GPTBot']['/'], ['n' => 2, 'ok' => 2, 'other' => []], 'две попытки на пару');
eq([day(0)[H]['control']['/robots.txt']['n'], is_int(day(0)[H]['at'])], [2, true], 'контрольный запрос и время');
eq(attention(H, 'high') . attention(H, 'mid'), '', 'выводы без отказов');
has(txt(), 'проба роботов нейросетей: в порядке', 'здоровье');

// отказ во всех попытках: первая ночь — заметка, вторая — важно; роботы обучения — не выше «посмотреть»
fresh();
stub([H . '|*|GPTBot' => 403, H . '|*|OAI-SearchBot' => 403, H2 . '|/|CCBot' => 'пусто']);
run();
has(line(H), 'GPTBot: 403 ×8 (одна ночь)', 'первая ночь: повтор после отказа');
has(line(H2), 'CCBot: пусто ×4', 'пустой ответ');
eq(attention(H, 'high'), '', 'одна ночь не «важно»');
has(attention(H, 'mid'), 'разовый отказ', 'одна ночь — заметка');
night();
stub([H . '|*|GPTBot' => 403, H . '|*|OAI-SearchBot' => 403]);
run();
has(line(H), 'OAI-SearchBot: 403 ×8 (2 ночи подряд)', 'вторая ночь');
eq(attention(H, 'high'), 'a.example.ru: хостинг не пускает роботов — OAI-SearchBot', 'важно только роботу ответов');
has(attention(H, 'mid'), 'роботов обучения — GPTBot', 'роботу обучения — «посмотреть»');
eq(attention(H2, 'high') . attention(H2, 'mid'), '', 'прошедшая блокировка забыта');
// вчерашняя проба берётся, если сегодняшней нет
night();
run('summary');
has(line(H), 'OAI-SearchBot: 403', 'вчерашняя проба не взята');
// поисковый робот — «важно», с оговоркой про сверку адресов
fresh();
stub([H . '|*|YandexBot' => 403]);
run(); night(); run();
has(attention(H, 'high'), 'YandexBot', 'поисковый робот');

// плавающий отказ и 429 — не «не пускает»
fresh();
stub([H . '|/|OAI-SearchBot' => [200, 503], H2 . '|*|OAI-SearchBot' => 429]);
run(); night(); run();
has(line(H), 'плавающие отказы (часть попыток) — OAI-SearchBot: 503', 'плавающий 503');
has(line(H2), 'хостинг ограничивает частоту', '429');
eq(attention(H, 'high') . attention(H2, 'high'), '', 'плавающий отказ или 429 стали «важно»');
hasNot(json_encode(sum()['attention'], JSON_UNESCAPED_UNICODE), 'не пускает', 'слова «не пускает»');
// браузер рядом с отказом не прошёл — не судим
fresh();
stub([H . '|/|browser' => [200, 503, 200], H . '|/|GPTBot' => 403]);
run();
hasNot(line(H), 'отказы роботам', 'браузер рядом не прошёл');

// недоступность главнее отказов: главная не открывается браузеру, robots.txt открывается
fresh();
stub([H . '|/|*' => 503, H . '|/robots.txt|GPTBot' => 403]);
run(); night(); run();
has(line(H), 'сайт недоступен', 'главная 503');
hasNot(line(H), 'отказы', 'недоступность и отказы вместе');
has(attention(H, 'high'), 'сайт недоступен', 'недоступность две ночи');
hasNot(json_encode(sum()['attention'], JSON_UNESCAPED_UNICODE), 'не пускает', 'недоступность принята за блокировку');
fresh();
stub([H . '|/|*' => 404]);
run();
has(line(H), 'сайт недоступен', '404 главной — не норма');
fresh();
stub([H . '|*|*' => 403]);
run();
has(line(H), 'закрыт для всех запросов без браузера', '403 всем');
has(line(H), '"probe": false', 'подсказка');
eq(day(0)[H]['agents'], [], 'недоступный сайт подписями не опрашивается');
// все сайты лежат — ошибка в здоровье
fresh();
stub(['*|*|browser' => 503]);
run();
eq([probeHealth()['ok'], str_contains((string) probeHealth()['error'], 'ни один сайт')], [false, true], 'лежат все сайты');

// ночи, когда главная не открывалась, не идут в счёт отказов роботам
fresh();
stub([H . '|/|*' => 503, H . '|/robots.txt|OAI-SearchBot' => 403]);
run(); night(1);
stub([H . '|/robots.txt|OAI-SearchBot' => 403]);
run();
has(line(H), 'OAI-SearchBot: 403 ×4 (одна ночь)', 'ночь недоступности засчитана как отказ');
// перенаправление главной — не «все подписи проходят»; 404 на robots.txt — норма
fresh();
stub([H . '|/|*' => 301, H . '|/robots.txt|*' => 404, H2 . '|/|GPTBot' => 302]);
run();
has(line(H), 'главная перенаправляет (301), страницу проба не видела', 'перенаправление');
hasNot(line(H), 'все 16', 'перенаправление принято за успех');
has(attention(H, 'mid'), 'главная перенаправляет', 'заметка о перенаправлении');
has(line(H2), 'GPTBot: 302', 'перенаправление только роботу — отказ');

// счёт ночей: пропуск и сбой контроля не обнуляют, ночь без отказа обнуляет
fresh();
stub(['*|*|OAI-SearchBot' => 403]); run(); night(4);
stub([H . '|*|*' => 503]); run(); night(2);
stub(['*|*|OAI-SearchBot' => 403]); run();
has(line(H), '(2 ночи подряд)', 'пропуск и сбой контроля обнулили счёт');
fresh();
run(); night(3); stub([]); run(); night(1); stub(['*|*|OAI-SearchBot' => 403]); run();
has(line(H), '(одна ночь)', 'ночь без отказа не обнулила счёт');
// меньше 12 часов — не две ночи
fresh();
run(); night();
$j = json_decode(file_get_contents(dayFile(1)), true);
foreach ($j['sites'] as &$rec) $rec['at'] = time() - 1200;
unset($rec);
file_put_contents(dayFile(1), json_encode($j));
run();
has(line(H), '(одна ночь)', 'две пробы за 20 минут');
// повторный запуск за день не теряет отказ этого дня
fresh();
stub(['*|*|OAI-SearchBot' => 403]); run(); stub([]); run();
has(line(H), 'сегодня раньше отказ получали: OAI-SearchBot', 'удачный повтор стёр отказ');
night(); stub(['*|*|OAI-SearchBot' => 403]); run();
has(line(H), '(2 ночи подряд)', 'отказ ночи потерян после повтора');

// выключенная проба, probeSkip, сайт с "logs": false, запуск по одному сайту
fresh();
conf(['siteOptions' => [H => ['probe' => false], H2 => ['logs' => false, 'probeSkip' => ['Bytespider', 'CCBot']]]]);
stub(['*|*|OAI-SearchBot' => 403, '*|*|CCBot' => 403]);
run();
eq(line(H), 'проба выключена', 'probe: false');
has(line(H2), 'OAI-SearchBot: 403', 'logs: false проверяется');
eq([isset(day(0)[H2]['agents']['CCBot']), count(day(0)[H2]['agents'])], [false, 14], 'probeSkip');
hasNot(line(H2), 'CCBot', 'probeSkip в сводке');
eq(array_keys(day(0)), [H2], 'выключенный сайт не опрашивался');
conf(); run('probe --site ' . H);
eq(count(day(0)), 2, '--site стёр другой сайт');
foreach ([['probe' => 'false'], ['probe' => null], ['probe' => 0], ['probeSkip' => 'CCBot'], ['probeSkip' => ['NoSuchBot']]] as $bad) {
    conf(['siteOptions' => [H => $bad]]);
    [$rc, $out] = cli('summary');
    eq([$rc, str_contains($out, 'siteOptions ' . H)], [1, true], 'негодная настройка принята: ' . json_encode($bad));
}
conf(sites: ["a.example.ru\n"]);
eq(cli('summary')[0], 1, 'имя сайта с переводом строки');
conf(sites: []); run();
eq(probeHealth()['note'], 'в sites.json нет сайтов', 'пустой список сайтов');
// пример настроек запускается
copy("$code/sites.example.json", "$tmp/sites.json");
run('summary');
conf();

// хранение: 30 дней и не из будущего; посторонние файлы не трогаются
fresh(); stub([]);
foreach ([29, 30, 45, -1, -2, -150] as $i) file_put_contents(dayFile($i), '{"sites":{}}');
file_put_contents("$tmp/data/_probe/note.json", '{}');
run();
eq(array_map(fn($i) => is_file(dayFile($i)), [29, 30, 45, -1, -2, -150]), [true, false, false, true, false, false], 'хранение');
eq(is_file("$tmp/data/_probe/note.json"), true, 'посторонний файл');

// порча: битый сегодняшний откладывается, огромный не читается, негодная запись не роняет сводку
fresh();
file_put_contents(dayFile(0), '{"sites":');
run('probe --site ' . H);
eq(count(glob(dayFile(0) . '.bad-*')), 1, 'битый файл затёрт молча');
has(probeHealth()['note'], 'отложен', 'здоровье о битом файле');
fresh();
file_put_contents(dayFile(0), '{"sites":{"' . H2 . '":{"x":"' . str_repeat('x', PROBE_FILE_BYTES) . '"}}}');
run('summary');
eq(line(H2), 'свежей пробы нет', 'огромный файл прочитан');
fresh();
$cells = array_fill_keys(probeAgents(), ['/' => [], '/robots.txt' => 'x']);
$ok = ['n' => 2, 'ok' => 2, 'other' => []];
file_put_contents(dayFile(0), json_encode(['sites' => [H => ['control' => 'x', 'agents' => 'x'], H2 => ['control' => ['/' => $ok, '/robots.txt' => $ok], 'agents' => $cells]]]));
run('summary');
has(line(H), 'запись пробы не читается', 'негодная запись');
has(line(H2), 'проверено 0 из 16', 'пустые клетки засчитаны');
hasNot(line(H2), 'не хватило времени', 'порча названа нехваткой времени');
eq(probeOutcomes(['ok' => 0, 'other' => ["403\n" => 1]]), [], 'код с переводом строки');
// одна пустая клетка из двух — подпись не проверена
fresh();
$one = array_fill_keys(probeAgents(), ['/' => $ok, '/robots.txt' => []]);
file_put_contents(dayFile(0), json_encode(['sites' => [H => ['control' => ['/' => $ok, '/robots.txt' => $ok], 'agents' => $one]]]));
run('summary');
has(line(H), 'проверено 0 из 16', 'половина клетки засчитана');
// негодный probe в прежней сводке при сбое сайта
foreach (['x', ['state' => 'refused'], ['state' => 'refused', 'refused' => 'x', 'checked' => 1, 'total' => 1], [], ['state' => 'ok'], ['state' => 'ok', 'checked' => 1, 'total' => 1],
    ['state' => 'refused', 'refused' => ['GPTBot' => 'x'], 'flaky' => [], 'limited' => [], 'unclear' => [], 'checked' => 1, 'total' => 1]] as $bad) {
    $s = sum();
    $s['sites'][H]['probe'] = $bad;
    file_put_contents("$tmp/data/summary.json", json_encode($s));
    mkdir("$tmp/data/" . H . '/google', 0700, true);
    file_put_contents("$tmp/data/" . H . '/google/urls.json', '{');
    run('summary');
    has(line(H), 'данные пробы не читаются', 'негодная запись в прежней сводке: ' . json_encode($bad));
    unlink("$tmp/data/" . H . '/google/urls.json');
    rmdir("$tmp/data/" . H . '/google');
}

// очередь: первым идёт тот, кто дольше без пробы; без пробы больше трёх ночей — так и сказано
fresh();
run(); night(5);
run('probe --site ' . H);
[, $out] = cli('probe');
eq(strpos($out, 'проба ' . H2) < strpos($out, 'проба ' . H), true, 'очередь');
fresh(); run(); night(5); run('summary');
eq(line(H), 'свежей пробы нет больше 3 ночей', 'давняя проба');

// остановка по сроку внутри сайта
stub(['*sleep' => 20]);
boot($code);
eq(probeHost(H, microtime(true) - 1), null, 'срок вышел до начала');
$from = microtime(true);
$rec = probeHost(H, $from + 0.3);
eq([$rec['partial'] ?? false, count($rec['agents']) < 16, microtime(true) - $from < 0.5], [true, true, true], 'остановка по сроку внутри сайта');
eq($rec['control']['/']['n'], 1, 'контрольный после срока');

// свойства запроса, которые без сети проверяются только по тексту
$src = (string) file_get_contents("$code/lib/probe.php");
eq([str_contains($src, 'CURLOPT_FOLLOWLOCATION => false'), str_contains($src, 'CURLOPT_SSL_VERIFY'), str_contains($src, 'https://$host$path')], [true, false, true], 'перенаправления, проверка сертификата или схема');

// строки пробы в журнале не считаются никем; всё, что не совпало точно, считается
$at = date('d/M/Y', time() - 86400);
$log = fn(string $target, string $ua, int $st = 200, string $method = 'GET') => "203.0.113.5 - - [$at:12:00:00 +0300] \"$method $target HTTP/1.1\" $st 100 \"-\" \"$ua\"";
$gpt = probeUa('GPTBot');
$dayFileLog = "$tmp/data/" . H . '/logs/' . date('Y-m-d', time() - 86400) . '.json';
$dayLog = fn() => json_decode(file_get_contents($dayFileLog), true);
file_put_contents("$tmp/logs/" . H . '.access.log', implode("\n", [
    $log('/?collector-probe=1', $gpt), $log('/robots.txt?collector-probe=1', $gpt), $log('/?collector-probe=1', $gpt, 403), $log('/?collector-probe=1', PROBE_BROWSER, 503),
    $log('/?collector-probe=1&x', $gpt), $log('/?collector-probe=1', $gpt, 200, 'POST'), $log('/.env?collector-probe=1', $gpt, 404),
    $log('/?collector-probe=1', 'sqlmap/1.7', 503), $log('/?collector-probe=1', 'Mozilla/5.0 (compatible; GPTBot/1.2)'),
]) . "\n");
run('logs');
$d = $dayLog();
eq([$d['lines'], $d['status'], $d['security']['probes']], [5, ['2xx' => 3, '4xx' => 1, '5xx' => 1], 1], 'строки пробы или чужие строки');
// поток под видом пробы сверх потолка виден
unlink($dayFileLog);
file_put_contents("$tmp/logs/" . H . '.access.log', str_repeat($log('/?collector-probe=1', $gpt, 503) . "\n", PROBE_LOG_CAP + 500));
run('logs');
eq([$dayLog()['lines'], $dayLog()['status']], [500, ['5xx' => 500]], 'потолок строк пробы');

// дашборд
fresh(); stub(['*|*|OAI-SearchBot' => 403]); run();
boot($code);
has(dashboardContent(readJson(Ctx::$data . '/summary.json')), 'Проба роботов: отказы', 'строка на дашборде');

// ни в одном файле пробы и сводки нет адресов
foreach (glob("$tmp/data/{_probe/*.json,summary.*,health.json}", GLOB_BRACE) as $f) eq(preg_match('/\b\d{1,3}(\.\d{1,3}){3}\b/', str_replace([' 10_15_7', '143.0.0.0'], '', (string) file_get_contents($f))), 0, 'IP в ' . basename($f));
