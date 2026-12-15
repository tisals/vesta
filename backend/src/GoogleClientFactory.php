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

    public function isServiceAccount(): bool
    {
        $p = $_ENV['GOOGLE_APPLICATION_CREDENTIALS'] ?? null;
        return $p && file_exists($this->secretsDir . '/' . ltrim($p, '/\\'));
    }

    public function hasRefreshToken(): bool
    {
        if (!file_exists($this->tokenPath())) {
            return false;
        }
        $t = json_decode((string)file_get_contents($this->tokenPath()), true);
        return !empty($t['refresh_token']);
    }

    /** Build a client, wired to whichever credential mode is available. */
    public function client(): Client
    {
        $client = new Client();
        $client->setApplicationName('Control de Asistencias BRP');
        $client->setScopes(self::SCOPES);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        if ($this->isServiceAccount()) {
            $path = $this->secretsDir . '/' . ltrim($_ENV['GOOGLE_APPLICATION_CREDENTIALS'], '/\\');
            $client->setAuthConfig($path);
            return $client;
        }

        $cfgPath = $this->oauthConfigPath();
        if (!file_exists($cfgPath)) {
            throw new \RuntimeException(
                "Falta la credencial. Poné el JSON del cliente OAuth en {$this->oauthConfigPath()} " .
                "o una service account en GOOGLE_APPLICATION_CREDENTIALS."
            );
        }
        $cfg = json_decode((string)file_get_contents($cfgPath), true);
        $client->setClientId($cfg['web']['client_id']);
        $client->setClientSecret($cfg['web']['client_secret']);
        $client->setRedirectUri($_ENV['OAUTH_REDIRECT_URI'] ?? 'http://localhost:8088/callback');

        $tokenPath = $this->tokenPath();
        if (file_exists($tokenPath)) {
            $client->setAccessToken(json_decode((string)file_get_contents($tokenPath), true));
            // refreshToken() returns null when the token is still valid
            if ($client->getAccessToken() && $client->getAccessToken()['expires_at'] > time() + 60) {
                return $client;
            }
            if ($client->refreshToken()) {
                file_put_contents($tokenPath, json_encode($client->getAccessToken()));
                return $client;
            }
            throw new \RuntimeException(
                'El refresh token ya no sirve. Volvé a autorizar: /auth/login'
            );
        }

        throw new \RuntimeException('Todavia no hay autorizacion. Abrí /auth/login una vez.');
    }

    /** The URL the psychologist has to open to grant access. */
    public function authUrl(): string
    {
        $client = $this->client();
        return $client->createAuthorizationUrl([
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => true,
        ]);
    }

    /** Exchange the one-time code for a refresh token and store it. */
    public function storeTokenFromCode(string $code): void
    {
        $client = $this->client();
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
