<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

class DocumentEvent extends Model
{
    use BelongsToOrganisation;

    public const UPDATED_AT = null;

    public const UPLOADED = 'uploaded';

    public const DUPLICATE_UPLOAD = 'duplicate_upload';

    public const FILE_RESTORED = 'file_restored';

    protected $fillable = [
        'organisation_id',
        'document_id',
        'user_id',
        'event',
        'meta',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
