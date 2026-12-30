<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** RefreshDatabase mengosongkan basis data. Bila konfigurasi ter-cache, phpunit.xml diabaikan dan yang kosong bisa basis data asli. */
    protected function setUpTraits(): array
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Tes dihentikan: basis datanya bukan yang sementara. Jalankan php artisan config:clear, lalu ulangi.');
        }

        return parent::setUpTraits();
    }
}
