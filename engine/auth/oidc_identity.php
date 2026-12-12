<?php

namespace MUCRM\engine\auth;

/**
 * Identidade devolvida pelo provedor OIDC após validar o id_token.
 */
final class oidc_identity
{
    /**
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public readonly string $subject,
        public readonly ?string $email,
        public readonly array $claims,
        public readonly string $issuer,
    ) {
    }
}
