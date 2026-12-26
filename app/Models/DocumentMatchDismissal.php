<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** A person said a document does not belong to this transaction, so it is not suggested again. */
class DocumentMatchDismissal extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'organisation_id',
        'document_id',
        'xero_transaction_id',
        'user_id',
    ];
}
