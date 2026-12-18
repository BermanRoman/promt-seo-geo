// Тексты предупреждений проверок живого хоста (post-deploy). Вынесены сюда, чтобы тест не запускал заливку.

// кодировка текстового файла: предупреждение только при ответе 200; при 401/3xx — одна мягкая строка
export function charsetWarning(p, status, type) {
  if (status !== 200) {
    if (status === 401 || (status >= 300 && status < 400)) return `проверка кодировки пропущена: ответ ${status} (${p})`;
    return `предупреждение: ${p} отвечает ${status}`;
  }
  if (/charset=utf-8/i.test(type || '')) return '';
  return `предупреждение: ${p} отдаётся без charset=utf-8 (Content-Type: ${type || 'нет'}) — кириллица может ломаться. Добавьте в .htaccess: AddCharset utf-8 .txt`;
}

export function sitemapWarning(status) {
  return status === 404 ? 'предупреждение: /sitemap.xml отвечает 404, а роботы ищут карту по этому адресу. Добавьте в .htaccess: Redirect 301 /sitemap.xml /sitemap-index.xml' : '';
}
