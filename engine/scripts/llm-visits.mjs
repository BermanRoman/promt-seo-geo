// Заходы ботов и нейросетей по журналам доступа хостинга.
// Зачем: срок хранения журналов у Рег.ру около 10 дней (наблюдение 17.12.2026), у своего хостинга проверить; поэтому сводку
// надо собирать еженедельно, пока данные не пропали.
// Как запускать (журналы скачать с хостинга любым способом; формат combined, Apache или nginx, .gz поддерживается):
//   node scripts/llm-visits.mjs access.log access.log.1.gz [другие файлы]
//   node scripts/llm-visits.mjs --out путь/к/файлу.jsonl access.log     (по умолчанию workspace/данные/llm-visits.jsonl)
//   или: npm run llm-visits -- access.log access.log.1.gz
// Результат: агрегаты по дням × класс × бот — число запросов и число уникальных страниц. Без IP, без строк журнала,
// без параметров запросов. Повторный прогон за тот же день перезаписывает агрегат этого дня, дублей нет.
// Подлинность бота по журналу не доказать: строку User-Agent подделывает любой. Надёжно — только сверка IP с опубликованными
// списками владельцев ботов. Её делают по сырому журналу до его удаления: сводка IP не хранит, подозрительные заходы здесь лишь помечаются.
// Агрегат дня не заменяется, если в новом прогоне по этому дню меньше запросов (по классу × боту), чем уже записано (журнал мог
// быть обрезан ротацией): остаётся прежний, печатается предупреждение. В агрегат входят счётчики запросов к /llms.txt и /llms-full.txt.
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { pathToFileURL } from 'node:url';
import { ws } from '../src/lib/workspace.mjs';

// порядок важен: первый совпавший признак выигрывает; более точные боты выше общих
const BOTS = [
  ['OAI-SearchBot', 'ИИ-поиск'], ['Claude-SearchBot', 'ИИ-поиск'], ['PerplexityBot', 'ИИ-поиск'],
  ['ChatGPT-User', 'ИИ по запросу пользователя'], ['Perplexity-User', 'ИИ по запросу пользователя'], ['Claude-User', 'ИИ по запросу пользователя'],
  ['GPTBot', 'ИИ-обучение'], ['ClaudeBot', 'ИИ-обучение'], ['CCBot', 'ИИ-обучение'], ['Amazonbot', 'ИИ-обучение'],
  ['Bytespider', 'ИИ-обучение'], ['meta-externalagent', 'ИИ-обучение'],
  ['Googlebot', 'поисковик'], ['YandexBot', 'поисковик'], ['bingbot', 'поисковик'],
  ['AhrefsBot', 'SEO-сканер'], ['SemrushBot', 'SEO-сканер'], ['MJ12bot', 'SEO-сканер'], ['DotBot', 'SEO-сканер'], ['Screaming Frog', 'SEO-сканер'],
];
export const AI_CLASSES = new Set(['ИИ-обучение', 'ИИ-поиск', 'ИИ по запросу пользователя']);
const REFERRERS = [
  ['chatgpt.com', 'ChatGPT'], ['chat.openai.com', 'ChatGPT'], ['perplexity.ai', 'Perplexity'], ['claude.ai', 'Claude'],
  ['gemini.google.com', 'Gemini'], ['copilot.microsoft.com', 'Copilot'], ['alice.yandex.ru', 'Алиса'],
  ['chat.deepseek.com', 'DeepSeek'], ['grok.com', 'Grok'],
];
// служебные адреса, которые честному боту нейросети незачем запрашивать
const SUSPICIOUS_PATH = /^\/(\.env|\.git|wp-|xmlrpc\.php|phpmyadmin|\.aws|\.ssh)/i;

// Ночная проба сборщика (collector/lib/probe.php) ходит на свой же сайт с подписями роботов: это не заходы.
// Правило то же, что в разборе сборщика: метод и адрес с меткой точно, подпись — контрольная браузерная строка или имя робота пробы.
// Совпадение списков проверяет тест.
export const PROBE_NAMES = ['ChatGPT-User', 'OAI-SearchBot', 'GPTBot', 'Perplexity-User', 'PerplexityBot', 'Claude-User', 'Claude-SearchBot', 'ClaudeBot',
  'MistralAI-User', 'DuckAssistBot', 'Amazonbot', 'Bytespider', 'CCBot', 'Googlebot', 'YandexBot', 'bingbot'];
export const PROBE_BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
const PROBE_LINE = /^\S+ \S+ \S+ \[[^\]]*\] "GET (?:\/|\/robots\.txt)\?collector-probe=1(?: [^"]*)?" \d{3} \S+ "[^"]*" "([^"]*)"/;
// подпись узнаётся по имени, как в сборщике: смена версии в строке не превращает прошлые пробы в визиты
export function isProbeLine(line) {
  const m = PROBE_LINE.exec(line);
  if (m === null) return false;
  const ua = m[1].toLowerCase();
  return m[1] === PROBE_BROWSER || PROBE_NAMES.some((n) => ua.includes(n.toLowerCase()));
}

const MONTHS = { Jan: '01', Feb: '02', Mar: '03', Apr: '04', May: '05', Jun: '06', Jul: '07', Aug: '08', Sep: '09', Oct: '10', Nov: '11', Dec: '12' };
// combined: IP ident user [дата] "METHOD путь HTTP/x" статус размер "referer" "user-agent"
const LINE = /^\S+ \S+ \S+ \[(\d{1,2})\/(\w{3})\/(\d{4}):[^\]]*\] "(?:[A-Z]+) (\S+)[^"]*" (\d{3}) \S+ "([^"]*)" "([^"]*)"/;

export function parseLine(line) {
  const m = LINE.exec(line);
  if (!m) return null;
  const [, d, mon, y, target, status, referer, ua] = m;
  if (!MONTHS[mon]) return null;
  let p = target.split(/[?#]/)[0];
  try { p = decodeURI(p); } catch { /* оставляем как есть */ }
  return { day: `${y}-${MONTHS[mon]}-${d.padStart(2, '0')}`, path: p || '/', status: Number(status), referer, ua };
}

export function classify(ua) {
  const low = ua.toLowerCase();
  for (const [name, cls] of BOTS) if (low.includes(name.toLowerCase())) return { cls, bot: name };
  if (/bot|crawler|spider|slurp|scrapy|python-requests|curl\/|wget|headless/i.test(ua)) return { cls: 'прочее', bot: 'прочие боты' };
  return null;   // обычный посетитель
}

export function chatReferrer(referer) {
  let host = '';
  try { host = new URL(referer).hostname.toLowerCase(); } catch { return null; }
  for (const [h, name] of REFERRERS) if (host === h || host.endsWith(`.${h}`)) return name;
  return null;
}

// Сводка: ключ «день|класс|бот» → { requests, pages:Set, suspicious }. Люди из чатов — класс «переход из чата», бот — название чата.
export function aggregate(lines) {
  const map = new Map();
  const add = (day, cls, bot, p, suspicious) => {
    const k = `${day}|${cls}|${bot}`;
    const e = map.get(k) ?? { day, cls, bot, requests: 0, pages: new Set(), suspicious: 0, llms: 0, llmsFull: 0 };
    e.requests++; e.pages.add(p); if (suspicious) e.suspicious++;
    if (p === '/llms.txt') e.llms++; else if (p === '/llms-full.txt') e.llmsFull++;
    map.set(k, e);
  };
  for (const line of lines) {
    const r = parseLine(line);
    if (!r || isProbeLine(line)) continue;
    const c = classify(r.ua);
    if (c) { add(r.day, c.cls, c.bot, r.path, AI_CLASSES.has(c.cls) && SUSPICIOUS_PATH.test(r.path)); continue; }
    const chat = chatReferrer(r.referer);
    if (chat) add(r.day, 'переход из чата', chat, r.path, false);
  }
  return [...map.values()].map((e) => ({
    day: e.day, class: e.cls, bot: e.bot, requests: e.requests, pages: e.pages.size,
    ...(e.suspicious ? { suspicious: e.suspicious } : {}),
    ...(e.llms ? { llms: e.llms } : {}),
    ...(e.llmsFull ? { llmsFull: e.llmsFull } : {}),
  })).sort((a, b) => a.day.localeCompare(b.day) || a.class.localeCompare(b.class) || a.bot.localeCompare(b.bot));
}

// Дозапись: строки дней, которые есть в новом прогоне, заменяются целиком; остальные дни остаются.
// Исключение: если в новом прогоне по классу × боту этого дня запросов меньше, чем записано, день остаётся прежним
// (журнал обрезан ротацией). onWarn получает номер такого дня.
export function mergeRows(oldRows, newRows, onWarn = () => {}) {
  const key = (r) => `${r.day}|${r.class}|${r.bot}`;
  const oldBy = new Map(oldRows.map((r) => [key(r), r.requests]));
  const keep = new Set();
  for (const r of newRows) if ((oldBy.get(key(r)) ?? 0) > r.requests) keep.add(r.day);
  // день, у которого в новом прогоне пропала целая пара «класс × бот», тоже неполный
  const newKeys = new Set(newRows.map(key));
  const newDays = new Set(newRows.map((r) => r.day));
  for (const r of oldRows) if (newDays.has(r.day) && !newKeys.has(key(r))) keep.add(r.day);
  for (const d of [...keep].sort()) onWarn(d);
  const days = new Set([...newDays].filter((d) => !keep.has(d)));
  return [...oldRows.filter((r) => !days.has(r.day)), ...newRows.filter((r) => days.has(r.day))]
    .sort((a, b) => a.day.localeCompare(b.day) || a.class.localeCompare(b.class) || a.bot.localeCompare(b.bot));
}

function readLines(file) {
  const buf = fs.readFileSync(file);
  return (file.endsWith('.gz') ? zlib.gunzipSync(buf) : buf).toString('utf8').split(/\r?\n/);
}

function main() {
  const args = process.argv.slice(2);
  let out = ws('данные/llm-visits.jsonl');
  const files = [];
  for (let i = 0; i < args.length; i++) { if (args[i] === '--out') out = path.resolve(args[++i] ?? ''); else files.push(args[i]); }
  if (!files.length) { console.log('Укажите файлы журналов: node scripts/llm-visits.mjs access.log [access.log.1.gz ...]'); process.exitCode = 1; return; }
  const lines = [];
  for (const f of files) {
    if (!fs.existsSync(f)) { console.log(`нет файла ${f}`); process.exitCode = 1; return; }
    for (const l of readLines(f)) lines.push(l);
  }
  const rows = aggregate(lines);
  const old = fs.existsSync(out) ? fs.readFileSync(out, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : [];
  const merged = mergeRows(old, rows, (d) => console.log(`предупреждение: день ${d} в новом прогоне неполный (ротация), оставлен прежний агрегат`));
  fs.mkdirSync(path.dirname(out), { recursive: true });
  fs.writeFileSync(out, merged.map((r) => JSON.stringify(r)).join('\n') + '\n');
  const days = [...new Set(rows.map((r) => r.day))];
  console.log(`строк журнала: ${lines.length}; дней в сводке: ${days.length}${days.length ? ` (${days[0]} — ${days[days.length - 1]})` : ''}; записей: ${rows.length}`);
  const total = {};
  for (const r of rows) total[r.class] = (total[r.class] ?? 0) + r.requests;
  for (const [c, n] of Object.entries(total)) console.log(`  ${c}: ${n}`);
  const sus = rows.filter((r) => r.suspicious);
  if (sus.length) console.log(`подозрительно (ИИ-бот просит служебные адреса, подпись, вероятно, подделана): ${sus.map((r) => `${r.day} ${r.bot} ×${r.suspicious}`).join(', ')}`);
  console.log(`файл: ${out}`);
}
if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) main();
