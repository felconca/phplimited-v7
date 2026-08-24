<?php

/**
 * TokenService
 *
 * Pure PHP JWT — no Composer, no dependencies.
 * Implements HS256 signing.
 *
 * Generates two tokens:
 *   access  token  – short-lived  (default 15 min)  → stored in HttpOnly cookie
 *   refresh token  – long-lived   (default 7 days)  → stored in HttpOnly cookie
 *
 * Config keys read from config.php:
 *   jwt.secret           – signing secret (required, min 32 chars recommended)
 *   jwt.access_ttl       – access token TTL in seconds  (default 900 = 15 min)
 *   jwt.refresh_ttl      – refresh token TTL in seconds (default 604800 = 7 days)
 *   jwt.cookie_prefix    – prefix for cookie names      (default 'app')
 *   jwt.secure           – set Secure flag on cookies   (default true)
 *   jwt.same_site        – SameSite policy              (default 'Strict')
 */
class TokenService
{
    // Remove typed properties for PHP 5.6–7.4 compatibility
    private $secret;
    private $accessTtl;
    private $refreshTtl;
    private $cookiePrefix;
    private $secure;
    private $sameSite;

    public function __construct(array $jwtConfig)
    {
        $this->secret       = isset($jwtConfig['secret'])        ? $jwtConfig['secret'] : '';
        $this->accessTtl    = isset($jwtConfig['access_ttl'])    ? (int)$jwtConfig['access_ttl']  : 900;
        $this->refreshTtl   = isset($jwtConfig['refresh_ttl'])   ? (int)$jwtConfig['refresh_ttl'] : 604800;
        $this->cookiePrefix = isset($jwtConfig['cookie_prefix']) ? $jwtConfig['cookie_prefix'] : 'app';
        $this->secure       = isset($jwtConfig['secure'])        ? (bool)$jwtConfig['secure'] : true;
        $this->sameSite     = isset($jwtConfig['same_site'])     ? $jwtConfig['same_site'] : 'Strict';

        if (empty($this->secret)) {
            throw new RuntimeException('JWT secret is not set in config.php under jwt.secret');
        }
    }

    // ── Token generation ──────────────────────────────────────────────────────

    /**
     * Generate both tokens and write them to HttpOnly cookies.
     * Returns the token pair as an array (useful for returning in the response body too).
     *
     * $payload = any user data to embed, e.g. ['id' => 1, 'role' => 'admin']
     */
    public function issue(array $payload)
    {
        $now = time();

        $accessPayload = array_merge($payload, array(
            'type' => 'access',
            'iat'  => $now,
            'exp'  => $now + $this->accessTtl,
        ));

        $refreshSub = null;
        if (isset($payload['id'])) {
            $refreshSub = $payload['id'];
        } elseif (isset($payload['sub'])) {
            $refreshSub = $payload['sub'];
        }
        $refreshPayload = array(
            'sub'  => $refreshSub,
            'type' => 'refresh',
            'iat'  => $now,
            'exp'  => $now + $this->refreshTtl,
        );

        $accessToken  = $this->encode($accessPayload);
        $refreshToken = $this->encode($refreshPayload);

        $this->setCookie('access_token',  $accessToken,  $this->accessTtl);
        $this->setCookie('refresh_token', $refreshToken, $this->refreshTtl);

        return array(
            'access_token'      => $accessToken,
            'refresh_token'     => $refreshToken,
            'expires_access'    => $this->accessTtl,
            'expires_refresh'   => $this->refreshTtl,
            'token_type'        => 'Bearer',
        );
    }

    /**
     * Rotate tokens — verify the refresh token then issue a fresh pair.
     * Call this on your /refresh endpoint.
     */
    public function refresh(array $payload)
    {
        $token   = $this->getRefreshTokenFromCookie();
        $refreshPayload = $this->verify($token, 'refresh');

        // If a payload is provided, use it for issuing a new token (allows full custom payload)
        if ($payload !== null) {
            return $this->issue($payload);
        }

        // Otherwise, fallback to your usual rehydration logic (see previous implementation)
        $sub = isset($refreshPayload['sub']) ? $refreshPayload['sub'] : null;
        if (!$sub) {
            throw new \RuntimeException('Refresh token missing sub (user id)');
        }

        $user = $this->getUserById($sub); // <-- Replace with your real user lookup

        if (!$user) {
            throw new \RuntimeException('User not found for refresh.');
        }

        return $this->issue($payload);
    }

    /**
     * Clear both token cookies (logout).
     */
    public function revoke()
    {
        $this->clearCookie('access_token');
        $this->clearCookie('refresh_token');
    }

    // ── Token verification ────────────────────────────────────────────────────

    /**
     * Verify and decode a JWT string.
     * Throws RuntimeException on any failure.
     *
     * $expectedType = 'access' | 'refresh' | null (skip type check)
     */
    public function verify($token, $expectedType = 'access')
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid token format.');
        }

        list($headerB64, $payloadB64, $sig) = $parts;

        // Verify signature
        $expected = $this->sign("{$headerB64}.{$payloadB64}");
        if (!hash_equals($expected, $sig)) {
            throw new RuntimeException('Token signature is invalid.');
        }

        $payload = json_decode($this->base64UrlDecode($payloadB64), true);
        if (!is_array($payload)) {
            throw new RuntimeException('Token payload is malformed.');
        }

        // Always return the actual payload stored inside the token,
        // regardless of extra claims or fields

        // Check expiry
        if (isset($payload['exp']) && time() > $payload['exp']) {
            throw new RuntimeException('Token has expired.');
        }

        // Check type
        $tokenType = isset($payload['type']) ? $payload['type'] : '';
        if ($expectedType !== null && $tokenType !== $expectedType) {
            throw new RuntimeException("Expected [{$expectedType}] token, got [{$tokenType}].");
        }

        // Only return the payload as was specified at token issue time,
        // stripping out JWT technical claims like iat, exp, and type
        $originalPayload = $payload;
        foreach (['iat', 'exp', 'type'] as $claim) {
            unset($originalPayload[$claim]);
        }

        return $originalPayload;
    }

    /**
     * Read and verify the access token from the cookie.
     * Returns the decoded payload.
     */
    public function verifyFromCookie()
    {
        $authHeader = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';

        // str_starts_with() not available < PHP 8
        if (is_string($authHeader) && strlen($authHeader) > 7 && substr($authHeader, 0, 7) === 'Bearer ') {
            $token = substr($authHeader, 7);
            return $this->verify($token, 'access');
        }

        // Fallback to cookie (browser without Authorization header)
        $cookieName = "{$this->cookiePrefix}_access_token";
        $token      = isset($_COOKIE[$cookieName]) ? $_COOKIE[$cookieName] : '';

        if (empty($token)) {
            throw new RuntimeException('Access token is missing.');
        }

        return $this->verify($token, 'access');
    }

    // ── Cookie helpers ────────────────────────────────────────────────────────

    // PHP 7.3+ supports options array, fallback for PHP <7.3
    private function setCookie($name, $value, $ttl)
    {
        $cookieName = "{$this->cookiePrefix}_{$name}";
        $expires    = time() + $ttl;

        if (PHP_VERSION_ID >= 70300) {
            setcookie(
                $cookieName,
                $value,
                array(
                    'expires'  => $expires,
                    'path'     => '/',
                    'httponly' => true,
                    'secure'   => $this->secure,
                    'samesite' => $this->sameSite,
                )
            );
        } else {
            // No SameSite support, just basic flags for older PHP
            setcookie(
                $cookieName,
                $value,
                $expires,
                '/', // path
                '',  // domain
                $this->secure,
                true // httponly
            );
            // SameSite cannot be set pre-7.3 in core, unless using header()
        }
    }

    private function clearCookie($name)
    {
        $cookieName = "{$this->cookiePrefix}_{$name}";
        $expires    = time() - 3600;

        if (PHP_VERSION_ID >= 70300) {
            setcookie(
                $cookieName,
                '',
                array(
                    'expires'  => $expires,
                    'path'     => '/',
                    'httponly' => true,
                    'secure'   => $this->secure,
                    'samesite' => $this->sameSite,
                )
            );
        } else {
            setcookie(
                $cookieName,
                '',
                $expires,
                '/',
                '',
                $this->secure,
                true
            );
        }
    }

    private function getRefreshTokenFromCookie()
    {
        $cookieName = "{$this->cookiePrefix}_refresh_token";
        $token      = isset($_COOKIE[$cookieName]) ? $_COOKIE[$cookieName] : '';

        if (empty($token)) {
            throw new RuntimeException('Refresh token cookie is missing.');
        }

        return $token;
    }

    // ── JWT encoding internals ────────────────────────────────────────────────

    private function encode($payload)
    {
        $headerArr = array('alg' => 'HS256', 'typ' => 'JWT');
        $header  = $this->base64UrlEncode(json_encode($headerArr));
        $payload = $this->base64UrlEncode(json_encode($payload));
        $sig     = $this->sign("{$header}.{$payload}");

        return "{$header}.{$payload}.{$sig}";
    }

    private function sign($data)
    {
        return $this->base64UrlEncode(
            hash_hmac('sha256', $data, $this->secret, true)
        );
    }

    private function base64UrlEncode($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode($data)
    {
        // Fix padding for legacy base64
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
