<?php

namespace Tests\Feature\Org;

use App\Livewire\Org\DocumentReview;
use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\DocumentExtraction;
use App\Models\DocumentLine;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\DocumentStore;
use App\Services\Documents\Extraction\NumberChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Organisation $org;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::DISK);
        config(['services.anthropic.key' => '']);
        $this->user = User::factory()->create();
        $this->org = $this->organisation($this->user);
    }

    private function organisation(User $user): Organisation
    {
        $org = Organisation::create(['name' => 'Acme', 'slug' => 'a-'.Str::lower(Str::random(8)), 'xero_tenant_id' => (string) Str::uuid()]);
        $org->users()->attach($user->id, ['role' => 'reviewer']);

        return $org;
    }

    private function reading(array $overrides = []): array
    {
        return [
            'kind' => 'receipt', 'documents_in_file' => 1, 'supplier_name' => 'Corner Hardware', 'supplier_tax_number' => '123456789RT0001',
            'invoice_number' => 'A-100', 'document_date' => now()->subDays(2)->toDateString(), 'currency' => 'CAD',
            'subtotal' => '100.00', 'gst' => '5.00', 'pst' => '7.00', 'total' => '112.00', 'amounts_include_tax' => 'no',
            'lines' => [['description' => 'Screws', 'quantity' => '2', 'unit_amount' => '50', 'amount' => '100.00']],
            ...$overrides,
        ];
    }

    private function document(?array $reading = null, ?Organisation $org = null, string $name = 'r.pdf'): Document
    {
        $org ??= $this->org;
        $file = UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% ".Str::random(12)."\n%%EOF\n");
        $document = app(DocumentStore::class)->storeUpload($org, $file, $this->user)->document;

        if ($reading !== null) {
            DocumentExtraction::create(['organisation_id' => $org->id, 'document_id' => $document->id, 'model' => 'm', 'data' => $reading]);
            app(DocumentFields::class)->applyReading($document, $reading);
            $document->update(['status' => Document::STATUS_NEEDS_REVIEW]);
        }

        return $document;
    }

    private function review(Document $document): Testable
    {
        return Livewire::actingAs($this->user)->test(DocumentReview::class, ['organisation' => $this->org, 'document' => $document->public_id]);
    }

    public function test_a_reading_fills_the_fields(): void
    {
        $document = $this->document($this->reading());

        $this->assertSame('cornerhardware', $document->supplier_key);
        $this->assertSame('112.0000', $document->total);
        $this->review($document)
            ->assertSet('form.total', '112.00')
            ->assertSet('lines.0.unit_amount', '50.00')
            ->assertSet('lines.0.quantity', '2')
            ->assertDontSee('I have checked these warnings');
    }

    public function test_edits_are_checked_live_saved_and_logged(): void
    {
        $document = $this->document($this->reading());

        $this->review($document)
            ->set('form.total', '120.00')
            ->assertSee('does not equal the total')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Saved.')
            ->assertSee('Edited: total');

        $this->assertSame('120.0000', $document->refresh()->total);
        $this->assertNotNull($document->edited_at);
        $event = DocumentEvent::withoutGlobalScopes()->where('event', DocumentEvent::EDITED)->sole();
        $this->assertSame(['112.00', '120.00'], $event->meta['changes']['total']);
        $this->assertSame($this->user->id, $event->user_id);
    }

    public function test_lines_can_be_added_and_removed(): void
    {
        $document = $this->document($this->reading());

        $this->review($document)
            ->call('removeLine', 0)
            ->call('addLine')
            ->set('lines.0.description', 'Nails')
            ->set('lines.0.amount', '12,50')
            ->call('save')
            ->assertHasNoErrors();

        $line = DocumentLine::withoutGlobalScopes()->sole();
        $this->assertSame(['Nails', '12.5000'], [$line->description, $line->line_amount]);
    }

    public function test_unreadable_values_are_refused_rather_than_dropped(): void
    {
        $document = $this->document($this->reading());

        $this->review($document)
            ->set('form.total', 'about 100')
            ->set('lines.0.amount', 'x')
            ->set('form.document_date', '2026-02-30')
            ->call('save')
            ->assertHasErrors(['form.total', 'lines.0.amount', 'form.document_date']);

        $this->assertSame('112.0000', $document->refresh()->total);
    }

    public function test_warnings_must_be_accepted_before_ready_and_editing_reopens(): void
    {
        $document = $this->document($this->reading(['total' => '130.00']));

        $component = $this->review($document)->call('markReady')->assertHasErrors('accept');
        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->refresh()->status);

        $component->set('accept', true)->call('markReady')->assertHasNoErrors();
        $document->refresh();
        $this->assertSame(Document::STATUS_READY, $document->status);
        $this->assertSame($this->user->id, $document->reviewed_by);

        $component->set('form.invoice_number', 'A-101')->assertSet('accept', false)->call('save');
        $document->refresh();
        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->status);
        $this->assertNull($document->reviewed_by);
    }

    public function test_values_can_be_typed_in_without_a_reading(): void
    {
        $document = $this->document();

        $this->review($document)->call('markReady')->assertHasErrors(['form.supplier_name', 'form.total']);

        $this->review($document)
            ->set('form.supplier_name', 'Cafe')
            ->set('form.document_date', now()->toDateString())
            ->set('form.currency', 'cad')
            ->set('form.total', '8.50')
            ->set('accept', true)
            ->call('markReady')
            ->assertHasNoErrors();

        $this->assertSame(Document::STATUS_READY, $document->refresh()->status);
    }

    public function test_likely_duplicates_are_flagged_only_within_the_organisation(): void
    {
        $this->document($this->reading(['supplier_name' => 'CORNER  Hardware.', 'invoice_number' => 'a100']), name: 'first.pdf');
        $this->document($this->reading(['invoice_number' => 'Z-9']), name: 'same-day.pdf');
        $this->document($this->reading(), $this->organisation($this->user), 'other-org.pdf');
        $document = $this->document($this->reading());

        $this->review($document)
            ->assertSee('same supplier and number as first.pdf')
            ->assertSee('same supplier, date and total as same-day.pdf')
            ->assertDontSee('other-org.pdf')
            ->call('markReady')
            ->assertHasErrors('accept');
    }

    public function test_a_later_reading_never_overwrites_edits_unless_asked(): void
    {
        $document = $this->document($this->reading());
        $component = $this->review($document)->set('form.supplier_name', 'Corrected Ltd')->call('save');

        app(DocumentFields::class)->applyReading($document->refresh(), $this->reading());
        $this->assertSame('Corrected Ltd', $document->supplier_name);

        $component->call('useReading')->assertSet('form.supplier_name', 'Corner Hardware');
        $this->assertNull($document->refresh()->edited_at);
    }

    public function test_saving_over_someone_elses_change_is_refused(): void
    {
        $document = $this->document($this->reading());
        $mine = $this->review($document);
        $this->review($document)->set('form.total', '150.00')->call('save');

        $mine->set('form.total', '99.00')->call('save')
            ->assertSee('changed while you were editing')
            ->assertSet('form.total', '150.00');

        $this->assertSame('150.0000', $document->refresh()->total);
    }

    public function test_a_duplicate_that_appears_after_ticking_must_be_seen_first(): void
    {
        $document = $this->document($this->reading(['total' => '130.00']));
        $component = $this->review($document)->set('accept', true);

        $this->document($this->reading(['total' => '130.00']), name: 'late.pdf');

        $component->call('markReady')->assertHasErrors('accept')->assertSee('late.pdf')->assertSet('accept', false);
        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->refresh()->status);

        $component->set('accept', true)->call('markReady')->assertHasNoErrors();
        $this->assertSame(Document::STATUS_READY, $document->refresh()->status);
    }

    public function test_a_warning_appearing_on_an_unrelated_render_clears_the_tick(): void
    {
        $document = $this->document($this->reading(['total' => '130.00']));
        $component = $this->review($document)->set('accept', true);

        $this->document($this->reading(['total' => '130.00']), name: 'late.pdf');

        $component->call('$refresh')->assertSee('late.pdf')->assertSet('accept', false)
            ->call('markReady')->assertHasErrors('accept');
        $this->assertSame(Document::STATUS_NEEDS_REVIEW, $document->refresh()->status);
    }

    public function test_an_old_page_cannot_replace_newer_edits_with_the_reading(): void
    {
        $document = $this->document($this->reading());
        $this->review($document)->set('form.total', '150.00')->call('save');
        $old = $this->review($document);
        $this->review($document)->set('form.total', '160.00')->call('save');

        $old->call('useReading')->assertSee('nothing was replaced')->assertSet('form.total', '160.00');

        $this->assertSame('160.0000', $document->refresh()->total);
    }

    public function test_values_the_form_cannot_hold_stay_as_warnings(): void
    {
        $line = ['description' => 'x', 'quantity' => '', 'unit_amount' => '', 'amount' => '0.00'];
        $document = $this->document($this->reading(['subtotal' => 'smudged', 'lines' => array_fill(0, DocumentFields::MAX_LINES + 1, $line)]));

        $this->review($document)
            ->assertSee('could not be read from the document')
            ->assertSee('only the first 200 are kept')
            ->call('markReady')->assertHasErrors('accept')
            ->set('form.subtotal', '100.00')
            ->assertDontSee('could not be read from the document');
    }

    public function test_an_older_duplicate_is_found_behind_a_long_supplier_history(): void
    {
        $this->document($this->reading(), name: 'oldest.pdf');
        $filler = $this->document($this->reading(['invoice_number' => 'F', 'total' => '1.00']));
        for ($i = 0; $i < 60; $i++) {
            $copy = $filler->replicate();
            $copy->fill(['public_id' => (string) Str::ulid(), 'sha256' => hash('sha256', (string) $i)])->save();
        }

        $this->review($this->document($this->reading()))->assertSee('same supplier and number as oldest.pdf');
    }

    public function test_amounts_accept_common_formats(): void
    {
        $this->assertSame('12.50', NumberChecks::decimal('12,50'));
        $this->assertSame('1250', NumberChecks::decimal('1,250'));
        $this->assertSame('1250.00', NumberChecks::decimal('$1,250.00'));
        $this->assertSame('1.459', NumberChecks::decimal('1.459'));
        $this->assertNull(NumberChecks::decimal('12.5.0'));
        $this->assertSame('1.459', DocumentFields::display('1.4590'));
    }
}
