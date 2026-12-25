<?php

namespace Tests\Feature\Org;

use App\Jobs\ProcessInboundEmailJob;
use App\Livewire\Org\DocumentInbox;
use App\Livewire\Org\InboundEmailSettings;
use App\Models\AllowedSender;
use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\InboundAddress;
use App\Models\InboundEmail;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\InboundEmail\HtmlText;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class InboundEmailTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private const PASS = 'mx.cloudflare.net; dmarc=pass header.from=example.com; spf=pass smtp.mailfrom=example.com';

    private User $admin;

    private Organisation $org;

    private InboundAddress $address;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::DISK);
        config([
            'services.inbound_email.domain' => 'in.example.test',
            'services.inbound_email.secrets' => ['secret', null],
            'services.anthropic.key' => null,
        ]);

        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->org = Organisation::create(['name' => 'Acme', 'slug' => 'acme', 'xero_tenant_id' => (string) Str::uuid()]);
        $this->org->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->address = InboundAddress::rotate($this->org);
    }

    /** @param list<array{0: string, 1: string, 2: string, 3?: string}> $attachments name, type, contents, disposition */
    private function mime(array $attachments = [], string $text = 'See attached.', string $from = 'admin@example.com', ?string $auth = self::PASS, ?string $id = null): string
    {
        $headers = ($auth === null ? '' : "Authentication-Results: $auth\r\n")
            ."From: Someone <$from>\r\nTo: x@in.example.test\r\nSubject: Fwd: Receipt\r\nMessage-ID: <".($id ?? Str::uuid())."@example.com>\r\n"
            ."MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n";
        $body = "--b\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$text\r\n";

        foreach ($attachments as $attachment) {
            [$name, $type, $contents] = $attachment;
            $disposition = $attachment[3] ?? 'attachment';
            $body .= "--b\r\nContent-Type: $type; name=\"$name\"\r\nContent-Disposition: $disposition; filename=\"$name\"\r\n"
                ."Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($contents));
        }

        return $headers.$body."--b--\r\n";
    }

    private function deliver(string $raw, ?string $key = null, ?string $to = null, string $secret = 'secret', int $age = 0, string $envelope = 'admin@example.com'): TestResponse
    {
        $key ??= 'pending/'.Str::uuid().'.eml';
        $to ??= $this->address->address();
        $time = (string) (now()->getTimestamp() - $age);
        $signature = hash_hmac('sha256', implode("\n", [$time, $key, $envelope, $to, hash('sha256', $raw)]), $secret);

        return $this->call('POST', '/webhooks/inbound-email', server: [
            'CONTENT_TYPE' => 'message/rfc822',
            'HTTP_X_INBOUND_TIMESTAMP' => $time,
            'HTTP_X_INBOUND_KEY' => $key,
            'HTTP_X_INBOUND_FROM' => $envelope,
            'HTTP_X_INBOUND_TO' => $to,
            'HTTP_X_INBOUND_SIGNATURE' => $signature,
        ], content: $raw);
    }

    private function email(): InboundEmail
    {
        return InboundEmail::withoutGlobalScopes()->latest('id')->firstOrFail();
    }

    private function documents(): int
    {
        return Document::withoutGlobalScopes()->count();
    }

    public function test_an_attachment_from_a_member_becomes_a_document(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]))->assertOk();

        $document = Document::withoutGlobalScopes()->sole();
        $this->assertSame($this->org->id, $document->organisation_id);
        $this->assertSame(Document::SOURCE_EMAIL, $document->source);
        $this->assertSame('receipt.pdf', $document->original_filename);
        $this->assertNull($document->uploaded_by);
        $this->assertSame(DocumentEvent::EMAILED, DocumentEvent::withoutGlobalScopes()->sole()->event);
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_binary_attachments_are_stored_byte_for_byte(): void
    {
        $contents = self::PDF."\x00\xE9\xFF\r\n\x80";

        $this->deliver($this->mime([['receipt.pdf', 'application/pdf; charset=iso-8859-1', $contents]]));

        $document = Document::withoutGlobalScopes()->sole();
        $this->assertSame(hash('sha256', $contents), $document->sha256);
    }

    public function test_a_bad_or_old_signature_is_refused(): void
    {
        $raw = $this->mime();

        $this->deliver($raw, secret: 'wrong')->assertUnauthorized();
        $this->deliver($raw, age: 600)->assertUnauthorized();
        $this->assertSame(0, InboundEmail::withoutGlobalScopes()->count());

        config(['services.inbound_email.secrets' => ['new', 'secret']]);
        $this->deliver($raw)->assertOk();
    }

    public function test_the_webhook_is_off_without_a_secret(): void
    {
        config(['services.inbound_email.secrets' => [null, null]]);

        $this->deliver($this->mime())->assertNotFound();
    }

    public function test_the_same_delivery_is_processed_once(): void
    {
        $raw = $this->mime([['receipt.pdf', 'application/pdf', self::PDF]]);

        $this->deliver($raw, 'pending/a.eml')->assertOk();
        $this->deliver($raw, 'pending/a.eml')->assertOk()->assertJson(['status' => 'already_received']);

        $this->assertSame(1, InboundEmail::withoutGlobalScopes()->count());
        $this->assertCount(1, Storage::disk(Document::DISK)->files('inbound'));
    }

    public function test_replaced_addresses_no_longer_work(): void
    {
        $old = $this->address->address();
        InboundAddress::rotate($this->org);

        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]), to: $old)->assertOk();

        $this->assertNull($this->email()->organisation_id);
        $this->assertSame(InboundEmail::STATUS_DISCARDED, $this->email()->status);
        $this->assertSame(0, $this->documents());
    }

    public function test_unverified_and_unknown_senders_are_held(): void
    {
        $file = [['receipt.pdf', 'application/pdf', self::PDF]];
        $held = [
            'no results' => $this->mime($file, auth: null),
            'dmarc fail' => $this->mime($file, auth: 'mx.cloudflare.net; dmarc=fail header.from=example.com'),
            'another server' => $this->mime($file, auth: 'evil.test; dmarc=pass header.from=example.com'),
            'passed for another domain' => $this->mime($file, auth: 'mx.cloudflare.net; dmarc=pass header.from=evil.test'),
            'stranger' => $this->mime($file, from: 'stranger@example.com'),
            'forged second header' => $this->mime($file, auth: "mx.cloudflare.net; dmarc=none\r\nAuthentication-Results: ".self::PASS),
        ];

        foreach ($held as $case => $raw) {
            $this->deliver($raw, envelope: 'bounce@other.test')->assertOk();
            $this->assertSame(InboundEmail::STATUS_HELD, $this->email()->status, $case);
        }

        $this->assertSame(0, $this->documents());
    }

    public function test_allowed_domains_and_envelope_senders_are_accepted(): void
    {
        AllowedSender::create(['organisation_id' => $this->org->id, 'value' => 'shop.test']);

        $this->deliver($this->mime([['a.pdf', 'application/pdf', self::PDF]], from: 'bills@shop.test', auth: 'mx.cloudflare.net; dmarc=pass header.from=shop.test'));
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);

        $this->deliver(
            $this->mime([['b.pdf', 'application/pdf', self::PDF.'b']], from: 'x@unknown.test', auth: 'mx.cloudflare.net; spf=pass smtp.mailfrom=fwd@shop.test'),
            envelope: 'fwd@shop.test',
        );
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_admin_can_accept_a_held_message(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]], auth: null));

        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->assertSee('Held')
            ->call('toggle', $this->email()->id)
            ->assertSee('See attached.')
            ->call('accept', $this->email()->id)
            ->assertSee('Processed');

        $this->assertSame(1, $this->documents());
        $this->assertSame($this->admin->id, $this->email()->released_by);
    }

    public function test_only_admins_manage_email(): void
    {
        $reviewer = User::factory()->create();
        $this->org->users()->attach($reviewer->id, ['role' => 'reviewer']);

        $this->actingAs($reviewer)->get(route('orgs.email', $this->org))->assertForbidden();
        $this->actingAs($this->admin)->get(route('orgs.email', $this->org))->assertOk()->assertSee($this->address->address());

        Livewire::actingAs($reviewer)
            ->test(DocumentInbox::class, ['organisation' => $this->org])
            ->assertSee($this->address->address())
            ->assertDontSee('Email settings');
    }

    public function test_admin_cannot_act_on_another_organisations_message(): void
    {
        $this->deliver($this->mime(auth: null));
        $other = Organisation::create(['name' => 'Other', 'slug' => 'other', 'xero_tenant_id' => (string) Str::uuid()]);
        $other->users()->attach($this->admin->id, ['role' => 'admin']);

        $component = Livewire::actingAs($this->admin)->test(InboundEmailSettings::class, ['organisation' => $other]);

        try {
            $component->call('discard', $this->email()->id);
            $this->fail('Another organisation’s message was found.');
        } catch (ModelNotFoundException) {
        }

        $this->assertSame(InboundEmail::STATUS_HELD, $this->email()->status);
    }

    public function test_senders_are_validated(): void
    {
        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->set('sender', 'not a domain')->call('addSender')->assertHasErrors('sender')
            ->set('sender', '@Shop.Test')->call('addSender')->assertHasNoErrors();

        $this->assertSame(['shop.test'], AllowedSender::withoutGlobalScopes()->pluck('value')->all());
    }

    public function test_logos_are_ignored_and_unsupported_files_reported(): void
    {
        $this->deliver($this->mime([
            ['logo.png', 'image/png', "\x89PNG\r\n\x1a\nsmall", 'inline'],
            ['receipt.pdf', 'application/pdf', self::PDF],
            ['files.zip', 'application/zip', "PK\x03\x04zip"],
        ]));

        $this->assertSame(1, $this->documents());
        $this->assertSame(['ignored', 'document', 'unsupported'], $this->email()->parts->pluck('outcome')->all());
        $this->assertSame(InboundEmail::STATUS_NEEDS_ATTENTION, $this->email()->status);
    }

    public function test_a_receipt_in_the_message_becomes_a_pdf_once(): void
    {
        $raw = $this->mime(text: 'Thanks for your ride. Total CA$23.45 <b>TPS</b>', id: 'ride-1');

        $this->deliver($raw)->assertOk();
        $this->deliver($raw)->assertOk();

        $document = Document::withoutGlobalScopes()->sole();
        $this->assertSame('application/pdf', $document->mime);
        $this->assertStringStartsWith('%PDF', Storage::disk(Document::DISK)->get($document->storage_path));
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_a_message_with_only_a_link_needs_attention(): void
    {
        $this->deliver($this->mime(text: 'Your invoice is ready: https://shop.test/i/1'));

        $this->assertSame(InboundEmail::STATUS_NEEDS_ATTENTION, $this->email()->status);
        $this->assertSame(0, $this->documents());
    }

    public function test_a_forwarded_message_is_opened(): void
    {
        $inner = $this->mime([['inner.pdf', 'application/pdf', self::PDF]]);
        $outer = 'Authentication-Results: '.self::PASS."\r\nFrom: admin@example.com\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=o\r\n\r\n"
            ."--o\r\nContent-Type: text/plain\r\n\r\nfyi\r\n--o\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"fwd.eml\"\r\n\r\n$inner\r\n--o--\r\n";

        $this->deliver($outer);

        $this->assertSame('inner.pdf', Document::withoutGlobalScopes()->sole()->original_filename);
    }

    public function test_documents_over_the_daily_limit_are_held(): void
    {
        config(['services.inbound_email.daily_limit' => 1]);

        $this->deliver($this->mime([['a.pdf', 'application/pdf', self::PDF], ['b.pdf', 'application/pdf', self::PDF.'b']]));

        $this->assertSame(1, $this->documents());
        $this->assertSame(InboundEmail::STATUS_HELD, $this->email()->status);

        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->call('accept', $this->email()->id);

        $this->assertSame(2, $this->documents());
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_abandoned_messages_fail_and_can_be_retried(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]));
        InboundEmail::withoutGlobalScopes()->update(['status' => InboundEmail::STATUS_PROCESSING, 'updated_at' => now()->subHour()]);

        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->assertSee('Failed')
            ->call('retry', $this->email()->id)
            ->assertSee('Processed');

        $this->assertSame(1, $this->documents());
        $this->assertNull($this->email()->released_at);
    }

    public function test_retry_cannot_approve_a_held_message(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]], auth: null));

        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->call('retry', $this->email()->id);

        $this->assertSame(InboundEmail::STATUS_HELD, $this->email()->status);
        $this->assertNull($this->email()->released_at);
        $this->assertSame(0, $this->documents());
    }

    public function test_waiting_mail_is_not_expired_like_stuck_processing(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]));
        InboundEmail::withoutGlobalScopes()->update(['status' => InboundEmail::STATUS_RECEIVED, 'updated_at' => now()->subHours(2)]);

        InboundEmail::failStale();
        $this->assertSame(InboundEmail::STATUS_RECEIVED, $this->email()->status);

        $this->deliver('ignored', $this->email()->delivery_key)->assertOk();
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_unknown_and_discarded_messages_keep_no_content(): void
    {
        $this->deliver($this->mime(), to: 'nobody@in.example.test');
        $this->assertSame([], Storage::disk(Document::DISK)->files('inbound'));

        $this->deliver($this->mime(auth: null));
        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->call('discard', $this->email()->id)
            ->call('toggle', $this->email()->id)
            ->assertSee('No text.');

        $this->assertSame([], Storage::disk(Document::DISK)->files('inbound'));
    }

    public function test_attachments_past_the_limit_are_reported(): void
    {
        $this->deliver($this->mime(array_fill(0, 51, ['a.pdf', 'application/pdf', self::PDF])));

        $this->assertSame(InboundEmail::STATUS_NEEDS_ATTENTION, $this->email()->status);
        $this->assertStringContainsString('first 50', $this->email()->reason);
    }

    public function test_huge_hidden_blocks_do_not_erase_the_message(): void
    {
        $html = '<html><head><style>'.str_repeat(' ', 2_000_000).'</style></head><body><!-- x -->Total 23.45<script>bad()</script></body></html>';

        $this->assertSame('Total 23.45', HtmlText::convert($html));
    }

    public function test_a_forwarded_message_body_can_be_the_receipt(): void
    {
        $outer = 'Authentication-Results: '.self::PASS."\r\nFrom: admin@example.com\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=o\r\n\r\n"
            ."--o\r\nContent-Type: text/plain\r\n\r\nfyi\r\n--o\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"fwd.eml\"\r\n\r\n"
            ."From: shop@shop.test\r\nSubject: Order\r\nContent-Type: text/plain\r\n\r\nTotal \$23.45\r\n--o--\r\n";

        $this->deliver($outer);

        $this->assertSame(1, $this->documents());
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_a_forwarded_body_counts_when_its_attachments_are_ignored(): void
    {
        $inner = "From: shop@shop.test\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=i\r\n\r\n"
            ."--i\r\nContent-Type: text/plain\r\n\r\nTotal \$23.45\r\n--i\r\nContent-Type: text/calendar\r\nContent-Disposition: attachment; filename=\"a.ics\"\r\n\r\nBEGIN:VCALENDAR\r\n--i--\r\n";
        $outer = 'Authentication-Results: '.self::PASS."\r\nFrom: admin@example.com\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=o\r\n\r\n"
            ."--o\r\nContent-Type: text/plain\r\n\r\nfyi\r\n--o\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"fwd.eml\"\r\n\r\n$inner\r\n--o--\r\n";

        $this->deliver($outer);

        $this->assertSame(1, $this->documents());
        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
    }

    public function test_mail_behind_a_long_backlog_is_still_processed(): void
    {
        Queue::fake();
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]));
        InboundEmail::withoutGlobalScopes()->update(['updated_at' => now()->subDays(3)]);

        InboundEmail::failStale();

        Livewire::actingAs($this->admin)
            ->test(InboundEmailSettings::class, ['organisation' => $this->org])
            ->assertSee('Still waiting after a day')
            ->assertSee('Retry');

        app()->call([new ProcessInboundEmailJob($this->email()->id), 'handle']);

        $this->assertSame(InboundEmail::STATUS_PROCESSED, $this->email()->status);
        $this->assertSame(1, $this->documents());
    }

    public function test_a_document_is_not_left_queued_without_a_job(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]));
        $document = Document::withoutGlobalScopes()->sole();
        config([
            'services.anthropic.key' => 'test-key',
            'queue.default' => 'database',
            'queue.connections.database.table' => 'no_such_table',
        ]);

        try {
            app(QueueExtraction::class)($document);
            $this->fail('Dispatch should have failed.');
        } catch (QueryException) {
        }

        $this->assertSame(Document::STATUS_RECEIVED, Document::withoutGlobalScopes()->sole()->status);
    }

    public function test_a_simultaneous_delivery_queues_a_message_the_first_one_did_not(): void
    {
        Queue::fake();
        $inserted = false;

        // The other request commits its row after this one looked, and never queues its job.
        DB::connection()->beforeStartingTransaction(function () use (&$inserted): void {
            if ($inserted) {
                return;
            }

            $inserted = true;
            InboundEmail::create([
                'organisation_id' => $this->org->id, 'delivery_key' => 'pending/race.eml', 'recipient' => 'x',
                'status' => InboundEmail::STATUS_RECEIVED, 'raw_path' => 'inbound/first.eml', 'size' => 1,
            ]);
        });

        $this->deliver($this->mime(), 'pending/race.eml')->assertOk()->assertJson(['status' => 'already_received']);

        Queue::assertPushed(ProcessInboundEmailJob::class, 1);
        $this->assertSame([], Storage::disk(Document::DISK)->files('inbound'));
    }

    public function test_a_rolled_back_claim_does_not_overwrite_a_later_one(): void
    {
        $this->deliver($this->mime([['receipt.pdf', 'application/pdf', self::PDF]]));
        $document = Document::withoutGlobalScopes()->sole();
        config([
            'services.anthropic.key' => 'test-key',
            'queue.default' => 'database',
            'queue.connections.database.table' => 'no_such_table',
        ]);
        // Another worker claims the document just after our transaction is undone.
        Event::listen(TransactionRolledBack::class, fn () => DB::table('documents')
            ->where('id', $document->id)
            ->update(['status' => Document::STATUS_QUEUED]));

        try {
            app(QueueExtraction::class)($document);
            $this->fail('Dispatch should have failed.');
        } catch (QueryException) {
        }

        $this->assertSame(Document::STATUS_QUEUED, Document::withoutGlobalScopes()->sole()->status);
    }
}
