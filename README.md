# Vesta — microapp de lectura de la Batería de Riesgo Psicosocial (BRP)

Vesta es una **microapp desacoplada** de lectura: su propio document root en
`vesta.tecnoinnsoft.com`, sin WordPress y sin integración con el CMS. El hosting
solo aporta PHP (Apache/LiteSpeed) y el certificado TLS.

Tres pestañas, **solo lectura**: cobertura de asistencia, resultados de la
tabulación y mapa de riesgo por grupo.

## El camino de los datos

```
vesta → mercury → crm → mercury → vesta
```

Mercury es el **gateway**: valida el token de destino, saca el `crm_token` de los
claims y reenvía la consulta al CRM. **El CRM nunca queda expuesto** y la app no
conoce su URL: habla con Mercury.

El SSO lo abre el portal de entrada: `GET /api/v1/sso/launch?app=vesta` responde `302` a
`https://vesta.tecnoinnsoft.com/sso/callback?code=...` y la app canjea el code
contra Mercury. Mientras el portal de entrada no esté expuesto en producción, la app
tiene su propio login temporal (`SSO_LOGIN_TEMPORAL=1` → `/sso/login`), que acepta
el correo o el teléfono.

## Qué hay en el repo

```
backend/     la app: src/ (PHP), public/ (front controller + PWA), tests/
deploy/      el bundle, el deploy al hosting y el runbook (deploy/DEPLOY.md)
bench/       el banco de pruebas de datos (Scripts de cruce y verificación)
```

## Correrlo en local

```bash
cd backend
composer install
cp .env.example .env        # y completar los IDs de las hojas
php -S 127.0.0.1:8090 -t public public/index.php
```

La app lee dos pestañas de Google Sheets (por OAuth, nunca con la service
account): `GOOGLE_SHEET_REGISTRO_ID` (empleados, program's, tabulación) y
`GOOGLE_SHEET_MAESTRA_ID` (clientes y evaluaciones). Las credenciales van en
`backend/secrets/` y **no** se versionan.

## Tests

```bash
cd backend
php tests/php/<archivo>.test.php     # PHP: alcance, cobertura, resultados, sso…
node --test tests/js/                # front: baremos, app, manifest, sw
```

## Desplegar

`deploy/DEPLOY.md` es el runbook completo (bundle, subida al hosting, `.env`,
permisos, verificación). En resumen:

```bash
node deploy/build-bundle.mjs     # arma deploy/dist/vesta/ (carpeta o --zip)
python deploy/deploy_web_cloud.py   # sube el código al hosting por SSH
```

## Los baremos (cortes de riesgo)

Cada cuestionario tiene **cinco** bandas y se barema **por nivel ocupacional**
(jefes/profesionales/técnicos = forma A; auxiliares/operarios = forma B). Los
cortes salen del **Manual general de la Batería de Riesgo Psicosocial**
(Resolución 2764 de 2022):

| Cuestionario | Forma A | Forma B | Fuente |
|---|---|---|---|
| Intralaboral | 19,7 · 25,8 · 31,5 · 38,0 | 20,6 · 26,0 · 31,2 · 38,7 | Tabla 33 (pág. 87) |
| Extralaboral | 11,3 · 16,9 · 22,6 · 29,0 | 12,9 · 17,7 · 24,2 · 32,3 | págs. 55 y 1 |
| Estrés | 7,8 · 12,6 · 17,7 · 25,0 | 6,5 · 11,8 · 17,0 · 23,4 | pág. 142 |

El nivel que muestra la app es el que trae la plataforma; los límites dibujan las
bandas del gauge, así que tienen que ser los de la tabla oficial (si no, la aguja
cae en una banda distinta a la de su insignia).

## Qué NO está en el repo (y por qué)

Este repositorio es público. Quedan fuera los materiales con datos de personas
evaluadas:

- **fotos**: `.gitignore` bloquea `*.jpeg|jpg|png|heic|webp` (traen nombre,
  cédula y firma manuscrita).
- **`bench/roster.json`**: nombre, cédula, teléfono y correo de los proveedores.
- **`bench/images.manifest.json`** y **`asistencia-review/`**: artefactos
  generados a partir de los datos de la evaluación.
- **`Docs/`**: los PDF del manual y de los paquetes de los cuestionarios.
