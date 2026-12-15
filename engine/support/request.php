<?php

namespace MUCRM\engine\support;

/**
 * Wrapper around PHP's $_GET, $_POST, and $_SERVER.
 * Fluent methods for reading input, redirecting, and
 * session flash messages.
 */
class request
{
    /**
     * Merged input (GET + POST).
     *
     * @var array
     */
    protected $data;

    /**
     * Server environment data ($_SERVER).
     *
     * @var array
     */
    protected $server;

    /**
     * Dynamic parameters captured by the route (for example {name}).
     * @var array
     */
    protected $params = [];

    /**
     * Entity authenticated via the API (Bearer) or set by hand.
     *
     * @var object|null
     */
    protected $user = null;

    /** The current request, returned by request(). */
    private static ?self $current = null;

    /** Raw body in tests (php://input cannot be written from the CLI). */
    private static ?string $raw_body = null;

    /** The current request (created on the first call). */
    public static function current(): self
    {
        return self::$current ??= new self();
    }

    /**
     * Forgets the current request: the next request() call reads the superglobals
     * again. Used by test_case between one request and the next.
     */
    public static function forget_current(?string $rawBody = null): void
    {
        self::$current  = null;
        self::$raw_body = $rawBody;
    }

    /** Raw request body (an API's JSON, for example). */
    public static function raw_body(): string
    {
        return self::$raw_body ?? (string) file_get_contents('php://input');
    }

    /**
     * Builds the request by merging the input.
     */
    public function __construct()
    {
        $this->server = $_SERVER;
        $contentType  = $this->server['CONTENT_TYPE'] ?? $this->server['HTTP_CONTENT_TYPE'] ?? '';

        if (str_contains($contentType, 'application/json')) {
            $input      = self::raw_body();
            $json       = json_decode($input, true);
            $this->data = array_merge($_GET, (json_last_error() === JSON_ERROR_NONE ? $json : []));
        } else {
            $this->data = array_merge($_GET, $_POST);
        }
    }

    /**
     * Injects and merges the parameters captured by the router's regular expressions
     * into the current request, so `$request->id` works.
     *
     * @param array $params Associative array of URI parameters.
     * @return $this
     */
    public function set_params(array $params)
    {
        $this->params = $params;

        $this->data = array_merge($this->data, $params);

        return $this;
    }

    /**
     * Returns one route parameter, or all of them when none is given.
     *
     * @param string|null $key Parameter name defined on the route.
     * @param mixed $default Fallback when it does not exist.
     * @return mixed
     */
    public function route($key = null, $default = null)
    {
        if ($key === null) {
            return $this->params;
        }

        return $this->params[$key] ?? $default;
    }

    /**
     * Alias of route() — parameters captured in the URI (for example {id}).
     */
    public function to(?string $key = null, mixed $default = null): mixed
    {
        return $this->route($key, $default);
    }

    /**
     * Dynamic access to request parameters.
     * Example: $request->username
     *
     * @param string $name Name of the submitted field.
     * @return mixed|null
     */
    public function __get(string $name)
    {
        return $this->input($name);
    }

    /**
     * Reads a request value by a direct key or dot notation.
     *
     * @param string $key The request key.
     * @param mixed $default The default value.
     * @return mixed
     */
    public function input($key, $default = null)
    {
        $data = $this->data;

        if (str_contains($key, '.')) {
            foreach (explode('.', $key) as $segment) {
                if (is_array($data) && array_key_exists($segment, $data)) {
                    $data = $data[$segment];
                } else {
                    return $default;
                }
            }
            $value = $data;
        } else {
            $value = $this->data[$key] ?? $default;
        }

        if (is_string($value)) {
            return trim($value);
        }

        return $value;
    }

    /**
     * Returns all request data.
     *
     * @return array
     */
    public function all()
    {
        return $this->data;
    }

    /**
     * Redirects the user to an external URL, an internal path, or a named route, safely.
     *
     * @param string $target Route name or full URL.
     * @param array $params Dynamic parameters for the URL.
     */
    public function redirect(string $target, array $params = [])
    {
        $url         = url_manager::route('/');
        $currentHost = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?? 'localhost';
        $applyParams = true;

        // Block protocol-relative (//evil.com) and non-http schemes.
        if (str_starts_with($target, '//') || (preg_match('#^[a-z][a-z0-9+.-]*:#i', $target) && !preg_match('#^https?://#i', $target))) {
            $applyParams = !empty($params);
        } elseif (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            $url = $target;
        } elseif (preg_match('#^https?://#i', $target)) {
            $host = parse_url($target, PHP_URL_HOST);

            if ($host && strcasecmp((string) $host, (string) $currentHost) === 0) {
                $url = $target;
            }
        } else {
            $url         = url_manager::route($target, $params);
            $applyParams = false;
        }

        if ($applyParams && !empty($params)) {
            $query = http_build_query($params);
            $url .= (str_contains($url, '?') ? '&' : '?') . $query;
        }

        $this->emit_redirect($url);
    }

    /**
     * Redirects back to the previous page, guarded against a tampered Referer.
     */
    public function back(?string $routeName = null, array $params = [])
    {
        if (!empty($routeName)) {
            $referer = url_manager::route($routeName, $params);
        } else {
            $referer = $this->server['HTTP_REFERER'] ?? url_manager::route('/');

            if (str_starts_with($referer, '//') || (preg_match('#^[a-z][a-z0-9+.-]*:#i', $referer) && !preg_match('#^https?://#i', $referer))) {
                $referer = url_manager::route('/');
            } else {
                $host        = parse_url($referer, PHP_URL_HOST);
                $currentHost = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?? 'localhost';

                if ($host && strcasecmp((string) $host, (string) $currentHost) !== 0) {
                    $referer = url_manager::route('/');
                }
            }
        }

        $this->emit_redirect($referer);
    }

    /**
     * HTTP redirect. On an Inertia visit, a URL on another host becomes 409 +
     * X-Inertia-Location, and a 302 after PUT/PATCH/DELETE becomes 303.
     *
     * @return never
     */
    private function emit_redirect(string $url, int $status = 302): never
    {
        $status = \MUCRM\engine\inertia\manager::redirect_status($url, $status);

        \MUCRM\engine\http\headers::set('Location: ' . $url, true, $status);

        \MUCRM\engine\core\kernel::terminate();
    }

    /**
     * Stores an old input on the session (flash data) and attaches an error message to it.
     *
     * @param string $name The form field name.
     * @param string $message The error message for the field.
     * @return $this
     */
    public function with_input(string $name, string $message)
    {
        $_SESSION['__flash_errors'][$name] = $message;
        $_SESSION['__old_post'][$name]     = $_POST[$name] ?? '';

        return $this;
    }

    /**
     * Sets an error or success flash message on the session.
     *
     * @param string $message Message to show.
     * @param string $type Alert type (success, error, info).
     * @return $this
     */
    public function message(string $message, string $type = 'success')
    {
        $_SESSION['__flash_message'] = [
            'message' => $message,
            'type'    => $type,
        ];

        unset($_SESSION['__old_post']);
        unset($_SESSION['__flash_errors']);

        return $this;
    }

    /**
     * Quickly sets an error flash message on the session.
     *
     * @param string $message Error message to show.
     * @return $this
     */
    public function message_error(string $message)
    {
        return $this->message($message, 'error');
    }

    /**
     * Reads the current flash message from the session and removes it.
     *
     * @return array|null
     */
    public static function get_flash_message()
    {
        $flash = $_SESSION['__flash_message'] ?? null;
        unset($_SESSION['__flash_message']);

        return $flash;
    }

    /**
     * Whether an upload exists for the given key.
     *
     * @param string $key Field name in $_FILES.
     */
    public function has_file(string $key): bool
    {
        return uploaded_file::has($key);
    }

    /**
     * Returns the uploaded file.
     *
     * @param string $key Field name in $_FILES.
     * @return uploaded_file|null null when there is no valid upload.
     */
    public function file(string $key): ?uploaded_file
    {
        return uploaded_file::resolve($key);
    }

    /**
     * Files from a multiple field (images[]). An empty list when nothing was sent.
     *
     *   foreach (request()->files('images') as $file) {
     *       $paths[] = $file->image()->cover(1200, 1200)->webp()->put('products');
     *   }
     *
     * @return list<uploaded_file>
     */
    public function files(string $key): array
    {
        return uploaded_file::many($key);
    }

    /**
     * Validates the request against the given rules.
     *
     * On failure: web → redirect back with a flash; API/JSON → HTTP 422 with
     * { "message": ..., "errors": { field: [messages] } }.
     * On success: returns only the validated keys (mutable — you can add fields afterwards).
     *
     * Legacy alias of check(), which is the method to use.
     *
     * @param array $rules Optional rules for a manual validation.
     * @param array $customMessages Custom validation messages.
     * @param array $attributes Field names in messages ('document' => 'CNPJ').
     * @return array
     */
    public function validate(array $rules = [], array $customMessages = [], array $attributes = []): array
    {
        return $this->check($rules, $customMessages, $attributes);
    }

    /**
     * Validates the request (official v3 API — replaces validate()).
     *
     * On failure: web → redirect back with a flash; API/JSON → HTTP 422.
     * On success: returns an array with only the rule keys (you can mutate it afterwards).
     *
     * Uploaded files ($_FILES) land on the field of the same name for the
     * file, image, mimes, max_kb, and dimensions rules.
     *
     * @param array $rules Field => 'rule|rule' or a list of rules (text, validation\rule, closure).
     * @param array $customMessages
     * @param array $attributes Field names in messages ('document' => 'CNPJ').
     * @return array
     *
     * @example
     * $validate = $req->check(['name' => 'required']);
     * $validate['extra'] = 'value'; // ok — adds a key to the array
     */
    public function check(array $rules = [], array $customMessages = [], array $attributes = []): array
    {
        if (!$this->passes($rules, $customMessages, $attributes)) {
            $this->handle_validation_error();
        }

        unset($_SESSION['__old_post']);

        return array_intersect_key($this->all(), $rules);
    }

    /**
     * Runs the rules and stores errors on the session, without aborting the request.
     *
     * @param array $rules
     * @param array $customMessages
     * @param array $attributes
     * @return bool true when every rule passed
     */
    protected function passes(array $rules = [], array $customMessages = [], array $attributes = []): bool
    {
        $result = validator::validate($this->validation_data($rules), $rules, $customMessages, $attributes);

        foreach ($result->errors() as $field => $message) {
            $_SESSION['__flash_errors'][$field] = $message;
        }

        return $result->passes();
    }

    /**
     * Validation data: the input and, for ruled fields that were not in it,
     * the $_FILES entry (a list of uploaded_file on a multiple field). An upload that
     * arrived with an error (for example larger than upload_max_filesize) is included anyway, so
     * the file rule can refuse it with the right message instead of "required".
     *
     * @param array<string, mixed> $rules
     * @return array<string, mixed>
     */
    protected function validation_data(array $rules): array
    {
        $data = $this->data;

        foreach (array_keys($rules) as $field) {
            $base  = explode('.', (string) $field)[0];
            $entry = $_FILES[$base] ?? null;

            if (array_key_exists($base, $data) || !is_array($entry) || !isset($entry['error'])) {
                continue;
            }

            if (is_array($entry['error'])) {
                $files = uploaded_file::many($base);

                if ($files !== []) {
                    $data[$base] = $files;
                }
            } elseif ($entry['error'] !== UPLOAD_ERR_NO_FILE) {
                $data[$base] = new uploaded_file($entry);
            }
        }

        return $data;
    }

    /**
     * Did the request arrive through a valid, in-time signed URL (to()->signed())?
     */
    public function has_valid_signature(): bool
    {
        return url_signer::valid_request($this->server);
    }

    /**
     * Whether the client expects a JSON response (API / Accept / Content-Type).
     */
    public function expects_json(): bool
    {
        // The Inertia client sends X-Requested-With, but it expects a redirect with the
        // errors on the session (props.errors), not a JSON 422.
        if (\MUCRM\engine\inertia\manager::is_inertia_request($this->server)) {
            return false;
        }

        $accept = strtolower((string) ($this->header('Accept') ?? ''));

        if (str_contains($accept, 'application/json') || str_contains($accept, 'text/json')) {
            return true;
        }

        $xhr = strtolower((string) ($this->header('X-Requested-With') ?? ''));

        if ($xhr === 'xmlhttprequest') {
            return true;
        }

        $contentType = strtolower((string) (
            $this->server['CONTENT_TYPE']
            ?? $this->server['HTTP_CONTENT_TYPE']
            ?? ''
        ));

        if (str_contains($contentType, 'application/json')) {
            return true;
        }

        // /api/* routes
        $route = url_manager::request_path($this->server);

        if ($route === '/api' || str_starts_with($route, '/api/')) {
            return true;
        }

        // Bearer usually means API
        if ($this->bearer_token() !== null) {
            return true;
        }

        return false;
    }

    /**
     * Handles a validation failure: JSON 422 (API) or redirect back (web).
     *
     * @return never
     */
    protected function handle_validation_error(): never
    {
        $raw = $_SESSION['__flash_errors'] ?? [];

        if ($this->expects_json()) {
            $errors = [];

            foreach ($raw as $field => $message) {
                // One message per field (string) — easier for errors.password on the client.
                $errors[$field] = is_array($message)
                    ? (string) ($message[0] ?? reset($message) ?: '')
                    : (string) $message;
            }

            unset($_SESSION['__flash_errors'], $_SESSION['__old_post']);

            $this->json([
                'message' => 'The given data was invalid.',
                'errors'  => $errors,
            ], 422);
        }

        $_SESSION['__old_post'] = $this->data;
        $this->back();

        \MUCRM\engine\core\kernel::terminate();
    }

    /**
     * The client's real IP. Behind a proxy listed in system.trusted_proxies, it comes from
     * X-Forwarded-For; without that list, it is REMOTE_ADDR.
     *
     * @return string
     */
    public function ip(): string
    {
        return \MUCRM\engine\http\trusted_proxy::client_ip($this->server);
    }

    /**
     * Did the request arrive over HTTPS? Counts TLS that ended at a trusted proxy.
     */
    public function is_secure(): bool
    {
        return \MUCRM\engine\http\trusted_proxy::is_secure($this->server);
    }

    /**
     * Temporarily stores a generic data key on the session (flash data).
     *
     * @param string $key Identifying key.
     * @param mixed $value Value to store.
     * @return $this
     */
    public function with(string $key, mixed $value)
    {
        $_SESSION['__flash__with__data'][$key] = $value;

        return $this;
    }

    /**
     * Whether a given parameter or input was sent on the current request.
     *
     * @param string $key Identifying key of the input.
     * @return bool
     */
    public function has(string $key): bool
    {
        return $this->input($key) !== null && $this->input($key) !== '';
    }

    /**
     * Reads a specific HTTP header from the request.
     *
     * @param string $key Header name (for example 'Authorization', 'Content-Type')
     * @param mixed $default Default when it does not exist
     * @return mixed
     */
    public function header(string $key, mixed $default = null): mixed
    {
        // Normalize the header name to the $_SERVER form (Authorization -> HTTP_AUTHORIZATION).
        $normalizedKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));

        // Check the usual $_SERVER entry or the Apache variable set in .htaccess.
        if (isset($this->server[$normalizedKey])) {
            return $this->server[$normalizedKey];
        }

        if (isset($this->server['REDIRECT_HTTP_AUTHORIZATION'])) {
            return $this->server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        // Fallback using PHP/Apache getallheaders().
        if (function_exists('getallheaders')) {
            $headers = getallheaders();

            foreach ($headers as $headerKey => $headerValue) {
                if (strcasecmp($headerKey, $key) === 0) {
                    return $headerValue;
                }
            }
        }

        return $default;
    }

    /**
     * Extracts the Bearer token from the Authorization header.
     *
     * @return string|null
     */
    public function bearer_token(): ?string
    {
        $header = $this->header('Authorization');

        if ($header && str_starts_with($header, 'Bearer ')) {
            return trim(substr($header, 7));
        }

        return null;
    }

    /**
     * Sets the authenticated entity on the request (used by the API Bearer token middleware).
     *
     * @param object|null $user
     * @return $this
     */
    public function set_user(?object $user): self
    {
        $this->user = $user;

        return $this;
    }

    /**
     * User injected by auth:api (set_user), without looking at the session or the database.
     */
    public function api_user(): ?object
    {
        return $this->user;
    }

    /**
     * Returns the entity authenticated via the API.
     * JSON/API requests do not fall back to the web session (that would mix guards).
     * Session: use user('user') / user('admin').
     *
     * @param string|null $guard Optional session guard (for example 'user', 'admin').
     * @return object|null
     */
    public function user(?string $guard = null): ?object
    {
        if ($this->user !== null && $guard === null) {
            return $this->user;
        }

        if ($guard !== null) {
            return \MUCRM\engine\support\auth\auth::user($guard);
        }

        // API / JSON: only the user injected by auth:api (no web session).
        if ($this->expects_json()) {
            return $this->user;
        }

        return $this->user ?? \MUCRM\engine\support\auth\auth::user('user');
    }

    /**
     * Sends an HTTP response as JSON and ends the request.
     *
     * @param mixed $data Data to return (array, object, or collection).
     * @param int $status HTTP status code (200, 201, 400, 404, and so on).
     * @param array $headers Extra HTTP headers (for example CORS).
     * @return never
     */
    public function json(mixed $data, int $status = 200, array $headers = []): never
    {
        \MUCRM\engine\http\status::send($status);

        \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=utf-8');

        foreach ($headers as $key => $value) {
            \MUCRM\engine\http\headers::set("{$key}: {$value}");
        }

        if (is_string($data)) {
            echo $data;
        } else {
            echo json_encode($data);
        }

        \MUCRM\engine\core\kernel::terminate();
    }
}
