<?php

namespace App\Livewire\Org;

use App\Models\Document;
use App\Models\InboundAddress;
use App\Models\InboundEmail;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Services\Documents\DocumentStore;
use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\Documents\UnsupportedDocumentException;
use App\Support\OrganisationContext;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Throwable;

#[Layout('layouts.app')]
class DocumentInbox extends Component
{
    use AuthorizesRequests;
    use WithFileUploads;
    use WithPagination;

    public const MAX_FILES = 10;

    public Organisation $organisation;

    /** @var array<int, TemporaryUploadedFile> */
    public array $files = [];

    /**
     * One entry per file in the last upload, so nothing disappears without an explanation.
     *
     * @var list<array{name: string, outcome: string, message: string, id: ?string}>
     */
    public array $results = [];

    public function mount(Organisation $organisation): void
    {
        $this->authorize('view', $organisation);
        OrganisationContext::set($organisation->id);
        $this->organisation = $organisation;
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

    public function save(DocumentStore $store): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $this->results = [];

        $this->validate(
            [
                'files' => ['required', 'array', 'max:'.self::MAX_FILES],
                'files.*' => ['file', 'max:'.DocumentStore::MAX_KILOBYTES],
            ],
            [
                'files.required' => __('Choose at least one file.'),
                'files.max' => __('Upload at most :max files at a time.'),
                'files.*.max' => __('Each file must be 25 MB or smaller.'),
            ],
        );

        foreach ($this->files as $file) {
            $name = $file->getClientOriginalName();

            try {
                $result = $store->storeUpload($this->organisation, $file, auth()->user());

                if (! $result->duplicate) {
                    app(QueueExtraction::class)($result->document);
                }
                $this->results[] = [
                    'name' => $name,
                    'outcome' => $result->duplicate ? 'duplicate' : 'stored',
                    'message' => $result->duplicate ? __('Already uploaded.') : __('Uploaded.'),
                    'id' => $result->document->public_id,
                ];
            } catch (UnsupportedDocumentException $e) {
                $this->results[] = ['name' => $name, 'outcome' => 'failed', 'message' => $e->getMessage(), 'id' => null];
            } catch (Throwable $e) {
                report($e);
                $this->results[] = ['name' => $name, 'outcome' => 'failed', 'message' => __('Could not be saved. Please try again.'), 'id' => null];
            }
        }

        $this->reset('files');
        $this->resetPage();
    }

    public function render()
    {
        Document::failStale($this->organisation->id);

        return view('livewire.org.document-inbox', [
            'documents' => Document::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->with(['uploader', 'publication' => fn ($q) => $q->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)])
                ->orderByDesc('id')
                ->paginate(25),
            'forwardTo' => config('services.inbound_email.domain')
                ? InboundAddress::activeFor($this->organisation)?->address()
                : null,
            'emailAttention' => auth()->user()->can('manageInboundEmail', $this->organisation)
                ? InboundEmail::withoutGlobalScopes()
                    ->where('organisation_id', $this->organisation->id)
                    ->whereIn('status', InboundEmail::ATTENTION_STATUSES)
                    ->count()
                : 0,
            'canRead' => DocumentExtractor::isConfigured(),
            'matchingDataStale' => (bool) (SyncRun::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->where('status', SyncRun::STATUS_COMPLETED)
                ->latest('id')
                ->first()?->meta[SyncRun::META_MATCHING_FAILED] ?? false),
        ]);
    }
}
