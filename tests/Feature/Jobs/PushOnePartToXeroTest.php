<?php

namespace Tests\Feature\Jobs;

use App\Enums\LineReviewPush;
use App\Exceptions\XeroReauthorizationRequiredException;
use App\Jobs\PushLineReviewToXeroJob;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroConnection;
use App\Services\ExpenseReview\LineReviewUpdater;
use App\Services\Xero\XeroApiClient;
use App\Services\Xero\XeroLineReviewWritebackService;
use App\Services\Xero\XeroSyncService;
use App\Support\ExpenseLineKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class PushOnePartToXeroTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $organisation;

    private LineReview $review;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organisation = Organisation::create(['name' => 'Acme', 'slug' => 'acme', 'xero_tenant_id' => (string) Str::uuid()]);
        $this->review = LineReview::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
            'parent_transaction_id' => (string) Str::uuid(), 'line_item_id' => (string) Str::uuid(),
            'needs_invoicing' => false, 'notes' => 'Hi',
        ]);
    }

    /** @param  string|array<string, string>|null  $error  for every part, or by part */
    private function push(?LineReviewPush $only, string|array|null $error = null): void
    {
        $writeback = Mockery::mock(XeroLineReviewWritebackService::class);
        foreach (LineReviewPush::parts($only) as $part) {
            $expectation = $writeback->shouldReceive('push')->once()->withArgs(fn ($org, $review, $sent): bool => $sent === $part);
            $message = is_array($error) ? $error[$part->value] ?? null : $error;
            if ($message !== null) {
                $expectation->andThrow($message === XeroReauthorizationRequiredException::class ? new $message : new \RuntimeException($message));
            }
        }

        (new PushLineReviewToXeroJob(
            $this->organisation->id, 'spend', $this->review->parent_transaction_id, $this->review->line_item_id, only: $only,
        ))->handle($writeback);
        $this->review->refresh();
    }

    public function test_a_note_push_never_touches_billable_links(): void
    {
        $client = Mockery::mock(XeroApiClient::class);
        $client->shouldReceive('put')->once()->withArgs(fn ($org, string $path): bool => str_ends_with($path, '/History'));
        $sync = Mockery::mock(XeroSyncService::class);

        // Any other call, such as reading, deleting or refreshing links, fails the mocks.
        (new XeroLineReviewWritebackService($client, $sync))->push($this->organisation, $this->review, LineReviewPush::Note);
    }

    public function test_sending_one_part_keeps_the_other_parts_error(): void
    {
        $this->push(LineReviewPush::Invoicing, 'Link refused');
        $this->push(LineReviewPush::Note);
        $this->assertSame('Link refused', $this->review->xero_push_error);

        $this->push(LineReviewPush::Invoicing);
        $this->assertNull($this->review->xero_push_error);
    }

    public function test_each_part_clears_only_its_own_error(): void
    {
        $this->push(LineReviewPush::Invoicing, 'Link refused');
        $this->push(LineReviewPush::Note, 'Note refused');
        $this->assertSame(['Link refused', 'Note refused'], [$this->review->xero_push_error, $this->review->xero_note_push_error]);

        $this->push(LineReviewPush::Note);
        $this->assertSame(['Link refused', null], [$this->review->xero_push_error, $this->review->xero_note_push_error]);

        $this->push(LineReviewPush::Invoicing);
        $this->assertNull($this->review->xero_push_error);

        $this->push(null, 'Both refused');
        $this->assertSame(['Both refused', 'Both refused'], [$this->review->xero_push_error, $this->review->xero_note_push_error]);
        $this->push(null);
        $this->assertSame([null, null], [$this->review->xero_push_error, $this->review->xero_note_push_error]);
    }

    public function test_a_full_push_records_the_outcome_of_each_part(): void
    {
        $this->review->update(['xero_push_error' => 'Old', 'xero_note_push_error' => 'Old']);

        $this->push(null, ['note' => 'Note refused']);
        $this->assertSame([null, 'Note refused'], [$this->review->xero_push_error, $this->review->xero_note_push_error]);

        $this->push(null, ['invoicing' => 'Link refused']);
        $this->assertSame(['Link refused', null], [$this->review->xero_push_error, $this->review->xero_note_push_error]);
    }

    public function test_a_push_the_queue_gave_up_on_only_reports_what_was_never_sent(): void
    {
        $job = fn (?LineReviewPush $only) => new PushLineReviewToXeroJob(
            $this->organisation->id, 'spend', $this->review->parent_transaction_id, $this->review->line_item_id, only: $only,
        );
        $gaveUp = PushLineReviewToXeroJob::GAVE_UP_MESSAGE;

        // The invoicing details were sent by a later push; the note never was.
        $job(null)->failed(null);
        $this->review->refresh();
        $this->assertSame([null, $gaveUp], [$this->review->xero_push_error, $this->review->xero_note_push_error]);

        // Now a later push has sent the note, and the invoicing details are still waiting.
        $client = Mockery::mock(XeroApiClient::class);
        $client->shouldReceive('put')->once();
        (new XeroLineReviewWritebackService($client, Mockery::mock(XeroSyncService::class)))
            ->push($this->organisation, $this->review, LineReviewPush::Note);
        $this->review->update(['xero_note_push_error' => null, 'invoicing_push_pending_at' => now()]);
        $job(null)->failed(null);
        $this->review->refresh();
        $this->assertSame([$gaveUp, null], [$this->review->xero_push_error, $this->review->xero_note_push_error]);
    }

    public function test_a_push_the_queue_gave_up_on_leaves_what_reconnecting_will_send(): void
    {
        $connection = XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id, 'access_token' => 'a', 'refresh_token' => 'r',
            'expires_at' => now()->addHour(), 'token_type' => 'Bearer', 'scopes' => 'x', 'reauthorization_required_at' => now(),
        ]);
        $this->review->update(['xero_note_push_error' => XeroReauthorizationRequiredException::MESSAGE]);
        $job = new PushLineReviewToXeroJob(
            $this->organisation->id, 'spend', $this->review->parent_transaction_id, $this->review->line_item_id, only: LineReviewPush::Note,
        );

        $job->failed(null);
        $this->assertSame(XeroReauthorizationRequiredException::MESSAGE, $this->review->refresh()->xero_note_push_error);

        // Already reconnected, so this was the retry and nothing else will send it.
        $connection->update(['reauthorization_required_at' => null]);
        $job->failed(null);
        $this->assertSame(PushLineReviewToXeroJob::GAVE_UP_MESSAGE, $this->review->refresh()->xero_note_push_error);
    }

    public function test_an_invoicing_push_leaves_other_lines_unsent_changes_alone(): void
    {
        $contact = (string) Str::uuid();
        $this->addLine($this->review->line_item_id);
        $this->review->update(['needs_invoicing' => true, 'selected_contact_id' => $contact]);
        // Another line of the same transaction is still linked in Xero, but someone has just unticked it here.
        $other = $this->review->replicate()->fill(['line_item_id' => (string) Str::uuid(), 'needs_invoicing' => false]);
        $other->save();
        $this->addLine($other->line_item_id);

        $this->sendInvoicing([$this->link($this->review, $contact), $this->link($other, $contact)]);

        $this->assertNotNull($this->review->refresh()->xero_billable_link_id);
        $this->assertFalse($other->refresh()->needs_invoicing);
    }

    public function test_an_invoicing_push_keeps_a_change_made_to_the_line_while_it_ran(): void
    {
        $contact = (string) Str::uuid();
        $this->addLine($this->review->line_item_id);
        $this->review->update(['needs_invoicing' => true, 'selected_contact_id' => $contact]);

        $this->sendInvoicing([$this->link($this->review, $contact)], function (): void {
            LineReview::withoutGlobalScopes()->whereKey($this->review->id)->update(['needs_invoicing' => false]);
        });

        $this->assertFalse($this->review->refresh()->needs_invoicing);
    }

    public function test_a_full_sync_leaves_unsent_changes_alone_until_they_are_sent(): void
    {
        $contact = (string) Str::uuid();
        $this->addLine($this->review->line_item_id);
        $link = $this->link($this->review, $contact);
        $client = Mockery::mock(XeroApiClient::class);
        $client->shouldReceive('get')->andReturn(['LinkedTransactions' => [$link]]);
        $sync = new XeroSyncService($client);
        $sync->refreshLinksAfterPush($this->organisation, $this->review);
        $this->assertTrue($this->review->refresh()->needs_invoicing);

        // Someone unticks it, and a sync runs before that is sent.
        Queue::fake();
        app(LineReviewUpdater::class)->updateInvoicing($this->organisation, User::factory()->create(), [
            new ExpenseLineKey('spend', $this->review->parent_transaction_id, $this->review->line_item_id),
        ], ['needs_invoicing' => false]);
        $sync->reconcileLineReviewInvoiceFlagsFromLinkedTransactions($this->organisation);
        $this->assertFalse($this->review->refresh()->needs_invoicing);

        // Xero refuses it, so the line shows what Xero has again.
        $this->push(LineReviewPush::Note, 'Note refused');
        $this->assertNotNull($this->review->invoicing_push_pending_at);
        $this->push(LineReviewPush::Invoicing, 'Link refused');
        $this->assertNull($this->review->invoicing_push_pending_at);
        $sync->reconcileLineReviewInvoiceFlagsFromLinkedTransactions($this->organisation);
        $this->assertTrue($this->review->refresh()->needs_invoicing);
    }

    public function test_an_older_push_does_not_finish_a_newer_change_to_the_same_values(): void
    {
        Queue::fake();
        $key = new ExpenseLineKey('spend', $this->review->parent_transaction_id, $this->review->line_item_id);
        $user = User::factory()->create();
        $set = fn (bool $value) => app(LineReviewUpdater::class)->updateInvoicing($this->organisation, $user, [$key], ['needs_invoicing' => $value]);
        $set(false);
        $older = $this->review->fresh();
        $set(true);
        $set(false);

        $this->assertFalse($older->finishInvoicingPush());
        $this->assertNotNull($this->review->refresh()->invoicing_push_pending_at);
        $this->assertTrue($this->review->finishInvoicingPush());
        $this->assertNull($this->review->refresh()->invoicing_push_pending_at);
    }

    public function test_a_change_whose_push_was_lost_does_not_shut_out_syncs_for_good(): void
    {
        $contact = (string) Str::uuid();
        $this->addLine($this->review->line_item_id);
        $client = Mockery::mock(XeroApiClient::class);
        $client->shouldReceive('get')->andReturn(['LinkedTransactions' => [$this->link($this->review, $contact)]]);
        $sync = new XeroSyncService($client);
        $sync->refreshLinksAfterPush($this->organisation, $this->review);
        $this->review->update(['needs_invoicing' => false, 'invoicing_push_pending_at' => now()]);

        $this->travel(LineReview::PUSH_PENDING_MINUTES + 1)->minutes();
        $sync->reconcileLineReviewInvoiceFlagsFromLinkedTransactions($this->organisation);

        $this->assertTrue($this->review->refresh()->needs_invoicing);
    }

    public function test_changes_blocked_by_an_expired_connection_stay_protected(): void
    {
        $this->review->update(['invoicing_push_pending_at' => now()]);
        $this->push(LineReviewPush::Invoicing, XeroReauthorizationRequiredException::class);

        $this->assertSame(XeroReauthorizationRequiredException::MESSAGE, $this->review->xero_push_error);
        $this->assertNotNull($this->review->invoicing_push_pending_at);
    }

    /**
     * @param  list<array<string, string>>  $links  what Xero holds
     */
    private function sendInvoicing(array $links, ?\Closure $meanwhile = null): void
    {
        $client = Mockery::mock(XeroApiClient::class);
        $client->shouldReceive('get')->andReturnUsing(function () use ($links, $meanwhile): array {
            $meanwhile?->__invoke();

            return ['LinkedTransactions' => $links];
        });

        (new XeroLineReviewWritebackService($client, new XeroSyncService($client)))
            ->push($this->organisation, $this->review, LineReviewPush::Invoicing);
    }

    /** @return array<string, string> */
    private function link(LineReview $review, string $contactId): array
    {
        return [
            'LinkedTransactionID' => (string) Str::uuid(), 'ContactID' => $contactId, 'SourceTransactionTypeCode' => 'SPEND',
            'SourceTransactionID' => $review->parent_transaction_id, 'SourceLineItemID' => $review->line_item_id,
        ];
    }

    private function addLine(string $lineItemId): void
    {
        DB::table('expense_lines')->insert([
            'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
            'parent_transaction_id' => $this->review->parent_transaction_id, 'line_item_id' => $lineItemId,
            'occurred_on' => '2026-11-10', 'line_amount' => 10, 'currency_code' => 'USD', 'account_code' => '4000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
