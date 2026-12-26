<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

class AllowedSender extends Model
{
    use BelongsToOrganisation;

    protected $fillable = ['organisation_id', 'value', 'added_by'];
}
