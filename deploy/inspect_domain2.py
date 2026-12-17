"""Segunda inspeccion: IP real, .env, vendor, rewrite del subdominio y PHP."""
import base64
import hashlib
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

key = client.get_transport().get_remote_server_key()
print("fingerprint:", "SHA256:" + base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip("="))


def run(cmd, timeout=240):
    stdin, stdout, stderr = client.exec_command(cmd, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    stdout.channel.recv_exit_status()
    return out, err


D = "~/domains/tecnoinnsoft.com/public_html"
V = D + "/vesta"

CMDS = [
    "curl -s -m 10 https://api.ipify.org; echo",
    "ls -la " + V + " | head -20",
    "ls " + V + "/vendor 2>&1 | head -3",
    "grep -E '^(MERCURIO_BASE_URL|SSO_APP_SLUG|SSO_SHELL_URL|CRM_BASE_URL|SSO_REQUIRED|ASISTENCIA_CAPA|APP_ORIGINS)=' " + V + "/.env",
    "grep -E '^SSO_JWT_SECRET=' " + V + "/.env | cut -c1-24",
    "cat " + D + "/.htaccess",
    "ls -la " + V + "/public/ | head -15",
    "ls -la " + V + "/storage/ " + V + "/storage/logs 2>&1 | head -15",
    "ls -a ~/domains/tecnoinnsoft.com/",
]

for cmd in CMDS:
    out, err = run(cmd)
    print("\n$ " + cmd)
    print(out.rstrip()[:2500] or "(vacio)")
    if err.strip():
        print("  [stderr] " + err.strip()[:200])

client.close()
