// workspace/lint.json — свои списки и исключения автора. Ошибка в файле объясняется по-русски, с его именем.
import fs from 'node:fs';
import path from 'node:path';

const LISTS = ['bannedDomains', 'bannedWords', 'allowedMarkup', 'allowedFiles'];

export function readLint(workspace) {
  const file = path.join(workspace, 'lint.json');
  let data = {};
  if (fs.existsSync(file)) {
    let text = fs.readFileSync(file, 'utf8');
    if (text.charCodeAt(0) === 0xfeff) text = text.slice(1);
    try { data = JSON.parse(text); } catch (e) {
      const line = e.message.match(/line (\d+)/)?.[1];
      throw new Error(`не читается ${file}${line ? ` (строка ${line})` : ''}: это не JSON — проверьте запятые, кавычки и скобки`);
    }
    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error(`${file}: нужен объект вида { "bannedWords": [] }`);
  }
  const out = {};
  for (const key of LISTS) {
    out[key] = data[key] ?? [];
    if (!Array.isArray(out[key]) || out[key].some((x) => typeof x !== 'string')) throw new Error(`${file}: ${key} — список строк в квадратных скобках`);
  }
  return out;
}
