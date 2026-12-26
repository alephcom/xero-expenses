<?php

use App\Http\Controllers\AccountRequestController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DocumentFileController;
use App\Http\Controllers\Xero\XeroCallbackController;
use App\Http\Controllers\XeroOAuthController;
use App\Livewire\Admin;
use App\Livewire\Org\DocumentInbox;
use App\Livewire\Org\ExpenseLineReview;
use App\Livewire\Org\InboundEmailSettings;
use App\Queries\ExpenseReview\OrganisationExpenseTotalsQuery;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/contact', [ContactController::class, 'create'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('contact.store');

Route::middleware('guest')->group(function (): void {
    Route::get('/request-access', [AccountRequestController::class, 'create'])->name('request-access');
    Route::post('/request-access', [AccountRequestController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('request-access.store');
});

Route::get('/dashboard', function () {
    $user = auth()->user();
    $organisations = $user->organisations()->orderBy('name')->get();
    $canConnectXero = $user->canConnectXero();
    $organisationExpenseTotals = app(OrganisationExpenseTotalsQuery::class)
        ->forOrganisationIds($organisations->whereNull('suspended_at')->pluck('id')->all());

    return view('dashboard', [
        'organisations' => $organisations,
        'canConnectXero' => $canConnectXero,
        'organisationExpenseTotals' => $organisationExpenseTotals,
    ]);
})->middleware(['auth'])->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Route::middleware(['auth'])->group(function (): void {
    Route::get('/xero/redirect', [XeroOAuthController::class, 'redirect'])
        ->middleware('throttle:60,1')
        ->name('xero.redirect');
    Route::get('/orgs/{organisation}/expenses', ExpenseLineReview::class)
        ->middleware('org.member')
        ->name('orgs.expenses');

    Route::middleware('org.member')->prefix('/orgs/{organisation}/documents')->group(function (): void {
        Route::get('/', DocumentInbox::class)->name('orgs.documents');
        Route::get('/{document}', DocumentInbox::class)->name('orgs.documents.show');
        Route::get('/{document}/file', DocumentFileController::class)->name('orgs.documents.file');
    });

    Route::get('/orgs/{organisation}/email', InboundEmailSettings::class)
        ->middleware('org.member')
        ->name('orgs.email');
});

// Global admins only. Each page checks again on every Livewire request.
Route::middleware(['auth', 'can:admin'])->prefix('/admin')->name('admin.')->group(function (): void {
    Route::get('/', Admin\Overview::class)->name('overview');
    Route::get('/organisations', Admin\Organisations::class)->name('organisations');
    Route::get('/users', Admin\Users::class)->name('users');
    Route::get('/access', Admin\Access::class)->name('access');
    Route::get('/health', Admin\Health::class)->name('health');
    Route::get('/activity', Admin\Activity::class)->name('activity');
});

Route::get('/xero/callback', XeroCallbackController::class)
    ->middleware('throttle:20,1')
    ->name('xero.callback');

require __DIR__.'/auth.php';
