<?php

namespace MUCRM\engine\support;

/**
 * URL assinada: um link que funciona sem login, só do jeito que foi gerado e, se tiver
 * prazo, só até ele. Serve para aprovar pedido por e-mail, descadastrar da newsletter,
 * baixar nota fiscal.
 *
 *   $link = to('orders.approve', ['order' => 42])->signed(60);   // vale 60 minutos
 *   // https://empresa.com.br/pedidos/42/aprovar?expires=1765000000&signature=9f2c...
 *
 *   uri::get('/pedidos/{order}/aprovar', [...])->middleware('signed');
 *
 * A assinatura é um HMAC-SHA256 da app_key sobre o caminho e a query (sem o domínio, para
 * funcionar atrás de proxy e em mais de um domínio). Trocar qualquer parâmetro, o prazo
 * ou a própria assinatura invalida o link.
 */
final class url_signer
{
    public const SIGNATURE = 'signature';
    public const EXPIRES   = 'expires';

    /**
     * Acrescenta expires (se houver prazo) e signature à URL.
     *
     * @param int|\DateTimeInterface|null $expires Minutos a partir de agora, uma data, ou null (sem prazo).
     */
    public static function sign(string $url, int|\DateTimeInterface|null $expires = null, ?int $now = null): string
    {
        [$base, $query] = self::split($url);

        // Uma assinatura ou prazo antigo na URL sai antes de assinar de novo.
        $query = self::without($query, [self::SIGNATURE, self::EXPIRES]);

        $expiresAt = self::expires_at($expires, $now ?? time());

        if ($expiresAt !== null) {
            $query[] = self::EXPIRES . '=' . $expiresAt;
        }

        $unsigned = self::join($base, $query);
        $query[]  = self::SIGNATURE . '=' . self::hash(self::relative($unsigned));

        return self::join($base, $query);
    }

    /**
     * A URL tem assinatura certa e está no prazo?
     */
    public static function valid(string $url, ?int $now = null): bool
    {
        return self::check($url, $now) === true;
    }

    /**
     * true, ou o motivo da recusa: 'missing', 'invalid' ou 'expired'.
     */
    public static function check(string $url, ?int $now = null): bool|string
    {
        [$base, $query] = self::split($url);

        $signature = null;
        $expires   = null;
        $rest      = [];

        foreach ($query as $pair) {
            $name = rawurldecode(explode('=', $pair, 2)[0]);

            if ($name === self::SIGNATURE) {
                // Duas assinaturas na URL: alguém montou a mão.
                if ($signature !== null) {
                    return 'invalid';
                }

                $signature = (string) (explode('=', $pair, 2)[1] ?? '');

                continue;
            }

            if ($name === self::EXPIRES) {
                $expires = (string) (explode('=', $pair, 2)[1] ?? '');
            }

            $rest[] = $pair;
        }

        if ($signature === null || $signature === '') {
            return 'missing';
        }

        // Confere com a app_key atual e com as anteriores (key:rotate).
        $relative = self::relative(self::join($base, $rest));
        $matches  = false;

        foreach (self::verification_keys() as $key) {
            if (hash_equals(self::hash($relative, $key), $signature)) {
                $matches = true;

                break;
            }
        }

        if (!$matches) {
            return 'invalid';
        }

        if ($expires !== null) {
            if (!ctype_digit($expires) || (int) $expires <= ($now ?? time())) {
                return 'expired';
            }
        }

        return true;
    }

    /**
     * A requisição atual veio por uma URL assinada válida?
     *
     * @param array<string, mixed>|null $server $_SERVER (padrão) ou outro, nos testes.
     */
    public static function valid_request(?array $server = null, ?int $now = null): bool
    {
        return self::check_request($server, $now) === true;
    }

    /**
     * Como check(), para a requisição atual (REQUEST_URI).
     *
     * @param array<string, mixed>|null $server
     */
    public static function check_request(?array $server = null, ?int $now = null): bool|string
    {
        $server ??= $_SERVER;

        return self::check((string) ($server['REQUEST_URI'] ?? '/'), $now);
    }

    /**
     * Chave do HMAC para assinar: a system.app_key atual.
     */
    private static function key(): string
    {
        return app_key::require_current('URL assinada');
    }

    /**
     * Chaves para conferir: a atual e as anteriores.
     *
     * @return list<string>
     */
    private static function verification_keys(): array
    {
        self::key();

        return app_key::all();
    }

    private static function hash(string $relative, ?string $key = null): string
    {
        return hash_hmac('sha256', 'url|' . $relative, $key ?? self::key());
    }

    /**
     * Timestamp do prazo, ou null (sem prazo).
     */
    private static function expires_at(int|\DateTimeInterface|null $expires, int $now): ?int
    {
        if ($expires === null) {
            return null;
        }

        if ($expires instanceof \DateTimeInterface) {
            return $expires->getTimestamp();
        }

        if ($expires < 1) {
            throw new \InvalidArgumentException('O prazo da URL assinada precisa ser de pelo menos 1 minuto.');
        }

        return $now + $expires * 60;
    }

    /**
     * Separa a URL em base (sem query nem #fragmento) e os pares da query, como vieram.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function split(string $url): array
    {
        $url = explode('#', $url, 2)[0];

        [$base, $query] = array_pad(explode('?', $url, 2), 2, '');

        $pairs = array_values(array_filter(explode('&', $query), static fn (string $pair): bool => $pair !== ''));

        return [$base, $pairs];
    }

    /**
     * @param list<string> $pairs
     * @param list<string> $names
     * @return list<string>
     */
    private static function without(array $pairs, array $names): array
    {
        return array_values(array_filter(
            $pairs,
            static fn (string $pair): bool => !in_array(rawurldecode(explode('=', $pair, 2)[0]), $names, true)
        ));
    }

    /**
     * @param list<string> $pairs
     */
    private static function join(string $base, array $pairs): string
    {
        return $pairs === [] ? $base : $base . '?' . implode('&', $pairs);
    }

    /**
     * Só caminho e query: 'https://empresa.com.br/a/b?x=1' → '/a/b?x=1'.
     */
    private static function relative(string $url): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/?]*~i', $url, $match)) {
            $url = substr($url, strlen($match[0]));
        }

        if ($url === '' || $url[0] === '?') {
            $url = '/' . $url;
        }

        return $url;
    }
}
