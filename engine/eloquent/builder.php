<?php

namespace MUCRM\engine\eloquent;

use MUCRM\engine\eloquent\concerns\{aggregates_results, applies_scopes, builds_queries, decorates_results, handles_volume, query_executor, sanitize_identifier};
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
 */
class builder
{
    use builds_queries;
    use decorates_results;
    use sanitize_identifier;
    use query_executor;
    use aggregates_results;
    use handles_volume;
    use applies_scopes;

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
     */
    protected array $selectBindings = [];

    /**
     * Junções
     * @var array
     */
    protected $joins = [];

    /**
     * Bindings dos JOINs (join_raw / left_join_raw). No SQL os JOINs ficam entre
     * o SELECT e o WHERE, então estes valores vão entre selectBindings e bindings.
     */
    protected array $joinBindings = [];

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
     * Condições HAVING: cada item tem 'sql' (com ? no lugar dos valores) e 'boolean' (AND/OR).
     */
    protected array $havings = [];

    /**
     * Bindings do HAVING. No SQL o HAVING vem depois do WHERE, então estes valores
     * vão depois dos bindings de WHERE.
     */
    protected array $havingBindings = [];

    /**
     * SELECT DISTINCT.
     */
    protected bool $distinct = false;

    /**
     * Limite de registros
     */
    protected ?int $limit = null;

    /**
     * Offset de registros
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
     */
    public bool $useLock = false;

    /**
     * Coluna de soft delete (ex.: 'deleted_at') quando o model usa soft_deletes.
     * null = a tabela não tem soft delete.
     */
    protected ?string $softDeleteColumn = null;

    /**
     * Quais registros a query enxerga: 'active' (só os não excluídos),
     * 'with' (todos) ou 'only' (só os excluídos).
     */
    protected string $softDeleteMode = 'active';

    /**
     * true durante force_delete(): destroy() faz DELETE mesmo com soft delete.
     */
    protected bool $forceDeleting = false;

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
        // PDO direto, proxy de uma conexão nomeada (sabe o próprio driver) ou o padrão.
        $driver = match (true) {
            $db instanceof PDO                    => $db->getAttribute(PDO::ATTR_DRIVER_NAME),
            method_exists($db, 'driver_name')     => $db->driver_name(),
            default                               => config('system.database.default'),
        };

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
        // Outra tabela (ex.: a pivô de um belongs_to_many) não tem a coluna de soft
        // delete nem as colunas dos escopos globais do model.
        if ($table !== $this->table) {
            $this->softDeleteColumn = null;
            $this->remove_global_scopes(null);
            $this->globalScopes = [];
        }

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
     * Obtém as condições HAVING registradas.
     * @return array<int, array{sql: string, boolean: string}>
     */
    public function get_havings(): array
    {
        return $this->havings;
    }

    /**
     * Indica se a query usa SELECT DISTINCT.
     */
    public function is_distinct(): bool
    {
        return $this->distinct;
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

        // Os escopos globais voltam: a relação limpa as condições, não o escopo da empresa.
        $this->apply_global_scopes();

        return $this;
    }

    /**
     * Liga o soft delete nesta query. Chamado pelo model que usa a trait soft_deletes;
     * a partir daqui SELECT, COUNT, UPDATE e DELETE ignoram os registros excluídos.
     */
    public function use_soft_deletes(string $column = 'deleted_at'): static
    {
        $this->softDeleteColumn = $column;

        return $this;
    }

    /**
     * Inclui os registros excluídos (soft delete) no resultado.
     *
     *   product::with_deleted()->where('name', 'Mesa')->get();
     */
    public function with_deleted(): static
    {
        $this->softDeleteMode = 'with';

        return $this;
    }

    /**
     * Retorna apenas os registros excluídos (soft delete): a "lixeira".
     *
     *   product::only_deleted()->order_by('deleted_at', 'DESC')->get();
     */
    public function only_deleted(): static
    {
        $this->softDeleteMode = 'only';

        return $this;
    }

    /**
     * Condição SQL do soft delete que entra no WHERE (sem bindings), ou '' quando
     * a query não usa soft delete ou pediu with_deleted().
     */
    public function soft_delete_condition(): string
    {
        if ($this->softDeleteColumn === null || $this->softDeleteMode === 'with') {
            return '';
        }

        // Qualificada com a tabela: continua certa quando a query tem JOIN.
        $column = $this->sanitize_identifier($this->table . '.' . $this->softDeleteColumn);

        return $this->softDeleteMode === 'only' ? "{$column} IS NOT NULL" : "{$column} IS NULL";
    }

    /**
     * Desfaz o soft delete dos registros da query (deleted_at volta a NULL).
     *
     *   product::only_deleted()->where('category_id', 3)->restore();
     */
    public function restore(): bool
    {
        $this->require_soft_deletes('restore');

        if ($this->softDeleteMode === 'active') {
            $this->softDeleteMode = 'with';
        }

        return $this->update([$this->softDeleteColumn => null]);
    }

    /**
     * Apaga de verdade (DELETE), mesmo em tabela com soft delete.
     *
     *   product::only_deleted()->where('deleted_at', '<', '2026-01-01')->force_delete();
     */
    public function force_delete($id = null): bool
    {
        $this->forceDeleting = true;

        try {
            return $this->destroy($id);
        } finally {
            $this->forceDeleting = false;
        }
    }

    /**
     * Indica se esta query está ligada ao soft delete.
     */
    public function uses_soft_deletes(): bool
    {
        return $this->softDeleteColumn !== null;
    }

    /**
     * Garante que o método só é usado em model com soft delete.
     */
    protected function require_soft_deletes(string $method): void
    {
        if ($this->softDeleteColumn === null) {
            throw new \LogicException("{$method}() exige um model com a trait soft_deletes ({$this->modelClass}).");
        }
    }

}
