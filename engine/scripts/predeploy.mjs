// Проверки для deploy.sh; код 1 — не заливать.
//   node scripts/predeploy.mjs env <имя>                              — значение из workspace/.env (тем же разбором, что и везде)
//   node scripts/predeploy.mjs lock <pid>                             — занять dist/ на время выкладки
//   node scripts/predeploy.mjs unlock <pid>                           — снять свой замок
//   node scripts/predeploy.mjs target <хост> <папка> [подтверждение]  — куда заливаем
//   node scripts/predeploy.mjs dist                                   — что заливаем: метка сборки, секреты, серверные файлы, активная разметка
import path from 'node:path';
import { loadSite, readEnv, ENGINE, WS } from '../src/lib/workspace.mjs';
import { deployDirProblem, stampProblem, distLeaks, serverFilesProblem } from './lib/predeploy.mjs';
import { markupProblems } from './lib/markup.mjs';
import { acquireLock, releaseLock } from './lib/lock.mjs';
import { readLint } from './lib/lint-config.mjs';

const stop = (msg) => { console.log(`${msg}\nзаливка остановлена`); process.exit(1); };
const [cmd, host = '', dir = '', confirm = ''] = process.argv.slice(2);

if (cmd === 'env') {
  process.stdout.write(readEnv()[host] ?? '');
} else if (cmd === 'lock') {
  try { acquireLock(ENGINE, 'выкладка', Number(host)); } catch (e) { stop(e.message); }
} else if (cmd === 'unlock') {
  releaseLock(ENGINE, Number(host));
} else if (cmd === 'target') {
  if (!/^[A-Za-z0-9_][A-Za-z0-9._@-]*$/.test(host)) stop('DEPLOY_HOST: алиас из ~/.ssh/config или user@host, без пробелов и кавычек');
  const problem = deployDirProblem(dir, loadSite().host, confirm);
  if (problem) stop(`DEPLOY_DIR «${dir}»: ${problem}`);
} else if (cmd === 'dist') {
  const site = loadSite();
  const dist = path.join(ENGINE, 'dist');
  const problem = stampProblem(ENGINE, { workspace: WS, url: site.url, dist });
  if (problem) stop(`${problem} — соберите заново: npm run build`);
  const leaks = distLeaks(dist, WS);
  if (leaks.length) stop(`в dist/ есть то, чего на сайте быть не должно:\n${leaks.join('\n')}`);
  let server, markup;
  try {
    server = serverFilesProblem(dist, readLint(WS).allowedFiles);
    markup = markupProblems(dist, WS, site);
  } catch (e) { stop(e.message); }
  if (server) stop(server);
  if (markup.length) stop(`на страницах есть активная разметка:\n${markup.join('\n')}\nЕсли вы вставили это сами и так нужно — добавьте фрагмент дословно в workspace/lint.json → allowedMarkup.`);
} else stop('predeploy.mjs env | lock | unlock | target | dist');
