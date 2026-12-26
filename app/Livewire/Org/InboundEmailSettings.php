<?php

namespace App\Livewire\Org;

use App\Jobs\ProcessInboundEmailJob;
use App\Models\AllowedSender;
use App\Models\Document;
use App\Models\InboundAddress;
use App\Models\InboundEmail;
use App\Models\Organisation;
use App\Services\InboundEmail\ParsedMessage;
use App\Support\OrganisationContext;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class InboundEmailSettings extends Component
{
    use AuthorizesRequests;
    use WithPagination;

    public Organisation $organisation;

    public string $sender = '';

    public ?int $openId = null;

    public function mount(Organisation $organisation): void
    {
        $this->organisation = $organisation;
        $this->authorise();
    }

    public function hydrate(): void
    {
        $this->authorise();
    }

    public function dehydrate(): void
    {
        OrganisationContext::set(null);
    }

    private function authorise(): void
    {
        $this->authorize('manageInboundEmail', $this->organisation);
        OrganisationContext::set($this->organisation->id);
    }

    public function newAddress(): void
    {
        abort_unless(config('services.inbound_email.domain'), 404);

        InboundAddress::rotate($this->organisation);
        Log::info('inbound_email.address_rotated', ['organisation_id' => $this->organisation->id, 'user_id' => auth()->id()]);
    }

    public function addSender(): void
    {
        $value = ltrim(mb_strtolower(trim($this->sender)), '@');

        $valid = str_contains($value, '@')
            ? filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            : preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $value) === 1;

        if (! $valid || strlen($value) > 191) {
            $this->addError('sender', __('Enter an email address or a domain.'));

            return;
        }

        AllowedSender::firstOrCreate(
            ['organisation_id' => $this->organisation->id, 'value' => $value],
            ['added_by' => auth()->id()],
        );
        $this->reset('sender');
        $this->resetErrorBag();
    }

    public function removeSender(int $id): void
    {
        AllowedSender::where('organisation_id', $this->organisation->id)->whereKey($id)->delete();
    }

    public function toggle(int $id): void
    {
        $this->openId = $this->openId === $id ? null : $id;
    }

    /** An admin vouches for a held message, so it is read despite the sender rules and daily limit. */
    public function accept(int $id): void
    {
        $this->requeue($id, InboundEmail::STATUS_HELD, ['released_by' => auth()->id(), 'released_at' => now()]);
    }

    /** Try a failed or long-waiting message again, with the same checks as before. */
    public function retry(int $id): void
    {
        $this->requeue($id, $this->find($id)->isStuckWaiting() ? InboundEmail::STATUS_RECEIVED : InboundEmail::STATUS_FAILED);
    }

    /**
     * Only acts if the message is still in the state the admin was looking at.
     *
     * @param  array<string, mixed>  $changes
     */
    private function requeue(int $id, string $from, array $changes = []): void
    {
        $this->find($id);

        DB::transaction(function () use ($id, $from, $changes): void {
            $claimed = InboundEmail::where('organisation_id', $this->organisation->id)
                ->whereKey($id)
                ->where('status', $from)
                ->update(['status' => InboundEmail::STATUS_RECEIVED, 'reason' => null, 'updated_at' => now(), ...$changes]);

            if ($claimed === 1) {
                ProcessInboundEmailJob::dispatch($id);
            }
        });
    }

    public function discard(int $id): void
    {
        $email = $this->find($id);

        $discarded = InboundEmail::where('organisation_id', $this->organisation->id)
            ->whereKey($id)
            ->whereIn('status', InboundEmail::ATTENTION_STATUSES)
            ->update(['status' => InboundEmail::STATUS_DISCARDED, 'updated_at' => now()]);

        // A discarded message cannot be brought back, so there is no reason to keep its content.
        if ($discarded === 1 && $email->raw_path !== '') {
            Storage::disk(Document::DISK)->delete($email->raw_path);
        }
    }

    private function find(int $id): InboundEmail
    {
        return InboundEmail::where('organisation_id', $this->organisation->id)->findOrFail($id);
    }

    public function render()
    {
        InboundEmail::failStale($this->organisation->id);

        $open = $this->openId === null ? null : InboundEmail::where('organisation_id', $this->organisation->id)->find($this->openId);
        $raw = $open !== null && $open->raw_path !== '' && Storage::disk(Document::DISK)->exists($open->raw_path)
            ? Storage::disk(Document::DISK)->get($open->raw_path)
            : null;

        return view('livewire.org.inbound-email-settings', [
            'configured' => (bool) config('services.inbound_email.domain') && array_filter((array) config('services.inbound_email.secrets')) !== [],
            'address' => InboundAddress::activeFor($this->organisation),
            'senders' => AllowedSender::where('organisation_id', $this->organisation->id)->orderBy('value')->get(),
            'emails' => InboundEmail::where('organisation_id', $this->organisation->id)
                ->with('parts.document')
                ->orderByDesc('id')
                ->paginate(25),
            'openText' => $raw === null ? null : mb_substr(ParsedMessage::parse($raw)->bodyText(), 0, 5000),
        ]);
    }
}
