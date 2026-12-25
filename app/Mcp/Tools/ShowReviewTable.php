<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Mcp\Resources\ReviewTableApp;
use App\Models\Organisation;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('show_review_table')]
#[Description('Show expense lines to the user as an interactive table where they can page through and tick lines off as reviewed themselves. Takes the same filters as search_expense_lines. Use it when the user wants to review lines by hand; use search_expense_lines to look something up.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
#[RendersApp(resource: ReviewTableApp::class)]
class ShowReviewTable extends SearchExpenseLines
{
    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        return Response::structured([
            ...$this->results($request, $organisation),
            'can_mark_reviewed' => $organisation->mcp_access->allows(McpAccess::Review),
        ]);
    }
}
