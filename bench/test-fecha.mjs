// test-fecha.mjs -- the date shapes the model actually produced across the
// 71-photo batch. A file on purpose: inline `node -e` through PowerShell mangles
// the "$" anchor of a regex, so a shell test reports failures that do not exist.
import { normFecha } from './fecha.mjs';

const CASOS = [
  // written as a month name, every shape the batch produced
  ['15 de Septiembre 2026', '15/09/2026'],
  ['22-Septiembre-2026', '22/09/2026'],
  ['24 Septiembre 2026', '24/09/2026'],
  ['1 de Octubre de 2026', '01/10/2026'],
  ['03-SEP-2026.', '03/09/2026'],
  ['29 Sep de 2026', '29/09/2026'],
  ['15/oct/2026', '15/10/2026'],
  ['16/oct/2026', '16/10/2026'],
  ['2. Octubre - 2026.', '02/10/2026'],
  // numeric
  ['30-09-2026', '30/09/2026'],
  ['02/10/2026', '02/10/2026'],
  ['2-10-2026', '02/10/2026'],
  ['23/04/2026.', '23/04/2026'],
  // must BLOCK, never pass through raw into a dd/mm column
  ['2026-06-02', null],   // ISO with the day inverted
  ['2026/30/02', null],   // 30 February
  // Valid but suspicious: the model emitted 01/01/2026 on a form where the date
// should have been September. There is no way to tell from the string alone
  // whether that is a real read or a fallback for "could not read it", so it
  // parses -- and it is worth a human's eye in the review, not a hard block.
  ['01/01/2026', '01/01/2026'],
  ['', null],
  ['no se lee', null],
];

let fallos = 0;
for (const [entrada, esperado] of CASOS) {
  const r = normFecha(entrada);
  const bien = r.value === esperado;
  if (!bien) fallos++;
  console.log(
    `  ${bien ? 'pasa ' : 'FALLA'}  ${(entrada || '(vacio)').padEnd(24)} -> ` +
    `${String(r.value).padEnd(11)} ${r.note || ''}`,
  );
}

console.log(`\n  ${CASOS.length - fallos}/${CASOS.length} casos ok`);
if (fallos) process.exitCode = 1;