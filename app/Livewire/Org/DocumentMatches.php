<?php

namespace App\Livewire\Org;

use App\Models\Document;
use App\Models\Organisation;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\Matching\TransactionMatcher;
use App\Services\Documents\Publishing\ApproveAttachment;
use App\Services\Documents\Publishing\PublishException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The Xero side of a document. Re-created when the saved values change, so it never shows old matches. */
class DocumentMatches extends Component
{
    use AuthorizesRequests;

    public Organisation $organisation;

    #[Locked]
    public string $documentId = '';

    #[Locked]
    public int $revision = 0;

    public ?string $problem = null;

    public function mount(Organisation $organisation, string $documentId): void
    {
        $this->authorize('view', $organisation);
        $this->organisation = $organisation;
        $document = Document::findForOrganisation($organisation, $documentId);
        $this->documentId = $document->public_id;
        $this->revision = $document->revision;
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->organisation);
    }

    public function attach(string $transactionId, ApproveAttachment $approve): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $this->problem = null;

        try {
            $approve($this->document(), $transactionId, $this->revision, auth()->user());
        } catch (PublishException $e) {
            $this->problem = $e->getMessage();
        }
    }

    public function render(TransactionMatcher $matcher)
    {
        XeroPublication::failStale($this->organisation->id);

        $document = $this->document();
        $publication = XeroPublication::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->where('document_id', $document->id)
            ->first();
        $open = $publication === null || $publication->status === XeroPublication::STATUS_FAILED;
        $result = $open ? $matcher->match($document) : null;

        $ids = $result ? $result->likely->concat($result->others)->map(fn ($c) => $c->transaction->xero_transaction_id) : collect();

        return view('livewire.org.document-matches', [
            'document' => $document,
            'publication' => $publication,
            'result' => $result,
            'target' => $publication ? XeroTransaction::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->where('xero_transaction_id', $publication->xero_transaction_id)
                ->first() : null,
            // Transactions another document in this app is already on, or going to.
            'taken' => XeroPublication::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->where('document_id', '!=', $document->id)
                ->where('status', '!=', XeroPublication::STATUS_FAILED)
                ->whereIn('xero_transaction_id', $ids)
                ->pluck('xero_transaction_id')
                ->all(),
            'canAttach' => $document->status === Document::STATUS_READY && auth()->user()->can('manageDocuments', $this->organisation),
        ]);
    }

    private function document(): Document
    {
        return Document::findForOrganisation($this->organisation, $this->documentId);
    }
}
