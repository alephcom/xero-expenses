<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Document extends Model
{
    use BelongsToOrganisation;

    public const DISK = 'documents';

    public const SOURCE_UPLOAD = 'upload';

    public const STATUS_RECEIVED = 'received';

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
