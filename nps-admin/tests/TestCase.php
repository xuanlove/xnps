<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // M10：拒绝在真实业务库上执行 RefreshDatabase 等破坏性测试
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if ($connection === 'sqlite' && $database !== ':memory:') {
            throw new \RuntimeException("Refusing to run tests against non-memory sqlite database: {$database}");
        }
        if (in_array($connection, ['mysql', 'mariadb'], true) && ! str_ends_with($database, '_test') && $database !== 'testing') {
            throw new \RuntimeException("Refusing to run tests against non-test database: {$database}");
        }
    }
}
