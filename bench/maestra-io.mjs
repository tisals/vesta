// maestra-io.mjs -- shared readers for the MiAsistenciaBRP master tables.
//
// This module exists because the same parser was copy-pasted into four
// scripts, and a bug in one copy was invisible in the others.
//
// THE BUG THAT MATTERS: the master stores dates in MIXED formats. Most rows are
// "24/09/2026" but some are "28/9/2026" -- one digit in the month. A parser that
// demands exactly two digits silently DROPS those rows, and then reports that
// the sessions do not exist. They do exist. Three of them were the 28/09,
// 29/09 and 30/09 sessions, 61 attendees, reported as "no session found".
//
// A parser that silently drops data is worse than one that crashes.

import { readFile } from 'node:fs/promises';

/** Split a CSV line, honouring double-quoted fields. */
export function splitCsv(line, d) {
  const out = [];
  let cur = '';
  let q = false;
  for (const ch of line) {
    if (q) {
      if (ch === '"') q = false;
      else cur += ch;
    } else if (ch === '"') q = true;
    else if (ch === d) { out.push(cur); cur = ''; }
    else cur += ch;
  }
  out.push(cur);
  return out.map((s) => s.trim());
}

/**
 * Read a CSV into objects. Returns [] when the file is missing.
 * The delimiter is detected from the header: these tables mix ";" and ",".
 */
export async function readCsv(file) {
  const raw = await readFile(file, 'utf8').catch(() => '');
  if (!raw) return [];
  const first = raw.split(/\r?\n/)[0];
  const d = (first.match(/;/g) || []).length > (first.match(/,/g) || []).length ? ';' : ',';
  const lines = raw.split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], d);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, d);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}

/**
 * dd/mm/yyyy -> "yyyy-mm-dd". Accepts 1 or 2 digit day and month.
 * Returns null when the value is not a date, so callers can tell
 * "not a date" from "a date I did not understand".
 */
export function iso(f) {
  const m = String(f || '').trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})/);
  if (!m) return null;
  const [, d, mo, y] = m;
  const D = Number(d);
  const M = Number(mo);
  if (D < 1 || D > 31 || M < 1 || M > 12) return null;
  return `${y}-${String(M).padStart(2, '0')}-${String(D).padStart(2, '0')}`;
}

/** "9:00:00" -> 540 (minutes since midnight). */
export function hhmm(h) {
  const m = String(h || '').trim().match(/^(\d{1,2}):(\d{2})/);
  return m ? Number(m[1]) * 60 + Number(m[2]) : null;
}

/** 540 -> "09:00" */
export function fmt(n) {
  return `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;
}

/** Accents and case folded, for comparing names written by different hands. */
export function norm(s) {
  return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();
}
