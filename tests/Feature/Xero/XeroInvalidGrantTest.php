<?php

namespace Tests\Feature\Xero;

use App\Enums\LineReviewPush;
use App\Exceptions\XeroReauthorizationRequiredException;
use App\Jobs\PushLineReviewToXeroJob;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\XeroConnection;
use App\Services\Xero\XeroLineReviewWritebackService;
use App\Services\Xero\XeroOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class XeroInvalidGrantTest extends TestCase
{
    use RefreshDatabase;

    private const PARENT = '0b7f8f0e-5d0c-4c57-9a51-3f3c1f5a7e01';

    private const LINE = '0b7f8f0e-5d0c-4c57-9a51-3f3c1f5a7e02';

    public function test_invalid_grant_flags_connection_and_batch_peers_for_reauthorization(): void
    {
        $batch = (string) Str::uuid();
        $connections = [];
        foreach (['a', 'b'] as $slug) {
            $org = Organisation::create([
                'name' => $slug, 'slug' => $slug,
                'xero_tenant_id' => (string) Str::uuid(), 'oauth_batch_id' => $batch,
            ]);
            $connections[] = XeroConnection::withoutGlobalScopes()->create([
                'organisation_id' => $org->id,
                'access_token' => 'old', 'refresh_token' => 'dead',
                'expires_at' => now()->subHour(), 'token_type' => 'Bearer', 'scopes' => 'x',
            ]);
        }

        Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Refresh token not found'], 400)]);

        try {
            app(XeroOAuthService::class)->refreshConnectionTokens($connections[0], 'old');
            $this->fail('Expected exception.');
        } catch (XeroReauthorizationRequiredException) {
        }

        foreach ($connections as $c) {
            $this->assertTrue(XeroConnection::withoutGlobalScopes()->find($c->id)->needsReauthorization());
        }
    }

    public function test_successful_refresh_clears_flag(): void
    {
        $org = Organisation::create(['name' => 'a', 'slug' => 'a', 'xero_tenant_id' => (string) Str::uuid()]);
        $c = XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $org->id, 'access_token' => 'old', 'refresh_token' => 'r',
            'expires_at' => now()->subHour(), 'token_type' => 'Bearer', 'scopes' => 'x',
            'reauthorization_required_at' => now(),
        ]);

        Http::fake(['*' => Http::response(['access_token' => 'new', 'refresh_token' => 'r2', 'expires_in' => 1800])]);

        app(XeroOAuthService::class)->refreshConnectionTokens($c, 'old');

        $this->assertFalse($c->fresh()->needsReauthorization());
    }

    public function test_push_job_records_reauth_message_on_review_without_failing(): void
    {
        $org = Organisation::create(['name' => 'a', 'slug' => 'a', 'xero_tenant_id' => (string) Str::uuid()]);
        $review = LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $org->id, 'source_kind' => 'spend',
            'parent_transaction_id' => self::PARENT, 'line_item_id' => self::LINE,
        ]);

        $writeback = \Mockery::mock(XeroLineReviewWritebackService::class);
        $writeback->shouldReceive('push')->andThrow(new XeroReauthorizationRequiredException);

        (new PushLineReviewToXeroJob($org->id, 'spend', self::PARENT, self::LINE, only: LineReviewPush::Note))->handle($writeback);

        $this->assertStringContainsString('reconnect Xero', $review->fresh()->xero_note_push_error);
    }

    public function test_push_job_retries_instead_of_recording_error_when_connection_was_restored_mid_flight(): void
    {
        $org = Organisation::create(['name' => 'a', 'slug' => 'a', 'xero_tenant_id' => (string) Str::uuid()]);
        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $org->id, 'access_token' => 'new', 'refresh_token' => 'r2',
            'expires_at' => now()->addHour(), 'token_type' => 'Bearer', 'scopes' => 'x',
        ]);
        $review = LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $org->id, 'source_kind' => 'spend',
            'parent_transaction_id' => self::PARENT, 'line_item_id' => self::LINE,
        ]);

        $writeback = \Mockery::mock(XeroLineReviewWritebackService::class);
        $writeback->shouldReceive('push')->andThrow(new XeroReauthorizationRequiredException);

        Queue::fake();

        (new PushLineReviewToXeroJob($org->id, 'spend', self::PARENT, self::LINE, only: LineReviewPush::Note))->handle($writeback);

        // A fresh job gets a fresh retry window; it carries a bounded retry counter.
        Queue::assertPushed(
            PushLineReviewToXeroJob::class,
            fn ($j) => $j->reauthRetries === 1 && $j->delay === 10,
        );
        $this->assertNull($review->fresh()->xero_note_push_error);

        // After the retry budget is spent the reconnect message is recorded instead of looping.
        (new PushLineReviewToXeroJob($org->id, 'spend', self::PARENT, self::LINE, 3, LineReviewPush::Note))->handle($writeback);
        $this->assertStringContainsString('reconnect Xero', $review->fresh()->xero_note_push_error);
    }

    public function test_push_job_retries_when_the_connection_is_restored_just_before_its_error_is_recorded(): void
    {
        Queue::fake();
        $org = Organisation::create(['name' => 'a', 'slug' => 'a', 'xero_tenant_id' => (string) Str::uuid()]);
        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $org->id, 'access_token' => 'old', 'refresh_token' => 'r',
            'expires_at' => now()->addHour(), 'token_type' => 'Bearer', 'scopes' => 'x',
            'reauthorization_required_at' => now(),
        ]);
        $review = LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $org->id, 'source_kind' => 'spend',
            'parent_transaction_id' => self::PARENT, 'line_item_id' => self::LINE,
        ]);
        $writeback = \Mockery::mock(XeroLineReviewWritebackService::class);
        $writeback->shouldReceive('push')->andThrow(new XeroReauthorizationRequiredException);
        // Logged between the job's first look at the connection and its error being saved.
        Log::shouldReceive('warning')->once()->andReturnUsing(
            fn () => XeroConnection::withoutGlobalScopes()->where('organisation_id', $org->id)->update(['reauthorization_required_at' => null]),
        );

        (new PushLineReviewToXeroJob($org->id, 'spend', self::PARENT, self::LINE, only: LineReviewPush::Note))->handle($writeback);

        Queue::assertPushed(PushLineReviewToXeroJob::class, 1);
        $this->assertStringContainsString('reconnect Xero', $review->fresh()->xero_note_push_error);
    }

    public function test_push_job_the_queue_gave_up_on_shows_an_error_on_the_line(): void
    {
        $org = Organisation::create(['name' => 'a', 'slug' => 'a', 'xero_tenant_id' => (string) Str::uuid()]);
        $review = LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $org->id, 'source_kind' => 'spend',
            'parent_transaction_id' => self::PARENT, 'line_item_id' => self::LINE,
            'invoicing_push_pending_at' => now(),
        ]);
        PushLineReviewToXeroJob::dispatch($org->id, 'spend', self::PARENT, self::LINE, 0, LineReviewPush::Invoicing)
            ->onConnection('database');

        $this->travel(31)->minutes();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);

        $review->refresh();
        $this->assertSame(PushLineReviewToXeroJob::GAVE_UP_MESSAGE, $review->xero_push_error);
        $this->assertNull($review->xero_note_push_error);
        $this->assertNotNull($review->invoicing_push_pending_at);
    }

    public function test_push_job_created_without_constructor_defaults_retry_counter_to_zero(): void
    {
        // Jobs queued before reauthRetries existed unserialize without running the constructor.
        $job = (new \ReflectionClass(PushLineReviewToXeroJob::class))->newInstanceWithoutConstructor();

        $this->assertSame(0, $job->reauthRetries);
    }
}
