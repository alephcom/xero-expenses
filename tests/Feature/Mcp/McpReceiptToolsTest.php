<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpAccess;
use App\Mcp\Prompts\FindReceipts;
use App\Mcp\Servers\ExpenseReviewServer;
use App\Mcp\Tools\FindMissingReceipts;
use App\Mcp\Tools\ListUnmatchedReceipts;
use App\Models\Document;
use App\Models\InboundAddress;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\DocumentFields;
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

    public function test_it_lists_only_purchases_without_a_receipt(): void
    {
        $missing = $this->purchase('Corner Hardware', 40);
        $this->purchase('Has a file in Xero', 41, hasFile: true);
        $attaching = $this->purchase('Being attached', 42);
        $this->purchase('Forwarded already', 43);
        $this->purchase('Another month', 44, '2026-10-10');
        $this->publish($this->document('Being attached', 42), $attaching);
        $this->document('Forwarded already', 43);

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
            $this->purchase("Supplier $i", 10 * $i);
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
        $purchase = $this->purchase('Corner Hardware', 40);
        $matched = $this->document('Corner Hardware', 40);
        $this->document('Nobody', 99);
        $this->publish($this->document('Done', 12), (string) Str::uuid());

        $other = $this->organisation('Other', McpAccess::Read);
        $this->document('Not ours', 5, $other);

        $result = $this->structured(ListUnmatchedReceipts::class);
        $receipts = array_column($result['receipts'], null, 'supplier');

        $this->assertSame(2, $result['unmatched']);
        $this->assertEqualsCanonicalizing(['Corner Hardware', 'Nobody'], array_keys($receipts));
        $this->assertSame($purchase, $receipts['Corner Hardware']['looks_like']['transaction_id']);
        $this->assertStringContainsString($matched->public_id, $receipts['Corner Hardware']['review_url']);
        $this->assertNull($receipts['Nobody']['looks_like']);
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

    /** A purchase with two expense lines that add up to less than its total. */
    private function purchase(string $supplier, float $total, string $date = '2026-11-10', bool $hasFile = false): string
    {
        $id = (string) Str::uuid();
        $contact = $this->contact($this->organisation, $supplier);

        foreach (['First', 'Second'] as $description) {
            $this->line($this->organisation, [
                'parent_transaction_id' => $id, 'parent_contact_id' => $contact, 'occurred_on' => $date,
                'description' => $description, 'line_amount' => 1, 'currency_code' => 'CAD',
            ]);
        }

        XeroTransaction::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id, 'xero_transaction_id' => $id, 'source_kind' => 'spend',
            'occurred_on' => $date, 'total' => $total, 'currency_code' => 'CAD', 'xero_contact_id' => $contact,
            'status' => 'AUTHORISED', 'has_attachments' => $hasFile,
        ]);

        return $id;
    }

    private function document(string $supplier, float $total, ?Organisation $organisation = null): Document
    {
        $publicId = (string) Str::ulid();

        return Document::withoutGlobalScopes()->create([
            'organisation_id' => ($organisation ?? $this->organisation)->id, 'public_id' => $publicId, 'source' => 'email',
            'status' => Document::STATUS_NEEDS_REVIEW, 'original_filename' => 'receipt.pdf', 'mime' => 'application/pdf',
            'size' => 13, 'sha256' => hash('sha256', $publicId), 'storage_path' => $publicId, 'kind' => 'receipt',
            'supplier_name' => $supplier, 'supplier_key' => DocumentFields::key($supplier),
            'document_date' => '2026-11-10', 'currency_code' => 'CAD', 'total' => $total,
        ]);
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
