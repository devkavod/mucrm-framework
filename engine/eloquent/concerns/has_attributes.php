<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait has_attributes
 *
 * The values of a model: type conversion (casts), which fields may be filled in from a form
 * (fillable/guarded), and which ones changed since the record was loaded.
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
     * Converts an attribute to the type declared in $casts.
     * Supports: int, bool, float, decimal (or decimal:2), array/json, string, date/datetime,
     * encrypted (or encrypted:array), and an enum with values (use the enum class as the cast).
     *
     * decimal returns text ('1234.50'), never float: money must not lose a cent
     * in PHP calculations. With places (decimal:2), it rounds: 0.125 becomes 0.13.
     *
     * encrypted is normal text in the model and encrypted in the database. Only a value that
     * came from the database ($fromDatabase) is decrypted; attributes_for_database() encrypts.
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

        // 'decimal:2' → type 'decimal', argument '2'.
        [$type, $argument] = array_pad(explode(':', $cast, 2), 2, null);

        // Enum: 'status' => invoice_status::class (or 'enum:' . invoice_status::class).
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
                // filter_var understands the texts "0" and "false" as false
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
     * The enum of the cast. Accepts the enum itself or the value that the database
     * stores ('paid', 1). A value that is not in the enum throws an error.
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

        // Enum of integers: the database may return '1' as text.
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
     * Decrypts a value that came from the database. If it cannot (stored without encryption or with
     * another key), throws an error with the attribute name instead of returning a meaningless text.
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
     * Can this attribute be filled in with fill()? (See $fillable.)
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function is_fillable(string $key): bool
    {
        return in_array($key, $this->fillable);
    }

    /**
     * Fills in the model from an array. Only the fields allowed in $fillable are accepted.
     *
     * @param array $attributes Attribute array.
     * @return static This model, so other methods can be called next.
     */
    public function fill(array $attributes)
    {
        $this->fill_attributes($attributes);

        return $this;
    }

    /**
     * Fills in the model from an array, with any field. Never use it with data from a form.
     *
     * @param array $attributes Attribute array.
     * @return static This model, so other methods can be called next.
     */
    public function force_fill(array $attributes)
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }

        return $this;
    }

    /**
     * Fills in only the attributes allowed by $fillable, so a form cannot
     * change fields it should not (is_admin, for example).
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
            } elseif (!empty($this->guarded) && $this->is_guarded_key((string) $key)) {
                // With neither list, no field would be saved: in debug mode, say what is missing.
                if (in_array('*', $this->guarded, true) && ($this->strictAttributes || static::$globalStrictMode)) {
                    throw new \Exception("Atributo [$key] não permitido: defina o \$fillable em " . static::class . '.');
                }

                continue;
            }

            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }
    }

    /**
     * Is the key blocked by $guarded? The symbols in a column name are removed when the SQL is
     * written, and databases treat upper and lower case as equal, so 'is_admin!' and 'IS_ADMIN'
     * would change the is_admin column. That is why anything that is not a simple column name is blocked.
     */
    private function is_guarded_key(string $key): bool
    {
        if (in_array('*', $this->guarded, true) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1) {
            return true;
        }

        foreach ($this->guarded as $guarded) {
            if (strcasecmp((string) $guarded, $key) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is this a value that a query adds to the model without being a column (a count or a join)?
     * @param string $key Attribute name.
     * @return bool
     */
    protected function is_runtime_attribute(string $key): bool
    {
        return str_ends_with($key, '_count')
            || str_contains($key, '.')
            || str_contains($key, '__');
    }

    /**
     * Returns only the attributes that changed since the model was loaded or saved.
     *
     * @return array The attributes that changed.
     */
    public function get_dirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            // It did not exist before, or the value is different
            if (!array_key_exists($key, $this->original) || !self::same_value($value, $this->original[$key])) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /** Compares two values. Two dates are equal when they are the same moment, even as different objects. */
    private static function same_value(mixed $current, mixed $original): bool
    {
        if ($current instanceof \DateTimeInterface && $original instanceof \DateTimeInterface) {
            return $current->format('Y-m-d H:i:s.u') === $original->format('Y-m-d H:i:s.u');
        }

        return $current === $original;
    }

    /**
     * Sets a calculated value that is not a column (posts_count from with_count()):
     * save() does not write it and replicate() does not copy it.
     *
     * @internal
     */
    public function set_computed(string $key, mixed $value): void
    {
        $this->attributes[$key] = $this->original[$key] = $this->cast_attribute($key, $value);
        $this->computed[$key]   = true;
    }

    /**
     * Is there any change that has not been saved?
     *
     * @return bool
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
     * Returns all the attributes, as they are kept in the model (without casts).
     */
    public function get_attributes(): array
    {
        return $this->attributes;
    }

    /**
     * A number as text, without becoming a float: '1234.5' with 2 places becomes '1234.50',
     * '0.125' becomes '0.13'. A value that is not a number comes back as text, unchanged.
     *
     * @param mixed    $value  Text, integer, or float.
     * @param int|null $places Decimal places; null keeps the ones it has.
     */
    public static function decimal_string(mixed $value, ?int $places = null): string
    {
        if (is_float($value)) {
            // Shortest text that represents this float (10.1 → '10.1', not 10.0999...).
            $value = var_export($value, true);
        }

        $text = trim((string) $value);

        if (preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            // A number written like 1.0E+25, or another text.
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
                    // Round up: add 1 to the last digit. A 9 becomes 0 and the 1 goes to the digit on its left.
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

        // '-0.00' becomes '0.00'.
        if ($negative && trim($result, '0.') !== '') {
            $result = '-' . $result;
        }

        return $result;
    }

    /**
     * The attributes in the format the database receives: array/json becomes JSON, bool becomes 0/1,
     * and a date becomes ISO 8601 (Y-m-d\TH:i:s), which SQL Server reads the same way in any language.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    protected function attributes_for_database(array $attributes): array
    {
        foreach ($attributes as $key => $value) {
            [$type, $argument] = array_pad(explode(':', (string) ($this->casts[$key] ?? ''), 2), 2, null);

            // encrypted: encrypts the text (or the JSON, in encrypted:array) with crypt.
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
     * Marks the current values as already saved: get_dirty() is empty after this.
     * Called by itself after save() and update().
     */
    public function sync_original()
    {
        $this->original = $this->attributes;
    }

    /**
     * Turns the model and its loaded relations into an array.
     * It has a depth limit and skips a model that is already being converted, so it never runs forever.
     *
     * @param int $depth Current level (0 is the first model).
     * @param array $visited Models being converted at this moment.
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

        // Attributes
        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden, true)) {
                $data[$key] = $value;
            }
        }

        // Relations
        foreach ($this->relations as $key => $value) {
            if (in_array($key, $this->hidden, true)) {
                continue;
            }

            $data[$key] = $this->serialize_relation_value($value, $depth, $visited);
        }

        // $visited has only the models above this one. That stops A → B → A from repeating
        // forever, but the same model under several parents is still included.
        unset($visited[$hash]);

        return $data;
    }

    /**
     * Converts a loaded relation: a model becomes an array (respecting the depth limit),
     * collections and arrays become lists.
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
     * Called by json_encode() to know what to write for this model.
     *
     * @return mixed The model as an array.
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_array();
    }

    /**
     * Turns the model into JSON text.
     *
     * @param int $options Flags of json_encode().
     * @return string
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
