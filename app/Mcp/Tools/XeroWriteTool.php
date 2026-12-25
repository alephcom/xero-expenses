<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Mcp\Support\WriteConfirmation;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ExpenseReview\LineReviewUpdater;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * A tool whose changes reach Xero. The first call only previews; see {@see WriteConfirmation}.
 */
abstract class XeroWriteTool extends OrganisationTool
{
    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Xero;
    }

    protected function ability(): string
    {
        return 'updateReviews';
    }

    protected function confirmationSchema(JsonSchema $schema): Type
    {
        return $schema->string()
            ->description('Leave out on the first call, which changes nothing and returns a preview with a token. Show the preview to the user, and only after they agree repeat the call with the same arguments and this token.');
    }

    /**
     * Preview the change, or apply it once the user's confirmation is redeemed. Checking the preview, applying
     * the change and recording it happen under one lock, so nobody's edit in between can be overwritten.
     *
     * @param  array<string, mixed>  $change  the arguments that decide what is written
     * @param  Closure(): array<string, mixed>  $preview
     * @param  Closure(): (Response|ResponseFactory)  $apply
     */
    protected function previewThenApply(Request $request, Organisation $organisation, User $user, array $change, Closure $preview, Closure $apply): Response|ResponseFactory
    {
        $token = $request->validate(['confirmation_token' => ['nullable', 'string']])['confirmation_token'] ?? '';
        $confirmations = app(WriteConfirmation::class);

        if ($token !== '') {
            return app(LineReviewUpdater::class)->exclusively(
                $organisation,
                fn (): Response|ResponseFactory => $confirmations->redeem($user, $this->name(), [...$change, 'preview' => $preview()], $token)
                    ? $apply()
                    : Response::error('Nothing was changed. The confirmation token has expired, was already used, was issued for different arguments, or the lines have changed since the preview. Call again without a token for a new preview.'),
            );
        }

        $shown = $preview();

        return Response::structured([
            'status' => 'confirmation_required',
            'message' => 'Nothing has changed yet. Show this preview to the user and ask whether to go ahead. If they agree, repeat the call with the same arguments and the confirmation_token.',
            'preview' => $shown,
            'confirmation_token' => $confirmations->issue($user, $this->name(), [...$change, 'preview' => $shown]),
            'expires_in_minutes' => WriteConfirmation::TTL_MINUTES,
        ]);
    }
}
