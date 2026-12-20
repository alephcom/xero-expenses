<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountRequestRequest;
use App\Mail\AccountRequested;
use App\Models\AccountRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class AccountRequestController extends Controller
{
    public function create(): View
    {
        return view('request-access');
    }

    public function store(StoreAccountRequestRequest $request): RedirectResponse|Response
    {
        $to = config('app.contact_email');
        if (! is_string($to) || $to === '') {
            abort(503);
        }

        $data = $request->validated();
        $email = mb_strtolower($data['email']);

        // A short lock around check-and-insert stops a double submit creating two pending
        // requests. The mail is sent outside it, so a slow mail server holds no lock.
        $accountRequest = Cache::lock('account-request:'.sha1($email), 10)->block(5, function () use ($data, $email): ?AccountRequest {
            if (AccountRequest::query()->pending()->where('email', $email)->exists()) {
                return null;
            }

            return AccountRequest::create([
                'name' => $data['name'],
                'email' => $email,
                'company' => $data['company'] ?? null,
                'message' => $data['message'] ?? null,
            ]);
        });

        // A repeat request while one is pending is ignored; the visitor sees the same confirmation.
        if ($accountRequest !== null) {
            try {
                Mail::to($to)->send(new AccountRequested($accountRequest));
            } catch (\Throwable $e) {
                // Don't leave a request nobody was told about, or a retry would count as a duplicate.
                $accountRequest->delete();

                throw $e;
            }
        }

        return redirect()
            ->route('request-access')
            ->with('status', __('Thanks — your request was received. We will be in touch.'));
    }
}
