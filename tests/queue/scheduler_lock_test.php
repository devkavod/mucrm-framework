<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\cache\file_cache;
use MUCRM\engine\queue\scheduler_lock;
use PHPUnit\Framework\TestCase;

/**
 * Trava do scheduler: um processo ganha, o outro perde; a chave expira.
 */
class scheduler_lock_test extends TestCase
{
    private file_cache $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new file_cache('phpunit_scheduler');
    }

    public function test_second_acquire_fails_until_release(): void
    {
        $lock = new scheduler_lock($this->store, 30);
        $task = 'MUCRM\\shared\\jobs\\demo_' . uniqid();

        $this->assertTrue($lock->acquire($task));
        $this->assertFalse($lock->acquire($task));

        $lock->release($task);
        $this->assertTrue($lock->acquire($task));
        $lock->release($task);
    }

    public function test_expired_lock_can_be_reacquired(): void
    {
        $lock = new scheduler_lock($this->store, 1);
        $task = 'MUCRM\\shared\\jobs\\expire_' . uniqid();

        $this->assertTrue($lock->acquire($task, 1));
        sleep(2);
        $this->assertTrue($lock->acquire($task, 1));
        $lock->release($task);
    }
}
