<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpAccess;
use App\Jobs\AttachDocumentJob;
use App\Mcp\Prompts\FindReceipts;
use App\Mcp\Servers\ExpenseReviewServer;
use App\Mcp\Tools\AttachReceipt;
use App\Mcp\Tools\FindMissingReceipts;
use App\Mcp\Tools\ListUnmatchedReceipts;
use App\Mcp\Tools\UpdateReceipt;
use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\InboundAddress;
use App\Models\McpAuditEntry;
use App\Models\Organisation;
use App\Models\ReceiptExemption;
use App\Models\User;
use App\Models\XeroConnection;
use App\Models\XeroContact;
use App\Models\XeroPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class McpReceiptToolsTest extends TestCase
{
    use CreatesExpenseData;
    use RefreshDatabase;

    private const NOVEMBER = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];

    private User $user;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.inbound_email.domain' => 'receipts.example.com']);
        $this->user = User::factory()->create();
        $this->organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
    }

    public function test_purchases_that_need_no_receipt_are_not_missing(): void
    {
        $organisation = $this->organisation('Exempt Co', McpAccess::Read, $this->user);
        $this->purchase($organisation, 'Stripe', 3);
        $oneOff = $this->purchase($organisation, 'Parking', 5);
        $missing = $this->purchase($organisation, 'Corner Hardware', 40);
        $stripe = XeroContact::withoutGlobalScopes()->where('name', 'Stripe')->sole()->xero_contact_id;
        ReceiptExemption::set($organisation->id, $this->user->id, ReceiptExemption::SCOPE_SUPPLIER, $stripe, true);
        ReceiptExemption::set($organisation->id, $this->user->id, ReceiptExemption::SCOPE_PURCHASE, $oneOff, true);

        $result = $this->structured(FindMissingReceipts::class, ['organisation' => $organisation->public_id, ...self::NOVEMBER]);

        $this->assertSame([$missing], array_column($result['purchases'], 'transaction_id'));
    }

    public function test_it_lists_only_purchases_without_a_receipt(): void
    {
        $missing = $this->purchase($this->organisation, 'Corner Hardware', 40);
        $this->purchase($this->organisation, 'Has a file in Xero', 41, hasFile: true);
        $attaching = $this->purchase($this->organisation, 'Being attached', 42);
        $this->purchase($this->organisation, 'Forwarded already', 43);
        $this->purchase($this->organisation, 'Another month', 44, '2026-10-10');
        $this->publish($this->document($this->organisation, 'Being attached', 42), $attaching);
        $this->document($this->organisation, 'Forwarded already', 43);

        $other = $this->organisation('Other', McpAccess::Read);
        $this->line($other, ['description' => 'Not ours']);
        InboundAddress::rotate($other);
        $address = InboundAddress::rotate($this->organisation)->address();

        $result = $this->structured(FindMissingReceipts::class, self::NOVEMBER);

        $this->assertSame(1, $result['missing']);
        $this->assertSame($missing, $result['purchases'][0]['transaction_id']);
        $this->assertSame('Corner Hardware', $result['purchases'][0]['supplier']);
        $this->assertSame('2026-11-10', $result['purchases'][0]['date']);
        // The transaction's total, not the sum of its expense lines.
        $this->assertSame('40.00', $result['purchases'][0]['total']);
        $this->assertSame(['First', 'Second'], $result['purchases'][0]['descriptions']);
        $this->assertSame($address, $result['receipt_email']);
        $this->assertStringContainsString($this->user->email, $result['receipt_email_help']);
    }

    public function test_it_pages_and_searches(): void
    {
        foreach (range(1, 3) as $i) {
            $this->purchase($this->organisation, "Supplier $i", 10 * $i);
        }

        $page = $this->structured(FindMissingReceipts::class, [...self::NOVEMBER, 'per_page' => 2, 'page' => 2]);
        $this->assertSame([3, 2, 2, 1], [$page['missing'], $page['pages'], $page['page'], count($page['purchases'])]);

        $found = $this->structured(FindMissingReceipts::class, [...self::NOVEMBER, 'search' => 'Supplier 2']);
        $this->assertSame(['Supplier 2'], array_column($found['purchases'], 'supplier'));
    }

    public function test_there_is_no_address_until_an_admin_creates_one(): void
    {
        $this->assertNull($this->structured(FindMissingReceipts::class)['receipt_email']);

        InboundAddress::rotate($this->organisation);
        config(['services.inbound_email.domain' => null]);
        $this->assertNull($this->structured(FindMissingReceipts::class)['receipt_email']);
    }

    public function test_it_lists_receipts_waiting_and_what_they_look_like(): void
    {
        $purchase = $this->purchase($this->organisation, 'Corner Hardware', 40);
        $matched = $this->document($this->organisation, 'Corner Hardware', 40);
        $this->document($this->organisation, 'Nobody', 99);
        $this->publish($this->document($this->organisation, 'Done', 12), (string) Str::uuid());

        $other = $this->organisation('Other', McpAccess::Read);
        $this->document($other, 'Not ours', 5);

        $result = $this->structured(ListUnmatchedReceipts::class);
        $receipts = collect($result['receipts'])->keyBy('values.supplier_name')->all();

        $this->assertSame(2, $result['unmatched']);
        $this->assertEqualsCanonicalizing(['Corner Hardware', 'Nobody'], array_keys($receipts));
        $this->assertSame($purchase, $receipts['Corner Hardware']['looks_like']['transaction_id']);
        $this->assertStringContainsString($matched->public_id, $receipts['Corner Hardware']['review_url']);
        $this->assertNull($receipts['Nobody']['looks_like']);
    }

    public function test_it_attaches_a_receipt_once_the_preview_is_confirmed(): void
    {
        [$document, $arguments] = $this->attachable();

        $preview = $this->structured(AttachReceipt::class, $arguments);
        $this->assertSame('confirmation_required', $preview['status']);
        $this->assertSame('40.00', $preview['preview']['purchase']['total']);
        $this->assertSame('Corner Hardware', $preview['preview']['purchase']['supplier']);
        $this->assertFalse($preview['preview']['purchase_already_has_a_file']);
        Queue::assertNothingPushed();
        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->refresh()->status);

        $confirmed = [...$arguments, 'confirmation_token' => $preview['confirmation_token']];
        $this->assertSame('queued_for_xero', $this->structured(AttachReceipt::class, $confirmed)['status']);

        Queue::assertPushed(AttachDocumentJob::class, 1);
        $this->assertSame([Document::STATUS_READY, $this->user->id], [$document->refresh()->status, $document->reviewed_by]);
        $publication = XeroPublication::withoutGlobalScopes()->sole();
        $this->assertSame([$arguments['transaction_id'], $this->user->id], [$publication->xero_transaction_id, $publication->approved_by]);
        $this->assertSame('attach_receipt', McpAuditEntry::withoutGlobalScopes()->sole()->tool);

        $this->refused(AttachReceipt::class, $confirmed, 'already attached');
        Queue::assertPushed(AttachDocumentJob::class, 1);
    }

    public function test_warnings_are_shown_and_recorded_as_accepted(): void
    {
        [$document, $arguments] = $this->attachable();
        $this->document($this->organisation, 'Corner Hardware', 40);

        $preview = $this->structured(AttachReceipt::class, $arguments);
        $this->assertStringContainsString('Possible duplicate', implode(' ', $preview['preview']['receipt']['warnings']));

        $this->structured(AttachReceipt::class, [...$arguments, 'confirmation_token' => $preview['confirmation_token']]);
        $ready = DocumentEvent::withoutGlobalScopes()->where('event', DocumentEvent::MARKED_READY)->sole();
        $this->assertSame($preview['preview']['receipt']['warnings'], $ready->meta['accepted_warnings']);
    }

    public function test_a_change_after_the_preview_stops_it(): void
    {
        [$document, $arguments] = $this->attachable();
        $token = $this->structured(AttachReceipt::class, $arguments)['confirmation_token'];
        $this->structured(UpdateReceipt::class, ['receipt_id' => $document->public_id, 'total' => '41.00']);

        $this->refused(AttachReceipt::class, [...$arguments, 'confirmation_token' => $token], 'Nothing was changed');
        Queue::assertNothingPushed();
        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->refresh()->status);
    }

    public function test_it_refuses_what_cannot_be_attached(): void
    {
        [$document, $arguments] = $this->attachable();
        $other = $this->organisation('Other', McpAccess::Xero);

        $this->refused(AttachReceipt::class, ['receipt_id' => $this->document($other, 'X', 1)->public_id] + $arguments, 'does not exist');
        $this->refused(AttachReceipt::class, ['transaction_id' => $this->purchase($other, 'X', 1)] + $arguments, 'not in the synced data');

        $document->update(['total' => null]);
        $this->refused(AttachReceipt::class, $arguments, 'missing from the receipt: total');
        $document->update(['total' => 40, 'kind' => 'credit_note']);
        $this->refused(AttachReceipt::class, $arguments, 'by hand');
        $document->update(['kind' => 'receipt', 'status' => Document::STATUS_EXTRACTING]);
        $this->refused(AttachReceipt::class, $arguments, 'still being read');
        $document->update(['status' => Document::STATUS_NEEDS_REVIEW]);
        XeroConnection::withoutGlobalScopes()->update(['reauthorization_required_at' => now()]);
        $this->refused(AttachReceipt::class, $arguments, 'Reconnect Xero');

        Queue::assertNothingPushed();
    }

    public function test_it_corrects_only_the_values_given(): void
    {
        [$document] = $this->attachable();
        $id = ['receipt_id' => $document->public_id];

        $result = $this->structured(UpdateReceipt::class, [...$id, 'total' => '41.50', 'invoice_number' => 'A-1']);

        $this->assertSame(['41.50', 'A-1', 'Corner Hardware'], [
            $result['receipt']['values']['total'], $result['receipt']['values']['invoice_number'], $result['receipt']['values']['supplier_name'],
        ]);
        $this->assertSame($this->user->id, DocumentEvent::withoutGlobalScopes()->where('event', DocumentEvent::EDITED)->sole()->user_id);

        $this->refused(UpdateReceipt::class, [...$id, 'total' => 'lots'], 'Enter a number');
        $this->refused(UpdateReceipt::class, [...$id, 'document_date' => '10/11/2026'], 'valid date');
        $this->refused(UpdateReceipt::class, $id, 'at least one value');
        $this->assertSame('41.5000', $document->refresh()->total);

        $this->publish($document, (string) Str::uuid());
        $this->refused(UpdateReceipt::class, [...$id, 'total' => '1.00'], 'already attached');
    }

    /** @return array{Document, array<string, string>} A receipt, and the arguments that attach it */
    private function attachable(): array
    {
        $this->organisation->mcp_access = McpAccess::Xero;
        $this->organisation->save();
        $this->connectForAttachments($this->organisation);
        $document = $this->document($this->organisation, 'Corner Hardware', 40);

        return [$document, [
            'receipt_id' => $document->public_id,
            'transaction_id' => $this->purchase($this->organisation, 'Corner Hardware', 40),
        ]];
    }

    /** @param  array<string, mixed>  $arguments */
    private function refused(string $tool, array $arguments, string $message): void
    {
        ExpenseReviewServer::actingAs($this->user)
            ->tool($tool, ['organisation' => $this->organisation->getRouteKey(), ...$arguments])
            ->assertHasErrors([$message]);
    }

    public function test_the_prompt_asks_before_forwarding(): void
    {
        ExpenseReviewServer::actingAs($this->user)
            ->prompt(FindReceipts::class, ['organisation' => 'Acme', 'month' => '2026-11'])
            ->assertOk()
            ->assertSee(['Acme', '2026-11', 'Ask me which emails to forward', 'only to the receipt_email']);
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function structured(string $tool, array $arguments = []): array
    {
        $content = [];
        ExpenseReviewServer::actingAs($this->user)
            ->tool($tool, ['organisation' => $this->organisation->getRouteKey(), ...$arguments])
            ->assertOk()
            ->assertStructuredContent(function ($json) use (&$content): void {
                $content = $json->toArray();
                $json->etc();
            });

        return $content;
    }

    private function publish(Document $document, string $transactionId): void
    {
        XeroPublication::withoutGlobalScopes()->create([
            'organisation_id' => $document->organisation_id, 'document_id' => $document->id, 'target_kind' => 'spend',
            'xero_transaction_id' => $transactionId, 'attachment_filename' => 'receipt.pdf', 'payload' => [],
            'status' => XeroPublication::STATUS_PENDING, 'approved_by' => $this->user->id, 'approved_at' => now(),
        ]);
    }
}
