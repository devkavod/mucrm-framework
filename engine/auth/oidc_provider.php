<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\http\http;
use RuntimeException;

/**
 * OpenID Connect provider: authorization URL, code exchange, and id_token validation.
 *
 *   $oidc = oidc_provider::from_config('google');
 *   redirect($oidc->authorization_url($state, $nonce));
 *   $identity = $oidc->identity_from_code($code);
 *   auth::login_from_oidc($identity);
 *
 * In tests, use `with_static_key()` (HS256) instead of JWKS.
 */
final class oidc_provider
{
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
     * Symmetric or PEM key to validate the id_token without JWKS (tests).
     */
    public function with_static_key(string $key, string $alg = 'HS256'): self
    {
        $clone = clone $this;
        $clone->staticKey = $key;
        $clone->staticAlg = $alg;

        return $clone;
    }

    /**
     * @param list<string> $scopes
     */
    public function authorization_url(string $state, string $nonce, array $scopes = ['openid', 'email', 'profile']): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'scope'         => implode(' ', $scopes),
            'state'         => $state,
            'nonce'         => $nonce,
        ]);

        $sep = str_contains($this->authorizationEndpoint, '?') ? '&' : '?';

        return $this->authorizationEndpoint . $sep . $query;
    }

    /**
     * Exchanges the code for tokens and returns the identity from the id_token.
     */
    public function identity_from_code(string $code, ?string $expectedNonce = null): oidc_identity
    {
        $response = http::as_form()->post($this->tokenEndpoint, [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri,
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]);

        if ($response->failed()) {
            throw new RuntimeException('Troca de código OIDC falhou: HTTP ' . $response->status());
        }

        $body = $response->json();

        if (!is_array($body) || empty($body['id_token'])) {
            throw new RuntimeException('Resposta OIDC sem id_token.');
        }

        return $this->identity_from_id_token((string) $body['id_token'], $expectedNonce);
    }

    public function identity_from_id_token(string $idToken, ?string $expectedNonce = null): oidc_identity
    {
        $payload = $this->decode_id_token($idToken);

        if (($payload['iss'] ?? '') !== $this->issuer) {
            throw new RuntimeException('Issuer do id_token não confere.');
        }

        if (($payload['aud'] ?? null) !== $this->clientId && !in_array($this->clientId, (array) ($payload['aud'] ?? []), true)) {
            throw new RuntimeException('Audience do id_token não confere.');
        }

        if ($expectedNonce !== null && ($payload['nonce'] ?? null) !== $expectedNonce) {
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
        $alg    = is_array($header) ? (string) ($header['alg'] ?? 'RS256') : 'RS256';
        $pem    = $this->resolve_public_key(is_string($kid) ? $kid : null);

        return jwt::decode($idToken, $pem, $alg);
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

            if (($jwk['kty'] ?? '') !== 'RSA') {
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
