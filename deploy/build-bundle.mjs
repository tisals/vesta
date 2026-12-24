#!/usr/bin/env node
// deploy/build-bundle.mjs
//
// Arma el bundle de despliegue de la microapp Vesta (la app de asistencia
// BRP) para un hosting con PHP (Apache) donde la app vive DESACOPLADA: su
// propio document root en el subdominio, sin nada de WordPress.
//
// Que produce (un zip listo para subir):
//
//   vesta/                        <- la "home" de la microapp
//     public/                     <- el DOCUMENT ROOT del subdominio
//       index.php                 <- front controller (router de la app)
//       .htaccess                 <- reglas de front controller + SW sin cache
//       index.html  css/ js/ pwa/
//     src/                        <- el codigo de la app
//     vendor/                     <- dependencias de produccion (--no-dev)
//     composer.json  composer.lock
//     env.production.example      <- la plantilla del .env
//     secrets/README.md           <- donde van las credenciales de Google
//     storage/logs/  storage/cache/
//   DEPLOY.md                     <- el runbook (subida, permisos, checks)
//
// OJO con la estructura: el codigo resuelve el runtime con `dirname(__DIR__)`
// (un nivel por encima del archivo) y la pagina con `__DIR__/../public/...`.
// Por eso el directorio del document root se llama `public` (igual que en el
// repo) y el runtime (src/, vendor/, .env) es su HERMANO:
//   - vesta/public/index.php  ->  vendor/autoload.php en vesta/vendor
//   - vesta/public/index.php  ->  vesta/public/index.html
// Si el document root se llamara `public_html`, la pagina del `/` no se
// encontraria.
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

function contarArchivos(target) {
  let total = 0;
  const walk = (d) => {
    for (const entry of fs.readdirSync(d, { withFileTypes: true })) {
      const full = path.join(d, entry.name);
      if (entry.isDirectory()) walk(full);
      else total++;
    }
  };
  if (fs.existsSync(target)) walk(target);
  return total;
}

console.log('Armando el bundle de Vesta...\n');

/*
 * --solo-codigo: solo sincroniza el codigo al bundle que YA esta (el de dev).
 *
 * El bundle es lo que corre la app local, asi que un cambio del repo no se ve
 * en dev hasta que se sincroniza. Estavia no rehace el vendor en un container
 * (lento) ni toca `vendor/`, `secrets/` ni el `.env` del bundle (ahi vive el
 * token de Google autorizado), y se puede hacer con la app local corriendo.
 */
if (args.includes('--solo-codigo')) {
  const destino = path.join(OUT, 'vesta');
  if (!fs.existsSync(destino)) fail(`no existe el bundle: ${destino}`);
  copyDir(path.join(BACKEND, 'public'), path.join(destino, 'public'));
  copyDir(path.join(BACKEND, 'src'), path.join(destino, 'src'));
  copyFile(path.join(BACKEND, 'composer.json'), path.join(destino, 'composer.json'));
  const version = JSON.parse(fs.readFileSync(path.join(destino, 'composer.json'), 'utf8')).version;
  console.log(`  codigo sincronizado al bundle: ${destino}`);
  console.log(`  version del bundle: ${version}`);
  console.log('  (vendor/, secrets/ y .env del bundle NO se tocaron)');
  process.exit(0);
}

fs.rmSync(INPUT, { recursive: true, force: true });
const HOME = path.join(INPUT, 'vesta');
fs.mkdirSync(path.join(HOME, 'public'), { recursive: true });

// 1. El document root: el front controller y el bundle estatico de la PWA.
copyDir(path.join(BACKEND, 'public'), path.join(HOME, 'public'));
copyFile(path.join(DEPLOY_DIR, 'public', '.htaccess'), path.join(HOME, 'public', '.htaccess'));
console.log('  [1/4] document root (index.php + PWA + .htaccess)');

// 2. El runtime, hermano del document root (index.php lo resuelve con
//    dirname(__DIR__)).
copyDir(path.join(BACKEND, 'src'), path.join(HOME, 'src'));
copyFile(path.join(BACKEND, 'composer.json'), path.join(HOME, 'composer.json'));
if (fs.existsSync(path.join(BACKEND, 'composer.lock'))) {
  copyFile(path.join(BACKEND, 'composer.lock'), path.join(HOME, 'composer.lock'));
}
console.log('  [2/4] codigo de la app (src/ + composer.*)');

// 3. La configuracion y los directorios que el servidor tiene que escribir.
copyFile(path.join(DEPLOY_DIR, 'env.production.example'), path.join(HOME, 'env.production.example'));
copyFile(path.join(DEPLOY_DIR, 'env.production.example'), path.join(INPUT, 'env.production.example'));
copyFile(path.join(DEPLOY_DIR, 'secrets-README.md'), path.join(HOME, 'secrets', 'README.md'));
// El guard del runtime: si la home de la app queda dentro de un directorio
// servido por web, este .htaccess evita que se descarguen el .env, las
// credenciales de Google y los snapshots de la cache.
copyFile(path.join(DEPLOY_DIR, 'runtime', '.htaccess'), path.join(HOME, '.htaccess'));
fs.mkdirSync(path.join(HOME, 'storage', 'logs'), { recursive: true });
fs.mkdirSync(path.join(HOME, 'storage', 'cache'), { recursive: true });
fs.writeFileSync(path.join(HOME, 'storage', 'logs', '.gitkeep'), '');
fs.writeFileSync(path.join(HOME, 'storage', 'cache', '.gitkeep'), '');
copyFile(path.join(DEPLOY_DIR, 'DEPLOY.md'), path.join(INPUT, 'DEPLOY.md'));
// El runbook viaja DENTRO de la carpeta entregada: es lo que se lee en el
// hosting mientras se sube.
copyFile(path.join(DEPLOY_DIR, 'DEPLOY.md'), path.join(HOME, 'DEPLOY.md'));
console.log('  [3/4] .env de ejemplo + secrets/ + storage/ + runbook');

if (NO_ZIP) {
  console.log('\n  [4/4] zip: omitido (--no-zip)');
  console.log(`\nArbol listo (sin vendor): ${INPUT}`);
  process.exit(0);
}

// 4. composer install + copia de la app completa al host.
//
// El entregable es una CARPETA (`dist/vesta/`), lista para copiar al hosting
// tal cual: ni zip ni descomprimir. El `composer install` y el `vendor/` se
// arman en el fs del container (rapido) y despues se copia el arbol al host.
//
// Con --zip se arma ademas un .zip (un solo archivo, comodo para FTP lento),
// pero es opcional: la carpeta es la forma normal de subir.
const stamp = new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-');
const zipName = `vesta-cloud-${stamp}.zip`;
const zipPath = path.join(OUT, zipName);
const DEST = path.join(OUT, 'vesta');

console.log('  [4/5] composer install --no-dev (dentro del container)...');
const shell = [
  'set -e',
  'mkdir -p /work',
  'cp -a /in/. /work/',
  'cd /work/vesta',
  'composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts',
  // El servidor web tiene que LEER el runtime: el .htaccess de un nivel
  // arriba, el vendor/ y los fuentes. Sin esto, el composer install deja
  // directorios en 700 y el Apache no puede ni traversearlos (403).
  'find /work/vesta -type d -exec chmod 755 {} +',
  'find /work/vesta -type f -exec chmod 644 {} +',
  'find /work/vesta/vendor/bin -type f -exec chmod 755 {} + 2>/dev/null || true',
  // El bundle se arma aparte y se cambia al final. Si la app local esta
  // corriendo, tiene el directorio tomado: el cambio falla y el bundle que
  // estaba bien sigue en su sitio (antes, el rm lo borraba todo y dejaba la
  // app sin vendor ni secrets).
  'rm -rf /out/vesta.new',
  'cp -a /work/vesta /out/vesta.new',
  'rm -rf /out/vesta.old',
  'mv /out/vesta /out/vesta.old 2>/dev/null || { echo "ERROR: el bundle esta en uso (la app local lo tiene tomado: para el servidor php -S). Parala y repeti el build." >&2; exit 1; }',
  'mv /out/vesta.new /out/vesta',
  'rm -rf /out/vesta.old',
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

// Verificacion: la carpeta tiene que estar completa.
const esenciales = [
  'public/index.php',
  'public/.htaccess',
  '.htaccess',
  'env.production.example',
  'src/SsoAuth.php',
  'vendor/autoload.php',
];
const faltan = esenciales.filter((rel) => !fs.existsSync(path.join(DEST, rel)));
if (faltan.length > 0) {
  fail(`la carpeta salio incompleta (faltan: ${faltan.join(', ')})`);
}

console.log('  [5/5] verificacion de la carpeta: ok');

let zipHecho = null;
if (args.includes('--zip')) {
  console.log('\n  armando tambien el zip (opcional)...');
  const shellZip = [
    'set -e',
    'rm -rf /work2 && mkdir -p /work2',
    'cp -a /out/vesta /work2/vesta',
    'php /tools/make-zip.php /out/' + zipName + ' /work2',
  ].join(' && ');
  run('docker', [
    'run', '--rm',
    '-v', `${TOOLS}:/tools:ro`,
    '-v', `${OUT}:/out`,
    COMPOSER_IMAGE,
    'sh', '-c', shellZip,
  ]);
  zipHecho = zipPath;
}

console.log('\nBundle listo:');
console.log(`  carpeta: ${DEST}  (${dirSizeMB(DEST)} MB, ${contarArchivos(DEST)} archivos)`);
if (zipHecho) console.log(`  zip:     ${zipHecho} (${dirSizeMB(zipHecho)} MB)`);
console.log('\nPara subir: copia el contenido de esa carpeta en public_html/vesta/ del hosting.');
console.log('Antes de subir, lee DEPLOY.md (dentro de la carpeta).');
