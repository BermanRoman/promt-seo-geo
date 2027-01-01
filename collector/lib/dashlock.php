<?php
// Страница дашборда под паролем:
// содержимое шифруется AES-256-GCM, ключ выводится из пароля PBKDF2-SHA-256 (600 000 шагов), расшифровка в браузере.
// На хостинге лежит не пароль, а выведенный из него ключ и соль (secrets/dashboard.json): сборщик шифрует им каждую ночь.
declare(strict_types=1);

function lockPage(string $content, array $keyFile): string
{
    // испорченный ключ не шифруем молча: короткий ключ OpenSSL дополнил бы нулями
    $key = base64_decode((string) ($keyFile['key'] ?? ''), true);
    $salt = base64_decode((string) ($keyFile['salt'] ?? ''), true);
    if ($key === false || strlen($key) !== 32 || $salt === false || strlen($salt) < 16 || (int) ($keyFile['iter'] ?? 0) < 600000)
        throw new RuntimeException('ключ шифрования повреждён — страница не собрана');
    $iv = random_bytes(12);
    $ct = openssl_encrypt($content, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('шифрование дашборда не удалось');
    // WebCrypto ждёт шифротекст и метку подряд
    $data = json_encode(['s' => $keyFile['salt'], 'i' => base64_encode($iv), 'c' => base64_encode($ct . $tag), 'n' => $keyFile['iter']]);
    $css = file_get_contents(__DIR__ . '/dashboard.css');
    $js = file_get_contents(__DIR__ . '/dashboard.js');
    return <<<HTML
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title>Индексация сайтов</title>
<style>$css</style>
</head>
<body>
<main class="viz-root" id="root">
<div class="lock" id="lock">
<div class="mk" aria-hidden="true"><span id="mk">🐵</span></div>
<p class="k">Индексация сайтов</p>
<h1>Дашборд</h1>
<p>Страница открывается по паролю.</p>
<noscript><p>Чтобы открыть страницу, включите JavaScript.</p></noscript>
<form id="form" autocomplete="off"><label class="vh" for="pass">Пароль</label>
<div class="field"><input id="pass" class="ym-disable-keys" type="password" placeholder="Пароль" required autofocus autocapitalize="off" autocorrect="off" spellcheck="false">
<button type="button" class="eye" id="eye" aria-label="Показать пароль" aria-pressed="false"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="eye-off" d="M4 4l16 16"/></svg></button></div>
<button type="submit">Открыть</button><p class="err" id="err" role="alert"></p></form>
</div>
</main>
<div id="tip" role="status" hidden></div>
<script id="data" type="application/json">$data</script>
<script>$js</script>
</body>
</html>
HTML;
}
