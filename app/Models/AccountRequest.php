<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'email', 'company', 'message', 'handled_at'])]
class AccountRequest extends Model
{
    protected function casts(): array
    {
        return [
            'handled_at' => 'datetime',
        ];
    }
}
