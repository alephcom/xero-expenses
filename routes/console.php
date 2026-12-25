<?php

use App\Models\InboundEmail;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Mail left waiting by a dead worker is marked failed, so an admin can retry it.
Schedule::call(fn () => InboundEmail::failStale())->everyTenMinutes();

// Assistants rotate access and refresh tokens hourly; clear out the revoked and expired ones.
Schedule::command('passport:purge')->daily()->when(fn (): bool => (bool) config('mcp.enabled'));
