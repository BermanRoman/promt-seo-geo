// Публикация черновиков разборов и обновлений тем, которые прошли проверку прораба.
//   node scripts/publish.mjs --material <slug>   — всё по одному материалу (поле material)
//   node scripts/publish.mjs --material a,b,c    — пачка: всё по нескольким материалам, потом одна заливка
//   node scripts/publish.mjs slug-1 slug-2        — конкретные страницы
// Черновик: draft: true → false. Обновление темы (explained/_pending/<slug>.md) заменяет опубликованную страницу.
// Снятый прорабом черновик (rejected: true) не публикуется никогда. Перед публикацией — lint-drafts.mjs:
// при ошибках ничего не публикуется. Раньше lint — проверка реестра приёмки (acceptance.json, scripts/acceptance.mjs).
// Потом — npm run deploy.
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { explainerMeta, readFm, isMd } from './lib/frontmatter.mjs';
import { ws } from '../src/lib/workspace.mjs';
import { assertAcceptance } from './check-acceptance.mjs';
import { finalRaw, sha256, readRegistry, readPublished, writePublished } from './lib/acceptance.mjs';
import { localDate } from '../src/lib/workspace.mjs';

const DIR = ws('content/explained');
const PENDING = path.join(DIR, '_pending');
const args = process.argv.slice(2);
const materials = args[0] === '--material' ? (args[1] ?? '').split(',').map((x) => x.trim()).filter(Boolean) : [];
if (args[0] === '--material' && !materials.length) { console.log('после --material нужен slug материала (или несколько через запятую)'); process.exit(1); }
const wanted = (slug, src) => args.includes(slug) || materials.includes(explainerMeta(src).material);
const read = (dir) => (fs.existsSync(dir) ? fs.readdirSync(dir).filter(isMd) : [])
  .map((f) => [f.replace(/\.md$/, ''), path.join(dir, f)]).map(([slug, p]) => [slug, p, fs.readFileSync(p, 'utf8')]);
const drafts = read(DIR).filter(([slug, , src]) => explainerMeta(src).draft && !explainerMeta(src).rejected && wanted(slug, src));
const updates = read(PENDING).filter(([slug, , src]) => !explainerMeta(src).rejected && wanted(slug, src));
for (const [slug, , src] of [...read(DIR).filter(([, , s]) => explainerMeta(s).draft), ...read(PENDING)]) {
  if (wanted(slug, src) && explainerMeta(src).rejected) console.log(`${slug}: снят прорабом — в шапке есть rejected (любое значение, кроме false, в том числе пустое); если снимать не нужно, удалите эту строку`);
}
if (!drafts.length && !updates.length) { console.log('нечего публиковать'); process.exit(0); }
const batch = [...drafts.map(([slug, , src]) => ({ slug, raw: finalRaw(src), kind: 'draft' })), ...updates.map(([slug, , src]) => ({ slug, raw: finalRaw(src), kind: 'pending' }))];
// выпуск обязан дать опубликованную страницу: иначе «draft: True», комментарий в строке или пропущенное поле
// записали бы черновик поверх живой страницы
const stillDraft = batch.filter(({ raw }) => readFm(raw).data?.draft !== false);
if (stillDraft.length) {
  for (const { slug, raw } of stillDraft) console.error(`${slug}: после выпуска страница осталась бы черновиком${readFm(raw).error ? ` (${readFm(raw).error})` : ''} — в шапке файла нужна строка ровно «draft: true»`);
  console.error('\nничего не опубликовано');
  process.exit(1);
}
// Приёмка (workflow.md, «Реестр приёмки»): вся пачка проверяется по итоговым байтам до записи любого файла.
// Одна страница без действующей приёмки останавливает всю пачку. Флага обхода нет.
try {
  assertAcceptance(batch);
} catch (error) {
  console.error(`${error.message}\n\nприёмка не действует — ничего не опубликовано`);
  process.exit(1);
}
try {
  execFileSync('node', [path.join(path.dirname(fileURLToPath(import.meta.url)), 'lint-drafts.mjs'), ...new Set([...drafts, ...updates].map(([s]) => s))], { stdio: 'inherit' });
} catch {
  console.log('\nlint нашёл ошибки — ничего не опубликовано');
  process.exit(1);
}
// после записи файла фиксируем SHA-256 опубликованных байт: по нему deploy.sh (check-acceptance.mjs --published) узнаёт,
// что файл выпущен через приёмку, а не правлен руками
const published = readPublished();
const reg = readRegistry();
const mark = (slug, raw) => {
  published[slug] = { sha256: sha256(raw), date: localDate(Date.now()), acceptance: reg[slug]?.stages?.foreman?.sha256 ?? null };
  writePublished(published);
};
// записанное перечитываем: «опубликовано» — только если на диске те же байты и это не черновик
const write = (file, raw) => {
  fs.writeFileSync(file, raw);
  const back = fs.readFileSync(file, 'utf8');
  if (back !== raw || readFm(back).data?.draft !== false) throw new Error(`${file}: после записи страница не опубликована — проверить файл`);
};
for (const [slug, p, src] of drafts) { const raw = finalRaw(src); write(p, raw); mark(slug, raw); console.log(`опубликовано: ${slug}`); }
for (const [slug, p, src] of updates) {
  const raw = finalRaw(src);
  write(path.join(DIR, `${slug}.md`), raw);
  mark(slug, raw);
  fs.unlinkSync(p);
  console.log(`обновлено: ${slug}`);
}
