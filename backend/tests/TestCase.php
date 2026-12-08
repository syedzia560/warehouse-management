<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = config('database.default');
        $database = (string) config('database.connections.'.$connection.'.database');
        if ($connection === 'pgsql' && ! str_ends_with($database, '_test') && ! str_ends_with($database, '_e2e')) {
            throw new \RuntimeException('Tests require a disposable PostgreSQL database ending in _test or _e2e; application databases are forbidden.');
        }
        if ($connection === 'sqlite' && $database !== ':memory:') {
            throw new \RuntimeException('SQLite tests must use :memory:; application database files are forbidden.');
        }

        return $app;
    }
}
