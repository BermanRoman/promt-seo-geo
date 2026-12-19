// Тесты чистых функций bing/gsc/webmaster и повторов Bing на подменённом fetch. Реальных API и ключей нет.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { distSitemaps } from './lib/sitemaps.mjs';
import { fileURLToPath } from 'node:url';

process.env.WORKSPACE = fileURLToPath(new URL('../../examples/demo', import.meta.url));
process.env.BING_WEBMASTER_KEY = 'test-key';
const bing = await import('./bing.mjs');
const gsc = await import('./gsc.mjs');
const wm = await import('./webmaster.mjs');
bing.config.sleep = async () => {};
bing.config.backoffMs = () => 0;
const SITE = 'https://blog.example.ru';

test('bing: validateUrls отвергает пробелы, чужой домен, относительные адреса', () => {
  const r = bing.validateUrls([`${SITE}/a/`, `${SITE}/a/ ${SITE}/b/`, 'https://other.ru/x/', '/rel/', '', `${SITE}/a/`], `${SITE}/`);
  assert.deepEqual(r.valid, [`${SITE}/a/`]);
  assert.equal(r.invalid.length, 4);
});

test('bing: shouldRetry — ThrottleHost, 429, 5xx, но не 400/404', () => {
  assert.ok(bing.shouldRetry({ message: 'GetUrlInfo: ThrottleHost' }));
  assert.ok(bing.shouldRetry({ status: 429 }));
  assert.ok(bing.shouldRetry({ status: 503 }));
  assert.ok(!bing.shouldRetry({ status: 400, message: 'bad' }));
  assert.ok(!bing.shouldRetry({ status: 404 }));
});

test('sitemaps: distSitemaps — сами карты из сборки', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'maps-'));
  try {
    fs.writeFileSync(path.join(dir, 'sitemap-index.xml'), `<sitemapindex><sitemap><loc>${SITE}/sitemap-0.xml</loc></sitemap></sitemapindex>`);
    fs.writeFileSync(path.join(dir, 'sitemap-0.xml'), '<urlset></urlset>');
    assert.deepEqual(distSitemaps(dir, SITE), [`${SITE}/sitemap-0.xml`]);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('bing: sitemapTargets — сами карты без оглавления; без карт — оглавление', () => {
  const xml = `<sitemapindex><sitemap><loc>${SITE}/sitemap-0.xml</loc></sitemap><sitemap><loc>https://other.ru/sitemap-9.xml</loc></sitemap></sitemapindex>`;
  const t = bing.sitemapTargets({ files: ['sitemap-1.xml', 'sitemap-0.xml', 'index.html'], indexXml: xml, siteUrl: SITE });
  assert.deepEqual(t, [`${SITE}/sitemap-0.xml`, `${SITE}/sitemap-1.xml`]);
  assert.deepEqual(bing.sitemapTargets({ files: [], indexXml: '', siteUrl: SITE }), [`${SITE}/sitemap-index.xml`]);
});

test('bing: classifyUrlInfo и не-массивный/не-объектный ответ', () => {
  assert.equal(bing.classifyUrlInfo({ LastCrawledDate: '/Date(1697000000000)/', HttpStatus: 200 }).state, 'обойдена');
  assert.equal(bing.classifyUrlInfo({ LastCrawledDate: '/Date(-62135568000000)/' }).state, 'не обойдена');
  assert.throws(() => bing.classifyUrlInfo(null), bing.BingError);
  assert.deepEqual(bing.asArray({ x: 1 }), []);
});

test('bing: mergeResults сохраняет прежнюю запись при ошибке', () => {
  const prev = { a: { state: 'обойдена' }, b: { state: 'не обойдена' }, gone: { state: 'x' } };
  const fresh = { b: { state: 'обойдена' } };
  assert.deepEqual(bing.mergeResults(prev, fresh, ['a', 'b', 'c']), { a: { state: 'обойдена' }, b: { state: 'обойдена' } });
});

test('bing: mergeResults при ручных адресах не теряет прочие страницы; isFatal', () => {
  const prev = { a: { state: 'обойдена' }, b: { state: 'x' } };
  assert.deepEqual(bing.mergeResults(prev, { b: { state: 'y' } }, null), { a: { state: 'обойдена' }, b: { state: 'y' } });
  assert.ok(bing.isFatal(401) && bing.isFatal(403) && bing.isFatal(429) && !bing.isFatal(500));
});

test('bing: call повторяет ThrottleHost и сдаётся после 3 повторов', async () => {
  const real = globalThis.fetch;
  let n = 0;
  globalThis.fetch = async () => { n++; return new Response(JSON.stringify({ Message: 'ThrottleHost' }), { status: 400 }); };
  try {
    await assert.rejects(() => bing.stats({ quiet: true }), /недоступн/);
    assert.equal(n, 12, `3 запроса × (1 + 3 повтора), было ${n}`);
  } finally { globalThis.fetch = real; }
});

test('gsc: asRows, shouldRetry, mergeInspect, области доступа', () => {
  assert.deepEqual(gsc.asRows({ rows: 'x' }), []);
  assert.deepEqual(gsc.asRows(null), []);
  assert.deepEqual(gsc.asRows({ rows: [1] }), [1]);
  assert.ok(gsc.shouldRetry(429) && gsc.shouldRetry(500) && !gsc.shouldRetry(404));
  assert.ok(gsc.SCOPE_READ.endsWith('webmasters.readonly') && gsc.SCOPE_FULL.endsWith('/webmasters'));
  const m = gsc.mergeInspect([{ url: 'a', coverage: 'old' }, { url: 'z' }], [{ url: 'b', coverage: 'new' }], ['a', 'b', 'c']);
  assert.deepEqual(m, [{ url: 'a', coverage: 'old', stale: true, checked: null }, { url: 'b', coverage: 'new' }]);
  const m2 = gsc.mergeInspect([{ url: 'a', coverage: 'old', checked: '2026-12-01' }], [], ['a'], '2026-12-10');
  assert.deepEqual(m2, [{ url: 'a', coverage: 'old', checked: '2026-12-01', stale: true }]);
  assert.equal(gsc.mergeInspect([{ url: 'a' }], [], ['a'], '2026-12-10')[0].checked, '2026-12-10');
});

test('webmaster: recrawlUrls отвергает путь с пробелом и чужой домен', () => {
  assert.deepEqual(wm.recrawlUrls(['/a/', `${SITE}/b/`], SITE), { urls: [`${SITE}/a/`, `${SITE}/b/`], bad: [] });
  assert.equal(wm.recrawlUrls(['/a/ /b/ /c/'], SITE).bad.length, 1);
  assert.equal(wm.recrawlUrls(['https://other.ru/x/', 'about'], SITE).bad.length, 2);
});
