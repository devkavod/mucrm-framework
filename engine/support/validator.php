<?php

namespace MUCRM\engine\support;

use MUCRM\engine\support\validation\basic_rules;
use MUCRM\engine\support\validation\brazil_rules;
use MUCRM\engine\support\validation\comparison_rules;
use MUCRM\engine\support\validation\conditional_rules;
use MUCRM\engine\support\validation\file_rules;
use MUCRM\engine\support\validation\format_rules;
use MUCRM\engine\support\validation\password_rules;
use MUCRM\engine\support\validation\result;
use MUCRM\engine\support\validation\rule;

/**
 * Validação de dados.
 *
 *   $result = validator::validate($data, [
 *       'type'     => 'required|in:pf,pj',
 *       'document' => 'required_if:type,pj|cnpj',
 *       'contract' => 'required|file|mimes:pdf|max_kb:5120',
 *       'code'     => ['required', 'regex:/^[A-Z]{2}|[0-9]{4}$/'],   // array: regra com | ou ,
 *       'tags.*'   => 'string|max:30',
 *   ]);
 *
 *   $result->fails();      $result->errors();      $result->first('document');
 *
 * Na requisição use request()->check($rules): em falha volta com os erros (web)
 * ou responde 422 (API).
 *
 * Regras do app entram sem mexer aqui: um objeto que implementa validation\rule,
 * uma closure na lista de regras ou validator::extend('nome', ...).
 *
 * Cada chamada cria uma instância própria: os dados e os erros não ficam em estático.
 */
class validator
{
    use basic_rules;
    use conditional_rules;
    use comparison_rules;
    use format_rules;
    use file_rules;
    use brazil_rules;
    use password_rules;

    /** Regras que decidem se o campo pode ou deve vir vazio; rodam antes das outras. */
    private const PRESENCE_RULES = [
        'required_if', 'required_unless', 'required_with', 'required_without', 'prohibited_if', 'prohibited',
    ];

    /** Regras cujo parâmetro é um texto só (pode ter vírgula). */
    private const RAW_PARAMETER_RULES = ['regex', 'not_regex', 'date_format'];

    /** Regras cujo primeiro parâmetro é outro campo (para o :other da mensagem). */
    private const FIELD_PARAMETER_RULES = ['match', 'same', 'different', 'required_if', 'required_unless', 'prohibited_if'];

    /** Regras de comparação que aceitam outro campo ou um valor (data ou número). */
    private const FIELD_OR_VALUE_RULES = ['before', 'after', 'before_or_equal', 'after_or_equal', 'gt', 'gte', 'lt', 'lte'];

    /** @var array<string, array{check: callable, message: ?string}> Regras registradas pelo app. */
    private static array $extensions = [];

    /** @var array<string, string>|null Erros da sessão já lidos neste ciclo. */
    private static ?array $cachedErrors = null;

    /** ID da requisição em que $cachedErrors foi lido (num worker, a próxima requisição relê). */
    private static ?string $cachedErrorsFor = null;

    /** @var array<string, string> Erros desta validação: caminho => mensagem. */
    private array $errors = [];

    /** @var list<array{name: string, params: list<string>, rule: mixed}> Regras do campo em validação. */
    private array $currentRules = [];

    /**
     * @param array<string, mixed>  $data       Dados em validação.
     * @param array<string, string> $messages   Mensagens próprias ('campo.regra', 'campo.*.regra' ou 'campo').
     * @param array<string, string> $attributes Nome do campo nas mensagens ('document' => 'CNPJ').
     */
    private function __construct(
        private readonly array $data,
        private readonly array $messages,
        private readonly array $attributes
    ) {
    }

    /**
     * Valida os dados e devolve o resultado, sem tocar na sessão.
     *
     * @param array<string, mixed>               $data
     * @param array<string, string|list<mixed>>  $rules      Campo => 'regra|regra' ou lista de regras.
     * @param array<string, string>              $messages
     * @param array<string, string>              $attributes
     */
    public static function validate(array $data, array $rules, array $messages = [], array $attributes = []): result
    {
        $validator = new self($data, $messages, $attributes);

        foreach ($rules as $field => $fieldRules) {
            $parsed = $validator->parse_rules($fieldRules);

            foreach ($validator->expand_field((string) $field) as $path) {
                $validator->validate_path($path, (string) $field, $parsed);
            }
        }

        return new result($validator->errors, $validator->validated_data(array_keys($rules)));
    }

    /**
     * Valida um campo e grava o erro na sessão (formato antigo, usado por formulários web).
     *
     * @param array<string, mixed>  $data
     * @param string|list<mixed>    $rules
     * @param array<string, string> $customMessages
     */
    public static function make(array $data, string $field, string|array $rules, array $customMessages = []): bool
    {
        $result = self::validate($data, [$field => $rules], $customMessages);

        foreach ($result->errors() as $path => $message) {
            $_SESSION['__flash_errors'][$path] = $message;
        }

        return $result->passes();
    }

    /**
     * Registra uma regra do app, usada pelo nome como as do motor.
     *
     *   validator::extend('ncm', fn ($value) => preg_match('/^\d{8}$/', (string) $value) === 1,
     *       'O campo :attribute deve ser um NCM de 8 dígitos.');
     *
     *   'product_ncm' => 'required|ncm'
     *
     * A função recebe ($value, $attribute, $data, $params) e devolve true, false
     * (usa a mensagem registrada) ou o texto do erro.
     * Uma tradução em validation.<nome> tem prioridade sobre a mensagem registrada.
     */
    public static function extend(string $name, callable $check, ?string $message = null): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Nome de regra inválido: [{$name}]. Use letras minúsculas, números e _.");
        }

        self::$extensions[$name] = ['check' => $check, 'message' => $message];
    }

    /** Esquece as regras registradas por extend() (para testes). */
    public static function flush_extensions(): void
    {
        self::$extensions = [];
    }

    // ------------------------------------------------------------------
    // Erros da sessão (formulário web depois do redirect)
    // ------------------------------------------------------------------

    /**
     * Erros gravados na sessão pela requisição anterior. Lidos uma vez por
     * requisição: num worker de processo longo, a requisição seguinte relê a sessão.
     *
     * @return array<string, string>
     */
    public static function get_errors(): array
    {
        self::load_errors_into_cache();

        return self::$cachedErrors;
    }

    /**
     * Erro de um campo, ou o primeiro erro de todos.
     */
    public static function get_first_error(?string $field = null): ?string
    {
        self::load_errors_into_cache();

        if (empty(self::$cachedErrors)) {
            return null;
        }

        if ($field !== null) {
            return self::$cachedErrors[$field] ?? null;
        }

        $firstError = reset(self::$cachedErrors);

        return is_array($firstError) ? reset($firstError) : $firstError;
    }

    /** Esquece os erros já lidos da sessão (o próximo get_errors() relê). */
    public static function flush_errors(): void
    {
        self::$cachedErrors    = null;
        self::$cachedErrorsFor = null;
    }

    private static function load_errors_into_cache(): void
    {
        $requestId = request_context::id();

        if (self::$cachedErrors === null || self::$cachedErrorsFor !== $requestId) {
            self::$cachedErrors    = $_SESSION['__flash_errors'] ?? [];
            self::$cachedErrorsFor = $requestId;

            unset($_SESSION['__flash_errors']);
        }
    }

    // ------------------------------------------------------------------
    // Execução
    // ------------------------------------------------------------------

    /**
     * Texto ou lista de regras => lista de ['name', 'params', 'rule'].
     *
     * @return list<array{name: string, params: list<string>, rule: mixed}>
     */
    private function parse_rules(mixed $rules): array
    {
        if (is_string($rules)) {
            $rules = explode('|', $rules);
        } elseif ($rules instanceof rule || $rules instanceof \Closure) {
            $rules = [$rules];
        } elseif (!is_array($rules)) {
            throw new \InvalidArgumentException('As regras de um campo devem ser texto ou lista.');
        }

        $parsed = [];

        foreach ($rules as $item) {
            if ($item instanceof rule) {
                $parsed[] = ['name' => self::short_class_name($item), 'params' => [], 'rule' => $item];

                continue;
            }

            if ($item instanceof \Closure) {
                $parsed[] = ['name' => 'closure', 'params' => [], 'rule' => $item];

                continue;
            }

            if (!is_string($item)) {
                throw new \InvalidArgumentException('Regra de validação inválida: use texto, um objeto validation\\rule ou uma closure.');
            }

            $item = trim($item);

            if ($item === '') {
                continue;
            }

            // Só o primeiro ':' separa nome e parâmetros (regex e formatos de data têm ':').
            $parts = explode(':', $item, 2);
            $name  = str_replace('-', '_', trim($parts[0]));
            $raw   = $parts[1] ?? null;

            if ($raw === null) {
                $params = [];
            } elseif (in_array($name, self::RAW_PARAMETER_RULES, true)) {
                $params = [$raw];
            } else {
                $params = explode(',', $raw);
            }

            $parsed[] = ['name' => $name, 'params' => $params, 'rule' => null];
        }

        return $parsed;
    }

    /**
     * Valida um caminho concreto ('document', 'items.2.price').
     *
     * @param list<array{name: string, params: list<string>, rule: mixed}> $rules
     */
    private function validate_path(string $path, string $field, array $rules): void
    {
        $names = array_column($rules, 'name');
        [$present, $value] = $this->lookup($path);

        // sometimes: só valida o campo que veio nos dados.
        if (!$present && in_array('sometimes', $names, true)) {
            return;
        }

        $this->currentRules = $rules;
        $empty              = self::is_empty($value);

        // 1) Obrigatoriedade condicional (required_if, prohibited_if...).
        foreach ($rules as $rule) {
            if (in_array($rule['name'], self::PRESENCE_RULES, true)
                && !$this->{'rule_' . $rule['name']}($value, $rule['params'], $path)) {
                $this->fail($path, $field, $rule);

                return;
            }
        }

        // 2) Vazio e não obrigatório: as outras regras não se aplicam.
        $hasPresenceRule = array_intersect($names, self::PRESENCE_RULES) !== [];

        if ($empty && (in_array('nullable', $names, true) || ($hasPresenceRule && !in_array('required', $names, true)))) {
            return;
        }

        // 3) As demais, na ordem escrita; para no primeiro erro do campo.
        foreach ($rules as $rule) {
            if (in_array($rule['name'], self::PRESENCE_RULES, true) || in_array($rule['name'], ['nullable', 'sometimes'], true)) {
                continue;
            }

            $outcome = $this->run_rule($rule, $value, $path);

            if ($outcome !== true) {
                $this->fail($path, $field, $rule, is_string($outcome) ? $outcome : null);

                return;
            }
        }
    }

    /**
     * Executa uma regra. true = passou; false = falhou com a mensagem padrão;
     * texto = falhou com esse texto.
     *
     * @param array{name: string, params: list<string>, rule: mixed} $rule
     */
    private function run_rule(array $rule, mixed $value, string $path): bool|string
    {
        if ($rule['rule'] instanceof rule) {
            return $rule['rule']->passes($value, $path, $this->data) ? true : $rule['rule']->message();
        }

        if ($rule['rule'] instanceof \Closure) {
            return self::closure_outcome(($rule['rule'])($value, $path, $this->data));
        }

        $method = 'rule_' . $rule['name'];

        if (method_exists($this, $method)) {
            return $this->{$method}($value, $rule['params'], $path);
        }

        if (isset(self::$extensions[$rule['name']])) {
            return self::closure_outcome((self::$extensions[$rule['name']]['check'])($value, $path, $this->data, $rule['params']));
        }

        // Regra desconhecida é erro de quem escreveu: ignorar deixaria o campo sem validação.
        throw new \InvalidArgumentException("Regra de validação desconhecida: [{$rule['name']}].");
    }

    /** Retorno de closure: false ou texto falham; o resto (true, null) passa. */
    private static function closure_outcome(mixed $outcome): bool|string
    {
        if ($outcome === false) {
            return false;
        }

        if (is_string($outcome)) {
            return $outcome;
        }

        return true;
    }

    /**
     * Grava o erro do campo. Ordem: mensagem própria do formulário, mensagem da
     * regra do app, tradução validation.<regra>, mensagem do extend(), padrão.
     *
     * @param array{name: string, params: list<string>, rule: mixed} $rule
     */
    private function fail(string $path, string $field, array $rule, ?string $ruleMessage = null): void
    {
        $name        = $rule['name'];
        $params      = $rule['params'];
        $replace     = $this->replacements($path, $field, $name, $params);
        $genericPath = self::generic_path($path);

        $candidates = ["{$path}.{$name}", "{$genericPath}.{$name}", "{$field}.{$name}", $path, $genericPath, $field];

        foreach ($candidates as $key) {
            if (isset($this->messages[$key])) {
                $this->errors[$path] = self::format_message($this->messages[$key], $path, $replace, $params);

                return;
            }
        }

        $translated = translator::has("validation.{$name}");

        if ($ruleMessage === null && $rule['rule'] === null && !$translated && isset(self::$extensions[$name]['message'])) {
            $ruleMessage = self::$extensions[$name]['message'];
        }

        if ($ruleMessage !== null) {
            $this->errors[$path] = self::format_message($ruleMessage, $path, $replace, $params);

            return;
        }

        $this->errors[$path] = translator::get($translated ? "validation.{$name}" : 'validation.default', $replace);
    }

    /**
     * Valores dos marcadores das mensagens (:attribute, :other, :values, :date...).
     *
     * @param list<string> $params
     * @return array<string, string>
     */
    private function replacements(string $path, string $field, string $rule, array $params): array
    {
        $first = $params[0] ?? '';
        $other = $first;

        if (in_array($rule, self::FIELD_PARAMETER_RULES, true)) {
            $other = $this->display_name($first, $first);
        } elseif (in_array($rule, ['required_with', 'required_without'], true)) {
            $other = implode(', ', array_map(fn (string $name) => $this->display_name($name, $name), $params));
        } elseif (in_array($rule, self::FIELD_OR_VALUE_RULES, true) && $this->lookup($first)[0]) {
            $other = $this->display_name($first, $first);
        }

        $values = in_array($rule, ['required_if', 'required_unless', 'prohibited_if'], true)
            ? implode(', ', array_slice($params, 1))
            : implode(', ', $params);

        return [
            'attribute' => $this->display_name($path, $field),
            'min'       => $first,
            'max'       => $params[1] ?? $first,
            'other'     => $other,
            'values'    => $values,
            'digits'    => $first,
            'date'      => $other,
            'format'    => $first,
            'kb'        => $first,
            'mimes'     => implode(', ', $params),
        ];
    }

    /**
     * Mensagem própria: aceita os marcadores das traduções e os antigos
     * :index (posição do item, a partir de 1), :p0, :p1 e :value.
     *
     * @param array<string, string> $replace
     * @param list<string>          $params
     */
    private static function format_message(string $template, string $path, array $replace, array $params): string
    {
        preg_match('/\.(\d+)(?:\.|$)/', $path, $match);

        $pairs = [
            ':index' => isset($match[1]) ? (string) ((int) $match[1] + 1) : '',
            ':p0'    => $params[0] ?? '',
            ':p1'    => $params[1] ?? '',
            ':value' => $params[0] ?? '',
        ];

        foreach ($replace as $key => $value) {
            $pairs[':' . $key] = $value;
        }

        // strtr troca o marcador mais longo primeiro (:values antes de :value).
        $message = strtr($template, $pairs);

        return str_replace('  ', ' ', trim($message));
    }

    /**
     * Nome do campo nas mensagens: o de $attributes, ou o caminho sem os índices
     * ('items.0.unit_price' => 'Items unit price').
     */
    private function display_name(string $path, string $field): string
    {
        foreach ([$path, self::generic_path($path), $field] as $key) {
            if (isset($this->attributes[$key])) {
                return $this->attributes[$key];
            }
        }

        $segments = array_filter(explode('.', $path), fn (string $segment) => $segment !== '*' && !ctype_digit($segment));

        return ucfirst(str_replace(['_', '-'], ' ', implode(' ', $segments)));
    }

    /** 'items.2.price' => 'items.*.price'. */
    private static function generic_path(string $path): string
    {
        return (string) preg_replace('/\.\d+(?=\.|$)/', '.*', $path);
    }

    // ------------------------------------------------------------------
    // Dados
    // ------------------------------------------------------------------

    /**
     * Troca os '*' pelos índices que existem nos dados: 'items.*.price' => items.0.price, items.1.price.
     *
     * @return list<string>
     */
    private function expand_field(string $field): array
    {
        if (!str_contains($field, '*')) {
            return [$field];
        }

        $paths = [''];

        foreach (explode('.', $field) as $segment) {
            $next = [];

            foreach ($paths as $prefix) {
                if ($segment !== '*') {
                    $next[] = $prefix === '' ? $segment : "{$prefix}.{$segment}";

                    continue;
                }

                [, $items] = $this->lookup($prefix);

                if (is_array($items)) {
                    foreach (array_keys($items) as $key) {
                        $next[] = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
                    }
                } elseif ($items !== null) {
                    // Esperava uma lista e veio outra coisa: valida o caminho literal (vale null).
                    $next[] = "{$prefix}.*";
                }
            }

            $paths = $next;
        }

        return $paths;
    }

    /**
     * Valor de um caminho com pontos. Uma chave literal com ponto ('items.0') tem prioridade.
     *
     * @return array{0: bool, 1: mixed} [existe, valor]
     */
    private function lookup(string $path): array
    {
        if ($path === '') {
            return [false, null];
        }

        if (array_key_exists($path, $this->data)) {
            return [true, $this->data[$path]];
        }

        $current = $this->data;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return [false, null];
            }

            $current = $current[$segment];
        }

        return [true, $current];
    }

    /**
     * Chaves de primeiro nível que tinham regra e vieram nos dados.
     *
     * @param list<int|string> $fields
     * @return array<string, mixed>
     */
    private function validated_data(array $fields): array
    {
        $validated = [];

        foreach ($fields as $field) {
            $top = explode('.', (string) $field)[0];

            if (array_key_exists($top, $this->data)) {
                $validated[$top] = $this->data[$top];
            }
        }

        return $validated;
    }

    /** null, texto só com espaços e lista vazia contam como vazio. */
    private static function is_empty(mixed $value): bool
    {
        return $value === null
            || (is_string($value) && trim($value) === '')
            || $value === [];
    }

    private static function short_class_name(object $object): string
    {
        $class = $object::class;
        $pos   = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
