<?php

namespace MUCRM\engine\auth;

/**
 * Identity returned by the OIDC provider after the id_token is validated.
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
