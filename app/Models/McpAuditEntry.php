<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change an AI assistant made on a member's behalf. Append-only.
 */
class McpAuditEntry extends Model
{
    use BelongsToOrganisation;

    public const UPDATED_AT = null;

    protected $fillable = [
        'organisation_id',
        'user_id',
        'client_name',
        'tool',
        'summary',
        'details',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
