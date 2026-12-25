<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ExpenseReview\LineReviewUpdater;
use App\Support\ExpenseLineKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('mark_lines_reviewed')]
#[Description('Mark expense lines as reviewed, or not reviewed. Changes this app only; nothing is sent to Xero. Reviewed means a person has checked the line, so only mark lines the user asked you to.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class MarkLinesReviewed extends OrganisationTool
{
    public function __construct(private readonly LineReviewUpdater $reviews) {}

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Review;
    }

    protected function ability(): string
    {
        return 'updateReviews';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'line_ids' => $this->lineIdsSchema($schema),
            'reviewed' => $schema->boolean()->description('true for reviewed, false for not reviewed.')->required(),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $request->validate(['reviewed' => ['required', 'boolean']]);
        $reviewed = $request->boolean('reviewed');
        $lines = $this->requestedLines($request, $organisation);

        $this->reviews->exclusively($organisation, function () use ($organisation, $user, $lines, $reviewed): void {
            $this->reviews->setReviewed($organisation, $user, $lines, $reviewed);
            $this->audit($organisation, $user, trans_choice(
                $reviewed ? ':count line marked as reviewed|:count lines marked as reviewed' : ':count line marked as not reviewed|:count lines marked as not reviewed',
                count($lines),
            ), [
                'line_ids' => array_map(fn (ExpenseLineKey $line): string => $line->toString(), $lines),
                'reviewed' => $reviewed,
            ]);
        });

        return Response::structured(['updated' => count($lines), 'reviewed' => $reviewed]);
    }
}
