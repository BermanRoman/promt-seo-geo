// Общий разбор frontmatter для скриптов — тем же кодом, что у сборки Astro: пустые строки и BOM в начале,
// пробелы после «---», YAML core. Что сборка считает опубликованной страницей, то видят и приёмка, и импорт.
import { parseFrontmatter } from 'astro/markdown';

// файл материала или разбора; «._имя.md» — служебный файл macOS на флешке и сетевом диске
export const isMd = (f) => f.endsWith('.md') && !f.startsWith('._');

// { data, body, matter (текст шапки) } — data: null, если шапки нет или она не разбирается (тогда ещё error)
export function readFm(src) {
  let r;
  try { r = parseFrontmatter(src, { frontmatter: 'remove' }); } catch (e) { return { data: null, body: src, matter: '', error: e.message.split('\n')[0] }; }
  return r.rawFrontmatter ? { data: r.frontmatter, body: r.content, matter: r.rawFrontmatter } : { data: null, body: src, matter: '' };
}
// снят прорабом: любое значение rejected, кроме false (в том числе «Rejected», «"true"», «yes»)
export const isRejected = (data) => Object.entries(data ?? {}).some(([k, v]) => k.toLowerCase() === 'rejected' && v !== false);

// Ниже — упрощённые поля для lint и og-images. Значение — JSON (строка в кавычках, число, true, ["a", "b"]) или как есть: `kind: topic` и `kind: "topic"` — одно и то же.
export const fmOf = (src) => src.match(/^---\n([\s\S]*?)\n---\n/)?.[1] ?? '';
export const val = (fm, key) => {
  const m = fm.match(new RegExp(`^${key}:[ \\t]*(.*?)\\s*$`, 'm'));
  if (!m || m[1] === '') return undefined;
  try { return JSON.parse(m[1]); } catch { return m[1].replace(/^(['"])(.*)\1$/, '$2'); }
};
// список строк: и `materials: ["a", "b"]`, и YAML-список с дефисами на следующих строках
export const list = (fm, key) => {
  const v = val(fm, key);
  if (Array.isArray(v)) return v.map(String);
  const block = fm.match(new RegExp(`^${key}:\\s*\\n((?:\\s+-\\s+.*\\n?)+)`, 'm'));
  return block ? [...block[1].matchAll(/^\s+-\s+(.*?)\s*$/gm)].map((m) => m[1].replace(/^(['"])(.*)\1$/, '$2')) : [];
};
// то, что скриптам нужно знать о разборе или теме; умолчания — как в схеме src/content.config.ts
export const explainerMeta = (src) => {
  const fm = fmOf(src);
  const data = readFm(src).data ?? { material: val(fm, 'material') };
  return {
    fm,
    title: data.title == null ? '' : String(data.title),
    kind: data.kind ?? 'event',
    material: data.material == null ? '' : String(data.material),
    materials: Array.isArray(data.materials) ? data.materials.map(String) : [],
    draft: data.draft !== false,
    rejected: isRejected(data),
  };
};
