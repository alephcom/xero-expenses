<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentEvent extends Model
{
    use BelongsToOrganisation;

    public const UPDATED_AT = null;

    public const UPLOADED = 'uploaded';

    public const DUPLICATE_UPLOAD = 'duplicate_upload';

    public const EMAILED = 'emailed';

    public const DUPLICATE_EMAIL = 'duplicate_email';

    public const FILE_RESTORED = 'file_restored';

    public const EDITED = 'edited';

    public const MARKED_READY = 'marked_ready';

    public const READING_RESTORED = 'reading_restored';

    public const ATTACH_APPROVED = 'attach_approved';

    public const ATTACHED = 'attached';

    public const ATTACH_FAILED = 'attach_failed';

    protected $fillable = [
        'organisation_id',
        'document_id',
        'user_id',
        'event',
        'meta',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return match ($this->event) {
            self::UPLOADED => __('Uploaded'),
            self::DUPLICATE_UPLOAD => __('Same file uploaded again'),
            self::EMAILED => __('Received by email'),
            self::DUPLICATE_EMAIL => __('Same file received by email'),
            self::FILE_RESTORED => __('Missing file restored'),
            self::EDITED => __('Edited: :fields', ['fields' => implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), array_keys($this->meta['changes'] ?? [])))]),
            self::MARKED_READY => __('Marked as ready'),
            self::READING_RESTORED => __('Replaced with the latest reading'),
            self::ATTACH_APPROVED => __('Approved attaching to Xero'),
            self::ATTACHED => __('Attached to Xero'),
            self::ATTACH_FAILED => __('Attaching to Xero failed'),
            default => $this->event,
        };
    }

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
