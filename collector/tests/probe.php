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
eq(day(0)[H]['agents']['GPTBot']['/'], ['n' => 2, 'ok' => 2, 'other' => [], 'len' => [1000], 'mark' => true], 'две попытки на пару; только длина и признак');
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

// другая страница с кодом 200
$tiny = ['code' => 200, 'len' => 300, 'mark' => true];
fresh();
stub([H . '|/|OAI-SearchBot' => $tiny, H . '|/|GPTBot' => ['code' => 200, 'len' => 1000, 'mark' => false], H2 . '|/robots.txt|OAI-SearchBot' => ['code' => 200, 'len' => 1000, 'mark' => false]]);
run();
has(line(H), 'отдаёт другую страницу (возможно, проверка на робота) — OAI-SearchBot (одна ночь); GPTBot (одна ночь)', 'короче вдвое и без признака');
has(line(H2), 'другую страницу (возможно, проверка на робота) — OAI-SearchBot', 'robots.txt без User-agent');
hasNot(line(H), 'отказы', 'подмена названа отказом');
eq([day(0)[H]['agents']['OAI-SearchBot']['/']['other'], day(0)[H]['agents']['OAI-SearchBot']['/']['len']], [['короче' => 4], [300]], 'в файле только длина и исход');
eq(attention(H, 'high'), '', 'одна ночь подмены не «важно»');
has(attention(H, 'mid'), 'другая страница', 'одна ночь — «посмотреть»');
night(); run();
has(line(H), 'OAI-SearchBot (2 ночи подряд)', 'две ночи подмены');
has(attention(H, 'high'), 'OAI-SearchBot', 'две ночи у робота ответов — «важно»');
hasNot(attention(H, 'high'), 'GPTBot', 'роботу обучения не «важно»');
has(attention(H, 'mid'), 'GPTBot', 'роботу обучения — «посмотреть»');
// повтор в тот же день не стирает
stub([]); run();
has(line(H), 'сегодня раньше другую страницу получали: OAI-SearchBot, GPTBot', 'удачный повтор стёр подмену');
// порог: ровно вдвое — та же страница
fresh();
stub([H . '|/|GPTBot' => ['len' => 500], H . '|/|CCBot' => ['len' => 2000]]);
run();
has(line(H), 'все 16', 'разница ровно вдвое принята за подмену');
// одна попытка из двух — плавающий; 403 вместе с заглушкой — отказ
fresh();
stub([H . '|/|GPTBot' => [$tiny, '200'], H . '|/|CCBot' => ['403', $tiny]]);
run();
has(line(H), 'плавающие отказы (часть попыток) — GPTBot: заглушка ×', 'часть попыток');
has(line(H), 'отказы роботам — CCBot', 'смесь отказа и заглушки — отказ');
// длиннее у одного робота, у остальных как у браузера — подмена у этого робота
fresh();
stub([H . '|/|GPTBot' => ['len' => 5000]]);
run();
has(line(H), 'другую страницу (возможно, проверка на робота) — GPTBot', 'заглушка длиннее настоящей страницы');
// порог: чуть больше вдвое — другая страница
foreach ([499, 2001] as $len) {
    fresh();
    stub([H . '|/|GPTBot' => ['len' => $len]]);
    run();
    has(line(H), 'другую страницу (возможно, проверка на робота) — GPTBot', "порог $len");
}
// все роботы получают страницу намного длиннее или короче браузерной: чья настоящая, неизвестно — не выше «посмотреть»
foreach ([['len' => 100], ['len' => 5000]] as $i => $browser) {
    fresh();
    stub([H . '|/|browser' => $browser]);
    run(); night(); run();
    has(line(H), 'по / роботам и браузеру отдаются разные страницы (роботам намного ' . ['длиннее', 'короче'][$i], 'разные страницы');
    hasNot(line(H), 'другую страницу (возможно', 'хостинг обвинён');
    hasNot(line(H), 'все 16', 'разные страницы приняты за успех');
    eq(attention(H, 'high'), '', 'разные страницы стали «важно»');
    has(attention(H, 'mid'), 'отдаются разные страницы', 'нет вывода о разных страницах');
}
// вместо robots.txt всем веб-страница, а на главной роботам отказ: отказ остаётся, совета про защиту из-за robots.txt нет
$web = ['code' => 200, 'len' => 1000, 'mark' => false, 'page' => true];
fresh();
stub([H . '|/robots.txt|*' => $web, H . '|/|GPTBot' => 403, H . '|/|OAI-SearchBot' => $tiny]);
run(); night(); run();
has(line(H), 'на /robots.txt сайт отдаёт веб-страницу — файла, похоже, нет', 'веб-страница вместо robots.txt');
has(line(H), 'отказы роботам — GPTBot: 403', 'отказ по главной погашен');
has(line(H), 'другую страницу (возможно, проверка на робота) — OAI-SearchBot (2 ночи подряд)', 'подмена по главной погашена');
has(attention(H, 'high'), 'OAI-SearchBot', 'подмена по главной не «важно»');
has(attention(H, 'mid'), 'файла, похоже, нет', 'нет вывода о robots.txt');
hasNot(json_encode(sum()['attention'], JSON_UNESCAPED_UNICODE), 'разные страницы', 'отсутствие robots.txt названо заглушкой');
// только веб-страница вместо robots.txt: вывод «все подписи» остаётся; 403, 503, обрыв и 429 на robots.txt в силе
fresh();
stub([H . '|/robots.txt|*' => $web]);
run();
has(line(H), 'все 16 подписей; на /robots.txt', 'пояснение отменило вывод');
fresh();
stub([H . '|/robots.txt|*' => $web, H . '|/robots.txt|GPTBot' => 403, H . '|/robots.txt|CCBot' => 503, H . '|/robots.txt|bingbot' => '000', H . '|/robots.txt|YandexBot' => 429]);
run();
foreach (['GPTBot: 403', 'CCBot: 503', 'bingbot: нет ответа', 'YandexBot: 429'] as $part) has(line(H), $part, 'явный отказ на robots.txt');
// браузеру веб-страница, а роботам файл — это не «файла нет»
fresh();
stub([H . '|/robots.txt|*' => '200', H . '|/robots.txt|browser' => $web]);
run();
has(line(H), 'заглушку показывают браузеру', 'веб-страница только у браузера');
hasNot(line(H), 'файла, похоже, нет', 'файл есть');
// страницу поменяли посреди пробы: робот совпал со свежим браузерным ответом
fresh();
stub([H . '|/|browser' => [['len' => 1000], ['len' => 400], ['len' => 900]], H . '|/|' . probeAgents()[0] => ['len' => 400]]);
run();
hasNot(line(H), 'другую страницу', 'смена страницы принята за подмену');
// динамическая главная: контрольные длины скачут — по длине не судим, по признакам судим
fresh();
stub([H . '|/|browser' => [['len' => 1000], ['len' => 2500]], H . '|/|GPTBot' => [['len' => 1000], ['len' => 2500]], H . '|/|OAI-SearchBot' => $tiny,
    H . '|/|CCBot' => ['len' => 1000, 'mark' => false]]);
run();
has(line(H), 'длину по / не сравниваем', 'динамическая страница');
hasNot(line(H), 'OAI-SearchBot', 'длина при скачущем контрольном');
hasNot(line(H), 'GPTBot', 'динамическая страница: ложная подмена');
has(line(H), 'другую страницу (возможно, проверка на робота) — CCBot', 'признак при скачущем контрольном');
// контрольный запрос «до» и «после» совпал, а рядом с расхождением — нет: это тоже динамика
fresh();
stub([H . '|/|browser' => [['len' => 1000], ['len' => 2500], ['len' => 2500], ['len' => 1000]], H . '|/|' . probeAgents()[0] => ['len' => 3000]]);
run();
has(line(H), 'длину по / не сравниваем', 'длины ответов рядом с расхождением не запомнены');
// отказ и подмена — одна цепочка ночей
fresh();
stub([H . '|/|OAI-SearchBot' => 403]); run(); night(2); stub([H . '|/|OAI-SearchBot' => $tiny]); run();
has(line(H), 'OAI-SearchBot (2 ночи подряд)', 'отказ, потом подмена — две ночи');
has(attention(H, 'high'), 'OAI-SearchBot', 'две ночи разного исхода — «важно»');
night(); stub([H . '|/|OAI-SearchBot' => 403]); run();
has(line(H), 'OAI-SearchBot: 403 ×4 (3 ночи подряд)', 'подмена, потом отказ');
// 429 вперемешку с заглушкой — плавающее
fresh();
stub([H . '|/|GPTBot' => [429, $tiny]]);
run();
has(line(H), 'плавающие отказы (часть попыток) — GPTBot:', '429 с заглушкой');
hasNot(line(H), 'другую страницу', '429 с заглушкой названы полной подменой');
hasNot(line(H), 'отказы роботам', '429 с заглушкой названы отказом');
// чтение, оборванное пределом: ни длина, ни пропавший </html> ничего не значат
$full = ['code' => '200', 'len' => 900, 'mark' => true, 'cut' => false];
$big = ['code' => '200', 'len' => PROBE_BYTES + 100, 'mark' => false, 'cut' => true];
eq([probeDiffers($big, $full), probeDiffers($full, ['len' => PROBE_BYTES + 100, 'mark' => false, 'cut' => true] + $full), probeDiffers(['mark' => false] + $full, $full)], ['', '', 'заглушка'], 'оборванное чтение');
// с 404 и перенаправлением не сравнивается
eq(probeDiffers(['code' => '200', 'len' => 1, 'mark' => false], ['code' => '404', 'len' => 900, 'mark' => false]), '', 'сравнение с 404');

// таблица подписей: что считается поломкой и что о ней говорится
$table = "$tmp/ua.json";
$load = function (string $text) use ($table): array { file_put_contents($table, $text); return probeUaLoad($table); };
$ua = fn(string $v) => json_encode(['GPTBot' => $v]);
foreach (['лишняя запятая' => '{"GPTBot":"GPTBot/1",}', 'не объект' => '["GPTBot/1"]', 'число' => '{"GPTBot":5}', 'null' => '{"GPTBot":null}', 'пусто' => $ua(''), 'пробел по краю' => $ua(' GPTBot/1'),
    'кавычка' => $ua('GPTBot/1 "x"'), 'косая черта' => $ua('GPTBot/1 \\x'), 'перевод строки' => $ua("GPTBot/1\nX: y"), 'нулевой байт' => $ua("GPTBot/1\0"), 'DEL' => $ua("GPTBot/1\x7f"),
    'длинная' => $ua('GPTBot/1 ' . str_repeat('x', 512)), 'без имени' => $ua('Mozilla/5.0'), 'чужое имя' => $ua('Googlebot/2.1'), 'опечатка в ключе' => '{"GPTbot":"GPTbot/1"}'] as $name => $text) {
    [$got, $error] = $load($text);
    eq([$got, $error !== null && str_starts_with($error, 'user-agents.json: ')], [[], true], "поломка таблицы: $name");
    if (str_contains($text, '"GPTBot":') && $name !== 'лишняя запятая') has($error, 'ключ «GPTBot»', "имя ключа: $name");
}
has($load('{"GPTbot":"GPTbot/1"}')[1], 'ключ «GPTbot»', 'имя неизвестного ключа');
eq(array_slice($load("\xEF\xBB\xBF" . '{"_c":"кавычка \" и\nперенос","GPTBot":"GPTBot/2"}'), 0, 2), [['GPTBot' => 'GPTBot/2'], null], 'пояснения не проверяются, BOM не мешает');
eq([$load('{}')[1], str_contains((string) $load('{}')[2], 'пуст')], [null, true], 'пустая таблица — предупреждение');
eq(probeUaLoad("$tmp/нет.json")[1] !== null, true, 'нет файла');
// битая таблица: журналы разбираются, проба называет ключ
file_put_contents($table, $ua('Mozilla/5.0'));
putenv("COLLECTOR_PROBE_UA=$table");
fresh(); stub([]);
$yesterday = date('d/M/Y', time() - 86400);
file_put_contents("$tmp/logs/" . H . '.access.log', "203.0.113.5 - - [$yesterday:12:00:00 +0300] \"GET / HTTP/1.1\" 200 100 \"-\" \"Mozilla/5.0 (compatible; GPTBot/1.2)\"\n");
[$rc, $out] = cli('all');
$health = json_decode(file_get_contents("$tmp/data/health.json"), true);
eq([is_file("$tmp/data/" . H . '/logs/' . date('Y-m-d', time() - 86400) . '.json'), $health['logs']['ok'], $health['probe']['ok']], [true, true, false], 'битая таблица остановила разбор журналов');
has($health['logs']['note'], 'ключ «GPTBot»', 'предупреждение у журналов');
has($health['probe']['error'], 'ключ «GPTBot»', 'ошибка пробы');
has(txt(), 'ключ «GPTBot»', 'поломка таблицы не видна в сводке');
putenv('COLLECTOR_PROBE_UA');
run('logs'); run();
eq([json_decode(file_get_contents("$tmp/data/health.json"), true)['logs']['note'], probeHealth()['ok']], ['', true], 'после починки предупреждение осталось');
unlink("$tmp/data/" . H . '/logs/' . date('Y-m-d', time() - 86400) . '.json');

// настоящий запрос пробы: на свой компьютер по HTTP, без подложенных ответов
file_put_contents("$tmp/router.php", <<<'ROUTER'
<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(__DIR__ . '/seen.log', $_SERVER['REQUEST_URI'] . ' ' . ($_SERVER['HTTP_USER_AGENT'] ?? '') . "\n", FILE_APPEND);
$mode = trim((string) @file_get_contents(__DIR__ . '/mode'));
if ($mode === '403') { http_response_code(403); echo 'no'; }
elseif ($mode === 'cut') { header('Content-Length: 5000'); header('Connection: close'); echo '<html>short'; }
elseif ($mode === 'big') echo '<html>' . str_repeat('x', 3 * 1024 * 1024) . '</html>';
elseif ($mode === 'split') {
    // без буфера вывода: иначе PHP отдал бы всё одним куском и стык не проверялся бы
    while (ob_get_level()) ob_end_flush();
    echo '<html>' . str_repeat('x', 500) . '</ht'; flush(); usleep(300000); echo 'ml>';
}
elseif ($path === '/robots.txt') echo $mode === 'page' ? '<html>no file</html>' : "# x\nUser-agent: *\nAllow: /\n";
else echo $mode === 'nomark' ? '<html>open' : '<HTML>page</HTML>';
ROUTER);
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$tmp/router.php"], [1 => ['file', "$tmp/server.log", 'w'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(function () use ($server): void { if (is_resource($server)) proc_terminate($server); });
for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $port)); $i++) usleep(50000);
eq((bool) $up, true, 'местный сервер не поднялся');
fclose($up);
boot($code);
putenv('COLLECTOR_PROBE_STUB'); putenv("COLLECTOR_PROBE_BASE=http://127.0.0.1:$port");
$get = function (string $mode, string $path = '/', string $agent = 'GPTBot') use ($tmp): array { file_put_contents("$tmp/mode", $mode); return probeFetch(H, $path, $agent); };
$r = $get('ok');
eq([$r['code'], $r['len'], $r['mark'], $r['page'], $r['cut']], ['200', 17, true, true, false], 'настоящий запрос: главная');
$r = $get('ok', '/robots.txt', 'ClaudeBot');
eq([$r['code'], $r['mark'], $r['page']], ['200', true, false], 'настоящий запрос: строка User-agent');
$r = $get('page', '/robots.txt', PROBE_CONTROL);
eq([$r['mark'], $r['page']], [false, true], 'настоящий запрос: веб-страница вместо robots.txt');
eq($get('nomark')['mark'], false, 'настоящий запрос: нет </html>');
eq($get('split')['mark'], true, 'настоящий запрос: </html> на стыке кусков');
eq($get('403')['code'], '403', 'настоящий запрос: отказ');
eq($get('cut')['code'], '000', 'настоящий запрос: обрыв — не 200');
$r = $get('big');
eq([$r['code'], $r['cut'], $r['mark']], ['200', true, false], 'настоящий запрос: предел чтения');
$seen = (string) file_get_contents("$tmp/seen.log");
has($seen, '/?collector-probe=1 ' . json_decode(file_get_contents("$code/lib/user-agents.json"), true)['GPTBot'] . "\n", 'отправлена не полная строка');
has($seen, '/robots.txt?collector-probe=1 Mozilla/5.0 (compatible; ClaudeBot/1.0)' . "\n", 'простой вид');
has($seen, '/robots.txt?collector-probe=1 ' . PROBE_BROWSER . "\n", 'контрольная строка');
// переменная действует только для 127.0.0.1 по HTTP
$src = (string) file_get_contents("$code/lib/probe.php");
has($src, "preg_match('~^http://127\\.0\\.0\\.1:\\d+$~D', \$local)", 'проверочный адрес не ограничен своим компьютером');
putenv('COLLECTOR_PROBE_BASE'); putenv("COLLECTOR_PROBE_STUB=$tmp/stub.json");
proc_terminate($server);

// полные строки подписей: пробой посылаются они, в журнале узнаются и они, и простой вид
foreach (probeAgents() as $sig) {
    $full = probeUa($sig);
    eq([agentOf($full)[0] ?? null, isProbeRequest('GET', '/?' . PROBE_MARK, $full), isProbeRequest('GET', '/?' . PROBE_MARK, "Mozilla/5.0 (compatible; $sig/0.1)"), isProbeRequest('GET', '/a/?' . PROBE_MARK, $full)],
        [$sig, true, true, false], "строки пробы: $sig");
}
eq([probeUa('ClaudeBot'), str_contains(probeUa('GPTBot'), '+https://openai.com/gptbot'), probeUaLoad(probeUaFile())[1]], [probeUaPlain('ClaudeBot'), true, null], 'таблица подписей');
foreach (['GoogleOther', 'meta-externalagent', 'Applebot'] as $other) eq(isProbeRequest('GET', '/?' . PROBE_MARK, "Mozilla/5.0 (compatible; $other/1.0)"), false, "не опрашиваемая подпись: $other");
eq(isProbeRequest('GET', '/?' . PROBE_MARK, PROBE_BROWSER . ' x'), false, 'чужой браузер');

// строки пробы в журнале не считаются никем; всё, что не совпало точно, считается
$at = date('d/M/Y', time() - 86400);
$log = fn(string $target, string $ua, int $st = 200, string $method = 'GET') => "203.0.113.5 - - [$at:12:00:00 +0300] \"$method $target HTTP/1.1\" $st 100 \"-\" \"$ua\"";
$gpt = probeUa('GPTBot');
$dayFileLog = "$tmp/data/" . H . '/logs/' . date('Y-m-d', time() - 86400) . '.json';
$dayLog = fn() => json_decode(file_get_contents($dayFileLog), true);
file_put_contents("$tmp/logs/" . H . '.access.log', implode("\n", [
    $log('/?collector-probe=1', $gpt), $log('/robots.txt?collector-probe=1', $gpt), $log('/?collector-probe=1', $gpt, 403), $log('/?collector-probe=1', PROBE_BROWSER, 503),
    $log('/?collector-probe=1&x', $gpt), $log('/?collector-probe=1', $gpt, 200, 'POST'), $log('/.env?collector-probe=1', $gpt, 404),
    $log('/?collector-probe=1', 'sqlmap/1.7', 503), $log('/?collector-probe=1', 'Mozilla/5.0 (compatible; meta-externalagent/1.1)'),
]) . "\n");
run('logs');
$d = $dayLog();
eq([$d['lines'], $d['status'], $d['security']['probes']], [5, ['2xx' => 3, '4xx' => 1, '5xx' => 1], 1], 'строки пробы или чужие строки');
// прежние пробы с другой версией в строке визитами не становятся; чужие строки с меткой потолок не тратят
unlink($dayFileLog);
file_put_contents("$tmp/logs/" . H . '.access.log', implode("\n", [...array_fill(0, PROBE_LOG_CAP + 5, $log('/?collector-probe=1', 'sqlmap/1.7', 503)),
    $log('/?collector-probe=1', 'Mozilla/5.0 (compatible; ChatGPT-User/0.9)'), $log('/robots.txt?collector-probe=1', 'Mozilla/5.0 (compatible; ChatGPT-User/2.0)')]) . "\n");
run('logs');
eq([$dayLog()['lines'], $dayLog()['rows'], $dayLog()['other']], [PROBE_LOG_CAP + 5, [], []], 'своя проба попала в заходы');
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
