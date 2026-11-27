// Starts the TencentDB Agent Memory gateway for Calimax AI, configured from ../.env.
//   npm start        (or double-click start-memory.bat)
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const envFile = join(here, '..', '.env');
const cfg = {};
if (existsSync(envFile)) {
  for (const line of readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const m = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/);
    if (m) cfg[m[1]] = m[2].replace(/^["']|["']$/g, '');
  }
}
const pick = (k, d = '') => process.env[k] || cfg[k] || d;

const server = join(here, 'node_modules', '@tencentdb-agent-memory', 'memory-tencentdb', 'src', 'gateway', 'server.ts');
if (!existsSync(server)) {
  console.error('The gateway is not installed yet. Run:  npm install --omit=dev');
  process.exit(1);
}
const url = new URL(pick('TDAI_MEMORY_URL', 'http://127.0.0.1:8420'));
const dataDir = join(here, 'data');
mkdirSync(dataDir, { recursive: true });

// The gateway uses an LLM (OpenAI-compatible API) to distil memories: point it at Gemini.
const key = pick('TDAI_LLM_API_KEY', pick('GEMINI_API_KEY'));
const env = {
  ...process.env,
  TDAI_DATA_DIR: dataDir,
  TDAI_GATEWAY_HOST: '127.0.0.1',            // local only
  TDAI_GATEWAY_PORT: url.port || '8420',
  TDAI_LLM_BASE_URL: pick('TDAI_LLM_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai/'),
  TDAI_LLM_MODEL: pick('TDAI_LLM_MODEL', pick('GEMINI_MODEL', 'gemini-3-flash-preview')),
  TDAI_LLM_API_KEY: key,
};
if (pick('TDAI_GATEWAY_API_KEY')) env.TDAI_GATEWAY_API_KEY = pick('TDAI_GATEWAY_API_KEY');
if (!key) console.warn('No GEMINI_API_KEY in .env: conversations are stored and searchable, but memories are not distilled until a key is set.');

const child = spawn(process.execPath, ['--import', 'tsx', server], { cwd: here, env, stdio: 'inherit' });
child.on('exit', (code) => process.exit(code ?? 0));
for (const s of ['SIGINT', 'SIGTERM']) process.on(s, () => child.kill(s));
