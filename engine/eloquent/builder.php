<?php

namespace MUCRM\engine\eloquent;

use MUCRM\engine\eloquent\concerns\{builds_queries, decorates_results, query_executor, sanitize_identifier};
use MUCRM\engine\support\log;
use PDO;
use stdClass;

/**
 * Construtor de Consultas SQL (Query builder) do Eloquent.
 *
 * O builder é o motor por trás do ORM Engine. Ele fornece uma interface
 * fluente para construir consultas SQL complexas de forma segura e orientada a objetos.
 * Suporta junções (joins), carregamento antecipado (eager loading), paginação,
 * agregações e subqueries.
 *
 * @package App\mucrm\engine\eloquent
 */
class builder
{
    use builds_queries;
    use decorates_results;
    use sanitize_identifier;
    use query_executor;

    /**
     * Conexão com o banco de dados
     * @var mixed
     */
    protected $db;

    /**
     * Nome da tabela
     * @var string
     */
    protected $table;

    /**
     * Classe do model
     * @var string
     */
    protected $modelClass;

    /**
     * Colunas da query
     * @var array
     */
    protected $columns = ["*"];

    /**
     * Condições da query
     * @var array
     */
    protected $wheres = [];

    /**
     * Parâmetros da query
     * @var array
     */
    protected $bindings = [];

    /**
     * Bindings de expressões SELECT (select_raw) — precedem os wheres no PDO.
     * @var array
     */
    protected array $selectBindings = [];

    /**
     * Junções
     * @var array
     */
    protected $joins = [];

    /**
     * Ordenação
     * @var string
     */
    protected $order = "";

    /**
     * Agrupamento
     * @var string
     */
    protected $group = "";

    /**
     * Limite de registros
     * @var int|null
     */
    protected ?int $limit = null;

    /**
     * Offset de registros
     * @var int|null
     */
    protected ?int $offset = null;

    /**
     * Coluna primária
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * Relações a serem carregadas
     * @var array
     */
    protected $with = [];

    /**
     * Contagem de relações
     * @var array
     */
    protected $withCounts = [];

    /**
     * Lista de colunas permitidas para select
     * @var array
     */
    protected $allowedColumns = [];

    /**
     * Indica se a query deve aplicar lock pessimista (SELECT ... FOR UPDATE).
     * @var bool
     */
    public bool $useLock = false;

    /**
     * Gramática SQL
     * @var \MUCRM\engine\eloquent\query\grammar
     */
    protected $grammar;

    /**
     * Construtor do Query builder.
     *
     * Inicializa uma nova instância do construtor de consultas para uma tabela específica.
     *
     * @param PDO|mixed $db A instância de conexão com o banco de dados (PDO).
     * @param string $table O nome da tabela principal da query.
     * @param string $modelClass A classe do modelo que será instanciado ao hidratar os resultados.
     */
    public function __construct($db, string $table, string $modelClass = stdClass::class)
    {
        $this->db         = $db;
        $this->table      = $table;
        $this->modelClass = $modelClass;
        $this->grammar    = $this->resolve_grammar($db);
    }

    /**
     * Resolve a gramática SQL conforme o driver PDO ativo.
     */
    protected function resolve_grammar($db): \MUCRM\engine\eloquent\query\grammar
    {
        $driver = $db instanceof PDO
            ? $db->getAttribute(PDO::ATTR_DRIVER_NAME)
            : config('system.database.default');

        return match ($driver) {
            'mysql' => new \MUCRM\engine\eloquent\query\mysql_grammar(),
            'pgsql' => new \MUCRM\engine\eloquent\query\postgre_grammar(),
            'sqlsrv', 'dblib' => new \MUCRM\engine\eloquent\query\sql_server_grammar(),
            default => throw new \Exception("grammar não suportado para driver {$driver}"),
        };
    }

    /**
     * Define a tabela para o builder.
     * @param string $table
     * @return builder
     */
    public function table(string $table): builder
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Obtém o nome da tabela.
     * @return string
     */
    public function get_table(): string
    {
        return $this->table;
    }

    /**
     * Obtém uma nova instância do model.
     * @return model
     */
    public function get_model(): model
    {
        return new $this->modelClass();
    }

    /**
     * Obtém o FQCN (Fully Qualified Class Name) do model associado a este builder.
     *
     * @return string
     */
    public function get_model_class(): string
    {
        return $this->modelClass;
    }

    /**
     * Obtém os JOINs registrados.
     * @return array
     */
    public function get_joins(): array
    {
        return $this->joins;
    }

    /**
     * Obtém a cláusula GROUP BY registrada.
     * @return string
     */
    public function get_group(): string
    {
        return $this->group;
    }

    /**
     * Obtém a cláusula ORDER BY registrada.
     * @return string
     */
    public function get_order(): string
    {
        return $this->order;
    }

    /**
     * Obtém as condições WHERE registradas.
     * @return array
     */
    public function get_wheres(): array
    {
        return $this->wheres;
    }

    /**
     * Obtém as colunas registradas para o SELECT.
     * @return array
     */
    public function get_columns(): array
    {
        return $this->columns;
    }

    /**
     * Obtém o limite de registros (LIMIT).
     * @return int|null
     */
    public function get_limit(): ?int
    {
        return $this->limit;
    }

    /**
     * Obtém o deslocamento de registros (OFFSET).
     * @return int|null
     */
    public function get_offset(): ?int
    {
        return $this->offset;
    }

    /**
     * Clona a instância atual do Query builder.
     * Útil para manter as condições (WHEREs) de uma query e executá-la
     * para contagens ou paginações sem afetar a query original.
     *
     * @return builder Nova instância do builder clonada.
     */
    public function clone_query(): builder
    {
        return clone $this;
    }

    /**
     * Aplica um lock pessimista na query (SELECT ... FOR UPDATE / WITH UPDLOCK).
     *
     * Deve ser utilizado dentro de uma transação (DB::transaction) para garantir
     * que o registro fique bloqueado até o COMMIT ou ROLLBACK.
     *
     * Exemplo:
     *   DB::transaction(function () {
     *       $order = donation::where('id', $id)->lock_for_update()->first();
     *       $order->update(['status' => 'approved']);
     *   });
     *
     * @return static
     */
    public function lock_for_update(): static
    {
        if (!$this->db->inTransaction()) {
            log::warning(
                'lockForUpdate() chamado fora de uma transação. O lock não terá efeito.'
            );
        }

        $this->useLock = true;

        return $this;
    }

    /**
     * Reseta as condições e bindings de WHERE da query para execuções isoladas (Eager Loading).
     *
     * @return $this
     */
    public function reset_wheres(): self
    {
        $this->wheres         = [];
        $this->bindings       = [];
        $this->selectBindings = [];

        return $this;
    }

}
