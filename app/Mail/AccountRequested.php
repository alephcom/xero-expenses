<?php

namespace App\Mail;

use App\Models\AccountRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public AccountRequest $accountRequest) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: config('app.name').' — '.__('Account request'),
            replyTo: [
                new Address($this->accountRequest->email, $this->accountRequest->name),
            ],
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.account-requested');
    }
}
