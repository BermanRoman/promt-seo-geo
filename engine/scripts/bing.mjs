// Bing Webmaster Tools API для сайта из workspace/site.config.json. Ключ — BING_WEBMASTER_KEY в workspace/.env (Settings → API Access).
//   node scripts/bing.mjs status   — сайт подтверждён ли, карты сайта, обход за последние дни (обошёл, в индексе, ошибки).
//   node scripts/bing.mjs sitemap  — отправить sitemap-index.xml И каждую вложенную карту (sitemap-N.xml из dist/ и из оглавления); повторная отправка безопасна.
//                                    Ответы по каждой карте — в workspace/данные/bing/sitemap-<дата>.json; ошибка любой карты — код выхода 1.
//   node scripts/bing.mjs stats    — снимок (запросы, страницы, обход) в workspace/данные/bing/<дата>.json; раз в день.
//   node scripts/bing.mjs submit [url…] — отправить страницы через API: без адресов — все из dist/, с адресами — ручная пачка.
//                                    Каждый адрес — абсолютный URL этого сайта без пробелов, иначе ошибка до отправки (квота не тратится).
//                                    Шлёт не больше остатка дневной квоты, который отдаёт сам Bing (обычно 100 в день; нет ответа — 10).
//   node scripts/bing.mjs urls [url…] — GetUrlInfo по адресам (без адресов — все из dist/): обойдена ли страница Bing. Один поток, пауза 1–2 с,
//                                    повтор до 3 раз с нарастающей паузой на ThrottleHost/429/5xx. Результат — workspace/данные/bing/urls.json;
//                                    для адресов с ошибкой остаётся прежняя запись; при ручных адресах прочие записи не теряются, «вне списка» отбрасываются только в прогоне по dist/.
//                                    После 401/403 (и 429 после исчерпания повторов) цикл останавливается. Без dist/ и без адресов — сообщение и код выхода 1. «Ошибок N» считается отдельно от состояния; ошибки — код выхода 1.
// Новые страницы Bing узнаёт через IndexNow (post-deploy).
// Индекс Bing питает Copilot и используется поиском нейросетей.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadSite, readEnv, ws, ENGINE, localDate } from '../src/lib/workspace.mjs';

const DATA = ws('данные/bing');
const API = 'https://ssl.bing.com/webmaster/api.svc/json';
const site = loadSite();
const SITE = `${site.url}/`;   // Bing хранит адрес сайта со слешем на конце
const mskDate = localDate;
// даты Bing приходят как "/Date(1697000000000-0700)/"
const bDate = (s) => { const m = /\((\d+)/.exec(s || ''); return m ? mskDate(+m[1]) : null; };

export class BingError extends Error {
  constructor(message, status = 0) { super(message); this.status = status; }
}

// паузы вынесены в объект, чтобы тест не ждал секундами
export const config = {
  pauseMs: 1500,                                   // между запросами подряд (1–2 с)
  backoffMs: (attempt) => 3000 * 2 ** (attempt - 1),   // перед повтором: 3, 6, 12 с
  maxRetries: 3,
  sleep: (ms) => new Promise((r) => setTimeout(r, ms)),
};

// ---------- чистые функции (импортируются тестом) ----------

export const asArray = (x) => (Array.isArray(x) ? x : []);

// повторять ли запрос: ThrottleHost, 429, 5xx
export function shouldRetry({ status = 0, message = '' } = {}) {
  return status === 429 || status >= 500 || /throttle/i.test(String(message));
}

// адреса для отправки/проверки: абсолютный http(s) URL своего домена, без пробелов и управляющих символов
export function validateUrls(list, siteUrl) {
  const origin = new URL(siteUrl).origin;
  const valid = [], invalid = [];
  for (const raw of list) {
    const u = typeof raw === 'string' ? raw : '';
    let reason = '';
    if (!u) reason = 'пустой адрес';
    else if (/[\s\u0000-\u001f\u007f]/.test(u)) reason = 'пробел или управляющий символ внутри адреса';
    else {
      try {
        const p = new URL(u);
        if (!/^https?:$/.test(p.protocol)) reason = 'не http(s)';
        else if (p.origin !== origin) reason = `чужой домен (нужен ${origin})`;
      } catch { reason = 'не абсолютный адрес'; }
    }
    if (reason) invalid.push({ url: String(raw), reason }); else if (!valid.includes(u)) valid.push(u);
  }
  return { valid, invalid };
}

// адреса <loc> из оглавления sitemap
export function sitemapLocs(xml = '') {
  return [...String(xml).matchAll(/<loc>\s*([^<\s]+)\s*<\/loc>/g)].map((m) => m[1]);
}

// что отправлять: оглавление и каждая вложенная карта (из оглавления и из файлов sitemap-N.xml в dist/)
export function sitemapTargets({ files = [], indexXml = '', siteUrl }) {
  const base = siteUrl.endsWith('/') ? siteUrl : `${siteUrl}/`;
  const nested = new Set(sitemapLocs(indexXml).filter((u) => u.startsWith(base) && /\.xml$/.test(u) && !u.endsWith('sitemap-index.xml')));
  for (const f of files) if (/^sitemap-\d+\.xml$/.test(f)) nested.add(`${base}${f}`);
  const num = (u) => +(/sitemap-(\d+)\.xml/.exec(u)?.[1] ?? 1e9);
  return [`${base}sitemap-index.xml`, ...[...nested].sort((a, b) => num(a) - num(b) || a.localeCompare(b))];
}

// состояние страницы по ответу GetUrlInfo; не объект — исключение (не «не обойдена»)
export function classifyUrlInfo(info) {
  if (!info || typeof info !== 'object' || Array.isArray(info)) throw new BingError('GetUrlInfo: неожиданный ответ');
  const lastCrawled = bDate(info.LastCrawledDate);
  return { state: lastCrawled ? 'обойдена' : 'не обойдена', httpStatus: info.HttpStatus ?? null, lastCrawled, discovered: bDate(info.DiscoveryDate), size: info.DocumentSize ?? null };
}

// ошибка, после которой нет смысла идти по остальным адресам: нет доступа или лимит исчерпан даже после повторов
export const isFatal = (status) => status === 401 || status === 403 || status === 429;

// слияние с прежним файлом: для адреса с ошибкой остаётся прежняя запись.
// urls = список (прогон по dist/) — адреса вне списка отбрасываются; urls = null (ручные адреса) — прежние записи остальных страниц остаются
export function mergeResults(prev = {}, fresh = {}, urls = null) {
  if (!urls) return { ...prev, ...fresh };
  const out = {};
  for (const u of urls) { const r = fresh[u] ?? prev[u]; if (r) out[u] = r; }
  return out;
}

// ---------- запросы ----------

export const getKey = () => process.env.BING_WEBMASTER_KEY || readEnv().BING_WEBMASTER_KEY;

async function callOnce(method, name, params, body) {
  const key = getKey();
  if (!key) throw new BingError('нет BING_WEBMASTER_KEY в workspace/.env');
  const q = new URLSearchParams({ apikey: key, ...params });
  let r;
  try {
    r = await fetch(`${API}/${name}?${q}`, { method, headers: body ? { 'Content-Type': 'application/json; charset=utf-8' } : {}, body: body ? JSON.stringify(body) : undefined, signal: AbortSignal.timeout(20000) });
  } catch (e) { throw new BingError(`API Bing не отвечает (${e.name === 'TimeoutError' ? 'таймаут' : e.message})`); }
  const text = await r.text();
  const json = text ? (() => { try { return JSON.parse(text); } catch { return { raw: text.slice(0, 200) }; } })() : {};
  if (!r.ok) throw new BingError(`${name}: ${r.status} ${json.Message || json.raw || ''}`.trim(), r.status);   // ключ в текст ошибки не попадает
  // Bing иногда отвечает 200 с ошибкой в теле: {"ErrorCode":…,"Message":"ThrottleHost"}
  if (json && typeof json === 'object' && !Array.isArray(json) && json.ErrorCode !== undefined && json.Message) throw new BingError(`${name}: ${json.Message}`, 0);
  return json.d ?? json;
}

// повтор с нарастающей паузой на ThrottleHost/429/5xx (до config.maxRetries раз)
async function call(method, name, params = {}, body) {
  for (let attempt = 1; ; attempt++) {
    try { return await callOnce(method, name, params, body); } catch (e) {
      if (!(e instanceof BingError) || attempt > config.maxRetries || !shouldRetry({ status: e.status, message: e.message })) throw e;
      await config.sleep(config.backoffMs(attempt));
    }
  }
}

// dist/: страницы сайта и файлы карт
const DIST = path.join(ENGINE, 'dist');
function distPages() {
  const out = [];
  const walk = (dir) => { for (const f of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, f.name);
    if (f.isDirectory()) walk(p);
    else if (f.name === 'index.html' && !p.includes(`${path.sep}preview${path.sep}`) && !fs.readFileSync(p, 'utf8').includes('<meta name="robots" content="noindex')) {
      const rel = path.relative(DIST, path.dirname(p)); out.push(`${SITE}${rel ? rel + '/' : ''}`);
    } } };
  if (fs.existsSync(DIST)) walk(DIST);
  return out.sort();
}

async function status() {
  const sites = await call('GET', 'GetUserSites');
  const me = sites.find((s) => s.Url === SITE);
  if (!me) throw new BingError(`сайта ${SITE} нет в Bing Webmaster`);
  console.log(`сайт ${SITE}: ${me.IsVerified ? 'подтверждён' : 'НЕ подтверждён'}`);
  const feeds = await call('GET', 'GetFeeds', { siteUrl: SITE });
  const feedList = asArray(feeds);
  for (const f of feedList) console.log(`sitemap ${f.Url}: ${f.Status || '—'}, адресов ${f.UrlCount ?? '—'}, прочитан ${bDate(f.LastCrawled) || 'ещё нет'}`);
  if (!feedList.length) console.log('карт сайта нет — node scripts/bing.mjs sitemap');
  let crawl;
  try { crawl = asArray(await call('GET', 'GetCrawlStats', { siteUrl: SITE })).slice(-7); } catch (e) {
    if (!(e instanceof BingError)) throw e;
    console.log(`обход: недоступно (${e.message})`); process.exitCode = 1; return;
  }
  for (const c of crawl) console.log(`${bDate(c.Date)}: обошёл ${c.CrawledPages}, в индексе ${c.InIndex}, ошибок ${c.CrawlErrors}`);
}

async function sitemap() {
  const indexFile = path.join(DIST, 'sitemap-index.xml');
  const files = fs.existsSync(DIST) ? fs.readdirSync(DIST) : [];
  const targets = sitemapTargets({ files, indexXml: fs.existsSync(indexFile) ? fs.readFileSync(indexFile, 'utf8') : '', siteUrl: SITE });
  const results = [];
  for (const [i, feedUrl] of targets.entries()) {
    if (i) await config.sleep(config.pauseMs);
    try {
      const response = await call('POST', 'SubmitFeed', {}, { siteUrl: SITE, feedUrl });
      results.push({ feedUrl, ok: true, response: response ?? null });
      console.log(`sitemap отправлен: ${feedUrl}`);
    } catch (e) {
      if (!(e instanceof BingError)) throw e;
      results.push({ feedUrl, ok: false, error: e.message });
      console.log(`sitemap НЕ отправлен: ${feedUrl} — ${e.message}`);
    }
  }
  fs.mkdirSync(DATA, { recursive: true });
  fs.writeFileSync(path.join(DATA, `sitemap-${mskDate(Date.now())}.json`), JSON.stringify({ date: mskDate(Date.now()), site: SITE, results }, null, 1));
  const bad = results.filter((r) => !r.ok).length;
  console.log(`карт отправлено ${results.length - bad} из ${results.length}, ошибок ${bad} → workspace/данные/bing/sitemap-${mskDate(Date.now())}.json`);
  if (bad) process.exitCode = 1;
}

export async function stats({ quiet = false } = {}) {
  const today = mskDate(Date.now());
  const file = path.join(DATA, `${today}.json`);
  if (fs.existsSync(file) && process.env.FORCE !== '1') { if (!quiet) console.log(`снимок Bing за ${today} уже есть`); return false; }
  const names = ['GetQueryStats', 'GetPageStats', 'GetCrawlStats'];
  const res = await Promise.allSettled(names.map((n) => call('GET', n, { siteUrl: SITE })));
  const failed = res.map((r, i) => (r.status === 'rejected' ? `${names[i]}: недоступно (${r.reason?.message})` : null)).filter(Boolean);
  if (failed.length) {   // не нули, а «недоступно»: снимок не пишем, чтобы завтра повторить
    const first = res.find((r) => r.status === 'rejected').reason;
    if (!(first instanceof BingError)) throw first;
    throw new BingError(`статистика недоступна, снимок не сохранён — ${failed.join('; ')}`);
  }
  const [queries, pages, crawl] = res.map((r) => asArray(r.value));
  const norm = (rows) => rows.map(({ __type, ...r }) => ({ ...r, Date: bDate(r.Date) }));
  fs.mkdirSync(DATA, { recursive: true });
  fs.writeFileSync(file, JSON.stringify({ date: today, site: SITE, queries: norm(queries), pages: norm(pages), crawl: norm(crawl) }, null, 1));
  const last = crawl.at(-1);
  console.log(`Bing: снимок → workspace/данные/bing/${today}.json (запросов ${queries.length}, страниц с показами ${pages.length}${last ? `, в индексе ${last.InIndex}` : ''})`);
  return true;
}

// ручная пачка (args) или все страницы из dist/ — одной пачкой через SubmitUrlBatch, в пределах остатка дневной квоты
async function submit(args = []) {
  const all = args.length ? args : distPages();
  const { valid, invalid } = validateUrls(all, SITE);
  if (invalid.length) throw new BingError(`отправка отменена, квота не потрачена. Некорректные адреса: ${invalid.map((x) => `«${x.url}» — ${x.reason}`).join('; ')}`);
  if (!valid.length) throw new BingError('нет адресов для отправки');
  const q = await call('GET', 'GetUrlSubmissionQuota', { siteUrl: SITE });
  const quota = Number.isFinite(q?.DailyQuota) ? q.DailyQuota : 10;
  const list = valid.slice(0, Math.max(0, quota));
  for (let i = 0; i < list.length; i += 500) {   // в одном запросе Bing принимает до 500 адресов
    if (i) await config.sleep(config.pauseMs);
    await call('POST', 'SubmitUrlBatch', {}, { siteUrl: SITE, urlList: list.slice(i, i + 500) });
  }
  console.log(`Bing: отправлено ${list.length} из ${valid.length} страниц (квота на сегодня ${q?.DailyQuota ?? 'неизвестна'})`);
}

// GetUrlInfo по адресам: один поток, пауза между запросами, повтор в call(); прежние записи при ошибке сохраняются
async function urls(args = []) {
  const manual = args.length > 0;
  const pages = manual ? args : distPages();
  if (!pages.length) throw new BingError('нет адресов: нет собранного сайта в dist/ (npm run build) и не переданы адреса — проверять нечего');
  const { valid, invalid } = validateUrls(pages, SITE);
  if (invalid.length) throw new BingError(`проверка отменена. Некорректные адреса: ${invalid.map((x) => `«${x.url}» — ${x.reason}`).join('; ')}`);
  const file = path.join(DATA, 'urls.json');
  let prev = {};
  try { prev = JSON.parse(fs.readFileSync(file, 'utf8')).items || {}; } catch { /* файла ещё нет */ }
  const fresh = {}, errors = [], today = mskDate(Date.now());
  for (const [i, u] of valid.entries()) {
    if (i) await config.sleep(config.pauseMs);
    try { fresh[u] = { ...classifyUrlInfo(await call('GET', 'GetUrlInfo', { siteUrl: SITE, url: u })), checked: today }; } catch (e) {
      if (!(e instanceof BingError)) throw e;
      errors.push({ url: u, error: e.message });
      if (isFatal(e.status)) { console.log(`Bing: ${e.message} — остальные адреса не проверяются`); break; }
    }
  }
  if (Object.keys(fresh).length) {
    fs.mkdirSync(DATA, { recursive: true });
    fs.writeFileSync(file, JSON.stringify({ updated: today, site: SITE, items: mergeResults(prev, fresh, manual ? null : valid) }, null, 1));
  }
  const by = {};
  for (const r of Object.values(fresh)) by[r.state] = (by[r.state] || 0) + 1;
  console.log(`Bing: проверено ${Object.keys(fresh).length} из ${valid.length}; ${Object.entries(by).map(([k, v]) => `${k} ${v}`).join(', ') || 'состояний нет'}; ошибок ${errors.length}`);
  for (const e of errors) console.log(`  ошибка: ${e.url} — ${e.error} (прежняя запись${prev[e.url] ? ' сохранена' : ' отсутствует'})`);
  if (errors.length) process.exitCode = 1;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const [cmd, ...args] = process.argv.slice(2);
  const run = { status, sitemap, submit: () => submit(args), urls: () => urls(args), stats: () => stats() }[cmd];
  if (!run) { console.log('команды: status | sitemap | submit [url…] | urls [url…] | stats'); process.exit(1); }
  try { await run(); } catch (e) {
    if (!(e instanceof BingError)) throw e;
    console.log(`Bing: ${e.message}`);
    process.exit(1);
  }
}
