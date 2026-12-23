/* ============================================================================
   Configuración de la PWA — el ÚNICO lugar que cambia por entorno.

   `apiBase` admite tres formas:

     '/api'                    la API vive en la RAÍZ del origen (mismo origen).
                               Es el caso por defecto: funciona igual si el
                               bundle se publica en la raíz del subdominio o en
                               un subdirectorio, porque la barra inicial ancla
                               la ruta al origen.
     './api'                   la API vive al lado del bundle, dentro de su
                               mismo directorio. Solo sirve si el server monta
                               la API ahí (no es el caso de index.php).
     'https://host/v1/api'     la API vive en otro host. En ese caso el backend
                               tiene que tener este origen en APP_ORIGINS.

   La forma relativa se resuelve contra la URL del documento, así que no hay
   que escribir el dominio en ningún lado.
   ============================================================================ */

window.APP_CONFIG = {
  apiBase: '/api',
  /*
   * Link de autorizacion de Google (para renovar el acceso a la hoja).
   *
   * El flujo OAuth de la app usa una redireccion `localhost`, asi que la
   * autorizacion se hace en la MAQUINA donde corre la app local (el bundle en
   * el 8088) y despues el deploy sube ese token al server. Por eso el link
   * apunta al equipo del administrador y no al server.
   */
  googleAuthUrl: 'http://localhost:8088/auth/login',
};
