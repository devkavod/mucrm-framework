<?php

namespace MUCRM\engine\eloquent;

use JsonSerializable;
use MUCRM\engine\eloquent\concerns\{has_attributes, has_events, has_relationships, interacts_with_database};
use MUCRM\engine\eloquent\relations\relation;

/**
 * Abstract model (Active Record).
 *
 * Classe base para todos os modelos do Eloquent no Engine.
 * Agrupa traits de atributos, relacionamentos e interação com banco de dados.
 *
 * @package App\mucrm\engine\eloquent
 */
abstract class model implements JsonSerializable
{
    use has_attributes;
    use has_relationships;
    use interacts_with_database;
    use has_events;

    /**
     * Define se o modo estrito global está ativado.
     * @var bool
     */
    protected static bool $globalStrictMode = false;

    /**
     * Define se o lazy loading está desativado globalmente.
     * @var bool
     */
    protected static bool $globalPreventLazyLoading = false;

    /**
     * Tempo de vida do cache em segundos.
     * @var int
     */
    protected static int $cacheTTL = 60;

    /**
     * Indica se os eventos do modelo devem ser suprimidos durante as operações.
     * @var bool
     */
    protected bool $suppressEvents = false;

    /**
     * Indica se o lazy loading está desativado para esta instância.
     * @var bool
     */
    protected bool $preventLazyLoading = false;

    /**
     * Indica se o model foi hidratado em uma consulta com mais de um resultado.
     * O bloqueio global de lazy loading (modo debug) só vale para esses models,
     * que são os que geram N+1 dentro de loops.
     * @var bool
     */
    protected bool $batchHydrated = false;

    /**
     * Indica se a verificação estrita de atributos está ativada.
     * @var bool
     */
    protected bool $strictAttributes = false;

    /**
     * Cache estático de modelos em memória.
     * @var array
     */
    protected static array $modelCache = [];

    /**
     * Indica se o modelo deve gerenciar automaticamente os timestamps (created_at e updated_at).
     * @var bool
     */
    protected bool $timestamps = true;

    /**
     * Nome da coluna de data de criação.
     * @var string
     */
    protected string $createdAt = 'created_at';

    /**
     * Nome da coluna de data de atualização.
     * @var string
     */
    protected string $updatedAt = 'updated_at';

    /**
     * Profundidade atual de serialização JSON.
     * @var int
     */
    protected int $serializationDepth = 0;

    /**
     * Profundidade máxima de serialização (to_array/JSON) das relações aninhadas.
     * Ciclos (A → B → A) já são interrompidos pelo controle de visitados; este
     * limite é só uma salvaguarda. (Era 3, mas não chegava a ser aplicado às
     * relações por um bug — 10 preserva o que já era serializado.)
     * @var int
     */
    protected int $maxDepth = 10;

    /**
     * Callbacks de eventos registrados para os modelos.
     * @var array
     */
    protected static array $events = [];

    /**
     * Lista de classes de modelos que já foram inicializadas (booted).
     * @var array
     */
    protected static array $bootedModels = [];

    /**
     * Atributos que não são atribuíveis em massa (mass assignment). O '*' bloqueia tudo por padrão.
     * @var array
     */
    protected array $guarded = ['*'];

    /**
     * Indica se o modo estrito local está ativado para fillables.
     * @var bool
     */
    protected bool $strict = false;

    /**
     * Atributos atuais do model.
     * @var array
     */
    protected array $attributes = [];

    /**
     * Relações já carregadas (cache em memória).
     * @var array
     */
    protected array $relations = [];

    /**
     * Snapshot dos atributos originais (para dirty tracking).
     * @var array
     */
    protected array $original = [];

    /**
     * Nome da tabela no banco de dados.
     * @var string
     */
    protected string $table;

    /**
     * O nome da coluna da chave primária.
     * @var string
     */
    protected string $primaryKey = 'id';

    /**
     * Instância da conexão com o banco de dados.
     * @var mixed
     */
    protected $db;

    /**
     * Indica se o model já existe no banco de dados.
     * @var bool
     */
    public bool $exists = false;

    /**
     * Lista de campos que podem ser preenchidos via mass-assignment.
     * @var array
     */
    protected $fillable = [];

    /**
     * Mapa de conversão de tipos para atributos (ex: ['active' => 'boolean']).
     * @var array
     */
    protected $casts = [];

    /**
     * Campos ocultos na serialização (toArray/JSON).
     * @var array
     */
    protected $hidden = [];

    /**
     * Construtor do model.
     *
     * @param array $attributes Atributos.
     * @param bool $exists Existência.
     */
    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->db     = container::get('db');
        $this->exists = $exists;

        if ($exists) {
            // Se vem do banco, carrega tudo direto e aplica apenas o Cast
            foreach ($attributes as $key => $value) {
                $castedValue            = $this->cast_attribute($key, $value);
                $this->attributes[$key] = $castedValue;
                $this->original[$key]   = $castedValue;
            }
        } else {
            if (empty($this->fillable) && $this->strict) {
                throw new \Exception("Fillable não definido no model.");
            }

            $this->fill_attributes($attributes);
        }
    }

    /**
     * Ativa ou desativa o modo estrito global (atributos e lazy loading).
     *
     * @param bool $enabled
     * @return void
     */
    public static function strict_mode(bool $enabled = true): void
    {
        static::$globalStrictMode         = $enabled;
        static::$globalPreventLazyLoading = $enabled;
    }

    /**
     * Cria e retorna uma nova instância base do Query builder configurada para este modelo.
     *
     * @return builder
     */
    protected function new_base_query(): builder
    {
        return (new builder($this->db, $this->get_table(), static::class))
            ->set_primary_key($this->primaryKey);
    }

    /**
     * Obtém a tabela.
     *
     * @return string
     */
    public function get_table()
    {
        if (!isset($this->table)) {
            $class = basename(str_replace('\\', '/', get_class($this)));

            return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $class)) . 's';
        }

        return $this->table;
    }

    /**
     * Obtém o nome da coluna da chave primária.
     * @return string
     */
    public function get_primary_key()
    {
        return $this->primaryKey;
    }

    /**
     * Alias para getPrimaryKey(). Retorna o nome da coluna da chave primária.
     * Compatível com traits como has_uuids.
     *
     * @return string
     */
    public function get_key_name(): string
    {
        return $this->primaryKey;
    }

    /**
     * Retorna se a chave primária usa auto-incremento.
     * Pode ser sobrescrito por traits como has_uuids.
     *
     * @return bool
     */
    public function get_incrementing(): bool
    {
        return true;
    }

    /**
     * Retorna o tipo da chave primária.
     * Pode ser sobrescrito por traits como has_uuids.
     *
     * @return string
     */
    public function get_key_type(): string
    {
        return 'int';
    }

    /**
     * Encaminha chamadas de métodos estáticos para o Query builder.
     *
     * @param string $method Nome do método (where, find, etc).
     * @param array $parameters Argumentos passados.
     * @return mixed Instância do builder ou resultado da query.
     */
    public static function __callStatic(string $method, array $parameters)
    {
        return (new static())->new_query()->$method(...$parameters);
    }

    /**
     * Verifica dinamicamente se um atributo existe no model.
     *
     * @param string $key Nome do atributo.
     * @return bool
     */
    public function __isset(string $key): bool
    {
        if (isset($this->attributes[$key])) {
            return true;
        }

        // Relação já carregada: isset/empty refletem o valor real (null = não existe).
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key] !== null;
        }

        // Relação ainda não carregada: carrega (mesmas regras do acesso por propriedade).
        // Se o lazy loading estiver bloqueado, isset()/?? apenas retornam false (sem exceção).
        if ($this->is_relation_method($key)) {
            if ($this->lazy_loading_blocked($key)) {
                return false;
            }

            return $this->__get($key) !== null;
        }

        return false;
    }

    /**
     * Regra da trava contra N+1:
     *  - $preventLazyLoading no model: bloqueia sempre (opção explícita do model);
     *  - modo debug (global): bloqueia só models vindos de consultas com vários
     *    resultados. Model único (find, first, auth(), load) carrega livremente.
     * Relações listadas em $allowLazy nunca são bloqueadas.
     */
    protected function lazy_loading_blocked(string $key): bool
    {
        $blocked = $this->preventLazyLoading
            || (static::$globalPreventLazyLoading && $this->batchHydrated);

        return $blocked && !in_array($key, $this->allowLazy ?? [], true);
    }

    /**
     * true se $key é um método público, sem parâmetros obrigatórios, declarado no
     * model concreto (não na base da Engine) e que retorna uma relação.
     */
    protected function is_relation_method(string $key): bool
    {
        if (!method_exists($this, $key)) {
            return false;
        }

        $method = new \ReflectionMethod($this, $key);

        if (
            !$method->isPublic()
            || $method->isStatic()
            || $method->getNumberOfRequiredParameters() > 0
            || $method->getDeclaringClass()->getName() === self::class
            || !$method->getDeclaringClass()->isSubclassOf(self::class)
        ) {
            return false;
        }

        // Métodos dos traits da Engine (load, to_array, save...) não são relações.
        $file = str_replace('\\', '/', (string) $method->getFileName());

        // Pasta deste arquivo (engine/eloquent), em app/engine ou em vendor/.
        if (str_starts_with($file, str_replace('\\', '/', __DIR__) . '/')) {
            return false;
        }

        return $this->$key() instanceof relation;
    }

    /**
     * Atualiza o modelo no banco de dados suprimindo os eventos.
     *
     * @param array $attributes Atributos a serem atualizados.
     * @return static
     */
    public function update_quietly(array $attributes)
    {
        $this->fill($attributes)->save_quietly();

        return $this;
    }

    /**
     * Verifica se um atributo é permito para mass-assignment (fillable).
     *
     * @param string $key Nome do atributo.
     * @return bool
     */
    public function is_fillable(string $key): bool
    {
        return in_array($key, $this->fillable);
    }

    /**
     * Verifica se um atributo é protegido contra mass-assignment (guarded).
     *
     * @param string $key Nome do atributo.
     * @return bool
     */
    public function is_guarded(string $key): bool
    {
        return in_array('*', $this->guarded) || in_array($key, $this->guarded);
    }

    /**
     * Obtém um atributo do modelo.
     *
     * @param string $key Nome do atributo.
     * @return mixed
     * @throws \Exception
     */
    public function get_attribute(string $key)
    {
        return $this->__get($key);
    }

    /**
     * Gera o nome da tabela pivô juntando os nomes dos dois models em ordem alfabética.
     * Ex: Character + Quest = character_quest
     *
     * @param string $related Classe do model relacionado.
     * @return string
     */
    protected function joining_table(string $related): string
    {
        $baseShort    = basename(str_replace('\\', '/', get_class($this)));
        $relatedShort = basename(str_replace('\\', '/', $related));

        $models = [
            strtolower($baseShort),
            strtolower($relatedShort),
        ];

        sort($models);

        return implode('_', $models);
    }

    /**
     * Cria uma nova instância do builder para este model.
     *
     * @return builder
     */
    public function new_query(): builder
    {
        return $this->new_base_query();
    }

    /**
     * Gera a foreign key convencional a partir do nome da classe.
     * Ex: PostCategory → post_category_id
     *
     * @return string
     */
    public function get_foreign_key(): string
    {
        $className = basename(str_replace('\\', '/', get_class($this)));

        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $className)) . '_id';
    }

    /**
     * Obtém o valor de um atributo dinamicamente.
     *
     * @param string $key Nome do atributo/coluna.
     * @return mixed|null
     */
    public function __get(string $key)
    {
        // Se já foi carregado no cache da memória, retorna direto sem consultar o banco
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }

        // Se existe o método com o nome da relação
        if (method_exists($this, $key)) {
            $relation = $this->$key();

            if ($relation instanceof relation) {
                // Trava contra N+1 (ver lazy_loading_blocked()).
                if ($this->lazy_loading_blocked($key)) {
                    throw new \Exception(
                        "Lazy loading bloqueado para [{$key}] em " . static::class . " (model carregado em lista: N+1). "
                        . "Use with('{$key}') na consulta ou ->load('{$key}') na collection."
                    );
                }

                // Se o Lazy Loading geral estiver desligado OU se a relação estiver no guardedRelations (liberada),
                // ela faz a query mágica aqui e salva em cache
                return $this->relations[$key] = $relation->get();
            }
        }

        // Se não for relação, busca nos campos normais da tabela
        return $this->attributes[$key] ?? null;
    }

    /**
     * Define um atributo dinamicamente.
     * Bloqueia alteração da primary key em models existentes.
     *
     * @param string $key Nome do atributo.
     * @param mixed $value Valor a ser definido.
     * @return void
     */
    public function __set(string $key, $value)
    {
        if ($this->exists && $key === $this->primaryKey) {
            return;
        }

        if ($this->is_runtime_attribute($key)) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);

            return;
        }

        // fillable explícito: sempre respeitado (não acoplado a debug)
        if (!empty($this->fillable) && !in_array($key, $this->fillable, true)) {
            throw new \Exception("Atributo [$key] não permitido.");
        }

        // guarded específico (sem '*'): sempre bloqueia essas chaves no __set
        if (empty($this->fillable) && !empty($this->guarded) && !in_array('*', $this->guarded, true)) {
            if (in_array($key, $this->guarded, true)) {
                throw new \Exception("Atributo [$key] protegido.");
            }
        }

        // guarded=['*'] + fillable vazio: permite atribuição individual intencional
        // (mass-assignment continua bloqueado em fill/create)

        $this->attributes[$key] = $this->cast_attribute($key, $value);
    }

    /**
     * Encontra um registro pelo ID ou lança uma exceção se não existir.
     *
     * @param mixed $value Valor da primary key.
     * @return static
     * @throws \Exception
     */
    public static function find_or_fail($value)
    {
        return static::query()->find_or_fail($value);
    }

    /**
     * Busca um registro pelo ID. Retorna null se não encontrar.
     *
     * @param mixed $value Valor da primary key.
     * @return static|null
     */
    public static function find($value): ?model
    {
        $class = static::class;

        // Verifica cache
        $cached = static::get_cache($value);

        if ($cached) {
            return $cached;
        }

        $model = static::query()->find($value);

        if ($model) {
            static::set_cache($value, $model);
        }

        return $model;
    }

    /**
     * Retorna se o modelo existe atualmente no banco de dados.
     *
     * @return bool
     */
    public function exists_in_database(): bool
    {
        return $this->exists;
    }

    /**
     * Instancia um novo model sem persisti-lo no banco de dados.
     *
     * @param array $attributes Dados do model.
     * @return static
     */
    public static function make(array $attributes = [])
    {
        return new static($attributes);
    }

    /**
     * Cria uma nova instância, preenche os atributos e salva no banco.
     *
     * @param array $attributes Dados do novo registro.
     * @return static
     * @throws \Exception
     */
    public static function create(array $attributes)
    {
        $instance = new static($attributes);

        if (!$instance->save()) {
            throw new \Exception("Falha ao criar registro.");
        }

        return $instance;
    }

    /**
     * Preenche o modelo com um array de atributos respeitando o mass-assignment.
     *
     * @param array $attributes Atributos.
     * @return static
     */
    public function fill(array $attributes)
    {
        $this->fill_attributes($attributes);

        return $this;
    }

    /**
     * Preenche o modelo com um array de atributos ignorando o mass-assignment.
     *
     * @param array $attributes Atributos.
     * @return static
     */
    public function force_fill(array $attributes)
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }

        return $this;
    }

    /**
     * Libera a relação com contagem ou com join
     * @param string $key
     * @return bool
     */
    protected function is_runtime_attribute(string $key): bool
    {
        return str_ends_with($key, '_count')
            || str_contains($key, '.')
            || str_contains($key, '__');
    }

    /**
     * Converte o modelo e suas relações para um array.
     * Previne recursão infinita usando a profundidade (depth) e array de visitados.
     *
     * @param int $depth Profundidade atual da conversão.
     * @param array $visited Histórico de hashes já visitados.
     * @return array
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
     * Inicia uma nova query estática do builder.
     *
     * @return builder
     */
    public static function query(): builder
    {
        return (new static())->new_query();
    }

    /**
     * Serializa o model para ser utilizado nativamente pelo json_encode.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_array();
    }

    /**
     * Converte o model ou suas coleções em uma string JSON.
     *
     * @param int $options Opções da função nativa json_encode.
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

    /**
     * Verifica se a aplicação está rodando em modo debug/estrito.
     *
     * @return bool
     */
    protected static function is_debug(): bool
    {
        return static::$globalStrictMode;
    }

    /**
     * Carrega e aplica as configurações globais com base nas variáveis de ambiente.
     *
     * @return void
     */
    public static function boot_config(): void
    {
        $debug = (bool) config("system.debug");

        // Strict de fill() em debug (descoberta precoce); lazy load prevent também
        static::$globalStrictMode         = $debug;
        static::$globalPreventLazyLoading = $debug;
    }
}
