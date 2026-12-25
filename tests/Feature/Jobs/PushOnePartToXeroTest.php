<?php

namespace Tests\Feature\Jobs;

use App\Enums\LineReviewPush;
use App\Jobs\PushLineReviewToXeroJob;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Services\Xero\XeroApiClient;
use App\Services\Xero\XeroLineReviewWritebackService;
use App\Services\Xero\XeroSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function push(?LineReviewPush $only, ?string $error = null): void
    {
        $writeback = Mockery::mock(XeroLineReviewWritebackService::class);
        $expectation = $writeback->shouldReceive('push')->once()->withArgs(fn ($org, $review, $part): bool => $part === $only);
        if ($error !== null) {
            $expectation->andThrow(new \RuntimeException($error));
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
        $sync->shouldReceive('refreshLinkedTransactionsForSource');

        // Any other client call, such as reading or deleting a link, fails the mock.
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

    public function test_failures_of_both_parts_need_a_full_push(): void
    {
        $this->push(LineReviewPush::Invoicing, 'Link refused');
        $this->push(LineReviewPush::Note, 'Note refused');
        $this->assertNull($this->review->xero_push_error_part);

        $this->push(LineReviewPush::Note);
        $this->assertSame('Note refused', $this->review->xero_push_error);

        $this->push(null);
        $this->assertNull($this->review->xero_push_error);
    }
}
