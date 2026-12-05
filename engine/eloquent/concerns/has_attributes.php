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
     * Suporta: int, bool, float, array/json, string, date/datetime.
     *
     * @param string $key Nome do atributo.
     * @param mixed $value Valor bruto.
     * @return mixed Valor convertido.
     */
    protected function cast_attribute(string $key, $value)
    {
        if (!isset($this->casts[$key]) || is_null($value)) {
            return $value;
        }

        switch ($this->casts[$key]) {
            case 'int':
            case 'integer':
                return (int) $value;

            case 'bool':
            case 'boolean':
                // filter_var é mais rigoroso com strings "0" e "false"
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);

            case 'float':
            case 'double':
            case 'decimal':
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
     * @return void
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
     * Sincroniza os atributos atuais com os originais.
     * Chamado automaticamente após save() e update().
     *
     * @return void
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
