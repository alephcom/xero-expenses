<?php

namespace App\Livewire\Org;

use App\Models\Document;
use App\Models\DocumentExtraction;
use App\Models\DocumentMatchDismissal;
use App\Models\Organisation;
use App\Models\XeroContact;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\DocumentEditor;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\DuplicateFinder;
use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Extraction\NumberChecks;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\Documents\Matching\MatchCandidate;
use App\Services\Documents\Matching\TransactionMatcher;
use App\Services\Documents\Publishing\ApproveAttachment;
use App\Services\Documents\Publishing\PublishException;
use App\Services\Documents\StaleDocumentException;
use App\Support\OrganisationContext;
use App\Support\TextSearch;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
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

    /** The warnings and duplicates last shown, so only those can be confirmed. */
    #[Locked]
    public array $shownWarnings = [];

    /** The reading last shown, so "use the reading" cannot apply one nobody saw. */
    #[Locked]
    public ?int $shownReadingId = null;

    public ?string $notice = null;

    public ?string $problem = null;

    /** The purchase the panel was opened from, to attach to. */
    #[Locked]
    public ?string $target = null;

    public string $purchaseSearch = '';

    public function mount(Organisation $organisation, string $document, ?string $target = null): void
    {
        $this->target = $target;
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
        if (! in_array($property, ['accept', 'purchaseSearch'], true)) {
            $this->accept = false;
            $this->notice = null;
        }
    }

    /** Polled while the document is being read. */
    public function refreshReading(): void
    {
        if (! in_array($this->document()->status, Document::PENDING_STATUSES, true)) {
            $this->load();
            $this->dispatch('receipts-changed');
        }
    }

    /** Polled while the file is on its way to Xero. */
    public function refreshAttaching(): void
    {
        if ($this->publication($this->document())?->status !== XeroPublication::STATUS_PENDING) {
            $this->dispatch('receipts-changed');
        }
    }

    /**
     * Mark the document as ready, if it is not already, and attach it: one confirmation by the person.
     * Missing values or unconfirmed warnings stop it before anything is approved.
     */
    public function attach(string $transactionId, ApproveAttachment $approve): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $this->problem = null;
        $document = $this->document();

        if ($document->status !== Document::STATUS_READY || $this->hasUnsavedChanges($document)) {
            app()->call([$this, 'markReady']);
            $document = $this->document();

            if ($document->status !== Document::STATUS_READY) {
                return;
            }
        }

        try {
            $approve($document, $transactionId, $this->revision, auth()->user());
        } catch (PublishException $e) {
            $this->problem = $e->getMessage();

            return;
        }

        $this->notice = null;
        $this->dispatch('receipts-changed');
    }

    /** "Not this one": stop suggesting a purchase for this document. */
    public function dismiss(string $transactionId): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $document = $this->document();

        $exists = XeroTransaction::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->where('xero_transaction_id', $transactionId)
            ->exists();

        if (! $exists) {
            return;
        }

        DocumentMatchDismissal::withoutGlobalScopes()->firstOrCreate(
            ['document_id' => $document->id, 'xero_transaction_id' => $transactionId],
            ['organisation_id' => $this->organisation->id, 'user_id' => auth()->id()],
        );

        if ($this->target === $transactionId) {
            $this->target = null;
        }

        $this->dispatch('match-dismissed');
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
        $this->dispatch('receipts-changed');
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
        $unseen = array_diff($this->signature($document, $warnings, $fields, $duplicates), $this->shownWarnings);

        if ($warnings !== [] && (! $this->accept || $unseen !== [])) {
            $this->accept = false;

            throw ValidationException::withMessages(['accept' => __('Check the warnings, then tick the box to confirm.')]);
        }

        $this->store($editor, $warnings);
        $this->dispatch('receipts-changed');
    }

    /** Throw away edits and take the latest reading again. */
    public function useReading(DocumentEditor $editor): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $document = $this->document();
        $reading = $this->latestReading($document);

        try {
            if ($reading === null || $reading->id !== $this->shownReadingId) {
                throw new StaleDocumentException;
            }

            $editor->restoreReading($document, $reading->data, $this->revision, auth()->user());
        } catch (StaleDocumentException) {
            $this->load();
            $this->notice = __('This document changed while you were looking at it, so nothing was replaced. Check it and try again.');

            return;
        }

        $this->load();
        $this->dispatch('receipts-changed');
    }

    public function render(DocumentFields $fields, NumberChecks $checks, DuplicateFinder $duplicates, TransactionMatcher $matcher)
    {
        Document::failStale($this->organisation->id);
        XeroPublication::failStale($this->organisation->id);

        $document = $this->document()->load('uploader');

        // The reading finished between polls, or someone else saved: show the current values.
        if ($document->revision !== $this->revision && $document->edited_at === null) {
            $this->load();
        }

        $reading = $this->latestReading($document);
        $pending = in_array($document->status, Document::PENDING_STATUSES, true);
        $warnings = $pending ? [] : $this->warnings($document, $fields, $checks, $duplicates);

        $shown = $pending ? [] : $this->signature($document, $warnings, $fields, $duplicates);

        // A tick never carries over to a warning that appeared after it, whatever caused this render.
        if (array_diff($shown, $this->shownWarnings) !== []) {
            $this->accept = false;
        }
        $this->shownWarnings = $shown;
        $this->shownReadingId = $reading?->id;

        return view('livewire.org.document-review', [
            ...$this->matching($document, $matcher),
            // Attaching marks a document as ready first; only then are warnings still to be confirmed.
            'needsAccept' => $document->status !== Document::STATUS_READY || $this->hasUnsavedChanges($document),
            'document' => $document,
            'reading' => $reading,
            'pending' => $pending,
            'warnings' => $warnings,
            'duplicates' => $pending ? collect() : $duplicates->find($document, $fields->attributes($fields->cleanForm($this->form))),
            'history' => $document->events()->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)->latest('id')->limit(20)->get(),
            'canRead' => DocumentExtractor::isConfigured(),
            'canEdit' => auth()->user()->can('manageDocuments', $this->organisation),
        ]);
    }

    /** @return array<string, mixed> What the Xero part of the panel shows */
    private function matching(Document $document, TransactionMatcher $matcher): array
    {
        $publication = $this->publication($document);
        $open = $publication === null || $publication->status === XeroPublication::STATUS_FAILED;
        $handledByHand = in_array($document->kind, ['credit_note', 'statement'], true);
        $result = $open && ! in_array($document->status, Document::PENDING_STATUSES, true) ? $matcher->match($document) : null;

        $targetCandidate = null;
        $found = collect();

        if ($open && ! $handledByHand) {
            if ($this->target !== null) {
                $targetCandidate = $result?->likely->concat($result->others)
                    ->first(fn (MatchCandidate $c): bool => $c->transaction->xero_transaction_id === $this->target)
                    ?? $this->candidates(fn ($q) => $q->where('xero_transaction_id', $this->target))->first();
            } elseif (trim($this->purchaseSearch) !== '') {
                $found = $this->searchPurchases(trim($this->purchaseSearch));
            }
        }

        $shown = collect([$targetCandidate])->filter()
            ->concat($result?->likely ?? [])->concat($result?->others ?? [])->concat($found);
        $ids = $shown->map(fn (MatchCandidate $c): string => $c->transaction->xero_transaction_id);

        return [
            'publication' => $publication,
            'attachedTo' => $publication ? XeroTransaction::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->where('xero_transaction_id', $publication->xero_transaction_id)
                ->first() : null,
            'result' => $result,
            'targetCandidate' => $targetCandidate,
            'found' => $found,
            'handledByHand' => $handledByHand,
            // Transactions another document in this app is already on, or going to.
            'taken' => XeroPublication::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->where('document_id', '!=', $document->id)
                ->where('status', '!=', XeroPublication::STATUS_FAILED)
                ->whereIn('xero_transaction_id', $ids)
                ->pluck('xero_transaction_id')
                ->all(),
        ];
    }

    /** @return Collection<int, MatchCandidate> Purchases a person asked for, not scored */
    private function candidates(Closure $filter): Collection
    {
        $transactions = XeroTransaction::withoutGlobalScopes()
            ->current()
            ->where('organisation_id', $this->organisation->id)
            ->where($filter)
            ->orderByDesc('occurred_on')
            ->limit(10)
            ->get();
        $names = XeroContact::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->whereIn('xero_contact_id', $transactions->pluck('xero_contact_id')->filter())
            ->pluck('name', 'xero_contact_id');

        return $transactions->toBase()->map(fn (XeroTransaction $t): MatchCandidate => new MatchCandidate(
            $t, 0, [], $names->get($t->xero_contact_id),
        ));
    }

    /** @return Collection<int, MatchCandidate> By supplier, reference or exact amount */
    private function searchPurchases(string $term): Collection
    {
        $term = mb_substr($term, 0, 100);
        $amount = NumberChecks::decimal($term);
        $contacts = XeroContact::withoutGlobalScopes()->where('organisation_id', $this->organisation->id);
        TextSearch::whereContains($contacts, ['name'], $term);
        $contactIds = $contacts->limit(200)->pluck('xero_contact_id');

        return $this->candidates(function ($query) use ($term, $amount, $contactIds): void {
            $query->whereIn('xero_contact_id', $contactIds)
                ->orWhere(fn ($reference) => TextSearch::whereContains($reference, ['reference'], $term));

            if ($amount !== null) {
                $query->orWhereBetween('total', [(float) $amount - 0.004, (float) $amount + 0.004]);
            }
        });
    }

    private function publication(Document $document): ?XeroPublication
    {
        return XeroPublication::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->where('document_id', $document->id)
            ->first();
    }

    private function hasUnsavedChanges(Document $document): bool
    {
        $fields = app(DocumentFields::class);

        return $fields->cleanForm($this->form) !== $fields->cleanForm($fields->formFrom($document))
            || $fields->cleanLines($this->lines) !== $fields->cleanLines($fields->linesFrom($document));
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

        $warnings = [...$warnings, ...$this->readingGaps($reading, $form, $lines)];

        foreach ($duplicates->find($document, $fields->attributes($form)) as $match) {
            $warnings[] = $match['reason'] === DuplicateFinder::SAME_NUMBER
                ? __('Possible duplicate: same supplier and number as :file.', ['file' => $match['document']->original_filename])
                : __('Possible duplicate: same supplier, date and total as :file.', ['file' => $match['document']->original_filename]);
        }

        return $warnings;
    }

    /**
     * Things the reading held that the form cannot: these would otherwise vanish without a trace.
     *
     * @param  array<string, string>  $form
     * @param  list<array<string, string>>  $lines
     * @return list<string>
     */
    private function readingGaps(?DocumentExtraction $reading, array $form, array $lines): array
    {
        $gaps = [];
        $unreadable = fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== '' && NumberChecks::decimal($value) === null;

        foreach (DocumentFields::AMOUNTS as $key) {
            $value = $reading?->data[$key] ?? '';

            if ($form[$key] === '' && $unreadable($value)) {
                $gaps[] = __(':field could not be read from the document (it shows “:value”).', ['field' => $key, 'value' => mb_substr((string) $value, 0, 40)]);
            }
        }

        $due = $reading?->data['due_date'] ?? '';
        if ($form['due_date'] === '' && is_string($due) && $due !== '' && NumberChecks::date($due) === null) {
            $gaps[] = __('The due date could not be read from the document.');
        }

        $read = array_values($reading?->data['lines'] ?? []);

        foreach (array_slice($read, 0, DocumentFields::MAX_LINES) as $index => $line) {
            foreach (array_keys(DocumentFields::LINE_AMOUNTS) as $key) {
                if (($lines[$index][$key] ?? null) === '' && $unreadable($line[$key] ?? '')) {
                    $gaps[] = __('Some line amounts could not be read from the document.');
                    break 2;
                }
            }
        }

        if (count($read) > DocumentFields::MAX_LINES) {
            $gaps[] = __('The document has :count lines but only the first :max are kept. Check the rest against the original.', [
                'count' => count($read), 'max' => DocumentFields::MAX_LINES,
            ]);
        }

        return $gaps;
    }

    /**
     * Identifies what was shown. Includes duplicate IDs, as two files can share a name.
     *
     * @param  list<string>  $warnings
     * @return list<string>
     */
    private function signature(Document $document, array $warnings, DocumentFields $fields, DuplicateFinder $duplicates): array
    {
        $matches = $duplicates->find($document, $fields->attributes($fields->cleanForm($this->form)));

        return [...$warnings, ...$matches->map(fn (array $match) => 'duplicate:'.$match['document']->id)->all()];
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
