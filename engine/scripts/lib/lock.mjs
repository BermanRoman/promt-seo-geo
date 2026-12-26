// Замок на engine/dist: пока идёт сборка или «проверки → rsync», второй процесс dist/ не трогает.
// В файле — pid владельца, что он делает и когда взял. Замок умершего процесса или старше двух часов снимается сам.
import fs from 'node:fs';
import path from 'node:path';

const STALE_MS = 2 * 60 * 60 * 1000;
const lockFile = (engine) => path.join(engine, '.dist.lock');
const holder = (file) => {
  try {
    const [pid, what, taken] = fs.readFileSync(file, 'utf8').split('\n');
    return { pid: Number(pid), what, at: Date.parse(taken) || fs.statSync(file).mtimeMs };
  } catch { return null; }
};
const alive = (pid) => {
  if (!Number.isInteger(pid) || pid <= 0) return false;
  try { process.kill(pid, 0); return true; } catch (e) { return e.code === 'EPERM'; }
};
const sleep = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);

// «прочитал — решил — записал» делает один процесс за раз: иначе два процесса снимут один старый замок и займут оба
function exclusively(file, action) {
  const guard = `${file}.guard`;
  for (let attempt = 0; attempt < 200; attempt++) {
    try { fs.writeFileSync(guard, `${process.pid}\n`, { flag: 'wx' }); } catch (e) {
      if (e.code !== 'EEXIST') throw e;
      try { if (Date.now() - fs.statSync(guard).mtimeMs > 60000) fs.rmSync(guard, { force: true }); } catch { /* уже снят */ }
      sleep(10);
      continue;
    }
    try { return action(); } finally { fs.rmSync(guard, { force: true }); }
  }
  throw new Error(`не удалось занять замок — повторите. Если ни сборка, ни выкладка не идут, удалите файл ${guard}`);
}

export function acquireLock(engine, what, pid = process.pid) {
  const file = lockFile(engine);
  exclusively(file, () => {
    const h = holder(file);
    if (h?.pid === pid) return;
    if (h && alive(h.pid) && Date.now() - h.at < STALE_MS) {
      throw new Error(`сейчас идёт ${h.what} этого движка (процесс ${h.pid}, замок взят ${new Date(h.at).toLocaleString('ru-RU')}) — дождитесь конца и повторите. Если ни сборка, ни выкладка не идут, удалите файл ${file}`);
    }
    fs.rmSync(file, { force: true });
    fs.writeFileSync(file, `${pid}\n${what}\n${new Date().toISOString()}\n`, { flag: 'wx' });
  });
}
export function releaseLock(engine, pid = process.pid) {
  if (holder(lockFile(engine))?.pid === pid) fs.rmSync(lockFile(engine), { force: true });
}
