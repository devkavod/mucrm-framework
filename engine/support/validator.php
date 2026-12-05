<?php

namespace MUCRM\engine\support;

/**
 * Class Validator
 *
 * Motor de validação de dados da MUCRM. Permite a verificação de regras complexas
 * através de strings simplificadas (ex: 'required|min:8|match:password_confirm').
 *
 * As mensagens de erro são armazenadas automaticamente em sessões flash para
 * exibição imediata na UI após falhas.
 *
 * @package App\mucrm\engine\support
 */
class validator
{
    private static $cachedErrors = null;

    /** @var array<string, mixed> Dados da requisição em validação (match, unique, etc.) */
    private static array $validationData = [];

    /**
     * Valida um campo específico contra uma lista de regras.
     *
     * O método explode a string de regras e invoca dinamicamente métodos privados
     * seguindo o padrão 'validate' + NomeDaRegra.
     *
     * @param array $data Dados da entrada (normalmente $_POST ou $_GET).
     * @param string $field O nome da chave no array de dados.
     * @param string $rules Regras separadas por barra vertical (ex: 'required|email').
     * @param array $customMessages Mensagem personalizada opcional (sobrescreve o padrão).
     * @return bool Retorna true se todas as regras passarem.
     */
    public static function make(array $data, string $field, string $rules, array $customMessages = []): bool
    {
        // Lógica para campos com asterisco (Ex: sockets.*)
        if (str_contains($field, '.*')) {
            $baseField = str_replace('.*', '', $field);
            $arrayData = $data[$baseField] ?? [];

            if (is_array($arrayData)) {
                foreach ($arrayData as $index => $itemValue) {
                    // Criamos um dado temporário para validar o item individualmente
                    $tempField = "{$baseField}.{$index}";
                    $tempData  = [$tempField => $itemValue];

                    // Chamada recursiva: valida o item atual como se fosse um campo comum
                    if (!self::make($tempData, $tempField, $rules, $customMessages)) {
                        return false; // Para no primeiro erro encontrado
                    }
                }

                return true; // Todos os itens do array passaram
            }
        }

        //  Lógica padrão para campos comuns (ou itens individuais do array acima)
        self::$validationData = $data;

        $ruleList = explode('|', $rules);
        $value    = $data[$field] ?? null;

        $isNullable = in_array('nullable', $ruleList);
        // Sua correção para evitar o warning de array para string conversion
        $isEmpty = ($value === null || (is_string($value) && trim($value) === '') || (is_array($value) && count($value) === 0));

        if ($isNullable && $isEmpty) {
            return true;
        }

        $ruleList = array_diff($ruleList, ['nullable']);

        foreach ($ruleList as $ruleName) {
            $params = [];

            if (str_contains($ruleName, ':')) {
                [$ruleName, $paramValue] = explode(':', $ruleName);
                $params                  = explode(',', $paramValue); // Suporte a múltiplos parâmetros (ex: unique:table,col)
            }

            $method = self::resolve_validator_method($ruleName);

            if ($method === null) {
                continue;
            }

            if (!self::$method($value, $params)) {
                $ruleKey        = "{$field}.{$ruleName}";
                $genericRuleKey = preg_replace('/\.\d+\./', '.*.', $ruleKey);

                if (isset($customMessages[$ruleKey])) {
                    $template = $customMessages[$ruleKey];
                } elseif (isset($customMessages[$genericRuleKey])) {
                    $template = $customMessages[$genericRuleKey];
                } elseif (isset($customMessages[$field])) {
                    $template = $customMessages[$field];
                } else {
                    $_SESSION['__flash_errors'][$field] = self::get_default_message($field, $ruleName, $params);

                    return false;
                }

                $_SESSION['__flash_errors'][$field] = self::format_custom_message($template, $field, $params);

                return false;
            }
        }

        return true;
    }

    /**
     * Resolve o método validate_* para uma regra (snake_case V4 + fallback camelCase legado).
     */
    private static function resolve_validator_method(string $ruleName): ?string
    {
        $normalized = str_replace('-', '_', $ruleName);

        $candidates = [
            'validate_' . $normalized,
            'validate' . str_replace(' ', '', ucwords(str_replace('_', ' ', $normalized))),
        ];

        foreach ($candidates as $method) {
            if (method_exists(self::class, $method)) {
                return $method;
            }
        }

        return null;
    }
    /**
     * Dicionário de mensagens padrão para cada regra disponível.
     *
     * @param string $field Nome do campo formatado.
     * @param string $rule Nome da regra violada.
     * @param array $params Parâmetros adicionais (como valores de min/max).
     * @return string
     */
    private static function get_default_message($field, $rule, $params): string
    {
        $fieldName = ucfirst(str_replace(['_', '-'], ' ', $field));
        $params_0  = $params[0] ?? null;
        $params_1  = $params[1] ?? null;
        $messages  = [
            'required'       => "O campo {$fieldName} é obrigatório e não pode ficar vazio.",
            'email'          => "O e-mail digitado no campo {$fieldName} não parece válido.",
            'min'            => "O campo {$fieldName} está muito curto. Use pelo menos {$params_0} caracteres.",
            'max'            => "o campo {$fieldName} passou do limite. Use no máximo {$params_0} caracteres.",
            'numeric'        => "O campo {$fieldName} só aceita números.",
            'integer'        => "O campo {$fieldName} deve ser um número inteiro.",
            'float'          => "O campo {$fieldName} deve ser um número.",
            'boolean'        => "O campo {$fieldName} deve ser verdadeiro ou falso.",
            'alphanumeric'   => "O campo {$fieldName} deve conter apenas letras e números.",
            'alpha'          => "O campo {$fieldName} deve conter apenas letras.",
            'match'          => "Os campos não conferem. O campo {$fieldName} deve ser igual ao campo {$params_0}.",
            'confirmed'      => "O campo {$fieldName} não confere com a confirmação.",
            'url'            => "O endereço digitado no campo {$fieldName} não é um link válido.",
            'in'             => "O valor selecionado para o campo {$fieldName} é inválido.",
            'string'         => "O campo {$fieldName} deve ser um texto válido.",
            'exists'         => "O valor selecionado para o campo {$fieldName} não foi encontrado no sistema.",
            'unique'         => "Este {$fieldName} já está sendo utilizado. Por favor, escolha outro.",
            'digits_between' => "O campo {$fieldName} deve conter entre {$params_0} e {$params_1} dígitos.",
            'between'        => "O campo {$fieldName} deve estar entre {$params_0} e {$params_1}.",
            'array'          => "O campo {$fieldName} deve ser um array.",
        ];

        return $messages[$rule] ?? "O campo {$fieldName} contém um erro de validação.";
    }

    private static function format_custom_message(string $template, string $field, array $params): string
    {
        // 1. Extração de Identidade (mesma lógica do padrão)
        $index       = null;
        $displayName = $field;

        if (str_contains($field, '.')) {
            $parts     = explode('.', $field);
            $baseField = $parts[0];
            // Pega o número da posição (ex: sockets.2 -> vira índice 3 para o usuário)
            $index       = isset($parts[1]) ? (int) $parts[1] + 1 : null;
            $displayName = ucfirst(str_replace(['_', '-'], ' ', $baseField));
        } else {
            $displayName = ucfirst(str_replace(['_', '-'], ' ', $field));
        }

        // 2. Mapeamento de Substituição
        $replace = [
            ':attribute' => $displayName,
            ':index'     => $index ? (string) $index : '',
            ':p0'        => $params[0] ?? '',
            ':p1'        => $params[1] ?? '',
            ':value'     => $params[0] ?? '', // Caso queira mostrar o valor que falhou
        ];

        // 3. Executa a troca
        $message = strtr($template, $replace);

        // Limpeza de espaços extras (caso o :index não seja usado na frase)
        return str_replace('  ', ' ', trim($message));
    }

    /**
     * Carrega os erros da sessão para o cache uma única vez.
     */
    private static function load_errors_into_cache()
    {
        if (self::$cachedErrors === null) {
            self::$cachedErrors = $_SESSION['__flash_errors'] ?? [];

            unset($_SESSION['__flash_errors']);
        }
    }

    /**
     * Retorna o repositório de erros da sessão e limpa o cache logo em seguida.
     *
     * @return array<string, string> Lista de erros indexada pelo nome do campo.
     */

    public static function get_errors(): array
    {
        self::load_errors_into_cache();

        return self::$cachedErrors;
    }

    /**
     * Retorna o erro de um campo e o remove da sessão imediatamente.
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

    /**
     * Campo obrigatório e não vazio
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_required($value): bool
    {
        if (is_array($value)) {
            return count($value) > 0;
        }

        return $value !== null && trim((string) $value) !== '';
    }

    /**
     * Apenas números (inteiros ou decimais)
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_numeric($value): bool
    {
        return is_numeric($value);
    }

    /**
     * Número inteiro
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_integer($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_INT) !== false;
    }

    /**
     * Array
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_array($value): bool
    {
        return is_array($value);
    }

    /**
     * Número float
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_float($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_FLOAT) !== false;
    }

    /**
     * Booleano
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_boolean($value): bool
    {
        return in_array($value, [true, false, 1, 0, 'true', 'false', '1', '0'], true);
    }

    /**
     * E-mail válido
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_email($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Tamanho mínimo de caracteres
     *
     * @param mixed $value Valor a ser validado
     * @param array $min Tamanho mínimo
     * @return bool
     */
    private static function validate_min($value, array $min): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return mb_strlen((string) $value) >= (int) ($min[0] ?? 0);
    }

    /**
     * Tamanho máximo de caracteres
     *
     * @param mixed $value Valor a ser validado
     * @param array $max Tamanho máximo
     * @return bool
     */
    private static function validate_max($value, array $max): bool
    {
        return mb_strlen((string) ($value ?? '')) <= (int) ($max[0] ?? 0);
    }

    /**
     * Apenas letras e números (sem espaços ou símbolos)
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_alphanumeric($value): bool
    {
        return ctype_alnum((string) $value);
    }

    /**
     * Apenas letras
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_alpha($value): bool
    {
        return ctype_alpha((string) $value);
    }

    /**
     * Valida se o valor é exatamente igual a outro campo do POST
     *
     * @param mixed $value Valor a ser validado
     * @param array $params Campo a ser comparado
     * @return bool
     */
    private static function validate_match($value, array $params): bool
    {
        $fieldToMatch = $params[0] ?? '';

        return $value === (self::$validationData[$fieldToMatch] ?? null);
    }

    /**
     * Verifica se o valor é uma URL válida
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_url($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Verifica se o valor está dentro de uma lista (separada por vírgula)
     *
     * @param mixed $value Valor a ser validado
     * @param array $params Lista de valores permitidos
     * @return bool
     */
    private static function validate_in($value, array $params): bool
    {
        return in_array($value, $params);
    }

    /**
     * Verifica se é uma string real
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_string($value): bool
    {
        return is_string($value);
    }

    /**
     * Verifica se é uma data válida
     *
     * @param mixed $value Valor a ser validado
     * @return bool
     */
    private static function validate_date($value): bool
    {
        return strtotime($value) !== false;
    }

    /**
     * Verifica se o registro existe no banco de dados
     * Ex: exists:MEMB_INFO,memb___id
     *
     * @param mixed $value Valor a ser validado
     * @param array $params Tabela e coluna separadas por vírgula
     * @return bool
     */
    private static function validate_exists($value, array $params): bool
    {
        if (empty($value)) {
            return true; // Deixa o 'required' barrar se estiver vazio
        }

        $table       = preg_replace('/[^a-zA-Z0-9_]/', '', $params[0] ?? '');
        $column      = preg_replace('/[^a-zA-Z0-9_]/', '', $params[1] ?? '');
        $extraColumn = isset($params[2]) ? preg_replace('/[^a-zA-Z0-9_]/', '', $params[2]) : null;
        $extraValue  = $params[3] ?? null;

        // Converte 'true'/'false' para 1/0 (compatibilidade com TINYINT/BOOLEAN do MySQL)
        if ($extraValue !== null) {
            $lower = strtolower($extraValue);

            if ($lower === 'true') {
                $extraValue = 1;
            } elseif ($lower === 'false') {
                $extraValue = 0;
            }
        }

        try {
            if ($extraColumn && $extraValue !== null) {
                $stmt = \DB::prepare("SELECT 1 FROM {$table} WHERE {$column} = ? AND {$extraColumn} = ?");
                $stmt->execute([$value, $extraValue]);
            } else {
                $stmt = \DB::prepare("SELECT 1 FROM {$table} WHERE {$column} = ?");
                $stmt->execute([$value]);
            }

            return (bool) $stmt->fetch();
        } catch (\Throwable $e) {
            log::error('Validator@exists falhou', [
                'table'   => $table,
                'column'  => $column,
                'value'   => $value,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Verifica se o registro é único no banco de dados
     * Ex: unique:tabela,coluna
     *
     * @param mixed $value Valor a ser validado
     * @param array $params Tabela e coluna separadas por vírgula
     * @return bool
     */
    private static function validate_unique($value, array $params): bool
    {
        if (empty($value)) {
            return true;
        }

        $table        = preg_replace('/[^a-zA-Z0-9_]/', '', $params[0] ?? '');
        $column       = preg_replace('/[^a-zA-Z0-9_]/', '', $params[1] ?? '');
        $ignoreValue  = $params[2] ?? null;
        $ignoreColumn = preg_replace('/[^a-zA-Z0-9_]/', '', $params[3] ?? 'id');

        $sql   = "SELECT 1 FROM {$table} WHERE {$column} = ?";
        $binds = [$value];

        // Lógica para ignorar ID (Útil no Update)
        if ($ignoreValue !== null && $ignoreValue !== 'null') {
            $sql .= " AND {$ignoreColumn} != ?";
            $binds[] = $ignoreValue;
        }

        // Espera pares: 'coluna', 'valor' a partir do índice 4
        for ($i = 4; $i < count($params); $i += 2) {
            if (isset($params[$i]) && isset($params[$i + 1])) {
                $extraCol = preg_replace('/[^a-zA-Z0-9_]/', '', $params[$i]);
                $extraVal = $params[$i + 1];

                $sql .= " AND {$extraCol} = ?";
                $binds[] = $extraVal;
            }
        }

        try {
            $stmt = \DB::prepare($sql);
            $stmt->execute($binds);

            return !((bool) $stmt->fetch());
        } catch (\Throwable $e) {
            // Usa o sistema de logs que você já planejou
            log::error('Validator@unique falhou', [
                'table'   => $table,
                'column'  => $column,
                'value'   => $value,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Verifica se o valor é numérico e está entre um mínimo e um máximo
     * Ex: digits_between:4,6
     *
     * @param mixed $value Valor a ser validado
     * @param array $params Mínimo e máximo separados por vírgula
     * @return bool
     */
    private static function validate_digits_between($value, array $params): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        $length = strlen((string) $value);
        $min    = (int) ($params[0] ?? 0);
        $max    = (int) ($params[1] ?? 0);

        return $length >= $min && $length <= $max;
    }

    /**
     * Verifica se o valor está entre um mínimo e um máximo
     * Ex: between:4,6
     *
     * @param mixed $value Valor a ser validado
     * @param array $params Mínimo e máximo separados por vírgula
     * @return bool
     */
    private static function validate_between($value, array $params): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        $min = (int) ($params[0] ?? 0);
        $max = (int) ($params[1] ?? 0);

        return $value >= $min && $value <= $max;
    }

}
