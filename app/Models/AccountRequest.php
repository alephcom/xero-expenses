<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'email', 'company', 'message', 'handled_at', 'decision', 'handled_by'])]
class AccountRequest extends Model
{
    protected function casts(): array
    {
        return [
            'handled_at' => 'datetime',
        ];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('handled_at');
    }

    /**
     * Mark the request handled. Atomic, so two admins acting at once can't both win.
     */
    public function markHandled(string $decision, User $by): bool
    {
        return static::query()
            ->whereKey($this->id)
            ->whereNull('handled_at')
            ->update(['handled_at' => now(), 'decision' => $decision, 'handled_by' => $by->id]) === 1;
    }
}
