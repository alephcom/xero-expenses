<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InboundEmail extends Model
{
    use BelongsToOrganisation;

    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_HELD = 'held';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DISCARDED = 'discarded';

    /** The statuses an admin has to do something about. */
    public const ATTENTION_STATUSES = [self::STATUS_HELD, self::STATUS_NEEDS_ATTENTION, self::STATUS_FAILED];

    /** Kept above the job's timeout and retries. */
    public const STALE_AFTER_MINUTES = 40;

    /**
     * After this long still waiting, an admin is offered a retry. The message is not failed, because
     * its job may only be behind a backlog and must still be able to run.
     */
    public const WAITING_STALE_AFTER_MINUTES = 24 * 60;

    protected $fillable = [
        'organisation_id', 'delivery_key', 'recipient', 'envelope_from', 'header_from', 'subject', 'message_id',
        'auth_results', 'status', 'reason', 'raw_path', 'size', 'released_by', 'released_at',
    ];

    protected function casts(): array
    {
        return ['size' => 'integer', 'released_at' => 'datetime'];
    }

    public function parts(): HasMany
    {
        return $this->hasMany(InboundEmailPart::class)->withoutGlobalScopes()->orderBy('position');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_RECEIVED => __('Waiting'),
            self::STATUS_PROCESSING => __('Processing'),
            self::STATUS_PROCESSED => __('Processed'),
            self::STATUS_HELD => __('Held'),
            self::STATUS_NEEDS_ATTENTION => __('Needs attention'),
            self::STATUS_FAILED => __('Failed'),
            default => __('Discarded'),
        };
    }

    public function isStuckWaiting(): bool
    {
        return $this->status === self::STATUS_RECEIVED
            && $this->updated_at->lt(now()->subMinutes(self::WAITING_STALE_AFTER_MINUTES));
    }

    /** Messages an admin has to do something about. */
    public function scopeNeedingAttention(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn('status', self::ATTENTION_STATUSES)
            ->orWhere(fn (Builder $query) => $query
                ->where('status', self::STATUS_RECEIVED)
                ->where('updated_at', '<', now()->subMinutes(self::WAITING_STALE_AFTER_MINUTES))));
    }

    /** Fail mail abandoned part way through by a dead worker, so it can be retried. */
    public static function failStale(?int $organisationId = null): void
    {
        static::withoutGlobalScopes()
            ->when($organisationId !== null, fn ($query) => $query->where('organisation_id', $organisationId))
            ->where('status', self::STATUS_PROCESSING)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update([
                'status' => self::STATUS_FAILED,
                'reason' => __('Processing did not finish. Check that the documents queue worker is running, then retry.'),
            ]);
    }
}
