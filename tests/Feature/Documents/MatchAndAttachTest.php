<?php

namespace Tests\Feature\Documents;

use App\Jobs\AttachDocumentJob;
use App\Livewire\Org\DocumentMatches;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroConnection;
use App\Models\XeroContact;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\Matching\MatchResult;
use App\Services\Documents\Matching\TransactionMatcher;
use App\Services\Documents\Publishing\ApproveAttachment;
use App\Services\Documents\Publishing\PublishException;
use App\Services\Documents\Publishing\XeroAttacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MatchAndAttachTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $organisation;

    private User $user;

    private Document $document;

    /** @var array<string, mixed> */
    private array $remote = ['Status' => 'AUTHORISED', 'Total' => 112.0];

    /** @var list<array<string, string>> */
    private array $attachments = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::DISK);
        config(['services.xero.scopes' => ['accounting.attachments']]);

        $this->organisation = $this->organisation('one');
        $this->user = User::factory()->create();
        $this->organisation->users()->attach($this->user->id, ['role' => 'admin']);
        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id, 'access_token' => 'a', 'refresh_token' => 'r',
            'expires_at' => now()->addHour(), 'token_type' => 'Bearer', 'scopes' => 'accounting.attachments',
        ]);
        $this->document = $this->document();

        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_contains($path, '/Attachments')) {
                if ($request->method() === 'PUT') {
                    $this->attachments[] = ['AttachmentID' => 'att-1', 'FileName' => rawurldecode(basename($path))];

                    return Http::response(['Attachments' => [end($this->attachments)]]);
                }

                return Http::response(['Attachments' => $this->attachments]);
            }

            return Http::response([str_contains($path, 'Invoices') ? 'Invoices' : 'BankTransactions' => [$this->remote]]);
        });
    }

    public function test_an_exact_amount_supplier_and_date_is_suggested(): void
    {
        $best = $this->transaction(contact: 'IKEA Canada Ltd');
        $this->transaction(total: 112, date: '2026-03-18');
        $this->transaction(total: 999);

        $result = $this->match();

        $this->assertSame($best->xero_transaction_id, $result->suggested?->transaction->xero_transaction_id);
        $this->assertCount(2, $result->likely);
    }

    public function test_two_equal_candidates_suggest_neither(): void
    {
        $this->transaction(contact: 'IKEA Canada');
        $this->transaction(contact: 'IKEA Canada');

        $result = $this->match();

        $this->assertNull($result->suggested);
        $this->assertCount(2, $result->likely);
    }

    public function test_a_foreign_charge_paid_in_home_currency_is_offered_but_not_suggested(): void
    {
        $this->organisation->update(['base_currency' => 'CAD']);
        $this->document->update(['currency_code' => 'USD', 'total' => 23.10]);
        $this->transaction(total: 33.05);

        $result = $this->match();

        $this->assertNull($result->suggested);
        $this->assertCount(0, $result->likely);
        $this->assertCount(1, $result->others);
    }

    public function test_removed_other_organisation_and_credit_note_are_not_matched(): void
    {
        $this->transaction()->update(['removed_at' => now()]);
        $this->transaction(organisation: $this->organisation('two'));
        $this->assertCount(0, $this->match()->likely);

        $this->transaction();
        $this->document->update(['kind' => 'credit_note']);
        $this->assertCount(0, $this->match()->likely);
    }

    public function test_attaching_uploads_the_file_once_however_often_it_runs(): void
    {
        $transaction = $this->transaction();
        Queue::fake();
        $this->approve($transaction);
        Queue::assertPushed(AttachDocumentJob::class, 1);
        Http::assertNothingSent();

        $publication = XeroPublication::withoutGlobalScopes()->sole();
        $this->runJob($publication);
        $publication->update(['status' => 'pending']);
        $this->runJob($publication);

        $uploads = Http::recorded(fn ($request) => $request->method() === 'PUT')->values();
        $this->assertCount(1, $uploads);
        $this->assertSame('%PDF-1.4 test', $uploads[0][0]->body());
        $this->assertSame('application/pdf', $uploads[0][0]->header('Content-Type')[0]);
        $this->assertSame('done', $publication->fresh()->status);
        $this->assertTrue($transaction->fresh()->has_attachments);
    }

    public function test_nothing_is_sent_if_the_document_or_transaction_changed(): void
    {
        $transaction = $this->transaction();
        Queue::fake();
        $this->approve($transaction);
        $publication = XeroPublication::withoutGlobalScopes()->sole();

        foreach ([['Total' => 5.0, 'Status' => 'AUTHORISED'], ['Total' => 112.0, 'Status' => 'VOIDED']] as $remote) {
            $this->remote = $remote;
            $publication->update(['status' => 'pending']);
            $this->runJob($publication);
            $this->assertSame('failed', $publication->fresh()->status);
        }

        $this->remote = ['Status' => 'AUTHORISED', 'Total' => 112.0];
        $this->document->update(['revision' => 3]);
        $publication->update(['status' => 'pending']);
        $this->runJob($publication);

        $this->assertSame('failed', $publication->fresh()->status);
        $this->assertCount(0, Http::recorded(fn ($request) => $request->method() === 'PUT'));
    }

    public function test_approval_needs_a_ready_document_the_scope_and_one_target(): void
    {
        Queue::fake();
        $first = $this->transaction();
        $second = $this->transaction();

        $this->document->update(['status' => Document::STATUS_NEEDS_REVIEW]);
        $this->assertRefused($first);

        $this->document->update(['status' => Document::STATUS_READY]);
        XeroConnection::withoutGlobalScopes()->update(['scopes' => 'accounting.settings']);
        $this->assertRefused($first);

        XeroConnection::withoutGlobalScopes()->update(['scopes' => 'accounting.attachments']);
        $this->assertRefused($this->transaction(organisation: $this->organisation('two')));
        $this->approve($first);
        $this->assertRefused($second);
        Queue::assertPushed(AttachDocumentJob::class, 1);
    }

    public function test_the_panel_attaches_for_members_only(): void
    {
        Queue::fake();
        $transaction = $this->transaction(contact: 'IKEA Canada');
        $parameters = ['organisation' => $this->organisation, 'documentId' => $this->document->public_id];

        Livewire::actingAs(User::factory()->create())->test(DocumentMatches::class, $parameters)->assertForbidden();

        Livewire::actingAs($this->user)->test(DocumentMatches::class, $parameters)
            ->assertSee('Suggested')
            ->call('attach', $transaction->xero_transaction_id)
            ->assertSee('Attaching to Xero');

        Queue::assertPushed(AttachDocumentJob::class, 1);
    }

    public function test_the_review_page_shows_the_xero_panel(): void
    {
        $this->transaction(contact: 'IKEA Canada');

        $this->actingAs($this->user)
            ->get(route('orgs.documents.show', [$this->organisation, $this->document->public_id]))
            ->assertOk()
            ->assertSee('Likely matches');
        $this->actingAs($this->user)->get(route('orgs.documents', $this->organisation))->assertOk();
    }

    private function assertRefused(XeroTransaction $transaction): void
    {
        try {
            $this->approve($transaction);
            $this->fail('Approval should have been refused.');
        } catch (PublishException) {
            $this->addToAssertionCount(1);
        }
    }

    private function approve(XeroTransaction $transaction): void
    {
        app(ApproveAttachment::class)($this->document, $transaction->xero_transaction_id, $this->document->revision, $this->user);
    }

    private function runJob(XeroPublication $publication): void
    {
        (new AttachDocumentJob($publication->id, $this->organisation->id))->handle(app(XeroAttacher::class));
    }

    private function match(): MatchResult
    {
        return app(TransactionMatcher::class)->match($this->document->fresh());
    }

    private function organisation(string $slug): Organisation
    {
        return Organisation::create(['name' => $slug, 'slug' => $slug, 'xero_tenant_id' => (string) Str::uuid()]);
    }

    private function document(): Document
    {
        $publicId = (string) Str::ulid();
        $path = $this->organisation->id.'/'.$publicId.'/original.pdf';
        Storage::disk(Document::DISK)->put($path, '%PDF-1.4 test');

        return Document::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id, 'public_id' => $publicId, 'source' => 'upload',
            'status' => Document::STATUS_READY, 'original_filename' => 'IKEA invoice.pdf', 'mime' => 'application/pdf',
            'size' => 13, 'sha256' => hash('sha256', $publicId), 'storage_path' => $path, 'kind' => 'invoice',
            'supplier_name' => 'IKEA Canada', 'supplier_key' => DocumentFields::key('IKEA Canada'),
            'document_date' => '2026-03-10', 'currency_code' => 'CAD', 'total' => 112,
        ]);
    }

    private function transaction(
        float $total = 112,
        string $date = '2026-03-11',
        ?string $contact = null,
        ?Organisation $organisation = null,
    ): XeroTransaction {
        $organisation ??= $this->organisation;
        $contactId = null;

        if ($contact !== null) {
            $contactId = (string) Str::uuid();
            XeroContact::withoutGlobalScopes()->create([
                'organisation_id' => $organisation->id, 'xero_contact_id' => $contactId, 'name' => $contact,
            ]);
        }

        return XeroTransaction::withoutGlobalScopes()->create([
            'organisation_id' => $organisation->id, 'xero_transaction_id' => (string) Str::uuid(), 'source_kind' => 'spend',
            'occurred_on' => $date, 'total' => $total, 'currency_code' => 'CAD', 'xero_contact_id' => $contactId,
            'status' => 'AUTHORISED', 'has_attachments' => false,
        ]);
    }
}
