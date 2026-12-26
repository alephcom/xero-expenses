<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\Document;
use App\Models\InboundEmail;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Documents\Matching\MatchCandidate;
use App\Services\Documents\Matching\ReceiptOverview;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_unmatched_receipts')]
#[Description('List receipts in this app that are not attached to Xero yet, newest first, with what was read from each and the purchase it looks like. Use it to check that forwarded receipts arrived; reading can take a few minutes. A person checks and attaches them at review_url.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListUnmatchedReceipts extends OrganisationTool
{
    public function __construct(private readonly ReceiptOverview $receipts) {}

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Read;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'page' => $schema->integer()->min(1)->default(1),
            'per_page' => $schema->integer()->min(1)->max(100)->default(25),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $input = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        Document::failStale($organisation->id);

        $matches = $this->receipts->for($organisation->id)->best;
        $page = Document::unattached($organisation->id)
            ->orderByDesc('id')
            ->paginate((int) ($input['per_page'] ?? 25), page: (int) ($input['page'] ?? 1));

        return Response::structured([
            'organisation' => ['id' => $organisation->getRouteKey(), 'name' => $organisation->name],
            'emails_needing_an_admin' => InboundEmail::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->needingAttention()
                ->count(),
            'unmatched' => $page->total(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'receipts' => array_map(fn (Document $document): array => [
                'file' => $document->original_filename,
                'added_at' => $document->created_at?->toIso8601String(),
                'added_by' => $document->source,
                'status' => $document->statusLabel(),
                'problem' => $document->failure_message,
                'supplier' => $document->supplier_name,
                'date' => $document->document_date?->toDateString(),
                'total' => $document->total === null ? null : number_format((float) $document->total, 2, '.', ''),
                'currency' => $document->currency_code,
                'looks_like' => $this->match($matches[$document->id] ?? null),
                'review_url' => route('orgs.documents', ['organisation' => $organisation, 'open' => $document->public_id]),
            ], $page->items()),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function match(?MatchCandidate $match): ?array
    {
        return $match === null ? null : [
            'transaction_id' => $match->transaction->xero_transaction_id,
            'date' => $match->transaction->occurred_on?->toDateString(),
            'supplier' => $match->contactName,
            'total' => number_format((float) $match->transaction->total, 2, '.', ''),
            'currency' => $match->transaction->currency_code,
            'reasons' => $match->reasons,
        ];
    }
}
