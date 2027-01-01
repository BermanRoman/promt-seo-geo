<?php
// Сборщик индексации: ночной сбор по всем сайтам из sites.json. Только чтение у поисковиков.
//   php collect.php all                 — журналы, проба роботов, Яндекс, Google, Bing, сводка, дашборд (ночной запуск из cron)
//   php collect.php logs|probe|yandex|google|bing|summary|dashboard [--site хост] [--max N]
// --max ограничивает число проверок адресов за запуск (Google, Bing). Данные — в data/, ключи — в secrets/ (права 600).
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
set_time_limit(0);
ini_set('memory_limit', '512M');
foreach (['util', 'security', 'ranges', 'logs', 'google', 'yandex', 'bing', 'insights', 'summary', 'feed', 'dashboard'] as $m) require __DIR__ . "/lib/$m.php";
try { boot(__DIR__); } catch (Throwable $e) { fwrite(STDERR, 'сборщик не запущен: ' . $e->getMessage() . "\n"); exit(1); }

$cmd = $argv[1] ?? '';
$opt = function (string $name) use ($argv): ?string {
    $i = array_search($name, $argv, true);
    return $i !== false && isset($argv[$i + 1]) ? $argv[$i + 1] : null;
};
$site = $opt('--site');
$max = $opt('--max') !== null ? (int) $opt('--max') : null;

$steps = [
    'logs' => fn() => collectLogs($site),
    'probe' => fn() => collectProbe($site),
    'yandex' => fn() => collectYandex($site),
    'google' => fn() => collectGoogle($site, $max),
    'bing' => fn() => collectBing($site, $max),
    'summary' => fn() => buildSummary(),
    'dashboard' => fn() => buildDashboard(),
];
if ($cmd !== 'all' && !isset($steps[$cmd])) { echo "команды: all | " . implode(' | ', array_keys($steps)) . " [--site хост] [--max N]\n"; exit(1); }

// замок: два сбора одновременно не идут
// сводка и дашборд только читают собранное (файлы пишутся целиком), поэтому замка не ждут
$lock = fopen(Ctx::$data . '/.lock', 'c');
if (!in_array($cmd, ['summary', 'dashboard'], true) && !flock($lock, LOCK_EX | LOCK_NB)) { say('другой сбор ещё идёт — выхожу'); exit(0); }

$run = $cmd === 'all' ? array_keys($steps) : array_unique([$cmd, ...($cmd === 'dashboard' || $cmd === 'summary' ? [] : ['summary'])]);
$failed = false;
foreach ($run as $name) {
    try {
        $steps[$name]();
    } catch (Throwable $e) {
        // сбой одного источника не останавливает остальные
        $failed = true;
        say("$name: сбой — " . $e->getMessage());
        health($name, 'сбой: ' . $e->getMessage());
        if ($name !== 'summary') healthFeeds($name, 'сбой сбора');
    }
}
// дашборд идёт после сводки, а сама сводка могла упасть — дописываем итог в блок «Здоровье» того summary.txt, что лежит
try { refreshSummaryHealth(); }
catch (Throwable $e) { say('сводка: здоровье не обновлено — ' . $e->getMessage()); }
say(sprintf('готово за %d с', elapsed()));
exit($failed ? 1 : 0);
