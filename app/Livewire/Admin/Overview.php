<?php

namespace App\Livewire\Admin;

use App\Models\AccountRequest;
use App\Models\AppSetting;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroConnection;
use Illuminate\Contracts\View\View;

class Overview extends AdminPage
{
    public function render(): View
    {
        $since = now()->subDays(30);

        return view('livewire.admin.overview', [
            'stats' => [
                __('Customers (organisations)') => Organisation::query()->count(),
                __('New customers, last 30 days') => Organisation::query()->where('created_at', '>=', $since)->count(),
                __('Suspended customers') => Organisation::query()->whereNotNull('suspended_at')->count(),
                __('Users') => User::query()->count(),
                __('New users, last 30 days') => User::query()->where('created_at', '>=', $since)->count(),
                __('Signed in, last 30 days') => User::query()->where('last_login_at', '>=', $since)->count(),
                __('Pending access requests') => AccountRequest::query()->pending()->count(),
                __('Xero connections to reconnect') => XeroConnection::withoutGlobalScopes()->whereNotNull('reauthorization_required_at')->count(),
            ],
            'openSignup' => AppSetting::openSignup(),
        ]);
    }
}
