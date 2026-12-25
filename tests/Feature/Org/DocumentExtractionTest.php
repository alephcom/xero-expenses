<?php

namespace Tests\Feature\Org;

use Anthropic\Client;
use App\Jobs\ExtractDocumentJob;
use App\Livewire\Org\DocumentInbox;
use App\Livewire\Org\DocumentReview;
use App\Models\Document;
use App\Models\DocumentExtraction;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Documents\DocumentStore;
use App\Services\Documents\Extraction\FilePreparer;
use App\Services\Documents\Extraction\NumberChecks;
use App\Services\Documents\Extraction\QueueExtraction;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

class DocumentExtractionTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    /** @var list<RequestInterface> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::DISK);
        Storage::fake('local');
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.model' => 'claude-opus-5-6']);
    }

    /** The real SDK with a fake network, so what is sent is what would reach the API. */
    private function fakeClaude(ResponseInterface ...$responses): void
    {
        $transport = new class($responses, $this->sent) implements ClientInterface
        {
            public function __construct(private array $responses, private array &$sent) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = $request;

                return array_shift($this->responses) ?? throw new \RuntimeException('No response left.');
            }
        };

        $this->app->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['maxRetries' => 0, 'transporter' => $transport]));
    }

    private function answer(array $data, string $stopReason = 'end_turn'): Response
    {
        return new Response(200, ['content-type' => 'application/json'], json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-6',
            'content' => [['type' => 'text', 'text' => json_encode($data)]],
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 4000, 'output_tokens' => 500],
        ]));
    }

    private function receipt(array $overrides = []): array
    {
        return [
            'kind' => 'receipt',
            'documents_in_file' => 1,
            'supplier_name' => 'Corner Hardware',
            'supplier_tax_number' => '123456789 RT 0001',
            'supplier_qst_number' => '',
            'invoice_number' => 'A-100',
            'document_date' => now()->subDays(2)->toDateString(),
            'due_date' => '',
            'currency' => 'CAD',
            'subtotal' => '100.00',
            'gst' => '5.00',
            'hst' => '',
            'pst' => '7.00',
            'qst' => '',
            'tip' => '',
            'rounding' => '',
            'total' => '112.00',
            'notes' => '',
            'amounts_include_tax' => 'no',
            'lines' => [['description' => 'Screws', 'quantity' => '2', 'unit_amount' => '50.00', 'amount' => '100.00']],
            ...$overrides,
        ];
    }

    /** @return array{0: User, 1: Organisation} */
    private function member(): array
    {
        $user = User::factory()->create();
        $org = Organisation::create(['name' => 'Acme', 'slug' => 'a-'.Str::lower(Str::random(8)), 'xero_tenant_id' => (string) Str::uuid()]);
        $org->users()->attach($user->id, ['role' => 'reviewer']);

        return [$user, $org];
    }

    private function document(Organisation $org, User $user): Document
    {
        return app(DocumentStore::class)->storeUpload($org, UploadedFile::fake()->createWithContent('r.pdf', self::PDF), $user)->document;
    }

    private function runJob(Document $document): void
    {
        app()->call([new ExtractDocumentJob($document->organisation_id, $document->id), 'handle']);
    }

    public function test_upload_queues_reading_on_the_documents_queue(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();

        Livewire::actingAs($user)->test(DocumentInbox::class, ['organisation' => $org])
            ->set('files', [UploadedFile::fake()->createWithContent('r.pdf', self::PDF)])
            ->call('save')
            ->assertSee('Waiting to be read');

        Queue::assertPushedOn('documents', ExtractDocumentJob::class);
        $this->assertFalse(app(QueueExtraction::class)(Document::withoutGlobalScopes()->sole()), 'Already queued.');
        Queue::assertPushed(ExtractDocumentJob::class, 1);
    }

    public function test_without_a_key_documents_are_stored_but_not_queued(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => '']);
        [$user, $org] = $this->member();

        Livewire::actingAs($user)->test(DocumentInbox::class, ['organisation' => $org])
            ->set('files', [UploadedFile::fake()->createWithContent('r.pdf', self::PDF)])
            ->call('save')
            ->assertSee('ANTHROPIC_API_KEY is not set');

        Queue::assertNothingPushed();
        $this->assertSame(Document::STATUS_RECEIVED, Document::withoutGlobalScopes()->sole()->status);
    }

    public function test_a_document_is_read_and_checked(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();
        $document = $this->document($org, $user);
        app(QueueExtraction::class)($document);
        $this->fakeClaude($this->answer($this->receipt()));

        $this->runJob($document);

        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->refresh()->status);
        $extraction = DocumentExtraction::withoutGlobalScopes()->sole();
        $this->assertSame('Corner Hardware', $extraction->data['supplier_name']);
        $this->assertSame([], $extraction->warnings);
        $this->assertSame([4000, 500], [$extraction->input_tokens, $extraction->output_tokens]);

        $request = $this->sent[0];
        $body = json_decode((string) $request->getBody(), true);
        $this->assertStringEndsWith('/v1/messages', $request->getUri()->getPath());
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertSame('claude-opus-5-6', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('medium', $body['output_config']['effort']);
        $this->assertFalse($body['output_config']['format']['schema']['additionalProperties']);
        $this->assertSame('application/pdf', $body['messages'][0]['content'][0]['source']['media_type']);
        $this->assertSame(self::PDF, base64_decode($body['messages'][0]['content'][0]['source']['data']));
        $this->assertArrayNotHasKey('tools', $body);

        Livewire::actingAs($user)->test(DocumentReview::class, ['organisation' => $org, 'document' => $document->public_id])
            ->assertSet('form.supplier_name', 'Corner Hardware')->assertSet('form.total', '112.00')
            ->assertSet('lines.0.description', 'Screws')->assertSee('Read again');
    }

    public function test_text_from_a_document_is_escaped(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();
        $document = $this->document($org, $user);
        app(QueueExtraction::class)($document);
        $this->fakeClaude($this->answer($this->receipt(['supplier_name' => '<script>alert(1)</script>'])));
        $this->runJob($document);

        $this->actingAs($user)->get(route('orgs.documents.show', [$org, $document->public_id]))
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)', false);
    }

    public function test_a_refusal_fails_and_can_be_retried(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();
        $document = $this->document($org, $user);
        app(QueueExtraction::class)($document);
        $this->fakeClaude($this->answer([], 'refusal'));

        $this->runJob($document);

        $this->assertSame(Document::STATUS_FAILED, $document->refresh()->status);
        $this->assertStringContainsString('declined', $document->failure_message);

        Livewire::actingAs($user)->test(DocumentReview::class, ['organisation' => $org, 'document' => $document->public_id])
            ->assertSee('Retry')
            ->call('read')
            ->assertSee('Waiting to be read');

        Queue::assertPushed(ExtractDocumentJob::class, 2);
    }

    public function test_a_busy_api_leaves_the_document_waiting_to_try_again(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();
        $document = $this->document($org, $user);
        app(QueueExtraction::class)($document);
        $this->fakeClaude(new Response(529, ['content-type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"busy"}}'));

        $this->runJob($document);

        $this->assertSame(Document::STATUS_QUEUED, $document->refresh()->status);
    }

    public function test_a_rejected_request_fails_without_retrying(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();
        $document = $this->document($org, $user);
        app(QueueExtraction::class)($document);
        $this->fakeClaude(new Response(401, ['content-type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"no"}}'));

        $this->runJob($document);

        $this->assertSame(Document::STATUS_FAILED, $document->refresh()->status);
        $this->assertStringContainsString('API key', $document->failure_message);
    }

    public function test_work_abandoned_by_the_queue_is_failed(): void
    {
        Queue::fake();
        [$user, $org] = $this->member();
        $document = $this->document($org, $user);
        app(QueueExtraction::class)($document);

        $this->travel(Document::STALE_AFTER_MINUTES + 1)->minutes();
        Document::failStale($org->id);

        $this->assertSame(Document::STATUS_FAILED, $document->refresh()->status);
    }

    public function test_number_checks_flag_problems(): void
    {
        $checks = new NumberChecks;
        $warnings = implode("\n", $checks->run($this->receipt([
            'total' => '130.00', 'gst' => '9.00', 'hst' => '13.00', 'supplier_tax_number' => '', 'document_date' => '2020-02-30', 'currency' => '',
        ])));

        foreach (['does not equal the total', 'GST is higher', 'Both GST and HST', 'No GST/HST number', 'No readable document date', 'No currency'] as $expected) {
            $this->assertStringContainsString($expected, $warnings);
        }

        // Cash rounding that is not printed, and tax-inclusive lines, are fine.
        $this->assertSame([], $checks->run($this->receipt(['total' => '112.02'])));
        $this->assertSame([], $checks->run($this->receipt([
            'amounts_include_tax' => 'yes',
            'lines' => [['description' => 'Screws', 'quantity' => '1', 'unit_amount' => '112.00', 'amount' => '112.00']],
        ])));
    }

    public function test_large_photos_are_reduced_before_sending(): void
    {
        ob_start();
        imagepng(imagecreatetruecolor(4000, 1000));
        $file = (new FilePreparer)->prepare((string) ob_get_clean(), 'image/png');

        $this->assertSame('image/jpeg', $file->mime);
        $this->assertSame([2576, 644], array_slice(getimagesizefromstring($file->contents), 0, 2));
    }

    public function test_a_heic_photo_that_cannot_be_converted_fails_clearly(): void
    {
        Process::fake(['*' => Process::result(exitCode: 1)]);
        $this->expectExceptionMessage('HEIC');

        (new FilePreparer)->prepare('not really heic', 'image/heic');
    }

    public function test_evaluate_command_scores_a_sample(): void
    {
        $directory = sys_get_temp_dir().'/eval-'.Str::random(8);
        mkdir($directory);
        file_put_contents($directory.'/a.pdf', self::PDF);
        file_put_contents($directory.'/a.expected.json', json_encode(['total' => '112', 'supplier_name' => 'corner hardware', 'gst' => '6.00']));
        $this->fakeClaude($this->answer($this->receipt()));

        $this->artisan('documents:evaluate', ['path' => $directory, '--force' => true])
            ->expectsOutputToContain('wrong gst')
            ->assertSuccessful();

        array_map('unlink', glob($directory.'/*'));
        rmdir($directory);
    }
}
