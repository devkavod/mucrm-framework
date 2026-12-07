<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\schema\schema;

/**
 * Executa as migrations e registra o que já rodou na tabela mucrm_migrations,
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
                $migration->up();

                if ($this->pretend) {
                    foreach (schema::pretend_sql() as $sql) {
                        $this->note('  ' . $sql);
                    }
                    schema::pretend(false);
                } else {
                    $this->repository->log($name, $batch);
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
     * Exclui as tabelas criadas pelas migrations do MUCRM (ver owned_tables()), apaga o
     * registro de migrations e executa tudo de novo. Tabelas de outros sistemas são mantidas.
     *
     * @return list<string> Nomes das migrations executadas.
     */
    public function fresh(): array
    {
        $this->guard_production();

        // O banco pode ser compartilhado com o servidor MU Online e outros sistemas:
        // só são excluídas tabelas comprovadamente criadas pelas migrations do MUCRM.
        $existing = [];

        foreach ($this->list_tables() as $table) {
            $existing[strtolower($table)] = $table;
        }

        unset($existing[strtolower(repository::TABLE)]);

        // Ordem inversa da criação, para respeitar chaves estrangeiras entre as tabelas.
        foreach (array_reverse($this->owned_tables()) as $table) {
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

        if ($existing !== []) {
            $this->note('Kept ' . count($existing) . ' table(s) not created by MUCRM migrations.');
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
     * Tabelas que pertencem comprovadamente às migrations do MUCRM, na ordem de criação.
     *
     * Os arquivos são analisados com o tokenizer, SEM executar o código das migrations.
     * Conta como pertencente a tabela que:
     *  - é criada por schema::create()/create_if_not_exists() com nome literal; e
     *  - tem o prefixo mucrm_.
     * Tabelas sem o prefixo (ex.: CashShopData, PcPointData, users) são criadas com
     * create_if_not_exists e podem já existir no banco do jogo antes do MUCRM — a
     * propriedade não é comprovável, então nunca entram nesta lista.
     *
     * @return list<string>
     */
    public function owned_tables(): array
    {
        $tables = [];

        foreach ($this->migration_files() as $file) {
            foreach (self::created_tables((string) file_get_contents($file)) as $table) {
                $key = strtolower($table);

                if (str_starts_with($key, 'mucrm_') && $key !== strtolower(repository::TABLE)) {
                    $tables[$key] = $table;
                }
            }
        }

        return array_values($tables);
    }

    /**
     * Nomes literais passados a schema::create()/create_if_not_exists() em um arquivo PHP.
     *
     * @return list<string>
     */
    private static function created_tables(string $source): array
    {
        $tokens  = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $methods = ['create', 'create_if_not_exists', 'createifnotexists'];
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
