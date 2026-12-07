<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\inertia\props\{always_prop, defer_prop, merge_prop, optional_prop};
use MUCRM\engine\support\{request, url_manager, vite};

/**
 * Inertia no lado do servidor: props compartilhadas, versão dos assets,
 * root view e criação das respostas.
 *
 *   return inertia('users/Index', ['users' => user::all()]);
 *
 * O app configura tudo isso no próprio middleware (app/http/middlewares/
 * handle_inertia_requests.php), que estende inertia\middleware.
 */
final class manager
{
    private const CLEAR_HISTORY = '__inertia_clear_history';

    private const FLASH = '__inertia_flash';

    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $shared = [];

    private string $root_view = 'app';

    private \Closure|string|null $version = null;

    /** @var array<string, mixed>|null Página da resposta HTML em renderização. */
    private ?array $page = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** Descarta o estado (props, versão, root view). Usado entre testes. */
    public static function flush(): void
    {
        self::$instance = null;
    }

    // ─── Requisição ──────────────────────────────────────────────────────────

    /** A requisição veio do cliente Inertia (cabeçalho X-Inertia). */
    public static function is_inertia_request(?array $server = null): bool
    {
        $server ??= $_SERVER;

        return strcasecmp((string) ($server['HTTP_X_INERTIA'] ?? ''), 'true') === 0;
    }

    /**
     * Status de um redirect numa visita Inertia. URL de outro host vira 409 +
     * X-Inertia-Location (o cliente faz window.location); 302 depois de
     * PUT/PATCH/DELETE vira 303, para o cliente seguir com GET.
     */
    public static function redirect_status(string $url, int $status = 302): int
    {
        if (!self::is_inertia_request()) {
            return $status;
        }

        if (self::is_external($url)) {
            self::instance()->location($url);
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if ($status === 302 && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
            return 303;
        }

        return $status;
    }

    private static function is_external(string $url): bool
    {
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }

        $host    = parse_url($url, PHP_URL_HOST);
        $current = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?: 'localhost';

        return is_string($host) && $host !== '' && strcasecmp($host, (string) $current) !== 0;
    }

    // ─── Configuração ────────────────────────────────────────────────────────

    /**
     * Props enviadas em toda resposta. Closures só rodam quando a prop entra na resposta.
     *
     * @param string|array<string, mixed> $key
     */
    public function share(string|array $key, mixed $value = null): self
    {
        if (is_array($key)) {
            foreach ($key as $name => $item) {
                $this->shared[(string) $name] = $item;
            }

            return $this;
        }

        $this->shared[$key] = $value;

        return $this;
    }

    /** Uma prop compartilhada, ou todas sem chave. */
    public function get_shared(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->shared;
        }

        return array_key_exists($key, $this->shared) ? $this->shared[$key] : $default;
    }

    public function flush_shared(): self
    {
        $this->shared = [];

        return $this;
    }

    /** View .mucrm.php que monta o HTML da primeira visita (padrão: app). */
    public function set_root_view(string $view): self
    {
        $this->root_view = $view;

        return $this;
    }

    public function get_root_view(): string
    {
        return $this->root_view;
    }

    /**
     * Versão dos assets. Quando a do cliente é outra, a próxima visita
     * recarrega a página inteira. Padrão: hash do manifest do Vite.
     */
    public function set_version(\Closure|string|null $version): self
    {
        $this->version = $version;

        return $this;
    }

    public function get_version(): string
    {
        $version = $this->version instanceof \Closure ? ($this->version)() : $this->version;

        if ($version === null) {
            $version = vite::manifest_hash();
        }

        return (string) $version;
    }

    // ─── Respostas ───────────────────────────────────────────────────────────

    /**
     * Resposta Inertia: HTML na primeira visita, JSON nas seguintes.
     *
     * @param string               $component Página, relativa a pages/ ('users/Index')
     *                                        ou de módulo ('shop::admin/Index').
     * @param array<string, mixed> $props
     */
    public function render(string $component, array $props = []): response
    {
        return new response($this, $component, $props, $this->root_view);
    }

    /**
     * Visita completa (window.location) para a URL: necessária para sair do
     * Inertia (outro site, download, página sem Inertia). Sem Inertia, é um redirect comum.
     */
    public function location(string $url): never
    {
        if (!headers_sent()) {
            if (self::is_inertia_request()) {
                \MUCRM\engine\http\status::send(409);
                header('X-Inertia-Location: ' . $url);
            } else {
                header('Location: ' . $url, true, 302);
            }
        }

        exit;
    }

    /** A próxima página enviada limpa o histórico criptografado do navegador. */
    public function clear_history(): self
    {
        $_SESSION[self::CLEAR_HISTORY] = true;

        return $this;
    }

    /** Lê e consome o pedido de clear_history(). */
    public function pull_clear_history(): bool
    {
        $clear = !empty($_SESSION[self::CLEAR_HISTORY]);
        unset($_SESSION[self::CLEAR_HISTORY]);

        return $clear;
    }

    /**
     * Dado de uso único para a próxima página (page.flash no cliente). Não fica
     * no histórico do navegador, ao contrário das props.
     *
     *   inertia()->flash('toast', ['type' => 'success', 'text' => 'Salvo!']);
     *   res()->to('users.index');
     *
     * res()->success('Salvo!') também chega em page.flash, como { success: 'Salvo!' }.
     *
     * @param string|array<string, mixed> $key
     */
    public function flash(string|array $key, mixed $value = null): self
    {
        $flash = is_array($_SESSION[self::FLASH] ?? null) ? $_SESSION[self::FLASH] : [];

        $_SESSION[self::FLASH] = is_array($key) ? array_merge($flash, $key) : array_merge($flash, [$key => $value]);

        return $this;
    }

    /**
     * Lê e consome os dados de flash (inertia()->flash() e res()->success()/error()/...).
     *
     * @return array<string, mixed>
     */
    public function pull_flash(): array
    {
        $flash = is_array($_SESSION[self::FLASH] ?? null) ? $_SESSION[self::FLASH] : [];
        unset($_SESSION[self::FLASH]);

        $message = request::get_flash_message();

        if (is_array($message) && ($message['message'] ?? '') !== '') {
            $flash[(string) ($message['type'] ?? 'success')] = (string) $message['message'];
        }

        return $flash;
    }

    // ─── Props especiais ─────────────────────────────────────────────────────

    /** Só calculada num partial reload que a peça. */
    public function optional(\Closure $callback): optional_prop
    {
        return new optional_prop($callback);
    }

    /** Carregada logo depois da página aparecer; props do mesmo grupo vêm juntas. */
    public function defer(\Closure $callback, string $group = 'default'): defer_prop
    {
        return new defer_prop($callback, $group);
    }

    /** Enviada até em partial reloads que não a pediram. */
    public function always(mixed $value): always_prop
    {
        return new always_prop($value);
    }

    /** O cliente concatena o valor ao que já tem. */
    public function merge(mixed $value): merge_prop
    {
        return new merge_prop($value);
    }

    /** Como merge(), mesclando também objetos aninhados. */
    public function deep_merge(mixed $value): merge_prop
    {
        return (new merge_prop($value))->deep_merge();
    }

    // ─── Root view ───────────────────────────────────────────────────────────

    /** @internal Usado por response durante a renderização do HTML. */
    public function set_page(?array $page): void
    {
        $this->page = $page;
    }

    /**
     * Página inicial (JSON) e elemento onde o app monta. Imprima na root view
     * com inertia_root():
     *
     *   <script data-page="app" type="application/json">{...}</script>
     *   <div id="app"></div>
     */
    public function root(string $id = 'app'): string
    {
        if ($this->page === null) {
            throw new \RuntimeException('inertia_root() só pode ser usado na root view do Inertia.');
        }

        // JSON_HEX_TAG troca < e > por \u003C/\u003E: o JSON não fecha o <script>.
        $json = json_encode(
            response::encode_page($this->page),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $id = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');

        return '<script data-page="' . $id . '" type="application/json">' . $json . '</script>' . "\n"
            . '<div id="' . $id . '"></div>';
    }
}
