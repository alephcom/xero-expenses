<?php

namespace Tests\Feature\Xero;

use App\Exceptions\XeroReauthorizationRequiredException;
use App\Models\Organisation;
use App\Models\XeroConnection;
use App\Services\Xero\XeroOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class XeroInvalidGrantTest extends TestCase
{
    use RefreshDatabase;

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
        $review = \App\Models\LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $org->id, 'source_kind' => 'spend',
            'parent_transaction_id' => 'p', 'line_item_id' => 'l',
        ]);

        $writeback = \Mockery::mock(\App\Services\Xero\XeroLineReviewWritebackService::class);
        $writeback->shouldReceive('push')->andThrow(new XeroReauthorizationRequiredException);

        (new \App\Jobs\PushLineReviewToXeroJob($org->id, 'spend', 'p', 'l'))->handle($writeback);

        $this->assertStringContainsString('reconnect Xero', $review->fresh()->xero_push_error);
    }

    public function test_push_job_retries_instead_of_recording_error_when_connection_was_restored_mid_flight(): void
    {
        $org = Organisation::create(['name' => 'a', 'slug' => 'a', 'xero_tenant_id' => (string) Str::uuid()]);
        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $org->id, 'access_token' => 'new', 'refresh_token' => 'r2',
            'expires_at' => now()->addHour(), 'token_type' => 'Bearer', 'scopes' => 'x',
        ]);
        $review = \App\Models\LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $org->id, 'source_kind' => 'spend',
            'parent_transaction_id' => 'p', 'line_item_id' => 'l',
        ]);

        $writeback = \Mockery::mock(\App\Services\Xero\XeroLineReviewWritebackService::class);
        $writeback->shouldReceive('push')->andThrow(new XeroReauthorizationRequiredException);

        \Illuminate\Support\Facades\Queue::fake();

        (new \App\Jobs\PushLineReviewToXeroJob($org->id, 'spend', 'p', 'l'))->handle($writeback);

        // A fresh job gets a fresh retry window; it carries a bounded retry counter.
        \Illuminate\Support\Facades\Queue::assertPushed(
            \App\Jobs\PushLineReviewToXeroJob::class,
            fn ($j) => $j->reauthRetries === 1 && $j->delay === 10,
        );
        $this->assertNull($review->fresh()->xero_push_error);

        // After the retry budget is spent the reconnect message is recorded instead of looping.
        (new \App\Jobs\PushLineReviewToXeroJob($org->id, 'spend', 'p', 'l', 3))->handle($writeback);
        $this->assertStringContainsString('reconnect Xero', $review->fresh()->xero_push_error);
    }

    public function test_push_job_created_without_constructor_defaults_retry_counter_to_zero(): void
    {
        // Jobs queued before reauthRetries existed unserialize without running the constructor.
        $job = (new \ReflectionClass(\App\Jobs\PushLineReviewToXeroJob::class))->newInstanceWithoutConstructor();

        $this->assertSame(0, $job->reauthRetries);
    }
}
