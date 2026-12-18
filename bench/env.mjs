// env.mjs — load .env before anything reads process.env.
//
// Windows PowerShell has no `export`, so every run needed the key pasted into
// the shell. That is exactly how a key ends up in a transcript. A .env file
// keeps it in one gitignored place instead.
//
// Deliberately not a dependency: two dozen lines beat a package here.

import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

export function loadEnv(file = resolve(HERE, '.env')) {
  if (!existsSync(file)) return {};
  const out = {};
  for (const raw of readFileSync(file, 'utf8').split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || line.startsWith('#')) continue;
    const eq = line.indexOf('=');
    if (eq === -1) continue;
    const k = line.slice(0, eq).trim();
    let v = line.slice(eq + 1).trim();
    // strip matching quotes, but not the ones inside a value
    if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
      v = v.slice(1, -1);
    }
    // Real environment wins: an exported var must not be shadowed by the file.
    if (process.env[k] === undefined) process.env[k] = v;
    out[k] = v;
  }
  return out;
}

export function requireKey(name) {
  if (!process.env[name]) {
    console.error(
      `\n${name} no esta definida.\n\n` +
      `Copia .env.example a .env y completalo:\n` +
      `    copy .env.example .env\n\n` +
      `.env esta en .gitignore. No lo commitees.\n`,
    );
    process.exit(2);
  }
  return process.env[name];
}