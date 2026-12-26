<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use Generator;
use InvalidArgumentException;
use MUCRM\engine\eloquent\model;

/**
 * Trait handles_volume
 *
 * Work with many rows, and writes that can run again without repeating rows:
 *
 *   // Goes through the table by primary key (WHERE id > last) instead of OFFSET: page
 *   // 1000 is as fast as the first, and the memory does not grow.
 *   invoice::where('status', 'open')->chunk_by_id(1000, function ($invoices) { ... });
 *   foreach (invoice::query()->lazy_by_id() as $invoice) { ... }
 *
 *   // Several rows in one command, divided to respect the database's limit of values.
 *   customer::insert([['name' => 'Acme'], ['name' => 'Beta']]);
 *
 *   // An import that can run again: rows that already exist (same key) are updated.
 *   product::upsert($rows, ['sku'], ['name', 'price']);
 *
 *   customer::first_or_create(['document' => '12345678000199'], ['name' => 'Acme']);
 *   customer::update_or_create(['document' => '12345678000199'], ['name' => 'Acme Ltda']);
 *
 * insert() and upsert() do not create models: no events run and no casts are
 * applied. upsert() on a model with timestamps fills in created_at and
 * updated_at. first_or_create() and update_or_create() use the model (events,
 * fillable, timestamps, UUID).
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 */
trait handles_volume
{
    // Going through the table by key

    /**
     * Gives the rows to the callback in blocks of $count, in ascending order of the column
     * (the primary key by default): WHERE id > last ORDER BY id. Does not use OFFSET.
     *
     * The callback receives the rows of the block and the page number. Return
     * false to stop before the end. It may change or delete the rows it received: the
     * next page starts after the last id. A limit() or offset() of the query
     * counts for the total, not for each block.
     *
     *   invoice::where('status', 'open')->chunk_by_id(500, function ($invoices, $page) {
     *       foreach ($invoices as $invoice) { ... }
     *   });
     *
     * @param int         $count  Rows per block.
     * @param string|null $column Column with unique values, in ascending order (default: the primary key).
     * @param string|null $alias  Column name in the result, when it differs (default: the name without the table).
     * @return bool false when the callback stopped before the end.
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
     * Gives one row at a time to a foreach, reading blocks of $count rows by
     * primary key. Only one block is in memory, even with millions of rows.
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
     * Prepares the query right away (changes made to the builder later do not count) and
     * returns the pages, numbered from 1, to use in a foreach.
     */
    protected function pages_by_id(int $count, ?string $column, ?string $alias): Generator
    {
        if ($count < 1) {
            throw new InvalidArgumentException('O tamanho do bloco precisa ser maior que zero.');
        }

        // With a JOIN, put the table name in front: the other table may also have this column.
        $column ??= empty($this->joins) ? $this->primaryKey : $this->table . '.' . $this->primaryKey;
        $parts    = explode('.', $column);
        $alias  ??= end($parts);

        $remaining = $this->limit;
        $offset    = $this->offset;

        $base         = $this->clone_query();
        $base->order  = '';
        $base->limit  = null;
        $base->offset = null;
        $base->nest_existing_wheres();

        $this->reset_builder();

        return (static function () use ($base, $count, $column, $alias, $remaining, $offset): Generator {
            $last = null;
            $page = 1;

            do {
                $size  = $remaining === null ? $count : min($count, $remaining);
                $query = clone $base;

                if ($last !== null) {
                    $query->where($column, '>', $last);
                } elseif ($offset > 0) {
                    $query->offset($offset);
                }

                $results = $query->order_by($column, 'ASC')->limit($size)->get();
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
                $remaining = $remaining === null ? null : $remaining - $found;
            } while ($found === $size && $remaining !== 0);
        })();
    }

    /**
     * Puts the current conditions in parentheses, so the AND that comes next
     * applies to all of them: (a OR b) AND id > ?.
     */
    protected function nest_existing_wheres(): void
    {
        // The global scopes stay before the parentheses: only the query's own conditions
        // go inside.
        [$scopeWheres, $scopeBindings, $userWheres, $userBindings] = $this->split_scope_wheres();

        if ($userWheres === []) {
            return;
        }

        $inner         = new static($this->db, $this->table, $this->modelClass);
        $inner->wheres = $userWheres;

        $this->wheres   = array_merge($scopeWheres, [['type' => 'nested', 'query' => $inner, 'not' => false, 'boolean' => 'AND']]);
        $this->bindings = array_merge($scopeBindings, $userBindings);
    }

    // Writing many rows

    /**
     * INSERT of several rows. insert() calls it when it receives a list.
     * Each command takes up to 1000 rows and respects the database's limit of values
     * (2100 on SQL Server). With more than one command, they run in a transaction:
     * either all the rows are written or none is.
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
     * Writes the rows; the ones that already exist (same unique key) are updated.
     *
     *   product::upsert(
     *       [['sku' => 'CAD-01', 'name' => 'Cadeira', 'price' => '350.00'],
     *        ['sku' => 'MES-02', 'name' => 'Mesa',    'price' => '900.00']],
     *       ['sku'],              // unique key
     *       ['name', 'price']     // columns updated when the sku already exists
     *   );
     *
     * - MySQL: ON DUPLICATE KEY UPDATE (uses the table's unique index);
     *   PostgreSQL: ON CONFLICT (sku); SQL Server: MERGE with HOLDLOCK (locks the key while it writes).
     * - The key must have a unique index (or be the primary key) in the database.
     * - $update null updates every column except the key; [] only inserts the new rows.
     * - If the list has the same key twice, only the last one is written.
     * - On a model with timestamps, created_at and updated_at are filled in, and
     *   updated_at also changes in the update.
     *
     * @param array<string, mixed>|list<array<string, mixed>> $rows
     * @param string|list<string>                             $uniqueBy
     * @param list<string>|null                               $update
     * @return int Rows changed, as the database counts them (MySQL counts 2 for each update).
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

        // If the same key comes twice, the last one stays: PostgreSQL and SQL Server give an
        // error when one command tries to update the same row twice.
        $unique = [];

        foreach ($rows as $row) {
            // serialize() and not JSON: JSON does not accept a binary key (UUID in BINARY(16)).
            $key = serialize(array_map(static fn (string $column) => $row[$column] === null ? null : (string) $row[$column], $uniqueBy));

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
     * Checks the rows and returns [columns, rows ready to write].
     * Every row must have the same columns (in any order).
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
     * Runs the command in blocks that respect the limits of rows and
     * values. With more than one block, they run in a transaction
     * (or in the one that is already open).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $columns
     * @param Closure(int): string        $compile SQL for a block of N rows.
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
     * Sends all the values as text (null stays null). See
     * grammar::binds_bulk_values_as_text().
     */
    protected function bind_values_as_text(\PDOStatement|\MUCRM\engine\database\traced_statement|\MUCRM\engine\database\pretend_statement $stmt, array $values): void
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
     * Converts a value to write it: a date becomes ISO text (as in the model's save()), an enum
     * becomes its value, an object with __toString becomes text. Arrays and other objects throw an
     * error, because the builder does not apply casts: use json_encode.
     */
    protected function normalize_write_value(mixed $value, string $column): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d\TH:i:s'),
            $value instanceof \BackedEnum        => $value->value,
            $value instanceof \Stringable        => (string) $value,
            is_bool($value)                      => $this->grammar->boolean_value($value),
            // PHP normally writes a float with 14 digits; when that would change the number, write all of them.
            is_float($value) && (float) (string) $value !== $value && is_finite($value) => var_export($value, true),
            is_array($value), is_object($value)  => throw new InvalidArgumentException("Valor da coluna [{$column}] precisa ser escalar (use json_encode para JSON)."),
            default                              => $value,
        };
    }

    /**
     * [created_at, updated_at] of this query's model, or null (no model or no timestamps).
     */
    protected function model_timestamp_columns(): ?array
    {
        if (!is_subclass_of($this->modelClass, model::class)) {
            return null;
        }

        // exists = true: creates the model without checking $fillable.
        return (new $this->modelClass([], true))->timestamp_columns();
    }

    // Find or create

    /**
     * The first row with these attributes, or a new one (not saved yet).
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
     * The first row with these attributes; if none exists, creates one with
     * the attributes plus $values.
     *
     *   $customer = customer::first_or_create(['document' => '12345678000199'], ['name' => 'Acme']);
     *
     * If another request creates the same row at the same moment and the column has a unique
     * index, the database refuses the second one. That error is handled here: it searches again
     * and returns the row that the other request created.
     *
     * @return model|\stdClass
     */
    public function first_or_create(array $attributes, array $values = []): mixed
    {
        return $this->find_or_create($attributes, $values)[0];
    }

    /**
     * Finds the row or creates it.
     *
     * @return array{0: mixed, 1: bool} The row, and true when this call created it.
     */
    private function find_or_create(array $attributes, array $values): array
    {
        $found = $this->query_for_attributes($attributes)->first();

        if ($found !== null) {
            $this->reset_builder();

            return [$found, false];
        }

        $create = fn (): mixed => $this->create_from_attributes(array_merge($attributes, $values));

        try {
            // Inside a transaction, use a savepoint (a point to go back to): on PostgreSQL, the
            // duplicate-key error would cancel the caller's whole transaction.
            $created = $this->db->inTransaction() ? $this->run_in_transaction($create) : $create();
        } catch (\Throwable $e) {
            if (!$this->is_unique_violation($e)) {
                $this->reset_builder();

                throw $e;
            }

            // Inside a transaction, MySQL keeps showing the data as it was at the start, without the
            // row of the other request. Reading with a lock shows the current data.
            $query          = $this->query_for_attributes($attributes);
            $query->useLock = $this->db->inTransaction();
            $found          = $query->first();

            $this->reset_builder();

            if ($found !== null) {
                return [$found, false];
            }

            throw $e;
        }

        $this->reset_builder();

        return [$created, true];
    }

    /**
     * Reads the row that was just written on a table without a model. Uses a new query (the
     * new row might not match the conditions of the current one): by the
     * primary key when it is known, or by the values that were written.
     */
    protected function find_inserted_row(array $data, mixed $id): mixed
    {
        $fresh = fn () => (new static($this->db, $this->table, $this->modelClass))->set_primary_key($this->primaryKey);



        if ($id !== null) {
            return $fresh()->find($id);
        }

        return $fresh()->query_for_attributes($data)->order_by($this->primaryKey, 'DESC')->first();
    }

    /**
     * Updates the row that has these attributes, using $values, or creates a new one
     * with the attributes plus $values.
     *
     *   customer::update_or_create(['document' => '12345678000199'], ['name' => 'Acme Ltda']);
     *
     * @return model|\stdClass
     */
    public function update_or_create(array $attributes, array $values = []): mixed
    {
        $found = $this->query_for_attributes($attributes)->first();

        if ($found === null) {
            // The conditions of this query will be needed again if another request creates the row first.
            $query           = $this->clone_query();
            [$row, $created] = $this->find_or_create($attributes, $values);

            return $created ? $row : $query->update_found($row, $attributes, $values);
        }

        return $this->update_found($found, $attributes, $values);
    }

    /**
     * Saves $values on the row that update_or_create() found.
     */
    private function update_found(mixed $found, array $attributes, array $values): mixed
    {
        if ($found instanceof model) {
            $this->reset_builder();

            if ($values !== [] && !$found->fill($values)->save()) {
                throw new \RuntimeException("update_or_create(): o save() de " . get_class($found) . ' foi cancelado.');
            }

            return $found;
        }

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

    /**
     * A copy of the query with one more condition per attribute: column = value (null becomes IS NULL).
     * The conditions the query already had stay in parentheses.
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
     * Creates the row. With a model it uses save() (events, fillable, timestamps, UUID) and
     * returns the model; without a model it does the INSERT and reads the row back.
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

        $id = $data[$this->primaryKey] ?? null;

        if ($id !== null) {
            $this->clone_query()->insert($data);
        } else {
            $id = $this->clone_query()->insert_get_id($data);
        }

        return $this->find_inserted_row($data, $id);
    }

    /**
     * Is this the error of a repeated value in a unique column? It has a code on each database:
     * SQLSTATE 23505 (PostgreSQL), 1062 (MySQL), 2627/2601 (SQL Server), or only the message (dblib, SQLite).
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

            // SQLite and pdo_dblib (FreeTDS) do not give the error number, only the message.
            if (preg_match('/UNIQUE constraint failed|UNIQUE KEY|PRIMARY KEY|duplicate key|chave duplicada/i', $current->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }
}
