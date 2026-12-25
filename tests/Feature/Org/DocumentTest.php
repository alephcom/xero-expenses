<?php

namespace Tests\Feature\Org;

use App\Livewire\Org\DocumentInbox;
use App\Livewire\Org\DocumentReview;
use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Documents\DocumentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::DISK);
        Storage::fake('local');
    }

    /** @return array{0: User, 1: Organisation} */
    private function member(string $role = 'reviewer'): array
    {
        $user = User::factory()->create();
        $org = Organisation::create([
            'name' => 'Org '.Str::random(6),
            'slug' => 'org-'.Str::lower(Str::random(8)),
            'xero_tenant_id' => (string) Str::uuid(),
        ]);
        $org->users()->attach($user->id, ['role' => $role]);

        return [$user, $org];
    }

    private function pdf(string $name = 'receipt.pdf', string $body = self::PDF): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $body);
    }

    private function store(Organisation $org, User $user, ?UploadedFile $file = null): Document
    {
        return app(DocumentStore::class)->storeUpload($org, $file ?? $this->pdf(), $user)->document;
    }

    public function test_member_uploads_a_document_to_private_storage(): void
    {
        [$user, $org] = $this->member();

        Livewire::actingAs($user)
            ->test(DocumentInbox::class, ['organisation' => $org])
            ->set('files', [$this->pdf()])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('receipt.pdf')
            ->assertSee('Uploaded.');

        $document = Document::withoutGlobalScopes()->sole();
        $this->assertSame($org->id, $document->organisation_id);
        $this->assertSame('application/pdf', $document->mime);
        $this->assertSame($org->id.'/'.$document->public_id.'/original.pdf', $document->storage_path);
        Storage::disk(Document::DISK)->assertExists($document->storage_path);
        $this->assertSame(DocumentEvent::UPLOADED, DocumentEvent::withoutGlobalScopes()->sole()->event);
    }

    public function test_same_file_is_stored_once_per_organisation(): void
    {
        [$user, $org] = $this->member();
        [$otherUser, $otherOrg] = $this->member();

        $first = $this->store($org, $user);

        Livewire::actingAs($user)
            ->test(DocumentInbox::class, ['organisation' => $org])
            ->set('files', [$this->pdf('copy.pdf')])
            ->call('save')
            ->assertSee('Already uploaded.');

        $this->assertNotSame($first->id, $this->store($otherOrg, $otherUser)->id);
        $this->assertSame(2, Document::withoutGlobalScopes()->count());
        $this->assertSame(1, DocumentEvent::withoutGlobalScopes()->where('event', DocumentEvent::DUPLICATE_UPLOAD)->count());
    }

    public function test_uploading_again_restores_a_missing_file(): void
    {
        [$user, $org] = $this->member();
        $document = $this->store($org, $user);
        Storage::disk(Document::DISK)->delete($document->storage_path);

        $this->store($org, $user);

        Storage::disk(Document::DISK)->assertExists($document->storage_path);
    }

    public function test_unsupported_content_is_reported_and_other_files_are_kept(): void
    {
        [$user, $org] = $this->member();

        Livewire::actingAs($user)
            ->test(DocumentInbox::class, ['organisation' => $org])
            ->set('files', [$this->pdf('page.pdf', '<html><script>alert(1)</script></html>'), $this->pdf()])
            ->call('save')
            ->assertSee('page.pdf')
            ->assertSee('files are supported')
            ->assertSee('Uploaded.');

        $this->assertSame(['receipt.pdf'], Document::withoutGlobalScopes()->pluck('original_filename')->all());
    }

    public function test_too_many_files_are_refused(): void
    {
        [$user, $org] = $this->member();

        Livewire::actingAs($user)
            ->test(DocumentInbox::class, ['organisation' => $org])
            ->set('files', array_map(fn (int $i) => $this->pdf("$i.pdf", self::PDF.$i), range(0, DocumentInbox::MAX_FILES)))
            ->call('save')
            ->assertHasErrors('files');

        $this->assertSame(0, Document::withoutGlobalScopes()->count());
    }

    public function test_member_can_view_and_download_the_file(): void
    {
        [$user, $org] = $this->member();
        $document = $this->store($org, $user);

        $this->actingAs($user)->get(route('orgs.documents', $org))->assertOk()->assertSee('receipt.pdf');
        $this->get(route('orgs.documents.show', [$org, $document->public_id]))
            ->assertOk()
            ->assertSee(route('orgs.documents.file', [$org, $document->public_id]), false)
            ->assertHeader('X-Frame-Options', 'DENY');

        $response = $this->get(route('orgs.documents.file', [$org, $document->public_id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $response->streamedContent());

        $download = $this->get(route('orgs.documents.file', [$org, $document->public_id]).'?download=1');
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_guests_and_non_members_are_refused(): void
    {
        [$user, $org] = $this->member();
        [$stranger] = $this->member('admin');
        $document = $this->store($org, $user);
        $urls = [
            route('orgs.documents', $org),
            route('orgs.documents.show', [$org, $document->public_id]),
            route('orgs.documents.file', [$org, $document->public_id]),
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }

        foreach ($urls as $url) {
            $this->actingAs($stranger)->get($url)->assertForbidden();
        }
    }

    public function test_a_document_cannot_be_reached_through_another_organisation(): void
    {
        [$user, $org] = $this->member();
        [$otherUser, $otherOrg] = $this->member();
        $document = $this->store($org, $user);

        $this->actingAs($otherUser);
        $this->get(route('orgs.documents.show', [$otherOrg, $document->public_id]))->assertNotFound();
        $this->get(route('orgs.documents.file', [$otherOrg, $document->public_id]))->assertNotFound();
        $this->get(route('orgs.documents', $otherOrg))->assertOk()->assertDontSee('receipt.pdf');
    }

    public function test_removed_member_is_refused_on_later_livewire_requests(): void
    {
        [$user, $org] = $this->member();
        $document = $this->store($org, $user);

        $inbox = Livewire::actingAs($user)->test(DocumentInbox::class, ['organisation' => $org]);
        $review = Livewire::actingAs($user)->test(DocumentReview::class, ['organisation' => $org, 'document' => $document->public_id]);
        $org->users()->detach($user->id);

        $inbox->call('save')->assertForbidden();
        $review->call('$refresh')->assertForbidden();
    }

    public function test_dashboard_links_to_documents(): void
    {
        [$user, $org] = $this->member();

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee(route('orgs.documents', $org), false);
    }
}
