<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class LineReview extends Model
{
    use BelongsToOrganisation;

    /** Longer than a push can wait and retry, so a push that was lost doesn't shut out syncs for good. */
    public const PUSH_PENDING_MINUTES = 60;

    protected $fillable = [
        'organisation_id',
        'source_kind',
        'parent_transaction_id',
        'line_item_id',
        'is_reviewed',
        'needs_invoicing',
        'selected_contact_id',
        'xero_billable_link_id',
        'invoicing_push_pending_at',
        'invoicing_push_token',
        'notes',
        'chosen_account_id',
        'xero_last_pushed_notes',
        'xero_push_error',
        'xero_note_push_error',
        'user_id',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'is_reviewed' => 'boolean',
            'needs_invoicing' => 'boolean',
            'reviewed_at' => 'datetime',
            'invoicing_push_pending_at' => 'datetime',
        ];
    }

    /**
     * Xero now has these invoicing details, or refused them, so syncs may update the line again. Does nothing
     * if they changed since: that change has its own push.
     *
     * @return bool whether they were unchanged
     */
    public function finishInvoicingPush(): bool
    {
        return DB::transaction(function (): bool {
            $current = static::withoutGlobalScopes()->lockForUpdate()->find($this->id);
            if ($current === null
                || $current->invoicing_push_token !== $this->invoicing_push_token
                || $current->needs_invoicing !== $this->needs_invoicing
                || $current->selected_contact_id !== $this->selected_contact_id) {
                return false;
            }

            $current->forceFill(['invoicing_push_pending_at' => null])->saveQuietly();

            return true;
        });
    }

    /** What to show for the errors of both parts, which are often the same. */
    public static function describePushErrors(?string $invoicing, ?string $note): ?string
    {
        return implode("\n", array_unique(array_filter([$invoicing, $note]))) ?: null;
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
