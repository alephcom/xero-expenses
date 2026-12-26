<?php

namespace Tests\Feature\Mcp;

use App\Enums\LineReviewPush;
use App\Enums\McpAccess;
use App\Jobs\PushLineReviewToXeroJob;
use App\Jobs\SyncXeroOrganisationJob;
use App\Mcp\Prompts\BillableExpenses;
use App\Mcp\Prompts\MonthEndReview;
use App\Mcp\Resources\ReviewTableApp;
use App\Mcp\Servers\ExpenseReviewServer;
use App\Mcp\Tools\AttachReceipt;
use App\Mcp\Tools\FindMissingReceipts;
use App\Mcp\Tools\GetSyncStatus;
use App\Mcp\Tools\ListOrganisations;
use App\Mcp\Tools\ListUnmatchedReceipts;
use App\Mcp\Tools\MarkLinesReviewed;
use App\Mcp\Tools\OrganisationTool;
use App\Mcp\Tools\RequestSync;
use App\Mcp\Tools\SearchContacts;
use App\Mcp\Tools\SearchExpenseLines;
use App\Mcp\Tools\SetInvoicing;
use App\Mcp\Tools\SetLineNote;
use App\Mcp\Tools\ShowReviewTable;
use App\Mcp\Tools\UpdateReceipt;
use App\Models\LineReview;
use App\Models\McpAuditEntry;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use App\Support\OrganisationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class McpToolsTest extends TestCase
{
    use CreatesExpenseData;
    use RefreshDatabase;

    private const NOVEMBER = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::factory()->create();
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function callTool(string $tool, array $arguments = []): TestResponse
    {
        return ExpenseReviewServer::actingAs($this->user)->tool($tool, $arguments);
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function structured(string $tool, array $arguments = []): array
    {
        $content = [];
        $this->callTool($tool, $arguments)->assertOk()->assertStructuredContent(function ($json) use (&$content): void {
            $content = $json->toArray();
            $json->etc();
        });

        return $content;
    }

    /**
     * Valid arguments for every organisation tool and the lowest level that allows it.
     *
     * @return array<string, array{class-string<OrganisationTool>, McpAccess, array<string, mixed>}>
     */
    public static function organisationTools(): array
    {
        return [
            'search lines' => [SearchExpenseLines::class, McpAccess::Read, []],
            'review table' => [ShowReviewTable::class, McpAccess::Read, []],
            'missing receipts' => [FindMissingReceipts::class, McpAccess::Read, []],
            'unmatched receipts' => [ListUnmatchedReceipts::class, McpAccess::Read, []],
            'search contacts' => [SearchContacts::class, McpAccess::Read, ['name' => 'a']],
            'sync status' => [GetSyncStatus::class, McpAccess::Read, []],
            'mark reviewed' => [MarkLinesReviewed::class, McpAccess::Review, ['line_ids' => ['@line'], 'reviewed' => true]],
            'set invoicing' => [SetInvoicing::class, McpAccess::Xero, ['line_ids' => ['@line'], 'needs_invoicing' => true]],
            'set note' => [SetLineNote::class, McpAccess::Xero, ['line_id' => '@line', 'note' => 'Hi']],
            'update receipt' => [UpdateReceipt::class, McpAccess::Review, ['receipt_id' => '@receipt', 'total' => '5.00']],
            'attach receipt' => [AttachReceipt::class, McpAccess::Xero, ['receipt_id' => '@receipt', 'transaction_id' => '@transaction']],
            'request sync' => [RequestSync::class, McpAccess::Xero, self::NOVEMBER],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function fill(array $arguments, Organisation $organisation, string $lineId): array
    {
        array_walk_recursive($arguments, function (&$value) use ($organisation, $lineId): void {
            $value = match ($value) {
                '@line' => $lineId,
                '@receipt' => $this->document($organisation, 'Corner Hardware', 40)->public_id,
                '@transaction' => $this->purchase($organisation, 'Corner Hardware', 40),
                default => $value,
            };
        });

        return ['organisation' => $organisation->public_id, ...$arguments];
    }

    #[DataProvider('organisationTools')]
    public function test_each_tool_needs_its_access_level(string $tool, McpAccess $needed, array $arguments): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Off, $this->user);
        $this->connectForAttachments($organisation);
        $arguments = $this->fill($arguments, $organisation, $this->line($organisation));

        foreach (McpAccess::cases() as $level) {
            $organisation->mcp_access = $level;
            $organisation->save();

            $response = $this->callTool($tool, $arguments);
            $level->allows($needed)
                ? $response->assertHasNoErrors()
                : $response->assertHasErrors(['AI assistant access for this organisation']);
        }

        $this->assertNull(OrganisationContext::id());
    }

    #[DataProvider('organisationTools')]
    public function test_each_tool_refuses_non_members(string $tool, McpAccess $needed, array $arguments): void
    {
        $other = $this->organisation('Other', McpAccess::Xero);
        $this->organisation('Mine', McpAccess::Xero, $this->user);

        $this->callTool($tool, $this->fill($arguments, $other, $this->line($other)))
            ->assertHasErrors(['Organisation not found, or the user is not a member.']);
        $this->callTool($tool, ['organisation' => 'nope'] + $this->fill($arguments, $other, $this->line($other)))
            ->assertHasErrors(['Organisation not found, or the user is not a member.']);

        $this->assertSame(0, LineReview::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_every_registered_tool_is_covered_by_the_access_tests(): void
    {
        ExpenseReviewServer::actingAs($this->user)->tools()->assertRegistered([
            ListOrganisations::class,
            ...array_column(self::organisationTools(), 0),
        ]);
        $registered = (new \ReflectionProperty(ExpenseReviewServer::class, 'tools'))->getDefaultValue();
        $this->assertEqualsCanonicalizing([ListOrganisations::class, ...array_column(self::organisationTools(), 0)], $registered);
    }

    public function test_list_organisations_hides_data_until_opted_in(): void
    {
        $this->line($this->organisation('Alpha', McpAccess::Read, $this->user));
        $this->line($this->organisation('Beta', McpAccess::Off, $this->user));
        $this->organisation('Not mine', McpAccess::Xero);

        $organisations = $this->structured(ListOrganisations::class)['organisations'];

        $this->assertSame(['Alpha', 'Beta'], array_column($organisations, 'name'));
        $this->assertSame('10.00', $organisations[0]['totals']['not_reviewed']);
        $this->assertArrayNotHasKey('totals', $organisations[1]);
        $this->assertSame('off', $organisations[1]['assistant_access']);
    }

    public function test_search_filters_pages_and_totals_only_this_organisation(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
        $other = $this->organisation('Other', McpAccess::Read, $this->user);
        $this->line($organisation, ['line_amount' => 10, 'occurred_on' => '2026-11-01']);
        $this->line($organisation, ['line_amount' => 20.5, 'occurred_on' => '2026-11-30']);
        $this->line($organisation, ['line_amount' => 5, 'currency_code' => 'EUR']);
        $this->line($organisation, ['line_amount' => 99, 'occurred_on' => '2026-10-31']);
        $this->line($other, ['line_amount' => 1000]);

        $page = $this->structured(SearchExpenseLines::class, [
            'organisation' => $organisation->public_id, ...self::NOVEMBER, 'per_page' => 2, 'page' => 2, 'direction' => 'asc',
        ]);

        $this->assertSame(3, $page['matching_lines']);
        $this->assertSame(['EUR' => '5.00', 'USD' => '30.50'], (array) $page['matching_totals_by_currency']);
        $this->assertSame([2, 2], [$page['page'], $page['pages']]);
        $this->assertSame(['20.50'], array_column($page['lines'], 'amount'));
        $this->assertSame('2026-11-30', $page['lines'][0]['date']);
    }

    public function test_search_needs_both_dates(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);

        $this->callTool(SearchExpenseLines::class, ['organisation' => $organisation->public_id, 'date_from' => '2026-11-01'])
            ->assertHasErrors();
    }

    public function test_search_contacts_skips_archived_and_other_organisations(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
        $this->contact($organisation, 'Zeta Ltd');
        $this->contact($organisation, 'Zeta Old', archived: true);
        $this->contact($this->organisation('Other', McpAccess::Read), 'Zeta Elsewhere');

        $result = $this->structured(SearchContacts::class, ['organisation' => $organisation->public_id, 'name' => 'zeta']);

        $this->assertSame(['Zeta Ltd'], array_column($result['contacts'], 'name'));
        $this->assertFalse($result['more_matches']);
    }

    public function test_sync_status_lists_failed_changes(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
        $lineId = $this->line($organisation);
        [$kind, $parent, $item] = explode('|', $lineId);
        LineReview::create([
            'organisation_id' => $organisation->id, 'source_kind' => $kind, 'parent_transaction_id' => $parent,
            'line_item_id' => $item, 'xero_note_push_error' => 'Boom',
        ]);

        $status = $this->structured(GetSyncStatus::class, ['organisation' => $organisation->public_id]);

        $this->assertSame(1, $status['failed_changes_count']);
        $this->assertSame([['line_id' => $lineId, 'error' => 'Boom']], $status['failed_changes']);
        $this->assertTrue($status['xero_needs_reconnecting']);
    }

    public function test_mark_reviewed_updates_audits_and_sends_nothing_to_xero(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Review, $this->user);
        $ids = [$this->line($organisation), $this->line($organisation)];

        $this->callTool(MarkLinesReviewed::class, ['organisation' => $organisation->public_id, 'line_ids' => $ids, 'reviewed' => true])
            ->assertOk();

        $this->assertSame(2, LineReview::where('is_reviewed', true)->where('user_id', $this->user->id)->count());
        $entry = McpAuditEntry::sole();
        $this->assertSame('mark_lines_reviewed', $entry->tool);
        $this->assertSame('2 lines marked as reviewed', $entry->summary);
        $this->assertEqualsCanonicalizing($ids, $entry->details['line_ids']);
        Queue::assertNothingPushed();
    }

    public function test_unknown_or_foreign_lines_refuse_the_whole_call(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Review, $this->user);
        $mine = $this->line($organisation);
        $foreign = $this->line($this->organisation('Other', McpAccess::Review, $this->user));

        foreach ([$foreign, 'garbage'] as $bad) {
            $this->callTool(MarkLinesReviewed::class, ['organisation' => $organisation->public_id, 'line_ids' => [$mine, $bad], 'reviewed' => true])
                ->assertHasErrors(['Nothing was changed']);
        }

        $this->assertSame(0, LineReview::query()->count());
    }

    public function test_set_invoicing_previews_then_applies_once(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $lineId = $this->line($organisation);
        $invoiced = $this->line($organisation);
        $this->markInvoicedInXero($organisation, $invoiced);
        $contact = $this->contact($organisation, 'Zeta Ltd');
        $arguments = ['organisation' => $organisation->public_id, 'line_ids' => [$lineId, $invoiced], 'needs_invoicing' => true, 'contact_id' => $contact];

        $preview = $this->structured(SetInvoicing::class, $arguments);

        $this->assertSame('confirmation_required', $preview['status']);
        $effects = array_column($preview['preview']['lines'], 'effect', 'line_id');
        $this->assertStringContainsString('Zeta Ltd', $effects[$lineId]);
        $this->assertStringContainsString('Skipped', $effects[$invoiced]);
        $this->assertSame(0, LineReview::query()->count());
        Queue::assertNothingPushed();

        $confirmed = [...$arguments, 'confirmation_token' => $preview['confirmation_token']];
        $result = $this->structured(SetInvoicing::class, $confirmed);

        $this->assertSame([$lineId], $result['updated']);
        $this->assertSame([$invoiced], $result['skipped_already_invoiced']);
        $review = LineReview::sole();
        $this->assertTrue($review->needs_invoicing);
        $this->assertSame($contact, $review->selected_contact_id);
        Queue::assertPushed(PushLineReviewToXeroJob::class, 1);
        $this->assertSame([$lineId], McpAuditEntry::sole()->details['line_ids']);

        $this->callTool(SetInvoicing::class, $confirmed)->assertHasErrors(['Nothing was changed']);
        Queue::assertPushed(PushLineReviewToXeroJob::class, 1);
    }

    public function test_a_confirmation_is_only_good_for_what_was_previewed(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $previewed = $this->line($organisation);
        $swapped = $this->line($organisation);
        $token = fn (): string => $this->structured(SetInvoicing::class, [
            'organisation' => $organisation->public_id, 'line_ids' => [$previewed], 'needs_invoicing' => true,
        ])['confirmation_token'];
        $refused = ['Nothing was changed'];

        $this->callTool(SetInvoicing::class, [
            'organisation' => $organisation->public_id, 'line_ids' => [$swapped], 'needs_invoicing' => true, 'confirmation_token' => $token(),
        ])->assertHasErrors($refused);

        $this->callTool(SetInvoicing::class, [
            'organisation' => $organisation->public_id, 'line_ids' => [$previewed], 'needs_invoicing' => false, 'confirmation_token' => $token(),
        ])->assertHasErrors($refused);

        $stolen = $token();
        $this->user = User::factory()->create();
        $organisation->users()->attach($this->user->id, ['role' => 'reviewer']);
        $this->callTool(SetInvoicing::class, [
            'organisation' => $organisation->public_id, 'line_ids' => [$previewed], 'needs_invoicing' => true, 'confirmation_token' => $stolen,
        ])->assertHasErrors($refused);

        $this->assertSame(0, LineReview::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_confirmation_lapses_when_the_line_changes_after_the_preview(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $lineId = $this->line($organisation);
        [$kind, $parent, $item] = explode('|', $lineId);
        $review = LineReview::create([
            'organisation_id' => $organisation->id, 'source_kind' => $kind, 'parent_transaction_id' => $parent,
            'line_item_id' => $item, 'selected_contact_id' => $this->contact($organisation, 'Zeta Ltd'),
        ]);
        $arguments = ['organisation' => $organisation->public_id, 'line_ids' => [$lineId], 'needs_invoicing' => true];

        // Changes someone makes on the review page after the preview. The new customer has the same name.
        foreach ([
            ['selected_contact_id' => $this->contact($organisation, 'Zeta Ltd')],
            ['needs_invoicing' => true],
            ['needs_invoicing' => false],
        ] as $edit) {
            $token = $this->structured(SetInvoicing::class, $arguments)['confirmation_token'];
            $review->update($edit);

            $this->callTool(SetInvoicing::class, [...$arguments, 'confirmation_token' => $token])
                ->assertHasErrors(['the lines have changed since the preview']);
        }
        Queue::assertNothingPushed();
    }

    public function test_a_long_note_preview_warns_that_xero_cuts_it(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $arguments = ['organisation' => $organisation->public_id, 'line_id' => $this->line($organisation)];

        $short = $this->structured(SetLineNote::class, [...$arguments, 'note' => 'Hi']);
        $long = $this->structured(SetLineNote::class, [...$arguments, 'note' => str_repeat('a', 2000)]);
        // Fewer characters, but each counts twice towards what Xero is sent.
        $wide = $this->structured(SetLineNote::class, [...$arguments, 'note' => str_repeat('漢', 1100)]);
        $this->assertStringContainsString('too long for Xero', $wide['preview']['effect']);

        $this->assertStringNotContainsString('too long', $short['preview']['effect']);
        $this->assertStringContainsString('too long', $long['preview']['effect']);
    }

    public function test_a_change_that_cannot_be_recorded_is_not_made(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $lineId = $this->line($organisation);
        McpAuditEntry::creating(fn () => throw new \RuntimeException('Disk full'));
        $note = ['organisation' => $organisation->public_id, 'line_id' => $lineId, 'note' => 'Hi'];
        $token = $this->structured(SetLineNote::class, $note)['confirmation_token'];

        foreach ([
            [MarkLinesReviewed::class, ['organisation' => $organisation->public_id, 'line_ids' => [$lineId], 'reviewed' => true]],
            [SetLineNote::class, [...$note, 'confirmation_token' => $token]],
            [RequestSync::class, ['organisation' => $organisation->public_id, ...self::NOVEMBER]],
        ] as [$tool, $arguments]) {
            $this->callTool($tool, $arguments)->assertHasErrors();
        }

        $this->assertSame(0, LineReview::query()->count());
        $this->assertSame(0, SyncRun::query()->count());
    }

    public function test_confirming_sends_only_the_part_that_was_previewed(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $lineId = $this->line($organisation);
        $note = ['organisation' => $organisation->public_id, 'line_id' => $lineId, 'note' => 'Hi'];
        $invoicing = ['organisation' => $organisation->public_id, 'line_ids' => [$lineId], 'needs_invoicing' => true];

        $this->callTool(SetLineNote::class, [...$note, 'confirmation_token' => $this->structured(SetLineNote::class, $note)['confirmation_token']])->assertOk();
        $this->callTool(SetInvoicing::class, [...$invoicing, 'confirmation_token' => $this->structured(SetInvoicing::class, $invoicing)['confirmation_token']])->assertOk();

        $this->assertSame(
            [LineReviewPush::Note, LineReviewPush::Invoicing],
            Queue::pushed(PushLineReviewToXeroJob::class)->pluck('only')->all(),
        );
    }

    public function test_checking_sync_status_leaves_an_overdue_sync_alone(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
        $run = SyncRun::create(['organisation_id' => $organisation->id, 'status' => SyncRun::STATUS_QUEUED, 'started_at' => now()]);
        $this->travel(SyncRun::STALE_AFTER_MINUTES + 1)->minutes();

        $status = $this->structured(GetSyncStatus::class, ['organisation' => $organisation->public_id]);

        $this->assertSame('not_responding', $status['recent_syncs'][0]['status']);
        $this->assertSame(SyncRun::STATUS_QUEUED, $run->fresh()->status);
    }

    public function test_searches_take_wildcards_literally(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
        foreach (['A_c', '50% off', 'Wow!', 'C:\\x'] as $text) {
            $this->contact($organisation, $text);
            $this->line($organisation, ['description' => $text]);
        }
        $this->contact($organisation, 'Abc');
        $this->line($organisation, ['description' => 'Abc']);

        foreach (['a_c' => 'A_c', '0% o' => '50% off', 'w!' => 'Wow!', ':\\x' => 'C:\\x'] as $search => $expected) {
            $contacts = $this->structured(SearchContacts::class, ['organisation' => $organisation->public_id, 'name' => $search]);
            $lines = $this->structured(SearchExpenseLines::class, ['organisation' => $organisation->public_id, ...self::NOVEMBER, 'search' => $search]);
            $this->assertSame([$expected], array_column($contacts['contacts'], 'name'));
            $this->assertSame([$expected], array_column($lines['lines'], 'description'));
        }
    }

    public function test_a_confirmation_expires(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $arguments = ['organisation' => $organisation->public_id, 'line_id' => $this->line($organisation), 'note' => 'Hi'];
        $token = $this->structured(SetLineNote::class, $arguments)['confirmation_token'];

        $this->travel(16)->minutes();

        $this->callTool(SetLineNote::class, [...$arguments, 'confirmation_token' => $token])->assertHasErrors(['Nothing was changed']);
    }

    public function test_set_invoicing_checks_the_contact(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $foreign = $this->contact($this->organisation('Other', McpAccess::Xero), 'Elsewhere');
        $base = ['organisation' => $organisation->public_id, 'line_ids' => [$this->line($organisation)]];

        $this->callTool(SetInvoicing::class, [...$base, 'needs_invoicing' => true, 'contact_id' => $foreign])
            ->assertHasErrors(['That contact does not exist']);
        $this->callTool(SetInvoicing::class, [...$base, 'needs_invoicing' => false, 'contact_id' => $this->contact($organisation, 'Zeta')])
            ->assertHasErrors(['contact_id can only be given']);
    }

    public function test_set_note_previews_then_applies(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $arguments = ['organisation' => $organisation->public_id, 'line_id' => $this->line($organisation), 'note' => 'Client dinner'];

        $preview = $this->structured(SetLineNote::class, $arguments);
        $this->assertSame('Client dinner', $preview['preview']['new_note']);
        $this->assertSame(0, LineReview::query()->count());

        $this->callTool(SetLineNote::class, [...$arguments, 'confirmation_token' => $preview['confirmation_token']])->assertOk();

        $this->assertSame('Client dinner', LineReview::sole()->notes);
        Queue::assertPushed(PushLineReviewToXeroJob::class, 1);
    }

    public function test_request_sync_runs_one_at_a_time(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Xero, $this->user);
        $arguments = ['organisation' => $organisation->public_id, ...self::NOVEMBER];

        $this->callTool(RequestSync::class, $arguments)->assertOk();
        $this->callTool(RequestSync::class, $arguments)->assertHasErrors(['already in progress']);

        $this->assertSame(1, SyncRun::query()->count());
        Queue::assertPushed(SyncXeroOrganisationJob::class, fn ($job): bool => $job->initiatedByUserId === $this->user->id);
        $this->callTool(RequestSync::class, [...$arguments, 'date_from' => '2020-01-01'])->assertHasErrors(['366']);
    }

    public function test_review_table_says_whether_lines_can_be_marked(): void
    {
        $organisation = $this->organisation('Acme', McpAccess::Read, $this->user);
        $arguments = ['organisation' => $organisation->public_id];

        $this->assertFalse($this->structured(ShowReviewTable::class, $arguments)['can_mark_reviewed']);
        $organisation->mcp_access = McpAccess::Review;
        $organisation->save();
        $this->assertTrue($this->structured(ShowReviewTable::class, $arguments)['can_mark_reviewed']);

        ExpenseReviewServer::actingAs($this->user)->resource(ReviewTableApp::class)->assertOk()->assertSee('createMcpApp');
    }

    public function test_prompts(): void
    {
        ExpenseReviewServer::actingAs($this->user)
            ->prompt(MonthEndReview::class, ['organisation' => 'Acme', 'month' => '2026-11'])
            ->assertOk()->assertSee(['Acme', '2026-11']);
        ExpenseReviewServer::actingAs($this->user)->prompt(BillableExpenses::class)->assertOk()->assertSee('last month');
        ExpenseReviewServer::actingAs($this->user)->prompt(MonthEndReview::class, ['month' => 'November'])->assertHasErrors();
    }
}
