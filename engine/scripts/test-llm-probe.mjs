import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { aggregate, classify, isProbeLine, PROBE_BROWSER, PROBE_NAMES } from './llm-visits.mjs';

const php = (f) => fs.readFileSync(new URL(`../../collector/lib/${f}`, import.meta.url), 'utf8');
const line = (request, ua) => `203.0.113.5 - - [01/Jan/2027:03:15:00 +0300] "${request}" 200 100 "-" "${ua}"`;
const gpt = 'Mozilla/5.0 (compatible; GPTBot/1.0)';

test('строки ночной пробы сборщика не считаются заходами, всё прочее считается', () => {
  for (const request of ['GET /?collector-probe=1 HTTP/1.1', 'GET /robots.txt?collector-probe=1 HTTP/2.0']) {
    assert.equal(isProbeLine(line(request, gpt)), true);
    assert.equal(isProbeLine(line(request, PROBE_BROWSER)), true);
  }
  const other = [
    line('POST /?collector-probe=1 HTTP/1.1', gpt), line('GET /?collector-probe=1&x HTTP/1.1', gpt), line('GET /?collector-probe=11 HTTP/1.1', gpt),
    line('GET /a/?collector-probe=1 HTTP/1.1', gpt), line('GET /?collector-probe=1 HTTP/1.1', 'Mozilla/5.0 (compatible; meta-externalagent/1.1)'),
    line('GET /?collector-probe=1 HTTP/1.1', 'Mozilla/5.0 Safari/605'),
  ];
  for (const l of other) assert.equal(isProbeLine(l), false, l);
  const rows = aggregate([line('GET /?collector-probe=1 HTTP/1.1', gpt), ...other]);
  // обычный браузер без реферера чата разбор не считает вовсе
  assert.equal(rows.reduce((n, r) => n + r.requests, 0), other.length - 1);
});

test('подписи и браузер пробы те же, что в сборщике', () => {
  const probe = php('probe.php');
  const names = (src) => [...src.matchAll(/'([^']+)'/g)].map((m) => m[1]);
  const skip = names(/const PROBE_SKIP = \[(.*?)\];/.exec(probe)[1]);
  const search = names(/const PROBE_SEARCH = \[(.*?)\];/.exec(probe)[1]);
  const table = /const AGENTS = \[([\s\S]*?)\n\];/.exec(php('logs.php'))[1];
  const agents = [...table.matchAll(/\['([^']+)', '[^']*', '([a-z]+)'\]/g)]
    .filter(([, sig, type]) => (['user', 'search', 'train'].includes(type) && !skip.includes(sig)) || search.includes(sig)).map((m) => m[1]);
  assert.deepEqual([...PROBE_NAMES].sort(), agents.sort());
  assert.equal(PROBE_BROWSER, /const PROBE_BROWSER = '([^']+)';/.exec(probe)[1]);
});

test('полные строки подписей из таблицы сборщика узнаются, простой вид тоже', () => {
  const table = Object.entries(JSON.parse(php('user-agents.json'))).filter(([name]) => !name.startsWith('_'));
  const probed = table.filter(([name]) => PROBE_NAMES.includes(name));
  assert.equal(probed.length, 11);
  // у разбора ноутбука свой список ботов, короче таблицы сборщика: все опрашиваемые из него узнаются своим именем
  for (const [name, ua] of probed) if (name !== 'DuckAssistBot') assert.equal(classify(ua)?.bot, name, ua);
  for (const [name, ua] of probed) {
    for (const u of [ua, `Mozilla/5.0 (compatible; ${name}/1.0)`, `Mozilla/5.0 (compatible; ${name}/9.9)`]) assert.equal(isProbeLine(line('GET /?collector-probe=1 HTTP/1.1', u)), true, u);
    assert.equal(isProbeLine(line('GET / HTTP/1.1', ua)), false, ua);
  }
});
