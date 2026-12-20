<?php

namespace App\Models\Concerns;

use App\Support\OrganisationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @mixin Model
 */
trait BelongsToOrganisation
{
    protected static function bootBelongsToOrganisation(): void
    {
        static::addGlobalScope('organisation', function (Builder $builder): void {
            $id = OrganisationContext::id();
            if ($id !== null) {
                $builder->where($builder->getModel()->getTable().'.organisation_id', $id);

                return;
            }

            // Fail closed for web requests: with no organisation context, scoped models return nothing
            // rather than every tenant's rows. Code that really needs an unscoped query (or that
            // filters by organisation_id itself) must say so with withoutGlobalScopes(). Console,
            // queue workers and tests set the context explicitly or query unscoped by design.
            if (! app()->runningInConsole()) {
                $builder->whereRaw('1 = 0');
            }
        });
    }
}
