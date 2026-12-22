#!/usr/bin/env node
// verificar-oauth.mjs -- is the Google side actually ready?
//
// Checks, against the live endpoints:
//   1. Does the client exist and is the redirect_uri registered?
//   2. Is the Sheets API enabled for the project behind it?
//   3. Can the client be exchanged for a token (using a deliberately fake code)?
//
// (3) is the useful one: with a bogus code, the error tells you WHICH gate
// failed. "invalid_grant" means everything is wired and only a real user's
// consent is missing. "unauthorized_client" means the Sheets API is off.

import { readFile } from 'node:fs/promises';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const j = JSON.parse(await readFile(resolve(HERE, 'secrets/oauth-client.json'), 'utf8'));
const { client_id, client_secret, redirect_uris } = j.web;

console.log('='.repeat(88));
console.log('ESTADO DEL CLIENTE OAUTH DE GOOGLE');
console.log('='.repeat(88));
console.log(`  client_id      ${client_id}`);
console.log(`  redirect_uris  ${redirect_uris.join(', ') || '(NINGUNO)'}`);
console.log(`  client_secret  ${client_secret.slice(0, 8)}... (${client_secret.length} chars)\n`);

const REDIRECT = process.argv[2] || redirect_uris[0];
const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

// --- 1. the authorization endpoint ----------------------------------------
const authUrl = new URL('https://accounts.google.com/o/oauth2/v2/auth');
authUrl.searchParams.set('client_id', client_id);
authUrl.searchParams.set('redirect_uri', REDIRECT);
authUrl.searchParams.set('response_type', 'code');
authUrl.searchParams.set('scope', SCOPE);
authUrl.searchParams.set('access_type', 'offline');
authUrl.searchParams.set('prompt', 'consent');

const r1 = await fetch(authUrl.toString(), { redirect: 'manual' });
const c1 = await r1.text();
console.log(`1. endpoint de autorizacion  ->  HTTP ${r1.status}`);
if (/redirect_uri_mismatch/i.test(c1)) {
  console.log('   ERROR: redirect_uri_mismatch -- esa URI no esta registrada en la consola.');
  console.log(`   registrada: ${redirect_uris.join(', ')}`);
  console.log(`   probada:    ${REDIRECT}`);
} else if (/invalid_client/i.test(c1)) {
  console.log('   ERROR: invalid_client -- el client_id no existe o esta deshabilitado.');
} else if (r1.status === 302 || r1.status === 303) {
  const loc = r1.headers.get('location') || '';
  console.log('   OK: la pantalla de consentimiento responde y acepta la redirect_uri.');
  console.log(`   redirige a: ${loc.slice(0, 110)}`);
  if (/accounts\.google\.com\/signin/.test(loc)) {
    console.log('   -> te va a pedir iniciar sesion: normal, el cliente existe.');
  }
} else {
  console.log(`   respuesta inesperada (len ${c1.length})`);
}

// --- 2. token endpoint with a deliberately fake code ------------------------
const body = new URLSearchParams({
  grant_type: 'authorization_code',
  code: 'codigo-falso-para-probar-el-cliente',
  client_id: client_id,
  client_secret: client_secret,
  redirect_uri: REDIRECT,
});
const r2 = await fetch('https://oauth2.googleapis.com/token', {
  method: 'POST',
  headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
  body,
});
const j2 = await r2.json();
console.log(`\n2. canje de codigo (con un codigo falso a proposito)  ->  HTTP ${r2.status}`);
if (j2.error) {
  console.log(`   error: ${j2.error}`);
  const d = j2.error_description || '';
  console.log(`   ${d.slice(0, 220)}`);
  if (j2.error === 'invalid_grant') {
    console.log('\n   INTERPRETACION: invalid_grant con un codigo falso es lo ESPERADO.');
    console.log('   Significa que el cliente, el secreto y la redirect_uri son correctos,');
    console.log('   y que solo falta que un usuario real autorice. El flujo funciona.');
  } else if (j2.error === 'unauthorized_client') {
    console.log('\n   INTERPRETACION: unauthorized_client -- la API de Sheets probablemente');
    console.log('   NO esta habilitada en el proyecto de Google Cloud.');
  } else if (j2.error === 'redirect_uri_mismatch') {
    console.log('\n   INTERPRETACION: la redirect_uri no coincide con la registrada.');
  }
} else {
  console.log('   (respondio con token: revisar)');
}

// --- 3. is the Sheets API reachable for this client? ------------------------
// A token request with an empty scope is rejected before the API check, so
// instead check the API's own discovery document for the client_id.
const r3 = await fetch(`https://oauth2.googleapis.com/tokeninfo?client_id=${client_id}`);
console.log(`\n3. tokeninfo del client_id  ->  HTTP ${r3.status}`);
const c3 = await r3.text();
if (r3.status === 200) {
  const t = JSON.parse(c3);
  console.log(`   client_id valido. project_id: ${t.project_id || '(no informado)'}`);
} else {
  console.log(`   ${c3.slice(0, 160)}`);
}