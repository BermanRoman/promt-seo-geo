// Общие правки текста для OG-картинок и выгрузок для нейросетей.

// Короткие предлоги и союзы (одна-две буквы) не висят в конце строки: после них неразрывный пробел.
export const glue = (t) => t.replace(/(?<=^|[\s(«])([а-яёА-ЯЁ]{1,2})\s(?=\S)/g, '$1 ');
// без разметки Markdown — для description, llms.txt и подсчёта слов
export const plain = (md) => md.replace(/!\[[^\]]*\]\([^)]*\)/g, '').replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
  .replace(/[*_`>#]/g, '').replace(/\s+/g, ' ').trim();

// JSON для <script>: «<», «>», «&» и разделители строк — только экранами, чтобы текст из данных не закрыл блок
export const scriptJson = (value) => JSON.stringify(value).replace(/[<>&\u2028\u2029]/g, (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`);

// знаки из поста Telegram, записанные в материале сущностями, чтобы не стать разметкой (scripts/import-telegram.mjs)
export const POST_ENTITIES = { '&lt;': '<', '&#96;': '`', '&#92;': '\\', '&#40;': '(', '&#58;': ':', '&#126;': '~' };
// обратно в обычный текст — вне кода
export const unescapePost = (md) => md.replace(/(`+)[\s\S]*?\1|&(?:lt|#96|#92|#40|#58|#126);/g, (m, code) => (code ? m : POST_ENTITIES[m]));
