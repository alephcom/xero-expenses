<?php

namespace Tests\Feature\Public;

use App\Mail\AccountRequested;
use App\Models\AccountRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RequestAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_ok_for_guests(): void
    {
        $this->get(route('request-access'))->assertOk();
    }

    public function test_page_redirects_signed_in_users(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('request-access'))
            ->assertRedirect();
    }

    public function test_validation_errors(): void
    {
        config(['app.contact_email' => 'inbox@example.com']);

        $this->from(route('request-access'))
            ->post(route('request-access.store'), [])
            ->assertSessionHasErrors(['name', 'email']);
    }

    public function test_returns_503_when_not_configured(): void
    {
        config(['app.contact_email' => null]);

        $this->post(route('request-access.store'), $this->payload())->assertStatus(503);
        $this->assertDatabaseCount('account_requests', 0);
    }

    public function test_request_is_stored_and_admin_notified(): void
    {
        Mail::fake();
        config(['app.contact_email' => 'inbox@example.com']);

        $this->from(route('request-access'))
            ->post(route('request-access.store'), $this->payload(['email' => 'New@Example.com']))
            ->assertRedirect(route('request-access'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('account_requests', ['email' => 'new@example.com', 'company' => 'Acme']);
        Mail::assertSent(AccountRequested::class, fn ($m) => $m->hasTo('inbox@example.com'));
    }

    public function test_duplicate_pending_request_is_ignored_silently(): void
    {
        Mail::fake();
        config(['app.contact_email' => 'inbox@example.com']);

        $this->post(route('request-access.store'), $this->payload());
        $this->post(route('request-access.store'), $this->payload(['email' => 'USER@example.com']))
            ->assertSessionHas('status');

        $this->assertSame(1, AccountRequest::count());
        Mail::assertSentCount(1);
    }

    public function test_mail_failure_rolls_back_so_a_retry_is_not_treated_as_duplicate(): void
    {
        config(['app.contact_email' => 'inbox@example.com']);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        $this->withoutExceptionHandling();

        try {
            $this->post(route('request-access.store'), $this->payload());
            $this->fail('Expected the mail failure to propagate.');
        } catch (\RuntimeException) {
        }

        $this->assertDatabaseCount('account_requests', 0);
    }

    public function test_turnstile_required_when_configured(): void
    {
        Mail::fake();
        Http::fake();
        config([
            'app.contact_email' => 'inbox@example.com',
            'services.turnstile.site_key' => 'k',
            'services.turnstile.secret_key' => 's',
        ]);

        $this->from(route('request-access'))
            ->post(route('request-access.store'), $this->payload())
            ->assertSessionHasErrors(['cf-turnstile-response']);

        $this->assertDatabaseCount('account_requests', 0);
        Mail::assertNothingSent();
    }

    /** @param array<string, string> $o */
    private function payload(array $o = []): array
    {
        return array_merge(['name' => 'A User', 'email' => 'user@example.com', 'company' => 'Acme', 'message' => 'Hi'], $o);
    }
}
