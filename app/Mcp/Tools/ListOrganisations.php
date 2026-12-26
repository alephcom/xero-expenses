<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\Organisation;
use App\Models\User;
use App\Queries\ExpenseReview\OrganisationExpenseTotalsQuery;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_organisations')]
#[Description('List the organisations the user belongs to, with the id other tools need, what AI assistants may do in each, and all-time expense totals: not reviewed, flagged but not invoiced, and invoiced. Call this first.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListOrganisations extends Tool
{
    public function handle(Request $request, OrganisationExpenseTotalsQuery $totals): ResponseFactory
    {
        /** @var User $user */
        $user = $request->user();
        $organisations = $user->organisations()->whereNull('organisations.suspended_at')->with('xeroConnection')->orderBy('name')->get();

        $readable = $organisations->filter(fn (Organisation $o): bool => $o->mcp_access->allows(McpAccess::Read));
        $totalsById = $totals->forOrganisationIds($readable->pluck('id')->all());

        return Response::structured([
            'organisations' => $organisations->map(fn (Organisation $o): array => [
                'id' => $o->getRouteKey(),
                'name' => $o->name,
                'user_role' => $o->pivot->role,
                'assistant_access' => $o->mcp_access->value,
                'assistant_access_description' => $o->mcp_access->description(),
                // Nothing about the organisation's data until its admins opt in.
                ...(isset($totalsById[$o->id]) ? [
                    'last_synced_at' => $o->last_synced_at?->toIso8601String(),
                    'xero_needs_reconnecting' => $o->xeroConnection === null || $o->xeroConnection->needsReauthorization(),
                    'totals' => $totalsById[$o->id],
                ] : []),
            ])->all(),
        ]);
    }
}
