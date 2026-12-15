<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait has_attributes
 *
 * Manages the entity's attributes: casts, mass-assignment checks
 * (fillable/guarded), and change tracking (dirty/original).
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
     * Casts an attribute to the type declared in $casts.
     * Supports: int, bool, float, decimal (or decimal:2), array/json, string, date/datetime,
     * encrypted (or encrypted:array), and a backed enum (the enum class as the cast).
     *
     * decimal returns text ('1234.50'), never float: money must not lose a cent
     * in PHP arithmetic. With a scale (decimal:2), it rounds the text, half away from zero.
     *
     * encrypted stays as plain text in memory and ciphertext in the database: only a value
     * coming from the database ($fromDatabase) is decrypted; attributes_for_database() encrypts.
     *
     * @param string $key          Attribute name.
     * @param mixed  $value        Raw value.
     * @param bool   $fromDatabase true when the value came from a database row.
     * @return mixed The converted value.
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
                // filter_var is stricter with the strings "0" and "false"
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
     * Value for the cast's backed enum. Accepts the enum itself or the value the database
     * stores ('paid', 1). A value that is not in the enum is rejected.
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

        // Integer enum: the database may return '1' as text.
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
     * Decrypts an encrypted attribute coming from the database. It fails with the attribute name
     * (data stored without encryption, or with another key) instead of returning garbage.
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
     * Whether an attribute is allowed for mass assignment (fillable).
     *
     * @param string $key Attribute name.
     * @return bool True when the attribute is fillable.
     */
    public function is_fillable(string $key): bool
    {
        return in_array($key, $this->fillable);
    }

    /**
     * Fills the model from an array of attributes, honoring mass assignment.
     *
     * @param array $attributes Attribute array.
     * @return static The current model, for chaining.
     */
    public function fill(array $attributes)
    {
        $this->fill_attributes($attributes);

        return $this;
    }

    /**
     * Fills the model from an array of attributes, ignoring mass assignment.
     *
     * @param array $attributes Attribute array.
     * @return static The current model, for chaining.
     */
    public function force_fill(array $attributes)
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }

        return $this;
    }

    /**
     * Fills only the attributes allowed by $fillable.
     * Guards against mass-assigning fields that are not allowed.
     *
     * @param array $attributes Incoming attributes (POST data, for example).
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
     * Allows a relation that carries a count or a join.
     * @param string $key Attribute name.
     * @return bool True when it is a runtime attribute.
     */
    protected function is_runtime_attribute(string $key): bool
    {
        return str_ends_with($key, '_count')
            || str_contains($key, '.')
            || str_contains($key, '__');
    }

    /**
     * Returns only the attributes that changed since the model was loaded.
     *
     * @return array The attributes that changed.
     */
    public function get_dirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            // When the key is missing from the original, or the value changed
            if (!array_key_exists($key, $this->original) || $value !== $this->original[$key]) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Whether the model has been modified.
     *
     * @return bool True when there are unsaved changes.
     */
    public function is_dirty(): bool
    {
        return !empty($this->get_dirty());
    }

    /**
     * Sets an attribute directly and returns the model.
     * @param string $key The attribute name.
     * @param mixed $value The value to set.
     * @return static The current model.
     */
    public function set_attribute(string $key, $value)
    {
        $this->attributes[$key] = $this->cast_attribute($key, $value);

        return $this;
    }

    /**
     * Returns the model's raw attribute dictionary.
     */
    public function get_attributes(): array
    {
        return $this->attributes;
    }

    /**
     * A number as text, without going through float: '1234.5' with 2 places becomes '1234.50',
     * '0.125' becomes '0.13'. A value that is not a number comes back as text, unchanged.
     *
     * @param mixed    $value  Text, integer, or float.
     * @param int|null $places Decimal places; null keeps however many arrived.
     */
    public static function decimal_string(mixed $value, ?int $places = null): string
    {
        if (is_float($value)) {
            // Shortest exact representation of the float (10.1 → '10.1', not 10.0999...).
            $value = var_export($value, true);
        }

        $text = trim((string) $value);

        if (preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            // Scientific notation (1.0E+25) or any other text.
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
                    // Add 1 to the last kept digit, carrying the overflow to the left.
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
     * Attributes in the shape the database receives: array/json becomes JSON, bool becomes 0/1, and
     * a date becomes ISO 8601 (Y-m-d\TH:i:s, read the same way in any SQL Server language).
     * Before this, PDO stored the text "Array" and false as ''.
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
     * Syncs the current attributes with the originals.
     * Called automatically after save() and update().
     */
    public function sync_original()
    {
        $this->original = $this->attributes;
    }

    /**
     * Converts the model and its relations to an array.
     * Stops infinite recursion with a depth limit and a set of visited hashes.
     *
     * @param int $depth Current conversion depth.
     * @param array $visited Hashes already visited.
     * @return array The model as an array.
     */
    public function to_array(int $depth = 0, array &$visited = []): array
    {
        $hash = spl_object_id($this);

        if (isset($visited[$hash]) || $depth >= $this->maxDepth) {
            return [];
        }

        $visited[$hash] = true;

        $data = [];

        // attributes
        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden, true)) {
                $data[$key] = $value;
            }
        }

        // relations
        foreach ($this->relations as $key => $value) {
            if (in_array($key, $this->hidden, true)) {
                continue;
            }

            $data[$key] = $this->serialize_relation_value($value, $depth, $visited);
        }

        // $visited holds only the current path (ancestors): it breaks cycles A → B → A,
        // but the same model shared by several parents is still serialized.
        unset($visited[$hash]);

        return $data;
    }

    /**
     * Serializes a relation value: models become arrays (with depth and cycle
     * control), collections and arrays become lists.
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
     * Serializes the model for native json_encode.
     *
     * @return mixed A serializable array.
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_array();
    }

    /**
     * Converts the model or its collections to a JSON string.
     *
     * @param int $options Flags for the native json_encode.
     * @return string The formatted JSON string.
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
