<?php

namespace MUCRM\engine\schema;

/**
 * Definição de uma tabela, montada dentro de schema::create() ou schema::table().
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
 * Cada método existe em camelCase e em snake_case (padrão MUCRM). A tradução para
 * SQL é feita pela gramática do banco (schema/grammars).
 */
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

    /**
     * @param string $table  Nome da tabela.
     * @param string $action create, table, drop, dropIfExists ou rename.
     */
    public function __construct(string $table, string $action = 'create')
    {
        $this->table  = identifier::assert($table, 'tabela');
        $this->action = $action;
    }

    /** Chave primária BIGINT autoincremento (padrão: coluna 'id'). */
    public function id(string $column = 'id'): column_definition
    {
        return $this->bigIncrements($column);
    }

    /** Chave primária INT autoincremento. */
    public function increments(string $column): column_definition
    {
        return $this->add_column($column, 'increments', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Chave primária BIGINT autoincremento. */
    public function bigIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'bigIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Chave primária TINYINT autoincremento. */
    public function tinyIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'tinyIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Chave primária SMALLINT autoincremento. */
    public function smallIncrements(string $column): column_definition
    {
        return $this->add_column($column, 'smallIncrements', ['unsigned' => true, 'autoIncrement' => true, 'primary' => true]);
    }

    /** Coluna INT. */
    public function integer(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'integer', compact('autoIncrement', 'unsigned'));
    }

    /** Coluna TINYINT. */
    public function tinyInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'tinyInteger', compact('autoIncrement', 'unsigned'));
    }

    /** Coluna SMALLINT. */
    public function smallInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'smallInteger', compact('autoIncrement', 'unsigned'));
    }

    /** Coluna MEDIUMINT (INT no SQL Server). */
    public function mediumInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'mediumInteger', compact('autoIncrement', 'unsigned'));
    }

    /** Coluna BIGINT. */
    public function bigInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): column_definition
    {
        return $this->add_column($column, 'bigInteger', compact('autoIncrement', 'unsigned'));
    }

    /** Coluna INT sem sinal (no SQL Server, sem efeito). */
    public function unsignedInteger(string $column, bool $autoIncrement = false): column_definition
    {
        return $this->integer($column, $autoIncrement, true);
    }

    /** Coluna BIGINT sem sinal (no SQL Server, sem efeito). */
    public function unsignedBigInteger(string $column, bool $autoIncrement = false): column_definition
    {
        return $this->bigInteger($column, $autoIncrement, true);
    }

    /**
     * Coluna DECIMAL.
     *
     * @param string $column Nome da coluna.
     * @param int    $total  Total de dígitos.
     * @param int    $places Dígitos após a vírgula.
     */
    public function decimal(string $column, int $total = 8, int $places = 2): column_definition
    {
        return $this->add_column($column, 'decimal', ['total' => $total, 'places' => $places]);
    }

    /** Coluna de ponto flutuante. */
    public function float(string $column, int $precision = 53): column_definition
    {
        return $this->add_column($column, 'float', ['precision' => $precision]);
    }

    /** Coluna de ponto flutuante de precisão dupla. */
    public function double(string $column, ?int $total = null, ?int $places = null): column_definition
    {
        return $this->add_column($column, 'double', ['total' => $total, 'places' => $places]);
    }

    /** Coluna booleana (MySQL: TINYINT(1); SQL Server: BIT). */
    public function boolean(string $column): column_definition
    {
        return $this->add_column($column, 'boolean');
    }

    /** Coluna VARCHAR (NVARCHAR no SQL Server). */
    public function string(string $column, int $length = 255): column_definition
    {
        return $this->add_column($column, 'string', ['length' => $length]);
    }

    /** Coluna CHAR de tamanho fixo (NCHAR no SQL Server). */
    public function char(string $column, int $length = 255): column_definition
    {
        return $this->add_column($column, 'char', ['length' => $length]);
    }

    /** Coluna de texto longo. */
    public function text(string $column): column_definition
    {
        return $this->add_column($column, 'text');
    }

    /** Coluna MEDIUMTEXT (NVARCHAR(MAX) no SQL Server). */
    public function mediumText(string $column): column_definition
    {
        return $this->add_column($column, 'mediumText');
    }

    /** Coluna LONGTEXT (NVARCHAR(MAX) no SQL Server). */
    public function longText(string $column): column_definition
    {
        return $this->add_column($column, 'longText');
    }

    /** Coluna binária. */
    public function binary(string $column): column_definition
    {
        return $this->add_column($column, 'binary');
    }

    /** Coluna DATE. */
    public function date(string $column): column_definition
    {
        return $this->add_column($column, 'date');
    }

    /** Coluna de data e hora. */
    public function dateTime(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'dateTime', ['precision' => $precision]);
    }

    /** Coluna de data e hora com fuso, quando o banco suporta. */
    public function dateTimeTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'dateTimeTz', ['precision' => $precision]);
    }

    /** Coluna TIME. */
    public function time(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'time', ['precision' => $precision]);
    }

    /** Coluna TIME com fuso, quando o banco suporta. */
    public function timeTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timeTz', ['precision' => $precision]);
    }

    /** Coluna TIMESTAMP. */
    public function timestamp(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timestamp', ['precision' => $precision]);
    }

    /** Coluna TIMESTAMP com fuso, quando o banco suporta. */
    public function timestampTz(string $column, int $precision = 0): column_definition
    {
        return $this->add_column($column, 'timestampTz', ['precision' => $precision]);
    }

    /** Colunas created_at e updated_at, ambas anuláveis. */
    public function timestamps(int $precision = 0): void
    {
        $this->timestamp('created_at', $precision)->nullable();
        $this->timestamp('updated_at', $precision)->nullable();
    }

    /** Colunas created_at e updated_at com fuso, ambas anuláveis. */
    public function timestampsTz(int $precision = 0): void
    {
        $this->timestampTz('created_at', $precision)->nullable();
        $this->timestampTz('updated_at', $precision)->nullable();
    }

    /** Coluna deleted_at anulável, usada pela trait soft_deletes do model. */
    public function softDeletes(string $column = 'deleted_at', int $precision = 0): column_definition
    {
        return $this->timestamp($column, $precision)->nullable();
    }

    /** Remove a coluna de soft delete. */
    public function dropSoftDeletes(string $column = 'deleted_at'): self
    {
        return $this->dropColumn($column);
    }

    /** Coluna de ano. */
    public function year(string $column): column_definition
    {
        return $this->add_column($column, 'year');
    }

    /** Coluna JSON (NVARCHAR(MAX) no SQL Server). */
    public function json(string $column): column_definition
    {
        return $this->add_column($column, 'json');
    }

    /** Coluna JSON binária (o SQL Server não suporta). */
    public function jsonb(string $column): column_definition
    {
        return $this->add_column($column, 'jsonb');
    }

    /** Coluna UUID (MySQL: CHAR(36); SQL Server: UNIQUEIDENTIFIER). */
    public function uuid(string $column): column_definition
    {
        return $this->add_column($column, 'uuid');
    }

    /** Coluna ULID (mesmo tipo de uuid()). */
    public function ulid(string $column): column_definition
    {
        return $this->add_column($column, 'ulid');
    }

    /**
     * Coluna que aceita apenas um dos valores informados
     * (MySQL: ENUM; SQL Server: NVARCHAR com CHECK).
     *
     * @param string       $column  Nome da coluna.
     * @param list<string> $allowed Valores permitidos.
     */
    public function enum(string $column, array $allowed): column_definition
    {
        return $this->add_column($column, 'enum', ['allowed' => $allowed]);
    }

    /**
     * Coluna SET do MySQL (aceita vários valores da lista). Não suportada no SQL Server.
     *
     * @param string       $column  Nome da coluna.
     * @param list<string> $allowed Valores permitidos.
     */
    public function set(string $column, array $allowed): column_definition
    {
        return $this->add_column($column, 'set', ['allowed' => $allowed]);
    }

    /**
     * Coluna BIGINT sem sinal para chave estrangeira, do mesmo tipo que id();
     * complete com ->constrained().
     *
     * Para referenciar uma tabela criada com increments() (INT), use unsignedInteger()
     * e foreign(), para que os tipos das colunas sejam iguais.
     */
    public function foreignId(string $column): foreign_id_column
    {
        $columnDefinition = new foreign_id_column($this, $column);
        $this->columns[]  = $columnDefinition;

        return $columnDefinition;
    }

    /** Coluna UUID para chave estrangeira; complete com ->constrained(). */
    public function foreignUuid(string $column): foreign_id_column
    {
        $columnDefinition = new foreign_id_column($this, $column, 'foreignUuid');
        $this->columns[]  = $columnDefinition;

        return $columnDefinition;
    }

    /**
     * Cria um índice comum.
     *
     * @param list<string>|string $columns Coluna ou colunas do índice.
     * @param string|null         $name    Nome do índice; padrão: {tabela}_{colunas}_index.
     */
    public function index(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('index', $columns, $name);
    }

    /**
     * Cria um índice único.
     *
     * @param list<string>|string $columns Coluna ou colunas do índice.
     * @param string|null         $name    Nome do índice; padrão: {tabela}_{colunas}_unique.
     */
    public function unique(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('unique', $columns, $name);
    }

    /**
     * Define a chave primária (simples ou composta).
     *
     * @param list<string>|string $columns Coluna ou colunas do índice.
     * @param string|null         $name    Nome do índice; padrão: {tabela}_{colunas}_primary.
     */
    public function primary(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('primary', $columns, $name);
    }

    /**
     * Cria um índice FULLTEXT.
     *
     * @param list<string>|string $columns Coluna ou colunas do índice.
     * @param string|null         $name    Nome do índice; padrão: {tabela}_{colunas}_fulltext.
     */
    public function fullText(array|string $columns, ?string $name = null): self
    {
        return $this->add_index('fullText', $columns, $name);
    }

    /**
     * Cria um índice espacial.
     *
     * @param list<string>|string $columns Coluna ou colunas do índice.
     * @param string|null         $name    Nome do índice; padrão: {tabela}_{colunas}_spatial.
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

    /**
     * Remove a chave primária.
     *
     * @param string|null $index Nome da restrição (SQL Server); padrão: {tabela}_id_primary.
     */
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
     * Cria uma chave estrangeira; complete com ->references()->on().
     *
     *   $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
     *
     * @param list<string>|string $columns Coluna ou colunas locais.
     * @param string|null         $name    Nome da restrição; padrão: {tabela}_{colunas}_foreign.
     */
    public function foreign(array|string $columns, ?string $name = null): foreign_key_definition
    {
        $fk                 = new foreign_key_definition($columns, $name);
        $this->foreignKeys[] = $fk;

        return $fk;
    }

    /**
     * Remove uma chave estrangeira.
     *
     * @param list<string>|string $index Nome da restrição ou lista de colunas.
     */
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

    /** Renomeia uma coluna. */
    public function renameColumn(string $from, string $to): self
    {
        $this->commands[] = [
            'renameColumn',
            identifier::assert($from, 'coluna'),
            identifier::assert($to, 'coluna'),
        ];

        return $this;
    }

    /** Renomeia a tabela. */
    public function rename(string $to): self
    {
        $this->renameTo = identifier::assert($to, 'tabela');
        $this->action   = 'rename';

        return $this;
    }

    // ─── Aliases snake_case (padrão MUCRM) ───────────────────────────────────

    /** Alias de bigIncrements(). */
    public function big_increments(string $column): column_definition
    {
        return $this->bigIncrements($column);
    }

    /** Alias de tinyIncrements(). */
    public function tiny_increments(string $column): column_definition
    {
        return $this->tinyIncrements($column);
    }

    /** Alias de smallIncrements(). */
    public function small_increments(string $column): column_definition
    {
        return $this->smallIncrements($column);
    }

    /** Alias de tinyInteger(). */
    public function tiny_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->tinyInteger($column, $auto_increment, $unsigned);
    }

    /** Alias de smallInteger(). */
    public function small_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->smallInteger($column, $auto_increment, $unsigned);
    }

    /** Alias de mediumInteger(). */
    public function medium_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->mediumInteger($column, $auto_increment, $unsigned);
    }

    /** Alias de bigInteger(). */
    public function big_integer(string $column, bool $auto_increment = false, bool $unsigned = false): column_definition
    {
        return $this->bigInteger($column, $auto_increment, $unsigned);
    }

    /** Alias de unsignedInteger(). */
    public function unsigned_integer(string $column, bool $auto_increment = false): column_definition
    {
        return $this->unsignedInteger($column, $auto_increment);
    }

    /** Alias de unsignedBigInteger(). */
    public function unsigned_big_integer(string $column, bool $auto_increment = false): column_definition
    {
        return $this->unsignedBigInteger($column, $auto_increment);
    }

    /** Alias de mediumText(). */
    public function medium_text(string $column): column_definition
    {
        return $this->mediumText($column);
    }

    /** Alias de longText(). */
    public function long_text(string $column): column_definition
    {
        return $this->longText($column);
    }

    /** Alias de dateTime(). */
    public function date_time(string $column, int $precision = 0): column_definition
    {
        return $this->dateTime($column, $precision);
    }

    /** Alias de dateTimeTz(). */
    public function date_time_tz(string $column, int $precision = 0): column_definition
    {
        return $this->dateTimeTz($column, $precision);
    }

    /** Alias de timeTz(). */
    public function time_tz(string $column, int $precision = 0): column_definition
    {
        return $this->timeTz($column, $precision);
    }

    /** Alias de timestampTz(). */
    public function timestamp_tz(string $column, int $precision = 0): column_definition
    {
        return $this->timestampTz($column, $precision);
    }

    /** Alias de timestampsTz(). */
    public function timestamps_tz(int $precision = 0): void
    {
        $this->timestampsTz($precision);
    }

    /** Alias de softDeletes(). */
    public function soft_deletes(string $column = 'deleted_at', int $precision = 0): column_definition
    {
        return $this->softDeletes($column, $precision);
    }

    /** Alias de dropSoftDeletes(). */
    public function drop_soft_deletes(string $column = 'deleted_at'): self
    {
        return $this->dropSoftDeletes($column);
    }

    /** Alias de foreignId(). */
    public function foreign_id(string $column): foreign_id_column
    {
        return $this->foreignId($column);
    }

    /** Alias de foreignUuid(). */
    public function foreign_uuid(string $column): foreign_id_column
    {
        return $this->foreignUuid($column);
    }

    /** Alias de fullText(). */
    public function full_text(array|string $columns, ?string $name = null): self
    {
        return $this->fullText($columns, $name);
    }

    /** Alias de spatialIndex(). */
    public function spatial_index(array|string $columns, ?string $name = null): self
    {
        return $this->spatialIndex($columns, $name);
    }

    /** Alias de dropIndex(). */
    public function drop_index(array|string $index): self
    {
        return $this->dropIndex($index);
    }

    /** Alias de dropUnique(). */
    public function drop_unique(array|string $index): self
    {
        return $this->dropUnique($index);
    }

    /** Alias de dropPrimary(). */
    public function drop_primary(?string $index = null): self
    {
        return $this->dropPrimary($index);
    }

    /** Alias de dropFullText(). */
    public function drop_full_text(array|string $index): self
    {
        return $this->dropFullText($index);
    }

    /** Alias de dropSpatialIndex(). */
    public function drop_spatial_index(array|string $index): self
    {
        return $this->dropSpatialIndex($index);
    }

    /** Alias de dropForeign(). */
    public function drop_foreign(array|string $index): self
    {
        return $this->dropForeign($index);
    }

    /** Alias de dropColumn(). */
    public function drop_column(array|string $columns): self
    {
        return $this->dropColumn($columns);
    }

    /** Alias de dropColumns(). */
    public function drop_columns(array $columns): self
    {
        return $this->dropColumns($columns);
    }

    /** Alias de renameColumn(). */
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
     * @param string              $type    index, unique, primary, fullText ou spatialIndex.
     * @param list<string>|string $columns Coluna ou colunas do índice.
     * @param string|null         $name    Nome do índice; null usa o nome padrão da gramática.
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
