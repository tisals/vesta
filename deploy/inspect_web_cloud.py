"""Inspeccion del host web cloud (donde vive el hosting WordPress)."""
import os
import sys
import time

sys.path.insert(0, r"D:\desarrollo\Marketing")
from tools.prod_env import load_ssh_creds  # noqa: E402

import paramiko  # noqa: E402

creds = load_ssh_creds()
print("host:", creds.host, "port:", creds.port, "user:", creds.user)

client = paramiko.SSHClient()
client.set_missing_host_key_policy(paramiko.AutoAddPolicy())

last = None
for attempt in range(1, 6):
    try:
        client.connect(creds.host, port=creds.port, username=creds.user,
                       password=creds.password, timeout=30)
        break
    except Exception as exc:
        last = exc
        print("  intento %d: %s" % (attempt, type(exc).__name__))
        time.sleep(attempt * 5)
else:
    sys.exit("no se pudo conectar: %s" % last)

# Huella del host (comparar con docs/Hosting/acceso SSh.md)
key = client.get_transport().get_remote_server_key()
print("fingerprint ED25519:", "SHA256:" + key.get_fingerprint().hex()[:32] if key.get_name() == "ssh-ed25519" else key.get_name())


def run(cmd, timeout=120):
    stdin, stdout, stderr = client.exec_command(cmd, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    status = stdout.channel.recv_exit_status()
    return out, err, status


for cmd in [
    "hostname; uname -a; id",
    "ls -la ~ 2>/dev/null | head -30",
    "ls -la ~/public_html 2>/dev/null | head -40",
    "which php php8.1 php8.2 php8.3 2>/dev/null; php -v 2>/dev/null | head -2",
    "ls /usr/local/lsws 2>/dev/null | head; ls /etc/nginx 2>/dev/null | head -5; ls /etc/apache2 2>/dev/null | head -5; ls /usr/local/apache 2>/dev/null | head -5",
    "df -h /home 2>/dev/null | tail -2; free -m | head -2",
]:
    out, err, status = run(cmd)
    print("\n$ %s" % cmd)
    print(out.strip() or "(vacio)")
    if err.strip():
        print("  [stderr] " + err.strip()[:300])

client.close()
