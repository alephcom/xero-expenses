<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpAccess;
use App\Jobs\SyncXeroReviewerAccessJob;
use App\Livewire\Profile\ConnectedAssistants;
use App\Models\McpAuditEntry;
use App\Models\User;
use App\Support\AssistantConnectionLock;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Events\AccessTokenCreated;
use Livewire\Livewire;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use CreatesExpenseData;
    use RefreshDatabase;

    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private static ?array $keys = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        if (self::$keys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            openssl_pkey_export($key, $private);
            self::$keys = [$private, openssl_pkey_get_details($key)['key']];
        }
        config(['passport.private_key' => self::$keys[0], 'passport.public_key' => self::$keys[1]]);
    }

    private function register(string $redirect = self::CALLBACK): TestResponse
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirect]]);
    }

    private function authorizeUrl(string $clientId, string $verifier): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'scope' => 'mcp:use',
            'state' => 'the-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * @return array{client_id: string, access_token: string, refresh_token: string}
     */
    private function connect(User $user): array
    {
        $clientId = $this->register()->assertCreated()->json('client_id');
        $verifier = Str::random(64);

        $this->actingAs($user, 'web')->get($this->authorizeUrl($clientId, $verifier))->assertOk();
        $redirect = $this->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('the-state', $query['state']);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ])->assertOk()->json();
        $this->assertSame(3600, $tokens['expires_in']);
        $this->forgetSignIn();

        return ['client_id' => $clientId, ...$tokens];
    }

    /** The assistant has no browser session, and guards cache their user between test requests. */
    private function forgetSignIn(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        Auth::shouldUse('web');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callTool(?string $token, string $tool = 'list_organisations', array $arguments = []): TestResponse
    {
        $this->forgetSignIn();

        return $this->withHeaders([
            'Accept' => 'application/json, text/event-stream',
            ...($token !== null ? ['Authorization' => 'Bearer '.$token] : []),
        ])->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ]);
    }

    public function test_unauthenticated_calls_point_to_the_sign_in_metadata(): void
    {
        $header = $this->callTool(null)->assertUnauthorized()->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', $header);

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()
            ->assertJson(['resource' => 'http://localhost/mcp', 'authorization_servers' => ['http://localhost']]);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJson(['registration_endpoint' => 'http://localhost/oauth/register', 'code_challenge_methods_supported' => ['S256']]);
    }

    public function test_a_browser_session_is_not_enough(): void
    {
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized();
    }

    public function test_only_known_redirect_domains_can_register(): void
    {
        $this->register('https://evil.example/callback')->assertStatus(400)->assertJson(['error' => 'invalid_redirect_uri']);
        $this->register('https://claude.ai.evil.example/callback')->assertStatus(400);
        $this->register('http://localhost:3118/callback')->assertCreated();
    }

    public function test_connect_call_and_audit_the_client(): void
    {
        $user = User::factory()->create();
        $organisation = $this->organisation('Acme', McpAccess::Review, $user);
        $lineId = $this->line($organisation);
        $tokens = $this->connect($user);

        $this->callTool($tokens['access_token'])->assertOk()
            ->assertJsonPath('result.structuredContent.organisations.0.name', 'Acme');

        $this->callTool($tokens['access_token'], 'mark_lines_reviewed', [
            'organisation' => $organisation->public_id, 'line_ids' => [$lineId], 'reviewed' => true,
        ])->assertOk()->assertJsonPath('result.isError', false);
        $entry = McpAuditEntry::withoutGlobalScopes()->sole();
        $this->assertSame('Claude', $entry->client_name);
        $this->assertSame($user->id, $entry->user_id);

        // Removing the member takes effect on the next call, even with a live token.
        $organisation->users()->detach($user->id);
        $this->callTool($tokens['access_token'], 'search_expense_lines', ['organisation' => $organisation->public_id])
            ->assertOk()->assertJsonPath('result.isError', true);
    }

    public function test_guests_sign_in_first_and_come_back_to_the_consent_screen(): void
    {
        $url = $this->authorizeUrl($this->register()->json('client_id'), 'x');

        $this->get($url)->assertRedirect(route('login'));

        parse_str(parse_url($url, PHP_URL_QUERY), $expected);
        parse_str(parse_url(session('url.intended'), PHP_URL_QUERY), $intended);
        $this->assertEqualsCanonicalizing($expected, $intended);
        $this->assertStringStartsWith(url('/oauth/authorize'), session('url.intended'));
    }

    public function test_consent_screen_names_the_destination_and_levels(): void
    {
        $user = User::factory()->create();
        $this->organisation('Acme', McpAccess::Read, $user);
        $url = $this->authorizeUrl($this->register()->json('client_id'), Str::random(64));

        $response = $this->actingAs($user, 'web')->get($url)->assertOk()
            ->assertSee('claude.ai')->assertSee('Acme')->assertSee('Read only')
            ->assertSee('Only use this with a Claude Team plan that is set not to train on your data.');

        // form-action would block the redirect back to the assistant after approving.
        $this->assertStringNotContainsString('form-action', implode(' ', $response->headers->all('content-security-policy')));
        $this->assertStringContainsString("form-action 'self'", $this->get('/dashboard')->headers->get('content-security-policy'));
    }

    public function test_disconnecting_stops_access_and_renewal(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connect($user);
        $this->callTool($tokens['access_token'])->assertOk();
        $this->forgetSignIn();

        Livewire::actingAs($user)->test(ConnectedAssistants::class)
            ->assertSee('Last active')
            ->call('disconnect', $tokens['client_id'])
            ->assertDontSee('Last active');

        $this->callTool($tokens['access_token'])->assertUnauthorized();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400);
    }

    public function test_renewals_and_disconnects_lock_the_client_until_they_are_saved(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connect($user);
        $outside = DB::transactionLevel();
        $clientQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$clientQueries, $outside): void {
            if (str_starts_with(str_replace(['"', '`'], '', $query->sql), 'select id from oauth_clients') && DB::transactionLevel() > $outside) {
                $clientQueries[] = $query->bindings;
            }
        });
        $levelDuringRenewal = null;
        Event::listen(AccessTokenCreated::class, function () use (&$levelDuringRenewal): void {
            $levelDuringRenewal = DB::transactionLevel();
        });

        // The body names the client that is used, so a different one in the header must not divert the lock.
        $other = (string) Str::uuid();
        $this->withBasicAuth($other, '')->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token'],
        ])->assertOk();
        $this->assertGreaterThan($outside, $levelDuringRenewal);

        $this->forgetSignIn();
        Livewire::actingAs($user)->test(ConnectedAssistants::class)->call('disconnect', $tokens['client_id']);

        $this->assertSame([[$tokens['client_id'], $other], [$tokens['client_id']]], $clientQueries);
    }

    public function test_only_client_ids_a_uuid_column_accepts_are_locked(): void
    {
        $id = (string) Str::uuid();
        $forms = [$id, '{'.$id.'}', str_replace('-', '', $id)];
        DB::enableQueryLog();

        AssistantConnectionLock::hold([...$forms, 'another-client', '', '{'.$id, $id."\n", 'a-'.str_repeat('b', 31)], fn (): null => null);

        $this->assertSame($forms, DB::getQueryLog()[0]['bindings']);
    }

    public function test_one_user_cannot_disconnect_anothers_assistant(): void
    {
        $tokens = $this->connect(User::factory()->create());

        Livewire::actingAs(User::factory()->create())->test(ConnectedAssistants::class)
            ->assertDontSee('Last active')
            ->call('disconnect', $tokens['client_id']);

        $this->callTool($tokens['access_token'])->assertOk();
    }

    public function test_tokens_can_be_renewed(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connect($user);

        $renewed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();

        $this->callTool($renewed['access_token'])->assertOk();
        $this->callTool($tokens['access_token'])->assertUnauthorized();
        $this->forgetSignIn();
        Livewire::actingAs($user)->test(ConnectedAssistants::class)
            ->assertSee('Disconnect')
            ->assertSee('Only use this with a Claude Team plan that is set not to train on your data.');
    }

    public function test_xero_granted_access_is_rechecked_while_in_use(): void
    {
        $user = User::factory()->create();
        $this->organisation('Acme', McpAccess::Read, $user, source: 'xero_sso');
        $token = $this->connect($user)['access_token'];

        $this->callTool($token)->assertOk();
        $this->callTool($token)->assertOk();
        Queue::assertPushed(SyncXeroReviewerAccessJob::class, 1);

        $this->travel(7)->hours();
        $renewed = $this->connect($user)['access_token'];
        $this->callTool($renewed)->assertOk();
        Queue::assertPushed(SyncXeroReviewerAccessJob::class, 2);
    }

    public function test_access_granted_another_way_is_not_rechecked(): void
    {
        $user = User::factory()->create();
        $this->organisation('Acme', McpAccess::Read, $user);

        $this->callTool($this->connect($user)['access_token'])->assertOk();

        Queue::assertNotPushed(SyncXeroReviewerAccessJob::class);
    }
}
