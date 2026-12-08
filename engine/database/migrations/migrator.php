<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\schema\schema;

/**
 * Executa as migrations e registra o que já rodou na tabela migration_history,
 * agrupado em lotes (batch). Usado pelo comando migrate.
 *
 *   $migrator = new migrator();
 *   $migrator->run();
 *
 *   foreach ($migrator->notes() as $line) {
 *       echo $line, PHP_EOL;
 *   }
 *
 * Com pretend(true), o SQL é registrado nas notas em vez de executado.
 */
final class migrator
{
    private repository $repository;

    private string $path;

    /** Lê também app/modules/{modulo}/migrations (só com a pasta padrão). */
    private bool $modules;

    private bool $pretend = false;

    /** @var list<string> */
    private array $notes = [];

    /**
     * @param string|null $path Pasta das migrations; padrão: database/migrations mais as
     *                          pastas migrations dos módulos (app/modules/{modulo}/migrations).
     *                          Com uma pasta informada, só ela é lida.
     */
    public function __construct(?string $path = null)
    {
        $this->repository = new repository();
        $this->path       = $path ?? base_path('database/migrations');
        $this->modules    = $path === null;
    }

    /**
     * Altera a pasta das migrations (só ela passa a ser lida, sem as dos módulos).
     */
    public function set_path(string $path): self
    {
        $this->path    = $path;
        $this->modules = false;

        return $this;
    }

    /**
     * Pastas lidas, na ordem: a principal e as dos módulos.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        $paths = [$this->path];

        if ($this->modules) {
            $modules = \MUCRM\engine\core\kernel::base_path('app/modules');
            $dirs    = glob($modules . '/*/migrations', GLOB_ONLYDIR) ?: [];
            sort($dirs);

            foreach ($dirs as $dir) {
                $paths[] = $dir;
            }
        }

        return $paths;
    }

    /**
     * Ativa o modo de simulação: o SQL vai para as notas e nada é executado nem registrado.
     */
    public function pretend(bool $value = true): self
    {
        $this->pretend = $value;

        return $this;
    }

    /**
     * Mensagens da última execução (migrations executadas, revertidas, SQL simulado).
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * Executa as migrations pendentes (ou os arquivos informados) em um novo lote.
     *
     * @param list<string>|null $files Caminhos dos arquivos; null usa pending().
     * @return list<string> Nomes das migrations executadas.
     * @throws migrator_exception Na primeira migration que falhar.
     */
    public function run(?array $files = null): array
    {
        $this->guard_production();
        $this->repository->ensure_table();

        $files   = $files ?? $this->pending();
        $ran     = [];
        $batch   = $this->repository->get_last_batch_number() + 1;

        if ($files === []) {
            $this->note('Nothing to migrate.');

            return [];
        }

        foreach ($files as $file) {
            $name = $this->migration_name($file);
            $this->note(($this->pretend ? 'Pretending to run: ' : 'Migrating: ') . $name);

            if ($this->pretend) {
                schema::pretend(true);
            }

            try {
                $migration = $this->resolve($file);

                // As tabelas de antes, para anotar no registro as que esta migration criar.
                $before = $this->pretend ? [] : $this->table_map();

                $migration->up();

                if ($this->pretend) {
                    foreach (schema::pretend_sql() as $sql) {
                        $this->note('  ' . $sql);
                    }
                    schema::pretend(false);
                } else {
                    $this->repository->log($name, $batch, $this->new_tables($before, $file));
                }

                $ran[] = $name;
                $this->note(($this->pretend ? 'Pretended: ' : 'Migrated:  ') . $name);
            } catch (\Throwable $e) {
                schema::pretend(false);
                throw new migrator_exception(
                    "Falha ao executar migration [{$name}]: " . $e->getMessage(),
                    (int) $e->getCode(),
                    $e
                );
            }
        }

        return $ran;
    }

    /**
     * Reverte os últimos lotes, executando down() da migration mais recente para a mais antiga.
     *
     * @param int $steps Quantidade de lotes (mínimo 1).
     * @return list<string> Nomes das migrations revertidas.
     * @throws migrator_exception Se o arquivo de uma migration não existir ou down() falhar.
     */
    public function rollback(int $steps = 1): array
    {
        $this->guard_production();
        $this->repository->ensure_table();

        $rolled = [];

        for ($i = 0; $i < max(1, $steps); $i++) {
            $batch = $this->repository->get_last_batch_number();

            if ($batch === 0) {
                if ($rolled === []) {
                    $this->note('Nothing to rollback.');
                }

                break;
            }

            foreach ($this->repository->get_migrations_by_batch($batch) as $name) {
                $file = $this->find_file($name);

                if ($file === null) {
                    throw new migrator_exception("Arquivo da migration [{$name}] não encontrado para rollback.");
                }

                $this->note(($this->pretend ? 'Pretending to rollback: ' : 'Rolling back: ') . $name);

                if ($this->pretend) {
                    schema::pretend(true);
                }

                try {
                    $migration = $this->resolve($file);
                    $migration->down();

                    if ($this->pretend) {
                        foreach (schema::pretend_sql() as $sql) {
                            $this->note('  ' . $sql);
                        }
                        schema::pretend(false);
                    } else {
                        $this->repository->delete($name);
                    }

                    $rolled[] = $name;
                    $this->note(($this->pretend ? 'Pretended rollback: ' : 'Rolled back:  ') . $name);
                } catch (\Throwable $e) {
                    schema::pretend(false);
                    throw new migrator_exception(
                        "Falha no rollback de [{$name}]: " . $e->getMessage(),
                        (int) $e->getCode(),
                        $e
                    );
                }
            }
        }

        return $rolled;
    }

    /**
     * Reverte todos os lotes.
     *
     * @return list<string> Nomes das migrations revertidas.
     */
    public function reset(): array
    {
        $this->guard_production();
        $batches = $this->repository->get_migration_batches();

        if ($batches === []) {
            $this->note('Nothing to rollback.');

            return [];
        }

        $count = count(array_unique(array_values($batches)));

        return $this->rollback($count);
    }

    /**
     * Reverte todos os lotes e executa todas as migrations novamente.
     *
     * @return list<string> Nomes das migrations executadas.
     */
    public function refresh(): array
    {
        $this->reset();

        return $this->run();
    }

    /**
     * Apaga as tabelas que as migrations criaram, apaga o registro de migrations e executa
     * tudo de novo (sem rodar os down()).
     *
     * Cada migration anota no registro as tabelas que criou, com qualquer nome (ver
     * repository). Ficam no banco as tabelas que já existiam antes da migration (ex.: do
     * servidor do jogo, num create_if_not_exists) e as de outros sistemas.
     *
     * @return list<string> Nomes das migrations executadas.
     */
    public function fresh(): array
    {
        $this->guard_production();

        $existing = $this->table_map();

        // Da migration mais recente para a mais antiga e, em cada uma, na ordem inversa da
        // criação: assim as chaves estrangeiras entre as tabelas não atrapalham.
        foreach ($this->repository->get_created_tables() as $migration => $tables) {
            $tables ??= $this->unrecorded_tables($migration);

            foreach (array_reverse($tables) as $table) {
                $key = strtolower($table);

                if (!isset($existing[$key])) {
                    continue;
                }

                $this->note('Dropping: ' . $existing[$key]);

                if (!$this->pretend) {
                    schema::drop_if_exists($existing[$key]);
                }

                unset($existing[$key]);
            }
        }

        if ($existing !== []) {
            $this->note('Kept ' . count($existing) . ' table(s) not created by the migrations: ' . implode(', ', $existing));
        }

        if (!$this->pretend) {
            $this->repository->delete_repository();
        }

        return $this->run();
    }

    /**
     * Situação de cada migration: Ran (executada), Pending (pendente) ou Missing
     * (registrada no banco, mas sem arquivo).
     *
     * @return list<array{name: string, status: string, batch: int|null}>
     */
    public function status(): array
    {
        $this->repository->ensure_table();
        $ran     = $this->repository->get_migration_batches();
        $files   = $this->migration_files();
        $status  = [];

        foreach ($files as $file) {
            $name = $this->migration_name($file);
            $status[] = [
                'name'   => $name,
                'status' => array_key_exists($name, $ran) ? 'Ran' : 'Pending',
                'batch'  => $ran[$name] ?? null,
            ];
        }

        foreach ($ran as $name => $batch) {
            $found = false;

            foreach ($status as $row) {
                if ($row['name'] === $name) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $status[] = [
                    'name'   => $name,
                    'status' => 'Missing',
                    'batch'  => $batch,
                ];
            }
        }

        return $status;
    }

    /**
     * @return list<string> Caminhos absolutos das migrations ainda não executadas.
     */
    public function pending(): array
    {
        $this->repository->ensure_table();
        $ran = $this->repository->get_ran();

        return array_values(array_filter(
            $this->migration_files(),
            fn (string $file): bool => !in_array($this->migration_name($file), $ran, true)
        ));
    }

    /**
     * Arquivos .php de todas as pastas (ver paths()), em ordem do nome do arquivo, que começa
     * pela data: as migrations do app e dos módulos rodam juntas, na ordem em que foram criadas.
     *
     * @return list<string>
     * @throws migrator_exception Se duas pastas tiverem uma migration com o mesmo nome.
     */
    public function migration_files(): array
    {
        $files = [];

        foreach ($this->paths() as $path) {
            if (!is_dir($path)) {
                continue;
            }

            foreach (glob(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                $name = $this->migration_name($file);

                if (isset($files[$name])) {
                    throw new migrator_exception(
                        "Duas migrations com o nome [{$name}]: {$files[$name]} e {$file}. Renomeie uma delas."
                    );
                }

                $files[$name] = $file;
            }
        }

        ksort($files, SORT_STRING);

        return array_values($files);
    }

    /**
     * Tabelas de uma migration registrada antes da coluna created_tables, que não tem as
     * tabelas anotadas. Sem a anotação, contam só as que com certeza são dela: as de
     * schema::create() (que falha se a tabela já existir) e as com prefixo mucrm_. Uma de
     * create_if_not_exists sem o prefixo pode ter vindo de antes (ex.: do jogo) e fica.
     * Um migrate:refresh registra todas de novo, já com as tabelas anotadas.
     *
     * @return list<string>
     */
    private function unrecorded_tables(string $migration): array
    {
        $file = $this->find_file($migration);

        if ($file === null) {
            return [];
        }

        $source = (string) file_get_contents($file);
        $strict = array_map('strtolower', self::created_tables($source, true));

        return array_values(array_filter(
            self::created_tables($source),
            static fn (string $table): bool => strtolower($table) !== strtolower(repository::TABLE)
                && (in_array(strtolower($table), $strict, true) || str_starts_with(strtolower($table), 'mucrm_'))
        ));
    }

    /**
     * Tabelas que surgiram no banco durante a migration, na ordem em que o arquivo as cria
     * (o fresh apaga na ordem inversa).
     *
     * @param array<string, string> $before Tabelas antes da migration (minúsculas => nome).
     * @return list<string>
     */
    private function new_tables(array $before, string $file): array
    {
        $created = array_diff_key($this->table_map(), $before);
        $ordered = [];

        foreach (self::created_tables((string) file_get_contents($file)) as $table) {
            $key = strtolower($table);

            if (isset($created[$key])) {
                $ordered[$key] = $created[$key];
            }
        }

        // As que o arquivo não cria com nome literal (ex.: nome numa variável) vão no fim.
        return array_values($ordered + $created);
    }

    /**
     * Tabelas do banco, sem a de registro das migrations.
     *
     * @return array<string, string> Nome em minúsculas => nome.
     */
    private function table_map(): array
    {
        $map = [];

        foreach ($this->list_tables() as $table) {
            $map[strtolower($table)] = $table;
        }

        unset($map[strtolower(repository::TABLE)]);

        return $map;
    }

    /**
     * Nomes literais passados a schema::create()/create_if_not_exists() em um arquivo PHP.
     *
     * @param bool $onlyCreate Só os de schema::create() (que falha se a tabela já existir).
     * @return list<string>
     */
    private static function created_tables(string $source, bool $onlyCreate = false): array
    {
        $tokens  = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $methods = $onlyCreate ? ['create'] : ['create', 'create_if_not_exists', 'createifnotexists'];
        $tables  = [];

        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || !in_array(strtolower($token[1]), $methods, true)) {
                continue;
            }

            $colon  = $tokens[$i - 1] ?? null;
            $class  = $tokens[$i - 2] ?? null;
            $paren  = $tokens[$i + 1] ?? null;
            $string = $tokens[$i + 2] ?? null;

            $isSchema = is_array($colon) && $colon[0] === T_DOUBLE_COLON
                && is_array($class) && preg_match('/(^|\\\\)schema$/i', $class[1]) === 1;

            if (!$isSchema || $paren !== '(' || !is_array($string) || $string[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            $name = substr($string[1], 1, -1);

            if (preg_match('/^[A-Za-z0-9_]+$/', $name) === 1) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    private function resolve(string $file): migration
    {
        $migration = require $file;

        if (!$migration instanceof migration) {
            throw new migrator_exception(
                "A migration [{$file}] deve retornar uma instância de " . migration::class
            );
        }

        return $migration;
    }

    private function migration_name(string $file): string
    {
        return pathinfo($file, PATHINFO_FILENAME);
    }

    private function find_file(string $name): ?string
    {
        foreach ($this->migration_files() as $file) {
            if ($this->migration_name($file) === $name) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function list_tables(): array
    {
        $driver = (string) config('system.database.default');
        $db     = \MUCRM\engine\database\connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
        } else {
            $rows = $db->select(
                "SELECT TABLE_NAME AS name FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_TYPE = 'BASE TABLE'"
            );
        }

        return array_map(static fn (object $row): string => (string) ($row->name ?? $row->NAME ?? ''), $rows);
    }

    private function guard_production(): void
    {
        // A confirmação para produção (--force) é feita pelo migrate_command.
    }

    private function note(string $message): void
    {
        $this->notes[] = $message;
    }
}
