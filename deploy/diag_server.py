"""Diagnostico de la app en el server: autoload, php -S y el log."""
import sys
import time

sys.path.insert(0, r"D:\desarrollo\Marketing")
from tools.prod_env import load_ssh_creds  # noqa: E402

import paramiko  # noqa: E402

creds = load_ssh_creds()
client = paramiko.SSHClient()
client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
for attempt in range(1, 6):
    try:
        client.connect(creds.host, port=creds.port, username=creds.user,
                       password=creds.password, timeout=30)
        break
    except Exception as exc:
        print("  intento %d: %s" % (attempt, type(exc).__name__))
        time.sleep(attempt * 5)
else:
    sys.exit("no se pudo conectar")


def run(cmd, timeout=300):
    stdin, stdout, stderr = client.exec_command(cmd, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    stdout.channel.recv_exit_status()
    return out, err


APP = "~/domains/tecnoinnsoft.com/public_html/vesta"

CMDS = [
    "cd " + APP + " && php -r 'require \"vendor/autoload.php\"; echo \"autoload OK\\n\"; "
    "echo class_exists(\"Dotenv\\\\Dotenv\") ? \"dotenv OK\\n\" : \"dotenv FALLO\\n\";'",
    "cd " + APP + "/public && php -S 127.0.0.1:8099 -t . >/tmp/vesta-srv.log 2>&1 & sleep 5; "
    "curl -s -o /dev/null -w 'api/salud -> %{http_code}\\n' http://127.0.0.1:8099/api/salud; "
    "cat /tmp/vesta-srv.log | head -10; pkill -f 'php -S 127.0.0.1:8099'",
    "php -m | grep -iE 'openssl|curl|mbstring|json|pdo_mysql' | tr '\\n' ' '",
    "cd " + APP + " && php -r 'require \"vendor/autoload.php\"; "
    "$d = Dotenv\\Dotenv::createImmutable(__DIR__); $d->safeLoad(); "
    "echo \"MERCURIO_BASE_URL=\", ($_ENV[\"MERCURIO_BASE_URL\"] ?? \"(vacio)\"), \"\\n\"; "
    "echo \"SSO_APP_SLUG=\", ($_ENV[\"SSO_APP_SLUG\"] ?? \"(vacio)\"), \"\\n\"; "
    "echo \"SSO_JWT_SECRET len=\", strlen($_ENV[\"SSO_JWT_SECRET\"] ?? \"\"), \"\\n\";'",
]

for cmd in CMDS:
    out, err = run(cmd)
    print("\n$ " + cmd[:110])
    print(out.rstrip()[:1200] or "(vacio)")
    if err.strip():
        print("  [stderr] " + err.strip()[:300])

client.close()
