<?php

namespace App\Http\Middleware;

use App\Enums\OrganisationMembershipSource;
use App\Jobs\SyncXeroReviewerAccessJob;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Memberships granted by Sign in with Xero are rechecked at sign-in, but an assistant's tokens can be
 * refreshed for months without one. Queue the same recheck while the assistant is in use.
 */
class RecheckXeroAccessForMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();

        $hasXeroGrantedAccess = $user->organisations()
            ->wherePivot('source', OrganisationMembershipSource::XeroSso->value)
            ->exists();

        if ($hasXeroGrantedAccess
            && Cache::add('mcp-xero-access-recheck:'.$user->id, true, now()->addHours((int) config('mcp.xero_access_recheck_hours')))) {
            SyncXeroReviewerAccessJob::dispatch($user->id);
        }

        return $next($request);
    }
}
