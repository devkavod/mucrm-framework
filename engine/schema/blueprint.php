<?php

namespace MUCRM\engine\schema;

/**
 * Describes a table: its columns, indexes and keys. You receive it in schema::create() and schema::table().
 *
 *   schema::create('news', function (blueprint $table) {
 *       $table->id();
 *       $table->string('title', 120);
 *       $table->text('content')->nullable();
 *       $table->boolean('active')->default(true);
 *       $table->timestamps();
 *
 *       $table->index('active');
 *   });
 *
 * Every method exists in camelCase and in snake_case (the MUCRM default). The
 * grammar of each database (schema/grammars) turns this description into SQL.
 */
final class blueprint
{
    public string $table;

    public string $action;

    /** @var list<column_definition> Columns to create or change. */
    public array $columns = [];

    /** @var list<array{type: string, columns: list<string>, name: ?string}> Indexes to create. */
    public array $indexes = [];

    /** @var list<foreign_key_definition> Foreign keys to create. */
    public array $foreignKeys = [];

    /** @var list<array<int, mixed>> Other changes: drop or rename a column, index, key or table. */
    public array $commands = [];

    public ?string $renameTo = null;

    /**
     * @param string $table  Table name.
     * @param string $action create, table, drop, dropIfExists, or rename.
     */
    public function __construct(string $table, string $action = 'create')
    {
        $this->table  = identifier::assert($table, 'tabela');
        $this->action = $action;
    }

    /** Primary key that numbers itself (BIGINT; default column: 'id'). */
    public function id(string $column = 'id'): column_definition
    {
        return $this->bigIncrements($column);
    }

    /** Primary key that numbers itself (INT). */
    public function increments(string $column): column_definition
    {
        return $this->add_column($column, 'increments', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Primary key that numbers itself (BIGINT). */
    public function bigIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'bigIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Primary key that numbers itself (TINYINT). */
    public function tinyIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'tinyIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Primary key that numbers itself (SMALLINT). */
    public function smallIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'smallIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** INT column. */
    public function integer(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'integer', compact('autoIncrement', 'unsigned'));
    }

    /** TINYINT column. */
    public function tinyInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'tinyInteger', compact('autoIncrement', 'unsigned'));
    }

    /** SMALLINT column. */
    public function smallInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'smallInteger', compact('autoIncrement', 'unsigned'));
    }

    /** MEDIUMINT column (INT on SQL Server). */
    public function mediumInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'mediumInteger', compact('autoIncrement', 'unsigned'));
    }

    /** BIGINT column. */
    public function bigInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'bigInteger', compact('autoIncrement', 'unsigned'));
    }

    /** INT column that does not accept negative numbers (on SQL Server and PostgreSQL it is a normal INT). */
    public function unsignedInteger(string $column, bool $autoIncrement = false): column_definition
    {
        return $this->integer($column, $autoIncrement, true);
    }

    /** BIGINT column that does not accept negative numbers (on SQL Server and PostgreSQL it is a normal BIGINT). */
    public function unsignedBigInteger(string $column, bool $autoIncrement = false): column_definition
    {
        return $this->bigInteger($column, $autoIncrement, true);
    }

    /**
     * DECIMAL column.
     *
     * @param string $column Column name.
     * @param int    $total  Total digits.
     * @param int    $places Digits after the decimal point.
     */
    public function decimal(string $column, int $total = 8, int $places = 2): column_definition
    {
        return $this->add_column($column, 'decimal', ['total' => $total, 'places' => $places]);
    }

    /** Number with a decimal point that is not exact. For money, use decimal(). */
    public function float(string $column, int $precision = 53): column_definition
    {
        return $this->add_column($column, 'float', ['precision' => $precision]);
    }

    /** Like float(): on MySQL you can also give the total digits and the decimal places. */
    public function double(string $column, ?int $total = null, ?int $places = null): column_definition
    {
        return $this->add_column($column, 'double', ['total' => $total, 'places' => $places]);
    }

    /** Boolean column (MySQL: TINYINT(1); SQL Server: BIT). */
    public function boolean(string $column): column_definition
    {
        return $this->add_column($column, 'boolean');
    }

    /** VARCHAR column (NVARCHAR on SQL Server). */
    public function string(string $column, int $length = 255): column_definition
    {
        return $this->add_column($column, 'string', ['length' => $length]);
    }

    /** Fixed-length CHAR column (NCHAR on SQL Server). */
    public function char(string $column, int $length = 255): column_definition
    {
        return $this->add_column($column, 'char', ['length' => $length]);
    }

    /** Long text column. */
    public function text(string $column): column_definition
    {
        return $this->add_column($column, 'text');
    }

    /** MEDIUMTEXT column (NVARCHAR(MAX) on SQL Server). */
    public function mediumText(string $column): column_definition
    {
        return $this->add_column($column, 'mediumText');
    }

    /** LONGTEXT column (NVARCHAR(MAX) on SQL Server). */
    public function longText(string $column): column_definition
    {
        return $this->add_column($column, 'longText');
    }

    /** Binary column (files, bytes). */
    public function binary(string $column): column_definition
    {
        return $this->add_column($column, 'binary');
    }

    /** DATE column. */
    public function date(string $column): column_definition
    {
        return $this->add_column($column, 'date');
    }

    /** Date and time column. */
    public function dateTime(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'dateTime', ['precision' => $precision]);
    }

    /** Date and time column with time zone, when the database supports it. */
    public function dateTimeTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'dateTimeTz', ['precision' => $precision]);
    }

    /** TIME column. */
    public function time(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'time', ['precision' => $precision]);
    }

    /** TIME column with time zone, when the database supports it. */
    public function timeTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timeTz', ['precision' => $precision]);
    }

    /** TIMESTAMP column. */
    public function timestamp(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timestamp', ['precision' => $precision]);
    }

    /** TIMESTAMP column with time zone, when the database supports it. */
    public function timestampTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timestampTz', ['precision' => $precision]);
    }

    /** created_at and updated_at columns, both nullable. */
    public function timestamps(int $precision = 0): void
    {
        $this->timestamp('created_at', $precision)->nullable();
        $this->timestamp('updated_at', $precision)->nullable();
    }

    /** created_at and updated_at columns with time zone, both nullable. */
    public function timestampsTz(int $precision = 0): void
    {
        $this->timestampTz('created_at', $precision)->nullable();
        $this->timestampTz('updated_at', $precision)->nullable();
    }

    /** Nullable deleted_at column, used by the model's soft_deletes trait (marks the row as deleted without removing it). */
    public function softDeletes(string $column = 'deleted_at', int $precision = 0): column_definition
    {
        return $this->timestamp($column, $precision)->nullable();
    }

    /** Drops the column created by softDeletes(). */
    public function dropSoftDeletes(string $column = 'deleted_at'): self
    {
        return $this->dropColumn($column);
    }

    /** Year column. */
    public function year(string $column): column_definition
    {
        return $this->add_column($column, 'year');
    }

    /** JSON column (NVARCHAR(MAX) on SQL Server). */
    public function json(string $column): column_definition
    {
        return $this->add_column($column, 'json');
    }

    /** JSON column stored in binary form, faster to search (PostgreSQL only). */
    public function jsonb(string $column): column_definition
    {
        return $this->add_column($column, 'jsonb');
    }

    /** UUID column (MySQL: CHAR(36); SQL Server: UNIQUEIDENTIFIER). */
    public function uuid(string $column): column_definition
    {
        return $this->add_column($column, 'uuid');
    }

    /** ULID column (an id of 26 characters that sorts by creation time). */
    public function ulid(string $column): column_definition
    {
        return $this->add_column($column, 'ulid');
    }

    /**
     * Column that accepts only one of the given values
     * (MySQL: ENUM; SQL Server: NVARCHAR with a CHECK).
     *
     * @param string       $column  Column name.
     * @param list<string> $allowed Allowed values.
     */
    public function enum(string $column, array $allowed): column_definition
    {
        return $this->add_column($column, 'enum', ['allowed' => $allowed]);
    }

    /**
     * Column that accepts several values from the list at once. Only MySQL has it.
     *
     * @param string       $column  Column name.
     * @param list<string> $allowed Allowed values.
     */
    public function set(string $column, array $allowed): column_definition
    {
        return $this->add_column($column, 'set', ['allowed' => $allowed]);
    }

    /**
     * Unsigned BIGINT column for a foreign key, the same type as id();
     * finish with ->constrained().
     *
     * To reference a table created with increments() (INT), use unsignedInteger()
     * and foreign(), so the column types match.
     */
    public function foreignId(string $column): foreign_id_column
    {
        $columnDefinition = new foreign_id_column($this, $column);
        $this->columns[]  = $columnDefinition;

        return $columnDefinition;
    }

    /** UUID column for a foreign key; finish with ->constrained(). */
    public function foreignUuid(string $column): foreign_id_column
    {
        $columnDefinition = new foreign_id_column($this, $column, 'foreignUuid');
        $this->columns[]  = $columnDefinition;

        return $columnDefinition;
    }

    /**
     * Creates an index: makes searches by these columns faster.
     *
     * @param list<string>|string $columns Index column or columns.
     * @param string|null         $name    Index name; default: {table}_{columns}_index.
     */
    public function index(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('index', $columns, $name);
    }

    /**
     * Creates a unique index: the database refuses repeated values in these columns.
     *
     * @param list<string>|string $columns Index column or columns.
     * @param string|null         $name    Index name; default: {table}_{columns}_unique.
     */
    public function unique(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('unique', $columns, $name);
    }

    /**
     * Sets the primary key, with one or more columns.
     *
     * @param list<string>|string $columns Index column or columns.
     * @param string|null         $name    Index name; default: {table}_{columns}_primary.
     */
    public function primary(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('primary', $columns, $name);
    }

    /**
     * Creates a FULLTEXT index, used to search words inside long texts.
     *
     * @param list<string>|string $columns Index column or columns.
     * @param string|null         $name    Index name; default: {table}_{columns}_fulltext.
     */
    public function fullText(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('fullText', $columns, $name);
    }

    /**
     * Creates a spatial index, used for maps and coordinates.
     *
     * @param list<string>|string $columns Index column or columns.
     * @param string|null         $name    Index name; default: {table}_{columns}_spatial.
     */
    public function spatialIndex(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('spatialIndex', $columns, $name);
    }

    /**
     * Drops an index.
     *
     * @param list<string>|string $index Index name, or the list of its columns.
     */
    public function dropIndex(array|string $index): self
    {
        $this->commands[] = ['dropIndex', $index];

        return $this;
    }

    /**
     * Drops a unique index.
     *
     * @param list<string>|string $index Index name, or the list of its columns.
     */
    public function dropUnique(array|string $index): self
    {
        $this->commands[] = ['dropUnique', $index];

        return $this;
    }

    /**
     * Drops the primary key.
     *
     * @param string|null $index Constraint name (SQL Server); default: {table}_id_primary.
     */
    public function dropPrimary(?string $index = null): self
    {
        $this->commands[] = ['dropPrimary', $index];

        return $this;
    }

    /**
     * Drops a FULLTEXT index.
     *
     * @param list<string>|string $index Index name, or the list of its columns.
     */
    public function dropFullText(array|string $index): self
    {
        $this->commands[] = ['dropFullText', $index];

        return $this;
    }

    /**
     * Drops a spatial index.
     *
     * @param list<string>|string $index Index name, or the list of its columns.
     */
    public function dropSpatialIndex(array|string $index): self
    {
        $this->commands[] = ['dropSpatialIndex', $index];

        return $this;
    }

    /**
     * Creates a foreign key (the value must exist in another table); finish with ->references()->on().
     *
     *   $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
     *
     * @param list<string>|string $columns Local column or columns.
     * @param string|null         $name    Constraint name; default: {table}_{columns}_foreign.
     */
    public function foreign(array|string $columns, ?string $name = null): foreign_key_definition
    {
        $fk                 = new foreign_key_definition($columns, $name);
        $this->foreignKeys[] = $fk;

        return $fk;
    }

    /**
     * Drops a foreign key.
     *
     * @param list<string>|string $index Constraint name or list of columns.
     */
    public function dropForeign(array|string $index): self
    {
        $this->commands[] = ['dropForeign', $index];

        return $this;
    }

    /**
     * Drops one or more columns.
     *
     * @param list<string>|string $columns
     */
    public function dropColumn(array|string $columns): self
    {
        $list = is_array($columns) ? $columns : [$columns];
        $list = array_map(
            static fn (string $column): string => identifier::assert($column, 'coluna'),
            $list
        );
        $this->commands[] = ['dropColumn', $list];

        return $this;
    }

    /**
     * Drops several columns.
     *
     * @param list<string> $columns
     */
    public function dropColumns(array $columns): self
    {
        return $this->dropColumn($columns);
    }

    /** Renames a column. */
    public function renameColumn(string $from, string $to): self
    {
        $this->commands[] = [
            'renameColumn',
            identifier::assert($from, 'coluna'),
            identifier::assert($to, 'coluna'),
        ];

        return $this;
    }

    /** Renames the table. */
    public function rename(string $to): self
    {
        $this->renameTo = identifier::assert($to, 'tabela');
        $this->action   = 'rename';

        return $this;
    }

    // The same methods in snake_case (MUCRM default)

    /** The same as bigIncrements(). */
    public function big_increments(string $column): column_definition
    {
        return $this->bigIncrements($column);
    }

    /** The same as tinyIncrements(). */
    public function tiny_increments(string $column): column_definition
    {
        return $this->tinyIncrements($column);
    }

    /** The same as smallIncrements(). */
    public function small_increments(string $column): column_definition
    {
        return $this->smallIncrements($column);
    }

    /** The same as tinyInteger(). */
    public function tiny_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->tinyInteger($column, $auto_increment, $unsigned);
    }

    /** The same as smallInteger(). */
    public function small_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->smallInteger($column, $auto_increment, $unsigned);
    }

    /** The same as mediumInteger(). */
    public function medium_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->mediumInteger($column, $auto_increment, $unsigned);
    }

    /** The same as bigInteger(). */
    public function big_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->bigInteger($column, $auto_increment, $unsigned);
    }

    /** The same as unsignedInteger(). */
    public function unsigned_integer(string $column, bool $auto_increment = false): column_definition
    {
        return $this->unsignedInteger($column, $auto_increment);
    }

    /** The same as unsignedBigInteger(). */
    public function unsigned_big_integer(string $column, bool $auto_increment = false): column_definition
    {
        return $this->unsignedBigInteger($column, $auto_increment);
    }

    /** The same as mediumText(). */
    public function medium_text(string $column): column_definition
    {
        return $this->mediumText($column);
    }

    /** The same as longText(). */
    public function long_text(string $column): column_definition
    {
        return $this->longText($column);
    }

    /** The same as dateTime(). */
    public function date_time(string $column, int $precision = 0): column_definition
    {
        return $this->dateTime($column, $precision);
    }

    /** The same as dateTimeTz(). */
    public function date_time_tz(string $column, int $precision = 0): column_definition
    {
        return $this->dateTimeTz($column, $precision);
    }

    /** The same as timeTz(). */
    public function time_tz(string $column, int $precision = 0): column_definition
    {
        return $this->timeTz($column, $precision);
    }

    /** The same as timestampTz(). */
    public function timestamp_tz(string $column, int $precision = 0): column_definition
    {
        return $this->timestampTz($column, $precision);
    }

    /** The same as timestampsTz(). */
    public function timestamps_tz(int $precision = 0): void
    {
        $this->timestampsTz($precision);
    }

    /** The same as softDeletes(). */
    public function soft_deletes(string $column = 'deleted_at', int $precision = 0): column_definition
    {
        return $this->softDeletes($column, $precision);
    }

    /** The same as dropSoftDeletes(). */
    public function drop_soft_deletes(string $column = 'deleted_at'): self
    {
        return $this->dropSoftDeletes($column);
    }

    /** The same as foreignId(). */
    public function foreign_id(string $column): foreign_id_column
    {
        return $this->foreignId($column);
    }

    /** The same as foreignUuid(). */
    public function foreign_uuid(string $column): foreign_id_column
    {
        return $this->foreignUuid($column);
    }

    /** The same as fullText(). */
    public function full_text(array|string $columns, ?string $name = null): self
    {
        return $this->fullText($columns, $name);
    }

    /** The same as spatialIndex(). */
    public function spatial_index(array|string $columns, ?string $name = null): self
    {
        return $this->spatialIndex($columns, $name);
    }

    /** The same as dropIndex(). */
    public function drop_index(array|string $index): self
    {
        return $this->dropIndex($index);
    }

    /** The same as dropUnique(). */
    public function drop_unique(array|string $index): self
    {
        return $this->dropUnique($index);
    }

    /** The same as dropPrimary(). */
    public function drop_primary(?string $index = null): self
    {
        return $this->dropPrimary($index);
    }

    /** The same as dropFullText(). */
    public function drop_full_text(array|string $index): self
    {
        return $this->dropFullText($index);
    }

    /** The same as dropSpatialIndex(). */
    public function drop_spatial_index(array|string $index): self
    {
        return $this->dropSpatialIndex($index);
    }

    /** The same as dropForeign(). */
    public function drop_foreign(array|string $index): self
    {
        return $this->dropForeign($index);
    }

    /** The same as dropColumn(). */
    public function drop_column(array|string $columns): self
    {
        return $this->dropColumn($columns);
    }

    /** The same as dropColumns(). */
    public function drop_columns(array $columns): self
    {
        return $this->dropColumns($columns);
    }

    /** The same as renameColumn(). */
    public function rename_column(string $from, string $to): self
    {
        return $this->renameColumn($from, $to);
    }

    private function add_column(string $name, string $type, array $attributes = []): column_definition
    {
        $column          = new column_definition($name, $type, $attributes);
        $this->columns[] = $column;

        return $column;
    }

    /**
     * Adds an index to the list.
     *
     * @param string              $type    index, unique, primary, fullText, or spatialIndex.
     * @param list<string>|string $columns Index column or columns.
     * @param string|null         $name    Index name; null uses the default name.
     */
    private function add_index(string $type, array|string $columns, ?string $name): self
    {
        $list = is_array($columns) ? $columns : [$columns];
        $list = array_map(
            static fn (string $column): string => identifier::assert($column, 'coluna de índice'),
            $list
        );

        $this->indexes[] = [
            'type'    => $type,
            'columns' => $list,
            'name'    => $name,
        ];

        return $this;
    }
}
