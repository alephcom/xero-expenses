<?php

namespace App\Livewire\Org;

use App\Models\Document;
use App\Models\Organisation;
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

    public function render()
    {
        return view('livewire.org.document-review', [
            'document' => Document::findForOrganisation($this->organisation, $this->documentId)->load('uploader'),
        ]);
    }
}
