<?php
/**
 * GoogleClientFactory — one place that knows how to talk to Google.
 *
 * Two credential modes, chosen by what exists on disk:
 *
 *   OAuth (preferred)  the app acts as the psychologist who authorised it.
 *                       The Sheet's own history then names a person, which is
 *                       what an SGSST compliance record has to do. Needs a
 *                       browser consent once; the refresh token is reused.
 *
 *   Service account   no human in the loop, no consent, no token expiry. But
 *                       the Sheet records "service account" as the author,
 *                       and it has to be added as an editor on every sheet
 *                       it touches.
 *
 * The mode is decided by what is configured, not by a flag, so the same code
 * runs in both worlds.
 */

namespace App;

use Google\Client;
use Google\Service\Sheets;

class GoogleClientFactory
{
    public const SCOPES = [
        Sheets::SPREADSHEETS,
        'https://www.googleapis.com/auth/drive.file',
    ];

    private string $secretsDir;

    public function __construct(string $secretsDir)
    {
        $this->secretsDir = rtrim($secretsDir, '/\\');
    }

    private function tokenPath(): string
    {
        return $this->secretsDir . '/tokens.json';
    }

    /** The OAuth client downloaded from the Google Cloud console. */
    private function oauthConfigPath(): string
    {
        return $this->secretsDir . '/oauth-client.json';
    }

    /**
     * Ruta de la service account, resuelta desde la raíz del backend.
     *
     * GOOGLE_APPLICATION_CREDENTIALS llega como 'secrets/service-account.json'
     * (relativo a la raíz). Antes se anteponía el directorio de secretos y se
     * buscaba 'secrets/secrets/service-account.json', que nunca existe.
     */
    private function serviceAccountPath(): ?string
    {
        $p = Entorno::leer('GOOGLE_APPLICATION_CREDENTIALS');
        if ($p === null || $p === '') {
            return null;
        }
        $relativo = ltrim($p, '/\\');
        foreach ([
            dirname($this->secretsDir) . '/' . $relativo,
            $this->secretsDir . '/' . $relativo,
            $p,
        ] as $candidato) {
            if (file_exists($candidato)) {
                return $candidato;
            }
        }
        return null;
    }

    public function isServiceAccount(): bool
    {
        return $this->serviceAccountPath() !== null;
    }

    /**
     * Cuántos días le quedan al refresh token (null si no se sabe).
     *
     * Con la pantalla de consentimiento en modo "Pruebas", Google emite un
     * refresh token con vida de 7 días: `refresh_token_expires_in` dice
     * cuánto le queda y `created` cuándo se emitió. Sin esto, el token moría
     * un día sin avisar y la app se caía con un 500 ("El refresh token ya no
     * sirve"). Con un service account no aplica (no hay token de persona).
     *
     * @return int|null 0 = ya venció; null = no se sabe
     */
    public function refreshExpiraEnDias(): ?int
    {
        $ruta = $this->tokenPath();
        if (!file_exists($ruta)) {
            return null;
        }
        $token = json_decode((string)file_get_contents($ruta), true);
        if (!is_array($token)) {
            return null;
        }
        $vida = (int)($token['refresh_token_expires_in'] ?? 0);
        $creado = (int)($token['created'] ?? 0);
        if ($vida <= 0 || $creado <= 0) {
            return null;
        }
        $restante = ($creado + $vida) - time();
        if ($restante <= 0) {
            return 0;
        }
        return (int)floor($restante / 86400);
    }

    public function hasRefreshToken(): bool
    {
        if (!file_exists($this->tokenPath())) {
            return false;
        }
        $t = json_decode((string)file_get_contents($this->tokenPath()), true);
        return !empty($t['refresh_token']);
    }

    /**
     * Cliente OAuth configurado pero SIN token.
     *
     * Es el punto de partida del flujo de consentimiento: para generar la URL
     * de autorización y para intercambiar el código no hace falta ninguna
     * credencial todavía. Antes esto pasaba por client(), que exige el token,
     * y /auth/login respondía "Todavía no hay autorización" en un círculo.
     */
    private function oauthClient(): Client
    {
        $client = new Client();
        $client->setApplicationName('Control de Asistencias BRP');
        $client->setScopes(self::SCOPES);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        $cfgPath = $this->oauthConfigPath();
        if (!file_exists($cfgPath)) {
            throw new \RuntimeException(
                "Falta la credencial. Pon el JSON del cliente OAuth en {$this->oauthConfigPath()} " .
                "o una service account en GOOGLE_APPLICATION_CREDENTIALS."
            );
        }
        $cfg = json_decode((string)file_get_contents($cfgPath), true);
        $client->setClientId($cfg['web']['client_id']);
        $client->setClientSecret($cfg['web']['client_secret']);
        $client->setRedirectUri($_ENV['OAUTH_REDIRECT_URI'] ?? 'http://localhost:8088/callback');

        return $client;
    }

    /** Build a client, wired to whichever credential mode is available. */
    public function client(): Client
    {
        if ($this->isServiceAccount()) {
            $client = new Client();
            $client->setApplicationName('Control de Asistencias BRP');
            $client->setScopes(self::SCOPES);
            $client->setAuthConfig($this->serviceAccountPath());
            return $client;
        }

        $client = $this->oauthClient();

        $tokenPath = $this->tokenPath();
        if (file_exists($tokenPath)) {
            $token = json_decode((string)file_get_contents($tokenPath), true);
            if (!is_array($token) || empty($token['access_token'])) {
                throw new \RuntimeException(
                    'El token guardado está incompleto o corrupto. Vuelve a autorizar: /auth/login'
                );
            }
            $client->setAccessToken($token);

            /*
             * El token que devuelve Google trae created + expires_in, no
             * expires_at. isAccessTokenExpired() sabe calcularlo; leer
             * $token['expires_at'] a mano daba una clave indefinida, el guard
             * creía que estaba vencido y llamaba refreshToken() sin argumentos
             * (en apiclient v2 es refreshToken($refreshToken)).
             */
            if (!$client->isAccessTokenExpired()) {
                return $client;
            }

            $refresh = $client->getRefreshToken();
            if ($refresh === null) {
                throw new \RuntimeException(
                    'El token venció y no hay refresh token. Vuelve a autorizar: /auth/login'
                );
            }

            $nuevo = $client->fetchAccessTokenWithRefreshToken($refresh);
            if (!is_array($nuevo) || empty($nuevo['access_token']) || !empty($nuevo['error'])) {
                throw new \RuntimeException(
                    'El refresh token ya no sirve. Vuelve a autorizar: /auth/login'
                );
            }

            /* La librería conserva el refresh_token en el token nuevo. */
            file_put_contents($tokenPath, json_encode($client->getAccessToken()));
            return $client;
        }

        throw new \RuntimeException('Todavía no hay autorización. Abre /auth/login una vez.');
    }

    /** The URL the psychologist has to open to grant access. */
    public function authUrl(): string
    {
        /*
         * createAuthUrl($scope, $queryParams): el scope va como PRIMER
         * argumento y los params extra como segundo. Pasar un array asociativo
         * como primero hace que la librería pegue sus valores como scopes
         * ('...drive.file offline consent 1') y Google responde 400
         * invalid_scope. access_type y prompt ya vienen configurados en
         * oauthClient(); acá solo se suma include_granted_scopes.
         */
        $client = $this->oauthClient();
        return $client->createAuthUrl(
            implode(' ', self::SCOPES),
            ['include_granted_scopes' => 'true']
        );
    }

    /** Exchange the one-time code for a refresh token and store it. */
    public function storeTokenFromCode(string $code): void
    {
        $client = $this->oauthClient();
        $token = $client->fetchAccessTokenWithAuthCode($code);
        if (!empty($token['error'])) {
            throw new \RuntimeException('Google rechazo el codigo: ' . ($token['error_description'] ?? $token['error']));
        }
        if (empty($token['refresh_token'])) {
            throw new \RuntimeException(
                'Google no devolvio refresh_token. Revisa que la pantalla de consentimiento '
                . 'este PUBLICADA y no en modo "Pruebas".'
            );
        }
        file_put_contents($this->tokenPath(), json_encode($token));
    }
}
