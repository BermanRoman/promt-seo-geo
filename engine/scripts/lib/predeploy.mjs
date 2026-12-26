// Проверки перед выкладкой: папка на сервере, метка сборки, секреты в dist/.
// Значения секретов не выводятся — только имя переменной или файла и путь в dist/.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { envEntries } from '../../src/lib/workspace.mjs';

// ---------- папка на сервере ----------
// rsync --delete стирает в этой папке всё лишнее, поэтому путь должен заканчиваться папкой этого сайта;
// иной путь — только с подтверждением DEPLOY_DIR_CONFIRM, равным DEPLOY_DIR; папку нескольких сайтов подтверждение не открывает.
// null — путь годится.
export function deployDirProblem(dir, siteHost, confirm = '') {
  if (!/^\/?[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*\/?$/.test(dir)) return 'только латиница, цифры, точка, дефис, _ и «/»; без «~» и пробелов';
  const parts = dir.split('/').filter(Boolean);
  if (parts.some((p) => p === '.' || p === '..')) return 'части «.» и «..» нельзя';
  const bare = (s) => String(s ?? '').toLowerCase().replace(/^www\./, '');
  const host = bare(siteHost).replace(/:\d+$/, '');
  const [last, prev = ''] = [...parts].reverse();
  const bySite = bare(last) === host;
  const hint = () => (bySite ? `обычно нужна вложенная папка ${dir.replace(/\/$/, '')}/public_html` : `путь не заканчивается папкой сайта ${host} (например www/${host})`);
  const confirmed = () => (confirm === dir ? null : `${hint()}; если в этой папке лежит только этот сайт — добавьте в workspace/.env строку DEPLOY_DIR_CONFIRM=${dir}`);
  // каталог с именем сайта прямо в корне или в /home — часто это вся учётная запись хостинга: public_html, журналы, копии
  if (bySite && (parts.length === 1 || (parts.length === 2 && parts[0] === 'home'))) return confirmed();
  const inContainer = /^(domains|vhosts|web)$/i.test(prev); // в domains/<хост> рядом с public_html лежат журналы и служебные папки
  if (bySite && !inContainer) return null;
  if (/^(public_html|htdocs|httpdocs|docs|www|public)$/i.test(last) && bare(prev) === host) return null;
  if ((/^(www|domains|vhosts|web|sites|data)$/i.test(last) && bare(prev) !== host) || /^(home\/[^/]+|var\/www)$/.test(parts.join('/'))) {
    return `это папка нескольких сайтов или всего пользователя — укажите папку этого сайта (например www/${host})`;
  }
  if (parts.length < (dir.startsWith('/') ? 3 : 2)) return 'слишком короткий путь: возьмите полный путь из pwd (вид /home/<имя>/public_html) и добавьте DEPLOY_DIR_CONFIRM с тем же значением';
  return confirmed();
}

// ---------- метка сборки ----------
const sha256 = (data) => crypto.createHash('sha256').update(data).digest('hex');

function listFiles(file, rel, out, seen) {
  let st;
  try { st = fs.statSync(file); } catch {
    try { out.push([rel, `link:${fs.readlinkSync(file)}`]); } catch { /* файла нет — его нет и в отпечатке */ }
    return;
  }
  if (!st.isDirectory()) { out.push([rel, sha256(fs.readFileSync(file))]); return; }
  const real = fs.realpathSync(file);
  if (seen.has(real)) return;
  seen.add(real);
  for (const name of fs.readdirSync(file).sort()) if (name !== '.DS_Store' && !(name.startsWith('._') && rel.startsWith('content'))) listFiles(path.join(file, name), `${rel}/${name}`, out, seen);
  seen.delete(real);
}
function treeHash(root, names) {
  const out = [];
  for (const name of names) listFiles(path.join(root, name), name, out, new Set());
  return sha256(JSON.stringify(out));
}
// всё из workspace, из чего собирается сайт
export const inputsHash = (workspace) => treeHash(workspace, ['site.config.json', 'author.md', 'content', 'design', 'public']);

const stampFile = (engine) => path.join(engine, '.dist-stamp.json');
export const dropStamp = (engine) => fs.rmSync(stampFile(engine), { force: true });
export function writeStamp(engine, { workspace, url, dist, inputs = inputsHash(workspace) }) {
  const stamp = { workspace: fs.realpathSync(workspace), url, builtAt: new Date().toISOString(), inputs, dist: treeHash(dist, ['.']) };
  fs.writeFileSync(stampFile(engine), JSON.stringify(stamp, null, 2) + '\n');
}
export function stampProblem(engine, { workspace, url, dist }) {
  let stamp;
  try { stamp = JSON.parse(fs.readFileSync(stampFile(engine), 'utf8')); } catch { return 'нет метки сборки'; }
  if (!stamp || typeof stamp !== 'object') return 'нет метки сборки';
  if (stamp.workspace !== fs.realpathSync(workspace) || stamp.url !== url) return `dist/ собран из другой рабочей папки (${stamp.workspace}, ${stamp.url})`;
  if (stamp.inputs !== inputsHash(workspace)) return `файлы сайта в рабочей папке изменились после сборки ${stamp.builtAt}`;
  if (stamp.dist !== treeHash(dist, ['.'])) return `dist/ изменён после сборки ${stamp.builtAt}`;
  return null;
}

// ---------- public/ поверх страниц ----------
// outputs — файлы, которые строит сборка (пути от корня сайта); sections — разделы, где HTML бывает только из сборки
export function publicOverPages(publicDir, outputs, sections) {
  const built = new Set(outputs.map((o) => o.toLowerCase()));
  const found = [];
  const walk = (dir, rel, seen) => {
    for (const name of fs.existsSync(dir) ? fs.readdirSync(dir) : []) {
      const p = path.join(dir, name), r = rel ? `${rel}/${name}` : name;
      let st;
      try { st = fs.statSync(p); } catch { continue; }
      if (st.isDirectory()) {
        const real = fs.realpathSync(p);
        if (!seen.has(real)) walk(p, r, new Set([...seen, real]));
      } else if (built.has(r.toLowerCase()) || (/\.x?html?$/i.test(name) && sections.includes(r.split('/')[0].toLowerCase()))) found.push(`public/${r}`);
    }
  };
  walk(publicDir, '', new Set());
  return found;
}

// ---------- серверные файлы ----------
// Хостинг выполняет такие файлы сам: они могут открыться вместо страницы или поменять настройки сайта.
const SERVER_FILE = /\.(php\d?|phtml|phar|shtml|cgi)$/i;
// root — workspace/public или собранный dist; allowed — записи вида public/index.php из lint.json → allowedFiles
export function serverFilesProblem(root, allowed = []) {
  const found = [];
  const walk = (dir, rel, seen) => {
    for (const name of fs.existsSync(dir) ? fs.readdirSync(dir) : []) {
      const p = path.join(dir, name), r = rel ? `${rel}/${name}` : name;
      let st;
      try { st = fs.statSync(p); } catch { continue; }
      if (st.isDirectory()) {
        const real = fs.realpathSync(p);
        if (!seen.has(real)) walk(p, r, new Set([...seen, real]));
      } else if (SERVER_FILE.test(name) && !allowed.includes(`public/${r}`)) found.push(`public/${r}`);
    }
  };
  walk(root, '', new Set());
  if (!found.length) return null;
  return `в workspace/public/ есть серверные файлы: ${found.join(', ')} — хостинг может выполнить их вместо страницы. Уберите их; если файл нужен и вы положили его сами — добавьте в workspace/lint.json: "allowedFiles": ${JSON.stringify(found)}`;
}

// ---------- секреты ----------
// Проверяются значения в открытом виде. Из .env секретны переменные с «секретными» именами; ключ IndexNow лежит на сайте намеренно.
const SECRET_NAME = /KEY|TOKEN|SECRET|PASS|OAUTH/i;
const PRIVATE_KEY = /-----BEGIN [A-Z ]*PRIVATE KEY-----(?:\s|\\r|\\n)*[A-Za-z0-9+/]{40}/;

// то, что по конфигу сайта и так видно на страницах
function openValues(workspace) {
  let c = {};
  try { c = JSON.parse(fs.readFileSync(path.join(workspace, 'site.config.json'), 'utf8')) ?? {}; } catch { /* нет или не читается */ }
  let host = '';
  try { host = new URL(c.url).host; } catch { /* нет url */ }
  return new Set([c.url, host, c.metrikaId, c.googleVerification, c.yandexVerification, c.gscProperty].filter(Boolean).map(normal));
}
const normal = (v) => String(v).trim().toLowerCase().replace(/\/+$/, '');

function secretNeedles(workspace) {
  const needles = [];
  const open = openValues(workspace);
  const add = (label, value) => { if (value.length >= 8 && !open.has(normal(value))) needles.push([label, Buffer.from(value), value]); };
  const env = path.join(workspace, '.env');
  for (const [name, value] of fs.existsSync(env) ? envEntries(fs.readFileSync(env, 'utf8')) : []) {
    if (name !== 'INDEXNOW_KEY' && SECRET_NAME.test(name)) add(`ключ ${name} из .env`, value);
  }
  const whole = new Map();
  const seen = new Set();
  const walk = (dir) => {
    if (!fs.existsSync(dir) || seen.has(fs.realpathSync(dir))) return;
    seen.add(fs.realpathSync(dir));
    for (const name of fs.readdirSync(dir)) {
      const p = path.join(dir, name);
      if (name === '.DS_Store' || !fs.existsSync(p)) continue;
      if (fs.statSync(p).isDirectory()) { walk(p); continue; }
      const data = fs.readFileSync(p);
      const label = `файл ${path.relative(workspace, p)}`;
      if (data.length >= 8) whole.set(sha256(data), label);
      const text = data.toString('utf8');
      let json;
      try { json = JSON.parse(text); } catch { /* не JSON */ }
      if (json && typeof json === 'object') {
        // в ключе сервисного аккаунта есть и открытые адреса: ищем только секретные поля
        const fields = (o) => {
          for (const [k, v] of Object.entries(o)) {
            if (v && typeof v === 'object') fields(v);
            else if (typeof v === 'string' && /key|secret|token|passw/i.test(k) && !/_(uri|url)$/i.test(k)) {
              for (const part of v.split('\n')) if (part.length >= 16 && !part.startsWith('-----')) add(label, part);
            }
          }
        };
        fields(json);
      } else {
        for (const line of text.split('\n')) {
          const part = line.trim().replace(/^[A-Za-z0-9_]+\s*=\s*/, '').replace(/^(["'])(.*)\1$/, '$2');
          if (part.length >= 16 && !part.startsWith('-----')) add(label, part);
        }
      }
    }
  };
  walk(path.join(workspace, '.secrets'));
  return { needles, whole };
}

export function distLeaks(dist, workspace) {
  const { needles, whole } = secretNeedles(workspace);
  const found = new Set();
  const root = fs.realpathSync(dist);
  const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      const p = path.join(dir, e.name);
      const rel = `dist/${path.relative(dist, p)}`;
      for (const [label, needle] of needles) if (Buffer.from(e.name).includes(needle)) found.add(`${rel}: значение в имени — ${label}`);
      if (/^\.env|^\.secrets$|^\.git$/.test(e.name)) found.add(`${rel}: служебный файл или папка с ключами`);
      if (e.isSymbolicLink()) {
        let real = '';
        try { real = fs.realpathSync(p); } catch { /* битая ссылка */ }
        if (!real.startsWith(root + path.sep)) found.add(`${rel}: символическая ссылка за пределы dist/`);
        continue;
      }
      if (e.isDirectory()) { walk(p); continue; }
      const data = fs.readFileSync(p);
      if (whole.has(sha256(data))) found.add(`${rel}: копия — ${whole.get(sha256(data))}`);
      for (const [label, needle] of needles) if (data.includes(needle)) found.add(`${rel}: значение — ${label}`);
      if (PRIVATE_KEY.test(data.toString('latin1'))) found.add(`${rel}: приватный ключ`);
    }
  };
  walk(dist);
  // значение, попавшее в путь, не печатается
  return [...found].map((line) => needles.reduce((s, [, , value]) => s.split(value).join('***'), line));
}
