<?php

namespace Tests\Feature\Org;

use App\Jobs\AttachDocumentJob;
use App\Livewire\Org\DocumentInbox;
use App\Livewire\Org\DocumentReview;
use App\Livewire\Org\ExpenseLineReview;
use App\Models\Document;
use App\Models\DocumentMatchDismissal;
use App\Models\ExpenseLine;
use App\Models\Organisation;
use App\Models\ReceiptExemption;
use App\Models\User;
use App\Models\XeroConnection;
use App\Models\XeroContact;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\DocumentFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ReceiptWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-04-15 12:00:00');
        Storage::fake(Document::DISK);
        Queue::fake();
        config(['services.xero.scopes' => ['accounting.attachments'], 'services.anthropic.key' => null]);

        $this->org = $this->organisation('one');
        $this->user = User::factory()->create();
        $this->org->users()->attach($this->user->id, ['role' => 'reviewer']);
        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $this->org->id, 'access_token' => 'a', 'refresh_token' => 'r',
            'expires_at' => now()->addHour(), 'token_type' => 'Bearer', 'scopes' => 'accounting.attachments',
        ]);
    }

    public function test_a_purchase_is_one_row_with_its_lines_and_xero_total(): void
    {
        $this->purchase('Staples', 96.04, lines: ['Paper' => 62.00, 'Notebooks' => 22.99]);

        $component = $this->expenses()->assertSeeInOrder(['Staples', '96.04', 'Paper', '62.00', 'Notebooks', '22.99']);

        $this->assertSame(1, $component->viewData('purchases')->total());
        $this->assertCount(2, $component->viewData('rows'));
    }

    public function test_receipt_states_are_shown_and_filtered(): void
    {
        $matched = $this->purchase('Matched Co', 10);
        $missing = $this->purchase('Missing Co', 20);
        $inXero = $this->purchase('Filed Co', 30, hasFile: true);
        $attached = $this->purchase('Attached Co', 40);
        $this->document('Matched Co', 10);
        $this->publication($this->document('Attached Co', 40), $attached, XeroPublication::STATUS_DONE);

        $statuses = $this->expenses()->viewData('receiptStatuses');

        $this->assertSame('match', $statuses['spend|'.$matched->xero_transaction_id]);
        $this->assertSame('missing', $statuses['spend|'.$missing->xero_transaction_id]);
        $this->assertSame('xero', $statuses['spend|'.$inXero->xero_transaction_id]);
        $this->assertSame('attached', $statuses['spend|'.$attached->xero_transaction_id]);

        foreach (['match' => [$matched], 'missing' => [$missing], 'attached' => [$inXero, $attached]] as $filter => $expected) {
            $shown = $this->expenses()->set('receiptFilter', $filter)->viewData('purchases');

            $this->assertEqualsCanonicalizing(
                array_map(fn (XeroTransaction $t) => $t->xero_transaction_id, $expected),
                $shown->pluck('parent_transaction_id')->all(),
                $filter,
            );
        }
    }

    public function test_a_purchase_or_supplier_can_need_no_receipt(): void
    {
        $fee = $this->purchase('Stripe', 3);
        $later = $this->purchase('Stripe', 4);
        ExpenseLine::withoutGlobalScopes()->where('parent_transaction_id', $later->xero_transaction_id)
            ->update(['parent_contact_id' => $fee->xero_contact_id]);
        $oneOff = $this->purchase('Parking', 5);
        $missing = $this->purchase('Missing Co', 20);

        $component = $this->expenses()
            ->call('setSupplierReceiptNotNeeded', 'spend', $fee->xero_transaction_id, true)
            ->call('setPurchaseReceiptNotNeeded', 'spend', $oneOff->xero_transaction_id, true)
            ->call('openPanel', 'spend', $fee->xero_transaction_id)
            ->assertSee('Stripe never needs receipts')
            ->assertSee('No receipt needed');

        $statuses = $component->viewData('receiptStatuses');
        foreach ([$fee, $later, $oneOff] as $purchase) {
            $this->assertSame('not_needed', $statuses['spend|'.$purchase->xero_transaction_id]);
        }

        $shown = fn (string $filter) => $this->expenses()->set('receiptFilter', $filter)
            ->viewData('purchases')->pluck('parent_transaction_id')->all();
        $this->assertSame([$missing->xero_transaction_id], $shown('missing'));
        $this->assertEqualsCanonicalizing(
            [$fee->xero_transaction_id, $later->xero_transaction_id, $oneOff->xero_transaction_id],
            $shown('not_needed'),
        );

        $component->call('setSupplierReceiptNotNeeded', 'spend', $later->xero_transaction_id, false);
        $this->assertSame('missing', $component->viewData('receiptStatuses')['spend|'.$fee->xero_transaction_id]);
    }

    public function test_receipt_exemptions_stay_inside_the_organisation(): void
    {
        $other = $this->purchase('Stripe', 3, organisation: $this->organisation('two'));

        $this->expenses()->call('setPurchaseReceiptNotNeeded', 'spend', $other->xero_transaction_id, true);

        $this->assertSame(0, ReceiptExemption::withoutGlobalScopes()->count());
    }

    public function test_the_panel_offers_the_matching_receipt_and_attaches_it_in_one_step(): void
    {
        $purchase = $this->purchase('Staples', 96.04);
        $document = $this->document('Staples', 96.04, status: Document::STATUS_NEEDS_REVIEW);

        $this->expenses()->call('openPanel', 'spend', $purchase->xero_transaction_id)
            ->assertSet('openPurchase', 'spend|'.$purchase->xero_transaction_id)
            ->assertSee('Attach to this purchase');

        $review = $this->review($document, $purchase->xero_transaction_id);
        $review->call('attach', $purchase->xero_transaction_id);
        // Any warnings must be ticked first, exactly as when marking as ready.
        if ($review->errors()->has('accept')) {
            $this->assertSame(0, XeroPublication::withoutGlobalScopes()->count());
            $review->set('accept', true)->call('attach', $purchase->xero_transaction_id);
        }

        $review->assertHasNoErrors();
        $this->assertSame(Document::STATUS_READY, $document->fresh()->status);
        $this->assertSame($purchase->xero_transaction_id, XeroPublication::withoutGlobalScopes()->sole()->xero_transaction_id);
        Queue::assertPushed(AttachDocumentJob::class, 1);
    }

    public function test_attaching_with_a_value_missing_does_nothing(): void
    {
        $purchase = $this->purchase('Staples', 96.04);
        $document = $this->document('Staples', 96.04, status: Document::STATUS_NEEDS_REVIEW);

        $this->review($document, $purchase->xero_transaction_id)
            ->set('form.supplier_name', '')
            ->call('attach', $purchase->xero_transaction_id)
            ->assertHasErrors('form.supplier_name');

        $this->assertSame(0, XeroPublication::withoutGlobalScopes()->count());
        Queue::assertNothingPushed();
    }

    public function test_not_this_one_stops_the_suggestion_but_not_a_manual_search(): void
    {
        $purchase = $this->purchase('Staples', 96.04);
        $document = $this->document('Staples', 96.04);

        $this->review($document)->assertSee('Likely matches')
            ->call('dismiss', $purchase->xero_transaction_id)
            ->assertDontSee('Likely matches')
            ->set('purchaseSearch', 'stapl')
            ->assertSee('Found by your search')
            ->call('attach', $purchase->xero_transaction_id)
            ->assertSee('Attaching to Xero');

        $this->assertSame(1, DocumentMatchDismissal::withoutGlobalScopes()->count());
    }

    public function test_manual_search_and_dismiss_stay_inside_the_organisation(): void
    {
        $other = $this->purchase('Staples', 96.04, organisation: $this->organisation('two'));
        $document = $this->document('Staples', 96.04);

        $this->review($document)
            ->set('purchaseSearch', '96.04')
            ->assertViewHas('found', fn ($found) => $found->isEmpty())
            ->call('dismiss', $other->xero_transaction_id)
            ->call('attach', $other->xero_transaction_id);

        $this->assertSame(0, DocumentMatchDismissal::withoutGlobalScopes()->count());
        $this->assertSame(0, XeroPublication::withoutGlobalScopes()->count());
    }

    public function test_a_receipt_can_be_added_from_a_purchase(): void
    {
        $purchase = $this->purchase('Home Depot', 118.64);

        $component = $this->expenses()
            ->call('openPanel', 'spend', $purchase->xero_transaction_id)
            ->assertSee('No receipt yet')
            ->set('purchaseFile', UploadedFile::fake()->createWithContent('shelf.pdf', '%PDF-1.4 shelf'))
            ->call('uploadForPurchase');

        $document = Document::withoutGlobalScopes()->sole();
        $component->assertSet('openDocument', $document->public_id)->assertSee('shelf.pdf');
    }

    public function test_the_receipts_tab_lists_what_is_not_attached(): void
    {
        $purchase = $this->purchase('Attached Co', 40);
        $this->publication($this->document('Attached Co', 40), $purchase, XeroPublication::STATUS_DONE);
        $this->document('Waiting Co', 5);

        Livewire::actingAs($this->user)->test(DocumentInbox::class, ['organisation' => $this->org])
            ->assertViewHas('unmatchedCount', 1)
            ->assertSee('Waiting Co')->assertDontSee('Attached Co')
            ->set('show', 'attached')
            ->assertSee('Attached Co')->assertDontSee('Waiting Co');
    }

    public function test_another_organisations_receipt_cannot_be_opened(): void
    {
        $other = $this->document('Secret Co', 1, organisation: $this->organisation('two'));

        $this->actingAs($this->user)
            ->get(route('orgs.documents', [$this->org, 'open' => $other->public_id]))
            ->assertNotFound();
    }

    private function organisation(string $slug): Organisation
    {
        return Organisation::create(['name' => ucfirst($slug), 'slug' => $slug, 'xero_tenant_id' => (string) Str::uuid(), 'base_currency' => 'CAD']);
    }

    /** @param  array<string, float>  $lines */
    private function purchase(string $supplier, float $total, bool $hasFile = false, array $lines = [], ?Organisation $organisation = null): XeroTransaction
    {
        $organisation ??= $this->org;
        $contact = (string) Str::uuid();
        XeroContact::withoutGlobalScopes()->create(['organisation_id' => $organisation->id, 'xero_contact_id' => $contact, 'name' => $supplier]);
        $transaction = XeroTransaction::withoutGlobalScopes()->create([
            'organisation_id' => $organisation->id, 'xero_transaction_id' => (string) Str::uuid(), 'source_kind' => 'spend',
            'occurred_on' => '2026-03-10', 'total' => $total, 'currency_code' => 'CAD', 'xero_contact_id' => $contact,
            'status' => 'AUTHORISED', 'has_attachments' => $hasFile,
        ]);

        foreach ($lines ?: [$supplier.' goods' => $total] as $description => $amount) {
            ExpenseLine::withoutGlobalScopes()->create([
                'organisation_id' => $organisation->id, 'source_kind' => 'spend', 'parent_transaction_id' => $transaction->xero_transaction_id,
                'line_item_id' => (string) Str::uuid(), 'occurred_on' => '2026-03-10', 'line_amount' => $amount, 'currency_code' => 'CAD',
                'description' => $description, 'parent_contact_id' => $contact,
            ]);
        }

        return $transaction;
    }

    private function document(string $supplier, float $total, string $status = Document::STATUS_READY, ?Organisation $organisation = null): Document
    {
        $organisation ??= $this->org;
        $publicId = (string) Str::ulid();
        Storage::disk(Document::DISK)->put($path = $organisation->id.'/'.$publicId.'/original.pdf', '%PDF-1.4 test');

        $document = Document::withoutGlobalScopes()->create([
            'organisation_id' => $organisation->id, 'public_id' => $publicId, 'source' => 'upload', 'status' => $status,
            'original_filename' => Str::slug($supplier).'.pdf', 'mime' => 'application/pdf', 'size' => 13,
            'sha256' => hash('sha256', $publicId), 'storage_path' => $path,
        ]);
        $fields = app(DocumentFields::class);
        $document->fill($fields->attributes($fields->cleanForm([
            'kind' => 'receipt', 'supplier_name' => $supplier, 'document_date' => '2026-03-10', 'currency' => 'CAD', 'total' => (string) $total,
        ])))->save();

        return $document;
    }

    private function publication(Document $document, XeroTransaction $transaction, string $status): void
    {
        XeroPublication::withoutGlobalScopes()->create([
            'organisation_id' => $document->organisation_id, 'document_id' => $document->id, 'target_kind' => 'spend',
            'xero_transaction_id' => $transaction->xero_transaction_id, 'attachment_filename' => 'a.pdf', 'payload' => [],
            'status' => $status, 'approved_by' => $this->user->id, 'approved_at' => now(),
        ]);
    }

    private function expenses()
    {
        return Livewire::actingAs($this->user)->test(ExpenseLineReview::class, ['organisation' => $this->org]);
    }

    private function review(Document $document, ?string $target = null)
    {
        return Livewire::actingAs($this->user)->test(DocumentReview::class, [
            'organisation' => $this->org, 'document' => $document->public_id, 'target' => $target,
        ]);
    }
}
