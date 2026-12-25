<?php

namespace Tests\Unit\Services\Xero;

use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\XeroConnection;
use App\Models\XeroTaxRate;
use App\Models\XeroTransaction;
use App\Services\Xero\XeroSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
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

    /** @var list<string> */
    private array $failing = [];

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

            if (in_array($path, $this->failing, true)) {
                return Http::response(['Title' => 'boom'], 500);
            }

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
            ->expectsOutputToContain('not yet synced): 1')
            ->assertSuccessful();
    }

    public function test_a_tax_rate_failure_does_not_stop_the_expense_refresh(): void
    {
        $this->sync();
        $this->failing = ['TaxRates'];
        $this->xero['Invoices'][0]['Total'] = 75;

        $this->sync();

        $run = SyncRun::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame(SyncRun::STATUS_COMPLETED, $run->status);
        $this->assertTrue($run->meta[SyncRun::META_MATCHING_FAILED]);
        $this->assertSame(1, XeroTaxRate::withoutGlobalScopes()->count(), 'Earlier rates are kept.');
        $this->assertSame('75.0000', $this->row(self::BILL)->total);
    }

    public function test_a_mirror_write_failure_does_not_stop_the_expense_refresh(): void
    {
        $this->xero['Accounts'][0]['Type'] = 'EXPENSE';
        $this->xero['BankTransactions'][0]['LineItems'] = [[
            'LineItemID' => (string) Str::uuid(), 'AccountID' => $this->xero['Accounts'][0]['AccountID'], 'LineAmount' => 100,
        ]];
        Schema::drop('xero_transactions');

        $this->sync();

        $this->assertSame(1, DB::table('expense_lines')->count());
        $run = SyncRun::withoutGlobalScopes()->sole();
        $this->assertSame(SyncRun::STATUS_COMPLETED, $run->status);
        $this->assertTrue($run->meta[SyncRun::META_MATCHING_FAILED]);
    }

    public function test_a_zero_reference_is_kept(): void
    {
        $this->xero['Invoices'][0]['InvoiceNumber'] = '0';

        $this->sync();

        $this->assertSame('0', $this->row(self::BILL)->reference);
    }

    public function test_the_command_line_sync_waits_its_turn(): void
    {
        $user = User::factory()->create();
        $this->organisation->users()->attach($user->id, ['role' => 'admin']);
        $lock = Cache::lock('laravel-queue-overlap:xero-organisation:'.$this->organisation->id, 60);
        $this->assertTrue($lock->get());
        $arguments = ['organisation' => 'mirror', '--acting-user' => $user->id, '--from' => '2026-03-01', '--to' => '2026-03-31'];

        $this->artisan('xero:sync', $arguments)->assertFailed();
        Http::assertNothingSent();

        $lock->release();
        $this->artisan('xero:sync', $arguments)->assertSuccessful();
        $this->assertTrue($lock->get(), 'The command releases the lock.');
    }

    public function test_the_summary_refuses_unclear_dates(): void
    {
        foreach (['2026-1-5', '2026-02-30', 'yesterday'] as $date) {
            $this->artisan('xero:transactions', ['organisation' => 'mirror', '--from' => $date])->assertFailed();
        }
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
