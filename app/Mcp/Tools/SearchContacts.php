<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroContact;
use App\Support\TextSearch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_contacts')]
#[Description('Find active Xero contacts by name, for example to get the contact_id that set_invoicing needs.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class SearchContacts extends OrganisationTool
{
    private const LIMIT = 50;

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Read;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'name' => $schema->string()->min(1)->max(255)->description('All or part of the contact name.')->required(),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:255']])['name'];

        $contacts = XeroContact::query()
            ->where('organisation_id', $organisation->id)
            ->where('is_archived', false)
            ->tap(fn ($query) => TextSearch::whereContains($query, ['name'], $name))
            ->orderBy('name')
            ->limit(self::LIMIT + 1)
            ->get(['xero_contact_id', 'name']);

        return Response::structured([
            'contacts' => $contacts->take(self::LIMIT)->map(fn (XeroContact $c): array => [
                'contact_id' => $c->xero_contact_id,
                'name' => $c->name,
            ])->values()->all(),
            'more_matches' => $contacts->count() > self::LIMIT,
        ]);
    }
}
