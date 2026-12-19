<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateAdmin extends Command
{
    protected $signature = 'admin:create {email} {--name=Admin} {--password=}';

    protected $description = 'Create an admin account for the license API';

    public function handle(): int
    {
        $password = $this->option('password') ?: $this->secret('Password');
        User::updateOrCreate(['email' => $this->argument('email')], ['name' => $this->option('name'), 'password' => $password]);
        $this->info('Admin saved.');

        return self::SUCCESS;
    }
}
