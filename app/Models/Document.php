<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Document extends Model
{
    use BelongsToOrganisation;

    public const DISK = 'documents';

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_EMAIL = 'email';

    /** Stored, never sent to be read. */
    public const STATUS_RECEIVED = 'received';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_EXTRACTING = 'extracting';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_FAILED = 'failed';

    /** Checked by a person. */
    public const STATUS_READY = 'ready';

    public const PENDING_STATUSES = [self::STATUS_QUEUED, self::STATUS_EXTRACTING];

    /** Kept above the job's retries and backoff, so live work is never expired. */
    public const STALE_AFTER_MINUTES = 40;

    protected $attributes = ['revision' => 0];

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
        'inbound_email_id',
        'failure_message',
        'derived_path',
        'kind',
        'supplier_name',
        'supplier_tax_number',
        'supplier_qst_number',
        'invoice_number',
        'amounts_include_tax',
        'document_date',
        'due_date',
        'currency_code',
        'subtotal',
        'gst',
        'hst',
        'pst',
        'qst',
        'tip',
        'rounding',
        'total',
        'supplier_key',
        'invoice_key',
        'revision',
        'edited_at',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'revision' => 'integer',
            'document_date' => 'date',
            'due_date' => 'date',
            'edited_at' => 'datetime',
            'reviewed_at' => 'datetime',
            ...array_fill_keys(['subtotal', 'gst', 'hst', 'pst', 'qst', 'tip', 'rounding', 'total'], 'decimal:4'),
        ];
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

    public function publication(): HasOne
    {
        return $this->hasOne(XeroPublication::class);
    }

    /** Documents not yet attached to Xero, nor on their way there. */
    public static function unattached(int $organisationId): Builder
    {
        return static::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->whereNotIn('id', XeroPublication::withoutGlobalScopes()
                ->where('organisation_id', $organisationId)
                ->where('status', '!=', XeroPublication::STATUS_FAILED)
                ->select('document_id'));
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_QUEUED => __('Waiting to be read'),
            self::STATUS_EXTRACTING => __('Reading'),
            self::STATUS_NEEDS_REVIEW => __('Needs review'),
            self::STATUS_FAILED => __('Failed'),
            self::STATUS_READY => __('Ready'),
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
