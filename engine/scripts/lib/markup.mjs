// Активная разметка в готовом HTML: посторонние <script>, встраиваемые теги, переадресация через <meta>, обработчики
// событий и адреса со схемой не из списка. Конструкции, которые разные разборщики читают по-разному («<» внутри
// <style>, <title> и подобных, CDATA, незакрытый комментарий), тоже останавливают: тогда все теги на странице видны
// одним проходом. Осознанное исключение автора — дословный фрагмент в workspace/lint.json → allowedMarkup.
import fs from 'node:fs';
import path from 'node:path';
import { PRINT_SCRIPT, metrikaScript } from '../../src/lib/scripts.mjs';
import { readLint } from './lint-config.mjs';

const BANNED_TAGS = new Set(['iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'base', 'plaintext']);
const URL_ATTRS = new Set(['href', 'src', 'action', 'formaction', 'xlink:href', 'data', 'poster', 'background']);
const LIST_ATTRS = new Set(['srcset', 'imagesrcset', 'ping', 'archive', 'attributionsrc']);
const ANIMATION_ATTRS = new Set(['values', 'to', 'from', 'by']);
const RAW_TEXT = new Set(['style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript']);
const WEB_SCHEMES = ['http', 'https', 'mailto', 'tel'];
const MESSENGERS = ['tg', 'whatsapp', 'viber', 'sms', 'skype'];
const CODE_SCHEMES = ['javascript', 'vbscript', 'data'];
const RASTER = /^data:image\/(png|jpeg|gif|webp|avif);base64,/i;
const NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", colon: ':', Tab: '\t', NewLine: '\n' };

const decode = (v) => v.replace(/&#(?:x([0-9a-f]+)|(\d+));?|&([A-Za-z]+);/gi, (m, hex, dec, name) => {
  if (name) return NAMED[name] ?? m;
  const code = parseInt(hex ?? dec, hex ? 16 : 10);
  return code <= 0x10ffff ? String.fromCodePoint(code) : m;
});
// так адрес читает браузер: без табов и переносов внутри и без пробелов и управляющих знаков в начале
const address = (v) => v.replace(/[\t\n\r]/g, '').replace(/^[\u0000- ]+/, '');
const scheme = (v) => address(v).match(/^([a-z][a-z0-9+.-]*):/i)?.[1].toLowerCase();
// адреса из srcset: запятая внутри самого адреса его не делит
const srcsetUrls = (v) => {
  const out = [];
  let rest = v;
  while ((rest = rest.replace(/^[\s,]+/, ''))) {
    const url = rest.match(/^\S+/)[0];
    rest = rest.slice(url.length);
    out.push(url.replace(/,+$/, ''));
    if (!url.endsWith(',')) rest = rest.replace(/^[^,]*/, '');
  }
  return out;
};
const listItems = (name, v) => (name.endsWith('srcset') ? srcsetUrls(v) : v.split(name === 'archive' ? /[\s,]+/ : /\s+/).filter(Boolean));

const at = (re, s, i) => { re.lastIndex = i; return re.exec(s)?.[0] ?? ''; };
const endOfText = (html, name, from) => {
  const re = new RegExp(`</${name}(?=[\\t\\n\\f\\r />])`, 'ig');
  re.lastIndex = from;
  return re.exec(html)?.index ?? html.length;
};

// открывающие теги и сомнительные конструкции; xml — файлы .svg и .xhtml, где <style> и подобные не «сырой текст»
function scan(html, xml) {
  const tags = [], doubts = [];
  const doubt = (start, why, fragment) => doubts.push({ start, why, fragment });
  let i = 0;
  while ((i = html.indexOf('<', i)) !== -1) {
    if (html.startsWith('<!--', i)) {
      const re = xml ? /-->/g : /-->|--!>/g;
      re.lastIndex = i + (xml ? 4 : 2);
      if (re.exec(html)) i = re.lastIndex;
      else { doubt(i, 'незакрытый комментарий', html.slice(i)); i = html.length; }
      continue;
    }
    if (html.startsWith('<![CDATA[', i)) {
      const end = html.indexOf(']]>', i);
      if (!xml || end < 0) doubt(i, 'CDATA', html.slice(i, end < 0 ? html.length : end + 3));
      i = end < 0 ? html.length : end + 3;
      continue;
    }
    if (xml && html.startsWith('<?', i)) { const end = html.indexOf('?>', i); i = end < 0 ? html.length : end + 2; continue; }
    const closing = html[i + 1] === '/';
    const from = i + (closing ? 2 : 1);
    if (!/[a-z]/i.test(html[from] ?? '')) {
      if (closing || html[i + 1] === '!' || html[i + 1] === '?') { const end = html.indexOf('>', i); i = end < 0 ? html.length : end + 1; } else i++;
      continue;
    }
    const name = at(/[^\t\n\f\r />]*/y, html, from);
    let j = from + name.length;
    const attrs = [];
    for (;;) {
      j += at(/[\t\n\f\r /]*/y, html, j).length;
      if (j >= html.length || html[j] === '>') break;
      const attr = at(/[^\t\n\f\r />][^\t\n\f\r />=]*/y, html, j);
      j += attr.length;
      j += at(/[\t\n\f\r ]*/y, html, j).length;
      let value = '';
      if (html[j] === '=') {
        j++;
        j += at(/[\t\n\f\r ]*/y, html, j).length;
        const quote = html[j];
        if (quote === '"' || quote === "'") {
          const end = html.indexOf(quote, j + 1);
          value = html.slice(j + 1, end < 0 ? html.length : end);
          j = end < 0 ? html.length : end + 1;
        } else { value = at(/[^\t\n\f\r >]*/y, html, j); j += value.length; }
      }
      attrs.push([attr.toLowerCase(), value]);
    }
    const end = Math.min(j + 1, html.length);
    if (!closing) {
      const tag = { name: name.toLowerCase(), attrs, start: i, fragment: html.slice(i, end), text: '' };
      tags.push(tag);
      // в xml содержимое <script> читается как разметка — оно и разбирается дальше
      if (!xml && (tag.name === 'script' || RAW_TEXT.has(tag.name))) {
        const stop = endOfText(html, tag.name, end);
        const close = html.indexOf('>', stop);
        const whole = html.slice(i, close < 0 ? html.length : close + 1);
        if (tag.name === 'script') {
          tag.text = html.slice(end, stop);
          tag.fragment = whole;
        } else if (/<[a-z!/?]/i.test(html.slice(end, stop))) doubt(i, `«<» внутри <${tag.name}>`, whole);
        i = stop;
        continue;
      }
    }
    i = end;
  }
  // в svg и xhtml правила из DOCTYPE могут добавить на страницу то, чего нет в тегах
  if (xml) for (const m of html.matchAll(/<!ATTLIST|<!ENTITY[^"'>]*(["'])(?:(?!\1)[\s\S])*?(?:<|&#|script:)/gi)) doubt(m.index, 'правило в DOCTYPE', m[0]);
  return { tags, doubts };
}

// kind: 'page' — страница сайта; 'svg' — картинка: важны только скрипты, обработчики событий и адреса с кодом
function problemsOf(tag, engine, kind) {
  const why = [];
  const local = kind === 'svg' || tag.name.includes(':') ? tag.name.split(':').pop() : tag.name;
  if (local === 'script') {
    const [first] = tag.attrs;
    const jsonld = tag.attrs.length === 1 && first[0] === 'type' && first[1] === 'application/ld+json' && !tag.text.includes('<');
    if (kind === 'svg' || (!jsonld && !(tag.attrs.length === 0 && engine.has(tag.text)))) why.push('посторонний <script>');
  }
  if (kind === 'page' && BANNED_TAGS.has(local)) why.push(`<${local}>`);
  for (const [name, raw] of tag.attrs) {
    const value = decode(raw);
    if (kind === 'page' && local === 'meta' && name === 'http-equiv') {
      const equiv = value.replace(/\s/g, '').toLowerCase();
      if (equiv === 'refresh' || equiv === 'set-cookie') why.push(`<meta http-equiv="${equiv}">`);
    }
    if (/^on./.test(name)) why.push(`обработчик ${name}`);
    if ((local === 'animate' || local === 'set') && name === 'attributename' && /(^|:)href$/i.test(value.trim())) why.push('анимация меняет адрес ссылки');
    const bad = new Set();
    if (URL_ATTRS.has(name)) {
      const s = scheme(value);
      const link = (name === 'href' || name === 'xlink:href') && (local === 'a' || local === 'area');
      if (kind === 'svg') { if (CODE_SCHEMES.includes(s) && !RASTER.test(address(value))) bad.add(s); }
      else if (s && !WEB_SCHEMES.includes(s) && !(link && MESSENGERS.includes(s)) && !(local === 'img' && name === 'src' && RASTER.test(address(value)))) bad.add(s);
    } else if (LIST_ATTRS.has(name)) {
      for (const s of listItems(name, value).map(scheme)) if (s && !WEB_SCHEMES.includes(s)) bad.add(s);
    } else if (ANIMATION_ATTRS.has(name)) {
      for (const s of value.split(';').map(scheme)) if (CODE_SCHEMES.includes(s)) bad.add(s);
    }
    for (const s of bad) why.push(`адрес «${s}:» в ${name}`);
  }
  return why;
}

// длинные значения (картинка строкой) в сообщении обрезаются
const shown = (fragment) => {
  let out = fragment.replace(/"[^"]{121,}"|'[^']{121,}'|[^\s"'<>]{121,}/g, (m) => `${m.slice(0, 120)}…${/^["']/.test(m) ? m[0] : ''}`);
  if (out.length > 500) out = `${out.slice(0, 500)}…`;
  return out === fragment ? out : `${out} (показано не целиком — полный фрагмент в файле)`;
};

export function htmlProblems(html, { engine = new Set(), allowed = new Set(), xml = false, kind = 'page' } = {}) {
  const { tags, doubts } = scan(html, xml);
  const out = [];
  for (const tag of tags) {
    const why = allowed.has(tag.fragment) ? [] : problemsOf(tag, engine, kind);
    if (why.length) out.push(`${why.join(', ')}: ${shown(tag.fragment)}`);
  }
  for (const d of doubts) if (!allowed.has(d.fragment)) out.push(`${d.why}: ${shown(d.fragment)}`);
  return out;
}

// запись «<iframe …></iframe>» сравнивается и по открывающему тегу
function allowedMarkup(workspace) {
  const out = new Set();
  for (const entry of readLint(workspace).allowedMarkup) {
    out.add(entry);
    const opening = entry.trim().match(/^(<(?!script[\s>])([a-z][\w-]*)(?:[^>"']|"[^"]*"|'[^']*')*>)(?:[^<]*<\/\2\s*>)?$/i)?.[1];
    if (opening) out.add(opening);
  }
  return out;
}

export function markupProblems(dist, workspace, site) {
  const engine = new Set([PRINT_SCRIPT, ...(site.metrikaId ? [metrikaScript(site.metrikaId, site.host)] : [])]);
  const allowed = allowedMarkup(workspace);
  const out = [];
  const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      const p = path.join(dir, e.name);
      if (e.isDirectory()) walk(p);
      else if (/\.(html?|xht(ml)?|svg)$/i.test(e.name)) {
        const opts = { engine, allowed, xml: /\.(xht(ml)?|svg)$/i.test(e.name), kind: /\.svg$/i.test(e.name) ? 'svg' : 'page' };
        for (const x of htmlProblems(fs.readFileSync(p, 'utf8'), opts)) out.push(`dist/${path.relative(dist, p)}: ${x}`);
      }
    }
  };
  walk(dist);
  return out;
}
