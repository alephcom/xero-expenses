<?php

namespace App\Livewire\Admin;

use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Base of every admin page. Admins see counts, account details, statuses and errors, never a customer's
 * expense data: keep amounts, suppliers, file names and email subjects out of these pages.
 *
 * Organisation-scoped models need withoutGlobalScopes() here, as web requests otherwise see none.
 */
#[Layout('layouts.app')]
abstract class AdminPage extends Component
{
    public ?string $successMessage = null;

    /** Runs on the first load and on every later Livewire request. */
    public function boot(): void
    {
        Gate::authorize('admin');
    }
}
