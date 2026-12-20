<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SetGlobalAdminCommand extends Command
{
    protected $signature = 'users:admin {email : Email of an existing user} {--revoke : Remove global admin instead of granting it}';

    protected $description = 'Grant or revoke global admin (reviews public account requests)';

    public function handle(): int
    {
        $user = User::query()->whereRaw('LOWER(email) = ?', [strtolower((string) $this->argument('email'))])->first();
        if ($user === null) {
            $this->error('No user with that email. They must sign in once first.');

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();
        $this->info($user->is_admin ? "{$user->email} is now a global admin." : "{$user->email} is no longer a global admin.");

        return self::SUCCESS;
    }
}
