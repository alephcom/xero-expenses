<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** A person said a purchase, or everything from a supplier, needs no receipt. */
class ReceiptExemption extends Model
{
    use BelongsToOrganisation;

    public const SCOPE_PURCHASE = 'purchase';

    public const SCOPE_SUPPLIER = 'supplier';

    protected $fillable = [
        'organisation_id',
        'scope',
        'xero_id',
        'user_id',
    ];

    public static function set(int $organisationId, int $userId, string $scope, string $xeroId, bool $exempt): void
    {
        $key = ['organisation_id' => $organisationId, 'scope' => $scope, 'xero_id' => $xeroId];

        if ($exempt) {
            static::withoutGlobalScopes()->firstOrCreate($key, ['user_id' => $userId]);
        } else {
            static::withoutGlobalScopes()->where($key)->delete();
        }
    }
}
