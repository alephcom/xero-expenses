<?php

namespace Tests\Feature\Org;

use App\Livewire\Org\ExpenseLineReview;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\User;
use App\Queries\ExpenseReview\AccountSuggestionQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AccountPickerTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    private User $user;

    private string $supplier;

    /** @var array<string, string> code => Xero account ID */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = User::factory()->create();
        $this->org = Organisation::create(['name' => 'Acme', 'slug' => 'acme', 'xero_tenant_id' => (string) Str::uuid()]);
        $this->org->users()->attach($this->user->id, ['role' => 'reviewer']);
        $this->supplier = (string) Str::uuid();

        foreach (['400' => ['EXPENSE', false], '420' => ['OVERHEADS', false], '430' => ['EXPENSE', true], '600' => ['CURRENT', false]] as $code => [$type, $archived]) {
            $this->accounts[$code] = (string) Str::uuid();
            DB::table('xero_accounts')->insert([
                'organisation_id' => $this->org->id, 'xero_account_id' => $this->accounts[$code],
                'code' => (string) $code, 'name' => 'Account '.$code, 'type' => $type, 'is_archived' => $archived,
            ]);
        }
    }

    public function test_choosing_an_account_is_saved_here_and_nothing_is_sent(): void
    {
        $line = $this->purchase('400', ['is_reconciled' => false]);

        $this->page()->call('updateAccount', ...[...$line, $this->accounts['420']]);
        $this->assertSame($this->accounts['420'], LineReview::withoutGlobalScopes()->sole()->chosen_account_id);
        Queue::assertNothingPushed();

        // Choosing the account Xero already has clears the choice.
        $this->page()->call('updateAccount', ...[...$line, $this->accounts['400']]);
        $this->assertNull(LineReview::withoutGlobalScopes()->sole()->chosen_account_id);
    }

    public function test_archived_and_non_expense_accounts_are_refused(): void
    {
        $line = $this->purchase('400', ['is_reconciled' => false]);

        foreach (['430', '600'] as $code) {
            $this->page()->call('updateAccount', ...[...$line, $this->accounts[$code]])->assertHasErrors('account_id');
        }
        $this->assertSame(0, LineReview::withoutGlobalScopes()->count());
    }

    public function test_reconciled_paid_and_unknown_purchases_are_locked(): void
    {
        $locked = [
            $this->purchase('400', ['is_reconciled' => true]),
            $this->purchase('400', ['is_reconciled' => null]),
            $this->purchase('400', ['status' => 'PAID', 'has_payments' => true], 'bill'),
            $this->purchase('400', ['status' => 'AUTHORISED', 'has_payments' => true], 'bill'),
            $this->purchase('400', ['status' => 'AUTHORISED', 'has_payments' => null], 'bill'),
        ];

        foreach ($locked as $line) {
            $this->page()->call('updateAccount', ...[...$line, $this->accounts['420']]);
        }
        $this->assertSame(0, LineReview::withoutGlobalScopes()->count());

        $unpaid = $this->purchase('400', ['status' => 'AUTHORISED', 'has_payments' => false], 'bill');
        $this->page()->call('updateAccount', ...[...$unpaid, $this->accounts['420']]);
        $this->assertSame(1, LineReview::withoutGlobalScopes()->count());
    }

    public function test_suggestion_follows_the_suppliers_other_purchases(): void
    {
        $line = $this->purchase('400', ['is_reconciled' => false]);
        $this->purchase('420', ['is_reconciled' => true]);
        $this->purchase('420', ['is_reconciled' => true]);
        $this->purchase('400', ['is_reconciled' => true]);
        $this->purchase('430', ['is_reconciled' => true]);

        $suggestion = app(AccountSuggestionQuery::class)->forSupplier($this->org->id, $this->supplier, $line[1]);
        $this->assertSame($this->accounts['420'], $suggestion['account_id']);
        $this->assertSame([2, 4], [$suggestion['uses'], $suggestion['total']]);

        $this->page()->call('openPanel', $line[0], $line[1])
            ->assertSee('Suggested')
            ->assertSee('2 of 4 other lines from this supplier');
    }

    private function page()
    {
        return Livewire::actingAs($this->user)->test(ExpenseLineReview::class, ['organisation' => $this->org])
            ->set('dateFrom', now()->toDateString())->set('dateTo', now()->toDateString());
    }

    /**
     * @param  array<string, mixed>  $transaction
     * @return array{string, string, string}
     */
    private function purchase(string $code, array $transaction, string $kind = 'spend'): array
    {
        $key = [$kind, (string) Str::uuid(), (string) Str::uuid()];

        DB::table('expense_lines')->insert([
            'organisation_id' => $this->org->id, 'source_kind' => $kind, 'parent_transaction_id' => $key[1],
            'line_item_id' => $key[2], 'occurred_on' => now()->toDateString(), 'line_amount' => 10,
            'currency_code' => 'CAD', 'account_id' => $this->accounts[$code], 'account_code' => $code,
            'parent_contact_id' => $this->supplier,
        ]);
        DB::table('xero_transactions')->insert([
            'organisation_id' => $this->org->id, 'xero_transaction_id' => $key[1], 'source_kind' => $kind,
            'occurred_on' => now()->toDateString(), 'total' => 10, 'currency_code' => 'CAD', ...$transaction,
        ]);

        return $key;
    }
}
