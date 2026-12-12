<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\database\connection;
use PHPUnit\Framework\TestCase;

/**
 * Callbacks após commit: rodam no commit, somem no rollback.
 */
class after_commit_test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        connection::flush();
        $pdo = new \PDO('sqlite::memory:');
        connection::swap_for_test($pdo);
    }

    protected function tearDown(): void
    {
        connection::flush();
        parent::tearDown();
    }

    public function test_runs_immediately_outside_transaction(): void
    {
        $ran = false;
        connection::after_commit(static function () use (&$ran): void {
            $ran = true;
        });

        $this->assertTrue($ran);
    }

    public function test_runs_after_commit(): void
    {
        $db  = connection::get_instance();
        $ran = false;

        $db->beginTransaction();
        connection::after_commit(static function () use (&$ran): void {
            $ran = true;
        });
        $this->assertFalse($ran);
        $db->commit();
        $this->assertTrue($ran);
    }

    public function test_discarded_on_rollback(): void
    {
        $db  = connection::get_instance();
        $ran = false;

        $db->beginTransaction();
        connection::after_commit(static function () use (&$ran): void {
            $ran = true;
        });
        $db->rollBack();
        $this->assertFalse($ran);
    }
}
