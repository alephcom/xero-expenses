<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Exceptions\SyncRequestRefusedException;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ExpenseReview\SyncRequester;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('request_sync')]
#[Description('Fetch the latest expense lines from Xero for a date range of up to 366 days. Runs in the background, usually for a few minutes; check get_sync_status. Review status and notes are kept. Only one sync runs at a time.')]
#[IsDestructive(false)]
#[IsOpenWorld]
class RequestSync extends OrganisationTool
{
    public function __construct(private readonly SyncRequester $syncs) {}

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Xero;
    }

    protected function ability(): string
    {
        return 'sync';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'date_from' => $schema->string()->format('date')->description('YYYY-MM-DD, inclusive.')->required(),
            'date_to' => $schema->string()->format('date')->description('YYYY-MM-DD, inclusive.')->required(),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $input = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d'],
        ]);

        try {
            $this->syncs->request($organisation, $user, $input['date_from'], $input['date_to'], fn () => $this->audit(
                $organisation,
                $user,
                __('Sync started for :from to :to', ['from' => $input['date_from'], 'to' => $input['date_to']]),
                $input,
            ));
        } catch (SyncRequestRefusedException $e) {
            return Response::error($e->getMessage());
        }

        return Response::structured([
            'status' => 'queued',
            'message' => 'Sync started. Use get_sync_status to see when it finishes.',
        ]);
    }
}
