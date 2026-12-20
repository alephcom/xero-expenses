<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountRequestRequest;
use App\Mail\AccountRequested;
use App\Models\AccountRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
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

        // A repeat request from the same address while one is pending is
        // ignored, and the visitor sees the same confirmation either way.
        $accountRequest = AccountRequest::query()
            ->where('email', $email)
            ->whereNull('handled_at')
            ->first();

        if ($accountRequest === null) {
            // The send sits inside the transaction so a mail failure rolls the row back,
            // and the visitor's retry isn't mistaken for a duplicate of an unnotified request.
            DB::transaction(function () use ($data, $email, $to): void {
                $accountRequest = AccountRequest::create([
                    'name' => $data['name'],
                    'email' => $email,
                    'company' => $data['company'] ?? null,
                    'message' => $data['message'] ?? null,
                ]);

                Mail::to($to)->send(new AccountRequested($accountRequest));
            });
        }

        return redirect()
            ->route('request-access')
            ->with('status', __('Thanks — your request was received. We will be in touch.'));
    }
}
