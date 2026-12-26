<?php

namespace MUCRM\engine\auth;

/**
 * The person who signed in through an external provider (Google, for example), read from the
 * id_token after it was checked.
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
