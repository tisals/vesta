"""Como sirve el host el hostname vesta.tecnoinnsoft.com (docroot del vhost)."""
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


def run(cmd, timeout=240):
    stdin, stdout, stderr = client.exec_command(cmd, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    stdout.channel.recv_exit_status()
    return out, err


CMDS = [
    # Como responde el servidor para el hostname vesta (con el Host correcto).
    "curl -s -k -o /dev/null -w 'https vesta        -> %{http_code} (root: %{redirect_url})\\n' --resolve vesta.tecnoinnsoft.com:443:127.0.0.1 https://vesta.tecnoinnsoft.com/",
    "curl -s -k -o /dev/null -w 'https vesta api     -> %{http_code}\\n' --resolve vesta.tecnoinnsoft.com:443:127.0.0.1 https://vesta.tecnoinnsoft.com/api/salud",
    "curl -s -k -o /dev/null -w 'https vesta public/ -> %{http_code}\\n' --resolve vesta.tecnoinnsoft.com:443:127.0.0.1 https://vesta.tecnoinnsoft.com/public/",
    "curl -s -k -o /dev/null -w 'http vesta         -> %{http_code}\\n' -H 'Host: vesta.tecnoinnsoft.com' http://127.0.0.1/",
    "curl -s -k -o /dev/null -w 'https principal    -> %{http_code}\\n' --resolve tecnoinnsoft.com:443:127.0.0.1 https://tecnoinnsoft.com/",
    # Donde mira LiteSpeed el docroot del subdominio.
    "grep -rl 'vesta' ~/domains/tecnoinnsoft.com/*.conf ~/domains/tecnoinnsoft.com/*.json ~/.lsws 2>/dev/null | head -5",
    "find /usr/local/lsws -maxdepth 4 -name '*.conf' 2>/dev/null | head -20",
    "ls -la ~/domains/tecnoinnsoft.com/public_html/vesta/public/ | head -12",
    "which tar gzip; tar --version | head -1",
]

for cmd in CMDS:
    out, err = run(cmd)
    print("\n$ " + cmd)
    print(out.rstrip()[:1500] or "(vacio)")
    if err.strip():
        print("  [stderr] " + err.strip()[:200])

client.close()
