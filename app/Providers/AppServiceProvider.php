<?php

namespace App\Providers;

use Anthropic\Client;
use App\Http\Middleware\HoldAssistantConnectionLock;
use App\Models\User;
use App\Services\Documents\DocumentStore;
use App\Support\OrganisationContext;
use App\Support\QueueJobLog;
use Carbon\CarbonInterval;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A singleton so tests can swap the transport. One retry here; the job handles longer outages.
        $this->app->singleton(Client::class, fn () => new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: ['maxRetries' => 1, 'transporter' => new GuzzleClient(['timeout' => 120])],
        ));

        // Assistants only use the authorization code flow; no other grant or route is needed.
        Passport::$deviceCodeGrantEnabled = false;

        config(['passport.middleware' => [HoldAssistantConnectionLock::class]]);

        if (! config('mcp.enabled')) {
            Passport::ignoreRoutes();
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire's default upload limit (12 MB) is below the largest document we accept.
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.DocumentStore::MAX_KILOBYTES]]);

        // Debug pages expose environment values and stack traces.
        if ($this->app->isProduction() && config('app.debug')) {
            throw new \RuntimeException('APP_DEBUG must be false in production.');
        }

        Gate::define('connect-xero', fn (User $user): bool => $user->canConnectXero());

        Gate::define('admin', fn (User $user): bool => (bool) $user->is_admin && ! $user->isSuspended());
        Gate::define('review-account-requests', fn (User $user): bool => Gate::forUser($user)->allows('admin'));

        // Also fires when a "remember me" cookie signs someone back in.
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
                session()->put('session_version', (int) $event->user->session_version);
            }
        });

        Passport::tokensExpireIn(CarbonInterval::minutes((int) config('mcp.access_token_minutes')));
        Passport::refreshTokensExpireIn(CarbonInterval::days((int) config('mcp.refresh_token_days')));
        Passport::authorizationView('mcp.authorize');

        QueueJobLog::register();

        // OrganisationContext is static, so a long-running worker would otherwise carry
        // one job's organisation scope into the next job.
        Queue::before(fn () => OrganisationContext::set(null));
        Queue::after(fn () => OrganisationContext::set(null));
        Queue::failing(fn () => OrganisationContext::set(null));
    }
}
