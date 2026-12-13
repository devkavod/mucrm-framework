<?php

namespace MUCRM\engine\testing;

use PHPUnit\Framework\Assert;

/**
 * Resposta de uma requisição feita no teste ($this->get(), $this->post_json()...).
 *
 *   $this->get('/clientes')
 *       ->assert_ok()
 *       ->assert_json(['total' => 10])
 *       ->assert_json_count(10, 'data');
 *
 * Os asserts devolvem a própria resposta, para encadear.
 */
final class test_response
{
    /**
     * @param list<string>                                                $headers Linhas "Nome: valor".
     * @param array<string, array{value: string, options: array<string, mixed>}> $cookies
     * @param array<string, mixed>                                         $session $_SESSION depois da requisição.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers,
        public readonly array $cookies,
        public readonly array $session,
        public readonly ?\Throwable $exception = null,
    ) {
    }

    // ─── Leitura ─────────────────────────────────────────────────────────────

    /** Valor do cabeçalho (o último com o nome), ou null. */
    public function header(string $name): ?string
    {
        $found = null;

        foreach ($this->headers as $line) {
            [$lineName, $value] = array_pad(explode(':', $line, 2), 2, '');

            if (strcasecmp(trim($lineName), $name) === 0) {
                $found = trim($value);
            }
        }

        return $found;
    }

    /**
     * Corpo em JSON (ou um caminho dentro dele: 'data.0.name').
     */
    public function json(?string $path = null): mixed
    {
        $data = json_decode($this->body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Assert::fail('A resposta não é JSON (' . json_last_error_msg() . '): ' . $this->preview());
        }

        return $path === null ? $data : self::path_value($data, $path);
    }

    /**
     * Página Inertia: o JSON de uma visita Inertia (X-Inertia) ou o que está no HTML da
     * primeira visita.
     *
     * @return array<string, mixed>
     */
    public function inertia_page(): array
    {
        if (strcasecmp((string) $this->header('X-Inertia'), 'true') === 0) {
            return (array) $this->json();
        }

        if (!preg_match('~<script data-page="[^"]*" type="application/json">(.*?)</script>~s', $this->body, $match)) {
            Assert::fail('A resposta não é uma página Inertia: ' . $this->preview());
        }

        return (array) json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }

    // ─── Status ──────────────────────────────────────────────────────────────

    public function assert_status(int $expected): self
    {
        Assert::assertSame($expected, $this->status, "Esperava o status {$expected} e veio {$this->status}." . $this->details());

        return $this;
    }

    public function assert_ok(): self
    {
        return $this->assert_status(200);
    }

    public function assert_created(): self
    {
        return $this->assert_status(201);
    }

    public function assert_no_content(): self
    {
        return $this->assert_status(204);
    }

    public function assert_forbidden(): self
    {
        return $this->assert_status(403);
    }

    public function assert_not_found(): self
    {
        return $this->assert_status(404);
    }

    public function assert_unprocessable(): self
    {
        return $this->assert_status(422);
    }

    // ─── Redirect ────────────────────────────────────────────────────────────

    /**
     * Redirect (3xx com Location). Com destino, confere o caminho (a URL completa ou
     * só o caminho: '/clientes').
     */
    public function assert_redirect(?string $to = null): self
    {
        Assert::assertTrue(
            $this->status >= 300 && $this->status < 400 && $this->header('Location') !== null,
            "Esperava um redirect e veio o status {$this->status}." . $this->details()
        );

        if ($to !== null) {
            $location = (string) $this->header('Location');
            $same     = $location === $to
                || (str_starts_with($to, '/') && (string) parse_url($location, PHP_URL_PATH) . (parse_url($location, PHP_URL_QUERY) ? '?' . parse_url($location, PHP_URL_QUERY) : '') === $to);

            Assert::assertTrue($same, "O redirect foi para [{$location}], não para [{$to}].");
        }

        return $this;
    }

    // ─── Corpo ───────────────────────────────────────────────────────────────

    /** O texto aparece no corpo (com o HTML escapado, como a view mostra). */
    public function assert_see(string $text, bool $escape = true): self
    {
        $needle = $escape ? htmlspecialchars($text, ENT_QUOTES, 'UTF-8') : $text;

        Assert::assertStringContainsString($needle, $this->body, "O texto [{$text}] não está na resposta.");

        return $this;
    }

    public function assert_dont_see(string $text, bool $escape = true): self
    {
        $needle = $escape ? htmlspecialchars($text, ENT_QUOTES, 'UTF-8') : $text;

        Assert::assertStringNotContainsString($needle, $this->body, "O texto [{$text}] não deveria estar na resposta.");

        return $this;
    }

    /**
     * O JSON contém estes valores (as chaves que não foram passadas não importam).
     * Chave com ponto entra no JSON: ['data.0.name' => 'Padaria Sol'].
     *
     * @param array<string, mixed> $subset
     */
    public function assert_json(array $subset): self
    {
        $data = $this->json();

        foreach ($subset as $path => $expected) {
            Assert::assertTrue(self::path_exists($data, (string) $path), "O JSON não tem a chave [{$path}]: " . $this->preview());
            Assert::assertEquals($expected, self::path_value($data, (string) $path), "A chave [{$path}] do JSON tem outro valor.");
        }

        return $this;
    }

    /** O JSON é exatamente este. */
    public function assert_exact_json(array $expected): self
    {
        Assert::assertEquals($expected, $this->json());

        return $this;
    }

    /** Valor de um caminho do JSON (ou uma função que recebe o valor e devolve true). */
    public function assert_json_path(string $path, mixed $expected): self
    {
        $data = $this->json();

        Assert::assertTrue(self::path_exists($data, $path), "O JSON não tem a chave [{$path}]: " . $this->preview());

        $actual = self::path_value($data, $path);

        if ($expected instanceof \Closure) {
            Assert::assertTrue((bool) $expected($actual), "A chave [{$path}] do JSON não passou na checagem.");
        } else {
            Assert::assertEquals($expected, $actual, "A chave [{$path}] do JSON tem outro valor.");
        }

        return $this;
    }

    /** Quantos itens a lista tem (a raiz do JSON, ou um caminho). */
    public function assert_json_count(int $count, ?string $path = null): self
    {
        $list = $this->json($path);

        Assert::assertIsArray($list, 'O JSON' . ($path ? " em [{$path}]" : '') . ' não é uma lista.');
        Assert::assertCount($count, $list);

        return $this;
    }

    public function assert_json_missing_path(string $path): self
    {
        Assert::assertFalse(self::path_exists($this->json(), $path), "O JSON não deveria ter a chave [{$path}].");

        return $this;
    }

    // ─── Cabeçalhos e cookies ────────────────────────────────────────────────

    public function assert_header(string $name, ?string $value = null): self
    {
        $actual = $this->header($name);

        Assert::assertNotNull($actual, "A resposta não tem o cabeçalho [{$name}].");

        if ($value !== null) {
            Assert::assertSame($value, $actual, "O cabeçalho [{$name}] tem outro valor.");
        }

        return $this;
    }

    public function assert_header_missing(string $name): self
    {
        Assert::assertNull($this->header($name), "A resposta não deveria ter o cabeçalho [{$name}].");

        return $this;
    }

    public function assert_cookie(string $name, ?string $value = null): self
    {
        Assert::assertArrayHasKey($name, $this->cookies, "A resposta não gravou o cookie [{$name}].");

        if ($value !== null) {
            Assert::assertSame($value, $this->cookies[$name]['value'], "O cookie [{$name}] tem outro valor.");
        }

        return $this;
    }

    // ─── Sessão e validação ──────────────────────────────────────────────────

    /**
     * A sessão tem a chave (e o valor, se informado). Mensagens de res()->success(),
     * with_input e flash entram pela chave delas: 'message', '__old_post'...
     */
    public function assert_session_has(string $key, mixed $value = null): self
    {
        Assert::assertTrue(self::path_exists($this->session, $key), "A sessão não tem a chave [{$key}].");

        if (func_num_args() > 1) {
            Assert::assertEquals($value, self::path_value($this->session, $key), "A chave [{$key}] da sessão tem outro valor.");
        }

        return $this;
    }

    public function assert_session_missing(string $key): self
    {
        Assert::assertFalse(self::path_exists($this->session, $key), "A sessão não deveria ter a chave [{$key}].");

        return $this;
    }

    /**
     * O campo falhou na validação: no JSON 422 de uma API ou nos erros guardados na
     * sessão (formulário que volta com os erros). Com mensagem, confere o texto.
     */
    public function assert_validation_error(string $field, ?string $message = null): self
    {
        $errors = $this->validation_errors();

        Assert::assertArrayHasKey(
            $field,
            $errors,
            "O campo [{$field}] não tem erro de validação. Erros: " . json_encode($errors, JSON_UNESCAPED_UNICODE)
        );

        if ($message !== null) {
            Assert::assertContains($message, $errors[$field], "O erro do campo [{$field}] é outro: " . implode(' | ', $errors[$field]));
        }

        return $this;
    }

    /** Nenhum erro de validação (ou nenhum nos campos informados). */
    public function assert_valid(string ...$fields): self
    {
        $errors = $this->validation_errors();

        if ($fields === []) {
            Assert::assertSame([], $errors, 'Há erros de validação: ' . json_encode($errors, JSON_UNESCAPED_UNICODE));

            return $this;
        }

        foreach ($fields as $field) {
            Assert::assertArrayNotHasKey($field, $errors, "O campo [{$field}] tem erro de validação.");
        }

        return $this;
    }

    /**
     * Erros de validação por campo, de onde vierem (JSON 422 ou sessão).
     *
     * @return array<string, list<string>>
     */
    public function validation_errors(): array
    {
        $raw = [];

        if ($this->status === 422) {
            $json = json_decode($this->body, true);
            $raw  = is_array($json['errors'] ?? null) ? $json['errors'] : [];
        } elseif (is_array($this->session['__flash_errors'] ?? null)) {
            $raw = $this->session['__flash_errors'];
        }

        $errors = [];

        foreach ($raw as $field => $messages) {
            $errors[(string) $field] = array_values(array_map('strval', (array) $messages));
        }

        return $errors;
    }

    // ─── Inertia ─────────────────────────────────────────────────────────────

    /**
     * Componente e props da página Inertia (props com ponto; valor ou função que
     * devolve true).
     *
     * @param array<string, mixed> $props
     */
    public function assert_inertia(string $component, array $props = []): self
    {
        $page = $this->inertia_page();

        Assert::assertSame($component, $page['component'] ?? null, "A página renderizada não é [{$component}].");

        foreach ($props as $key => $expected) {
            $key = (string) $key;

            Assert::assertTrue(self::path_exists($page['props'] ?? [], $key), "A prop [{$key}] não existe na página [{$component}].");

            $actual = self::path_value($page['props'], $key);

            if ($expected instanceof \Closure) {
                Assert::assertTrue((bool) $expected($actual), "A prop [{$key}] não passou na checagem.");
            } else {
                Assert::assertEquals($expected, $actual, "A prop [{$key}] tem outro valor.");
            }
        }

        return $this;
    }

    /** A prop não vai para o navegador (dado sensível). */
    public function assert_inertia_missing(string ...$keys): self
    {
        $page = $this->inertia_page();

        foreach ($keys as $key) {
            Assert::assertFalse(self::path_exists($page['props'] ?? [], $key), "A prop [{$key}] não deveria ir para a página.");
        }

        return $this;
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    /** Início do corpo, para as mensagens de falha. */
    private function preview(): string
    {
        $body = trim($this->body);

        return mb_strlen($body) > 400 ? mb_substr($body, 0, 400) . '...' : $body;
    }

    /** O erro do app (se houve) e o começo do corpo, para entender a falha. */
    private function details(): string
    {
        $text = '';

        if ($this->exception !== null) {
            $text .= "\nErro no app: " . get_class($this->exception) . ': ' . $this->exception->getMessage()
                . ' em ' . $this->exception->getFile() . ':' . $this->exception->getLine();
        }

        if ($this->status >= 300 && $this->status < 400 && $this->header('Location') !== null) {
            $text .= "\nRedirect para: " . $this->header('Location');

            $errors = $this->validation_errors();

            if ($errors !== []) {
                $text .= "\nErros de validação: " . json_encode($errors, JSON_UNESCAPED_UNICODE);
            }
        }

        $preview = $this->preview();

        return $text . ($preview !== '' ? "\nCorpo: " . $preview : '');
    }

    private static function path_exists(mixed $data, string $path): bool
    {
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return false;
            }

            $data = $data[$segment];
        }

        return true;
    }

    private static function path_value(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return null;
            }

            $data = $data[$segment];
        }

        return $data;
    }
}
