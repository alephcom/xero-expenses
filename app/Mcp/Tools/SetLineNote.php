<?php

namespace App\Mcp\Tools;

use App\Enums\LineReviewPush;
use App\Mcp\Support\ExpenseLinePresenter;
use App\Models\Organisation;
use App\Models\User;
use App\Queries\ExpenseReview\ExpenseLineReviewListQuery;
use App\Services\ExpenseReview\LineReviewUpdater;
use App\Support\ExpenseLineKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('set_line_note')]
#[Description('Replace the note on one expense line. The new note is also added to the transaction\'s history in Xero, where it cannot be edited or removed and is cut off after about 2,000 characters. Needs two calls: a preview, then a confirmation.')]
#[IsDestructive]
#[IsOpenWorld]
class SetLineNote extends XeroWriteTool
{
    /** History entries are cut at a width of 2,000, up to about 150 of which identifies the line. */
    private const XERO_NOTE_WIDTH = 1850;

    public function __construct(
        private readonly LineReviewUpdater $reviews,
        private readonly ExpenseLineReviewListQuery $query,
        private readonly ExpenseLinePresenter $presenter,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'line_id' => $schema->string()->description('line_id exactly as returned by search_expense_lines.')->required(),
            'note' => $schema->string()->min(1)->max(LineReviewUpdater::MAX_NOTES_LENGTH)
                ->description('The full new note. It replaces the current one, so include anything worth keeping.')->required(),
            'confirmation_token' => $this->confirmationSchema($schema),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $input = $request->validate([
            'line_id' => ['required', 'string'],
            'note' => ['required', 'string', 'max:'.LineReviewUpdater::MAX_NOTES_LENGTH],
        ]);

        $parsed = ExpenseLineKey::parse($input['line_id']);
        $line = $parsed === null ? null : ($this->reviews->existingLines($organisation, [$parsed])[0] ?? null);
        if ($line === null) {
            throw ValidationException::withMessages(['line_id' => 'That line does not exist in this organisation. Search again for its current line_id.']);
        }

        return $this->previewThenApply($request, $organisation, $user, [
            'organisation' => $organisation->id,
            'line_id' => $line->toString(),
            'note' => $input['note'],
        ], function () use ($organisation, $line, $input): array {
            $current = $this->presenter->present($organisation, $this->query->forLines($organisation->id, [$line])->firstOrFail());

            return [
                'line' => array_intersect_key($current, array_flip(['line_id', 'date', 'supplier', 'description', 'amount', 'currency'])),
                'current_note' => $current['notes'],
                'new_note' => $input['note'],
                'effect' => 'The note is replaced here and permanently added to the transaction history in Xero.'
                    .(mb_strwidth($input['note']) > self::XERO_NOTE_WIDTH ? ' It may be too long for Xero, which would then only get the beginning.' : ''),
            ];
        }, function () use ($organisation, $user, $line, $input): ResponseFactory {
            $this->reviews->setNotes($organisation, $user, $line, $input['note'], LineReviewPush::Note);
            $this->audit($organisation, $user, __('Note changed on 1 line'), [
                'line_ids' => [$line->toString()],
                'note' => $input['note'],
            ]);

            return Response::structured([
                'status' => 'queued_for_xero',
                'message' => 'Saved here and queued to be sent to Xero. get_sync_status lists any that fail.',
            ]);
        });
    }
}
