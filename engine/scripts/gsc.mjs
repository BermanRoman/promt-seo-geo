// Google Search Console API для сайта из workspace/site.config.json. Ресурс — gscProperty в конфиге:
// доменный «sc-domain:example.ru» (все поддомены) или «https://blog.example.ru/» (префикс адреса).
// Вход — сервисный аккаунт: ключ workspace/.secrets/gsc.json (в git не попадает), аккаунт добавлен в Search Console с правами «Полный».
//   node scripts/gsc.mjs status            — доступ к ресурсу, карты сайта и их статус.
//   node scripts/gsc.mjs sitemap           — отправить sitemap-index.xml (повторная отправка безопасна).
//   node scripts/gsc.mjs stats             — снимок за 28 дней (запросы, страницы, пары «запрос × страница») в workspace/данные/google/<дата>.json; раз в день.
//   node scripts/gsc.mjs inspect [url…]    — в индексе ли страницы; без адресов — все страницы из dist/ (лимит Google 2000 в день).
//                                            При 429/5xx — один повтор с паузой; адрес с ошибкой не затирает прошлый результат, итог «ошибок N», код выхода 1.
// Команды только чтения (status, stats, inspect) просят у Google область webmasters.readonly; полная область — только для sitemap.
// Ошибка или лимит статистики выводятся как «недоступно», а не «0 показов, 0 кликов».
// Попросить Google проиндексировать обычную страницу через API нельзя (Indexing API — только вакансии и трансляции).
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { loadSite, ws, ENGINE, localDate } from '../src/lib/workspace.mjs';

const KEY_FILE = ws('.secrets/gsc.json');
const DATA = ws('данные/google');
const site = loadSite();
const SITE = site.url;
const HOST = site.host;
const PROPERTY = site.gscProperty || `${SITE}/`;
const mskDate = localDate;

export class GscError extends Error {
  constructor(message, status = 0) { super(message); this.status = status; }
}

export const SCOPE_READ = 'https://www.googleapis.com/auth/webmasters.readonly';
export const SCOPE_FULL = 'https://www.googleapis.com/auth/webmasters';
export const config = { retryPauseMs: 5000, sleep: (ms) => new Promise((r) => setTimeout(r, ms)) };

// ---------- чистые функции (импортируются тестом) ----------
export const asRows = (x) => (Array.isArray(x?.rows) ? x.rows : []);
export const shouldRetry = (status) => status === 429 || status >= 500;
// ошибка, после которой нет смысла идти по остальным адресам
export const isFatal = (status) => status === 401 || status === 403;
// слияние с прежним результатом: адрес с ошибкой сохраняет прежнюю запись, но с пометкой stale: true и датой прошлой проверки
// (prevDate — дата прежнего файла, если у записи нет своей); такая запись не считается сегодняшним покрытием; адреса вне списка отбрасываются
export function mergeInspect(prev = [], fresh = [], urls = [], prevDate = null) {
  const p = new Map(asArr(prev).map((r) => [r.url, r])), f = new Map(fresh.map((r) => [r.url, r]));
  return urls.map((u) => {
    if (f.has(u)) return f.get(u);
    const old = p.get(u);
    return old ? { ...old, stale: true, checked: old.checked ?? prevDate ?? null } : null;
  }).filter(Boolean);
}
function asArr(x) { return Array.isArray(x) ? x : []; }

// токен доступа по ключу сервисного аккаунта (JWT, RS256) — без внешних библиотек
const cached = {};
async function token(scope = SCOPE_READ) {
  if (cached[scope] && cached[scope].exp > Date.now() + 60000) return cached[scope].value;
  if (!fs.existsSync(KEY_FILE)) throw new GscError('нет ключа workspace/.secrets/gsc.json');
  const key = JSON.parse(fs.readFileSync(KEY_FILE, 'utf8'));
  const now = Math.floor(Date.now() / 1000);
  const b64 = (o) => Buffer.from(JSON.stringify(o)).toString('base64url');
  const unsigned = `${b64({ alg: 'RS256', typ: 'JWT' })}.${b64({ iss: key.client_email, scope, aud: 'https://oauth2.googleapis.com/token', iat: now, exp: now + 3600 })}`;
  const sig = crypto.createSign('RSA-SHA256').update(unsigned).sign(key.private_key, 'base64url');
  const r = await call('POST', 'https://oauth2.googleapis.com/token', new URLSearchParams({ grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer', assertion: `${unsigned}.${sig}` }), false);
  cached[scope] = { value: r.access_token, exp: Date.now() + (r.expires_in || 3600) * 1000 };
  return cached[scope].value;
}

async function call(method, url, body, auth = true, scope = SCOPE_READ) {
  const headers = auth ? { Authorization: `Bearer ${await token(scope)}` } : {};
  if (body && !(body instanceof URLSearchParams)) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(body); }
  let r;
  try { r = await fetch(url, { method, headers, body, signal: AbortSignal.timeout(20000) }); } catch (e) {
    throw new GscError(`Google API не отвечает (${e.name === 'TimeoutError' ? 'таймаут' : e.message})`);
  }
  const text = await r.text();
  const json = text ? (() => { try { return JSON.parse(text); } catch { return { raw: text.slice(0, 200) }; } })() : {};
  if (!r.ok) throw new GscError(`${r.status} ${json.error?.message || json.error_description || json.error || json.raw || ''}`.trim(), r.status);
  return json;
}

const V3 = `https://searchconsole.googleapis.com/webmasters/v3/sites/${encodeURIComponent(PROPERTY)}`;
const sitemapUrl = `${SITE}/sitemap-index.xml`;

async function status() {
  const siteEntry = asArr((await call('GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites'))?.siteEntry);
  const me = siteEntry.find((s) => s.siteUrl === PROPERTY);
  if (!me) throw new GscError(`ресурса ${PROPERTY} нет у сервисного аккаунта — добавьте его в Search Console («Пользователи и разрешения»)`);
  console.log(`ресурс ${PROPERTY}: права ${me.permissionLevel}`);
  const sitemap = asArr((await call('GET', `${V3}/sitemaps`))?.sitemap);
  for (const m of sitemap) {
    const sub = asArr(m.contents).map((c) => `${c.type}: отправлено ${c.submitted ?? '—'}`).join(', ');
    console.log(`sitemap ${m.path}: прочитан ${m.lastDownloaded?.slice(0, 10) || 'ещё нет'}, ошибок ${m.errors || 0}, предупреждений ${m.warnings || 0}${sub ? `, ${sub}` : ''}`);
  }
  if (!sitemap.length) console.log('карт сайта нет — node scripts/gsc.mjs sitemap');
}

async function sitemap() {
  await call('PUT', `${V3}/sitemaps/${encodeURIComponent(sitemapUrl)}`, undefined, true, SCOPE_FULL);
  console.log(`sitemap отправлен: ${sitemapUrl}`);
}

// снимок за 28 дней по сайту: запросы, страницы и пары «запрос × страница» (pairs — для будущей проверки каннибализации:
// по каким запросам показываются две страницы сайта и больше); Google отдаёт данные с задержкой 2–3 дня
export async function stats({ quiet = false } = {}) {
  const today = mskDate(Date.now());
  const file = path.join(DATA, `${today}.json`);
  if (fs.existsSync(file) && process.env.FORCE !== '1') { if (!quiet) console.log(`снимок Google за ${today} уже есть`); return false; }
  const end = mskDate(Date.now() - 2 * 864e5), start = mskDate(Date.now() - 30 * 864e5);
  const onHost = [{ filters: [{ dimension: 'page', operator: 'contains', expression: `//${HOST}/` }] }];
  const q = (dimensions, rowLimit = 1000) => call('POST', `${V3}/searchAnalytics/query`, { startDate: start, endDate: end, dimensions, dimensionFilterGroups: onHost, rowLimit });
  const names = ['запросы', 'страницы', 'пары «запрос × страница»', 'итог'];
  const res = await Promise.allSettled([q(['query']), q(['page']), q(['query', 'page'], 5000), q([])]);
  const failed = res.map((r, i) => (r.status === 'rejected' ? `${names[i]}: недоступно (${r.reason?.message})` : null)).filter(Boolean);
  if (failed.length) {   // не нули, а «недоступно»: снимок не пишем, чтобы повторить позже
    const first = res.find((r) => r.status === 'rejected').reason;
    if (!(first instanceof GscError)) throw first;
    throw new GscError(`статистика недоступна, снимок не сохранён — ${failed.join('; ')}`);
  }
  const [queries, pages, pairs, total] = res.map((r) => r.value);
  fs.mkdirSync(DATA, { recursive: true });
  fs.writeFileSync(file, JSON.stringify({ date: today, period: [start, end], host: HOST, total: asRows(total)[0] || null, queries: asRows(queries), pages: asRows(pages), pairs: asRows(pairs) }, null, 1));
  const t = asRows(total)[0];
  console.log(`Google: снимок → workspace/данные/google/${today}.json (${start}…${end}: показов ${t?.impressions ?? 0}, кликов ${t?.clicks ?? 0}, пар «запрос × страница» ${asRows(pairs).length})`);
  return true;
}

// все страницы сайта из dist/ (как в post-deploy: index.html, кроме черновиков и noindex)
function distPages() {
  const out = [], dist = path.join(ENGINE, 'dist');
  const walk = (dir) => {
    for (const f of fs.readdirSync(dir, { withFileTypes: true })) {
      const p = path.join(dir, f.name);
      if (f.isDirectory()) walk(p);
      else if (f.name === 'index.html' && !p.includes(`${path.sep}preview${path.sep}`) && !fs.readFileSync(p, 'utf8').includes('<meta name="robots" content="noindex')) {
        const rel = path.relative(dist, path.dirname(p));
        out.push(`${SITE}/${rel ? rel + '/' : ''}`);
      }
    }
  };
  walk(dist);
  return out.sort();
}

async function inspectOne(u) {
  for (let attempt = 1; ; attempt++) {
    try { return await call('POST', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', { inspectionUrl: u, siteUrl: PROPERTY, languageCode: 'ru' }); } catch (e) {
      if (!(e instanceof GscError) || attempt > 1 || !shouldRetry(e.status)) throw e;   // один повтор
      await config.sleep(config.retryPauseMs);
    }
  }
}

async function inspect(urls) {
  const list = urls.length ? urls : distPages();
  const fresh = [], errors = [];
  for (const u of list) {
    let r;
    try { r = await inspectOne(u); } catch (e) {
      if (!(e instanceof GscError)) throw e;
      errors.push({ url: u, error: e.message });
      console.log(`${u}\n  ОШИБКА: ${e.message} (прежний результат сохранён)`);
      if (isFatal(e.status)) break;   // нет доступа — остальные адреса не проверять
      continue;
    }
    const i = r?.inspectionResult?.indexStatusResult || {};
    fresh.push({ url: u, verdict: i.verdict, coverage: i.coverageState, lastCrawl: i.lastCrawlTime, googleCanonical: i.googleCanonical, userCanonical: i.userCanonical, robots: i.robotsTxtState, fetch: i.pageFetchState, checked: mskDate(Date.now()) });
    if (urls.length) console.log(`${u}\n  ${i.coverageState || '—'}; обход ${i.lastCrawlTime?.slice(0, 10) || 'не было'}${i.googleCanonical && i.googleCanonical !== u ? `; канонический у Google: ${i.googleCanonical}` : ''}`);
  }
  if (!urls.length) {
    fs.mkdirSync(DATA, { recursive: true });
    const prevFile = fs.readdirSync(DATA).filter((f) => /^inspect-\d{4}-\d{2}-\d{2}\.json$/.test(f)).sort().at(-1);
    let prev = [];
    try { prev = prevFile ? JSON.parse(fs.readFileSync(path.join(DATA, prevFile), 'utf8')) : []; } catch { /* прежний файл повреждён */ }
    const res = mergeInspect(prev, fresh, list, prevFile?.slice(8, 18) ?? null);
    const by = {};
    const stale = res.filter((r) => r.stale);
    for (const r of res.filter((x) => !x.stale)) by[r.coverage || '—'] = (by[r.coverage || '—'] || 0) + 1;
    if (fresh.length) {
      const file = path.join(DATA, `inspect-${mskDate(Date.now())}.json`);
      fs.writeFileSync(file, JSON.stringify(res, null, 1));
      console.log(`проверено ${fresh.length} из ${list.length} страниц → workspace/данные/google/${path.basename(file)}`);
    } else console.log(`проверено 0 из ${list.length} страниц, файл результатов не изменён`);
    for (const [k, v] of Object.entries(by).sort((a, b) => b[1] - a[1])) console.log(`  ${v} — ${k}`);
    if (stale.length) console.log(`  из прошлого замера ${stale.length} (ошибка сегодня, в покрытие выше не входят; даты: ${[...new Set(stale.map((r) => r.checked || '—'))].join(', ')})`);
  }
  console.log(`ошибок ${errors.length}`);
  if (errors.length) process.exitCode = 1;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const [cmd, ...args] = process.argv.slice(2);
  const run = { status, sitemap, stats: () => stats(), inspect: () => inspect(args) }[cmd];
  if (!run) { console.log('команды: status | sitemap | stats | inspect [url…]'); process.exit(1); }
  try { await run(); } catch (e) {
    if (!(e instanceof GscError)) throw e;
    console.log(`Search Console: ${e.message}`);
    process.exit(1);
  }
}
