#!/usr/bin/env node
// Запросы по страницам: по каким запросам Google показывает каждую страницу и где стоит её доработать.
// Читает google/page-queries.json, который сборщик пишет каждую ночь (сначала bash pull.sh --full). Поисковики не опрашивает.
//   node tools/page-queries.mjs [--data <папка данных>] [--site <хост>] [--min 8] [--top 15]
// --min — страницы с меньшим числом показов не печатаются; --top — до какого места запрос считается «близким к верху».
// Строка файла — пара «запрос и страница»: один запрос может стоять у нескольких страниц.
// Как читать вывод и что делать дальше — README.md, раздел «Запросы по страницам».
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const fail = (msg) => { console.log(msg); process.exit(1); };
const arg = (name, def) => { const i = process.argv.indexOf(name); return i > -1 && process.argv[i + 1] ? process.argv[i + 1] : def; };
const num = (name, def) => {
  const v = Number(arg(name, def));
  if (!Number.isFinite(v) || v < 0) fail(`${name} — нужно число от нуля, например ${name} ${def}`);
  return v;
};
const KNOWN = ['--data', '--site', '--min', '--top'];
for (let i = 2; i < process.argv.length; i += 2) {
  if (!KNOWN.includes(process.argv[i]) || process.argv[i + 1] === undefined) fail('запуск: node tools/page-queries.mjs [--data <папка>] [--site <хост>] [--min 8] [--top 15]');
}
const here = path.dirname(fileURLToPath(import.meta.url));
// рабочая папка — как у pull.sh и make-dashboard-key.mjs
const ws = path.resolve(process.env.WORKSPACE || path.join(here, '../../workspace'));
const data = path.resolve(arg('--data', path.join(ws, 'данные/индексация')));
const only = arg('--site', null), min = num('--min', 8), top = num('--top', 15);
if (!fs.existsSync(data) || !fs.statSync(data).isDirectory()) fail(`нет папки данных ${clean(data)}: сначала bash pull.sh --full или укажите --data`);

// запрос и адрес приходят из поисковика: это чужой текст — управляющие и скрытые символы в терминал не пускаем
// (классы Юникода: управляющие, форматные — в том числе невидимые и теговые, разделители строк и абзацев);
// стрелка — знак пометки самого разбора, в чужом тексте ей не место
const clean = (s) => String(s).replace(/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\u180e\u2190]/gu, ' ').slice(0, 200);
const n0 = (v) => (typeof v === 'number' && Number.isFinite(v) && v >= 0 ? v : 0);
const sum = (rows, key) => rows.reduce((n, r) => n + r[key], 0);
const cell = (v, w) => String(v).padStart(w);

let hosts;
try { hosts = fs.readdirSync(data).sort(); } catch { fail(`папка данных ${clean(data)} не читается`); }
if (only && !hosts.includes(only)) fail(`сайта ${clean(only)} в данных нет. Есть: ${hosts.filter((h) => fs.existsSync(path.join(data, h, 'google'))).map(clean).join(', ') || 'ни одного'}`);

let printed = 0;
for (const host of hosts) {
  if (only && host !== only) continue;
  const file = path.join(data, host, 'google', 'page-queries.json');
  let j;
  try { if (!fs.statSync(file).isFile()) continue; j = JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) {
    if (e.code !== 'ENOENT' && e.code !== 'ENOTDIR') { printed++; console.log(`\n===== ${clean(host)}: файл запросов не читается`); }
    continue;
  }
  printed++;
  if (!j || typeof j !== 'object' || !Array.isArray(j.rows)) { console.log(`\n===== ${clean(host)}: файл запросов не того вида`); continue; }
  // строка без запроса, без показов или без места в разбор не идёт: по ней нечего решать
  const rows = j.rows
    .filter((r) => r && typeof r === 'object' && typeof r.query === 'string' && n0(r.shows) > 0 && typeof r.position === 'number' && Number.isFinite(r.position))
    .map((r) => ({ query: r.query, page: typeof r.page === 'string' ? r.page : '—', shows: n0(r.shows), clicks: n0(r.clicks), position: r.position }));
  const period = Array.isArray(j.period) ? j.period.map(clean).join(' — ') : 'период не указан';
  const skipped = j.rows.length - rows.length;
  console.log(`\n===== ${clean(host)}: ${period}, строк ${rows.length}, показов ${sum(rows, 'shows')}, кликов ${sum(rows, 'clicks')}${skipped ? `, пропущено негодных строк ${skipped}` : ''}`);
  if (!rows.length) { console.log('  Google запросов не отдал: показов пока нет или сайт слишком молод'); continue; }

  // «кликов нет» считается по запросу целиком: клики с другой страницы — тоже клики
  const clicksOf = new Map();
  for (const r of rows) clicksOf.set(r.query, (clicksOf.get(r.query) || 0) + r.clicks);
  const isNear = (r) => r.position <= top && r.shows >= 5 && !clicksOf.get(r.query);
  const pages = new Map();
  for (const r of rows) { if (!pages.has(r.page)) pages.set(r.page, []); pages.get(r.page).push(r); }
  const list = [...pages].map(([page, q]) => ({ page, q, shows: sum(q, 'shows') })).sort((a, b) => b.shows - a.shows);
  for (const { page, q, shows } of list) {
    if (shows < min) continue;
    const pos = q.reduce((n, r) => n + r.position * r.shows, 0) / shows;
    console.log(`\n${clean(page)}  запросов ${q.length}, показов ${shows}, кликов ${sum(q, 'clicks')}, среднее место ${Math.round(pos)}`);
    q.sort((a, b) => b.shows - a.shows);
    // пометка: запрос близко к верху, показы есть, кликов нет — первый кандидат на прямой ответ
    for (const r of q.slice(0, shows >= 100 ? 10 : 5)) console.log(`  ${cell(r.shows, 4)} пок. ${cell(r.clicks, 2)} кл. место ${String(r.position).padEnd(5)} ${clean(r.query)}${isNear(r) ? '  ← близко к верху, кликов нет' : ''}`);
  }
  const quiet = list.filter((x) => x.shows < min).length;
  if (quiet) console.log(`\n  ещё страниц с показами меньше ${min}: ${quiet}`);

  // сводные списки по сайту: в печати страницы видны только её самые показываемые запросы
  const near = rows.filter(isNear).sort((x, y) => y.shows - x.shows);
  if (near.length) {
    console.log(`\n  Близко к верху (место до ${top}), показов от 5, кликов нет — ${near.length}:`);
    for (const r of near.slice(0, 20)) console.log(`  ${cell(r.shows, 4)} пок. место ${String(r.position).padEnd(5)} ${clean(r.query)}  →  ${clean(r.page)}`);
  }
  const byQuery = new Map();
  for (const r of rows) { if (!byQuery.has(r.query)) byQuery.set(r.query, []); byQuery.get(r.query).push(r); }
  const split = [...byQuery].filter(([, q]) => q.length > 1).map(([query, q]) => ({ query, q, shows: sum(q, 'shows') })).filter((x) => x.shows >= 5).sort((a, b) => b.shows - a.shows);
  if (split.length) {
    console.log(`\n  Один запрос — несколько страниц (показов от 5) — ${split.length}:`);
    for (const { query, q, shows } of split.slice(0, 15)) {
      console.log(`  ${cell(shows, 4)} пок. ${clean(query)}`);
      for (const r of q.sort((a, b) => b.shows - a.shows).slice(0, 4)) console.log(`         ${cell(r.shows, 4)} пок. место ${String(r.position).padEnd(5)} ${clean(r.page)}`);
    }
  }
}
if (!printed) console.log('файлов google/page-queries.json нет: сбор Google ещё не шёл или данные не забраны (bash pull.sh --full)');
