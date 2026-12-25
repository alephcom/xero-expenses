<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person's approval to put a document into Xero, and how that went. */
class XeroPublication extends Model
{
    use BelongsToOrganisation;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    /** Longer than the job keeps trying, so live work is never expired. */
    public const STALE_AFTER_MINUTES = 40;

    public const GAVE_UP_MESSAGE = 'Attaching did not finish. Check that the queue worker is running, then attach to the same transaction again. It will not be added twice.';

    protected $fillable = [
        'organisation_id',
        'document_id',
        'target_kind',
        'xero_transaction_id',
        'xero_attachment_id',
        'attachment_filename',
        'payload',
        'status',
        'error',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'approved_at' => 'datetime'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public static function failStale(int $organisationId): void
    {
        static::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->where('status', self::STATUS_PENDING)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update(['status' => self::STATUS_FAILED, 'error' => __(self::GAVE_UP_MESSAGE)]);
    }
}
