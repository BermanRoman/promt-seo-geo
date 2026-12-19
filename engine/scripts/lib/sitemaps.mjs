// Какую карту сайта отправлять в Bing и Яндекс: сами карты с адресами (sitemap-0.xml, sitemap-1.xml…), а не оглавление sitemap-index.xml.
import fs from 'node:fs';
import path from 'node:path';

// адреса <loc> из оглавления sitemap
export function sitemapLocs(xml = '') {
  return [...String(xml).matchAll(/<loc>\s*([^<\s]+)\s*<\/loc>/g)].map((m) => m[1]);
}

// что отправлять: каждая карта с адресами (из оглавления и из файлов sitemap-N.xml в dist/); оглавление — только если карт не нашлось
export function sitemapTargets({ files = [], indexXml = '', siteUrl }) {
  const base = siteUrl.endsWith('/') ? siteUrl : `${siteUrl}/`;
  const nested = new Set(sitemapLocs(indexXml).filter((u) => u.startsWith(base) && /\.xml$/.test(u) && !u.endsWith('sitemap-index.xml')));
  for (const f of files) if (/^sitemap-\d+\.xml$/.test(f)) nested.add(`${base}${f}`);
  const num = (u) => +(/sitemap-(\d+)\.xml/.exec(u)?.[1] ?? 1e9);
  if (!nested.size) return [`${base}sitemap-index.xml`];
  return [...nested].sort((a, b) => num(a) - num(b) || a.localeCompare(b));
}

// карты из собранного сайта
export function distSitemaps(dist, siteUrl) {
  const index = path.join(dist, 'sitemap-index.xml');
  return sitemapTargets({ files: fs.existsSync(dist) ? fs.readdirSync(dist) : [], indexXml: fs.existsSync(index) ? fs.readFileSync(index, 'utf8') : '', siteUrl });
}
