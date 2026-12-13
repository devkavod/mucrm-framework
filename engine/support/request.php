<?php

namespace MUCRM\engine\support;

/**
 * Abstração das superglobais $_GET, $_POST e $_SERVER do PHP.
 * Fornece métodos fluidos para captura de dados, redirecionamento e
 * gerenciamento de mensagens de sessão (Flash Messages).
 */
class request
{
    /**
     * Coleção unificada de dados (GET + POST).
     *
     * @var array
     */
    protected $data;

    /**
     * Dados do ambiente do servidor ($_SERVER).
     *
     * @var array
     */
    protected $server;

    /**
     * Parâmetros dinâmicos capturados pela rota (ex: {name}).
     * @var array
     */
    protected $params = [];

    /**
     * Entidade autenticada via API (Bearer) ou setada manualmente.
     *
     * @var object|null
     */
    protected $user = null;

    /** A requisição atual, devolvida por request(). */
    private static ?self $current = null;

    /** Corpo cru no teste (php://input não pode ser escrito no CLI). */
    private static ?string $raw_body = null;

    /** A requisição atual (criada na primeira chamada). */
    public static function current(): self
    {
        return self::$current ??= new self();
    }

    /**
     * Esquece a requisição atual: a próxima chamada de request() lê as superglobais
     * de novo. Usado pelo test_case entre uma requisição e outra.
     */
    public static function forget_current(?string $rawBody = null): void
    {
        self::$current  = null;
        self::$raw_body = $rawBody;
    }

    /** Corpo cru da requisição (o JSON de uma API, por exemplo). */
    public static function raw_body(): string
    {
        return self::$raw_body ?? (string) file_get_contents('php://input');
    }

    /**
     * Inicializa a requisição mesclando as entradas de dados.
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
     * Injeta e mescla os parâmetros capturados pelas expressões regulares do router
     * na requisição atual, permitindo acesso via `$request->id`.
     *
     * @param array $params Array associativo de parâmetros da uri.
     * @return $this
     */
    public function set_params(array $params)
    {
        $this->params = $params;

        $this->data = array_merge($this->data, $params);

        return $this;
    }

    /**
     * Obtém um parâmetro específico da rota, ou todos se nenhum for passado.
     *
     * @param string|null $key Nome do parâmetro definido na rota.
     * @param mixed $default Valor de fallback caso não exista.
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
     * Alias de route() — parâmetros capturados na URI (ex: {id}).
     */
    public function to(?string $key = null, mixed $default = null): mixed
    {
        return $this->route($key, $default);
    }

    /**
     * Acesso dinâmico aos parâmetros da requisição.
     * Exemplo: $request->username
     *
     * @param string $name Nome do campo enviado.
     * @return mixed|null
     */
    public function __get(string $name)
    {
        return $this->input($name);
    }

    /**
     * Obtém um valor da requisição através de chaves diretas ou notação por ponto.
     *
     * @param string $key A chave da requisição.
     * @param mixed $default O valor padrão.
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
     * Obtém todos os dados da requisição.
     *
     * @return array
     */
    public function all()
    {
        return $this->data;
    }

    /**
     * Redireciona o usuário para uma URL externa, interna ou rota nomeada de forma segura.
     *
     * @param string $target Nome da rota ou URL completa.
     * @param array $params Parâmetros dinâmicos para a URL.
     */
    public function redirect(string $target, array $params = [])
    {
        $url         = url_manager::route('/');
        $currentHost = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?? 'localhost';
        $applyParams = true;

        // Bloqueia protocol-relative (//evil.com) e esquemas não-http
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
     * Redireciona de volta para a página anterior com segurança contra manipulação de Referer.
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
     * Redirect HTTP. Numa visita Inertia, URL de outro host vira 409 +
     * X-Inertia-Location e 302 depois de PUT/PATCH/DELETE vira 303.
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
     * Armazena um input antigo na sessão (flash data) e associa uma mensagem de erro a ele.
     *
     * @param string $name O nome do campo do formulário.
     * @param string $message A mensagem de erro para o campo.
     * @return $this
     */
    public function with_input(string $name, string $message)
    {
        $_SESSION['__flash_errors'][$name] = $message;
        $_SESSION['__old_post'][$name]     = $_POST[$name] ?? '';

        return $this;
    }

    /**
     * Define uma mensagem flash de erro/sucesso na sessão.
     *
     * @param string $message Mensagem a ser exibida.
     * @param string $type Tipo do alerta (success, error, info).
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
     * Define rapidamente uma mensagem flash de Erro na sessão.
     *
     * @param string $message Mensagem de erro a ser exibida.
     * @return $this
     */
    public function message_error(string $message)
    {
        return $this->message($message, 'error');
    }

    /**
     * Obtém a mensagem flash atual da sessão e a remove.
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
     * Verifica se existe um upload para a chave informada.
     *
     * @param string $key Nome do campo em $_FILES.
     */
    public function has_file(string $key): bool
    {
        return uploaded_file::has($key);
    }

    /**
     * Obtém o arquivo enviado.
     *
     * @param string $key Nome do campo em $_FILES.
     * @return uploaded_file|null null se não houver upload válido.
     */
    public function file(string $key): ?uploaded_file
    {
        return uploaded_file::resolve($key);
    }

    /**
     * Arquivos de um campo múltiplo (images[]). Lista vazia se nada foi enviado.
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
     * Valida a requisição com base em regras predefinidas.
     *
     * Em falha: web → redirect back com flash; API/JSON → HTTP 422 com
     * { "message": ..., "errors": { campo: [mensagens] } }.
     * Em sucesso: retorna apenas as chaves validadas (mutável — pode acrescentar campos depois).
     *
     * Alias legado de check(), que é o método recomendado.
     *
     * @param array $rules Regras opcionais para validação manual.
     * @param array $customMessages Mensagens customizadas de validação.
     * @param array $attributes Nome dos campos nas mensagens ('document' => 'CNPJ').
     * @return array
     */
    public function validate(array $rules = [], array $customMessages = [], array $attributes = []): array
    {
        return $this->check($rules, $customMessages, $attributes);
    }

    /**
     * Valida a requisição (API oficial v3 — substitui validate()).
     *
     * Em falha: web → redirect back com flash; API/JSON → HTTP 422.
     * Em sucesso: retorna array só com as chaves das regras (pode mutar depois).
     *
     * Arquivos enviados ($_FILES) entram no campo de mesmo nome para as regras
     * file, image, mimes, max_kb e dimensions.
     *
     * @param array $rules Campo => 'regra|regra' ou lista de regras (texto, validation\rule, closure).
     * @param array $customMessages
     * @param array $attributes Nome dos campos nas mensagens ('document' => 'CNPJ').
     * @return array
     *
     * @example
     * $validate = $req->check(['name' => 'required']);
     * $validate['extra'] = 'valor'; // ok — acrescenta chave no array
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
     * Executa as regras e acumula erros em sessão, sem abortar a request.
     *
     * @param array $rules
     * @param array $customMessages
     * @param array $attributes
     * @return bool true se todas as regras passaram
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
     * Dados da validação: a entrada e, nos campos com regra que não vieram nela,
     * o arquivo de $_FILES (lista de uploaded_file em campo múltiplo). Um upload que
     * chegou com erro (ex.: maior que o upload_max_filesize) entra mesmo assim, para
     * a regra file recusar com a mensagem certa em vez de "obrigatório".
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
     * A requisição veio por uma URL assinada (to()->signed()) válida e no prazo?
     */
    public function has_valid_signature(): bool
    {
        return url_signer::valid_request($this->server);
    }

    /**
     * Indica se a client espera resposta JSON (API / Accept / Content-Type).
     */
    public function expects_json(): bool
    {
        // O cliente Inertia manda X-Requested-With, mas espera redirect com os
        // erros na sessão (props.errors), não um JSON 422.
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

        // Rotas /api/*
        $route = url_manager::request_path($this->server);

        if ($route === '/api' || str_starts_with($route, '/api/')) {
            return true;
        }

        // Bearer tipicamente = API
        if ($this->bearer_token() !== null) {
            return true;
        }

        return false;
    }

    /**
     * Gerencia falha de validação: JSON 422 (API) ou redirect back (web).
     *
     * @return never
     */
    protected function handle_validation_error(): never
    {
        $raw = $_SESSION['__flash_errors'] ?? [];

        if ($this->expects_json()) {
            $errors = [];

            foreach ($raw as $field => $message) {
                // Uma mensagem por campo (string) — facilita errors.password no client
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
     * IP real do cliente. Atrás de proxy listado em system.trusted_proxies, vem do
     * X-Forwarded-For; sem a lista, é o REMOTE_ADDR.
     *
     * @return string
     */
    public function ip(): string
    {
        return \MUCRM\engine\http\trusted_proxy::client_ip($this->server);
    }

    /**
     * A requisição chegou por HTTPS? Considera o TLS terminado num proxy confiável.
     */
    public function is_secure(): bool
    {
        return \MUCRM\engine\http\trusted_proxy::is_secure($this->server);
    }

    /**
     * Grava temporariamente uma chave genérica de dados na sessão (Flash Data).
     *
     * @param string $key Chave de identificação.
     * @param mixed $value Valor a armazenar.
     * @return $this
     */
    public function with(string $key, mixed $value)
    {
        $_SESSION['__flash__with__data'][$key] = $value;

        return $this;
    }

    /**
     * Verifica se um determinado parâmetro/input foi enviado na requisição atual.
     *
     * @param string $key Chave de identificação do input.
     * @return bool
     */
    public function has(string $key): bool
    {
        return $this->input($key) !== null && $this->input($key) !== '';
    }

    /**
     * Obtém um cabeçalho HTTP específico da requisição.
     *
     * @param string $key Nome do header (ex: 'Authorization', 'Content-Type')
     * @param mixed $default Valor padrão caso não exista
     * @return mixed
     */
    public function header(string $key, mixed $default = null): mixed
    {
        // Normaliza o nome do header para o padrão do $_SERVER (ex: Authorization -> HTTP_AUTHORIZATION)
        $normalizedKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));

        // Checa no $_SERVER convencional ou na variável do Apache setada no .htaccess
        if (isset($this->server[$normalizedKey])) {
            return $this->server[$normalizedKey];
        }

        if (isset($this->server['REDIRECT_HTTP_AUTHORIZATION'])) {
            return $this->server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        // Fallback usando getallheaders() do PHP/Apache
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
     * Extrai o Bearer Token do cabeçalho Authorization.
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
     * Define a entidade autenticada da requisição (usado pelo middleware de token Bearer da API).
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
     * Usuário injetado pelo auth:api (set_user), sem consultar a sessão nem o banco.
     */
    public function api_user(): ?object
    {
        return $this->user;
    }

    /**
     * Retorna a entidade autenticada via API.
     * Em requests JSON/API não faz fallback para sessão web (evita misturar guards).
     * Sessão: use user('user') / user('admin').
     *
     * @param string|null $guard Guard de sessão opcional (ex: 'user', 'admin').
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

        // API / JSON: só o user injetado pelo auth:api (sem sessão web)
        if ($this->expects_json()) {
            return $this->user;
        }

        return $this->user ?? \MUCRM\engine\support\auth\auth::user('user');
    }

    /**
     * Emite uma resposta HTTP em formato JSON e encerra a requisição.
     *
     * @param mixed $data Dados a serem retornados (Array, Objeto ou Collection).
     * @param int $status Código de status HTTP (200, 201, 400, 404, etc).
     * @param array $headers Cabeçalhos HTTP adicionais (ex: CORS).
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
