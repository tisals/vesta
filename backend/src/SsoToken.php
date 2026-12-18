<?php
/**
 * SsoToken — verificación del JWT que devuelve el broker.
 *
 * El broker (Mercury) entrega un JWT HS256 con `iss=mercurio-sso-broker`,
 * `aud=<slug de la app>`, `iat` y `exp`. El módulo lo verifica por su cuenta,
 * sin delegar en el broker, y por tres motivos:
 *
 *   - `aud`: sin verificarlo, un token emitido para OTRO módulo (otro slug)
 *     pasa `/me/identity` y se aceptaría como identidad de esta app.
 *   - `exp`: un token vencido no debe abrir sesión.
 *   - `firma`: el secreto es de la app, no del broker entero.
 *
 * Mismo criterio que el módulo Faro (`SsoTokenVerifier`): HS256 a secas, la
 * firma comparada con hash_equals, y si falta el secreto en producción se
 * RECHAZA (fail-closed) en vez de aceptar sin verificar.
 */

namespace App;

final class SsoToken
{
    public const ALGORITMO = 'HS256';

    /**
     * @return array{ok:bool, claims:array<string,mixed>, error:?string}
     */
    public static function verificar(
        string $jwt,
        string $secreto,
        string $appSlug,
        ?int $ahora = null
    ): array {
        $partes = explode('.', $jwt);
        if (count($partes) !== 3) {
            return self::error('token malformado');
        }
        [$cabecera, $cuerpo, $firma] = $partes;

        $meta = json_decode(self::base64url($cabecera), true);
        if (!is_array($meta) || ($meta['alg'] ?? '') !== self::ALGORITMO) {
            /* "none" y los algoritmos asimétricos quedan fuera a propósito. */
            return self::error('algoritmo no permitido');
        }

        if ($secreto === '') {
            return self::error('falta el secreto del broker');
        }

        $esperada = hash_hmac('sha256', $cabecera . '.' . $cuerpo, $secreto, true);
        if (!hash_equals($esperada, self::base64url($firma))) {
            return self::error('firma inválida');
        }

        $claims = json_decode(self::base64url($cuerpo), true);
        if (!is_array($claims)) {
            return self::error('claims ilegibles');
        }

        $audiencia = $claims['aud'] ?? null;
        $audiencias = is_array($audiencia) ? $audiencia : [$audiencia];
        if (!in_array($appSlug, $audiencias, true)) {
            return self::error('token de otra aplicación');
        }

        $exp = $claims['exp'] ?? null;
        if (is_numeric($exp) && (int)$exp <= ($ahora ?? time())) {
            return self::error('token vencido');
        }

        return ['ok' => true, 'claims' => $claims, 'error' => null];
    }

    /**
     * @return array{ok:bool, claims:array<string,mixed>, error:?string}
     */
    private static function error(string $mensaje): array
    {
        return ['ok' => false, 'claims' => [], 'error' => $mensaje];
    }

    /** base64url → bytes (con el relleno que le falte). */
    private static function base64url(string $texto): string
    {
        $resto = strlen($texto) % 4;
        if ($resto > 0) {
            $texto .= str_repeat('=', 4 - $resto);
        }
        $binario = base64_decode(strtr($texto, '-_', '+/'), true);
        return $binario === false ? '' : $binario;
    }
}
