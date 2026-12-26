// Регрессия защит: приёмка при «мягкой» шапке, папка выкладки, повторный импорт, чужая разметка, секреты в dist/,
// метка сборки, выпуск обновления, замок dist/, разбор .env. Всё на временных копиях; rsync и ssh — заглушки, сети нет.
// Настоящая сборка идёт в копии движка: engine/dist тесты не трогают.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { readFm } from './lib/frontmatter.mjs';
import { deployDirProblem, distLeaks, writeStamp, stampProblem, serverFilesProblem } from './lib/predeploy.mjs';
import { htmlProblems, markupProblems } from './lib/markup.mjs';
import { acquireLock, releaseLock } from './lib/lock.mjs';
import { isHidden } from './lib/import-keep.mjs';
import { scriptJson, unescapePost } from '../src/lib/text.mjs';
import { envEntries } from '../src/lib/workspace.mjs';
import { metrikaScript } from '../src/lib/scripts.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const engine = path.resolve(here, '..');
const demo = path.resolve(engine, '../examples/demo');

const temp = (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'safety-test-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  return dir;
};
const write = (file, text) => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, text); return file; };
const read = (file) => fs.readFileSync(file, 'utf8');
const env = (extra) => {
  const e = { ...process.env, ...extra };
  for (const k of ['DEPLOY_HOST', 'DEPLOY_DIR', 'DEPLOY_DIR_CONFIRM', 'DEPLOY_KEEP', 'MIN_WORDS']) if (!(k in extra)) delete e[k];
  return e;
};
const run = (file, args, extra) => spawnSync(process.execPath, [path.join(here, file), ...args], { env: env(extra), encoding: 'utf8', timeout: 60000 });
const demoCopy = (t) => {
  const ws = path.join(temp(t), 'ws');
  fs.cpSync(path.join(demo, 'content'), path.join(ws, 'content'), { recursive: true });
  const site = JSON.parse(read(path.join(demo, 'site.config.json')));
  write(path.join(ws, 'site.config.json'), JSON.stringify({ ...site, url: 'https://lomaster.invalid' }));
  return ws;
};
// копия движка с общими node_modules: сборка и выкладка в ней не задевают engine/dist
const engineCopy = (t) => {
  const copy = path.join(temp(t), 'engine');
  for (const d of ['scripts', 'src', 'astro.config.mjs', 'package.json']) fs.cpSync(path.join(engine, d), path.join(copy, d), { recursive: true });
  fs.symlinkSync(fs.realpathSync(path.join(engine, 'node_modules')), path.join(copy, 'node_modules'));
  return copy;
};
const runIn = (copy, args, ws) => spawnSync(process.execPath, args, { cwd: copy, env: env({ WORKSPACE: ws }), encoding: 'utf8', timeout: 120000 });
const build = (copy, ws) => runIn(copy, [path.join(copy, 'node_modules/astro/bin/astro.mjs'), 'build'], ws);
const demoPage = read(path.join(demo, 'content/explained/porog-nds-usn.md'));

test('приёмка видит всё, что сборка опубликует; нечитаемая шапка — ошибка', (t) => {
  const ws = demoCopy(t);
  const check = () => run('check-acceptance.mjs', ['--published'], { WORKSPACE: ws });
  assert.equal(run('acceptance.mjs', ['baseline'], { WORKSPACE: ws }).status, 0);
  assert.equal(check().status, 0);
  const extra = path.join(ws, 'content/explained/bez-priemki.md');
  const variants = {
    'пустая строка в начале': `\n${demoPage}`,
    'строка из пробелов в начале': `  \n${demoPage}`,
    'BOM в начале': `\uFEFF${demoPage}`,
    'пробел после первой ---': demoPage.replace('---\n', '--- \n'),
    'пробел после закрывающей ---': demoPage.replace('draft: false\n---\n', 'draft: false\n--- \n'),
    'CRLF': demoPage.replace(/\n/g, '\r\n'),
    'сломанный YAML': demoPage.replace('draft: false', 'draft: false\ndraft: false'),
    'без шапки': 'Текст без шапки\n',
    'draft словом': demoPage.replace('draft: false', 'draft: no'),
  };
  for (const [name, text] of Object.entries(variants)) {
    write(extra, text);
    assert.equal(check().status, 1, name);
  }
  write(extra, demoPage.replace('draft: false', 'draft: true'));
  assert.equal(check().status, 0, 'обычный черновик выкладке не мешает');
});

test('папка выкладки: только папка этого сайта или подтверждение', () => {
  const host = 'example.ru';
  for (const ok of ['www/example.ru', 'www/example.ru/', 'domains/example.ru/public_html', '/home/u1/www/example.ru', 'www/www.example.ru',
    '/www/example.ru', '/example.ru/public_html', 'example.ru/www', '/var/www/vhosts/example.ru/httpdocs']) assert.equal(deployDirProblem(ok, host), null, ok);
  for (const bad of ['', ' ', '.', '..', '/', '~', '~/www/example.ru', 'www', 'www/', 'www/..', 'www/../', './example.ru', '/var/www', 'www//example.ru',
    'www/other.ru', 'www/blog # сайт', 'www/x;rm', '"www/example.ru"']) assert.ok(deployDirProblem(bad, host), bad);
  assert.equal(deployDirProblem('sites/blog', host, 'sites/blog'), null);
  assert.ok(deployDirProblem('sites/blog', host, 'sites/other'));
  for (const bad of ['www', '.', 'www/..', '/var/www', '/home/u1', 'home/u1', '/home/u1/www', '/var/www/u1/data/www', '/home/u1/domains', 'public_html', 'httpdocs', '/public_html', '/home/public_html']) {
    assert.ok(deployDirProblem(bad, host, bad), `подтверждение не открывает ${bad}`);
    assert.doesNotMatch(deployDirProblem(bad, host), /DEPLOY_DIR_CONFIRM=/, bad);
  }
  // каталог сайта прямо в корне или в /home — только с подтверждением
  for (const dir of ['example.ru', 'example.ru/', '/example.ru', '/home/example.ru', '/home/www.example.ru', 'home/example.ru']) {
    assert.match(deployDirProblem(dir, host), /public_html.*DEPLOY_DIR_CONFIRM=/, dir);
    assert.equal(deployDirProblem(dir, host, dir), null, dir);
  }
  for (const dir of ['www/example.ru', '/www/example.ru', 'example.ru/public_html', '/example.ru/public_html', '/home/example.ru/public_html']) assert.equal(deployDirProblem(dir, host), null, dir);
  for (const short of ['public_html', 'httpdocs', '/public_html']) assert.match(deployDirProblem(short, host), /pwd.*DEPLOY_DIR_CONFIRM/, short);
  // рядом с public_html лежат служебные папки — без неё только с подтверждением
  for (const dir of ['domains/example.ru', '/var/www/vhosts/example.ru', '/home/u1/web/example.ru', '/home/u1/public_html']) {
    assert.match(deployDirProblem(dir, host), /DEPLOY_DIR_CONFIRM=/, dir);
    assert.equal(deployDirProblem(dir, host, dir), null, dir);
  }
});

test('deploy.sh не доходит до rsync при чужой папке, чужой или устаревшей сборке и секрете в dist', (t) => {
  const root = temp(t);
  const copy = path.join(root, 'engine');
  for (const d of ['scripts', 'src']) fs.cpSync(path.join(engine, d), path.join(copy, d), { recursive: true });
  fs.symlinkSync(fs.realpathSync(path.join(engine, 'node_modules')), path.join(copy, 'node_modules'));
  write(path.join(copy, 'scripts/post-deploy.mjs'), '// в тесте подачи в поисковики нет\n');
  const log = path.join(root, 'rsync.log');
  for (const name of ['rsync', 'ssh']) fs.chmodSync(write(path.join(root, 'bin', name), `#!/bin/sh\necho "$@" >> "${log}"\n`), 0o755);

  const ws = demoCopy(t);
  assert.equal(run('acceptance.mjs', ['baseline'], { WORKSPACE: ws }).status, 0);
  const dist = path.join(copy, 'dist');
  for (const p of ['', 'a', 'b', 'c', 'd']) write(path.join(dist, p, 'index.html'), '<main>страница</main>');
  const url = 'https://lomaster.invalid';
  const stamp = (workspace = ws) => writeStamp(copy, { workspace, url, dist });
  const deploy = (dotenv, extra = {}) => {
    write(path.join(ws, '.env'), dotenv);
    fs.rmSync(log, { force: true });
    const r = spawnSync('bash', [path.join(copy, 'scripts/deploy.sh')], {
      env: env({ WORKSPACE: ws, PATH: `${path.join(root, 'bin')}:${process.env.PATH}`, ...extra }), encoding: 'utf8', timeout: 60000,
    });
    return { code: r.status, out: r.stdout + r.stderr, sent: fs.existsSync(log) ? read(log) : '' };
  };
  const good = 'DEPLOY_HOST=lomaster.invalid\nDEPLOY_DIR=www/lomaster.invalid\n';
  const stopped = (r, why, name) => { assert.notEqual(r.code, 0, name); assert.equal(r.sent, '', name); assert.match(r.out, why, name); };

  stopped(deploy(good), /нет метки сборки/, 'без метки');
  stamp();
  let r = deploy(good);
  assert.equal(r.code, 0, r.out);
  assert.match(r.sent, /dist\/ lomaster\.invalid:www\/lomaster\.invalid\//);
  r = deploy('DEPLOY_HOST="lomaster.invalid"\r\nDEPLOY_DIR=\'www/lomaster.invalid\' # сайт\r\n');
  assert.equal(r.code, 0, r.out);
  assert.match(r.sent, /dist\/ lomaster\.invalid:www\/lomaster\.invalid\/\n/);

  for (const dir of ['.', '/', 'www', '~', '..', 'www/../', ' ']) stopped(deploy('DEPLOY_HOST=lomaster.invalid\n', { DEPLOY_DIR: dir }), /DEPLOY_DIR/, `папка «${dir}»`);

  const token = 'PODDELNY-TOKEN-1234567890';
  const secretEnv = `${good}YANDEX_WEBMASTER_TOKEN=${token}\n`;
  write(path.join(dist, 'old.txt'), `ключ ${token}`);
  stamp();
  r = deploy(secretEnv);
  stopped(r, /YANDEX_WEBMASTER_TOKEN.*/, 'секрет в dist');
  assert.doesNotMatch(r.out, new RegExp(token), 'значение не выводится');
  fs.rmSync(path.join(dist, 'old.txt'));

  stamp();
  fs.appendFileSync(path.join(ws, 'content/explained/porog-nds-usn.md'), '\n');
  stopped(deploy(good), /приёмка/, 'страница изменена после выпуска');
  write(path.join(ws, 'content/explained/porog-nds-usn.md'), demoPage);
  // черновик, попавший в сборку опубликованным и возвращённый в черновики
  write(path.join(ws, 'content/explained/tmp.md'), demoPage);
  stamp();
  write(path.join(ws, 'content/explained/tmp.md'), demoPage.replace('draft: false', 'draft: true'));
  stopped(deploy(good), /изменились после сборки/, 'устаревшая сборка');

  write(path.join(dist, 'a/index.html'), '<main><img src=x onerror="a()"></main>');
  stamp();
  stopped(deploy(good), /активная разметка/, 'разметка на странице');
  write(path.join(dist, 'a/index.html'), '<main>страница</main>');
  stamp();
  // CRLF, BOM, export и пробелы у «=» читаются так же
  r = deploy('\uFEFFexport DEPLOY_HOST = lomaster.invalid\r\nDEPLOY_DIR=  www/lomaster.invalid  # сайт\r\n');
  assert.equal(r.code, 0, r.out);
  // идущая сборка выкладку останавливает; после выкладки замок снят
  assert.equal(fs.existsSync(path.join(copy, '.dist.lock')), false);
  acquireLock(copy, 'сборка');
  stopped(deploy(good), /сейчас идёт сборка/, 'замок');
  assert.ok(fs.existsSync(path.join(copy, '.dist.lock')), 'чужой замок не снят');
  releaseLock(copy);

  stamp(demoCopy(t));
  stopped(deploy(good), /из другой рабочей папки/, 'чужая сборка');
  stamp();
  fs.appendFileSync(path.join(dist, 'a/index.html'), 'x');
  stopped(deploy(good), /dist\/ изменён/, 'dist правлен после сборки');
});

test('секреты и ссылки наружу в dist/', (t) => {
  const root = temp(t);
  const ws = path.join(root, 'ws'), dist = path.join(root, 'dist');
  write(path.join(ws, '.env'), 'INDEXNOW_KEY=openindexnowkey123\nBING_WEBMASTER_KEY="bing-secret-000111" # комментарий\n');
  write(path.join(ws, '.secrets/gsc.json'), JSON.stringify({ private_key: '-----BEGIN PRIVATE KEY-----\nabcdefabcdefabcdefabcdefabcdefabcdefabcdef\n-----END PRIVATE KEY-----\n', auth_uri: 'https://accounts.google.com/o/oauth2/auth' }));
  write(path.join(dist, 'index.html'), 'openindexnowkey123 и https://accounts.google.com/o/oauth2/auth');
  assert.deepEqual(distLeaks(dist, ws), []);
  write(path.join(dist, 'backup.txt'), 'k=bing-secret-000111');
  write(path.join(dist, '.env'), 'x');
  write(path.join(dist, 'part.txt'), 'abcdefabcdefabcdefabcdefabcdefabcdefabcdef');
  fs.copyFileSync(path.join(ws, '.secrets/gsc.json'), path.join(dist, 'copy.json'));
  fs.symlinkSync(path.join(ws, '.env'), path.join(dist, 'link'));
  const out = distLeaks(dist, ws).join('\n');
  for (const re of [/backup\.txt: значение — ключ BING_WEBMASTER_KEY/, /dist\/\.env: служебный/, /part\.txt: значение — файл/, /copy\.json: копия/, /copy\.json: приватный ключ/, /link: символическая ссылка/]) assert.match(out, re);
  assert.doesNotMatch(out, /bing-secret/);
});

const words = (n, tag) => Array.from({ length: n }, (_, i) => `${tag}${i % 7}`).join(' ');

test('повторный импорт из папки не снимает «не публиковать» и поля человека', (t) => {
  const root = temp(t);
  const ws = path.join(root, 'ws'), src = path.join(root, 'src');
  const imp = () => { const r = run('import-folder.mjs', [src], { WORKSPACE: ws, MIN_WORDS: '5' }); assert.equal(r.status, 0, r.stderr); };
  const material = (name) => path.join(ws, 'content/materials', `${name}.md`);
  write(path.join(src, 'a.md'), `\n---\ntitle: Alfa\nDraft: True\n---\n${words(20, 'слово')}\n`);
  write(path.join(src, 'b.md'), `---\ntitle: Beta\n---\n${words(20, 'слово')}\n`);
  imp();
  assert.equal(readFm(read(material('alfa'))).data.draft, true);
  write(material('beta'), read(material('beta')).replace(/^description: .*$/m, 'description: "Своё описание"')
    .replace('---\n', '---\nseoTitle: "Для поиска" # пометка\nkeywords:\n  - один\n  - два\ndraft: true\n'));
  write(path.join(src, 'b.md'), `---\ntitle: Beta\n---\n${words(25, 'правка')}\n`);
  imp();
  const { data, body } = readFm(read(material('beta')));
  assert.deepEqual([data.draft, data.seoTitle, data.keywords, data.description], [true, 'Для поиска', ['один', 'два'], 'Своё описание']);
  assert.match(body, /правка0/);
  // сломанную шапку материала импорт не перезаписывает
  write(material('beta'), '---\ntitle: [\n---\nмой текст\n');
  write(path.join(src, 'b.md'), `---\ntitle: Beta\n---\n${words(30, 'ещё')}\n`);
  imp();
  assert.match(read(material('beta')), /мой текст/);
});

test('пост Telegram: HTML, адреса и имена фото не становятся разметкой, чужой файл не копируется', (t) => {
  const root = temp(t);
  const ws = demoCopy(t), src = path.join(root, 'export');
  const secret = write(path.join(root, 'secret.env'), 'TOKEN=poddelny');
  fs.mkdirSync(path.join(src, 'photos'), { recursive: true });
  fs.symlinkSync(secret, path.join(src, 'photos/p.jpg'));
  write(path.join(src, 'photos/x)<img src=x onerror=n()>.jpg'), 'картинка');
  const entities = [
    { type: 'bold', text: 'Заголовок <script>t()</script>\n' },
    { type: 'plain', text: `${words(20, 'слово')}\n<script>p()</script> <img src=x onerror=a()>\n[x](javascript:b()) \\` },
    { type: 'code', text: '<img onerror=c()>' },
    { type: 'plain', text: '\n` ' },
    { type: 'code', text: '` <img onerror=d()> `' },
    { type: 'plain', text: '\n> [y](\njavascript:e())\n~~~\n' },
    { type: 'pre', language: 'js`\n<b>', text: '```\n<script>f()</script>\n~~~' },
    { type: 'plain', text: '\n<iframe src=//evil></iframe>\n' },
    { type: 'text_link', text: 'a', href: 'mailto:(`' }, { type: 'plain', text: ' ' }, { type: 'code', text: '<script>g()</script>' }, { type: 'plain', text: '\n' },
    { type: 'text_link', text: 'b', href: 'https://a.invalid/(\\`' }, { type: 'plain', text: ' ' }, { type: 'code', text: '<img src=x onerror=h()>' },
  ];
  const post = (extra = '') => write(path.join(src, 'result.json'), JSON.stringify({ id: 1, messages: [
    { id: 5, type: 'message', date: '2026-01-02T10:00:00', date_unixtime: '1', photo: 'photos/p.jpg', text_entities: [...entities, { type: 'plain', text: extra }] },
    { id: 6, type: 'message', date: '2026-01-03T10:00:00', date_unixtime: '2', photo: 'photos/x)<img src=x onerror=n()>.jpg', text: `Второй пост\n${words(20, 'слово')}` },
  ] }));
  const imp = () => { const r = run('import-telegram.mjs', [src], { WORKSPACE: ws, MIN_WORDS: '5' }); assert.equal(r.status, 0, r.stderr); };
  post(); imp();
  const dir = path.join(ws, 'content/materials');
  const [file, second] = fs.readdirSync(dir).filter((f) => !/^(nds-na-usn-2026|patent-limity)\.md$/.test(f)).map((f) => path.join(dir, f)).sort((x, y) => read(x).match(/^date: .*$/m)[0].localeCompare(read(y).match(/^date: .*$/m)[0]));
  const { data } = readFm(read(file));
  assert.doesNotMatch(data.description, /&lt;|&#/);
  assert.match(read(second), /!\[\]\(\/materials\/[a-z0-9-]+\/photo-6-1\.jpg\)/);
  assert.deepEqual(fs.readdirSync(path.join(ws, 'public/materials')).map((d) => fs.readdirSync(path.join(ws, 'public/materials', d))), [['photo-6-1.jpg']], 'ссылка на чужой файл не скопирована');
  // настоящая сборка: на странице ничего исполняемого, в llms-full.txt — обычный текст
  const cfg = JSON.parse(read(path.join(ws, 'site.config.json')));
  write(path.join(ws, 'site.config.json'), JSON.stringify({ ...cfg, indexing: true }));
  fs.copyFileSync(path.join(demo, 'author.md'), path.join(ws, 'author.md'));
  const copy = engineCopy(t);
  const built = build(copy, ws);
  assert.equal(built.status, 0, built.stdout + built.stderr);
  const page = read(path.join(copy, 'dist/posts', path.basename(file, '.md'), 'index.html'));
  assert.match(page, /&#x3C;script>p\(\)|&lt;script&gt;p\(\)/);
  const checked = runIn(copy, ['scripts/predeploy.mjs', 'dist'], ws);
  assert.equal(checked.status, 0, checked.stdout);
  const full = read(path.join(copy, 'dist/llms-full.txt'));
  assert.match(full, /<script>p\(\)/);
  assert.doesNotMatch(full.replace(/`[^`]*`/g, ''), /&lt;|&#(96|92|40|58|126);/);

  write(file, read(file).replace('---\n', '---\ndraft: true\nseoTitle: "Для поиска"\n'));
  post(`\n${words(5, 'новое')}`); imp();
  const again = readFm(read(file)).data;
  assert.deepEqual([again.draft, again.seoTitle], [true, 'Для поиска']);
});

test('JSON-LD: текст из данных не закрывает блок', () => {
  const value = { headline: 'Налоги </script><script>x()</script> & \u2028\u2029' };
  const out = scriptJson(value);
  assert.doesNotMatch(out, /[<>&\u2028\u2029]/);
  assert.deepEqual(JSON.parse(out), value);
});

test('publish не записывает черновик поверх опубликованной страницы', (t) => {
  const ws = demoCopy(t);
  const live = path.join(ws, 'content/explained/porog-nds-usn.md');
  const update = path.join(ws, 'content/explained/_pending/porog-nds-usn.md');
  for (const line of ['draft: True', 'draft: true # пока', 'draft: "true"', 'Draft: true', '']) {
    write(update, demoPage.replace('draft: false', line));
    const r = run('publish.mjs', ['porog-nds-usn'], { WORKSPACE: ws });
    assert.equal(r.status, 1, line);
    assert.match(r.stderr, /осталась бы черновиком/, line);
    assert.equal(read(live), demoPage, line);
    assert.ok(fs.existsSync(update), line);
  }
});

test('отметка «отклонён» читается в любом написании', (t) => {
  const ws = demoCopy(t);
  for (const line of ['rejected: True', 'rejected: true # слабая', 'rejected: "true"', 'rejected: yes', 'Rejected: true', 'rejected : true']) {
    write(path.join(ws, 'content/explained/otkaz.md'), demoPage.replace('draft: false', `draft: true\n${line}`));
    const r = run('publish.mjs', ['otkaz'], { WORKSPACE: ws });
    assert.match(r.stdout, /нечего публиковать/, line);
    assert.equal(run('acceptance.mjs', ['record', 'otkaz', '--stage', 'edit', '--by', 'x'], { WORKSPACE: ws }).status, 1, line);
  }
});

test('.env: один разбор при CRLF, BOM, export, пробелах и кавычках; ключи находятся', (t) => {
  const text = '\uFEFFexport A_TOKEN = "value-a-123456" # пометка\r\nB_KEY=value-b-123456  # ещё\rC_SECRET=\'value c 123456\'\r\nMY-KEY="value-d-123456\r\n';
  assert.deepEqual(envEntries(text), [['A_TOKEN', 'value-a-123456'], ['B_KEY', 'value-b-123456'], ['C_SECRET', 'value c 123456'], ['MY-KEY', 'value-d-123456']]);
  const root = temp(t);
  const ws = path.join(root, 'ws'), dist = path.join(root, 'dist');
  write(path.join(ws, '.env'), text);
  write(path.join(dist, 'a.txt'), 'value-a-123456 value-b-123456 value c 123456 value-d-123456');
  assert.equal(distLeaks(dist, ws).length, 4);
});

test('секреты: имена файлов проверяются, открытые значения не считаются, ссылка на папку не роняет', (t) => {
  const root = temp(t);
  const ws = path.join(root, 'ws'), dist = path.join(root, 'dist');
  write(path.join(ws, 'site.config.json'), JSON.stringify({ url: 'https://lomaster.invalid', metrikaId: 123456789, yandexVerification: 'abcdef0123456789' }));
  write(path.join(ws, '.env'), 'METRIKA_ID=12345678\nAUTHOR=Роман Берман\nDEPLOY_USER=deployuser\nSITE_PASS_URL=https://lomaster.invalid/\nMY_KEY=abcdef0123456789\nBING_WEBMASTER_KEY=bing-secret-000111\n');
  write(path.join(ws, '.secrets/sa.json'), JSON.stringify({ token_uri: 'https://oauth2.googleapis.invalid/token', secret_url: 'https://open.invalid/address' }));
  write(path.join(root, 'folder/note.txt'), 'x');
  fs.symlinkSync(path.join(root, 'folder'), path.join(ws, '.secrets/link'));
  write(path.join(dist, 'index.html'), '12345678 Роман Берман deployuser https://lomaster.invalid/ abcdef0123456789 https://oauth2.googleapis.invalid/token https://open.invalid/address');
  assert.deepEqual(distLeaks(dist, ws), []);
  write(path.join(dist, 'bing-secret-000111/a.txt'), 'x');
  const out = distLeaks(dist, ws).join('\n');
  assert.match(out, /значение в имени — ключ BING_WEBMASTER_KEY/);
  assert.doesNotMatch(out, /bing-secret/);
});

test('повторный импорт: draft решает материал, расхождения — в консоль; другие отметки — черновик', (t) => {
  for (const data of [{ published: false }, { publish: 'no' }, { status: 'draft' }, { private: true }, { Черновик: 'да' }]) assert.ok(isHidden(data), JSON.stringify(data));
  for (const data of [{ published: '2026-01-01' }, { published: true }, { status: 'done' }, { private: false }, { draft: 'нет' }]) assert.ok(!isHidden(data), JSON.stringify(data));
  const root = temp(t);
  const ws = path.join(root, 'ws'), src = path.join(root, 'src');
  const material = path.join(ws, 'content/materials/alfa.md');
  const source = (mark, tag) => write(path.join(src, 'a.md'), `---\ntitle: Alfa\n${mark}---\n${words(20, tag)}\n`);
  const imp = () => { const r = run('import-folder.mjs', [src], { WORKSPACE: ws, MIN_WORDS: '5' }); assert.equal(r.status, 0, r.stderr); return r.stdout; };
  const draft = () => readFm(read(material)).data.draft;
  source('draft: true\n', 'один');
  assert.match(imp(), /Скрыто на сайте \(draft: true\): 1; .* расходится: 0/);
  for (const [n, publish] of [(text) => text.replace('draft: true', 'draft: false'), (text) => text.replace(/^draft: true\n/m, '')].entries()) {
    write(material, publish(read(material).replace(/^draft: (true|false)$/m, 'draft: true')));
    source('draft: true\n', `правка${n}`);
    assert.match(imp(), /Скрыто на сайте \(draft: true\): 0; .* расходится: 1/);
    assert.notEqual(draft(), true, 'опубликованное не снимается');
  }
  // автор снял отметку в исходнике, а материал скрыт человеком
  write(material, read(material).replace('---\n', '---\ndraft: true\n'));
  source('', 'без-отметки');
  assert.match(imp(), /Скрыто на сайте \(draft: true\): 1; .* расходится: 1/);
  assert.equal(draft(), true);
  // отметка появилась в исходнике впервые, в материале draft не задан
  write(material, read(material).replace(/^draft: true\n/m, ''));
  source('status: draft\n', 'впервые');
  imp();
  assert.equal(draft(), true);
});

test('готовый HTML: активная разметка находится, примеры кода и скрипты движка проходят', () => {
  const bad = ['<script>a()</script>', '<img title=">" src=x onerror=a()>', '<img/onerror=a()>', '<a href="&#106;avascript:a()">', '<a href="&#x6a;avascript&colon;a()">',
    '<a href=" java\tscript:a()">', '<a href="data:text/html,x">', '<meta http-equiv="refresh" content="0">', '<base href="//x.invalid">', '<iframe src="https://x.invalid"></iframe>',
    '<form></form>', '<button formaction="javascript:a()">', '<object data=x>', '<embed src=x>', '<svg><style><img src=x onerror=a()></style></svg>',
    '<style><!--</style><img src=x onerror=a()>-->', '<!-- <a title=" --><img src=x onerror=a()>', '<svg><set attributeName="href" to="javascript:a()"/></svg>',
    '<script type="application/ld+json"><!--<script></script>', '<script src="https://x.invalid/a.js"></script>'];
  for (const html of bad) assert.ok(htmlProblems(html).length, html);
  const fine = ['<p><code>&lt;script&gt; &lt;a onclick=a()&gt;</code></p>', '<pre><code>&#x3C;iframe></code></pre>', '<meta content="</script><img onerror=a()>">',
    '<title>&lt;script&gt;</title>', '<!-- комментарий -->', '<a href="https://x.invalid">a</a><a href="mailto:a@x.invalid">b</a><a href="tel:+70000000000">c</a><a href="/a:b">d</a><a href="#e">e</a>',
    '<script type="application/ld+json">{"a":"\\u003c/script"}</script>'];
  for (const html of fine) assert.deepEqual(htmlProblems(html), [], html);
  const engineScript = metrikaScript(12345, 'lomaster.invalid');
  assert.deepEqual(htmlProblems(`<script>${engineScript}</script>`, { engine: new Set([engineScript]) }), []);
  assert.ok(htmlProblems(`<script>${engineScript};a()</script>`, { engine: new Set([engineScript]) }).length);
});

test('сборка: </script> в заголовке не выходит из данных, метка записана, разметка из материала останавливает, вставка автора разрешается', (t) => {
  const ws = demoCopy(t);
  fs.copyFileSync(path.join(demo, 'author.md'), path.join(ws, 'author.md'));
  const cfg = JSON.parse(read(path.join(ws, 'site.config.json')));
  write(path.join(ws, 'site.config.json'), JSON.stringify({ ...cfg, metrikaId: 12345, indexing: true }));
  const material = (body) => write(path.join(ws, 'content/materials/nalog.md'),
    `---\ntitle: "Налог </script><script>x()</script>"\ndate: 2026-01-02\ndescription: "Описание </script><script>x()</script>"\n---\n\n${body}\n`);
  const copy = engineCopy(t);
  const check = () => runIn(copy, ['scripts/predeploy.mjs', 'dist'], ws);
  material('Пример: `<script>`, `<form action=x>`, `<a onclick=a>`.\n\n```html\n<iframe src=x></iframe>\n```');
  let r = build(copy, ws);
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.ok(fs.existsSync(path.join(copy, '.dist-stamp.json')), 'метка записана');
  assert.equal(stampProblem(copy, { workspace: ws, url: cfg.url, dist: path.join(copy, 'dist') }), null);
  assert.equal(fs.existsSync(path.join(copy, '.dist.lock')), false, 'замок снят');
  const html = read(path.join(copy, 'dist/posts/nalog/index.html'));
  assert.deepEqual(htmlProblems(html, { engine: new Set([metrikaScript(12345, 'lomaster.invalid')]) }), [], 'данные не закрывают JSON-LD');
  assert.match(html, /mc\.yandex\.ru\/metrika/);
  r = check();
  assert.equal(r.status, 0, r.stdout);

  const video = '<iframe src="https://video.invalid/embed/1" allowfullscreen></iframe>';
  material(`Текст\n\n${video}\n\n[ссылка](javascript:a())`);
  assert.equal(build(copy, ws).status, 0);
  r = check();
  assert.equal(r.status, 1);
  assert.match(r.stdout, /dist\/posts\/nalog\/index\.html: <iframe>/);
  assert.match(r.stdout, /адрес «javascript:» в href/);
  material(`Текст\n\n${video}`);
  write(path.join(ws, 'lint.json'), JSON.stringify({ allowedMarkup: ['<iframe src="https://video.invalid/embed/1" allowfullscreen>'] }));
  assert.equal(build(copy, ws).status, 0);
  r = check();
  assert.equal(r.status, 0, r.stdout);

  // идущая выкладка сборку останавливает
  acquireLock(copy, 'выкладка');
  r = build(copy, ws);
  assert.notEqual(r.status, 0);
  assert.match(r.stdout + r.stderr, /сейчас идёт выкладка/);
  releaseLock(copy);
});

test('файл в public/ поверх страницы — ошибка сборки', (t) => {
  const ws = demoCopy(t);
  fs.copyFileSync(path.join(demo, 'author.md'), path.join(ws, 'author.md'));
  const copy = engineCopy(t);
  for (const file of ['explained/porog-nds-usn/index.html', 'explained/obhod/index.html', 'index.html', '404.html', 'robots.txt', 'posts/patent-limity/index.html']) {
    fs.rmSync(path.join(ws, 'public'), { recursive: true, force: true });
    write(path.join(ws, 'public', file), 'x');
    const r = build(copy, ws);
    assert.notEqual(r.status, 0, file);
    assert.match(r.stdout + r.stderr, /поверх страниц/, file);
    assert.equal(fs.existsSync(path.join(copy, '.dist-stamp.json')), false, file);
  }
  fs.rmSync(path.join(ws, 'public'), { recursive: true, force: true });
  for (const file of ['google123.html', 'materials/a/photo.jpg']) write(path.join(ws, 'public', file), 'x');
  assert.equal(build(copy, ws).status, 0);
});

test('служебные ._ файлы выкладке не мешают; пустое rejected объясняется; сущности поста — текстом', (t) => {
  const ws = demoCopy(t);
  assert.equal(run('acceptance.mjs', ['baseline'], { WORKSPACE: ws }).status, 0);
  write(path.join(ws, 'content/explained/._porog-nds-usn.md'), '\u0000\u0005\u0016\u0007');
  write(path.join(ws, 'content/explained/.DS_Store'), 'x');
  assert.equal(run('check-acceptance.mjs', ['--published'], { WORKSPACE: ws }).status, 0);
  write(path.join(ws, 'content/explained/otkaz.md'), demoPage.replace('draft: false', 'draft: true\nrejected:'));
  assert.match(run('publish.mjs', ['otkaz'], { WORKSPACE: ws }).stdout, /otkaz: снят прорабом — в шапке есть rejected[\s\S]*нечего публиковать/);
  assert.equal(unescapePost('&lt;a &#96; `&lt;` ]&#40;'), '<a ` `&lt;` ](');
});

const stops = (html, opts) => assert.ok(htmlProblems(html, opts).length, html.slice(0, 200));
const passes = (html, opts) => assert.deepEqual(htmlProblems(html, opts), [], html.slice(0, 200));

test('<meta http-equiv>: только refresh и set-cookie; файлы подтверждения прав проходят', () => {
  for (const equiv of ['refresh', ' REFRESH ', 'Set-Cookie', 'set-&#99;ookie']) stops(`<meta http-equiv="${equiv}" content="x">`);
  passes('<meta http-equiv="content-language" content="ru">');
  const template = read(path.join(here, 'webmaster.mjs')).match(/body: `(<html>.*<\/html>\\n)`/)[1];
  passes(template.replaceAll('\\n', '\n').replaceAll('${uin}', 'abc123'));
  passes('google-site-verification: google123abc.html');
});

test('картинка строкой data: — растровая в <img src> проходит, прочее нет; длинное значение обрезается', (t) => {
  for (const type of ['png', 'jpeg', 'gif', 'webp', 'avif']) passes(`<img src="data:image/${type};base64,iVBORw0KGgo=">`);
  for (const html of ['<img src="data:image/svg+xml;base64,PHN2Zz4=">', '<img src="data:text/html,x">', '<a href="data:image/png;base64,iVBO">x</a>', '<img srcset="data:image/png;base64,iVBO 1x">']) stops(html);
  const root = temp(t);
  write(path.join(root, 'dist/a/index.html'), `<img src="data:image/bmp;base64,${'A'.repeat(100000)}">`);
  const [message] = markupProblems(path.join(root, 'dist'), root, {});
  assert.match(message, /^dist\/a\/index\.html: адрес «data:» в src: .*…/);
  assert.match(message, /показано не целиком/);
  assert.ok(message.length < 300, String(message.length));
});

test('разбор страницы: теги не прячутся за <style>, <title>, комментариями и svg', () => {
  const code = "document.documentElement.setAttribute('x',1)";
  const img = `<img src=x onerror="${code}">`;
  for (const html of [
    `<style><!--</style><svg><title>${img}</title></svg><!-- -->`,
    `<style><!--</style><svg><style>${img}</style></svg><!-- -->`,
    `<textarea><!--</textarea><svg><desc><p></p></desc><title>${img}</title></svg><!-- -->`,
    `<xmp><!--</xmp><math><style>${img}</style></math><!-- -->`,
    `<xmp><![CDATA[</xmp><svg><style>${img}</style></svg>]]>`,
    `<xmp><a x="</xmp><svg><title>${img.replace(/"/g, '')}</title></svg><b y=">`,
    `<style><!--</style><svg><title><script>${code}</script></title></svg><!-- -->`,
    '<!-- без конца', '<style><!--</style>', '<svg><style><![CDATA[a{}]]></style></svg>', '<plaintext>',
  ]) stops(`<!doctype html><html><head><title>т</title></head><body>${html}</body></html>`);
  passes('<title>а &lt; б</title><style>.a>b{content:"<"}@media (width<=600px){a{}}</style><svg><title>значок</title><style>.a{}</style><path d="M0 0"/></svg><textarea>1 < 2</textarea><p>a < b <!-- <b> --></p>');
});

test('списки адресов проверяются по одному; анимация не меняет адрес ссылки', () => {
  for (const html of [
    '<svg><a><animate attributeName="href" values="https://ok.invalid/;javascript:a();0"/></a></svg>',
    '<svg><a><animate attributeName="x" values="0; javascript:a()"/></a></svg>',
    '<svg><a><set attributeName="xlink:href" to="https://x.invalid"/></a></svg>',
    '<svg><a><animate attributeName="HREF" dur="1s"/></a></svg>',
    '<img srcset="https://x.invalid/a.png 1x, javascript:a() 2x">',
    '<a href="/" ping="/stat javascript:a()">x</a>',
    '<applet archive="a.jar,javascript:a()">',
  ]) stops(html);
  passes('<img srcset="/a,b:c.png 1x, /d.png 2x"><a href="/" ping="https://x.invalid/a /b">x</a><svg><animate attributeName="opacity" values="0;1;0"/></svg>');
});

test('мессенджеры разрешены только в адресе ссылки', () => {
  for (const s of ['tg://resolve?domain=a', 'whatsapp://send?text=a', 'viber://chat?number=1', 'sms:+70000000000', 'skype:a?chat']) {
    passes(`<a class="cta" href="${s}">x</a>`);
    for (const html of [`<img src="${s}">`, `<button formaction="${s}">x</button>`, `<form action="${s}">`, `<link href="${s}">`]) stops(html);
  }
});

test('lint.json: ошибка объясняется по-русски с именем файла; запись с закрывающим тегом подходит', (t) => {
  const root = temp(t);
  const ws = path.join(root, 'ws'), dist = path.join(root, 'dist');
  const tag = '<iframe src="https://video.invalid/embed/1" title="a>b">';
  write(path.join(dist, 'index.html'), `<p>${tag}</iframe></p>`);
  for (const text of ['{"allowedMarkup": [],}', 'null', '[]', '{"allowedMarkup": "x"}', '{"bannedWords": [1]}']) {
    write(path.join(ws, 'lint.json'), text);
    assert.throws(() => markupProblems(dist, ws, {}), (e) => /[а-я]/.test(e.message) && e.message.includes('lint.json'), text);
    for (const script of ['lint-drafts.mjs']) {
      const r = run(script, [], { WORKSPACE: demoCopyWith(t, text) });
      assert.equal(r.status, 1, text);
      assert.match(r.stderr, /lint\.json/, text);
      assert.doesNotMatch(r.stderr, /\n\s+at /, text);
    }
  }
  write(path.join(ws, 'lint.json'), `\uFEFF${JSON.stringify({ allowedMarkup: [`${tag}</iframe>`] })}`);
  assert.deepEqual(markupProblems(dist, ws, {}), []);
});
const demoCopyWith = (t, lint) => { const ws = demoCopy(t); write(path.join(ws, 'lint.json'), lint); return ws; };

test('замок: сообщение говорит, кто держит и как снять; старый замок снимается; из многих берёт один', async (t) => {
  const dir = temp(t);
  const file = path.join(dir, '.dist.lock');
  acquireLock(dir, 'сборка', process.pid);
  assert.throws(() => acquireLock(dir, 'выкладка', process.ppid), (e) => e.message.includes(`процесс ${process.pid}, замок взят`) && e.message.includes(`удалите файл ${file}`));
  write(file, `${process.pid}\nсборка\n${new Date(Date.now() - 3 * 3600e3).toISOString()}\n`);
  acquireLock(dir, 'выкладка', process.ppid);
  assert.match(read(file), /выкладка/);
  releaseLock(dir, process.pid);
  assert.ok(fs.existsSync(file), 'чужой замок не снимается');
  const lock = JSON.stringify(path.join(here, 'lib/lock.mjs'));
  const code = `const { acquireLock } = await import(${lock}); try { acquireLock(process.argv[1], 'сборка'); console.log('взял'); setTimeout(() => {}, 1500); } catch { console.log('занято'); }`;
  for (let round = 0; round < 5; round++) {
    write(file, '999999999\nсборка\n');
    const out = await Promise.all(Array.from({ length: 6 }, () => new Promise((done) => {
      let text = '';
      const child = spawn(process.execPath, ['--input-type=module', '-e', code, dir]);
      child.stdout.on('data', (d) => { text += d; });
      child.on('close', () => done(text.trim()));
    })));
    assert.equal(out.filter((x) => x === 'взял').length, 1, out.join(' '));
  }
});

test('серверные файлы в public/ останавливают сборку; запись в lint.json разрешает', (t) => {
  const ws = demoCopy(t);
  fs.copyFileSync(path.join(demo, 'author.md'), path.join(ws, 'author.md'));
  const files = ['index.php', 'explained/a/index.SHTML', 'cgi/run.cgi'];
  for (const file of files) write(path.join(ws, 'public', file), 'x');
  const message = serverFilesProblem(path.join(ws, 'public'));
  for (const file of files) assert.ok(message.includes(`public/${file}`), file);
  const copy = engineCopy(t);
  let r = build(copy, ws);
  assert.notEqual(r.status, 0);
  assert.match(r.stdout + r.stderr, /серверные файлы/);
  assert.equal(fs.existsSync(path.join(copy, '.dist-stamp.json')), false);
  write(path.join(ws, 'lint.json'), JSON.stringify({ allowedFiles: files.map((f) => `public/${f}`) }));
  r = build(copy, ws);
  assert.equal(r.status, 0, r.stdout + r.stderr);
  const check = () => runIn(copy, ['scripts/predeploy.mjs', 'dist'], ws);
  assert.equal(check().status, 0, check().stdout);
  fs.rmSync(path.join(ws, 'lint.json'));
  assert.match(check().stdout, /серверные файлы/);
});

test('.svg и .xhtml в dist/: скрипты и обработчики находятся, обычная картинка проходит', (t) => {
  const root = temp(t);
  const dist = path.join(root, 'dist');
  const svg = (body) => `<?xml version="1.0"?><!DOCTYPE svg><svg xmlns="http://www.w3.org/2000/svg">${body}</svg>`;
  const check = () => markupProblems(dist, root, {});
  write(path.join(dist, 'ok.svg'), svg('<style><![CDATA[.a{}]]></style><title>т</title><image href="data:image/png;base64,iVBO"/><a href="https://x.invalid"><foreignObject><form/></foreignObject></a>'));
  assert.deepEqual(check(), []);
  for (const [name, body] of [['a.svg', svg('<script>a()</script>')], ['b.SVG', svg('<rect onload="a()"/>')], ['c.svg', svg('<x:script xmlns:x="http://www.w3.org/1999/xhtml">a()</x:script>')],
    ['d.svg', svg('<style><img onerror="a()"/></style>')], ['e.svg', svg('<a href="javascript:a()"/>')], ['f.svg', `<!DOCTYPE svg [<!ENTITY e "<script>a()</script>">]>${svg('&e;')}`],
    ['g.xhtml', '<html xmlns="http://www.w3.org/1999/xhtml"><body><h:script xmlns:h="http://www.w3.org/1999/xhtml">a()</h:script></body></html>']]) {
    const file = write(path.join(dist, name), body);
    assert.ok(check().some((x) => x.startsWith(`dist/${name}:`)), name);
    fs.rmSync(file);
  }
});
