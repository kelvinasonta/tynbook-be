<?php

namespace Tests;

use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        foreach ([
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        parent::setUp();

        if (! app()->environment('testing') || config('database.default') !== 'sqlite') {
            throw new \RuntimeException(
                'Refusing to run tests against non-sqlite database connection: '.config('database.default')
            );
        }

        TenantDatabaseManager::resetTestingTenants();
    }
}
