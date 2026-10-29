<?php

namespace Tests;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits(): array
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'stockflow_testing') {
            throw new \RuntimeException('Database tests require PostgreSQL stockflow_testing.');
        }

        if ($connection->selectOne('SELECT current_database() AS name')->name !== 'stockflow_testing') {
            throw new \RuntimeException('The connected database is not stockflow_testing.');
        }

        return parent::setUpTraits();
    }

    protected function administrator(): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        return User::factory()->administrator()->create();
    }

    /** @return array{Authorization: string} */
    protected function tokenHeaders(string $token): array
    {
        app('auth')->forgetGuards();

        return ['Authorization' => 'Bearer '.$token];
    }

    /** @return array{Authorization: string} */
    protected function bearerHeaders(User $user): array
    {
        return $this->tokenHeaders($user->createToken('test')->plainTextToken);
    }
}
