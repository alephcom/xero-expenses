<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A spend money transaction or bill as last seen in Xero. {@see self::scopeCurrent()} */
class XeroTransaction extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'organisation_id',
        'xero_transaction_id',
        'source_kind',
        'occurred_on',
        'total',
        'total_tax',
        'currency_code',
        'xero_contact_id',
        'reference',
        'status',
        'has_attachments',
        'is_reconciled',
        'has_payments',
        'xero_updated_at',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'total' => 'decimal:4',
            'total_tax' => 'decimal:4',
            'has_attachments' => 'boolean',
            'is_reconciled' => 'boolean',
            'has_payments' => 'boolean',
            'xero_updated_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /** Excludes what has since been deleted or voided in Xero. */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('removed_at');
    }
}
