<?php

namespace App\Console\Commands;

use App\Services\AccessManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BootstrapAdmin extends Command
{
    protected $signature = 'stockflow:bootstrap-admin {email : Email of an existing active user}';

    protected $description = 'Promote the first administrator in the local environment only';

    public function handle(AccessManagementService $access): int
    {
        if (! app()->environment('local')) {
            $this->error('This command is restricted to the local environment.');

            return self::FAILURE;
        }

        try {
            $access->bootstrapAdministrator(Str::lower(trim($this->argument('email'))));
        } catch (ValidationException $exception) {
            $this->error(collect($exception->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info('The first administrator has been assigned.');

        return self::SUCCESS;
    }
}
