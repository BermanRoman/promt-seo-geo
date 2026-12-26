// Повторный импорт не стирает того, что человек задал в материале.
import fs from 'node:fs';
import { parseDocument } from 'yaml';
import { readFm } from './frontmatter.mjs';

// отметка «не публиковать» в шапке исходного файла: draft, «черновик» или private с любым значением, кроме отрицательного;
// published / publish: false; status: draft
export const isHidden = (data) => Object.entries(data ?? {}).some(([k, v]) => {
  const key = k.toLowerCase();
  const value = String(v ?? '').replace(/\s+#.*$/, '').trim();
  if (['draft', 'черновик', 'private'].includes(key)) return !/^(false|no|нет|0)?$/i.test(value);
  if (key === 'published' || key === 'publish') return /^(false|no|нет|0)$/i.test(value);
  return key === 'status' && /^(draft|черновик)$/i.test(value);
});

// скрыт ли материал и расходится ли это с отметкой исходника
export const draftState = (content, srcDraft = false) => {
  const hidden = readFm(content).data?.draft === true;
  return { hidden, differs: hidden !== srcDraft };
};

// существующий материал + новая сборка из источника → { content } или { error }.
// Из файла остаются поля, которых импорт в этот раз не пишет (draft, seoTitle, keywords, source и прочие),
// и description, если его меняли руками (prev.description — то, что записал импорт).
// draft решает материал: заданный в нём, а также снятая человеком строка. Отметка исходника действует при первом
// импорте и тогда, когда она появилась в исходнике впервые (prev.srcDraft === false), а в материале draft не задан.
export function keepHuman(file, rendered, prev, explicitDescription = false, srcDraft = false) {
  if (!fs.existsSync(file)) return { content: rendered };
  const old = readFm(fs.readFileSync(file, 'utf8'));
  const broken = { error: `шапка материала ${file} не читается — файл не перезаписан, исправьте её и повторите импорт` };
  if (!old.data) return broken;
  const fromSource = old.data.draft === undefined && (!prev || prev.srcDraft === false);
  const base = srcDraft && !fromSource ? rendered.replace(/^draft: true\n/m, '') : rendered;
  const fresh = readFm(base).data;
  const manual = old.data.description !== undefined
    && (prev?.description === undefined ? !explicitDescription : old.data.description !== prev.description);
  const source = old.matter.replace(/\r\n?/g, '\n');
  const blocks = (parseDocument(source).contents?.items ?? [])
    .filter(({ key }) => !(key.value in fresh) || (key.value === 'description' && manual))
    .map(({ key, value }) => source.slice(key.range[0], (value ?? key).range[2]).trimEnd());
  let content = manual ? base.replace(/^description: .*\n/m, '') : base;
  if (blocks.length) content = content.replace('\n---\n\n', () => `\n${blocks.join('\n')}\n---\n\n`);
  const check = readFm(content);
  if (!check.data || (old.data.draft === true && check.data.draft !== true)) return broken;
  return { content };
}
