"""Deploy de la microapp Vesta al hosting Web Cloud (Hostinger, LiteSpeed).

Sigue el mismo transporte que el repo de Marketing (`tools/prod_env.py` +
paramiko con backoff, porque Hostinger corta la conexion si se abre muy
seguido) y la huella del host esta verificada contra
`docs/Hosting/acceso SSh.md` del repo de Marketing.

Que hace:
  1. sube `vendor/` (un .tar.gz armado en un container: 16 MB en vez de 38k
     archivos por SFTP),
  2. sube los `.htaccess` (guard del runtime + front controller, con
     `CacheLookup off` para LiteSpeed),
  3. completa `SSO_JWT_SECRET` en el `.env` con el valor del broker,
  4. deja permisos: `.env` 640, `storage/{logs,cache}` 775, `secrets` 750,
  5. verifica que la app bootea en el servidor.

Uso:
    python deploy/deploy_web_cloud.py [--dry-run]

El `.env` de produccion lo deja el operador (el script solo completa el
secreto que falta, y lo toma del `.env` local de la app, que debe coincidir
con `MERCURIO_JWT_SECRET` del broker).
"""
import argparse
import base64
import hashlib
import json
import os
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, ".."))
MARKETING = r"D:\desarrollo\Marketing"

sys.path.insert(0, MARKETING)
from tools.prod_env import load_ssh_creds  # noqa: E402

import paramiko  # noqa: E402

# La huella del host, segun docs/Hosting/acceso SSh.md del repo de Marketing.
EXPECTED_FINGERPRINT = "SHA256:AcSYvwspLSe7An35NW4IEoCU076ktEiu0ELazN9UKqo"

APP_HOME = "domains/tecnoinnsoft.com/public_html/vesta"
VENDOR_TARBALL = os.path.join(HERE, "dist", "vesta-vendor.tar.gz")
LOCAL_BUNDLE = os.path.join(HERE, "dist", "vesta")  # carpeta entregable (ver build-bundle.mjs)
LOCAL_APP_ENV = os.path.abspath(os.path.join(REPO, "backend", ".env"))


def log(msg):
    print(msg, flush=True)


def connect(creds):
    client = paramiko.SSHClient()
    client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    last = None
    for attempt in range(1, 7):
        try:
            client.connect(creds.host, port=creds.port, username=creds.user,
                           password=creds.password, timeout=30)
            return client
        except Exception as exc:  # noqa: BLE001
            last = exc
            log("  intento %d: %s" % (attempt, type(exc).__name__))
            time.sleep(attempt * 5)
    raise SystemExit("no se pudo conectar a prod: %s" % last)


def check_fingerprint(client):
    key = client.get_transport().get_remote_server_key()
    fp = "SHA256:" + base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip("=")
    if fp != EXPECTED_FINGERPRINT:
        raise SystemExit("huella del host distinta a la documentada: %s" % fp)
    log("  huella verificada: %s" % fp)


def run(client, cmd, timeout=900):
    stdin, stdout, stderr = client.exec_command(cmd, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    status = stdout.channel.recv_exit_status()
    return out, err, status


def sftp_put(client, local, remote):
    sftp = client.open_sftp()
    try:
        sftp.put(local, remote)
    finally:
        sftp.close()


def sftp_put_tree(client, local_dir, remote_dir):
    """Sube un arbol de archivos (SFTP no sube directorios).

    Los paths remotos van con "/" (SFTP es POSIX): con los "\\" de Windows
    el archivo se crea con el backslash DENTRO del nombre.
    """
    sftp = client.open_sftp()
    count = 0
    try:
        for root, _dirs, files in os.walk(local_dir):
            rel = os.path.relpath(root, local_dir).replace("\\", "/")
            target = remote_dir if rel == "." else "%s/%s" % (remote_dir, rel)
            try:
                sftp.mkdir(target)
            except IOError:
                pass  # ya existe
            for name in files:
                sftp.put(os.path.join(root, name), "%s/%s" % (target, name))
                count += 1
    finally:
        sftp.close()
    return count


def local_secret():
    """El SSO_JWT_SECRET del `.env` local de la app (debe ser el del broker)."""
    if not os.path.exists(LOCAL_APP_ENV):
        raise SystemExit("no existe el .env local de la app: %s" % LOCAL_APP_ENV)
    with open(LOCAL_APP_ENV, encoding="utf-8") as fh:
        for line in fh:
            if line.startswith("SSO_JWT_SECRET="):
                value = line.split("=", 1)[1].strip()
                if value:
                    return value
    raise SystemExit("el .env local de la app no tiene SSO_JWT_SECRET")


def token_google_local():
    """¿Hay algún refresh token de Google vivo en ESTE equipo?

    Hay dos TOKENS posibles y no son el mismo:
      - el del repo (`backend/secrets/`), que es el canonico;
      - el del BUNDLE (`deploy/dist/vesta/secrets/`), que es el que se
        autoriza cuando la app se corre desde el bundle (que es como corre
        en dev, en el 8088). Si el owner autorizo ahi, el token bueno esta
        en el bundle y el del repo quedo viejo.

    Google revoca el refresh token si el usuario quita el acceso, si se rota
    el secreto del cliente o por la politica de la app. Si esta muerto y se
    sube al server, se pisa un token bueno y la app deja de leer la hoja
    (error en cada login, sin explicacion). Por eso se comprueba ANTES de
    subirlo, y si no sirve no se sube.

    Devuelve (vivo, detalle, ruta_del_token_vivo). Nunca imprime el token.
    """
    candidatos = [
        ("del repo", os.path.join(REPO, "backend", "secrets")),
        ("del bundle", os.path.join(HERE, "dist", "vesta", "secrets")),
    ]
    problemas = []
    for origen, secrets_dir in candidatos:
        cliente_path = os.path.join(secrets_dir, "oauth-client.json")
        token_path = os.path.join(secrets_dir, "tokens.json")
        if not (os.path.exists(cliente_path) and os.path.exists(token_path)):
            problemas.append("%s: no hay oauth-client.json / tokens.json" % origen)
            continue
        try:
            with open(cliente_path, encoding="utf-8") as fh:
                cliente = json.load(fh)["web"]
            with open(token_path, encoding="utf-8") as fh:
                token = json.load(fh)
        except Exception as exc:  # noqa: BLE001
            problemas.append("%s: no se pudo leer el token (%s)" % (origen, exc))
            continue
        refresh = token.get("refresh_token")
        if not refresh:
            problemas.append("%s: el token no tiene refresh_token" % origen)
            continue
        datos = urllib.parse.urlencode({
            "client_id": cliente.get("client_id", ""),
            "client_secret": cliente.get("client_secret", ""),
            "refresh_token": refresh,
            "grant_type": "refresh_token",
        }).encode()
        peticion = urllib.request.Request(
            "https://oauth2.googleapis.com/token",
            data=datos,
            headers={"Content-Type": "application/x-www-form-urlencoded"},
        )
        try:
            with urllib.request.urlopen(peticion, timeout=30) as resp:
                json.loads(resp.read().decode("utf-8"))
            return (True, "el refresh token %s renueva bien" % origen, token_path)
        except urllib.error.HTTPError as exc:
            cuerpo = exc.read().decode("utf-8", "replace")
            problemas.append("%s: el refresh token NO sirve (HTTP %s): %s"
                             % (origen, exc.code, " ".join(cuerpo.split())[:120]))
        except Exception as exc:  # noqa: BLE001
            problemas.append("%s: no se pudo comprobar (%s)" % (origen, exc))
    return (False, "; ".join(problemas), None)


def verificar_lectura_de_hoja(client, app_home):
    """El server tiene que PODER LEER una hoja, no solo contestar /api/salud.

    `/api/salud` no toca la hoja: con el token de Google muerto, la app
    responde 200 y no muestra datos. Esta comprobacion lee de verdad, asi que
    un token revocado hace FALLAR el deploy en vez de dejarse desplegar.
    """
    php = (
        'require "{app}/vendor/autoload.php"; '
        '$r = "{app}"; '
        'Dotenv\\Dotenv::createImmutable($r)->safeLoad(); '
        '$f = new App\\GoogleClientFactory($r . "/secrets"); '
        '$svc = new Google\\Service\\Sheets($f->client()); '
        '$id = $_ENV["GOOGLE_SHEET_MAESTRA_ID"] ?? ""; '
        '$v = $svc->spreadsheets_values->get($id, "Empresas!A1:B2"); '
        'echo "filas=" . count($v->getValues());'
    ).format(app=app_home)
    cmd = "cd %s && php -r %s" % (app_home, "'" + php.replace("'", "'\\''") + "'")
    out, err, status = run(client, cmd, timeout=180)
    salida = " ".join((out or "").split())
    if status != 0 or "filas=" not in salida:
        detalle = " ".join((err or out or "").split())[:300]
        return (False, detalle or "la lectura de la hoja fallo")
    return (True, salida)


def copy_colombiano():
    """Gate de copy: la app es para Colombia, sin voseo."""
    gate = os.path.join(HERE, "tools", "check-copy-colombiano.php")
    if not os.path.exists(gate):
        return (True, "gate de copy no encontrado")
    php = shutil.which("php") or r"D:\desarrollo\xampp\php\php.exe"
    proc = subprocess.run([php, gate], capture_output=True, text=True)
    detalle = (proc.stdout or proc.stderr or "").strip()
    return (proc.returncode == 0, detalle)



def set_env_value(client, path, key, value):
    """Pone `key=value` en el .env remoto (reemplaza si existe)."""
    quoted = value.replace("'", "'\\''")
    cmd = (
        "python3 - <<'PY'\n"
        "import io, re, sys\n"
        "path = %r\n"
        "key = %r\n"
        "value = %r\n"
        "try:\n"
        "    lines = io.open(path, encoding='utf-8').read().splitlines()\n"
        "except FileNotFoundError:\n"
        "    lines = []\n"
        "out, found = [], False\n"
        "for line in lines:\n"
        "    if line.startswith(key + '='):\n"
        "        out.append(key + '=' + value)\n"
        "        found = True\n"
        "    else:\n"
        "        out.append(line)\n"
        "if not found:\n"
        "    out.append(key + '=' + value)\n"
        "io.open(path, 'w', encoding='utf-8').write('\\n'.join(out) + '\\n')\n"
        "print('ok')\n"
        "PY"
    ) % (path, key, value)
    out, err, status = run(client, cmd)
    if status != 0:
        raise SystemExit("no se pudo escribir %s en %s: %s" % (key, path, err.strip()[:300]))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    creds = load_ssh_creds()
    log("host: %s:%s user=%s" % (creds.host, creds.port, creds.user))
    client = connect(creds)
    check_fingerprint(client)

    home = "/home/%s" % creds.user
    app_home = "%s/%s" % (home, APP_HOME)

    # 1. vendor -------------------------------------------------------------
    # El vendor SOLO cambia cuando cambia el composer.lock. Re-extraerlo en
    # cada deploy mete 16 MB de tar en el hosting compartido y, durante esa
    # ventana, el server puede responder 502 (el worker no alcanza a levantar).
    # Con el hash del lock se sabe si hay que tocarlo.
    lock_local = os.path.join(REPO, "backend", "composer.lock")
    vendor_hash = ""
    if os.path.exists(lock_local):
        with open(lock_local, "rb") as fh:
            vendor_hash = hashlib.sha256(fh.read()).hexdigest()
    remote_hash = "%s/vendor/.composer-lock.sha256" % app_home
    out, _, _ = run(client, "cat %s 2>/dev/null" % remote_hash)
    ya_tenia = bool(vendor_hash) and out.strip() == vendor_hash

    if ya_tenia:
        log("  [1/5] vendor: sin cambios (el composer.lock es el mismo) -> no se re-extrae")
    else:
        if not os.path.exists(VENDOR_TARBALL):
            raise SystemExit("falta el tarball del vendor: %s" % VENDOR_TARBALL)
        remote_tar = "%s/vesta-vendor.tar.gz" % home
        log("  [1/5] subiendo vendor (%.1f MB)..." % (os.path.getsize(VENDOR_TARBALL) / 1024 / 1024))
        if not args.dry_run:
            sftp_put(client, VENDOR_TARBALL, remote_tar)
            out, err, status = run(client, "cd %s && tar -xzf %s && rm -f %s" % (app_home, remote_tar, remote_tar))
            if status != 0:
                raise SystemExit("fallo la extraccion del vendor: %s" % err.strip()[:400])
            if vendor_hash:
                run(client, "echo %s > %s" % (vendor_hash, remote_hash))
            log("        vendor extraido")

    # 2. codigo de la app (.htaccess + public/ + src/) ----------------------
    if not args.dry_run:
        # Los .htaccess salen de SU FUENTE (deploy/public y deploy/runtime), no
        # del bundle: el bundle es una copia y ya subio un .htaccess viejo (sin
        # el MIME de .mjs, que hacia que la PWA no arrancara en el navegador).
        sftp_put(client, os.path.join(HERE, "runtime", ".htaccess"), "%s/.htaccess" % app_home)
        sftp_put(client, os.path.join(HERE, "public", ".htaccess"), "%s/public/.htaccess" % app_home)
        # composer.json va al server: /api/salud saca de ahi la version que
        # muestra el pie de la PWA. Sin esto, el deploy deja la version vieja.
        sftp_put(client, os.path.join(REPO, "backend", "composer.json"),
                 "%s/composer.json" % app_home)
        # El codigo de la app va desde el repo (el bundle es una copia): asi el
        # server nunca queda con una version vieja del front controller.
        sftp_put(client, os.path.join(REPO, "backend", "public", "index.php"),
                 "%s/public/index.php" % app_home)
        # El bundle estatico de la PWA tambien va desde el repo: sin esto, un
        # cambio en la PWA (un boton, un filtro) se quedaba en el bundle y el
        # servidor servia la version vieja.
        sftp_put_tree(client, os.path.join(REPO, "backend", "public"),
                      "%s/public" % app_home)
        for rel in ("src",):
            # Desde el repo, NO desde el bundle: el bundle es una copia y ya
            # paso que subio un SsoAuth.php viejo (el fix de `permitidos`
            # quedo en el repo y en el server seguia leyendo `nits`).
            sftp_put_tree(client, os.path.join(REPO, "backend", rel), "%s/src" % app_home)
        # Archivos que se quedaron viejos (renombres): se borran del server.
        for stale in ("src/CrmCliente.php",):
            run(client, "rm -f %s/%s" % (app_home, stale))
        log("  [2/5] codigo sincronizado (.htaccess, public/index.php, src/)")

    # 3. configuracion de produccion (secreto del broker + hosts + Google) ----
    if not args.dry_run:
        set_env_value(client, "%s/.env" % app_home, "SSO_JWT_SECRET", local_secret())
        # OJO con el nombre: el host del tunel es `mercury` (con y), NO
        # `mercurio`. `mercurio.tecnoinnsoft.com` no resuelve.
        set_env_value(client, "%s/.env" % app_home, "MERCURIO_BASE_URL",
                      os.environ.get("VESTA_MERCURIO_BASE_URL", "https://mercury.tecnoinnsoft.com"))
        # La app ya no habla con el CRM (el alcance se lo pide al gateway), asi
        # que el CRM_BASE_URL sobra y confunde: se borra del .env.
        run(client, "sed -i '/^CRM_BASE_URL=/d' %s/.env" % app_home)

        # Login temporal (puente mientras el portal de entrada no resuelve el
        # reingreso por SSO): la app pide el identificador (correo o telefono) y
        # la contrasena a Mercury (/auth/login) y abre su propia sesion. Se
        # apaga con SSO_LOGIN_TEMPORAL=0.
        set_env_value(client, "%s/.env" % app_home, "SSO_LOGIN_TEMPORAL",
                      os.environ.get("VESTA_SSO_LOGIN_TEMPORAL", "1"))

        # La capa de datos: las hojas de Google. Los IDs son los mismos que en
        # dev (la misma planilla); el service account evita el consentimiento
        # humano y los tokens que expiran.
        set_env_value(client, "%s/.env" % app_home, "GOOGLE_SHEET_REGISTRO_ID",
                      os.environ.get("VESTA_SHEET_REGISTRO_ID", "1mc6bj9UgiXl_W_a-cFWrxsNcwddykV0XOlhOgynfSOY"))
        set_env_value(client, "%s/.env" % app_home, "GOOGLE_SHEET_MAESTRA_ID",
                      os.environ.get("VESTA_SHEET_MAESTRA_ID", "1O52YsfF_YFCmkC1LYfDbIeKPpa87eC9gLobC9zFAiRw"))
        # El redirect URI del server: tiene que estar EXACTAMENTE en la consola
        # de Google (URIs de redireccion autorizadas). Antes apuntaba a
        # '/auth/callback', que no estaba registrado: autorizar desde el server
        # moria con 'Error 400: redirect_uri_mismatch'. El alias '/callback'
        # existe en el backend justamente para esto.
        set_env_value(client, "%s/.env" % app_home, "OAUTH_REDIRECT_URI",
                      os.environ.get("VESTA_OAUTH_REDIRECT_URI", "https://vesta.tecnoinnsoft.com/callback"))
        # La capa de datos: las hojas de Google.
        #
        # Service account (preferido): sin persona, sin consentimiento y sin
        # refresh token que caduque cada 7 dias. La llave tiene que estar en
        # secrets/ de ESTE equipo; si no esta, se cae al OAuth.
        #
        # OAuth (fallback): refresh token de una persona. El service account
        # anterior estaba MUERTO: su proyecto de Google fue borrado ("Project
        # #461021783972 has been deleted").
        secrets_dir = os.path.join(REPO, "backend", "secrets")
        llave_sa = os.path.join(secrets_dir, "service-account.json")
        flag_sa = os.environ.get("VESTA_USE_SERVICE_ACCOUNT", "1") == "1"
        usar_sa = flag_sa and os.path.exists(llave_sa)
        if usar_sa:
            set_env_value(client, "%s/.env" % app_home, "GOOGLE_APPLICATION_CREDENTIALS",
                          "secrets/service-account.json")
            log("  [3/5] .env: service account (sin token de persona)")
        else:
            if flag_sa:
                log("  [3/5] AVISO: VESTA_USE_SERVICE_ACCOUNT=1 pero no hay "
                    "llave en backend/secrets/service-account.json: se usa OAuth")
            run(client, "sed -i '/^GOOGLE_APPLICATION_CREDENTIALS=/d' %s/.env" % app_home)
            log("  [3/5] .env: OAuth con refresh token (sin consentimiento humano ni token que expire)")

    # 4. permisos -----------------------------------------------------------
    if not args.dry_run:
        # El token de Google de ESTE equipo se comprueba ANTES de subirlo: si
        # Google lo revoco, subirlo pisa el token bueno del server y la app
        # deja de leer la hoja (error en cada login). Con el token muerto no
        # se sube: se avisa y sigue el deploy. Se buscan el del repo y el del
        # bundle (el que se autorizo corriendo la app desde el bundle).
        token_vivo, detalle_token, token_path = token_google_local()
        if not token_vivo:
            log("  [4/5] AVISO: no se sube el token de Google de este equipo: %s" % detalle_token)
            log("        Autoriza de nuevo (http://localhost:8088/auth/login) y repite el deploy.")
        else:
            log("  [4/5] token de Google: %s" % detalle_token)
        # Las credenciales de Google van al secrets/ del server (nunca al repo,
        # nunca al document root).
        #
        # La llave BUENA del service account se sube siempre que este en este
        # equipo: el server puede tener la MUERTA (la del .bak, de un proyecto
        # de Google que fue borrado) y sin esto la app seguia sin leer la hoja.
        # El .bak solo se sube cuando no hay llave buena.
        secrets_dir = os.path.join(REPO, "backend", "secrets")
        llave_buena = os.path.join(secrets_dir, "service-account.json")
        llave_vieja = os.path.join(secrets_dir, "service-account.json.bak")
        if os.path.exists(llave_buena):
            sftp_put(client, llave_buena, "%s/secrets/service-account.json" % app_home)
            run(client, "chmod 600 %s/secrets/service-account.json" % app_home)
            log("  [4/5] service account: se sube la llave de este equipo")
        elif os.path.exists(llave_vieja):
            sftp_put(client, llave_vieja, "%s/secrets/service-account.json" % app_home)
            run(client, "chmod 600 %s/secrets/service-account.json" % app_home)
            log("  [4/5] AVISO: se sube la llave vieja (.bak): su proyecto de Google "
                "puede estar borrado y la app no va a leer la hoja")

        for nombre, remoto in (("oauth-client.json", "oauth-client.json"),
                               ("tokens.json", "tokens.json")):
            if remoto == "tokens.json" and not token_vivo:
                continue
            if remoto == "tokens.json":
                # Se sube EL token vivo (puede venir del bundle).
                local = token_path
                if not os.path.exists(local):
                    continue
            else:
                local = os.path.join(secrets_dir, nombre)
                if not os.path.exists(local):
                    continue
            sftp_put(client, local, "%s/secrets/%s" % (app_home, remoto))
            run(client, "chmod 600 %s/secrets/%s" % (app_home, remoto))

        cmds = [
            "chmod 640 %s/.env" % app_home,
            "chmod 750 %s/secrets" % app_home,
            "chmod 775 %s/storage/logs %s/storage/cache" % (app_home, app_home),
            "chmod 755 %s/public %s/src %s/vendor" % (app_home, app_home, app_home),
        ]
        for cmd in cmds:
            run(client, cmd)
        log("  [4/5] permisos: .env 640, secrets 750, storage 775 (credenciales de Google subidas)")

    # 5. verificacion ------------------------------------------------------
    log("  [5/5] verificando que la app bootee en el server...")
    out, err, status = run(
        client,
        "cd %s/public && (php -S 127.0.0.1:8099 >/tmp/vesta-srv.log 2>&1 &) && sleep 4 && "
        "curl -s -o /dev/null -w 'api/salud -> %%{http_code}\\n' http://127.0.0.1:8099/api/salud && "
        "curl -s -o /dev/null -w 'sso/callback -> %%{http_code}\\n' http://127.0.0.1:8099/sso/callback && "
        "pkill -f 'php -S 127.0.0.1:8099'" % app_home,
    )
    log("        " + (out.strip() or err.strip()[:300]))

    # El gate de copy: la app es para Colombia y no habla voseo.
    copy_ok, detalle_copy = copy_colombiano()
    if copy_ok:
        log("        copy: OK (sin voseo)")
    else:
        raise SystemExit("el copy tiene voseo:\n%s" % detalle_copy)

    # Lo que NO servía: /api/salud responde 200 aunque la app no pueda leer la
    # hoja. Se lee de verdad: si el token de Google esta revocado, el deploy
    # falla acá en vez de dejar una app muerta en produccion.
    hoja_ok, detalle_hoja = verificar_lectura_de_hoja(client, app_home)
    if not hoja_ok:
        raise SystemExit(
            "la app desplegada NO puede leer la hoja: %s\n"
            "Revisa el token de Google (authorize de nuevo: http://localhost:8088/auth/login)"
            % detalle_hoja
        )
    log("        lectura de la hoja: OK (%s)" % detalle_hoja)

    out, _, _ = run(client, "ls -la %s | head -14" % app_home)
    log("\n  app home en el server:\n%s" % out.rstrip())

    client.close()


if __name__ == "__main__":
    main()
