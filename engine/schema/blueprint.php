<?php

namespace MUCRM\engine\schema;

final class blueprint
{
    public string $table;

    public string $action;

    /** @var list<column_definition> */
    public array $columns = [];

    /** @var list<array{type: string, columns: list<string>, name: ?string}> */
    public array $indexes = [];

    /** @var list<foreign_key_definition> */
    public array $foreignKeys = [];

    /** @var list<string> */
    public array $commands = [];

    public ?string $renameTo = null;

    public function __construct(string $table, string $action = 'create')
    {
        $this->table  = identifier::assert($table, 'tabela');
        $this->action = $action;
    }

    public function id(string $column = 'id'): column_definition
    {
        return $this->bigIncrements($column);
    }

    public function increments(string $column): column_definition
    {
        return $this->add_column($column, 'increments', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    public function bigIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'bigIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    public function tinyIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'tinyIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    public function smallIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'smallIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    public function integer(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'integer', compact('autoIncrement', 'unsigned'));
    }

    public function tinyInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'tinyInteger', compact('autoIncrement', 'unsigned'));
    }

    public function smallInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'smallInteger', compact('autoIncrement', 'unsigned'));
    }

    public function mediumInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'mediumInteger', compact('autoIncrement', 'unsigned'));
    }

    public function bigInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'bigInteger', compact('autoIncrement', 'unsigned'));
    }

    public function unsignedInteger(string $column, bool $autoIncrement = false): column_definition
    {
        return $this->integer($column, $autoIncrement, true);
    }

    public function unsignedBigInteger(string $column, bool $autoIncrement = false): column_definition
    {
        return $this->bigInteger($column, $autoIncrement, true);
    }

    public function decimal(string $column, int $total = 8, int $places = 2): column_definition
    {
        return $this->add_column($column, 'decimal', ['total' => $total, 'places' => $places]);
    }

    public function float(string $column, int $precision = 53): column_definition
    {
        return $this->add_column($column, 'float', ['precision' => $precision]);
    }

    public function double(string $column, ?int $total = null, ?int $places = null): column_definition
    {
        return $this->add_column($column, 'double', ['total' => $total, 'places' => $places]);
    }

    public function boolean(string $column): column_definition
    {
        return $this->add_column($column, 'boolean');
    }

    public function string(string $column, int $length = 255): column_definition
    {
        return $this->add_column($column, 'string', ['length' => $length]);
    }

    public function char(string $column, int $length = 255): column_definition
    {
        return $this->add_column($column, 'char', ['length' => $length]);
    }

    public function text(string $column): column_definition
    {
        return $this->add_column($column, 'text');
    }

    public function mediumText(string $column): column_definition
    {
        return $this->add_column($column, 'mediumText');
    }

    public function longText(string $column): column_definition
    {
        return $this->add_column($column, 'longText');
    }

    public function binary(string $column): column_definition
    {
        return $this->add_column($column, 'binary');
    }

    public function date(string $column): column_definition
    {
        return $this->add_column($column, 'date');
    }

    public function dateTime(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'dateTime', ['precision' => $precision]);
    }

    public function dateTimeTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'dateTimeTz', ['precision' => $precision]);
    }

    public function time(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'time', ['precision' => $precision]);
    }

    public function timeTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timeTz', ['precision' => $precision]);
    }

    public function timestamp(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timestamp', ['precision' => $precision]);
    }

    public function timestampTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timestampTz', ['precision' => $precision]);
    }

    public function timestamps(int $precision = 0): void
    {
        $this->timestamp('created_at', $precision)->nullable();
        $this->timestamp('updated_at', $precision)->nullable();
    }

    public function timestampsTz(int $precision = 0): void
    {
        $this->timestampTz('created_at', $precision)->nullable();
        $this->timestampTz('updated_at', $precision)->nullable();
    }

    public function year(string $column): column_definition
    {
        return $this->add_column($column, 'year');
    }

    public function json(string $column): column_definition
    {
        return $this->add_column($column, 'json');
    }

    public function jsonb(string $column): column_definition
    {
        return $this->add_column($column, 'jsonb');
    }

    public function uuid(string $column): column_definition
    {
        return $this->add_column($column, 'uuid');
    }

    public function ulid(string $column): column_definition
    {
        return $this->add_column($column, 'ulid');
    }

    /**
     * @param list<string> $allowed
     */
    public function enum(string $column, array $allowed): column_definition
    {
        return $this->add_column($column, 'enum', ['allowed' => $allowed]);
    }

    /**
     * @param list<string> $allowed
     */
    public function set(string $column, array $allowed): column_definition
    {
        return $this->add_column($column, 'set', ['allowed' => $allowed]);
    }

    public function foreignId(string $column): foreign_id_column
    {
        $columnDefinition = new foreign_id_column($this, $column);
        $this->columns[]  = $columnDefinition;

        return $columnDefinition;
    }

    public function foreignUuid(string $column): foreign_id_column
    {
        $columnDefinition = new foreign_id_column($this, $column, 'foreignUuid');
        $this->columns[]  = $columnDefinition;

        return $columnDefinition;
    }

    /**
     * @param list<string>|string $columns
     */
    public function index(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('index', $columns, $name);
    }

    /**
     * @param list<string>|string $columns
     */
    public function unique(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('unique', $columns, $name);
    }

    /**
     * @param list<string>|string $columns
     */
    public function primary(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('primary', $columns, $name);
    }

    /**
     * @param list<string>|string $columns
     */
    public function fullText(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('fullText', $columns, $name);
    }

    /**
     * @param list<string>|string $columns
     */
    public function spatialIndex(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('spatialIndex', $columns, $name);
    }

    /**
     * @param list<string>|string $index
     */
    public function dropIndex(array|string $index): self
    {
        $this->commands[] = ['dropIndex', $index];

        return $this;
    }

    /**
     * @param list<string>|string $index
     */
    public function dropUnique(array|string $index): self
    {
        $this->commands[] = ['dropUnique', $index];

        return $this;
    }

    public function dropPrimary(?string $index = null): self
    {
        $this->commands[] = ['dropPrimary', $index];

        return $this;
    }

    /**
     * @param list<string>|string $index
     */
    public function dropFullText(array|string $index): self
    {
        $this->commands[] = ['dropFullText', $index];

        return $this;
    }

    /**
     * @param list<string>|string $index
     */
    public function dropSpatialIndex(array|string $index): self
    {
        $this->commands[] = ['dropSpatialIndex', $index];

        return $this;
    }

    /**
     * @param list<string>|string $columns
     */
    public function foreign(array|string $columns, ?string $name = null): foreign_key_definition
    {
        $fk                 = new foreign_key_definition($columns, $name);
        $this->foreignKeys[] = $fk;

        return $fk;
    }

    public function dropForeign(array|string $index): self
    {
        $this->commands[] = ['dropForeign', $index];

        return $this;
    }

    /**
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
     * @param list<string> $columns
     */
    public function dropColumns(array $columns): self
    {
        return $this->dropColumn($columns);
    }

    public function renameColumn(string $from, string $to): self
    {
        $this->commands[] = [
            'renameColumn',
            identifier::assert($from, 'coluna'),
            identifier::assert($to, 'coluna'),
        ];

        return $this;
    }

    public function rename(string $to): self
    {
        $this->renameTo = identifier::assert($to, 'tabela');
        $this->action   = 'rename';

        return $this;
    }

    // ─── Aliases snake_case (padrão MUCRM) ───────────────────────────────────

    public function big_increments(string $column): column_definition
    {
        return $this->bigIncrements($column);
    }

    public function tiny_increments(string $column): column_definition
    {
        return $this->tinyIncrements($column);
    }

    public function small_increments(string $column): column_definition
    {
        return $this->smallIncrements($column);
    }

    public function tiny_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->tinyInteger($column, $auto_increment, $unsigned);
    }

    public function small_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->smallInteger($column, $auto_increment, $unsigned);
    }

    public function medium_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->mediumInteger($column, $auto_increment, $unsigned);
    }

    public function big_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->bigInteger($column, $auto_increment, $unsigned);
    }

    public function unsigned_integer(string $column, bool $auto_increment = false): column_definition
    {
        return $this->unsignedInteger($column, $auto_increment);
    }

    public function unsigned_big_integer(string $column, bool $auto_increment = false): column_definition
    {
        return $this->unsignedBigInteger($column, $auto_increment);
    }

    public function medium_text(string $column): column_definition
    {
        return $this->mediumText($column);
    }

    public function long_text(string $column): column_definition
    {
        return $this->longText($column);
    }

    public function date_time(string $column, int $precision = 0): column_definition
    {
        return $this->dateTime($column, $precision);
    }

    public function date_time_tz(string $column, int $precision = 0): column_definition
    {
        return $this->dateTimeTz($column, $precision);
    }

    public function time_tz(string $column, int $precision = 0): column_definition
    {
        return $this->timeTz($column, $precision);
    }

    public function timestamp_tz(string $column, int $precision = 0): column_definition
    {
        return $this->timestampTz($column, $precision);
    }

    public function timestamps_tz(int $precision = 0): void
    {
        $this->timestampsTz($precision);
    }

    public function foreign_id(string $column): foreign_id_column
    {
        return $this->foreignId($column);
    }

    public function foreign_uuid(string $column): foreign_id_column
    {
        return $this->foreignUuid($column);
    }

    public function full_text(array|string $columns, ?string $name = null): self
    {
        return $this->fullText($columns, $name);
    }

    public function spatial_index(array|string $columns, ?string $name = null): self
    {
        return $this->spatialIndex($columns, $name);
    }

    public function drop_index(array|string $index): self
    {
        return $this->dropIndex($index);
    }

    public function drop_unique(array|string $index): self
    {
        return $this->dropUnique($index);
    }

    public function drop_primary(?string $index = null): self
    {
        return $this->dropPrimary($index);
    }

    public function drop_full_text(array|string $index): self
    {
        return $this->dropFullText($index);
    }

    public function drop_spatial_index(array|string $index): self
    {
        return $this->dropSpatialIndex($index);
    }

    public function drop_foreign(array|string $index): self
    {
        return $this->dropForeign($index);
    }

    public function drop_column(array|string $columns): self
    {
        return $this->dropColumn($columns);
    }

    public function drop_columns(array $columns): self
    {
        return $this->dropColumns($columns);
    }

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
     * @param list<string>|string $columns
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
