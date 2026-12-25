<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Document extends Model
{
    use BelongsToOrganisation;

    public const DISK = 'documents';

    public const SOURCE_UPLOAD = 'upload';

    /** Stored, never sent to be read. */
    public const STATUS_RECEIVED = 'received';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_EXTRACTING = 'extracting';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_FAILED = 'failed';

    public const PENDING_STATUSES = [self::STATUS_QUEUED, self::STATUS_EXTRACTING];

    /** Kept above the job's retries and backoff, so live work is never expired. */
    public const STALE_AFTER_MINUTES = 40;

    /** Shown in the browser; anything else (HEIC) is offered as a download. */
    public const PREVIEWABLE_MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    protected $fillable = [
        'organisation_id',
        'public_id',
        'source',
        'status',
        'original_filename',
        'mime',
        'size',
        'sha256',
        'storage_path',
        'uploaded_by',
        'failure_message',
        'derived_path',
    ];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DocumentEvent::class);
    }

    public function latestExtraction(): HasOne
    {
        return $this->hasOne(DocumentExtraction::class)->withoutGlobalScopes()->latestOfMany();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_QUEUED => __('Waiting to be read'),
            self::STATUS_EXTRACTING => __('Reading'),
            self::STATUS_NEEDS_REVIEW => __('Needs review'),
            self::STATUS_FAILED => __('Failed'),
            default => __('Not read'),
        };
    }

    /** Fail work abandoned by a dead or missing worker, so it can be retried. */
    public static function failStale(int $organisationId): void
    {
        static::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->whereIn('status', self::PENDING_STATUSES)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update([
                'status' => self::STATUS_FAILED,
                'failure_message' => __('Reading did not finish. Check that the documents queue worker is running, then try again.'),
            ]);
    }

    /**
     * Route model binding runs before the organisation context exists, so documents are looked up
     * explicitly by organisation and public id.
     */
    public static function findForOrganisation(Organisation $organisation, string $publicId): self
    {
        return static::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
    }
}
