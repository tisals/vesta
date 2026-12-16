# Credenciales del servidor

Este directorio NO viaja en el bundle de despliegue (queda vacio a proposito) y
NO se versiona.

## Que va aca

| Archivo | Para que |
|---|---|
| `oauth-client.json` | Cliente OAuth de Google (opcion A). El `.env` apunta al redirect URI `https://vesta.tecnoinnsoft.com/auth/callback`. |
| `service-account.json` | Service account de Google (opcion B). Se referencia con `GOOGLE_APPLICATION_CREDENTIALS=secrets/service-account.json`. |

## Reglas

1. El JSON se sube por FTP/SFTP al servidor, a este directorio, y nunca a un repo.
2. Permisos recomendados: `600` (o `640` con el grupo del usuario de PHP).
3. El `.env` (que va un nivel arriba del document root) NO va en el document root:
   si queda ahi, queda expuesto.
