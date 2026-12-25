<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** Replaced on every sync, so refer to a rate by its tax type, never by row ID. */
class XeroTaxRate extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'organisation_id',
        'tax_type',
        'name',
        'effective_rate',
        'components',
        'status',
        'applies_to_expenses',
    ];

    protected function casts(): array
    {
        return ['effective_rate' => 'decimal:4', 'components' => 'array', 'applies_to_expenses' => 'boolean'];
    }
}
