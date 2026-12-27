<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SyncXeroReviewerAccessJob;
use App\Models\AppSetting;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Xero\XeroSsoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class XeroSsoController extends Controller
{
    public function redirect(Request $request, XeroSsoService $sso): RedirectResponse
    {
        $state = Str::random(40);
        $nonce = Str::random(40);
        $pkce = XeroSsoService::newPkcePair();
        $request->session()->put([
            'xero_sso_state' => $state,
            'xero_sso_nonce' => $nonce,
            'xero_sso_code_verifier' => $pkce['verifier'],
        ]);

        return redirect()->away($sso->authorizationUrl($state, $nonce, $pkce['challenge']));
    }

    public function callback(Request $request, XeroSsoService $sso): RedirectResponse
    {
        $expected = $request->session()->pull('xero_sso_state');
        $nonce = (string) $request->session()->pull('xero_sso_nonce', '');
        $verifier = $request->session()->pull('xero_sso_code_verifier');
        if ($expected === null || ! hash_equals((string) $expected, $request->string('state')->toString())) {
            abort(403, 'Invalid OAuth state.');
        }

        try {
            $tokens = $sso->exchangeCode($request->string('code')->toString(), is_string($verifier) ? $verifier : null);
        } catch (Throwable) {
            return redirect()->route('login')->withErrors(['xero' => __('Could not complete sign-in with Xero. Please try again.')]);
        }

        $idToken = $tokens['id_token'] ?? null;
        if (! is_string($idToken) || $idToken === '') {
            return redirect()->route('login')->withErrors(['xero' => __('Xero did not return an identity token. Check SSO scopes include openid.')]);
        }

        try {
            $claims = $sso->verifyIdToken($idToken, $nonce);
        } catch (Throwable) {
            return redirect()->route('login')->withErrors(['xero' => __('Could not validate sign-in with Xero. Please try again.')]);
        }

        $user = User::query()->where('xero_sub', $claims['sub'])->first();

        if ($user === null) {
            $byEmail = User::query()->whereRaw('LOWER(email) = ?', [Str::lower($claims['email'])])->first();
            if ($byEmail !== null) {
                if ($byEmail->xero_sub !== null && $byEmail->xero_sub !== $claims['sub']) {
                    return redirect()->route('login')->withErrors([
                        'xero' => __('This email is already linked to a different Xero account.'),
                    ]);
                }
                $user = $byEmail;
            }
        }

        if ($user?->isSuspended()) {
            $request->session()->forget('post_sso_invitation_plain');

            return redirect()->route('login')->withErrors(['xero' => __('Your access has been suspended.')]);
        }

        if ($user === null) {
            if (! $this->canProvisionNewUserViaSso($request, $claims['email'])) {
                return redirect()->route('login')->withErrors(['xero' => $this->signupRefusedMessage($request, $claims['email'])]);
            }

            $user = User::query()->create([
                'name' => $claims['name'],
                'email' => $claims['email'],
                'xero_sub' => $claims['sub'],
                'password' => null,
                'email_verified_at' => now(),
            ]);
        } else {
            // The stored email must always be the one Xero just verified: invitations and reviewer
            // auto-access are granted by email. If another account already holds it, refuse sign-in
            // rather than keep an address the id_token no longer asserts (or hit the unique index).
            $emailTaken = User::query()
                ->whereRaw('LOWER(email) = ?', [Str::lower($claims['email'])])
                ->whereKeyNot($user->id)
                ->exists();
            if ($emailTaken) {
                $request->session()->forget('post_sso_invitation_plain');

                return redirect()->route('login')->withErrors([
                    'xero' => __('Your Xero email address is already used by another account here. Contact an administrator to merge or update the accounts.'),
                ]);
            }

            $user->forceFill([
                'name' => $claims['name'],
                'email' => $claims['email'],
                'xero_sub' => $claims['sub'],
                'email_verified_at' => now(),
            ])->save();
        }

        Auth::login($user, remember: (bool) config('services.xero.sso.remember'));
        $request->session()->regenerate();

        $invitationRedirect = $this->tryCompleteInvitationAfterSso($request, $user);

        if (Auth::check()) {
            SyncXeroReviewerAccessJob::dispatch($user->id);
        }

        if ($invitationRedirect !== null) {
            return $invitationRedirect;
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function canProvisionNewUserViaSso(Request $request, string $email): bool
    {
        if (AppSetting::openSignup()) {
            // Logged per sign-up rather than at boot, which would repeat on every request.
            Log::warning('Account created via open Xero sign-up.');

            return true;
        }

        if (User::query()->count() === 0) {
            // Anyone could otherwise claim a fresh, publicly reachable deployment by signing in first.
            $bootstrap = config('services.xero.bootstrap_email');
            if (is_string($bootstrap) && $bootstrap !== '') {
                return Str::lower($bootstrap) === Str::lower($email);
            }

            return app()->environment('local', 'testing');
        }

        $plain = $request->session()->get('post_sso_invitation_plain');
        if (! is_string($plain) || $plain === '') {
            return false;
        }

        // Only the invited address may create an account from an invitation link.
        $invitation = Invitation::findValidByPlainToken($plain);

        return $invitation !== null && Str::lower($invitation->email) === Str::lower($email);
    }

    /** Tells an invitee what went wrong, rather than only that sign-ups are closed. */
    private function signupRefusedMessage(Request $request, string $email): string
    {
        $plain = $request->session()->get('post_sso_invitation_plain');
        if (is_string($plain) && $plain !== '') {
            $invitation = Invitation::findValidByPlainToken($plain);
            if ($invitation === null) {
                return __('That invitation is no longer valid. Ask for a new one.');
            }

            if (Str::lower($invitation->email) !== Str::lower($email)) {
                return __('Your invitation was sent to :invited, but Xero signed you in as :signed. Ask for a new invitation to :signed, or sign in to Xero with :invited.', [
                    'invited' => $invitation->email,
                    'signed' => $email,
                ]);
            }
        }

        return __('New sign-ups are disabled for this application. If you were invited, open the link in your invitation email. Otherwise, contact an administrator.');
    }

    private function tryCompleteInvitationAfterSso(Request $request, User $user): ?RedirectResponse
    {
        $plain = $request->session()->pull('post_sso_invitation_plain');
        if (! is_string($plain) || $plain === '') {
            return null;
        }

        $invitation = Invitation::findValidByPlainToken($plain);
        if ($invitation === null) {
            return redirect()->route('dashboard')->with('status', __('That invitation is no longer valid.'));
        }

        if (strtolower($user->email) !== strtolower($invitation->email)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'xero' => __('Sign in with the Xero account that uses :email.', ['email' => $invitation->email]),
            ]);
        }

        $invitation->acceptFor($user);

        return redirect()
            ->route('dashboard')
            ->with('status', $invitation->organisation === null
                ? __('Your account is ready. Connect Xero to add your organisation.')
                : __('You joined :org.', ['org' => $invitation->organisation->name]));
    }
}
