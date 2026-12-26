<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Something a global admin did in the admin area. Append-only. */
class AdminAuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'summary'];

    public static function record(string $action, string $summary): void
    {
        static::query()->create([
            'user_id' => auth()->id(),
            'action' => $action,
            'summary' => Str::limit($summary, 490),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
