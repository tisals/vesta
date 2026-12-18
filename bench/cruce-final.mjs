#!/usr/bin/env node
// cruce-final.mjs -- the definitive join.
//
// Two rules from the operator, and they change the shape of the problem:
//
// 1. "la hora si es virtual no importa ... 1 puede ser 13, 4 -> 16 pero
//    independiente la hora lo que debe cruzar es la fecha."
//    -> For a virtual session the join key is the DATE. The hour is noise, and
//       a nonsense hour like 01:05 or 04:05 is not an error to correct but a
//       value to ignore.
//
// 2. "presenciales solo hay en Bogota, y cali el resto son virtuales."
//    -> On a date that has both a virtual session and a physical one, the photos
//       that name a physical city belong to the physical session and the rest
//       belong to the virtual one.
//
// Plus the parser fix: the master stores dates as "24/09/2026" AND "28/9/2026".
// A strict dd/mm/yyyy parser dropped the second form silently, and three real
// sessions vanished from the report.

import { readFile, writeFile, readdir, mkdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCsv, iso, hhmm, fmt, norm } from './maestra-io.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const EVAL = '8f90ad9f';
const RANGO = { desde: '2026-09-01', hasta: '2026-10-31' };
const COERCION_ANO = !process.argv.includes('--sin-coercion');

const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');
const progs = await readCsv(csv(/Programaciones/i));
const lugares = await readCsv(csv(/Lugares/i));
const asis = await readCsv(csv(/Asistencias/i));
const payloadCrudo = JSON.parse(await readFile(resolve(HERE, process.argv[2] || 'out-71/maestro.json'), 'utf8'));

// Two input shapes: the maestro payload (rows with positional columns) and the
// consensus payload (a map keyed by img id). Normalise to the row shape.
const payload = payloadCrudo.filas
  ? payloadCrudo
  : {
    filas: Object.values(payloadCrudo).map((p) => [
      null,                              // idProgramacion, computed below
      p.archivo,
      p.sesion?.fecha ?? null,
      p.sesion?.hora_inicial ?? null,
      p.sesion?.lugar ?? null,
      p.sesion?.instructor ?? null,
      p._conteo?.filas_llenas ?? null,
      p._confianza || null,               // per-field agreement across the 3 runs
    ]),
  };

// --- roster: proveedores, keyed by phone == Programaciones.psicologo ---------
// The 18 "psychologist ids" in Programaciones are PHONE NUMBERS, which is why
// they never matched anything in Empleados. Proveedores resolves them all, and
// with a closed set of 76 names the instructor stops being free text: every
// reading of "Eliana Riveas / Rivera / Riveras / Pineros" lands on
// "Eliana Riveros Alfonso".
async function readProveedores(file) {
  const raw = await readFile(file, 'utf8').catch(() => '');
  if (!raw) return [];
  const lines = raw.split(/\r?\n/);
  const hIdx = lines.findIndex((l) => /^\s*\+?\s*Email\s*,/i.test(l));
  if (hIdx === -1) return [];
  const clean = lines.slice(hIdx).filter((l) => l.trim());
  const H = clean[0].replace(/^\s*\+?\s*/, '').split(',').map((s) => s.trim());
  return clean.slice(1).map((l) => {
    const c = []; let cur = ''; let q = false;
    for (const ch of l) {
      if (q) { if (ch === '"') q = false; else cur += ch; }
      else if (ch === '"') q = true;
      else if (ch === ',') { c.push(cur); cur = ''; }
      else cur += ch;
    }
    c.push(cur);
    return Object.fromEntries(H.map((h, i) => [h, (c[i] ?? '').trim()]));
  });
}

function lev(a, b) {
  if (a === b) return 0;
  if (!a.length) return b.length;
  if (!b.length) return a.length;
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    for (let j = 1; j <= b.length; j++) {
      cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    }
    prev = cur;
  }
  return prev[b.length];
}

function similitud(a, b) {
  const pa = norm(a);
  const pb = norm(b);
  if (!pa || !pb) return 0;
  if (pa === pb) return 1;
  const ta = new Set(pa.split(' ').filter((w) => w.length > 2));
  const tb = new Set(pb.split(' ').filter((w) => w.length > 2));
  let comunes = 0;
  for (const w of ta) if (tb.has(w)) comunes++;
  const jac = comunes / Math.max(1, new Set([...ta, ...tb]).size);
  const dist = lev(pa, pb) / Math.max(pa.length, pb.length);
  return Math.max(jac, 1 - dist);
}

const proveedores = await readProveedores(csv(/Proveedores/i));
const porTelefono = new Map();
for (const p of proveedores) {
  const tel = String(p.Telefono || '').replace(/\D/g, '');
  if (tel) porTelefono.set(tel, p.nombre);
}
const nombrePsicologo = (p) => porTelefono.get(String(p.psicologo || '').replace(/\D/g, '')) || null;

// The instructor the photos name, matched against the roster of providers.
function psicologoDe(lectura) {
  if (!lectura) return null;
  let mejor = null;
  for (const [tel, nombre] of porTelefono) {
    const s = similitud(lectura, nombre);
    if (!mejor || s > mejor.s) mejor = { s, tel, nombre };
  }
  return mejor && mejor.s >= 0.45 ? mejor : null;
}

const lugarPorId = new Map(lugares.map((l) => [l.id, l]));
const conAsistencia = new Set(asis.map((a) => a.Id_programacion));
const esVirtual = (p) => norm(lugarPorId.get(p.id_lugar)?.Area_oficina || '').includes('virtual');
const nombreLugar = (p) => lugarPorId.get(p.id_lugar)?.Area_oficina || p.id_lugar;
const PALABRA_LUGAR = (p) => norm(nombreLugar(p)).replace(/\bav ?villas\b/g, '').replace(/\bvirtual\b/g, '')
  .split(/\s+/).filter((w) => w.length > 3);

const coincideLugar = (textoLugar, p) => {
  const t = norm(textoLugar);
  if (!t) return false;
  const palabras = PALABRA_LUGAR(p);
  if (!palabras.length) return false;
  return palabras.some((w) => t.includes(w));
};

// A place we cannot resolve cannot be told apart from another one. 13 of the
// id_lugar values referenced by Programaciones are not in the Lugares export
// -- they are branches created after it was taken -- so a photo naming one of
// them cannot be matched against a name.
const esFisicaConocida = (p) => lugarPorId.has(p.id_lugar) && !esVirtual(p);

// --- our photos, grouped by DATE -------------------------------------------
const porFecha = new Map();

// The operator: "la hora si es virtual no importa por que 1 puede ser 13,
// 4 -> 16". A first digit read off the page can belong to a different hour
// entirely. The correction is only applied when it is UNIQUE -- if a reading
// maps to two master hours, we do not pick one.
const HORAS_MAESTRA = [...new Set(
  progs.filter((p) => (p.id_evaluacion || '').toLowerCase() === EVAL)
    .map((p) => hhmm(p.Hora_Inicio)).filter((h) => h !== null),
)].sort((a, b) => a - b);
function corrigeHora(leida) {
  const t = hhmm(leida);
  if (t === null) return null;
  if (HORAS_MAESTRA.includes(t)) return { valor: t, nota: '' };
  const [h, m] = leida.split(':');
  const cand = new Set();
  if (h.length === 1) {
    cand.add(`1${h}:${m}`);                 // 4:05 -> 14:05
    cand.add(`1${h[0]}3:${m}`);              // 1:00 -> 13:00
    cand.add(`1${h[0]}6:${m}`);              // 4:05 -> 16:05
  } else {
    cand.add(`${h[0]}${h.slice(1)}:${m}`);
  }
  const validas = [...cand]
    .map((s) => ({ s, v: hhmm(s) }))
    .filter((x) => x.v !== null && HORAS_MAESTRA.includes(x.v));
  if (validas.length === 1) {
    return { valor: validas[0].v, nota: `corregida: ${leida} -> ${validas[0].s}` };
  }
  return null;
}

const buckets = {
  ASIGNADO: { fotos: 0, asistentes: 0 },
  AMBIGUO: { fotos: 0, asistentes: 0 },
  SIN_SESION_EN_MAESTRA: { fotos: 0, asistentes: 0 },
  SIN_FECHA: { fotos: 0, asistentes: 0 },
  FECHA_FUERA_DE_RANGO: { fotos: 0, asistentes: 0 },
};
const huerfanas = [];

for (const r of payload.filas) {
  const total = Number(r[6]) || 0;
  let f = iso(r[2]);
  if (!f) {
    buckets.SIN_FECHA.fotos++; buckets.SIN_FECHA.asistentes += total;
    huerfanas.push({ foto: r[1], motivo: `sin fecha legible (leido: ${r[2] || '-'})`, total });
    continue;
  }
  if (f < RANGO.desde || f > RANGO.hasta) {
    if (COERCION_ANO) {
      const f2 = `2026${f.slice(4)}`;
      if (f2 >= RANGO.desde && f2 <= RANGO.hasta) f = f2;
      else {
        buckets.FECHA_FUERA_DE_RANGO.fotos++; buckets.FECHA_FUERA_DE_RANGO.asistentes += total;
        huerfanas.push({ foto: r[1], motivo: `fecha fuera de sep-oct 2026 (${r[2]})`, total });
        continue;
      }
    } else {
      buckets.FECHA_FUERA_DE_RANGO.fotos++; buckets.FECHA_FUERA_DE_RANGO.asistentes += total;
      huerfanas.push({ foto: r[1], motivo: `fecha fuera de rango (${r[2]})`, total });
      continue;
    }
  }
  if (!porFecha.has(f)) porFecha.set(f, []);
  porFecha.get(f).push({
    archivo: r[1], lugar: r[4], total,
    horaLeida: r[3], fechaLeida: r[2], instructor: r[5],
    confianza: r[7] || null,
  });
}

// --- master, grouped by DATE -------------------------------------------------
const progsPorFecha = new Map();
for (const p of progs) {
  const f = iso(p.fecha);
  if (!f) continue;
  if (!progsPorFecha.has(f)) progsPorFecha.set(f, []);
  progsPorFecha.get(f).push(p);
}

const mias = progsPorFecha.get;   // placeholder to keep names short
const misProgs = progs.filter((p) => (p.id_evaluacion || '').toLowerCase() === EVAL);
const misPorFecha = new Map();
for (const p of misProgs) {
  const f = iso(p.fecha);
  if (!f) continue;
  if (!misPorFecha.has(f)) misPorFecha.set(f, []);
  misPorFecha.get(f).push(p);
}

const asignadas = new Map();   // programacion id -> { fotos, asistentes }
const decisiones = [];

for (const [f, fotos] of [...porFecha.entries()].sort()) {
  const ps = misPorFecha.get(f) || [];
  if (!ps.length) {
    // maybe another evaluation has it
    const otras = (progsPorFecha.get(f) || []).filter((p) => (p.id_evaluacion || '').toLowerCase() !== EVAL);
    buckets.SIN_SESION_EN_MAESTRA.fotos += fotos.length;
    buckets.SIN_SESION_EN_MAESTRA.asistentes += fotos.reduce((a, x) => a + x.total, 0);
    for (const x of fotos) {
      huerfanas.push({ foto: x.archivo, motivo: `sin sesion el ${f.split('-').reverse().join('/')}` +
        (otras.length ? ` (en otra evaluacion: ${otras.length})` : ' (no existe en ninguna evaluacion)'), total: x.total });
    }
    continue;
  }

  if (ps.length === 1) {
    const p = ps[0];
    const t = fotos.reduce((a, x) => a + x.total, 0);
    asignadas.set(p.id, { p, fotos: fotos.length, asistentes: t, detalle: fotos });
    buckets.ASIGNADO.fotos += fotos.length;
    buckets.ASIGNADO.asistentes += t;
    continue;
  }

  // several programaciones on the same date
  const virtuales = ps.filter(esVirtual);
  const fisicas = ps.filter((p) => !esVirtual(p));

  // Group the physical places: several programaciones can share one branch on
  // one date (same place, different hours = different in-person sessions). A
  // photo naming that branch cannot choose between them, so it goes to NONE of
  // them rather than to all of them -- counting it twice is how 447 became 523.
  const porLugar = new Map();
  for (const p of fisicas) {
    const k = norm(nombreLugar(p));
    if (!porLugar.has(k)) porLugar.set(k, { ps: [], palabras: PALABRA_LUGAR(p) });
    porLugar.get(k).ps.push(p);
  }

  // THE TIE-BREAK, now from the roster instead of a shortcut. The photos name
  // the instructor; Proveedores resolves Programaciones.psicologo (a phone
  // number) to a name. The closest provider wins, and only if the match is
  // good enough to be meaningful.
  const instructorFotos = fotos.map((x) => x.instructor).filter(Boolean);
  const leido = instructorFotos.length ? instructorFotos[0] : null;
  const psi = psicologoDe(leido);

  let ganador = null;
  let ambiguo = false;
  if (fotos.length) {
    if (ps.length === 1) {
      ganador = ps[0];
    } else if (psi) {
      const delPsicologo = ps.filter((p) => String(p.psicologo || '').replace(/\D/g, '') === psi.tel);
      if (delPsicologo.length === 1) {
        ganador = delPsicologo[0];
        console.log(`  ** ${f}: ${ps.length} programaciones, el instructor "${leido}" ` +
          `-> ${psi.nombre} (${psi.tel})`);
      } else if (delPsicologo.length > 1) {
        // The same psychologist ran several sessions that day. Photos whose
        // places are all over the map are the virtual one -- a virtual session
        // and a physical one on the same date and the same provider is exactly
        // what "several sessions, one of them virtual" looks like.
        const delVirtual = delPsicologo.filter(esVirtual);
        if (delVirtual.length === 1) {
          ganador = delVirtual[0];
          console.log(`  ** ${f}: ${delPsicologo.length} sesiones de ${psi.nombre}, una sola virtual -> esa`);
        } else {
          ambiguo = true;
          console.log(`  ?? ${f}: ${delPsicologo.length} sesiones de ${psi.nombre} el mismo dia`);
        }
      }
    }
    if (!ganador && !ambiguo) {
      // No provider match. A virtual session has no hour and no place, so when
      // the date has exactly one virtual session it is the only candidate left.
      const virtuales = ps.filter(esVirtual);
      if (virtuales.length === 1) {
        ganador = virtuales[0];
        console.log(`  ** ${f}: ${ps.length} programaciones y una sola virtual -> esa`);
      } else {
        ambiguo = true;
      }
    }
  }

  const asignadasAqui = new Map();
  const sinDestino = [];

  for (const x of fotos) {
    const t = norm(x.lugar);
    const coincide = t
      ? [...porLugar.entries()].filter(([, v]) => v.palabras.some((w) => t.includes(w)))
      : [];
    if (coincide.length === 1 && coincide[0][1].ps.length === 1) {
      const p = coincide[0][1].ps[0];
      asignadasAqui.set(p.id, [...(asignadasAqui.get(p.id) || []), x]);
    } else if (coincide.length === 1 && coincide[0][1].ps.length > 1) {
      // Same branch, several sessions that day (8:30, 11:00, 14:00 ...). A
      // physical session HAS an hour, so the hour picks the one. The master
      // slots are hours apart, so "closest" is unambiguous -- but only when the
      // reading is close enough to be believable.
      const candidatas = coincide[0][1].ps;
      const corr = corrigeHora(x.horaLeida);
      const leidaH = corr ? corr.valor : hhmm(x.horaLeida);
      let mejor = null;
      if (leidaH !== null) {
        for (const p of candidatas) {
          const h = hhmm(p.Hora_Inicio);
          if (h === null) continue;
          const d = Math.abs(h - leidaH);
          if (d <= 45 && (!mejor || d < mejor.d)) mejor = { d, p };
        }
      }
      if (mejor) {
        asignadasAqui.set(mejor.p.id, [...(asignadasAqui.get(mejor.p.id) || []), x]);
      } else {
        sinDestino.push({
          x,
          motivo: `"${x.lugar}" tiene ${candidatas.length} sesiones y la hora leida ` +
            `(${x.horaLeida || '-'}) no ubica en ninguna`,
        });
      }
    } else if (coincide.length > 1) {
      sinDestino.push({ x, motivo: `"${x.lugar}" coincide con ${coincide.length} sedes` });
    } else if (ganador) {
      asignadasAqui.set(ganador.id, [...(asignadasAqui.get(ganador.id) || []), x]);
    } else {
      sinDestino.push({ x, motivo: 'no se pudo determinar la sesion' });
    }
  }

  if (sinDestino.length) {
    const t = sinDestino.reduce((a, s) => a + s.x.total, 0);
    buckets.AMBIGUO.fotos += sinDestino.length;
    buckets.AMBIGUO.asistentes += t;
    decisiones.push({
      fecha: f,
      programaciones: ps.map((p) => `${p.id} (${nombreLugar(p)}) psicologo=${p.psicologo}`),
      fotos: sinDestino.length, asistentes: t,
      detalle: sinDestino.map((s) => `${s.x.archivo} [${s.x.lugar}] ${s.motivo}`),
    });
  }

  for (const [id, fs] of asignadasAqui) {
    const p = ps.find((q) => q.id === id);
    const t = fs.reduce((a, x) => a + x.total, 0);
    asignadas.set(id, { p, fotos: fs.length, asistentes: t, detalle: fs });
    buckets.ASIGNADO.fotos += fs.length;
    buckets.ASIGNADO.asistentes += t;
  }
}

const totalBruto = payload.filas.reduce((a, r) => a + (Number(r[6]) || 0), 0);
console.log('='.repeat(92));
console.log('RECONCILIACION  (cruce por FECHA)');
console.log('='.repeat(92));
console.log(`  total bruto de las 71 fotos: ${totalBruto}\n`);
let acum = 0;
for (const [k, v] of Object.entries(buckets)) {
  acum += v.asistentes;
  console.log(`  ${k.padEnd(24)} ${String(v.fotos).padStart(3)} fotos  ${String(v.asistentes).padStart(4)} asistentes`);
}
console.log(`  ${'SUMA'.padEnd(24)} ${String(payload.filas.length).padStart(3)} fotos  ${String(acum).padStart(4)} asistentes`);
console.log(`  cuadra: ${acum === totalBruto ? 'SI' : 'NO'}`);

if (decisiones.length) {
  console.log('\nDECIDIR (varias programaciones el mismo dia):');
  for (const d of decisiones) {
    console.log(`  ${d.fecha}  ${d.fotos} foto(s), ${d.asistentes} asistentes`);
    for (const pp of d.programaciones) console.log(`      ${pp}`);
    for (const x of d.detalle) console.log(`      ${x}`);
  }
}

if (huerfanas.length) {
  console.log('\nSIN ATAR:');
  for (const h of huerfanas) console.log(`  ${String(h.total).padStart(3)}  ${h.foto.slice(0, 44).padEnd(46)} ${h.motivo}`);
}

// --- ONE ROW PER PHOTO -------------------------------------------------------
// The operator asked for one record per FILE, with idProgramacion as a column
// so THEY can tie each image to its session. Grouping the photos into one row
// per programacion was the wrong output shape: it made the Total column a sum
// and hid the individual counts.
//
// The crossing still uses the grouping -- that is how a photo finds its
// programacion -- but the OUTPUT is one row per photo.
const esc = (v) => { const s = v === null || v === undefined ? '' : String(v); return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };

const porFoto = new Map();      // archivo -> { idProgramacion, accion, motivo }
for (const [id, a] of asignadas) {
  for (const f of a.detalle) {
    porFoto.set(f.archivo, { idProgramacion: id, accion: 'ASIGNADO', motivo: '' });
  }
}
for (const h of huerfanas) {
  if (!porFoto.has(h.foto)) {
    porFoto.set(h.foto, { idProgramacion: '', accion: 'SIN ATAR', motivo: h.motivo });
  }
}
for (const d of decisiones) {
  for (const det of d.detalle) {
    const archivo = (det.match(/^(\S+)/) || [])[1];
    if (archivo && !porFoto.has(archivo)) {
      porFoto.set(archivo, { idProgramacion: '', accion: 'DECIDIR', motivo: det });
    }
  }
}

const HEAD = ['archivo', 'idProgramacion', 'accion', 'fecha', 'hora', 'lugar',
  'instructor', 'total', 'confianza', 'estadoProgramacion', 'lugarProgramacion',
  'psicologo', 'motivo'];

const filas = payload.filas.map((r) => {
  const archivo = r[1];
  const cruce = porFoto.get(archivo);
  const idProg = cruce?.idProgramacion || '';
  const p = idProg ? misProgs.find((q) => q.id === idProg) : null;
  return [
    archivo,
    idProg,
    cruce?.accion || 'SIN ATAR',
    r[2] || '',
    r[3] || '',
    r[4] || '',
    r[5] || '',
    r[6] ?? '',
    r[7]?.total ? 'si' : 'no',
    p ? p.Estado : '',
    p ? nombreLugar(p) : '',
    p ? (nombrePsicologo(p) || p.psicologo) : '',
    cruce?.motivo || '',
  ];
});
filas.sort((x, y) => {
  const orden = { ASIGNADO: 0, DECIDIR: 1, 'SIN ATAR': 2 };
  const d = (orden[x[2]] ?? 9) - (orden[y[2]] ?? 9);
  return d !== 0 ? d : (x[3] || '') < (y[3] || '') ? 1 : -1;
});
await writeFile(resolve(HERE, 'out-71/registro-por-archivo.csv'),
  [HEAD.join(';'), ...filas.map((r) => r.map(esc).join(';'))].join('\n'), 'utf8');

// The same thing as JSON, for the API. One record per PHOTO.
await writeFile(resolve(HERE, 'out-71/registro.json'), JSON.stringify({
  generado: new Date().toISOString(),
  evaluacion: EVAL,
  origen: process.argv[2] || 'out-71/maestro.json',
  resumen: {
    total_bruto: totalBruto,
    asignados: buckets.ASIGNADO.asistentes,
    ambiguos: buckets.AMBIGUO.asistentes,
    sin_fecha: buckets.SIN_FECHA.asistentes,
    fuera_de_rango: buckets.FECHA_FUERA_DE_RANGO.asistentes,
    fotos: payload.filas.length,
    atadas: filas.filter((r) => r[1]).length,
    sin_atar: filas.filter((r) => !r[1]).length,
  },
  registro: filas.map((r) => {
    const [archivo, idProg, accion, fecha, hora, lugar, instructor, total, conf] = r;
    // THE verdict the operator asked for: which photos need a human, and why.
    // The Total is the only field that survived three runs unchanged, so a
    // photo whose count was unanimous AND that is tied to a programacion can
    // be trusted; everything else needs an eye against the paper.
    let veredicto = 'OK';
    let porque = '';
    if (conf !== 'si') {
      veredicto = 'REVISAR';
      porque = 'el conteo no coincidio en las 3 corridas';
    } else if (!idProg) {
      veredicto = 'REVISAR';
      porque = r[12] || 'no se pudo atar a ninguna programacion';
    }
    return {
      id: archivo,
      archivo,
      idProgramacion: idProg,
      accion,
      fecha,
      hora,
      lugar,
      instructor,
      total: total === '' ? null : Number(total),
      confianza: conf,
      veredicto,
      porque,
      estadoProgramacion: r[9],
      lugarProgramacion: r[10],
      psicologo: r[11],
      motivo: r[12],
      fotoUrl: 'foto/' + archivo,
    };
  }),
}, null, 2), 'utf8');

const cuenta = (x) => filas.filter((r) => r[2] === x).length;
const sumaTotal = filas.reduce((a, r) => a + (Number(r[7]) || 0), 0);
console.log(`\nregistro-por-archivo.csv  ·  ${filas.length} filas (una por foto)`);
console.log(`  suma de la columna total: ${sumaTotal}`);
console.log(`  ASIGNADO ${cuenta('ASIGNADO')}   DECIDIR ${cuenta('DECIDIR')}   SIN ATAR ${cuenta('SIN ATAR')}`);

// Un resumen por programacion, para el que quiere el total por sesion.
const HEAD_SES = ['idProgramacion', 'fecha', 'hora', 'estado', 'lugar', 'psicologo',
  'fotos', 'total', 'asistenciaCargada', 'confianza'];
const porProg = new Map();
for (const r of filas) {
  if (!r[1]) continue;
  if (!porProg.has(r[1])) porProg.set(r[1], []);
  porProg.get(r[1]).push(r);
}
const filasSesion = [...porProg.entries()].map(([id, rs]) => {
  const p = misProgs.find((q) => q.id === id);
  const conf = rs.every((x) => x[8] === 'si') ? 'si' : 'no';
  return [id, p?.fecha ?? '', p ? (hhmm(p.Hora_Inicio) !== null ? fmt(hhmm(p.Hora_Inicio)) : '') : '',
    p?.Estado ?? '', p ? nombreLugar(p) : '', p ? (nombrePsicologo(p) || p.psicologo) : '',
    rs.length, rs.reduce((a, x) => a + (Number(x[7]) || 0), 0),
    conAsistencia.has(id) ? 'si' : 'NO', conf];
}).sort((a, b) => (a[1] || '') < (b[1] || '') ? 1 : -1);
await writeFile(resolve(HERE, 'out-71/accionable.csv'),
  [HEAD_SES.join(';'), ...filasSesion.map((r) => r.map(esc).join(';'))].join('\n'), 'utf8');
console.log(`accionable.csv  ·  ${filasSesion.length} programaciones (resumen por sesion)`);

// --- review payload ----------------------------------------------------------
// Everything the review table needs, including the per-photo detail so the
// operator can see WHICH photo says WHAT, and open it in their viewer.
const psicosPorTel = new Map();
for (const [tel, nombre] of porTelefono) psicosPorTel.set(tel, nombre);

const review = {
  generado: new Date().toISOString(),
  evaluacion: EVAL,
  origen: process.argv[2] || 'out-71/maestro.json',
  resumen: {
    total_asistentes_bruto: totalBruto,
    asignados: buckets.ASIGNADO.asistentes,
    ambiguos: buckets.AMBIGUO.asistentes,
    sin_fecha: buckets.SIN_FECHA.asistentes,
    fuera_de_rango: buckets.FECHA_FUERA_DE_RANGO.asistentes,
    para_cargar: cuenta('CARGAR ASISTENCIA'),
    sin_foto: cuenta('BUSCAR FOTO'),
    con_fecha_dudosa: (payloadCrudo.filas || Object.values(payloadCrudo))
      .filter((r) => (Array.isArray(r) ? !r[2] : !r.sesion?.fecha)).length,
  },
  programaciones: misProgs.map((p) => {
    const a = asignadas.get(p.id);
    const yaEsta = conAsistencia.has(p.id);
    const pendientes = p.Estado === '6' || p.Estado === '7';
    let accion;
    if (a && !yaEsta && pendientes) accion = 'CARGAR ASISTENCIA';
    else if (a && !yaEsta) accion = 'revisar-estado';
    else if (yaEsta) accion = 'ok';
    else accion = 'BUSCAR FOTO';
    return {
      id: p.id,
      fecha: p.fecha,
      hora: hhmm(p.Hora_Inicio) !== null ? fmt(hhmm(p.Hora_Inicio)) : '',
      estado: p.Estado,
      lugar: nombreLugar(p),
      lugar_id: p.id_lugar,
      psicologo: nombrePsicologo(p) || p.psicologo,
      accion,
      total: a ? a.asistentes : 0,
      fotos: a ? a.detalle.map((x) => ({
        archivo: x.archivo,
        lugar: x.lugar,
        total: x.total,
        fechaLeida: x.fechaLeida,
        horaLeida: x.horaLeida,
        instructor: x.instructor,
        confianza: x.confianza || null,
      })) : [],
      yaTieneAsistencia: yaEsta,
    };
  }),
  sinAtar: huerfanas.map((h) => ({ foto: h.foto, motivo: h.motivo, total: h.total })),
  decisiones,
};

await writeFile(resolve(HERE, 'out-71/review.json'), JSON.stringify(review, null, 2));

// The app is opened by double-click, where fetch() of a local file is blocked.
// The data therefore ships as a plain script that assigns a global.
const appDir = resolve(HERE, '..', 'asistencia-review');
await mkdir(appDir, { recursive: true });
await writeFile(
  join(appDir, 'review-data.js'),
  `/* Generado por bench/cruce-final.mjs -- no editar a mano.\n` +
  `   Fuente: ${review.origen}\n   Generado: ${review.generado} */\n` +
  `window.REVIEW_DATA = ${JSON.stringify(review, null, 2)};\n`,
  'utf8',
);
console.log(`\nreview.json  -> ${resolve(HERE, 'out-71/review.json')}`);
console.log(`review-data.js -> ${join(appDir, 'review-data.js')}`);