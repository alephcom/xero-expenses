<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InboundAddress extends Model
{
    use BelongsToOrganisation;

    protected $fillable = ['organisation_id', 'token', 'disabled_at'];

    protected function casts(): array
    {
        return ['disabled_at' => 'datetime'];
    }

    public static function activeFor(Organisation $organisation): ?self
    {
        return static::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->whereNull('disabled_at')
            ->latest('id')
            ->first();
    }

    /** Disable any current address and make a new one. */
    public static function rotate(Organisation $organisation): self
    {
        return DB::transaction(function () use ($organisation): self {
            // One rotation at a time, so there is never more than one active address.
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->first();

            static::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->whereNull('disabled_at')
                ->update(['disabled_at' => now()]);

            // Lower case, because some mail systems do not keep the case of an address.
            return static::create(['organisation_id' => $organisation->id, 'token' => Str::lower(Str::random(26))]);
        });
    }

    public function address(): string
    {
        return $this->token.'@'.config('services.inbound_email.domain');
    }
}
