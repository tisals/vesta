// crudo-planilla.mjs -- look at the RAW lines of the published sheet.
// If the parser is shifting columns, a value with a comma inside it will make
// every field after it land one slot to the left.
import { readFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const raw = await readFile(resolve(HERE, 'golden/planilla-real.csv'), 'utf8');
const lines = raw.trim().split(/\r?\n/);

console.log('HEADER:', lines[0]);
console.log('');
console.log('LINEAS CRUDAS con Instructor vacio o con fecha raro:\n');
for (let i = 1; i < lines.length; i++) {
  const l = lines[i];
  const campos = l.split(',');
  // the sheet has 6 columns; a line with more commas than 5 is suspicious
  if (campos.length !== 6) {
    console.log(`  [${i + 1}] n=${campos.length}  ${l.slice(0, 150)}`);
  }
}
console.log('\n--- primeras 3 lineas con 6 campos, para ver el formato ---');
for (let i = 1; i <= 3; i++) console.log(`  [${i + 1}] ${lines[i]}`);

console.log('\n--- lineas cuyo campo 4 (Lugar) esta vacio ---');
for (let i = 1; i < lines.length; i++) {
  const c = lines[i].split(',');
  if (c.length === 6 && !c[3]) console.log(`  [${i + 1}] ${lines[i]}`);
}
