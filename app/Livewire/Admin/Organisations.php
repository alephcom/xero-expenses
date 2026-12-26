<?php

namespace App\Livewire\Admin;

use App\Enums\LineReviewPush;
use App\Enums\OrganisationMembershipSource;
use App\Jobs\PushLineReviewToXeroJob;
use App\Jobs\SyncXeroReviewerAccessJob;
use App\Models\AdminAuditEntry;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\SyncRun;
use Illuminate\Contracts\View\View;
use Livewire\WithPagination;

class Organisations extends AdminPage
{
    use WithPagination;

    private const PUSH_STAGGER_SECONDS = 6;

    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function suspend(int $id): void
    {
        $organisation = Organisation::query()->whereNull('suspended_at')->findOrFail($id);
        $organisation->forceFill(['suspended_at' => now()])->save();

        AdminAuditEntry::record('organisation.suspended', "Suspended the organisation {$organisation->name}.");
        $this->successMessage = __(':name is suspended.', ['name' => $organisation->name]);
    }

    public function restore(int $id): void
    {
        $organisation = Organisation::query()->whereNotNull('suspended_at')->findOrFail($id);
        $organisation->forceFill(['suspended_at' => null])->save();

        $this->sendHeldChanges($organisation);
        // Xero-granted access may have changed while rechecks were skipped.
        $organisation->users()->wherePivot('source', OrganisationMembershipSource::XeroSso->value)->pluck('users.id')
            ->each(fn (int $userId) => SyncXeroReviewerAccessJob::dispatch($userId));

        AdminAuditEntry::record('organisation.restored', "Restored the organisation {$organisation->name}.");
        $this->successMessage = __(':name is restored.', ['name' => $organisation->name]);
    }

    /** Members' changes that were waiting to be sent when the organisation was suspended. */
    private function sendHeldChanges(Organisation $organisation): void
    {
        $columns = array_map(fn (LineReviewPush $part): string => $part->errorColumn(), LineReviewPush::cases());
        $held = LineReview::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where(function ($query) use ($columns): void {
                foreach ($columns as $column) {
                    $query->orWhere($column, PushLineReviewToXeroJob::SUSPENDED_MESSAGE);
                }
            })
            ->get();

        foreach ($held->values() as $i => $review) {
            $delay = $i * self::PUSH_STAGGER_SECONDS;
            foreach (LineReviewPush::cases() as $part) {
                if ($review->{$part->errorColumn()} !== PushLineReviewToXeroJob::SUSPENDED_MESSAGE) {
                    continue;
                }
                // Keeps a sync from overwriting the change before it is sent.
                if ($part === LineReviewPush::Invoicing && $review->invoicing_push_pending_at !== null) {
                    $review->forceFill(['invoicing_push_pending_at' => now()->addSeconds($held->count() * self::PUSH_STAGGER_SECONDS)])->saveQuietly();
                }
                PushLineReviewToXeroJob::dispatch(
                    $organisation->id, $review->source_kind, $review->parent_transaction_id, $review->line_item_id, 0, $part,
                )->delay($delay);
            }
        }
    }

    public function render(): View
    {
        $organisations = Organisation::query()
            ->when(trim($this->search) !== '', fn ($query) => $query->where('name', 'like', '%'.trim($this->search).'%'))
            ->with('xeroConnection')
            ->withCount('users')
            ->orderBy('name')
            ->paginate(25);

        return view('livewire.admin.organisations', [
            'organisations' => $organisations,
            'latestSyncs' => SyncRun::withoutGlobalScopes()
                ->whereIn('id', SyncRun::withoutGlobalScopes()
                    ->selectRaw('MAX(id)')
                    ->whereIn('organisation_id', $organisations->getCollection()->modelKeys())
                    ->groupBy('organisation_id'))
                ->get()
                ->keyBy('organisation_id'),
        ]);
    }
}
