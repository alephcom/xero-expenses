<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** Replaced as a set on every save, so never link to a line by its ID. */
class DocumentLine extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'organisation_id',
        'document_id',
        'position',
        'description',
        'quantity',
        'unit_amount',
        'line_amount',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_amount' => 'decimal:4', 'line_amount' => 'decimal:4'];
    }
}
