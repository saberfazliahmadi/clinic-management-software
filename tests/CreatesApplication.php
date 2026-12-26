<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use RuntimeException;

trait CreatesApplication
{
    /**
     * Crea XXtes the application.
     *
     * @return   \Illuminate\Foundation\Application CCCCCC
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        $this->refuseToRunOnARealDatabase($app['config']);

        return $app;
    }

    /**
     * Tests rebuild the whole schema, so they must never reach a real database.
     */
    private function refuseToRunOnARealDatabase($config)
    {
        $connection = $config->get('database.connections.'.$config->get('database.default'));

        if ($connection['driver'] !== 'sqlite' || $connection['database'] !== ':memory:' || ! empty($connection['url'])) {
            throw new RuntimeException('Tests must run on in-memory SQLite. Check the database lines in phpunit.xml.');
        }
    }
}
