<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Mcp\Support\WriteConfirmation;
use App\Models\User;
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
     * Null once the user's confirmation has been redeemed and the change may go ahead; otherwise the
     * response to return.
     *
     * @param  array<string, mixed>  $change  everything that decides what is written
     * @param  callable(): array<string, mixed>  $preview
     */
    protected function confirmFirst(Request $request, User $user, array $change, callable $preview): Response|ResponseFactory|null
    {
        $token = $request->validate(['confirmation_token' => ['nullable', 'string']])['confirmation_token'] ?? '';
        $confirmations = app(WriteConfirmation::class);

        // Including the preview means a line someone edits in between has to be previewed again.
        $preview = $preview();
        $change['preview'] = $preview;

        if ($token !== '') {
            return $confirmations->redeem($user, $this->name(), $change, $token)
                ? null
                : Response::error('Nothing was changed. The confirmation token has expired, was already used, was issued for different arguments, or the lines have changed since the preview. Call again without a token for a new preview.');
        }

        return Response::structured([
            'status' => 'confirmation_required',
            'message' => 'Nothing has changed yet. Show this preview to the user and ask whether to go ahead. If they agree, repeat the call with the same arguments and the confirmation_token.',
            'preview' => $preview,
            'confirmation_token' => $confirmations->issue($user, $this->name(), $change),
            'expires_in_minutes' => WriteConfirmation::TTL_MINUTES,
        ]);
    }
}
