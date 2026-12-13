<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use Generator;
use InvalidArgumentException;
use MUCRM\engine\eloquent\model;

/**
 * Trait handles_volume
 *
 * Trabalho com muitas linhas e gravação que pode repetir sem duplicar:
 *
 *   // Percorre a tabela pela PK (WHERE id > último), sem OFFSET: a página
 *   // 1000 custa o mesmo que a primeira e a memória não cresce.
 *   invoice::where('status', 'open')->chunk_by_id(1000, function ($invoices) { ... });
 *   foreach (invoice::query()->lazy_by_id() as $invoice) { ... }
 *
 *   // Várias linhas num comando só, quebrado pelo limite de parâmetros do banco.
 *   customer::insert([['name' => 'Acme'], ['name' => 'Beta']]);
 *
 *   // Importação que pode rodar de novo: atualiza quem já existe pela chave.
 *   product::upsert($linhas, ['sku'], ['name', 'price']);
 *
 *   customer::first_or_create(['document' => '12345678000199'], ['name' => 'Acme']);
 *   customer::update_or_create(['document' => '12345678000199'], ['name' => 'Acme Ltda']);
 *
 * insert() e upsert() são do builder: não disparam eventos do model nem
 * aplicam casts. O upsert() de um model com timestamps preenche created_at e
 * updated_at. first_or_create() e update_or_create() passam pelo model (eventos,
 * fillable, timestamps, UUID).
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 */
trait handles_volume
{
    // ─── Percorrer pela chave ───────────────────────────────────────────────

    /**
     * Entrega os registros em blocos de $count, andando pela coluna (a PK por
     * padrão) em ordem crescente: WHERE id > último ORDER BY id. Não usa OFFSET.
     *
     * O callback recebe a collection do bloco e o número da página. Devolver
     * false para no meio. Pode alterar ou apagar os registros do bloco: a
     * próxima página continua depois do último id visto.
     *
     *   invoice::where('status', 'open')->chunk_by_id(500, function ($invoices, $page) {
     *       foreach ($invoices as $invoice) { ... }
     *   });
     *
     * @param int         $count  Registros por bloco.
     * @param string|null $column Coluna única e crescente (padrão: a PK).
     * @param string|null $alias  Nome da coluna no resultado, quando difere (padrão: o nome sem a tabela).
     * @return bool false quando o callback parou antes do fim.
     */
    public function chunk_by_id(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        $pages = $this->pages_by_id($count, $column, $alias);

        foreach ($pages as $page => $results) {
            if ($callback($results, $page) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Generator que devolve um registro por vez, buscando blocos de $count pela
     * PK. A memória fica no tamanho de um bloco, mesmo com milhões de linhas.
     *
     *   foreach (invoice::where_year('issued_at', 2026)->lazy_by_id(2000) as $invoice) {
     *       $csv->write($invoice->number, $invoice->total);
     *   }
     *
     * @return Generator<int, model|\stdClass>
     */
    public function lazy_by_id(int $count = 1000, ?string $column = null, ?string $alias = null): Generator
    {
        $pages = $this->pages_by_id($count, $column, $alias);

        return (static function () use ($pages): Generator {
            foreach ($pages as $results) {
                foreach ($results as $item) {
                    yield $item;
                }
            }
        })();
    }

    /**
     * Prepara a consulta agora (o estado do builder é copiado já) e devolve o
     * generator das páginas, numeradas a partir de 1.
     */
    protected function pages_by_id(int $count, ?string $column, ?string $alias): Generator
    {
        if ($count < 1) {
            throw new InvalidArgumentException('O tamanho do bloco precisa ser maior que zero.');
        }

        // Com JOIN a PK vai qualificada, senão fica ambígua.
        $column ??= empty($this->joins) ? $this->primaryKey : $this->table . '.' . $this->primaryKey;
        $parts    = explode('.', $column);
        $alias  ??= end($parts);

        $base         = $this->clone_query();
        $base->order  = '';
        $base->limit  = null;
        $base->offset = null;
        $base->nest_existing_wheres();

        $this->reset_builder();

        return (static function () use ($base, $count, $column, $alias): Generator {
            $last = null;
            $page = 1;

            do {
                $query = clone $base;

                if ($last !== null) {
                    $query->where($column, '>', $last);
                }

                $results = $query->order_by($column, 'ASC')->limit($count)->get();
                $found   = count($results->get_items());

                if ($found === 0) {
                    return;
                }

                $lastItem = $results->last();
                $last     = is_object($lastItem) ? ($lastItem->{$alias} ?? null) : null;

                if ($last === null) {
                    throw new \RuntimeException("chunk_by_id/lazy_by_id: a coluna [{$alias}] não veio no resultado (inclua-a no select()).");
                }

                yield $page => $results;

                $page++;
            } while ($found === $count);
        })();
    }

    /**
     * Põe as condições atuais entre parênteses, para que uma condição nova com
     * AND não se misture com um OR delas: (a OR b) AND id > ?.
     */
    protected function nest_existing_wheres(): void
    {
        // Os escopos globais continuam fora (e antes): só as condições da consulta
        // vão para dentro dos parênteses.
        [$scopeWheres, $scopeBindings, $userWheres, $userBindings] = $this->split_scope_wheres();

        if ($userWheres === []) {
            return;
        }

        $inner         = new static($this->db, $this->table, $this->modelClass);
        $inner->wheres = $userWheres;

        $this->wheres   = array_merge($scopeWheres, [['type' => 'nested', 'query' => $inner, 'not' => false, 'boolean' => 'AND']]);
        $this->bindings = array_merge($scopeBindings, $userBindings);
    }

    // ─── Gravação em lote ───────────────────────────────────────────────────

    /**
     * INSERT de várias linhas. Chamado por insert() quando recebe uma lista.
     * Cada comando leva até 1000 linhas e cabe no limite de parâmetros do banco
     * (2100 no SQL Server). Com mais de um comando, tudo roda numa transação:
     * ou grava tudo ou nada.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function insert_many(array $rows): bool
    {
        [$columns, $rows] = $this->bulk_rows($rows);

        $table   = $this->sanitize_identifier($this->table);
        $wrapped = array_map(fn (string $column) => $this->sanitize_identifier($column), $columns);

        $this->write_in_chunks($rows, $columns, fn (int $count) => $this->grammar->compile_insert_many($table, $wrapped, $count), 'insert');

        $this->reset_builder();

        return true;
    }

    /**
     * Grava as linhas; as que já existem (pela chave única) são atualizadas.
     *
     *   product::upsert(
     *       [['sku' => 'CAD-01', 'name' => 'Cadeira', 'price' => '350.00'],
     *        ['sku' => 'MES-02', 'name' => 'Mesa',    'price' => '900.00']],
     *       ['sku'],              // chave única
     *       ['name', 'price']     // colunas atualizadas quando o sku já existe
     *   );
     *
     * - MySQL: ON DUPLICATE KEY UPDATE (usa o índice único da tabela);
     *   PostgreSQL: ON CONFLICT (sku); SQL Server: MERGE com HOLDLOCK.
     * - A chave precisa ter índice único (ou ser a PK) no banco.
     * - $update null atualiza todas as colunas menos a chave; [] só insere as novas.
     * - Linhas repetidas na lista (mesma chave) viram uma só: vale a última.
     * - Model com timestamps: created_at/updated_at são preenchidos e o
     *   updated_at entra na atualização.
     *
     * @param array<string, mixed>|list<array<string, mixed>> $rows
     * @param string|list<string>                             $uniqueBy
     * @param list<string>|null                               $update
     * @return int Linhas afetadas segundo o banco (o MySQL conta 2 por atualização).
     */
    public function upsert(array $rows, array|string $uniqueBy, ?array $update = null): int
    {
        if ($rows === []) {
            return 0;
        }

        if (!array_is_list($rows)) {
            $rows = [$rows];
        }

        $uniqueBy = array_values((array) $uniqueBy);

        if ($uniqueBy === []) {
            throw new InvalidArgumentException('upsert() precisa da coluna (ou colunas) da chave única.');
        }

        $timestamps = $this->model_timestamp_columns();

        if ($timestamps !== null) {
            [$createdAt, $updatedAt] = $timestamps;
            $now                     = date('Y-m-d\TH:i:s');

            foreach ($rows as $index => $row) {
                if (is_array($row)) {
                    $rows[$index] = $row + [$createdAt => $now, $updatedAt => $now];
                }
            }
        }

        [$columns, $rows] = $this->bulk_rows($rows);

        foreach ($uniqueBy as $column) {
            if (!in_array($column, $columns, true)) {
                throw new InvalidArgumentException("upsert(): a chave [{$column}] precisa estar em todas as linhas.");
            }
        }

        if ($update === null) {
            $update = array_values(array_diff($columns, $uniqueBy, $timestamps !== null ? [$timestamps[0]] : []));
        } elseif ($timestamps !== null && $update !== [] && !in_array($timestamps[1], $update, true)) {
            $update[] = $timestamps[1];
        }

        foreach ($update as $column) {
            if (!is_string($column) || !in_array($column, $columns, true)) {
                throw new InvalidArgumentException('upsert(): a coluna a atualizar [' . (is_string($column) ? $column : gettype($column)) . '] precisa estar nas linhas.');
            }
        }

        // Mesma chave duas vezes na lista: fica a última (o PostgreSQL e o MERGE
        // do SQL Server recusam atualizar a mesma linha duas vezes num comando).
        $unique = [];

        foreach ($rows as $row) {
            $key = json_encode(array_map(static fn (string $column) => $row[$column], $uniqueBy));

            $unique[$key] = $row;
        }

        $table   = $this->sanitize_identifier($this->table);
        $wrap    = fn (array $list) => array_map(fn (string $column) => $this->sanitize_identifier($column), $list);
        $wrapped = $wrap($columns);
        $keys    = $wrap($uniqueBy);
        $updates = $wrap($update);

        $affected = $this->write_in_chunks(
            array_values($unique),
            $columns,
            fn (int $count) => $this->grammar->compile_upsert($table, $wrapped, $count, $keys, $updates),
            'upsert'
        );

        $this->reset_builder();

        return $affected;
    }

    /**
     * Valida as linhas de um lote e devolve [colunas, linhas normalizadas].
     * Todas as linhas precisam ter as mesmas colunas (em qualquer ordem).
     *
     * @return array{0: list<string>, 1: list<array<string, mixed>>}
     */
    protected function bulk_rows(array $rows): array
    {
        $rows  = array_values($rows);
        $first = $rows[0] ?? null;

        if (!is_array($first) || $first === [] || array_is_list($first)) {
            throw new InvalidArgumentException('Cada linha do lote precisa ser um array coluna => valor.');
        }

        $columns = array_keys($first);
        $sorted  = $columns;
        sort($sorted);

        $normalized = [];

        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException("A linha {$index} do lote não é um array.");
            }

            $keys = array_keys($row);
            sort($keys);

            if ($keys !== $sorted) {
                throw new InvalidArgumentException("A linha {$index} do lote tem colunas diferentes da primeira (" . implode(', ', $columns) . ').');
            }

            $values = [];

            foreach ($columns as $column) {
                $values[$column] = $this->normalize_write_value($row[$column], $column);
            }

            $normalized[] = $values;
        }

        return [$columns, $normalized];
    }

    /**
     * Executa o comando em blocos que respeitam o limite de linhas e de
     * parâmetros do banco. Mais de um bloco roda numa transação própria
     * (ou na transação que já estiver aberta).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $columns
     * @param Closure(int): string        $compile SQL para um bloco com N linhas.
     */
    protected function write_in_chunks(array $rows, array $columns, Closure $compile, string $method): int
    {
        $perChunk = max(1, min(
            $this->grammar->max_insert_rows(),
            intdiv($this->grammar->max_insert_parameters(), max(1, count($columns)))
        ));

        $chunks      = array_chunk($rows, $perChunk);
        $ownsTx      = count($chunks) > 1 && !$this->db->inTransaction();
        $asText      = $this->grammar->binds_bulk_values_as_text();
        $affected    = 0;
        $statementSql = '';

        if ($ownsTx) {
            $this->db->beginTransaction();
        }

        try {
            foreach ($chunks as $chunk) {
                $statementSql = $compile(count($chunk));
                $values       = [];

                foreach ($chunk as $row) {
                    foreach ($columns as $column) {
                        $values[] = $row[$column];
                    }
                }

                $stmt = $this->db->prepare($statementSql);

                if ($asText) {
                    $this->bind_values_as_text($stmt, $values);
                } else {
                    $this->bind_values($stmt, $values);
                }

                $stmt->execute();

                $affected += $stmt->rowCount();
            }

            if ($ownsTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }

            \MUCRM\engine\support\log::error("builder@{$method} falhou", [
                'sql'     => strlen($statementSql) > 2000 ? substr($statementSql, 0, 2000) . '...' : $statementSql,
                'table'   => $this->table,
                'rows'    => count($rows),
                'message' => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }

        return $affected;
    }

    /**
     * Todos os valores como texto (null continua null). Ver
     * grammar::binds_bulk_values_as_text().
     */
    protected function bind_values_as_text(\PDOStatement $stmt, array $values): void
    {
        foreach (array_values($values) as $index => $value) {
            if ($value === null) {
                $stmt->bindValue($index + 1, null, \PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($index + 1, is_bool($value) ? ($value ? '1' : '0') : (string) $value, \PDO::PARAM_STR);
            }
        }
    }

    /**
     * Valor gravável: data vira texto ISO (como o save() do model), enum vira o
     * valor, objeto com __toString vira texto. Array e objeto comum são recusados
     * (o builder não aplica casts: use json_encode).
     */
    protected function normalize_write_value(mixed $value, string $column): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d\TH:i:s'),
            $value instanceof \BackedEnum        => $value->value,
            $value instanceof \Stringable        => (string) $value,
            is_array($value), is_object($value)  => throw new InvalidArgumentException("Valor da coluna [{$column}] precisa ser escalar (use json_encode para JSON)."),
            default                              => $value,
        };
    }

    /**
     * [created_at, updated_at] do model desta query, ou null (sem model ou sem timestamps).
     */
    protected function model_timestamp_columns(): ?array
    {
        if (!is_subclass_of($this->modelClass, model::class)) {
            return null;
        }

        // exists = true não passa pelo fill (nem pela checagem de fillable).
        return (new $this->modelClass([], true))->timestamp_columns();
    }

    // ─── Buscar ou criar ────────────────────────────────────────────────────

    /**
     * Primeiro registro com estes atributos, ou um novo (ainda não salvo).
     *
     *   $customer = customer::first_or_new(['document' => $doc], ['name' => $name]);
     *
     * @return model|\stdClass
     */
    public function first_or_new(array $attributes, array $values = []): mixed
    {
        $found = $this->query_for_attributes($attributes)->first();

        $this->reset_builder();

        if ($found !== null) {
            return $found;
        }

        $data = array_merge($attributes, $values);

        return is_subclass_of($this->modelClass, model::class) ? new $this->modelClass($data) : (object) $data;
    }

    /**
     * Primeiro registro com estes atributos; se não existe, cria com
     * atributos + $values.
     *
     *   $customer = customer::first_or_create(['document' => '12345678000199'], ['name' => 'Acme']);
     *
     * Se outra requisição criar o mesmo registro entre a busca e o INSERT e a
     * coluna tiver índice único, o erro de chave duplicada é tratado: a busca
     * roda de novo e devolve o registro que já existe.
     *
     * @return model|\stdClass
     */
    public function first_or_create(array $attributes, array $values = []): mixed
    {
        $found = $this->query_for_attributes($attributes)->first();

        if ($found !== null) {
            $this->reset_builder();

            return $found;
        }

        try {
            $created = $this->create_from_attributes(array_merge($attributes, $values));
        } catch (\Throwable $e) {
            if (!$this->is_unique_violation($e)) {
                $this->reset_builder();

                throw $e;
            }

            $found = $this->query_for_attributes($attributes)->first();

            $this->reset_builder();

            if ($found !== null) {
                return $found;
            }

            throw $e;
        }

        $result = $created ?? $this->find_inserted_row(array_merge($attributes, $values));

        $this->reset_builder();

        return $result;
    }

    /**
     * Linha recém-gravada numa tabela sem model. Busca numa query nova (sem as
     * condições da query atual, que a linha nova pode não cumprir): pela PK
     * gerada quando o banco informa, senão pelos valores gravados.
     */
    protected function find_inserted_row(array $data): mixed
    {
        $fresh = fn () => (new static($this->db, $this->table, $this->modelClass))->set_primary_key($this->primaryKey);

        $id = $data[$this->primaryKey] ?? null;

        if ($id === null) {
            try {
                $id = $this->db->lastInsertId() ?: null;
            } catch (\Throwable) {
                $id = null; // PostgreSQL sem sequência: busca pelos valores.
            }
        }

        if ($id !== null) {
            return $fresh()->find($id);
        }

        return $fresh()->query_for_attributes($data)->order_by($this->primaryKey, 'DESC')->first();
    }

    /**
     * Atualiza o registro com estes atributos usando $values, ou cria um novo
     * com atributos + $values.
     *
     *   customer::update_or_create(['document' => '12345678000199'], ['name' => 'Acme Ltda']);
     *
     * @return model|\stdClass
     */
    public function update_or_create(array $attributes, array $values = []): mixed
    {
        $found = $this->query_for_attributes($attributes)->first();

        if ($found instanceof model) {
            $this->reset_builder();

            if ($values !== [] && !$found->fill($values)->save()) {
                throw new \RuntimeException("update_or_create(): o save() de " . get_class($found) . ' foi cancelado.');
            }

            return $found;
        }

        if ($found !== null) {
            $id = $found->{$this->primaryKey} ?? null;

            if ($values !== []) {
                $id !== null
                    ? $this->clone_query()->update($values, $id)
                    : $this->query_for_attributes($attributes)->update($values);
            }

            $result = $id !== null
                ? $this->clone_query()->find($id)
                : $this->query_for_attributes(array_merge($attributes, $values))->first();

            $this->reset_builder();

            return $result;
        }

        return $this->first_or_create($attributes, $values);
    }

    /**
     * Cópia da query filtrada por coluna = valor (null vira IS NULL). As
     * condições que a query já tinha ficam entre parênteses.
     */
    protected function query_for_attributes(array $attributes): static
    {
        if ($attributes === []) {
            throw new InvalidArgumentException('Informe ao menos um atributo para a busca (ex.: [\'document\' => $doc]).');
        }

        $query = $this->clone_query();
        $query->nest_existing_wheres();

        foreach ($attributes as $column => $value) {
            $value === null ? $query->where_null($column) : $query->where($column, '=', $value);
        }

        return $query;
    }

    /**
     * Cria o registro. Com model passa pelo save() (eventos, fillable,
     * timestamps, UUID) e devolve o model; sem model faz o INSERT e devolve null
     * (quem chamou busca a linha).
     */
    protected function create_from_attributes(array $data): mixed
    {
        if (is_subclass_of($this->modelClass, model::class)) {
            $model = new $this->modelClass($data);

            if (!$model->save()) {
                throw new \RuntimeException("first_or_create(): o save() de {$this->modelClass} foi cancelado.");
            }

            return $model;
        }

        $this->clone_query()->insert($data);

        return null;
    }

    /**
     * Erro de chave única duplicada, em qualquer um dos bancos:
     * SQLSTATE 23505 (PostgreSQL), 1062 (MySQL), 2627/2601 (SQL Server), SQLite.
     */
    protected function is_unique_violation(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (!$current instanceof \PDOException) {
                continue;
            }

            $state  = (string) ($current->errorInfo[0] ?? $current->getCode());
            $driver = (int) ($current->errorInfo[1] ?? 0);

            if ($state === '23505' || in_array($driver, [1062, 2627, 2601], true)) {
                return true;
            }

            if (str_contains($current->getMessage(), 'UNIQUE constraint failed')) {
                return true;
            }
        }

        return false;
    }
}
