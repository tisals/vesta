"""Inspeccion del dominio tecnoinnsoft.com en el host web cloud."""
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
fp = "SHA256:" + base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip("=")
print("fingerprint del host:", fp)
print("documentado en el repo: SHA256:AcSYvwspLSe7An35NW4IEoCU076ktEiu0ELazN9UKqo")


def run(cmd, timeout=180):
    stdin, stdout, stderr = client.exec_command(cmd, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    stdout.channel.recv_exit_status()
    return out, err


for cmd in [
    "ls -la ~/domains/",
    "ls -la ~/domains/tecnoinnsoft.com/ 2>/dev/null",
    "ls -la ~/domains/tecnoinnsoft.com/public_html/ 2>/dev/null | head -30",
    "ls -la ~/domains/tecnoinnsoft.com/public_html/vesta/ 2>/dev/null | head -20",
    "ls -la ~/domains/tecnoinnsoft.com/public_html/vesta/vesta-cloud-2026-12-16-22-13/ 2>/dev/null | head -20",
    "find ~/domains/tecnoinnsoft.com -maxdepth 2 -name '*.conf' -o -maxdepth 2 -name 'lsws*' -o -maxdepth 2 -name '.htaccess' 2>/dev/null | head -20",
    "hostname -I 2>/dev/null; curl -s -m 10 https://api.ipify.org 2>/dev/null; echo",
    "ls -la ~/domains/tecnoinnsoft.com/public_html/ 2>/dev/null | grep -i vesta",
]:
    out, err = run(cmd)
    print("\n$ %s" % cmd)
    print(out.rstrip() or "(vacio)")
    if err.strip():
        print("  [stderr] " + err.strip()[:200])

client.close()
