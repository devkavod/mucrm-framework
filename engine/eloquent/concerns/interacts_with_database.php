<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait interacts_with_database
 *
 * Responsável pelas operações de persistência do padrão Active Record diretamente
 * na instância do model: INSERT, UPDATE, DELETE, refresh de atributos e gerenciamento
 * de cache em memória por requisição.
 *
 * Este trait é utilizado exclusivamente por {@see \MUCRM\engine\eloquent\model} e
 * depende de propriedades e métodos fornecidos pela classe base e outros traits.
 *
 * ── Propriedades herdadas de model ───────────────────────────────────────────
 * @property mixed        $db            Instância PDO da conexão com o banco de dados.
 * @property string       $table         Nome da tabela mapeada para este model.
 * @property string       $primaryKey    Nome da coluna da chave primária (padrão: 'id').
 * @property bool         $exists        Indica se o registro já existe no banco de dados.
 * @property array        $attributes    Atributos atuais do model (valores das colunas).
 * @property array        $original      Snapshot dos atributos originais (para dirty tracking).
 * @property array        $relations     Relações já carregadas em memória (cache local).
 * @property array        $fillable      Lista de campos permitidos para mass-assignment.
 * @property bool         $timestamps    Se true, gerencia created_at e updated_at automaticamente.
 * @property string       $createdAt     Nome da coluna de criação (padrão: 'created_at').
 * @property string       $updatedAt     Nome da coluna de atualização (padrão: 'updated_at').
 * @property bool         $suppressEvents Se true, suprime o disparo de eventos durante save().
 *
 * ── Propriedades estáticas herdadas de model ─────────────────────────────────
 * @property-static array $modelCache    Cache estático de models por ID, indexado por classe.
 * @property-static int   $cacheTTL      Tempo de vida do cache em segundos (padrão: 60).
 *
 * ── Métodos herdados de model ─────────────────────────────────────────────────
 * @method \MUCRM\engine\eloquent\builder new_base_query()      Retorna nova instância do Query builder para este model.
 * @method bool   get_incrementing()                           Retorna se a PK é auto-incremento.
 * @method string get_table()                                  Retorna o nome da tabela do model.
 * @method static \MUCRM\engine\eloquent\builder query()      Inicia uma nova query estática.
 * @method static bool is_debug()                              Retorna se o modo debug/estrito está ativo.
 * @method static \MUCRM\engine\eloquent\model|null find(mixed $value) Busca pelo ID com cache.
 *
 * ── Métodos herdados de has_attributes ────────────────────────────────────────
 * @method array  get_dirty()                                  Retorna atributos alterados desde o último sync.
 * @method void   sync_original()                              Sincroniza o snapshot de atributos originais.
 * @method void   fill_attributes(array $attributes)           Preenche atributos respeitando fillable/guarded.
 * @method mixed  cast_attribute(string $key, mixed $value)    Aplica cast de tipo ao valor do atributo.
 * @method static void boot_if_not_booted()                      Inicializa o model se ainda não foi inicializado.
 * @method mixed  fill(array $attributes)                     Preenche com mass-assignment e retorna $this.
 *
 * ── Métodos herdados de has_events ────────────────────────────────────────────
 * @method bool|null fire_event(string $event)                 Dispara um evento do model (criação, update, etc).
 */
trait interacts_with_database
{
    /**
     * Persiste o model no banco de dados.
     * Se já existe, executa UPDATE (apenas campos alterados).
     * Se é novo, executa INSERT.
     *
     * @return bool
     * @throws \Exception Se a primary key não for encontrada em update.
     */
    public function save()
    {
        $builder = $this->new_base_query();

        static::boot_if_not_booted();

        $now = date('Y-m-d\TH:i:s');

        if ($this->timestamps) {
            if ($this->exists) {
                $this->attributes[$this->updatedAt] = $now;
            } else {
                $this->attributes[$this->createdAt] = $now;
                $this->attributes[$this->updatedAt] = $now;
            }
        }

        if ($this->fire_event('saving') === false) {
            return false;
        }

        if ($this->exists) {

            if ($this->fire_event('updating') === false) {
                return false;
            }

            $dirty = $this->get_dirty();

            if (empty($dirty)) {
                return true;
            }

            $originalId = $this->original[$this->primaryKey]
                ?? $this->attributes[$this->primaryKey]
                ?? null;

            if (is_null($originalId)) {
                throw new \Exception("Primary key não encontrada.");
            }

            $result = $builder
                ->where($this->primaryKey, $originalId)
                ->update($this->attributes_for_database($dirty));

            if ($result) {
                $this->sync_original();
                $this->fire_event('updated');
            }

            $this->fire_event('saved');

        } else {

            if ($this->fire_event('creating') === false) {
                return false;
            }

            $result = $builder->insert($this->attributes_for_database($this->attributes));

            if ($result) {
                // Somente tenta obter o lastInsertId se o model usa auto-incremento.
                // Quando has_uuids está ativo, get_incrementing() retorna false,
                // e o UUID já foi atribuído pelo evento 'creating'.
                if ($this->get_incrementing()) {
                    $id = $this->db->lastInsertId();

                    if ($id) {
                        $this->attributes[$this->primaryKey] = $id;
                    }
                }

                $this->exists = true;
                $this->sync_original();

                $this->fire_event('created');
                $this->fire_event('saved');
            }
        }

        if (isset($this->attributes[$this->primaryKey])) {
            static::set_cache($this->attributes[$this->primaryKey], $this);
        }

        return $result ?? false;
    }

    /**
     * Atualiza os atributos do model e salva no banco.
     * Só funciona em models que já existem ($exists = true).
     *
     * @param array $attributes Novos valores (filtrados pelo $fillable).
     * @return bool
     * @throws \Exception Se o model não existir no banco.
     */
    public function update(array $attributes)
    {
        if (!$this->exists) {
            throw new \Exception("MUCRM Error: Não é possível atualizar um model que não existe no banco.");
        }

        $this->fill_attributes($attributes);

        return $this->save();
    }

    /**
     * Deleta a instância atual do modelo no banco de dados.
     *
     * @return bool
     * @throws \Exception Se a primary key não for encontrada.
     */
    public function delete()
    {
        static::boot_if_not_booted();

        if ($this->fire_event('deleting') === false) {
            return false;
        }

        $id = $this->{$this->primaryKey} ?? null;

        if (!$id) {
            throw new \Exception("Primary key não encontrada.");
        }

        $builder = $this->new_base_query();
        $result  = $builder->destroy($id);

        if ($result) {
            $this->exists = false;
            $this->fire_event('deleted');
        }

        static::forget_cache($id);

        $this->relations  = [];
        $this->attributes = [];
        $this->exists     = false;

        return $result;
    }

    /**
     * Recarrega os atributos atuais do modelo diretamente do banco de dados.
     *
     * @return static
     * @throws \Exception
     */
    public function refresh()
    {
        if (!$this->exists) {
            return $this;
        }

        $fresh = static::find($this->{$this->primaryKey});

        if (!$fresh) {
            $this->exists = false;

            throw new \Exception("Registro não existe mais no banco.");
        }

        $this->attributes = $fresh->attributes;
        $this->original   = $fresh->original;
        $this->relations  = [];

        return $this;
    }

    /**
     * Clona o modelo em uma nova instância não existente, removendo a chave primária.
     *
     * @return static
     */
    public function replicate()
    {
        $attributes = $this->attributes;
        unset($attributes[$this->primaryKey]);

        return new static($attributes);
    }

    /**
     * Chave do cache de memória para um ID. UUID em texto não diferencia maiúsculas
     * (o SQL Server devolve UNIQUEIDENTIFIER em maiúsculas): find('abc...') e o
     * mesmo registro lido do banco como 'ABC...' usam a mesma entrada do cache.
     */
    protected static function cache_key($id): string|int
    {
        if (\MUCRM\engine\support\str::is_uuid($id)) {
            return strtolower($id);
        }

        return is_int($id) ? $id : (string) $id;
    }

    /**
     * Define o modelo no cache de memória.
     *
     * @param mixed $id ID primário do modelo.
     * @param static $model Instância do modelo.
     */
    protected static function set_cache($id, $model): void
    {
        if (static::is_debug()) {
            return;
        }

        static::$modelCache[static::class][static::cache_key($id)] = [
            'data'       => clone $model,
            'expires_at' => time() + static::$cacheTTL,
        ];
    }

    /**
     * Obtém um modelo do cache de memória, se válido.
     *
     * @param mixed $id ID primário do modelo.
     * @return static|null
     */
    protected static function get_cache($id)
    {
        if (static::is_debug()) {
            return null;
        }

        $cache = static::$modelCache[static::class][static::cache_key($id)] ?? null;

        if (!$cache) {
            return null;
        }

        if ($cache['expires_at'] < time()) {
            unset(static::$modelCache[static::class][static::cache_key($id)]);

            return null;
        }

        return $cache['data'];
    }

    /**
     * Esvazia o cache de memória do find() (de todos os models). Útil num worker
     * de longa duração e entre testes.
     */
    public static function flush_model_cache(): void
    {
        static::$modelCache = [];
    }

    /**
     * Remove um modelo específico do cache de memória.
     *
     * @param mixed $id ID primário do modelo.
     */
    protected static function forget_cache($id): void
    {
        unset(static::$modelCache[static::class][static::cache_key($id)]);
    }

    /**
     * Salva o modelo no banco de dados suprimindo os eventos (saving, saved, etc).
     *
     * @return bool
     * @throws \Exception
     */
    public function save_quietly()
    {
        $this->suppressEvents = true;

        try {
            return $this->save();
        } finally {
            $this->suppressEvents = false;
        }
    }

}
