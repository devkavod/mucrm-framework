<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait has_attributes
 *
 * Gerencia os atributos da entidade, manipulação de casts, verificação de
 * mass-assignment (fillable/guarded) e controle de alterações (dirty/original).
 *
 * @property array $attributes
 * @property array $original
 * @property array $casts
 * @property array $fillable
 * @property array $guarded
 * @property array $hidden
 * @property bool $strictAttributes
 * @property int $maxDepth
 * @property array $relations
 * @property-read bool $globalStrictMode
 */
trait has_attributes
{
    /**
     * Converte um atributo para o tipo definido no array $casts.
     * Suporta: int, bool, float, decimal (ou decimal:2), array/json, string, date/datetime,
     * encrypted (ou encrypted:array) e backed enum (a classe do enum como cast).
     *
     * decimal devolve texto ('1234.50'), nunca float: dinheiro não pode perder centavo
     * na conta do PHP. Com casas (decimal:2), arredonda no texto, metade para cima.
     *
     * encrypted fica em texto puro na memória e cifrado no banco: só o valor que
     * vem do banco ($fromDatabase) é decifrado; attributes_for_database() cifra.
     *
     * @param string $key          Nome do atributo.
     * @param mixed  $value        Valor bruto.
     * @param bool   $fromDatabase true quando o valor veio de uma linha do banco.
     * @return mixed Valor convertido.
     */
    protected function cast_attribute(string $key, $value, bool $fromDatabase = false)
    {
        if (!isset($this->casts[$key]) || is_null($value)) {
            return $value;
        }

        $cast = (string) $this->casts[$key];

        // 'decimal:2' → tipo 'decimal', argumento '2'.
        [$type, $argument] = array_pad(explode(':', $cast, 2), 2, null);

        // Backed enum: 'status' => invoice_status::class (ou 'enum:' . invoice_status::class).
        $enum = $type === 'enum' ? (string) $argument : (str_contains($cast, '\\') ? $cast : null);

        if ($enum !== null && enum_exists($enum)) {
            return $this->cast_to_enum($key, $enum, $value);
        }

        if ($type === 'enum') {
            throw new \LogicException("O cast de [{$key}] aponta para um enum que não existe: {$enum}.");
        }

        if ($type === 'encrypted') {
            if (!$fromDatabase) {
                return $value;
            }

            $plain = $this->decrypt_attribute($key, (string) $value);

            return in_array($argument, ['array', 'json'], true) ? json_decode($plain, true) : $plain;
        }

        if ($type === 'decimal') {
            return self::decimal_string($value, $argument === null ? null : (int) $argument);
        }

        switch ($type) {
            case 'int':
            case 'integer':
                return (int) $value;

            case 'bool':
            case 'boolean':
                // filter_var é mais rigoroso com strings "0" e "false"
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);

            case 'float':
            case 'double':
                return (float) $value;

            case 'array':
            case 'json':
                if (is_array($value)) {
                    return $value;
                }
                $decoded = json_decode($value, true);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new \Exception("Erro ao decodificar JSON do atributo [$key]");
                }

                return $decoded;

            case 'string':
                return (string) $value;

            case 'date':
            case 'datetime':
                try {
                    if ($value instanceof \DateTimeInterface) {
                        return $value;
                    }

                    return \MUCRM\engine\date_time\time::parse($value);
                } catch (\Exception $e) {
                    return null;
                }

            default:
                return $value;
        }
    }

    /**
     * Valor para o backed enum do cast. Aceita o próprio enum ou o valor que o banco
     * guarda ('paid', 1). Valor que não existe no enum é recusado.
     */
    protected function cast_to_enum(string $key, string $enum, mixed $value): \BackedEnum
    {
        if ($value instanceof $enum) {
            return $value;
        }

        if (!is_subclass_of($enum, \BackedEnum::class)) {
            throw new \LogicException("O cast de [{$key}] precisa de um backed enum (enum {$enum}: string|int).");
        }

        if ($value instanceof \BackedEnum) {
            throw new \InvalidArgumentException('[' . $key . '] espera ' . $enum . ', veio ' . get_class($value) . '.');
        }

        // Enum de inteiro: o banco pode devolver '1' em texto.
        $cases = $enum::cases();

        if ($cases !== [] && is_int($cases[0]->value) && is_numeric($value)) {
            $value = (int) $value;
        }

        try {
            return $enum::from($value);
        } catch (\ValueError | \TypeError $e) {
            throw new \InvalidArgumentException("Valor inválido para [{$key}]: " . var_export($value, true) . " não existe em {$enum}.", 0, $e);
        }
    }

    /**
     * Decifra um atributo encrypted vindo do banco. Falha com o nome do atributo
     * (dado gravado sem cifra ou com outra chave), nunca devolve lixo.
     */
    protected function decrypt_attribute(string $key, string $payload): string
    {
        try {
            return \MUCRM\engine\support\crypt::decrypt_string($payload);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException("Não foi possível decifrar [{$key}] de " . static::class . ': ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Verifica se um atributo é permito para mass-assignment (fillable).
     *
     * @param string $key Nome do atributo.
     * @return bool Retorna true se o atributo for preenchível.
     */
    public function is_fillable(string $key): bool
    {
        return in_array($key, $this->fillable);
    }

    /**
     * Preenche o modelo com um array de atributos respeitando o mass-assignment.
     *
     * @param array $attributes Array de atributos.
     * @return static O modelo atual para encadeamento.
     */
    public function fill(array $attributes)
    {
        $this->fill_attributes($attributes);

        return $this;
    }

    /**
     * Preenche o modelo com um array de atributos ignorando o mass-assignment.
     *
     * @param array $attributes Array de atributos.
     * @return static O modelo atual para encadeamento.
     */
    public function force_fill(array $attributes)
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }

        return $this;
    }

    /**
     * Preenche apenas os atributos permitidos pelo $fillable.
     * Protege contra mass-assignment de campos não autorizados.
     *
     * @param array $attributes Atributos recebidos (ex: dados do POST).
     */
    protected function fill_attributes(array $attributes)
    {
        foreach ($attributes as $key => $value) {

            if (!empty($this->fillable)) {
                if (!in_array($key, $this->fillable)) {
                    if ($this->strictAttributes || static::$globalStrictMode) {
                        throw new \Exception("Atributo [$key] não permitido.");
                    }

                    continue;
                }
            } elseif (!empty($this->guarded)) {
                if (in_array('*', $this->guarded) || in_array($key, $this->guarded)) {
                    continue;
                }
            }

            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }
    }

    /**
     * Libera a relação com contagem ou com join
     * @param string $key Nome do atributo.
     * @return bool Retorna true se for um atributo de runtime.
     */
    protected function is_runtime_attribute(string $key): bool
    {
        return str_ends_with($key, '_count')
            || str_contains($key, '.')
            || str_contains($key, '__');
    }

    /**
     * Retorna apenas os atributos que foram alterados desde o carregamento.
     *
     * @return array Array de atributos modificados.
     */
    public function get_dirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            // Se a chave não existe no original ou o valor mudou
            if (!array_key_exists($key, $this->original) || $value !== $this->original[$key]) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Verifica se o model foi modificado.
     *
     * @return bool Retorna true se houver modificações não salvas.
     */
    public function is_dirty(): bool
    {
        return !empty($this->get_dirty());
    }

    /**
     * Define um atributo diretamente com retorno fluente.
     * @param string $key O nome do atributo.
     * @param mixed $value O valor a ser definido.
     * @return static O modelo atual.
     */
    public function set_attribute(string $key, $value)
    {
        $this->attributes[$key] = $this->cast_attribute($key, $value);

        return $this;
    }

    /**
     * Retorna o dicionário bruto de atributos do model.
     */
    public function get_attributes(): array
    {
        return $this->attributes;
    }

    /**
     * Número em texto, sem passar por float: '1234.5' com 2 casas vira '1234.50',
     * '0.125' vira '0.13'. Valor que não é número volta como texto, sem mudar.
     *
     * @param mixed    $value  Texto, inteiro ou float.
     * @param int|null $places Casas decimais; null mantém as que vieram.
     */
    public static function decimal_string(mixed $value, ?int $places = null): string
    {
        if (is_float($value)) {
            // Menor representação exata do float (10.1 → '10.1', não 10.0999...).
            $value = var_export($value, true);
        }

        $text = trim((string) $value);

        if (preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            // Notação científica (1.0E+25) ou texto qualquer.
            if ($places !== null && is_numeric($text)) {
                return sprintf('%.' . max(0, $places) . 'F', (float) $text);
            }

            return $text;
        }

        $negative = ($m[1] ?? '') === '-';
        $integer  = ltrim($m[2], '0') === '' ? '0' : ltrim($m[2], '0');
        $fraction = $m[3] ?? '';

        if ($places !== null) {
            $places = max(0, $places);

            if (strlen($fraction) > $places) {
                $roundUp  = (int) $fraction[$places] >= 5;
                $fraction = substr($fraction, 0, $places);

                if ($roundUp) {
                    // Soma 1 na última casa mantida, levando o "vai um" para a esquerda.
                    $digits = $integer . $fraction;
                    $i      = strlen($digits) - 1;

                    while ($i >= 0 && $digits[$i] === '9') {
                        $digits[$i] = '0';
                        $i--;
                    }

                    $digits = $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
                    $integer  = substr($digits, 0, strlen($digits) - $places);
                    $fraction = $places > 0 ? substr($digits, -$places) : '';
                }
            } else {
                $fraction = str_pad($fraction, $places, '0');
            }
        }

        $result = $fraction === '' ? $integer : $integer . '.' . $fraction;

        // '-0.00' vira '0.00'.
        if ($negative && trim($result, '0.') !== '') {
            $result = '-' . $result;
        }

        return $result;
    }

    /**
     * Atributos no formato que o banco recebe: array/json vira JSON, bool vira 0/1 e
     * data vira ISO 8601 (Y-m-d\TH:i:s, lida igual em qualquer idioma do SQL Server).
     * Antes, o PDO gravava o texto "Array" e o false como ''.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    protected function attributes_for_database(array $attributes): array
    {
        foreach ($attributes as $key => $value) {
            [$type, $argument] = array_pad(explode(':', (string) ($this->casts[$key] ?? ''), 2), 2, null);

            // encrypted: cifra o texto (ou o JSON, em encrypted:array) com o crypt.
            if ($type === 'encrypted' && $value !== null) {
                $plain = in_array($argument, ['array', 'json'], true)
                    ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                    : (string) ($value instanceof \BackedEnum ? $value->value : $value);

                $attributes[$key] = \MUCRM\engine\support\crypt::encrypt_string($plain);

                continue;
            }

            if ($value instanceof \BackedEnum) {
                $attributes[$key] = $value->value;
            } elseif (is_array($value) && in_array($type, ['array', 'json'], true)) {
                $attributes[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } elseif (is_bool($value)) {
                $attributes[$key] = $value ? 1 : 0;
            } elseif ($value instanceof \DateTimeInterface) {
                $attributes[$key] = $value->format('Y-m-d\TH:i:s');
            }
        }

        return $attributes;
    }

    /**
     * Sincroniza os atributos atuais com os originais.
     * Chamado automaticamente após save() e update().
     */
    public function sync_original()
    {
        $this->original = $this->attributes;
    }

    /**
     * Converte o modelo e suas relações para um array.
     * Previne recursão infinita usando a profundidade (depth) e array de visitados.
     *
     * @param int $depth Profundidade atual da conversão.
     * @param array $visited Histórico de hashes já visitados.
     * @return array Representação do modelo em array.
     */
    public function to_array(int $depth = 0, array &$visited = []): array
    {
        $hash = spl_object_id($this);

        if (isset($visited[$hash]) || $depth >= $this->maxDepth) {
            return [];
        }

        $visited[$hash] = true;

        $data = [];

        // atributos
        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden, true)) {
                $data[$key] = $value;
            }
        }

        // relações
        foreach ($this->relations as $key => $value) {
            if (in_array($key, $this->hidden, true)) {
                continue;
            }

            $data[$key] = $this->serialize_relation_value($value, $depth, $visited);
        }

        // $visited guarda só o caminho atual (ancestrais): interrompe ciclos A → B → A,
        // mas um mesmo model compartilhado por vários pais continua sendo serializado.
        unset($visited[$hash]);

        return $data;
    }

    /**
     * Serializa o valor de uma relação: models viram array (com controle de
     * profundidade e ciclos), Collections/arrays viram lista.
     */
    protected function serialize_relation_value(mixed $value, int $depth, array &$visited): mixed
    {
        $convert = static function ($item) use ($depth, &$visited) {
            return ($item instanceof \MUCRM\engine\eloquent\model)
                ? $item->to_array($depth + 1, $visited)
                : $item;
        };

        if (is_iterable($value)) {
            $items = [];

            foreach ($value as $item) {
                $items[] = $convert($item);
            }

            return $items;
        }

        return $convert($value);
    }

    /**
     * Serializa o model para ser utilizado nativamente pelo json_encode.
     *
     * @return mixed Array serializável.
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_array();
    }

    /**
     * Converte o model ou suas coleções em uma string JSON.
     *
     * @param int $options Opções da função nativa json_encode.
     * @return string String JSON formatada.
     */
    public function to_json(int $options = 0): string
    {
        $json = json_encode(
            $this->jsonSerialize(),
            $options | JSON_THROW_ON_ERROR
        );

        return $json;
    }
}
