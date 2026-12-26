<?php

namespace MUCRM\engine\support;

/**
 * The request that came from the browser or API client. Gathers PHP's $_GET, $_POST, and $_SERVER.
 * It reads and validates the data sent, redirects, and sets flash messages (messages kept in the
 * session and shown once, on the next page).
 */
class request
{
    /**
     * Data that was sent: GET and POST together.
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
     * Values taken from the route address (for example {name}).
     * @var array
     */
    protected $params = [];

    /**
     * User who came with the API token (Bearer), or set by set_user().
     *
     * @var object|null
     */
    protected $user = null;

    /** The current request, returned by request(). */
    private static ?self $current = null;

    /** Body used in tests, where there is no real request to read. */
    private static ?string $raw_body = null;

    /** The current request (created on the first call). */
    public static function current(): self
    {
        return self::$current ??= new self();
    }

    /**
     * Forgets the current request: the next request() call reads $_GET, $_POST, and $_SERVER
     * again. Used by test_case between one request and the next.
     */
    public static function forget_current(?string $rawBody = null): void
    {
        self::$current  = null;
        self::$raw_body = $rawBody;
    }

    /** Returns the request body as it arrived (an API's JSON, for example). */
    public static function raw_body(): string
    {
        return self::$raw_body ?? (string) file_get_contents('php://input');
    }

    /**
     * Reads the data that was sent.
     */
    public function __construct()
    {
        $this->server = $_SERVER;
        $contentType  = $this->server['CONTENT_TYPE'] ?? $this->server['HTTP_CONTENT_TYPE'] ?? '';

        if (str_contains($contentType, 'application/json')) {
            $body = json_decode(self::raw_body(), true);
        } elseif ($_POST === []
            && in_array($this->server['REQUEST_METHOD'] ?? '', ['PUT', 'PATCH', 'DELETE'], true)
            && str_contains($contentType, 'application/x-www-form-urlencoded')) {
            // PHP fills $_POST only on POST. On PUT and PATCH the body is read here.
            parse_str(self::raw_body(), $body);
        } else {
            $body = $_POST;
        }

        // The body may be invalid JSON, or JSON that is not an object or a list ("text", 5, null): ignore it.
        $this->data = array_merge($_GET, is_array($body) ? $body : []);
    }

    /**
     * Adds the values taken from the route address to the current request, so `$request->id`
     * works.
     *
     * @param array $params Name => value.
     * @return $this
     */
    public function set_params(array $params)
    {
        $this->params = $params;

        $this->data = array_merge($this->data, $params);

        return $this;
    }

    /**
     * Returns one value from the route address, or all of them when no name is given.
     *
     * @param string|null $key Parameter name defined on the route.
     * @param mixed $default Returned when it does not exist.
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
     * Same as route(): returns a value from the route address (for example {id}).
     */
    public function to(?string $key = null, mixed $default = null): mixed
    {
        return $this->route($key, $default);
    }

    /**
     * Lets you read a value as a property.
     * Example: $request->username
     *
     * @param string $name Name of the field that was sent.
     * @return mixed|null
     */
    public function __get(string $name)
    {
        return $this->input($name);
    }

    /**
     * Reads one value that was sent. A dot reaches inside a list: input('address.city').
     *
     * @param string $key Name of the field.
     * @param mixed $default Returned when the field was not sent.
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
     * Returns everything that was sent.
     *
     * @return array
     */
    public function all()
    {
        return $this->data;
    }

    /**
     * Returns only these fields, when they were sent. Dot notation keeps the nesting.
     *
     *   $request->only(['name', 'address.city'])   // ['name' => ..., 'address' => ['city' => ...]]
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        $values = [];

        foreach ($keys as $key) {
            if (array_has($this->data, $key)) {
                array_set($values, $key, $this->input($key));
            }
        }

        return $values;
    }

    /**
     * Returns everything that was sent, except these fields (dot notation is allowed).
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function except(array $keys): array
    {
        return array_except($this->data, $keys);
    }

    /**
     * Redirects to a named route or an address of this site, and ends the request. An address on
     * another site is not accepted: the visitor goes to the home page.
     *
     * @param string $target Route name, path (/orders), or full URL.
     * @param array $params Route parameters; with a path or URL, they go in the query string.
     */
    public function redirect(string $target, array $params = [])
    {
        $url         = url_manager::route('/');
        $applyParams = true;

        // A path or a full URL is accepted only on this same site.
        if (preg_match('#^([/\\\\]|[a-z][a-z0-9+.-]*:)#i', $target) === 1) {
            if (url_manager::is_same_site($target)) {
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
     * Redirects to the given route or, without one, back to the previous page. The previous page
     * comes from the Referer header, which can be faked, so it must be on this same site.
     */
    public function back(?string $routeName = null, array $params = [])
    {
        if (!empty($routeName)) {
            $referer = url_manager::route($routeName, $params);
        } else {
            $referer = $this->server['HTTP_REFERER'] ?? url_manager::route('/');

            if (!url_manager::is_same_site((string) $referer)) {
                $referer = url_manager::route('/');
            }
        }

        $this->emit_redirect($referer);
    }

    /**
     * Sends the redirect and ends the request. The status is 302, or the one already set
     * (res()->status(301)->to(...)).
     *
     * On an Inertia visit, an address on another host becomes 409 + X-Inertia-Location (the
     * browser opens it as a full page), and 302 after PUT/PATCH/DELETE becomes 303 (the browser
     * goes on with GET).
     *
     * @return never
     */
    private function emit_redirect(string $url): never
    {
        $status = \MUCRM\engine\http\headers::status_code();
        $status = in_array($status, [301, 302, 303, 307, 308], true) ? $status : 302;
        $status = \MUCRM\engine\inertia\manager::redirect_status($url, $status);

        \MUCRM\engine\http\headers::set('Location: ' . $url, true, $status);

        \MUCRM\engine\core\kernel::terminate();
    }

    /**
     * Keeps the error message of a field and what the user typed in the form, to show both on the
     * next page. Passwords and other secret fields are not kept.
     *
     * @param string $name Name of the form field.
     * @param string $message Error message of the field.
     * @return $this
     */
    public function with_input(string $name, string $message)
    {
        $_SESSION['__flash_errors'][$name] = $message;
        $_SESSION['__old_post']            = self::without_secrets($this->data);

        return $this;
    }

    /**
     * Sets the message shown on the next page. Clears the field errors and the old form values.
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
     * Same as message() with the 'error' type.
     *
     * @param string $message Error message to show.
     * @return $this
     */
    public function message_error(string $message)
    {
        return $this->message($message, 'error');
    }

    /**
     * Returns the message set by message() and removes it, so it shows only once.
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
     * Tells whether a file was sent in this field, with no error.
     *
     * @param string $key Name of the form field.
     */
    public function has_file(string $key): bool
    {
        return uploaded_file::has($key);
    }

    /**
     * Returns the uploaded file.
     *
     * @param string $key Name of the form field.
     * @return uploaded_file|null null when no file was sent or it arrived with an error.
     */
    public function file(string $key): ?uploaded_file
    {
        return uploaded_file::resolve($key);
    }

    /**
     * Returns the files of a field that accepts several (images[]). An empty list when nothing was sent.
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
     * Validates the data that was sent. Does the same as check(), which is the method to use.
     *
     * On failure: on a web page, goes back with the error messages; on an API/JSON request, answers 422 with
     * { "message": ..., "errors": { field: [messages] } }.
     * On success: returns only the fields that have a rule.
     * A rule inside a list ('items.*.price') brings the whole 'items' value.
     *
     * @see check()
     *
     * @param array $rules Field => 'rule|rule' or a list of rules.
     * @param array $customMessages Custom validation messages.
     * @param array $attributes Field names in messages ('document' => 'CNPJ').
     * @return array
     */
    public function validate(array $rules = [], array $customMessages = [], array $attributes = []): array
    {
        return $this->check($rules, $customMessages, $attributes);
    }

    /**
     * Validates the data that was sent.
     *
     * On failure: on a web page, goes back with the error messages; on an API/JSON request, answers 422.
     * On success: returns an array with only the fields that have a rule. You can add more to it.
     * A rule inside a list ('items.*.price') brings the whole 'items' value.
     *
     * Uploaded files are checked by the file, image, mimes, max_kb, and dimensions rules, using
     * the name of the form field.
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

        $fields = array_map(static fn ($field): string => explode('.', (string) $field)[0], array_keys($rules));

        return array_intersect_key($this->all(), $rules + array_flip($fields));
    }

    /**
     * Runs the rules and keeps the errors in the session. The request goes on.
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
     * Joins what will be validated: the data that was sent and the uploaded files of the fields
     * that have a rule (a list of files on a multiple field). A file that arrived with an error
     * (for example larger than upload_max_filesize) also goes in. This way the file rule gives
     * the right message instead of "required".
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
     * Tells whether the request came from a valid signed URL that has not expired (to()->signed()).
     */
    public function has_valid_signature(): bool
    {
        return url_signer::valid_request($this->server);
    }

    /**
     * Tells whether the client wants JSON as the answer: an API route, a Bearer token, or a
     * header that says so (Accept, Content-Type, X-Requested-With).
     */
    public function expects_json(): bool
    {
        // Inertia sends X-Requested-With like an API client, but it expects a redirect with the
        // errors in the session (props.errors), not a JSON 422.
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
        if (url_manager::is_api_path(url_manager::request_path($this->server))) {
            return true;
        }

        // A Bearer token usually means an API.
        if ($this->bearer_token() !== null) {
            return true;
        }

        return false;
    }

    /**
     * Answers after a failed validation: JSON 422 (API) or back to the previous page (web).
     *
     * @return never
     */
    protected function handle_validation_error(): never
    {
        $raw = $_SESSION['__flash_errors'] ?? [];

        if ($this->expects_json()) {
            $errors = [];

            foreach ($raw as $field => $message) {
                // Only the first message of each field, so the page can show errors.password directly.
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

        $_SESSION['__old_post'] = self::without_secrets($this->data);
        $this->back();

        \MUCRM\engine\core\kernel::terminate();
    }

    /**
     * Takes out of the form data what must not be kept in the session (passwords, tokens, card
     * codes). The rest is what old() gives back to the form after an error.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function without_secrets(array $data): array
    {
        foreach ($data as $key => $value) {
            if (preg_match('/passw|senha|secret|token|cvv|card_number/i', (string) $key) === 1) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::without_secrets($value);
            }
        }

        return $data;
    }

    /**
     * Returns the visitor's IP. When the site is behind a proxy listed in system.trusted_proxies,
     * the IP comes from the X-Forwarded-For header; otherwise it is REMOTE_ADDR.
     *
     * @return string
     */
    public function ip(): string
    {
        return \MUCRM\engine\http\trusted_proxy::client_ip($this->server);
    }

    /**
     * Tells whether the request came over HTTPS, also when a trusted proxy received the HTTPS
     * and called this server over HTTP.
     */
    public function is_secure(): bool
    {
        return \MUCRM\engine\http\trusted_proxy::is_secure($this->server);
    }

    /**
     * Keeps a value in the session until it is read with session::flash() (flash data).
     *
     * @param string $key Name of the value.
     * @param mixed $value Value to store.
     * @return $this
     */
    public function with(string $key, mixed $value)
    {
        $_SESSION['__flash__with__data'][$key] = $value;

        return $this;
    }

    /**
     * Tells whether a field was sent in this request.
     *
     * @param string $key Name of the field.
     * @return bool
     */
    public function has(string $key): bool
    {
        return $this->input($key) !== null && $this->input($key) !== '';
    }

    /**
     * Reads one HTTP header of the request.
     *
     * @param string $key Header name (for example 'Authorization', 'Content-Type')
     * @param mixed $default Returned when it does not exist
     * @return mixed
     */
    public function header(string $key, mixed $default = null): mixed
    {
        // PHP keeps the headers in $_SERVER under another name: Authorization is HTTP_AUTHORIZATION.
        $normalizedKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));

        // Look there, or in the variable Apache sets through .htaccess.
        if (isset($this->server[$normalizedKey])) {
            return $this->server[$normalizedKey];
        }

        if ($normalizedKey === 'HTTP_AUTHORIZATION' && isset($this->server['REDIRECT_HTTP_AUTHORIZATION'])) {
            return $this->server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        // Not found: ask PHP for the original headers.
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
     * Returns the token of the "Authorization: Bearer {token}" header.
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
     * Sets the user of this request. The middleware that checks the API token uses it.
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
     * Returns the user of the API token, without looking at the session or the database.
     */
    public function api_user(): ?object
    {
        return $this->user;
    }

    /**
     * Returns the user of this request: the one from the API token or, on a web page, the one
     * signed in as 'user'. An API request never uses the web login. For another login, give the
     * guard: user('admin').
     *
     * @param string|null $guard Name of the login (for example 'user', 'admin').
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

        // API: only the user of the token.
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
        // Before the headers: data that cannot become JSON gives a 500 error, not an empty 200.
        // Text is already JSON and goes out as it is; broken characters become "�".
        $body = is_string($data) ? $data : json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        \MUCRM\engine\http\status::send($status);

        \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=utf-8');

        foreach ($headers as $key => $value) {
            \MUCRM\engine\http\headers::set("{$key}: {$value}");
        }

        echo $body;

        \MUCRM\engine\core\kernel::terminate();
    }
}
