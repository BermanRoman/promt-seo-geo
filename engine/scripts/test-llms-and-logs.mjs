// Тесты без сети: разбор журналов (llm-visits) и проверка llms.txt из review-dist.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { parseLine, classify, chatReferrer, aggregate, mergeRows } from './llm-visits.mjs';
import { checkLlms, sitemapLocs } from './review-dist.mjs';
import { charsetWarning, sitemapWarning } from './lib/live-checks.mjs';

const L = (day, p, ua, ref = '-', ip = '203.0.113.7') => `${ip} - - [${day}:10:00:00 +0300] "GET ${p} HTTP/1.1" 200 512 "${ref}" "${ua}"`;
const GPT = 'Mozilla/5.0 AppleWebKit/537.36 (compatible; GPTBot/1.2; +https://openai.com/gptbot)';

test('разбор строки: день, путь без параметров, статус', () => {
  const r = parseLine(L('05/Dec/2026', '/posts/a/?utm=1&q=2', GPT));
  assert.deepEqual([r.day, r.path, r.status], ['2026-12-05', '/posts/a/', 200]);
  assert.equal(parseLine('мусор'), null);
});

test('классы ботов и переходы из чатов', () => {
  assert.equal(classify(GPT).cls, 'ИИ-обучение');
  assert.equal(classify('Mozilla/5.0 OAI-SearchBot/1.0').cls, 'ИИ-поиск');
  assert.equal(classify('Mozilla/5.0 PerplexityBot/1.0').cls, 'ИИ-поиск');
  assert.equal(classify('Mozilla/5.0 ChatGPT-User/1.0').cls, 'ИИ по запросу пользователя');
  assert.equal(classify('Mozilla/5.0 (compatible; Googlebot/2.1)').cls, 'поисковик');
  assert.equal(classify('Mozilla/5.0 (compatible; AhrefsBot/7.0)').cls, 'SEO-сканер');
  assert.equal(classify('SomeCrawler/1.0').cls, 'прочее');
  assert.equal(classify('Mozilla/5.0 (Macintosh) Safari/605'), null);
  assert.equal(chatReferrer('https://chatgpt.com/'), 'ChatGPT');
  assert.equal(chatReferrer('https://www.perplexity.ai/search'), 'Perplexity');
  assert.equal(chatReferrer('https://example.com/'), null);
});

test('агрегат: дни, уникальные страницы, подделка на /.env, без IP и параметров', () => {
  const rows = aggregate([
    L('05/Dec/2026', '/posts/a/?x=1', GPT), L('05/Dec/2026', '/posts/a/', GPT), L('05/Dec/2026', '/posts/b/', GPT),
    L('05/Dec/2026', '/.env', GPT, '-', '198.51.100.9'),
    L('06/Dec/2026', '/', 'Mozilla/5.0 Safari', 'https://chatgpt.com/'),
    L('06/Dec/2026', '/', 'Mozilla/5.0 Safari'),
  ]);
  const g = rows.find((r) => r.bot === 'GPTBot');
  assert.equal(g.requests, 4); assert.equal(g.pages, 3); assert.equal(g.suspicious, 1);
  assert.ok(rows.find((r) => r.class === 'переход из чата' && r.bot === 'ChatGPT' && r.day === '2026-12-06'));
  assert.equal(rows.length, 2);
  const text = JSON.stringify(rows);
  for (const bad of ['203.0.113', '198.51.100', 'x=1', 'HTTP/1.1']) assert.ok(!text.includes(bad), bad);
});

test('повторный прогон дня не даёт дублей, остальные дни сохраняются', () => {
  const first = aggregate([L('05/Dec/2026', '/a/', GPT), L('04/Dec/2026', '/a/', GPT)]);
  const again = aggregate([L('05/Dec/2026', '/a/', GPT), L('05/Dec/2026', '/b/', GPT)]);
  const merged = mergeRows(first, again);
  assert.equal(merged.filter((r) => r.day === '2026-12-05').length, 1);
  assert.equal(merged.find((r) => r.day === '2026-12-05').requests, 2);
  assert.equal(merged.filter((r) => r.day === '2026-12-04').length, 1);
});

test('мерж: неполный день (ротация) не заменяет больший агрегат, предупреждение', () => {
  const old = aggregate([L('05/Dec/2026', '/a/', GPT), L('05/Dec/2026', '/b/', GPT), L('04/Dec/2026', '/a/', GPT)]);
  const partial = aggregate([L('05/Dec/2026', '/a/', GPT), L('04/Dec/2026', '/a/', GPT), L('04/Dec/2026', '/c/', GPT)]);
  const warned = [];
  const merged = mergeRows(old, partial, (d) => warned.push(d));
  assert.deepEqual(warned, ['2026-12-05']);
  assert.equal(merged.find((r) => r.day === '2026-12-05').requests, 2);
  assert.equal(merged.find((r) => r.day === '2026-12-04').requests, 2);
});

test('агрегат: счётчики /llms.txt и /llms-full.txt только если >0', () => {
  const [r] = aggregate([L('05/Dec/2026', '/llms.txt', GPT), L('05/Dec/2026', '/llms.txt', GPT), L('05/Dec/2026', '/llms-full.txt', GPT), L('05/Dec/2026', '/a/', GPT)]);
  assert.equal(r.llms, 2); assert.equal(r.llmsFull, 1);
  const [n] = aggregate([L('05/Dec/2026', '/a/', GPT)]);
  assert.ok(!('llms' in n) && !('llmsFull' in n));
});

test('post-deploy: charsetWarning и sitemapWarning', () => {
  assert.equal(charsetWarning('/llms.txt', 200, 'text/plain; charset=utf-8'), '');
  assert.match(charsetWarning('/llms.txt', 200, 'text/plain'), /без charset=utf-8/);
  assert.match(charsetWarning('/robots.txt', 401, ''), /проверка кодировки пропущена: ответ 401/);
  assert.match(charsetWarning('/robots.txt', 301, ''), /пропущена: ответ 301/);
  assert.ok(!/charset/.test(charsetWarning('/robots.txt', 500, '')));
  assert.match(sitemapWarning(404), /sitemap-index/);
  assert.equal(sitemapWarning(200), '');
});

test('CLI: файл .gz, перезапись дня', () => {
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'llm-visits-'));
  const log = path.join(tmp, 'access.log.gz'), out = path.join(tmp, 'v.jsonl');
  fs.writeFileSync(log, zlibGzip(L('05/Dec/2026', '/a/', GPT)));
  const cli = fileURLToPath(new URL('./llm-visits.mjs', import.meta.url));
  for (let i = 0; i < 2; i++) assert.equal(spawnSync('node', [cli, '--out', out, log], { encoding: 'utf8' }).status, 0);
  assert.equal(fs.readFileSync(out, 'utf8').trim().split('\n').length, 1);
  fs.rmSync(tmp, { recursive: true, force: true });
});
import zlib from 'node:zlib';
function zlibGzip(s) { return zlib.gzipSync(s); }

test('review-dist: llms.txt при открытой и закрытой индексации', () => {
  const site = 'https://a.ru';
  const sm = sitemapLocs([`<urlset><url><loc>${site}/posts/a/</loc></url></urlset>`]);
  const exists = (p) => p === '/posts/a/';
  const ok = `# Сайт\n\n- [A](${site}/posts/a/): описание\n`;
  const run = (llms, indexing = true) => checkLlms({ llms, indexing, sitemapUrls: sm, siteUrl: site, exists });
  assert.deepEqual(run(ok), []);
  assert.equal(run(null).length, 1);
  assert.equal(run('  \n').length, 1);
  assert.ok(run(`${ok}{{x}} : undefined <b>`).length >= 3);
  assert.deepEqual(run(`${ok}Доля падает на <5% и это undefined для нас слово.\n`), []);
  assert.equal(run(`${ok}[undefined]`).length, 1);
  assert.ok(run(`- [A](https://a.ru.evil.com/posts/a/)`).some((p) => p.includes('не на этот сайт')));
  assert.ok(run(`- [B](${site}/posts/b/)`).some((p) => p.includes('несуществующую')));
  assert.ok(run(`- [A](${site}/posts/a/)\n- [C](${site}/posts/c/)`).some((p) => p.includes('нет в sitemap')));
  assert.deepEqual(run(null, false), []);
  assert.equal(run(ok, false).length, 1);
});
