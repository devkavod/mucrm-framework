<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\http\middleware\middleware as base_middleware;
use MUCRM\engine\support\url_manager;

/**
 * Base do middleware Inertia do app. É nele que o app define o que toda página
 * recebe, a versão dos assets e a root view:
 *
 *   // app/http/middlewares/handle_inertia_requests.php
 *   class handle_inertia_requests extends \MUCRM\engine\inertia\middleware
 *   {
 *       public function share(): array
 *       {
 *           return array_merge(parent::share(), [
 *               'auth' => fn () => ['user' => auth()?->only('id', 'name')],
 *           ]);
 *       }
 *   }
 *
 *   // bootstrap/app.php
 *   kernel::middleware([handle_inertia_requests::class]);
 *
 * Numa visita Inertia com versão de assets diferente, responde 409 para o
 * cliente recarregar a página inteira.
 */
abstract class middleware extends base_middleware
{
    protected string $alias = 'inertia';

    /** View .mucrm.php da primeira visita, no tema ativo (themes/{tema}/app.mucrm.php). */
    protected string $root_view = 'app';

    /**
     * Versão dos assets. null usa o hash de public/build/manifest.json.
     */
    public function version(): ?string
    {
        return null;
    }

    /**
     * Props de toda página. Use closures para calcular só quando a prop é enviada.
     *
     * @return array<string, mixed>
     */
    public function share(): array
    {
        return [
            'errors' => manager::instance()->always(fn () => $this->validation_errors()),
        ];
    }

    public function handle(): bool
    {
        $inertia = manager::instance();

        $inertia->set_root_view($this->root_view)
            ->set_version(fn () => $this->version())
            ->share($this->share());

        if ($this->version_changed($inertia)) {
            $inertia->location($this->full_url());
        }

        return true;
    }

    /**
     * Erros de validação da sessão: uma mensagem por campo.
     *
     * @return array<string, string>|\stdClass
     */
    protected function validation_errors(): array|\stdClass
    {
        $raw = $_SESSION['__flash_errors'] ?? [];
        unset($_SESSION['__flash_errors']);

        if (!is_array($raw) || $raw === []) {
            return new \stdClass();
        }

        $errors = [];

        foreach ($raw as $field => $message) {
            $errors[(string) $field] = is_array($message)
                ? (string) ($message[0] ?? reset($message) ?: '')
                : (string) $message;
        }

        return $errors;
    }

    private function version_changed(manager $inertia): bool
    {
        if (!manager::is_inertia_request() || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return false;
        }

        return (string) ($_SERVER['HTTP_X_INERTIA_VERSION'] ?? '') !== $inertia->get_version();
    }

    private function full_url(): string
    {
        $base   = parse_url(url_manager::get_base_url());
        $scheme = $base['scheme'] ?? 'http';
        $host   = ($base['host'] ?? 'localhost') . (isset($base['port']) ? ':' . $base['port'] : '');

        return $scheme . '://' . $host . '/' . ltrim((string) ($_SERVER['REQUEST_URI'] ?? '/'), '/');
    }
}
