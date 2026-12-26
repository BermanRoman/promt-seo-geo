import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadSite, ws, ENGINE } from './src/lib/workspace.mjs';
import { dropStamp, writeStamp, inputsHash, publicOverPages, serverFilesProblem } from './scripts/lib/predeploy.mjs';
import { readLint } from './scripts/lib/lint-config.mjs';
import { acquireLock, releaseLock } from './scripts/lib/lock.mjs';
import { readFm, isMd } from './scripts/lib/frontmatter.mjs';

const site = loadSite();

// Даты для sitemap (lastmod): материал — дата правки или публикации, разбор и тема — тоже; рубрика и списки —
// по самому свежему, что в них есть.
const lastmod = {};
// frontmatter — тем же разбором, что у скриптов (scripts/lib/frontmatter.mjs)
const day = (v) => (v instanceof Date ? v.toISOString() : String(v ?? '')).match(/^\d{4}-\d{2}-\d{2}/)?.[0];
const readDir = (dir, fn) => fs.existsSync(dir) && fs.readdirSync(dir).filter(isMd)
  .forEach((f) => {
    const { data, error } = readFm(fs.readFileSync(path.join(dir, f), 'utf8'));
    if (error) throw new Error(`${f}: невалидный YAML во frontmatter (${error})`);
    fn(f.replace(/\.md$/, ''), data ?? {});
  });
readDir(ws('content/materials'), (slug, data) => {
  if (data.draft === true) return;
  const d = day(data.updated) || day(data.date);
  if (d) lastmod[`${site.url}/${site.materials.path}/${slug}/`] = d;
});
readDir(ws('content/explained'), (slug, data) => {
  if (data.draft !== false) return;
  const d = day(data.updated) || day(data.published);
  if (!d) return;
  lastmod[`${site.url}/${data.kind === 'topic' ? 'topics' : 'explained'}/${slug}/`] = d;
  // страница рубрики обновляется вместе с самым свежим своим разбором или темой
  const rubric = typeof data.rubric === 'string' && /^[a-z0-9-]+$/.test(data.rubric) ? data.rubric : '';
  const ru = rubric && `${site.url}/rubrics/${rubric}/`;
  if (ru && !(lastmod[ru] > d)) lastmod[ru] = d;
});
const latest = (part) => Object.entries(lastmod).filter(([u]) => u.includes(part)).map(([, d]) => d).sort().pop();
lastmod[`${site.url}/`] = latest(`/${site.materials.path}/`);
lastmod[`${site.url}/explained/`] = latest('/explained/');
lastmod[`${site.url}/topics/`] = latest('/topics/');
lastmod[`${site.url}/rubrics/`] = latest('/rubrics/');
if (site.author.updated) lastmod[`${site.url}/author/`] = site.author.updated;

// оформление: своя дизайн-система пользователя (workspace/design/theme.css) или нейтральная тема движка
const userTheme = ws('design/theme.css');
const theme = fs.existsSync(userTheme) ? userTheme : path.join(ENGINE, 'src/styles/default-theme.css');

// метка сборки (engine/.dist-stamp.json): из какой рабочей папки и каких файлов собран dist/ — её проверяет deploy.sh.
// Отпечаток исходников берётся до сборки; прерванная сборка метки не оставляет. На время сборки dist/ занят (lib/lock.mjs).
let inputs;
const distStamp = {
  name: 'dist-stamp',
  hooks: {
    'astro:config:setup': ({ command }) => {
      if (command !== 'build') return;
      acquireLock(ENGINE, 'сборка');
      process.on('exit', () => releaseLock(ENGINE));
      dropStamp(ENGINE);
      inputs = inputsHash(ws());
    },
    'astro:build:done': ({ dir, pages, assets }) => {
      const dist = fileURLToPath(dir);
      const outputs = [
        ...pages.map(({ pathname }) => (/^404\/?$/.test(pathname) ? '404.html' : `${pathname}${pathname && !pathname.endsWith('/') ? '/' : ''}index.html`)),
        ...[...assets.values()].flat().map((u) => path.relative(dist, fileURLToPath(u)).split(path.sep).join('/')),
      ];
      const over = publicOverPages(ws('public'), outputs, ['explained', 'topics', 'preview', 'rubrics', 'author', site.materials.path]);
      if (over.length) throw new Error(`файлы в workspace/public/ легли бы поверх страниц сайта: ${over.join(', ')} — переименуйте или уберите их`);
      const server = serverFilesProblem(ws('public'), readLint(ws()).allowedFiles);
      if (server) throw new Error(server);
      writeStamp(ENGINE, { workspace: ws(), url: site.url, dist, inputs });
      releaseLock(ENGINE);
    },
  },
};

export default defineConfig({
  site: site.url,
  trailingSlash: 'always',
  publicDir: ws('public'),
  // стили (~10 КБ) встраиваются в страницу: без лишнего запроса, который задерживает первую отрисовку
  build: { format: 'directory', inlineStylesheets: 'always' },
  vite: {
    resolve: { alias: { '@theme': theme } },
    server: { fs: { allow: [ENGINE, ws()] } },
  },
  integrations: [sitemap({
    // черновики, 404 и пустые списки (они закрыты noindex) в sitemap не попадают
    filter: (page) => !page.includes('/preview/') && !page.endsWith('/404/') && (!(page.endsWith('/explained/') || page.endsWith('/topics/')) || !!lastmod[page]),
    serialize: (item) => (lastmod[item.url] ? { ...item, lastmod: new Date(lastmod[item.url]).toISOString() } : item),
  }), distStamp],
});
