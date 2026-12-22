// fix-md.mjs — two things:
//  1. the "sucursales" cell used " | " as its internal separator, which breaks
//     a markdown table whose cells are delimited by "|". Use a different
//     character everywhere so the CSV and the markdown agree.
//  2. the row push for the "para cargar" table could not be found by string
//     match, so it is located by the header line that precedes it.
import { readFile, writeFile } from 'node:fs/promises';

const p = 'generar-informe.mjs';
let t = await readFile(p, 'utf8');
const antes = t;

// 1. the join itself
t = t.replace(
  "    offices.join(' | '),",
  "    offices.join(' · '),",
);

// 2. the row push: find it by the line that builds the "para cargar" rows
const lines = t.split('\n');
for (let i = 0; i < lines.length; i++) {
  if (lines[i].includes("md.push(` | ${r[0]}")) {
    lines[i] = lines[i].replace("${r[12] || '—'}", "${r[12] || '-'}");
    console.log(`linea ${i + 1}: ${lines[i].trim().slice(0, 110)}`);
  }
}
t = lines.join('\n');

if (t !== antes) {
  await writeFile(p, t, 'utf8');
  console.log('OK');
} else {
  console.log('sin cambios');
}
