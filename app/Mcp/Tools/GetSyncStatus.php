<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use App\Support\ExpenseLineKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_sync_status')]
#[Description('Check how fresh the data is: the last few syncs from Xero, whether Xero needs reconnecting, and changes that failed to reach Xero.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetSyncStatus extends OrganisationTool
{
    private const FAILED_CHANGES_LIMIT = 20;

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Read;
    }

    public function schema(JsonSchema $schema): array
    {
        return ['organisation' => $this->organisationSchema($schema)];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $runs = SyncRun::query()->where('organisation_id', $organisation->id)->latest('id')->limit(5)->get();
        $failed = LineReview::query()->where('organisation_id', $organisation->id)
            ->where(fn ($q) => $q->whereNotNull('xero_push_error')->orWhereNotNull('xero_note_push_error'));
        $connection = $organisation->xeroConnection;

        return Response::structured([
            'last_synced_at' => $organisation->last_synced_at?->toIso8601String(),
            'xero_needs_reconnecting' => $connection === null || $connection->needsReauthorization(),
            'recent_syncs' => $runs->map(fn (SyncRun $run): array => [
                // Only reported: marking it failed would cancel someone's sync from a read-only tool.
                'status' => $run->isStale() ? 'not_responding' : $run->status,
                'date_from' => $run->date_from?->toDateString(),
                'date_to' => $run->date_to?->toDateString(),
                'started_at' => $run->started_at?->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
                'error' => $run->error_message,
            ])->all(),
            'failed_changes_count' => $failed->count(),
            'failed_changes' => $failed->latest('updated_at')->limit(self::FAILED_CHANGES_LIMIT)->get()
                ->map(fn (LineReview $review): array => [
                    'line_id' => ExpenseLineKey::fromRow($review)->toString(),
                    'error' => LineReview::describePushErrors($review->xero_push_error, $review->xero_note_push_error),
                ])->all(),
        ]);
    }
}
