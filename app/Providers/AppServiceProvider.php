<?php

namespace App\Providers;

use App\Models\User;
use App\Support\OrganisationContext;
use App\Support\QueueJobLog;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction()) {
            // Debug pages expose environment values and stack traces.
            if (config('app.debug')) {
                throw new \RuntimeException('APP_DEBUG must be false in production.');
            }

            if (config('services.xero.allow_open_signup')) {
                Log::warning('XERO_ALLOW_OPEN_SIGNUP is enabled: any Xero user can create an account.');
            }
        }

        Gate::define('connect-xero', fn (User $user): bool => $user->canConnectXero());

        QueueJobLog::register();

        // OrganisationContext is static, so a long-running worker would otherwise carry
        // one job's organisation scope into the next job.
        Queue::before(fn () => OrganisationContext::set(null));
        Queue::after(fn () => OrganisationContext::set(null));
        Queue::failing(fn () => OrganisationContext::set(null));
    }
}
