<?php

namespace Tests\Unit\Services\Xero;

use App\Models\Organisation;
use App\Models\XeroConnection;
use App\Models\XeroTaxRate;
use App\Models\XeroTransaction;
use App\Services\Xero\XeroSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class XeroSyncServiceMirrorTest extends TestCase
{
    use RefreshDatabase;

    private const SPEND = '11111111-1111-1111-1111-111111111111';

    private const BILL = '22222222-2222-2222-2222-222222222222';

    private Organisation $organisation;

    /** @var array<string, list<array<string, mixed>>> */
    private array $xero = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->organisation = $this->organisation('mirror');
        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id,
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'expires_at' => now()->addHour(),
            'token_type' => 'Bearer',
        ]);

        $this->xero = [
            'Accounts' => [['AccountID' => (string) Str::uuid(), 'Code' => '090', 'Name' => 'Stock', 'Type' => 'CURRENT', 'TaxType' => 'INPUT']],
            'TaxRates' => [[
                'TaxType' => 'INPUT', 'Name' => 'GST + PST', 'EffectiveRate' => '12.0000', 'Status' => 'ACTIVE', 'CanApplyToExpenses' => true,
                'TaxComponents' => [['Name' => 'GST', 'Rate' => 5], ['Name' => 'PST', 'Rate' => 7, 'IsNonRecoverable' => true]],
            ]],
            // Coded to a non-expense account, so it never appears in expense lines.
            'BankTransactions' => [[
                'BankTransactionID' => self::SPEND, 'Date' => '2026-03-10', 'Total' => 112.00, 'TotalTax' => 12.00,
                'CurrencyCode' => 'CAD', 'Status' => 'AUTHORISED', 'HasAttachments' => false, 'IsReconciled' => true,
                'BankAccount' => ['Name' => 'Chequing'], 'Contact' => ['ContactID' => '33333333-3333-3333-3333-333333333333'],
                'UpdatedDateUTC' => '/Date(1773100800000+0000)/', 'LineItems' => [],
            ]],
            'Invoices' => [[
                'InvoiceID' => self::BILL, 'Date' => '2026-03-12', 'Total' => 50.5, 'TotalTax' => 2.4, 'CurrencyCode' => 'CAD',
                'Status' => 'PAID', 'HasAttachments' => true, 'InvoiceNumber' => 'INV-7', 'LineItems' => [],
            ]],
        ];

        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $path = basename((string) parse_url($request->url(), PHP_URL_PATH));
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response([$path => (int) ($query['page'] ?? 1) > 1 ? [] : ($this->xero[$path] ?? [])]);
        });
    }

    private function organisation(string $slug): Organisation
    {
        return Organisation::create(['name' => $slug, 'slug' => $slug, 'xero_tenant_id' => (string) Str::uuid()]);
    }

    private function sync(string $from = '2026-03-01', string $to = '2026-03-31'): void
    {
        app(XeroSyncService::class)->sync($this->organisation, Carbon::parse($from), Carbon::parse($to));
    }

    private function row(string $id): XeroTransaction
    {
        return XeroTransaction::withoutGlobalScopes()->where('xero_transaction_id', $id)->sole();
    }

    public function test_every_transaction_is_kept_with_its_totals(): void
    {
        $this->sync();

        $spend = $this->row(self::SPEND);
        $this->assertSame(['spend', '112.0000', '12.0000', '2026-03-10'], [$spend->source_kind, $spend->total, $spend->total_tax, $spend->occurred_on->toDateString()]);
        $this->assertNull($spend->reference);
        $this->assertTrue($spend->is_reconciled);
        $this->assertFalse($spend->has_attachments);
        $this->assertSame('2026-03-10', $spend->xero_updated_at->toDateString());

        $bill = $this->row(self::BILL);
        $this->assertSame(['bill', 'INV-7', 'PAID'], [$bill->source_kind, $bill->reference, $bill->status]);
        $this->assertTrue($bill->has_attachments);
        $this->assertSame(0, DB::table('expense_lines')->count());

        $rate = XeroTaxRate::withoutGlobalScopes()->sole();
        $this->assertSame(['INPUT', '12.0000'], [$rate->tax_type, $rate->effective_rate]);
        $this->assertTrue($rate->components[1]['IsNonRecoverable']);
        $this->assertSame('INPUT', DB::table('xero_accounts')->value('tax_type'));
    }

    public function test_deleted_transactions_are_marked_and_can_come_back(): void
    {
        $this->sync();
        $spend = $this->xero['BankTransactions'];
        $this->xero['BankTransactions'] = [];
        $this->xero['Invoices'][0]['Total'] = 60;

        $this->sync();

        $this->assertNotNull($this->row(self::SPEND)->removed_at);
        $this->assertSame('60.0000', $this->row(self::BILL)->total);
        $this->assertSame(1, XeroTransaction::withoutGlobalScopes()->current()->count());

        $this->xero['BankTransactions'] = $spend;
        $this->sync();

        $this->assertNull($this->row(self::SPEND)->removed_at);
    }

    public function test_rows_outside_the_range_or_in_another_organisation_are_left_alone(): void
    {
        $this->sync();
        $other = $this->organisation('other');
        XeroTransaction::withoutGlobalScopes()->create([
            'organisation_id' => $other->id, 'xero_transaction_id' => (string) Str::uuid(), 'source_kind' => 'spend',
            'occurred_on' => '2026-03-15', 'total' => 1, 'currency_code' => 'CAD',
        ]);
        $this->xero['BankTransactions'] = $this->xero['Invoices'] = [];

        $this->sync('2026-03-12', '2026-03-31');

        $this->assertNull($this->row(self::SPEND)->removed_at);
        $this->assertNotNull($this->row(self::BILL)->removed_at);
        $this->assertNull(XeroTransaction::withoutGlobalScopes()->where('organisation_id', $other->id)->sole()->removed_at);

        $this->artisan('xero:transactions', ['organisation' => 'mirror'])
            ->expectsOutputToContain('Removed from Xero since first seen: 1')
            ->assertSuccessful();
    }

    public function test_the_dashboard_scope_check(): void
    {
        config(['services.xero.scopes' => ['offline_access', 'accounting.attachments']]);
        $connection = new XeroConnection(['scopes' => 'offline_access accounting.transactions']);
        $this->assertTrue($connection->lacksAttachmentScope());

        $connection->scopes = 'offline_access accounting.attachments';
        $this->assertFalse($connection->lacksAttachmentScope());
    }
}
