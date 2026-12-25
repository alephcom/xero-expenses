<?php

namespace App\Livewire\Org;

use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\DocumentExtraction;
use App\Models\Organisation;
use App\Services\Documents\DocumentEditor;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\DuplicateFinder;
use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Extraction\NumberChecks;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\Documents\StaleDocumentException;
use App\Support\OrganisationContext;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class DocumentReview extends Component
{
    use AuthorizesRequests;

    public Organisation $organisation;

    #[Locked]
    public string $documentId = '';

    /** The document revision the form was filled from. */
    #[Locked]
    public int $revision = 0;

    /** @var array<string, string> */
    public array $form = [];

    /** @var array<int, array<string, string>> */
    public array $lines = [];

    public bool $accept = false;

    public ?string $notice = null;

    public function mount(Organisation $organisation, string $document): void
    {
        $this->authorize('view', $organisation);
        OrganisationContext::set($organisation->id);
        $this->organisation = $organisation;
        $this->documentId = Document::findForOrganisation($organisation, $document)->public_id;
        $this->load();
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->organisation);
        OrganisationContext::set($this->organisation->id);
    }

    public function dehydrate(): void
    {
        OrganisationContext::set(null);
    }

    /** Anything changed on the form needs its warnings looked at again. */
    public function updated(string $property): void
    {
        if ($property !== 'accept') {
            $this->accept = false;
            $this->notice = null;
        }
    }

    /** Polled while the document is being read. */
    public function refreshReading(): void
    {
        if (! in_array($this->document()->status, Document::PENDING_STATUSES, true)) {
            $this->load();
        }
    }

    /** Read the document, or read it again. */
    public function read(QueueExtraction $queue): void
    {
        $this->authorize('manageDocuments', $this->organisation);

        $queue($this->document());
    }

    public function addLine(): void
    {
        if (count($this->lines) < DocumentFields::MAX_LINES) {
            $this->lines[] = ['description' => '', 'quantity' => '', 'unit_amount' => '', 'amount' => ''];
            $this->accept = false;
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->accept = false;
    }

    public function save(DocumentEditor $editor): void
    {
        $this->store($editor, null);
    }

    public function markReady(DocumentEditor $editor, DocumentFields $fields, NumberChecks $checks, DuplicateFinder $duplicates): void
    {
        $document = $this->document();
        $form = $fields->cleanForm($this->form);

        $missing = array_filter([
            'form.supplier_name' => $form['supplier_name'] === '' ? __('Enter the supplier.') : null,
            'form.document_date' => $form['document_date'] === '' ? __('Enter the date.') : null,
            'form.currency' => $form['currency'] === '' ? __('Enter the currency.') : null,
            'form.total' => $form['total'] === '' ? __('Enter the total.') : null,
        ]);

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        $warnings = $this->warnings($document, $fields, $checks, $duplicates);

        if ($warnings !== [] && ! $this->accept) {
            throw ValidationException::withMessages(['accept' => __('Check the warnings, then tick the box to confirm.')]);
        }

        $this->store($editor, $warnings);
    }

    /** Throw away edits and take the latest reading again. */
    public function useReading(DocumentFields $fields): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $document = $this->document();
        $reading = $this->latestReading($document);

        if ($reading === null || in_array($document->status, Document::PENDING_STATUSES, true)) {
            return;
        }

        $fields->applyReading($document, $reading->data, overwriteEdits: true);
        $document->update(['status' => Document::STATUS_NEEDS_REVIEW, 'failure_message' => null]);
        DocumentEvent::create([
            'organisation_id' => $document->organisation_id,
            'document_id' => $document->id,
            'user_id' => auth()->id(),
            'event' => DocumentEvent::READING_RESTORED,
        ]);
        $this->load();
    }

    public function render(DocumentFields $fields, NumberChecks $checks, DuplicateFinder $duplicates)
    {
        Document::failStale($this->organisation->id);

        $document = $this->document()->load('uploader');

        // The reading finished between polls, or someone else saved: show the current values.
        if ($document->revision !== $this->revision && $document->edited_at === null) {
            $this->load();
        }

        $reading = $this->latestReading($document);
        $pending = in_array($document->status, Document::PENDING_STATUSES, true);

        return view('livewire.org.document-review', [
            'document' => $document,
            'reading' => $reading,
            'pending' => $pending,
            'warnings' => $pending ? [] : $this->warnings($document, $fields, $checks, $duplicates),
            'duplicates' => $pending ? collect() : $duplicates->find($document, $fields->attributes($fields->cleanForm($this->form))),
            'history' => $document->events()->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)->latest('id')->limit(20)->get(),
            'canRead' => DocumentExtractor::isConfigured(),
            'canEdit' => auth()->user()->can('manageDocuments', $this->organisation),
        ]);
    }

    /** @param  list<string>|null  $acceptedWarnings */
    private function store(DocumentEditor $editor, ?array $acceptedWarnings): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $fields = app(DocumentFields::class);
        $form = $fields->cleanForm($this->form);
        $lines = $fields->cleanLines($this->lines);

        $this->validateValues($form, $lines);

        try {
            $editor->save($this->document(), $form, $lines, $this->revision, auth()->user(), $acceptedWarnings);
        } catch (StaleDocumentException) {
            $this->load();
            $this->notice = __('This document changed while you were editing, so nothing was saved. These are the current values.');

            return;
        }

        $this->load();
        $this->notice = $acceptedWarnings === null ? __('Saved.') : __('Marked as ready.');
    }

    /**
     * Refuse values that would be silently dropped when stored.
     *
     * @param  array<string, string>  $form
     * @param  list<array<string, string>>  $lines
     */
    private function validateValues(array $form, array $lines): void
    {
        $amount = fn (string $attribute, mixed $value, Closure $fail) => NumberChecks::decimal($value) === null
            ? $fail(__('Enter a number such as 1234.50.'))
            : null;
        $date = fn (string $attribute, mixed $value, Closure $fail) => NumberChecks::date((string) $value) === null
            ? $fail(__('Enter a valid date.'))
            : null;

        $rules = ['form.currency' => ['nullable', 'regex:/^[A-Z]{3}$/']];
        foreach (DocumentFields::AMOUNTS as $key) {
            $rules["form.$key"] = ['nullable', $amount];
        }
        foreach (DocumentFields::DATES as $key) {
            $rules["form.$key"] = ['nullable', $date];
        }
        foreach (array_keys(DocumentFields::LINE_AMOUNTS) as $key) {
            $rules["lines.*.$key"] = ['nullable', $amount];
        }

        Validator::make(['form' => $form, 'lines' => $lines], $rules, [
            'form.currency.regex' => __('Use a three-letter code such as CAD.'),
        ])->validate();
    }

    /** @return list<string> */
    private function warnings(Document $document, DocumentFields $fields, NumberChecks $checks, DuplicateFinder $duplicates): array
    {
        $form = $fields->cleanForm($this->form);
        $lines = $fields->cleanLines($this->lines);
        $reading = $this->latestReading($document);

        // Nothing read and nothing typed yet: a list of missing values is only noise.
        if ($reading === null && $document->edited_at === null && $lines === [] && $form['supplier_name'] === '' && $form['total'] === '') {
            return [];
        }

        $warnings = $checks->run([
            ...$form,
            'lines' => $lines,
            'documents_in_file' => $reading?->data['documents_in_file'] ?? 1,
        ]);

        foreach ($duplicates->find($document, $fields->attributes($form)) as $match) {
            $warnings[] = $match['reason'] === DuplicateFinder::SAME_NUMBER
                ? __('Possible duplicate: same supplier and number as :file.', ['file' => $match['document']->original_filename])
                : __('Possible duplicate: same supplier, date and total as :file.', ['file' => $match['document']->original_filename]);
        }

        return $warnings;
    }

    private function load(): void
    {
        $fields = app(DocumentFields::class);
        $document = $this->document();

        $this->form = $fields->formFrom($document);
        $this->lines = $fields->linesFrom($document);
        $this->revision = $document->revision;
        $this->accept = false;
        $this->resetValidation();
    }

    private function document(): Document
    {
        return Document::findForOrganisation($this->organisation, $this->documentId);
    }

    /** The last successful reading, which stays available while a newer attempt runs or fails. */
    private function latestReading(Document $document): ?DocumentExtraction
    {
        return DocumentExtraction::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->where('document_id', $document->id)
            ->whereNotNull('data')
            ->latest('id')
            ->first();
    }
}
