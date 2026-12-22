<?php
/**
 * SsoLoginPage — pantalla de login temporal de Vesta.
 *
 * Es un puente mientras el portal de entrada no resuelve el reingreso por
 * SSO: el formulario pide el identificador (el correo o el teléfono) y la
 * contraseña y los manda a `POST /sso/login`, que valida contra Mercury
 * (`POST /auth/login`) y abre la sesión de la app con el mismo flujo de
 * identidad y alcance que el callback del SSO.
 *
 * No guarda cuentas ni contraseñas: solo pinta el formulario.
 */

namespace App;

final class SsoLoginPage
{
    /**
     * @param bool $challenge el broker pidio el codigo del segundo factor:
     *                       la pantalla pide el codigo en vez de las credenciales
     *                       (las quedan guardadas en la sesion del servidor).
     * @param string $email   a quien se le mando el codigo (para mostrarlo).
     */
    public static function render(string $error = '', string $returnTo = '/pwa/', bool $challenge = false, string $email = ''): string
    {
        $errorHtml = $error === ''
            ? ''
            : '<p class="error" role="alert">' . self::escapar($error) . '</p>';
        $retorno = self::escapar($returnTo);

        if ($challenge) {
            $subtitulo = 'Te enviamos un código a <strong>' . self::escapar($email)
                . '</strong>. Ingresa el código para continuar.';
            $formulario = '<form method="post" action="/sso/login">'
                . '<input type="hidden" name="return_to" value="' . $retorno . '">'
                . '<div class="campo">'
                . '<label for="code">Código de verificación</label>'
                . '<input id="code" name="code" type="text" inputmode="numeric"'
                . ' autocomplete="one-time-code" maxlength="8" placeholder="6 dígitos" required autofocus>'
                . '</div>'
                . '<button type="submit">Verificar</button>'
                . '</form>';
        } else {
            $subtitulo = 'Ingresa con tu cuenta para ver la cobertura y los resultados.';
            $formulario = '<form method="post" action="/sso/login">'
                . '<input type="hidden" name="return_to" value="' . $retorno . '">'
                . '<div class="campo">'
                . '<label for="identificador">Correo o teléfono</label>'
                . '<input id="identificador" name="identificador" type="text" autocomplete="username" required autofocus>'
                . '</div>'
                . '<div class="campo">'
                . '<label for="password">Contraseña</label>'
                . '<input id="password" name="password" type="password" autocomplete="current-password" required>'
                . '</div>'
                . '<label class="recordar">'
                . '<input type="checkbox" name="recordar" value="1">'
                . '<span>Recordar este dispositivo</span>'
                . '</label>'
                . '<button type="submit">Entrar</button>'
                . '</form>';
        }

        return <<<HTML
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vesta — Iniciar sesión</title>
<meta name="theme-color" content="#004843">
<style>
  :root { color-scheme: light; }
  * { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh; display: grid; place-items: center;
    padding: 24px; background: #f4f6f5; color: #1c2b29;
    font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  }
  .carta {
    width: 100%; max-width: 380px; background: #fff; border-radius: 14px;
    border: 1px solid #dce3e1; box-shadow: 0 8px 28px rgba(0, 72, 67, .08);
    padding: 28px 24px;
  }
  h1 { margin: 0 0 4px; font-size: 1.35rem; color: #004843; }
  .sub { margin: 0 0 20px; font-size: .9rem; color: #5b6b68; }
  label { display: block; font-size: .85rem; font-weight: 600; margin: 0 0 6px; }
  .campo { margin-bottom: 16px; }
  input[type="text"], input[type="password"] {
    width: 100%; padding: 11px 12px; font-size: 1rem; border-radius: 9px;
    border: 1px solid #c4cfcc; background: #fff; color: inherit;
  }
  input:focus { outline: 2px solid #007a70; outline-offset: 1px; border-color: #007a70; }
  button {
    width: 100%; padding: 12px; font-size: 1rem; font-weight: 600; cursor: pointer;
    border: 0; border-radius: 9px; background: #004843; color: #fff;
  }
  button:hover { background: #00655c; }
  .error {
    margin: 0 0 16px; padding: 10px 12px; border-radius: 9px; font-size: .9rem;
    background: #fdecea; border: 1px solid #f3b8b2; color: #8a2018;
  }
  .nota { margin: 18px 0 0; font-size: .8rem; color: #7a8885; text-align: center; }
  .recordar {
    display: flex; align-items: center; gap: 8px; margin: -4px 0 18px;
    font-size: .85rem; color: #46584f; cursor: pointer;
  }
  .recordar input { width: 16px; height: 16px; accent-color: #004843; }
</style>
</head>
<body>
<main class="carta">
  <h1>Vesta</h1>
  <p class="sub">{$subtitulo}</p>
  {$errorHtml}
  {$formulario}
  <p class="nota">Acceso temporal mientras se habilita el portal.</p>
</main>
</body>
</html>
HTML;
    }

    private static function escapar(string $texto): string
    {
        return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
