"""Como esta configurado el vhost de tecnoinnsoft.com y que permisos hay."""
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
    "ls -la /usr/local/lsws/conf/vhosts/ 2>&1 | head -20",
    "ls -la /usr/local/lsws/conf/vhosts/tecnoinnsoft.com/ 2>&1 | head -20",
    "cat /usr/local/lsws/conf/vhosts/tecnoinnsoft.com/*.conf 2>/dev/null | head -60",
    "ls -la ~/domains/tecnoinnsoft.com/.lsphp 2>&1 | head -8; ls ~/domains/tecnoinnsoft.com/ -a",
    "grep -rn 'subdomain\\|autoSubdomain\\|extDocRoot' /usr/local/lsws/conf/vhosts/ 2>/dev/null | head -10",
    "ls -la ~/domains/tecnoinnsoft.com/public_html/vesta/storage/ ~/domains/tecnoinnsoft.com/public_html/vesta/storage/logs 2>&1 | head -12",
]

for cmd in CMDS:
    out, err = run(cmd)
    print("\n$ " + cmd)
    print(out.rstrip()[:2500] or "(vacio)")
    if err.strip():
        print("  [stderr] " + err.strip()[:200])

client.close()
