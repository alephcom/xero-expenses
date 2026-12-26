<?php

namespace App\Livewire\Org;

use App\Livewire\Concerns\SyncsFromXero;
use App\Livewire\Concerns\UploadsReceipts;
use App\Models\Document;
use App\Models\InboundAddress;
use App\Models\InboundEmail;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Matching\ReceiptOverview;
use App\Support\OrganisationContext;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class DocumentInbox extends Component
{
    use AuthorizesRequests;
    use SyncsFromXero;
    use UploadsReceipts;
    use WithPagination;

    public const SHOW = ['unattached', 'attached', 'all'];

    public Organisation $organisation;

    #[Url(except: 'unattached')]
    public string $show = 'unattached';

    /** The receipt shown in the side panel. */
    #[Url(as: 'open', except: '')]
    public string $openDocument = '';

    public function mount(Organisation $organisation, ?string $document = null): void
    {
        $this->authorize('view', $organisation);
        OrganisationContext::set($organisation->id);
        $this->organisation = $organisation;

        if ($document !== null) {
            $this->openDocument = $document;
        }

        // Also refuses another organisation's document, from the path or the query string.
        if ($this->openDocument !== '') {
            $this->openDocument = Document::findForOrganisation($organisation, $this->openDocument)->public_id;
        }

        $this->activeSyncRunId = SyncRun::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->whereIn('status', [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING])
            ->latest('id')
            ->value('id');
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

    public function open(string $publicId): void
    {
        $this->openDocument = Document::findForOrganisation($this->organisation, $publicId)->public_id;
    }

    public function closePanel(): void
    {
        $this->openDocument = '';
    }

    public function updatedShow(): void
    {
        $this->show = in_array($this->show, self::SHOW, true) ? $this->show : 'unattached';
        $this->resetPage();
    }

    #[On('receipts-changed')]
    #[On('match-dismissed')]
    public function refreshReceipts(): void {}

    protected function uploaded(): void
    {
        $this->resetPage();
    }

    protected function syncRange(): array
    {
        return [now()->subDays(90)->toDateString(), now()->toDateString()];
    }

    protected function syncReturnUrl(): string
    {
        return route('orgs.documents', $this->organisation);
    }

    public function render()
    {
        Document::failStale($this->organisation->id);

        $receipts = app(ReceiptOverview::class)->for($this->organisation->id);

        $documents = match ($this->show) {
            'attached' => Document::withoutGlobalScopes()->where('organisation_id', $this->organisation->id)
                ->whereNotIn('id', Document::unattached($this->organisation->id)->select('id')),
            'all' => Document::withoutGlobalScopes()->where('organisation_id', $this->organisation->id),
            default => Document::unattached($this->organisation->id),
        };

        return view('livewire.org.document-inbox', [
            'matches' => $receipts->best,
            'unmatchedCount' => Document::unattached($this->organisation->id)->count(),
            'current' => $this->openDocument !== '' ? Document::findForOrganisation($this->organisation, $this->openDocument) : null,
            'documents' => $documents
                ->with(['uploader', 'publication' => fn ($q) => $q->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)])
                ->orderByDesc('id')
                ->paginate(25),
            'forwardTo' => config('services.inbound_email.domain')
                ? InboundAddress::activeFor($this->organisation)?->address()
                : null,
            'emailAttention' => auth()->user()->can('manageInboundEmail', $this->organisation)
                ? InboundEmail::withoutGlobalScopes()
                    ->where('organisation_id', $this->organisation->id)
                    ->needingAttention()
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
