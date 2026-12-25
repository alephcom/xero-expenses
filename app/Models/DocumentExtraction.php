<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** One attempt at reading a document. Kept as history; the values are what Claude read, not yet reviewed. */
class DocumentExtraction extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'organisation_id',
        'document_id',
        'model',
        'stop_reason',
        'data',
        'warnings',
        'input_tokens',
        'output_tokens',
        'error',
    ];

    protected function casts(): array
    {
        return ['data' => 'array', 'warnings' => 'array'];
    }
}
