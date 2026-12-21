// Ключ шифрования дашборда из пароля: PBKDF2-SHA-256, 600 000 шагов.
// Пароль — DASHBOARD_PASSWORD в workspace/.env; в workspace/.secrets/collector-dashboard.json пишутся только соль и выведенный ключ.
// Запуск: node tools/make-dashboard-key.mjs   (после смены пароля; затем bash deploy.sh --secrets)
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
const here = path.dirname(fileURLToPath(import.meta.url));
const ws = process.env.WORKSPACE ? path.resolve(process.env.WORKSPACE) : path.resolve(here, '../../workspace');
const envFile = path.join(ws, '.env');
const env = fs.existsSync(envFile) ? fs.readFileSync(envFile, 'utf8') : '';
const pass = (env.match(/^DASHBOARD_PASSWORD=(.*)$/m) || [])[1]?.trim().replace(/^["']|["']$/g, '');
if (!pass) { console.error('✗ нет DASHBOARD_PASSWORD в workspace/.env'); process.exit(1); }
// пароль сравнивается без регистра, пробелов и знаков: так его проще вводить с телефона
const norm = (s) => s.normalize('NFC').toLowerCase().replace(/ё/g, 'е').replace(/[^\p{L}\p{N}]+/gu, '');
if (norm(pass).length < 12) { console.error('✗ пароль дашборда короче 12 букв и цифр'); process.exit(1); }
const iter = 600000, salt = crypto.randomBytes(16);
const key = crypto.pbkdf2Sync(norm(pass), salt, iter, 32, 'sha256');
const file = path.join(ws, '.secrets/collector-dashboard.json');
fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 });
fs.writeFileSync(file, JSON.stringify({ salt: salt.toString('base64'), key: key.toString('base64'), iter }) + '\n', { mode: 0o600 });
console.log('ключ дашборда записан в workspace/.secrets/collector-dashboard.json');
