<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/models/orm_models.php';

/**
 * Base dos testes de relacionamentos.
 *
 * boot($driver) cria um SQLite em memória que se apresenta como MySQL ou
 * SQL Server (fake_pdo), registra-o como 'db' no container (os models usam
 * container::get('db')) e popula as tabelas de teste.
 *
 * Observação: has_one/belongs_to lazy usam first(), que no SQL Server vira
 * SELECT TOP 1 — sintaxe que o SQLite não executa. Esses casos rodam só com a
 * gramática MySQL; o restante roda nas duas.
 */
abstract class orm_case extends TestCase
{
    protected fake_pdo $pdo;

    public static function drivers(): array
    {
        return ['mysql' => ['mysql'], 'sqlsrv' => ['sqlsrv']];
    }

    protected function boot(string $driver = 'mysql'): fake_pdo
    {
        $this->pdo = new fake_pdo($driver);
        container::set('db', $this->pdo);

        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER, bio TEXT)');
        $this->pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, active INTEGER)');
        $this->pdo->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $this->pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE role_user (id INTEGER PRIMARY KEY, user_id INTEGER, role_id INTEGER, level INTEGER)');
        $this->pdo->exec('CREATE TABLE accounts (account_code TEXT PRIMARY KEY, account_name TEXT)');
        $this->pdo->exec('CREATE TABLE contacts (Name TEXT PRIMARY KEY, AccountID TEXT COLLATE NOCASE, Credit INTEGER)');
        $this->pdo->exec('CREATE TABLE contacts_binary (Name TEXT PRIMARY KEY, AccountID TEXT, Credit INTEGER)');
        $this->pdo->exec('CREATE TABLE contacts_padded (Name TEXT PRIMARY KEY, AccountID TEXT COLLATE RTRIM, Credit INTEGER)');

        $this->pdo->exec("INSERT INTO users VALUES (1, 'Ana'), (2, 'Bia'), (3, 'Caio')");
        $this->pdo->exec("INSERT INTO profiles VALUES (1, 1, 'bio ana'), (2, 2, 'bio bia')");
        $this->pdo->exec("INSERT INTO posts VALUES (1, 1, 'A1', 1), (2, 1, 'A2', 0), (3, 2, 'B1', 1)");
        $this->pdo->exec("INSERT INTO comments VALUES (1, 1, 'c1'), (2, 1, 'c2'), (3, 3, 'c3')");
        $this->pdo->exec("INSERT INTO roles VALUES (1, 'admin'), (2, 'mod'), (3, 'vip')");
        // ids da pivô diferentes dos ids de roles: detecta o "id" da pivô sobrescrevendo o do role.
        $this->pdo->exec('INSERT INTO role_user VALUES (10, 1, 1, 5), (11, 1, 3, 1), (12, 2, 2, 2)');
        $this->pdo->exec("INSERT INTO accounts VALUES ('admin', 'Admin'), ('partner', 'Partner'), ('guest', 'Guest')");

        foreach (['contacts', 'contacts_binary'] as $table) {
            $this->pdo->exec("INSERT INTO {$table} VALUES ('MariaLima', 'ADMIN', 400), ('Elisa', 'admin', 300), ('Karina', 'partner', 200)");
        }

        $this->pdo->exec("INSERT INTO contacts_padded VALUES ('Pad', 'admin   ', 100), ('Karina', 'partner', 200)");

        $this->pdo->reset_statements();

        return $this->pdo;
    }

    protected function tearDown(): void
    {
        model::strict_mode(false);
    }

    /** Executa $callback e devolve quantas consultas ele fez. */
    protected function count_queries(callable $callback): int
    {
        $this->pdo->reset_statements();
        $callback();

        return $this->pdo->reset_statements();
    }

    protected function names(iterable $models, string $column = 'name'): array
    {
        $names = [];

        foreach ($models as $model) {
            $names[] = $model->get_attributes()[$column] ?? null;
        }

        return $names;
    }
}
