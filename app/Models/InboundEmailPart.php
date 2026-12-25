<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboundEmailPart extends Model
{
    use BelongsToOrganisation;

    public const DOCUMENT = 'document';

    public const IGNORED = 'ignored';

    public const UNSUPPORTED = 'unsupported';

    public const OVER_LIMIT = 'over_limit';

    protected $fillable = [
        'organisation_id', 'inbound_email_id', 'position', 'name', 'mime', 'size', 'sha256', 'outcome', 'reason', 'document_id',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withoutGlobalScopes();
    }
}
