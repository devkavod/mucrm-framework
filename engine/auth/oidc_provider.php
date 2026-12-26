<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\http\http;
use MUCRM\engine\support\clock;
use MUCRM\engine\support\session;
use RuntimeException;

/**
 * Login through an external provider with OpenID Connect ("Sign in with Google"): builds the
 * address of the provider, exchanges the code it returns, and checks the id_token (the signed
 * text that says who the person is).
 *
 *   // GET /login/google
 *   redirect(oidc_provider::from_config('google')->begin());
 *
 *   // GET /login/google/callback
 *   $identity = oidc_provider::from_config('google')->finish($_GET);
 *   auth::login_from_oidc($identity);
 *
 * begin() keeps three random values in the session, and finish() checks them: state (the answer
 * belongs to a login started here), nonce (the id_token was made for this login) and the PKCE
 * verifier (only who started the login can exchange the code). An app that calls
 * authorization_url() and identity_from_code() directly has to do these checks itself.
 *
 * In tests, use with_static_key() (HS256) instead of the provider's public keys (JWKS).
 */
final class oidc_provider
{
    /** Session key of the logins in progress: state => nonce, verifier, client and time. */
    private const SESSION_KEY = '__oidc';

    /** Seconds the person has to sign in at the provider. */
    private const LOGIN_SECONDS = 600;

    /** Logins in progress kept per session (several tabs). */
    private const MAX_PENDING = 5;

    private ?string $staticKey = null;

    private string $staticAlg = 'HS256';

    public function __construct(
        private string $issuer,
        private string $clientId,
        private string $clientSecret,
        private string $redirectUri,
        private string $authorizationEndpoint,
        private string $tokenEndpoint,
        private ?string $jwksUri = null,
    ) {
    }

    /**
     * Reads config auth.oidc.{name} (issuer, client_id, client_secret, redirect,
     * authorization_endpoint, token_endpoint, optional jwks_uri).
     */
    public static function from_config(string $name = 'default'): self
    {
        $cfg = config('auth.oidc.' . $name);

        if (!is_array($cfg)) {
            throw new RuntimeException("OIDC não configurado: auth.oidc.{$name}");
        }

        $issuer = (string) ($cfg['issuer'] ?? '');

        return new self(
            $issuer,
            (string) ($cfg['client_id'] ?? ''),
            (string) ($cfg['client_secret'] ?? ''),
            (string) ($cfg['redirect'] ?? $cfg['redirect_uri'] ?? ''),
            (string) ($cfg['authorization_endpoint'] ?? rtrim($issuer, '/') . '/authorize'),
            (string) ($cfg['token_endpoint'] ?? rtrim($issuer, '/') . '/token'),
            isset($cfg['jwks_uri']) ? (string) $cfg['jwks_uri'] : null,
        );
    }

    /**
     * Checks the id_token with this fixed key instead of downloading the provider's public keys.
     * For tests.
     */
    public function with_static_key(string $key, string $alg = 'HS256'): self
    {
        $clone = clone $this;
        $clone->staticKey = $key;
        $clone->staticAlg = $alg;

        return $clone;
    }

    /**
     * Starts a login: returns the provider's address to send the person to.
     *
     * @param list<string> $scopes
     */
    public function begin(array $scopes = ['openid', 'email', 'profile']): string
    {
        $state    = bin2hex(random_bytes(32));
        $nonce    = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));

        $pending         = self::pending_logins();
        $pending[$state] = ['nonce' => $nonce, 'verifier' => $verifier, 'client' => $this->client_key(), 'at' => clock::now()];

        session::set(self::SESSION_KEY, array_slice($pending, -self::MAX_PENDING, null, true));

        return $this->authorization_url($state, $nonce, $scopes, $verifier);
    }

    /**
     * Ends the login started by begin(), with the query string of the callback. Each login
     * ends once, in the same browser that started it.
     *
     * @param array<string, mixed> $query
     * @throws RuntimeException When the answer is not from a login started here.
     */
    public function finish(array $query): oidc_identity
    {
        $state   = is_string($query['state'] ?? null) ? $query['state'] : '';
        $pending = self::pending_logins();
        $login   = $state === '' ? null : ($pending[$state] ?? null);

        unset($pending[$state]);
        session::set(self::SESSION_KEY, $pending);

        if ($login === null || $login['client'] !== $this->client_key()) {
            throw new RuntimeException('Login OIDC não iniciado neste navegador, ou já expirado (state).');
        }

        if (isset($query['iss']) && $query['iss'] !== $this->issuer) {
            throw new RuntimeException('A resposta OIDC veio de outro provedor (iss).');
        }

        if (!is_string($query['code'] ?? null) || $query['code'] === '') {
            $error = is_string($query['error'] ?? null) ? preg_replace('/[^a-z_]/', '', $query['error']) : 'sem code';

            throw new RuntimeException("O provedor OIDC recusou o login: {$error}.");
        }

        return $this->identity_from_code($query['code'], $login['nonce'], $login['verifier']);
    }

    /** @return array<string, array{nonce: string, verifier: string, client: string, at: int}> */
    private static function pending_logins(): array
    {
        $pending = session::get(self::SESSION_KEY, []);

        return array_filter(
            is_array($pending) ? $pending : [],
            static fn (array $login): bool => clock::now() - $login['at'] <= self::LOGIN_SECONDS
        );
    }

    /** Two providers in the same app: the answer of one does not end the login of the other. */
    private function client_key(): string
    {
        return $this->issuer . '|' . $this->clientId;
    }

    /**
     * Address of the provider's login page.
     *
     * @param list<string> $scopes
     * @param string|null  $code_verifier PKCE: 43 to 128 characters; pass the same one to identity_from_code().
     */
    public function authorization_url(
        string $state,
        string $nonce,
        array $scopes = ['openid', 'email', 'profile'],
        ?string $code_verifier = null
    ): string {
        $pkce = $code_verifier === null ? [] : [
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $code_verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];

        $query = http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'scope'         => implode(' ', $scopes),
            'state'         => $state,
            'nonce'         => $nonce,
        ] + $pkce);

        $sep = str_contains($this->authorizationEndpoint, '?') ? '&' : '?';

        return $this->authorizationEndpoint . $sep . $query;
    }

    /**
     * Exchanges the code for tokens and returns the identity from the id_token.
     */
    public function identity_from_code(string $code, ?string $expectedNonce = null, ?string $code_verifier = null): oidc_identity
    {
        $response = http::as_form()->post($this->tokenEndpoint, [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri,
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
        ] + ($code_verifier === null ? [] : ['code_verifier' => $code_verifier]));

        if ($response->failed()) {
            throw new RuntimeException('Troca de código OIDC falhou: HTTP ' . $response->status());
        }

        $body = $response->json();

        if (!is_array($body) || empty($body['id_token'])) {
            throw new RuntimeException('Resposta OIDC sem id_token.');
        }

        return $this->identity_from_id_token((string) $body['id_token'], $expectedNonce);
    }

    /** Checks the id_token (signature, provider, client and dates) and returns the person's data. */
    public function identity_from_id_token(string $idToken, ?string $expectedNonce = null): oidc_identity
    {
        $payload = $this->decode_id_token($idToken);

        if (($payload['iss'] ?? '') !== $this->issuer) {
            throw new RuntimeException('Issuer do id_token não confere.');
        }

        if (($payload['aud'] ?? null) !== $this->clientId && !in_array($this->clientId, (array) ($payload['aud'] ?? []), true)) {
            throw new RuntimeException('Audience do id_token não confere.');
        }

        // The token may be made for several apps: azp says which one asked for it.
        $audiences = (array) ($payload['aud'] ?? []);

        if ((isset($payload['azp']) || count($audiences) > 1) && ($payload['azp'] ?? null) !== $this->clientId) {
            throw new RuntimeException('O id_token foi emitido para outro cliente (azp).');
        }

        if (!is_numeric($payload['exp'] ?? null)) {
            throw new RuntimeException('id_token sem validade (exp).');
        }

        if ($expectedNonce !== null && !hash_equals($expectedNonce, is_string($payload['nonce'] ?? null) ? $payload['nonce'] : '')) {
            throw new RuntimeException('Nonce do id_token não confere.');
        }

        $sub = (string) ($payload['sub'] ?? '');

        if ($sub === '') {
            throw new RuntimeException('id_token sem sub.');
        }

        $email = isset($payload['email']) && is_string($payload['email']) ? $payload['email'] : null;

        return new oidc_identity($sub, $email, $payload, $this->issuer);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode_id_token(string $idToken): array
    {
        if ($this->staticKey !== null) {
            return jwt::decode($idToken, $this->staticKey, $this->staticAlg);
        }

        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            throw new RuntimeException('id_token inválido.');
        }

        $header = json_decode(self::b64url_decode($parts[0]), true);
        $kid    = is_array($header) ? ($header['kid'] ?? null) : null;

        // The token does not choose the algorithm: with HS256, the public key would be the secret.
        if (!is_array($header) || ($header['alg'] ?? '') !== 'RS256') {
            throw new RuntimeException('Algoritmo do id_token não aceito: só RS256.');
        }

        $pem = $this->resolve_public_key(is_string($kid) ? $kid : null);

        return jwt::decode($idToken, $pem, 'RS256');
    }

    private function resolve_public_key(?string $kid): string
    {
        if ($this->jwksUri === null || $this->jwksUri === '') {
            throw new RuntimeException('jwks_uri ou with_static_key() é obrigatório para validar o id_token.');
        }

        $response = http::get($this->jwksUri);

        if ($response->failed()) {
            throw new RuntimeException('Falha ao baixar JWKS.');
        }

        $jwks = $response->json();
        $keys = is_array($jwks) ? ($jwks['keys'] ?? []) : [];

        foreach ($keys as $jwk) {
            if (!is_array($jwk)) {
                continue;
            }

            if ($kid !== null && ($jwk['kid'] ?? null) !== $kid) {
                continue;
            }

            // 'use' => 'enc' is for encryption, not for signatures.
            if (($jwk['kty'] ?? '') !== 'RSA' || ($jwk['use'] ?? 'sig') !== 'sig') {
                continue;
            }

            return self::jwk_to_pem($jwk);
        }

        throw new RuntimeException('Nenhuma chave JWKS compatível encontrada.');
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private static function jwk_to_pem(array $jwk): string
    {
        $n = self::b64url_decode((string) ($jwk['n'] ?? ''));
        $e = self::b64url_decode((string) ($jwk['e'] ?? ''));

        if ($n === '' || $e === '') {
            throw new RuntimeException('JWK RSA incompleto.');
        }

        $modulus  = self::asn1_integer($n);
        $exponent = self::asn1_integer($e);
        $rsa      = self::asn1_sequence($modulus . $exponent);
        $bitString = "\x03" . self::asn1_length(strlen($rsa) + 1) . "\x00" . $rsa;
        $oid      = hex2bin('300d06092a864886f70d0101010500');
        $seq      = self::asn1_sequence($oid . $bitString);
        $der      = $seq;

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function asn1_length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bin = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bin)) . $bin;
    }

    private static function asn1_integer(string $bytes): string
    {
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . self::asn1_length(strlen($bytes)) . $bytes;
    }

    private static function asn1_sequence(string $contents): string
    {
        return "\x30" . self::asn1_length(strlen($contents)) . $contents;
    }

    private static function b64url_decode(string $data): string
    {
        $remainder = strlen($data) % 4;

        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
