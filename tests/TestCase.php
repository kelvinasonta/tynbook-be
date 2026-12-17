<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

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
            'FILESYSTEM_DISK' => 'local',
            'FILESYSTEM_PUBLIC_DISK' => 'public',
            'FILESYSTEM_PRIVATE_DISK' => 'local',
        ] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        if (! app()->environment('testing') || config('database.default') !== 'sqlite') {
            throw new \RuntimeException(
                'Refusing to run tests against non-sqlite database connection: '.config('database.default')
            );
        }

        TenantDatabaseManager::resetTestingTenants();
    }
}
