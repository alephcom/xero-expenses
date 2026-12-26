<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class XeroAccount extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'organisation_id',
        'xero_account_id',
        'code',
        'name',
        'type',
        'tax_type',
        'is_archived',
    ];

    /** The account types that count as expenses. */
    public const EXPENSE_TYPES = ['EXPENSE', 'OVERHEADS', 'DIRECTCOSTS'];

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
