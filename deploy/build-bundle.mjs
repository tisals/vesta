#!/usr/bin/env node
// deploy/build-bundle.mjs
//
// Arma el bundle de despliegue de la microapp Vesta (la app de asistencia
// BRP) para un hosting con PHP (Apache) donde la app vive DESACOPLADA: su
// propio document root en el subdominio, sin nada de WordPress.
//
// Que produce (un zip listo para subir):
//
//   vesta-cloud/
//     DEPLOY.md                 <- el runbook (subida, permisos, checks)
//     env.production.example    <- plantilla del .env
//     public_html/              <- el DOCUMENT ROOT del subdominio
//       index.php               <- front controller (router de la app)
//       .htaccess               <- reglas de front controller + SW sin cache
//       index.html  css/ js/ pwa/
//     app/                      <- UN NIVEL POR ENCIMA del document root
//       src/                    <- el codigo de la app
//       vendor/                 <- dependencias de produccion (--no-dev)
//       env.production.example  <- la plantilla del .env
//       secrets/README.md       <- donde van las credenciales de Google
//       storage/logs/  storage/cache/
//
// Uso:
//
//   node deploy/build-bundle.mjs [--out <dir>] [--no-zip]
//
//   --out <dir>     destino (default: deploy/dist)
//   --no-zip        no arma el zip (solo deja el arbol sin vendor)
//
// TODO el armado pesado (composer install + zip) ocurre DENTRO de un
// container: el montaje de Windows sobre el daemon (gRPC-FUSE) no aguanta las
// 67k archivos pequenos de `vendor/`. Al host solo sale el zip.

import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const DEPLOY_DIR = path.dirname(fileURLToPath(import.meta.url));
const BACKEND = path.resolve(DEPLOY_DIR, '..', 'backend');
const TOOLS = path.join(DEPLOY_DIR, 'tools');

const args = process.argv.slice(2);
const opt = (name) => {
  const i = args.indexOf(name);
  return i >= 0 ? args[i + 1] : undefined;
};
const OUT = path.resolve(opt('--out') ?? path.join(DEPLOY_DIR, 'dist'));
const INPUT = path.join(OUT, 'input');
const NO_ZIP = args.includes('--no-zip');
const COMPOSER_IMAGE = 'composer:2';

function fail(msg) {
  console.error(`\nError: ${msg}`);
  process.exit(1);
}

function run(cmd, argv, opts = {}) {
  const res = spawnSync(cmd, argv, { encoding: 'utf8', ...opts });
  if (res.error) fail(`${cmd} no se pudo ejecutar: ${res.error.message}`);
  if (res.status !== 0) {
    const detail = (res.stderr || res.stdout || '').trim();
    fail(`${cmd} ${argv.join(' ')} fallo (exit ${res.status})\n${detail}`);
  }
  return (res.stdout || '').trim();
}

function copyDir(from, to) {
  if (!fs.existsSync(from)) fail(`no existe: ${from}`);
  fs.cpSync(from, to, { recursive: true });
}

function copyFile(from, to) {
  if (!fs.existsSync(from)) fail(`no existe: ${from}`);
  fs.mkdirSync(path.dirname(to), { recursive: true });
  fs.copyFileSync(from, to);
}

function dirSizeMB(target) {
  if (!fs.existsSync(target)) return 0;
  if (fs.statSync(target).isFile()) {
    return Math.round((fs.statSync(target).size / 1024 / 1024) * 10) / 10;
  }
  let total = 0;
  const walk = (d) => {
    for (const entry of fs.readdirSync(d, { withFileTypes: true })) {
      const full = path.join(d, entry.name);
      if (entry.isDirectory()) walk(full);
      else if (entry.isFile()) total += fs.statSync(full).size;
    }
  };
  walk(target);
  return Math.round((total / 1024 / 1024) * 10) / 10;
}

console.log('Armando el bundle de Vesta...\n');

fs.rmSync(INPUT, { recursive: true, force: true });
fs.mkdirSync(path.join(INPUT, 'public_html'), { recursive: true });
fs.mkdirSync(path.join(INPUT, 'app'), { recursive: true });

// 1. El document root: el front controller y el bundle estatico de la PWA.
copyDir(path.join(BACKEND, 'public'), path.join(INPUT, 'public_html'));
copyFile(path.join(DEPLOY_DIR, 'public', '.htaccess'), path.join(INPUT, 'public_html', '.htaccess'));
console.log('  [1/4] document root (index.php + PWA + .htaccess)');

// 2. El runtime, un nivel por encima del document root.
copyDir(path.join(BACKEND, 'src'), path.join(INPUT, 'app', 'src'));
copyFile(path.join(BACKEND, 'composer.json'), path.join(INPUT, 'app', 'composer.json'));
if (fs.existsSync(path.join(BACKEND, 'composer.lock'))) {
  copyFile(path.join(BACKEND, 'composer.lock'), path.join(INPUT, 'app', 'composer.lock'));
}
console.log('  [2/4] codigo de la app (src/ + composer.*)');

// 3. La configuracion y los directorios que el servidor tiene que escribir.
copyFile(path.join(DEPLOY_DIR, 'env.production.example'), path.join(INPUT, 'app', 'env.production.example'));
copyFile(path.join(DEPLOY_DIR, 'env.production.example'), path.join(INPUT, 'env.production.example'));
copyFile(path.join(DEPLOY_DIR, 'secrets-README.md'), path.join(INPUT, 'app', 'secrets', 'README.md'));
fs.mkdirSync(path.join(INPUT, 'app', 'storage', 'logs'), { recursive: true });
fs.mkdirSync(path.join(INPUT, 'app', 'storage', 'cache'), { recursive: true });
fs.writeFileSync(path.join(INPUT, 'app', 'storage', 'logs', '.gitkeep'), '');
fs.writeFileSync(path.join(INPUT, 'app', 'storage', 'cache', '.gitkeep'), '');
copyFile(path.join(DEPLOY_DIR, 'DEPLOY.md'), path.join(INPUT, 'DEPLOY.md'));
console.log('  [3/4] .env de ejemplo + secrets/ + storage/ + runbook');

if (NO_ZIP) {
  console.log('\n  [4/4] zip: omitido (--no-zip)');
  console.log(`\nArbol listo (sin vendor): ${INPUT}`);
  process.exit(0);
}

// 4. composer install + zip, dentro del container (fs Linux).
const stamp = new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-');
const zipName = `vesta-cloud-${stamp}.zip`;
const zipPath = path.join(OUT, zipName);
fs.rmSync(zipPath, { force: true });

console.log('  [4/4] composer install --no-dev + zip (dentro del container)...');
const shell = [
  'set -e',
  'mkdir -p /work',
  'cp -a /in/. /work/',
  'cd /work/app',
  'composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts',
  'cd /work',
  `php /tools/make-zip.php /out/${zipName} /work`,
].join(' && ');

run('docker', [
  'run', '--rm',
  '-e', 'COMPOSER_ALLOW_SUPERUSER=1',
  '-e', 'COMPOSER_PROCESS_TIMEOUT=0',
  '-v', `${INPUT}:/in:ro`,
  '-v', `${TOOLS}:/tools:ro`,
  '-v', `${OUT}:/out`,
  COMPOSER_IMAGE,
  'sh', '-c', shell,
]);

console.log('\nBundle listo:');
console.log(`  zip:    ${zipPath} (${dirSizeMB(zipPath)} MB)`);
console.log(`  input:  ${INPUT} (el arbol sin vendor, para inspeccion)`);
console.log('\nAntes de subir, lee DEPLOY.md (dentro del bundle).');
