<?php

namespace App\Livewire\Org;

use App\Models\Document;
use App\Models\DocumentExtraction;
use App\Models\Organisation;
use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Support\OrganisationContext;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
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

    public function mount(Organisation $organisation, string $document): void
    {
        $this->authorize('view', $organisation);
        OrganisationContext::set($organisation->id);
        $this->organisation = $organisation;
        $this->documentId = Document::findForOrganisation($organisation, $document)->public_id;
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

    /** Read the document, or read it again. */
    public function read(QueueExtraction $queue): void
    {
        $this->authorize('manageDocuments', $this->organisation);

        $queue(Document::findForOrganisation($this->organisation, $this->documentId));
    }

    public function render()
    {
        Document::failStale($this->organisation->id);

        $document = Document::findForOrganisation($this->organisation, $this->documentId)->load(['uploader', 'latestExtraction']);

        return view('livewire.org.document-review', [
            'document' => $document,
            // The last successful reading stays visible while a newer attempt runs or fails.
            'reading' => DocumentExtraction::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->where('document_id', $document->id)
                ->whereNotNull('data')
                ->latest('id')
                ->first(),
            'canRead' => DocumentExtractor::isConfigured(),
        ]);
    }
}
