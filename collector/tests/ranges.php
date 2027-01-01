<?php
// Сверка роботов по адресам: без сети, на подложенных списках из документационных сетей. Запускается из smoke.sh.
declare(strict_types=1);

$code = dirname(__DIR__);
foreach (['util', 'security', 'ranges', 'logs'] as $m) require "$code/lib/$m.php";
date_default_timezone_set('Europe/Moscow');

$tmp = sys_get_temp_dir() . '/collector-ranges-' . getmypid();
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));

const OK = '192.0.2.10';      // в списке 192.0.2.0/25
const BAD = '198.51.100.7';   // вне списка
const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/143.0 Safari/537.36';

function check(bool $ok, string $what): void
{
    if (!$ok) { echo "✗ сверка: $what\n"; exit(1); }
}

function eq(mixed $got, mixed $want, string $what): void
{
    check($got === $want, "$what — получено " . json_encode($got, JSON_UNESCAPED_UNICODE) . ', ждали ' . json_encode($want, JSON_UNESCAPED_UNICODE));
}

function dayName(int $n): string { return date('Y-m-d', time() - $n * 86400); }

// строка журнала; подпись без «bot» внутри, кроме самого имени робота
function line(string $ip, string $path, string $ua, int $status = 200, string $ref = '-', int $ago = 1): string
{
    if (preg_match('/^[A-Za-z._-]+$/', $ua)) $ua = "Mozilla/5.0 (compatible; $ua/1.0)";
    return "$ip - - [" . date('d/M/Y', time() - $ago * 86400) . ":12:00:00 +0300] \"GET $path HTTP/1.1\" $status 100 \"$ref\" \"$ua\"";
}

function many(int $n, string $line): array { return array_fill(0, $n, $line); }

final class Box
{
    public string $dir;
    public string $out = '';
    public function __construct(public array $sites = ['a.example.ru'], public array $conf = [])
    {
        global $tmp;
        static $i = 0;
        $this->dir = "$tmp/" . ++$i;
        foreach (['logs', 'data', 'www', 'ranges'] as $d) mkdir("$this->dir/$d", 0700, true);
        foreach ($sites as $h) {
            mkdir("$this->dir/www/$h");
            file_put_contents("$this->dir/www/$h/sitemap-0.xml", "<urlset><url><loc>https://$h/</loc></url><url><loc>https://$h/posts/a/</loc></url></urlset>");
        }
        $this->conf($conf);
        foreach (array_keys(RANGE_FILES) as $name) $this->ranges($name);
    }
    public function conf(array $conf): void { file_put_contents("$this->dir/sites.json", json_encode(['sites' => $this->sites] + $conf)); }
    public function ranges(string $name, array $list = ['192.0.2.0/25', '2001:db8:1::/48'], ?int $fetched = null): void
    {
        file_put_contents("$this->dir/ranges/$name.json", json_encode(['fetched' => $fetched ?? time(), 'ranges' => $list]));
    }
    public function drop(string $name): void { unlink("$this->dir/ranges/$name.json"); }
    public function log(array $lines, int $site = 0, int $flags = 0): void
    {
        file_put_contents("$this->dir/logs/{$this->sites[$site]}.access.log", implode("\n", $lines) . "\n", $flags);
    }
    private function env(): string
    {
        $env = ['CONFIG' => 'sites.json', 'DATA' => 'data', 'LOGS' => 'logs', 'WWW' => 'www', 'RANGES' => 'ranges', 'FEED' => 'feed', 'ENV' => 'none', 'GSC_KEY' => 'none'];
        return 'COLLECTOR_RANGES_OFFLINE=1 ' . implode(' ', array_map(fn($k, $v) => "COLLECTOR_$k=" . escapeshellarg("$this->dir/$v"), array_keys($env), $env));
    }
    public function run(string $args = 'logs'): int
    {
        global $code;
        exec($this->env() . ' php ' . escapeshellarg("$code/collect.php") . " $args 2>&1", $out, $rc);
        $this->out = implode("\n", $out);
        return $rc;
    }
    public function page(): string
    {
        global $code;
        $php = 'foreach (["util","security","ranges","logs","insights","summary","dashboard"] as $m) require "lib/$m.php"; boot(getcwd()); echo dashboardContent(readJson(Ctx::$data . "/summary.json"));';
        return (string) shell_exec('cd ' . escapeshellarg($code) . ' && ' . $this->env() . ' php -r ' . escapeshellarg($php));
    }
    public function file(int $ago = 1, int $site = 0): string { return "$this->dir/data/{$this->sites[$site]}/logs/" . dayName($ago) . '.json'; }
    public function day(int $ago = 1, int $site = 0): ?array { $f = $this->file($ago, $site); return is_file($f) ? json_decode(file_get_contents($f), true) : null; }
    public function put(mixed $day, int $ago = 1, int $site = 0, ?string $raw = null): void
    {
        $f = $this->file($ago, $site);
        if (!is_dir(dirname($f))) mkdir(dirname($f), 0700, true);
        file_put_contents($f, $raw ?? json_encode($day));
    }
    // «ok/fake/none» подписи
    public function v(string $sig, int $ago = 1, int $site = 0): ?string
    {
        $v = $this->day($ago, $site)['verify'][$sig] ?? null;
        return $v ? "{$v['ok']}/{$v['fake']}/{$v['none']}" : null;
    }
    public function n(string $sig, int $site = 0): int
    {
        return array_sum(array_map(fn($r) => $r['ua'] === $sig ? $r['n'] : 0, $this->day(1, $site)['rows'] ?? []));
    }
    public function txt(): string { return (string) file_get_contents("$this->dir/data/summary.txt"); }
    public function health(): array { return json_decode(file_get_contents("$this->dir/data/health.json"), true)['ranges'] ?? []; }
}

// ——— разбор скачанного файла и подписи
$p = fn(array ...$x) => rangeParse(json_encode(['creationTime' => 'x', 'prefixes' => $x]));
eq($p(['ipv4Prefix' => '192.0.2.0/25'], ['ipv6Prefix' => '2001:db8::/32']), ['192.0.2.0/25', '2001:db8::/32'], 'разбор файла: ipv4Prefix и ipv6Prefix');
eq($p(['ipv4Prefix' => '192.0.2.0/25', 'ipv6Prefix' => '2001:db8::/32']), ['192.0.2.0/25', '2001:db8::/32'], 'разбор файла: оба ключа в одной записи');
eq($p(['ipv4Prefix' => '192.0.2.0/25'], ['ipv4Prefix' => '192.0.2.0/33']), null, 'разбор файла: битая строка отвергает файл целиком');
eq($p(['ipv4Prefix' => '0.0.0.0/0']), null, 'разбор файла: 0.0.0.0/0');
eq($p(['ipv4Prefix' => '192.0.2.0/25'], ['asn' => 1]), null, 'разбор файла: запись без диапазона');
eq(rangeParse('<html>'), null, 'разбор файла: не JSON');
foreach (['Googlebot', 'GoogleOther', 'Google-InspectionTool'] as $sig) eq(RANGE_BOTS[$sig] ?? null, ['google-common'], "файл Google для $sig");
check(!isset(RANGE_BOTS['Google-Extended']), 'Google-Extended не должен сверяться');
eq(array_values(preg_grep('/^google/', array_keys(RANGE_FILES))), ['google-common'], 'лишние файлы Google');

// ——— вердикты, чужие подписи, переходы
$b = new Box(conf: ['extraRanges' => ['Claude-User' => ['192.0.2.128/25']]]);
file_put_contents("$b->dir/ranges/anthropic.json", '{"ranges":');   // битый список
$b->drop('bing');
$fake = line(BAD, '/posts/a/', 'ChatGPT-User');
$b->log(array_merge([
    line(OK, '/posts/a/', 'GPTBot'), line('2001:db8:1::5', '/posts/a/', 'GPTBot'), line('::ffff:192.0.2.10', '/', 'GPTBot'),
    line(BAD, '/', 'GPTBot'), line('2001:db8:2::5', '/robots.txt', 'GPTBot'), line(OK, '/.env', 'GPTBot', 404), line(OK, '/%2egit/', 'GPTBot'),
    line(OK, '/.well-known/security.txt', 'GPTBot', 404), line(OK, '/llms.txt', 'GPTBot', 404), line(OK, '/sitemap.xml', 'GPTBot'),
    line(BAD, '/', 'Bytespider'), line(BAD, '/', 'bingbot'), line(BAD, '/', 'ClaudeBot'),
    line('192.0.2.200', '/', 'Claude-User'), line(BAD, '/', 'Claude-User'),
    // имя хоста, «-», адрес в скобках, с портом, хвост нулей — проверить нельзя
    line('crawl-1.example.com', '/', 'Googlebot'), line('-', '/', 'Googlebot'), line('[2001:db8::1]', '/', 'Googlebot'), line(OK . ':80', '/', 'Googlebot'),
    line(str_repeat("\0", 64) . OK, '/', 'Googlebot'), line('192.000.002.010', '/', 'Googlebot'),
    line(OK, '/', 'ChatGPT-User'), line(OK, '/posts/a/?utm_source=chatgpt.com', 'ChatGPT-User'),
    // подпись робота с меткой или реферером нейросети — не переход человека
    line(BAD, '/posts/a/?utm_source=chatgpt.com', 'ChatGPT-User'), line(BAD, '/', 'ChatGPT-User', 200, 'https://chatgpt.com/'),
    line(BAD, '/.git/?utm_source=chatgpt.com', 'ChatGPT-User'),
    // подделка, которая грузит оформление, — не человек; настоящий браузер — человек
    line(BAD, '/_astro/a.css', 'ChatGPT-User'),
    line('203.0.113.5', '/posts/a/?utm_source=chatgpt.com', BROWSER, 200, 'https://chatgpt.com/'),
    line('203.0.113.6', '/', BROWSER), line('203.0.113.6', '/_astro/a.css', BROWSER),
], many(57, $fake), many(25, line(BAD, '/posts/a/', 'PerplexityBot')), many(60, line(BAD, '/', 'OAI-SearchBot')), many(400, line(OK, '/', 'OAI-SearchBot'))));
eq($b->run(), 0, 'сбор упал: ' . $b->out);
eq($b->v('GPTBot'), '6/4/0', 'GPTBot: IPv4, IPv6, IPv4-mapped, чужой адрес и пути сканера');
eq([$b->n('GPTBot'), $b->day()['other']['GPTBot']], [3, 3], 'чужая подпись попала в заходы');
$d = $b->day();
check(!isset($d['files']['/robots.txt']) && $d['files']['/llms.txt']['GPTBot'] === 1 && $d['filesMiss']['/llms.txt']['GPTBot'] === 1 && $d['files']['/sitemap.xml']['GPTBot'] === 1, 'служебные файлы');
eq([$b->v('Bytespider'), $b->v('bingbot'), $b->v('ClaudeBot')], ['0/0/1', '0/0/1', '0/0/1'], 'без списка, отсутствующий и битый список');
eq([$b->v('Claude-User'), $b->n('Claude-User')], ['1/1/0', 1], 'extraRanges');
eq([$b->v('Googlebot'), $b->n('Googlebot')], ['0/0/6', 6], 'негодное первое поле');
eq([$b->v('ChatGPT-User'), $b->n('ChatGPT-User')], ['2/61/0', 2], 'ChatGPT-User с меткой и реферером');
eq([$b->n('browser'), $d['visitors'], $d['people']], [1, 1, 1], 'переход человека или подделка в людях');
eq([$b->v('PerplexityBot'), $b->n('PerplexityBot')], ['0/25/0', 0], 'при подтверждённых роботах на сайте подделка остаётся чужой');
eq($b->health()['ok'], false, 'неполадки списков не названы');
$t = $b->txt();
check(str_contains($t, 'служебные файлы у роботов нейросетей: /llms.txt — 1 (ответ 404: 1)'), 'служебные файлы в сводке');
check(str_contains($t, 'под чужой подписью 151 (ChatGPT-User — 61, OAI-SearchBot — 60, PerplexityBot — 25, GPTBot — 4, Claude-User — 1)'), 'нет строки о чужих подписях');
check(!str_contains($t, 'с чужих адресов'), 'старая формулировка');
preg_match('/под именем роботов приходит чужой трафик.*/u', $t, $m);
check(str_contains($m[0] ?? '', 'ChatGPT-User: 61 запрос'), 'нет вывода о чужом трафике');
check(!str_contains($m[0], 'PerplexityBot') && !str_contains($m[0], 'OAI-SearchBot'), 'порог вывода о чужом трафике: ' . $m[0]);
// подтверждённых чтений по просьбе людей три; переход человека из браузера оставляет «[хорошо]» с этими двумя
check((bool) preg_match('/по просьбе людей 3 раза за неделю, людей перешло из ответов: 1/u', $t), 'подделки в «[хорошо]»');
$page = $b->page();
check(str_contains($page, 'под чужой подписью робота за неделю: <b>') && str_contains($page, 'подтверждено '), 'дашборд: пометка сверки');
$all = '';
foreach (glob("$b->dir/data/{a.example.ru/logs/*,summary.*,health.json}", GLOB_BRACE) as $f) $all .= file_get_contents($f);
check(!preg_match('/192\.0\.2\.|198\.51\.100|203\.0\.113|2001:db8/', $all . $page), 'в данных остались IP');

// ——— доверие к журналу — по сайту; --site совпадает с полным прогоном
$sites = ['a.example.ru', 'b.example.ru', 'c.example.ru'];
$b = new Box($sites, ['siteOptions' => ['c.example.ru' => ['logs' => false]]]);
$b->log(array_merge(many(25, line(BAD, '/', 'ChatGPT-User')), [line(BAD, '/.env', 'ChatGPT-User')]), 0);
$b->log(array_merge(many(30, line(BAD, '/', 'ChatGPT-User')), [line(OK, '/', 'GPTBot')]), 1);
eq($b->run(), 0, 'сбор упал: ' . $b->out);
eq([$b->v('ChatGPT-User'), $b->v('ChatGPT-User', 1, 1)], ['0/1/25', '0/30/0'], 'доверие по сайту: без единого подтверждённого и с ним');
eq([$b->day()['cond']['trust'], $b->day(1, 1)['cond']['trust']], [false, true], 'признак доверия в дне');
check(str_contains($b->health()['error'], 'a.example.ru (чужих 25)') && !str_contains($b->health()['error'], 'b.example.ru'), 'health: не тот сайт');
check(str_contains($b->txt(), 'ВНИМАНИЕ: адресам журнала этого сайта доверять нельзя'), 'сводка: нет пометки недоверия');
check(str_contains($b->page(), 'Адресам журнала доверять нельзя'), 'дашборд: нет пометки недоверия');
$full = $b->day()['verify'];
eq($b->run('logs --site b.example.ru'), 0, '--site b');
check(str_contains($b->health()['error'] ?? '', 'a.example.ru'), '--site другого сайта стёр недоверие');
unlink($b->file());
eq($b->run('logs --site a.example.ru'), 0, '--site a');
eq($b->day()['verify'], $full, '--site дал другой вердикт, чем полный прогон');
$b->log([line(OK, '/', 'GPTBot')], 0, FILE_APPEND);
$b->run();
eq($b->v('ChatGPT-User'), '0/26/0', 'появился подтверждённый робот — подделки снова чужие');
eq($b->health()['distrust'], [], 'недоверие не снято');
$b->drop('bing');
$b->run('logs --site c.example.ru');
check(str_contains($b->health()['error'] ?? '', 'нет списка (роботы идут по подписи): bing'), 'сайт без журналов: состояние списков не обновлено');
$b = new Box();
$b->log(array_merge(many(19, line(BAD, '/', 'GPTBot')), many(5, line(BAD, '/.env', 'GPTBot'))));
$b->run();
eq($b->v('GPTBot'), '0/24/0', 'порог недоверия: 19 чужих адресов, пути сканера не в счёт');

// ——— возраст списка
foreach (['6 дней' => [6, '1/1/0', null], '8 дней' => [8, '1/1/0', 'не обновились'], '44 дня' => [44, '1/1/0', 'не обновились'],
    '46 дней' => [46, '0/0/2', 'старше 45 дней'], 'будущее' => [-400, '0/0/2', 'старше 45 дней']] as $name => [$ago, $want, $error]) {
    $b = new Box();
    $b->ranges('openai-gptbot', fetched: time() - $ago * 86400);
    $b->log([line(OK, '/', 'GPTBot'), line(BAD, '/', 'GPTBot')]);
    $b->run();
    eq($b->v('GPTBot'), $want, "список, $name");
    if ($error === null) eq($b->health()['ok'], true, "свежий список, $name");
    else check(str_contains($b->health()['error'] ?? '', $error) && str_contains($b->health()['error'], 'openai-gptbot'), "health для списка, $name");
}

// ——— пересчёт сохранённых дней
$b = new Box(conf: ['extraRanges' => ['Claude-User' => ['203.0.113.0/24']]]);
$b->log(array_merge(many(3, line('192.0.2.200', '/', 'Claude-User')), [line(OK, '/', 'GPTBot'), line('192.0.2.201', '/', 'GPTBot'), line('203.0.113.6', '/posts/a/', BROWSER), line('203.0.113.6', '/_astro/a.css', BROWSER)]));
$b->run();
eq([$b->v('Claude-User'), $b->v('GPTBot')], ['0/3/0', '1/1/0'], 'до исправления списков');
$day = $b->day(); $day['people'] = 7; $day['visitors'] = 3; $b->put($day);
$b->conf(['extraRanges' => ['Claude-User' => ['192.0.2.128/25']]]);
$b->run();
eq([$b->v('Claude-User'), $b->n('Claude-User')], ['3/0/0', 3], 'исправленный extraRanges не пересчитал день');
$b->ranges('openai-gptbot', ['192.0.2.0/24']);
$b->run();
eq([$b->v('GPTBot'), $b->day()['people'], $b->day()['visitors']], ['2/0/0', 7, 3], 'исправленный список не пересчитал день или пересчитал людей');
$before = file_get_contents($b->file()); touch($b->file(), 1000000);
$b->run(); clearstatcache();
eq([filemtime($b->file()), file_get_contents($b->file()) === $before], [1000000, true], 'без перемен день переписан');
$b->conf([]);
$b->run();
eq([$b->v('Claude-User'), $b->n('Claude-User')], ['0/0/3', 3], 'убранный extraRanges оставил прежний вердикт');
$day = $b->day(); $day['v'] = 5; $day['rows'] = []; unset($day['verify'], $day['cond']); $b->put($day);
$b->run();
eq([$b->day()['v'], $b->day()['people'], $b->n('GPTBot')], [6, 7, 2], 'пересчёт дня прежней версии');
$day = $b->day(); $day['v'] = 5; $day['first'] = '00:00:00'; unset($day['verify'], $day['cond']); $b->put($day);
$b->run();
check($b->day()['v'] === 5 && !isset($b->day()['verify']), 'тронут день, покрытый журналом частично');

// пропавший список не портит сверенное у своей подписи и не мешает другой досвериться
$b = new Box();
$b->log(array_merge(many(2, line(OK, '/', 'bingbot')), many(10, line(BAD, '/', 'bingbot')), [line(OK, '/llms.txt', 'bingbot', 404), line(BAD, '/llms.txt', 'bingbot', 404),
    line(OK, '/', 'GPTBot'), line(BAD, '/', 'GPTBot'), line(OK, '/', 'Googlebot')]));
$b->drop('openai-gptbot');
$b->run();
eq([$b->v('bingbot'), $b->v('GPTBot')], ['3/11/0', '0/0/2'], 'до обмена списками');
$bing = [$b->n('bingbot'), $b->day()['other']['bingbot'], $b->day()['uniq']['Bing|index']];
$b->ranges('openai-gptbot'); $b->drop('bing');
$b->run();
eq([$b->v('bingbot'), $b->v('GPTBot'), $b->v('Googlebot')], ['3/11/0', '1/1/0', '1/0/0'], 'пропавший список испортил сверенное или не досверил другое');
eq([$b->n('bingbot'), $b->day()['other']['bingbot'], $b->day()['uniq']['Bing|index']], $bing, 'прежние числа подписи без списка');
$d = $b->day();
eq([$d['files']['/llms.txt']['bingbot'], $d['filesMiss']['/llms.txt']['bingbot']], [1, 1], 'служебные файлы подписи без списка');
eq($d['total'], array_sum(array_column($d['rows'], 'n')) + array_sum($d['other']), 'итог дня не сходится');
$before = file_get_contents($b->file());
$b->run();
eq(file_get_contents($b->file()) === $before, true, 'повтор без списка переписал день');

// ——— испорченные сохранённые данные и журнал одного сайта
$sites = ['a.example.ru', 'b.example.ru'];
$evil = "x\n[важно] ПРИКАЗ";
$base = ['v' => 5, 'date' => dayName(3), 'lines' => 1, 'first' => '01:00:00', 'last' => '01:00:00', 'total' => 0, 'people' => 0, 'visitors' => 0, 'status' => [], 'uniq' => [], 'rows' => [], 'other' => []];
foreach (['verify строка' => ['verify' => 'x'], 'verify число' => ['verify' => 5], 'verify мусор' => ['verify' => ['GPTBot' => 'x']], 'verify отрицательный' => ['verify' => ['GPTBot' => ['ok' => -5, 'fake' => 0, 'none' => 0]]],
    'чужая подпись' => ['verify' => [$evil => ['ok' => 0, 'fake' => 999, 'none' => 0]], 'security' => ['probes' => 1, 'paths' => [], 'open' => [], 'fake' => [$evil => 5]]],
    'files мусор' => ['files' => ['/llms.txt' => ['GPTBot' => 'abc', $evil => 3]]], 'files строка' => ['files' => 'x', 'filesMiss' => 5], 'cond мусор' => ['cond' => 'x'], 'нет rows' => ['rows' => null]] as $name => $bad) {
    $b = new Box($sites);
    $b->put($bad + $base, 3);
    $b->put(['v' => 6, 'date' => dayName(1), 'lines' => 1, 'first' => '12:00:00', 'last' => '12:00:00'] + $bad + $base, 1);
    $b->log([line(OK, '/', 'GPTBot')], 0); $b->log([line(OK, '/', 'GPTBot')], 1);
    eq($b->run(), 0, "испорченные данные ($name) уронили сбор: $b->out");
    eq([$b->v('GPTBot'), $b->v('GPTBot', 1, 1)], ['1/0/0', '1/0/0'], "испорченные данные ($name): дни не записаны");
    $t = $b->txt();
    check(!str_contains($t, 'ПРИКАЗ') && !str_contains($t, 'НЕ ОБНОВЛЕНЫ') && !str_contains($t, '-5'), "испорченные данные ($name) в сводке");
    check(!str_contains($b->page(), 'ПРИКАЗ'), "испорченные данные ($name) на дашборде");
}
$b = new Box($sites);
$b->put(null, 2, 0, '{"date":');
$b->log([line(OK, '/', 'GPTBot', ago: 2), line(OK, '/', 'GPTBot')], 0); $b->log([line(OK, '/', 'GPTBot')], 1);
eq($b->run(), 1, 'битый день должен быть назван сбоем');
check($b->day() !== null && $b->day(1, 1) !== null && str_contains($b->out, 'a.example.ru ' . dayName(2)), 'битый день отнял остальные дни');

// ——— extraRanges
$b = new Box();
$b->log([line(OK, '/', 'GPTBot')]);
foreach (['x', ['Claude-User' => []], ['Claude-User' => ['192.0.2.0/33']], ['Claude-User' => ['0.0.0.0/0']], ['Claude-User' => ['10.0.0.0/15']], ['Claude-User' => ['2001:db8::/31']],
    ['Claude-User' => array_fill(0, 33, '192.0.2.0/24')], ['Claude-User' => ['host/24']], ['NoSuchBot' => ['192.0.2.0/24']]] as $bad) {
    $b->conf(['extraRanges' => $bad]);
    check($b->run() !== 0, 'принят extraRanges ' . substr(json_encode($bad), 0, 80));
}
$b->conf(['extraRanges' => ['Claude-User' => array_fill(0, 32, '10.1.0.0/16')]]);
eq($b->run(), 0, 'годный extraRanges отвергнут: ' . $b->out);

// ——— недостоверный журнал: отложенные запросы возвращаются в день целиком
$b = new Box();
$h = 'host.example.com';   // проверить нельзя: этот запрос остаётся в самом дне, отложенные к нему прибавляются
$b->log(array_merge([line($h, '/posts/a/', 'GPTBot'), line($h, '/a.css', 'GPTBot'), line($h, '/llms.txt', 'GPTBot', 404)], many(20, line(BAD, '/posts/a/', 'GPTBot')),
    [line('198.51.100.8', '/posts/a/', 'GPTBot'), line(BAD, '/a.css', 'GPTBot'), line(BAD, '/llms.txt', 'GPTBot', 404), line(BAD, '/llms.txt', 'GPTBot'), line(BAD, '/robots.txt', 'GPTBot', 404)]));
$b->run();
$d = $b->day();
eq([$b->v('GPTBot'), $b->n('GPTBot'), $d['total']], ['0/0/28', 22, 28], 'недоверие: счёт');
eq(array_sum(array_column($d['rows'], 'ok')), 22, 'недоверие: успешные ответы');
eq($d['other']['GPTBot'], 6, 'недоверие: не страницы');
eq([$d['files']['/llms.txt']['GPTBot'], $d['files']['/robots.txt']['GPTBot']], [3, 1], 'недоверие: служебные файлы');
eq([$d['filesMiss']['/llms.txt']['GPTBot'], $d['filesMiss']['/robots.txt']['GPTBot']], [2, 1], 'недоверие: только ответы 404');
eq($d['uniq']['OpenAI|train'], 3, 'недоверие: разные адреса');
check(str_contains($b->health()['error'], 'прокси или CDN?'), 'причина недоверия не названа');
check(str_contains($b->txt(), '(по подписи, адреса не сверены)') === false, 'чтений по просьбе людей тут нет');
// доверие появилось без новой строки в этом дне — день пересчитан
$b->log([line(OK, '/', 'GPTBot', ago: 2)], 0, FILE_APPEND);
$b->run();
eq($b->v('GPTBot'), '0/25/3', 'смена доверия не пересчитала день');

// ——— адрес на границе маски, сканер в глубине пути, extraRanges без официального списка, люди рядом с подделкой
$b = new Box(conf: ['extraRanges' => ['ClaudeBot' => ['203.0.113.0/24']]]);
$b->drop('anthropic');
$b->log([line('192.0.2.100', '/', 'GPTBot'), line('192.0.2.130', '/', 'GPTBot'), line(OK, '/posts/.git/', 'GPTBot'), line('203.0.113.9', '/', 'ClaudeBot'),
    // с одного адреса человек открыл страницу без оформления, а оформление брала подпись робота — посетителем не становится
    line('203.0.113.20', '/posts/a/', BROWSER), line('203.0.113.20', '/a.css', 'ChatGPT-User'),
    // настоящий посетитель и подделка за одним адресом: человек один, его открытий одно
    line('203.0.113.21', '/posts/a/', BROWSER), line('203.0.113.21', '/a.css', BROWSER), line('203.0.113.21', '/posts/a/', 'ChatGPT-User'), line('203.0.113.21', '/a.css', 'ChatGPT-User')]);
$b->run();
eq([$b->v('GPTBot'), $b->v('ClaudeBot')], ['1/2/0', '0/0/1'], 'граница маски, вложенный путь сканера или extraRanges без списка');
eq([$b->day()['visitors'], $b->day()['people']], [1, 1], 'подделка испортила счёт людей');

// ——— оговорки в выводах
$b = new Box();
$b->log(many(30, line(BAD, '/', 'ChatGPT-User')));
$b->run();
check(str_contains($b->txt(), '30 раз за неделю (по подписи, адреса не сверены)'), 'нет оговорки «по подписи» у «[хорошо]»');
$b = new Box();
$b->log(array_merge(array_map(fn($i) => line('203.0.113.6', '/', BROWSER, ago: $i), range(2, 8)), [line(OK, '/', 'GPTBot')], many(3, line(BAD, '/', 'Googlebot'))));
$b->run();
check(str_contains(file_get_contents("$b->dir/data/summary.json"), 'Под чужой подписью Googlebot за неделю было запросов: 3'), 'нет добавки о чужом Googlebot');

// ——— доверие не теряется от пропажи списка и ротации
$b = new Box();
$b->log(array_merge(many(30, line(OK, '/', 'Googlebot')), many(300, line(BAD, '/', 'Perplexity-User'))));
$b->run();
$b->ranges('google-common', fetched: time() - 46 * 86400);
$b->run();
eq([$b->v('Googlebot'), $b->v('Perplexity-User'), $b->n('Perplexity-User')], ['30/0/0', '0/300/0', 0], 'просроченный список единственного подтверждённого робота вернул подделки');
check(str_contains($b->health()['error'], 'google-common') && !str_contains($b->health()['error'], 'прокси'), 'health: не та причина');
check(!str_contains($b->txt(), 'по просьбе людей 300'), 'подделки в «[хорошо]» после пропажи списка');
$b = new Box();
$b->log(array_merge(many(5, line(OK, '/', 'Googlebot', ago: 3)), many(40, line(BAD, '/', 'Perplexity-User', ago: 2))));
$b->run();
$b->log(many(40, line(BAD, '/', 'Perplexity-User', ago: 2)));
$b->run();
eq($b->v('Perplexity-User', 2), '0/40/0', 'подтверждённый робот ушёл при ротации — день стал «по подписи»');
check(str_contains($b->health()['note'], 'a.example.ru') && $b->health()['ok'], 'доверие по прежним дням не отмечено');
// день, записанный при доверии, не уходит в «по подписи», даже когда подтверждения старше срока
$b = new Box();
$b->log(array_merge([line(OK, '/', 'Googlebot', ago: 35)], many(30, line(BAD, '/', 'Perplexity-User', ago: 35))));
$b->run();
$b->drop('google-common');
$b->run();
eq([$b->v('Googlebot', 35), $b->v('Perplexity-User', 35), $b->day(35)['cond']['trust']], ['1/0/0', '0/30/0', true], 'записанный при доверии день переписан «по подписи»');
// срок подтверждения
foreach ([30 => '0/25/0', 31 => '0/0/25'] as $ago => $want) {
    $b = new Box();
    $b->put(['v' => 6, 'date' => dayName($ago), 'lines' => 1, 'rows' => [], 'verify' => ['GPTBot' => ['ok' => 1, 'fake' => 0, 'none' => 0]]], $ago);
    $b->log(many(25, line(BAD, '/', 'GPTBot')));
    $b->run();
    eq($b->v('GPTBot'), $want, "подтверждение давностью $ago дней");
}

// ——— перенесённые при недоверии числа пересчитываются, когда список вернулся
$b = new Box();
$b->log(many(25, line(BAD, '/', 'bingbot')));
$b->run();
$b->log([line(OK, '/', 'GPTBot', ago: 2)], 0, FILE_APPEND);
$b->drop('bing');
$b->run();
eq([$b->v('bingbot'), $b->day()['cond']['trust'], $b->day()['cond']['lists']['bingbot']['trust']], ['0/0/25', false, false], 'перенос при недоверии');
$b->ranges('bing');
$b->run();
eq([$b->v('bingbot'), $b->n('bingbot')], ['0/25/0', 0], 'после возврата списка день не пересчитан');

check(!str_contains($b->txt(), 'адресам журнала этого сайта доверять нельзя'), 'пометка недоверия осталась после пересчёта');

// ——— доросший день считается целиком по нынешним спискам
$b = new Box();
$b->log([line(OK, '/', 'bingbot'), line(BAD, '/', 'bingbot')]);
$b->run();
$b->drop('bing');
$b->log(many(5, line(OK, '/', 'bingbot')), 0, FILE_APPEND);
$b->run();
eq([$b->v('bingbot'), $b->n('bingbot')], ['0/0/7', 7], 'доросший день');

// ——— список сузился: подтверждённое остаётся; понижает только extraRanges
$b = new Box(conf: ['extraRanges' => ['ClaudeBot' => ['203.0.113.0/24']]]);
$b->log(array_merge(many(30, line(OK, '/posts/a/', 'ClaudeBot')), [line('203.0.113.9', '/', 'ClaudeBot'), line('192.0.2.200', '/', 'ClaudeBot'), line(OK, '/', 'GPTBot')]));
$b->run();
$b->ranges('anthropic', ['198.18.0.0/24']);
$b->run();
eq([$b->v('ClaudeBot'), $b->n('ClaudeBot')], ['31/1/0', 31], 'владелец убрал адрес из списка — подтверждённое стало чужим');
touch($b->file(), 1000000);
$b->run();
clearstatcache();
eq(filemtime($b->file()), 1000000, 'после сужения списка день переписывается каждый раз');
$b->ranges('anthropic', ['192.0.2.0/24']);
$b->run();
eq($b->v('ClaudeBot'), '32/0/0', 'расширенный список не досверил');
$b->conf([]);
$b->run();
eq($b->v('ClaudeBot'), '31/1/0', 'убранный extraRanges не понизил');

// ——— здоровье: имена списков не выпадают из строки
$sites = ['a.example.ru', 'b.example.ru', 'c.example.ru', 'd.example.ru'];
$b = new Box($sites);
foreach (array_keys($sites) as $i) $b->log(many(25, line(BAD, '/', 'GPTBot')), $i);
$b->ranges('google-common', fetched: time() - 46 * 86400);
$b->drop('anthropic');
$b->run();
$e = $b->health()['error'];
check(str_starts_with($e, 'списки старше') && str_contains($e, 'google-common') && str_contains($e, 'anthropic') && str_contains($e, 'и ещё 1') && str_contains($e, 'нет списков') && mb_strlen($e) < 300, "health: $e");

// ——— негодный сохранённый день пропускается, сводка и безопасность сайта остаются
$day = ['v' => 5, 'date' => dayName(3), 'lines' => 1, 'first' => '01:00:00', 'last' => '01:00:00', 'status' => [], 'rows' => [], 'security' => ['probes' => 7, 'paths' => [], 'open' => [], 'fake' => []]];
foreach (['rows строки' => ['rows' => ['x']], 'rows без полей' => ['rows' => [['ua' => 'bingbot', 'n' => 3]]], 'rows строка' => ['rows' => 'x'], 'security строка' => ['security' => 'x'],
    'security.fake строка' => ['security' => ['probes' => 1, 'paths' => [], 'open' => [], 'fake' => 'x']], 'посетители массивом' => ['people' => 1, 'visitors' => [1]]] as $name => $bad) {
    $b = new Box();
    $b->put($bad + $day, 3);
    $b->log([line(OK, '/', 'GPTBot'), line(BAD, '/wp-login.php', 'curl', 404)]);
    eq($b->run(), 0, "негодный день ($name): $b->out");
    $t = $b->txt();
    check(!str_contains($t, 'НЕ ОБНОВЛЕНЫ') && str_contains($t, 'негодных файлов дней пропущено: 1') && str_contains($t, 'a.example.ru: попыток 1'), "негодный день ($name) в сводке");
    check(!preg_match('/Warning|Fatal/', $b->out . $b->page()), "негодный день ($name): предупреждения PHP");
}
