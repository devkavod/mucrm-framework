<?php

namespace MUCRM\engine\cache;

/**
 * The JSON that file_cache and redis_cache store: when it expires and the value.
 *
 * @internal
 */
final class envelope
{
    /**
     * @throws \InvalidArgumentException When the value cannot become JSON.
     */
    public static function encode(string $key, mixed $value, int $expires): string
    {
        try {
            // PRESERVE_ZERO_FRACTION: without it, 5.0 would come back as the integer 5.
            return json_encode(['expires' => $expires, 'content' => $value], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(
                "O valor da chave {$key} não pode ir para o cache: {$e->getMessage()}. Texto que não é UTF-8 (arquivo, imagem) entra com base64_encode().",
                0,
                $e
            );
        }
    }
}
