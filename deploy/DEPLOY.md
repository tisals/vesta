# Publicar Vesta (microapp de asistencia BRP) en un hosting con PHP

Vesta es una **microapp desacoplada**: su propio document root en
`vesta.tecnoinnsoft.com`, sin WordPress y sin integracion con el CMS. El
hosting solo aporta PHP (Apache/LiteSpeed) y el certificado TLS.

El portal de entrada la abre por SSO: `GET /api/v1/sso/launch?app=vesta` responde
`302` a `https://vesta.tecnoinnsoft.com/sso/callback?code=...` y la app canjea
el code contra Mercury.

---

## 1. Que hay en la carpeta

```
vesta/                      <- la "home" de la microapp (subir esto al hosting)
  public/              <- EL DOCUMENT ROOT del subdominio
    index.php               <- front controller (router de la app)
    .htaccess               <- front controller + SW sin cache
    index.html  css/  js/  pwa/
  src/                      <- codigo de la app
  vendor/                   <- dependencias de produccion (composer --no-dev)
  composer.json  composer.lock
  env.production.example    <- plantilla del .env
  secrets/README.md         <- donde van las credenciales de Google
  storage/logs/  storage/cache/
DEPLOY.md                   <- este runbook
env.production.example      <- copia de la plantilla, para tenerla a mano
```

Por que el runtime va **al lado** del document root y no dentro: `public/index.php`
resuelve `vendor/`, `src/`, `secrets/` y el `.env` con `dirname(__DIR__)` â€” un
nivel por encima del archivo. Como el archivo vive en el document root, el
runtime tiene que ser su **hermano** (`vesta/src`, `vesta/vendor`, `vesta/.env`).
Si el `.env` quedara dentro del document root, quedaria expuesto por web.

## 2. Requisitos del hosting

| Requisito | Valor | Nota |
|---|---|---|
| PHP | **8.1 o superior** (8.2/8.3 recomendado) | el selector de PHP del panel |
| Extensiones | `json`, `curl`, `mbstring`, `openssl`, `pdo_mysql` (si `ASISTENCIA_CAPA=mysql`), `zip` | `google/apiclient` pide `curl` |
| `mod_rewrite` | activo | sin el, el `.htaccess` no enruta y `/sso/callback` da 404 |
| SSL | Let's Encrypt para `vesta.tecnoinnsoft.com` | sin TLS, el SSO no puede abrir la app |
| `.htaccess` | permitido | en nginx puro las reglas van en el panel, no en el archivo |

## 3. Subida

1. Generar el bundle (desde el repo de la app):

   ```bash
   node deploy/build-bundle.mjs
   ```

   Sale `deploy/dist/vesta/`: una CARPETA con todo (app + `vendor/` de
   produccion). Se copia al hosting tal cual: ni zip ni descomprimir.

2. Copiar el **contenido** de `deploy/dist/vesta/` a `public_html/vesta/` del
   hosting (con el File Manager del panel o por FTP). Queda:

   ```
   public_html/vesta/
     .htaccess              <- guard del runtime
     env.production.example <- plantilla del .env
     public/                <- EL DOCUMENT ROOT del subdominio
     src/  vendor/  composer.*  secrets/  storage/
   ```

   Si el File Manager no bajan 38k archivos, la alternativa es
   `node deploy/build-bundle.mjs --zip`, que deja un `.zip` con lo mismo
   (descomprimir en el hosting, en `public_html/`, y queda `public_html/vesta/`).

3. En el panel, crear el subdominio `vesta` y apuntar su **document root** a
   `public_html/vesta/public`. Si el panel no deja cambiar el document root del
   subdominio, mover el contenido a mano:

   ```bash
   mkdir -p ~/vesta
   mv ~/vesta-cloud/vesta/public ~/vesta/public
   mv ~/vesta-cloud/vesta/src ~/vesta/src
   mv ~/vesta-cloud/vesta/vendor ~/vesta/vendor
   mv ~/vesta-cloud/vesta/composer.* ~/vesta/
   ```

4. **No instalar WordPress en ese document root.** Es el de la microapp.

### Si el hosting te obliga a dejar la app DENTRO de `public_html`

Algunos planes no dejan cambiar el document root del subdominio: el subdominio
apunta a `public_html/vesta/` y ahi adentro va todo. En ese caso:

1. La home de la app queda en `public_html/vesta/` (con `public/`, `src/`,
   `vendor/`, `.env`, `secrets/`, `storage/`) y el document root del subdominio
   es `public_html/vesta/public`.
2. **El bundle trae `vesta/.htaccess`**, que bloquea por HTTP el `.env`, las
   credenciales de Google, los logs y la cache del runtime. Sin ese archivo, el
   `SSO_JWT_SECRET` y el JSON de Google quedarían descargables desde el dominio
   principal.
3. Verificalo DESPUES de subir (tiene que dar 403, no el archivo):

   ```bash
   curl -i https://tecnoinnsoft.com/vesta/.env
   curl -i https://tecnoinnsoft.com/vesta/secrets/oauth-client.json
   ```

   Si devuelven 403, el guard funciona. Si devuelven 200, el `.htaccess` de la
   home no se esta aplicando: revisar que `AllowOverride All` este activo en el
   hosting.

4. Opcional (si el hosting lo permite): `Options -Indexes` en
   `public_html/vesta/.htaccess` evita el listado de directorios de la home.
   Si el hosting NO permite el override `Options`, esa linea produce un 500 en
   toda la carpeta: solo agregarla si `curl -i https://tecnoinnsoft.com/vesta/.env`
   sigue respondiendo 403 despues de ponerla.

## 4. Configuracion

1. Crear el `.env` (NO se sube en el bundle: vive al lado del document root,
   nunca dentro):

   ```bash
   cp ~/vesta/env.production.example ~/vesta/.env
   ```

2. Completar como minimo:

   | Variable | Valor | De donde sale |
   |---|---|---|
   | `SSO_APP_SLUG` | `vesta` | el slug del catalogo de minerva (`apps.slug`) |
   | `MERCURIO_BASE_URL` | `https://mercurio.tecnoinnsoft.com` | broker en produccion |
   | `SSO_JWT_SECRET` | (secreto) | **el mismo** valor que `MERCURIO_JWT_SECRET` en el `.env` del broker |
   | `SSO_SHELL_URL` | `https://janus.tecnoinnsoft.com` | portal de entrada (reingreso) |
   | `SSO_REQUIRED` | `1` | fail closed |
   | `CRM_BASE_URL` | `https://crm.tecnoinnsoft.com` | alcance por cliente (NITs) |

   Opcionales: `SSO_APP_SECRET` (el secreto por app del broker, ver Â§6),
   `GOOGLE_SHEET_*` + `OAUTH_REDIRECT_URI`, `ASISTENCIA_CAPA` (`sheet` o `mysql`).

3. Subir las credenciales de Google a `~/vesta/secrets/` (`oauth-client.json`
   o `service-account.json`).

4. Permisos:

   ```bash
   chmod 750 ~/vesta/.env
   chmod 770 ~/vesta/storage/logs ~/vesta/storage/cache
   chmod 600 ~/vesta/secrets/*.json
   ```

   Los logs de PHP van a `~/vesta/storage/logs/php_error.log` (`index.php` los
   escribe ahi). Si no es escribible, la app responde 500 en cada error.

## 5. Checks despues de subir

```bash
# 1. La API responde (no necesita sesion)
curl -i https://vesta.tecnoinnsoft.com/api/salud

# 2. El front controller enruta (la SPA)
curl -i https://vesta.tecnoinnsoft.com/pwa/

# 3. El callback sin code: tiene que responder 400 con el mensaje del codigo
#    (si responde 404, el .htaccess no esta enrurando)
curl -i "https://vesta.tecnoinnsoft.com/sso/callback"

# 4. El canje real, desde el portal de entrada
curl -i -H "Authorization: Bearer <jwt>" \
  "https://janus.tecnoinnsoft.com/api/v1/sso/launch?app=vesta"
# -> 302 https://vesta.tecnoinnsoft.com/sso/callback?code=...
```

> OJO con el nombre del host del broker: el tunel publica **mercury**
> (con "y"): `https://mercury.tecnoinnsoft.com`. `mercurio.tecnoinnsoft.com`
> NO resuelve.

### Rutas que el tunel necesita (panel de Zero Trust -> mercury-local)

| Subdominio | Dominio | Ruta | Servicio | Para que |
|---|---|---|---|---|
| `mercury` | `tecnoinnsoft.com` | `/auth/*` | `http://mercurio-fastapi-dev:8000` | el canje del code (`POST /auth/exchange-code`) |
| `mercury` | `tecnoinnsoft.com` | `/me/*` | `http://mercurio-fastapi-dev:8000` | la identidad (`GET /me/identity`) y el alcance por cliente (`GET /me/apps/<slug>/permisos`) |

Lo unico publico es Mercury. El CRM se queda en la red interna:

```
vesta → mercury → crm → mercury → vesta
```

El alcance por cliente (los NITs de las entidades del usuario) lo resuelve Mercury
por dentro (`/me/apps/<slug>/permisos` reenvia al CRM con el Sanctum que viaja
en los claims del token de destino). Por eso la app NO necesita ningun
`CRM_BASE_URL` y el CRM no necesita estar en el tunel.

Sin esas rutas, el catch-all del tunel responde 404 y el canje no llega.

### El subdominio de la app NO es una ruta del tunel

`vesta.tecnoinnsoft.com` lo sirve el hosting web cloud (LiteSpeed), no el tunel:
- registro A -> la IP del hosting (`89.117.7.145`),
- subdominio en hPanel con document root
  `~/domains/tecnoinnsoft.com/public_html/vesta/public` (o la home de la app:
  el bundle funciona con los dos),
- SSL (Let's Encrypt) para ese host.

Con el document root en `public/`, el runtime (`src/`, `vendor/`, `.env`) queda
un nivel arriba y el `.htaccess` de la home lo protege (403).

Si el paso 3 devuelve 404: falta `mod_rewrite` o el `.htaccess` no esta en el
document root.

Si el paso 4 devuelve 302 pero al abrirlo la app dice *"El inicio de sesion no
esta configurado en este servidor"*: falta `MERCURIO_BASE_URL` o `SSO_APP_SLUG`
en el `.env` (se cargan con `safeLoad`, asi que un `.env` mal formado no
falla ruidoso).

Si dice *"falta el secreto del broker"*: `SSO_JWT_SECRET` no coincide con
`MERCURIO_JWT_SECRET` del broker.

## 6. Lado del broker (Mercury)

- El slug `vesta` **ya esta** en la allowlist de identidad
  (`mercurio:identity:allowlist:active`) y en el seed
  (`config/apps_allowlist.py`). Si el bundle corre en un broker de produccion
  distinto al de dev, hay que agregarlo alla tambien.
- Opcional pero recomendado: `MERCURIO_SSO_APP_SECRETS_VESTA=<secreto de 16+ caracteres>`
  en el `.env` del broker, y el mismo valor en `SSO_APP_SECRET` de la app. Sin
  esto el canje funciona igual, pero el code queda menos atado a la app.

## 7. Rollback

La app es independiente del CMS: se baja el `public` del subdominio y se
restaura el backup anterior. El portal de entrada no necesita cambios (el destino
vive en minerva: `apps.launch_url` de la fila `vesta`). Si hay que cambiar el
destino, se cambia **esa fila** y se regenera el manifiesto del portal
(`node apps/frontend/scripts/onboard-app.mjs vesta ...`).
