<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\McpAuditEntry;
use App\Models\Organisation;
use App\Models\User;
use App\Services\ExpenseReview\LineReviewUpdater;
use App\Support\ExpenseLineKey;
use App\Support\OrganisationContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A tool that works in one organisation. Every call checks, in order, that the user is still a member, that
 * the organisation's policy allows the action, and that its admins opted in to the level the tool needs.
 */
abstract class OrganisationTool extends Tool
{
    abstract protected function requiredAccess(): McpAccess;

    /** The OrganisationPolicy ability the user needs. */
    protected function ability(): string
    {
        return 'view';
    }

    abstract protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory;

    /**
     * @throws AuthorizationException|ValidationException
     */
    public function handle(Request $request): Response|ResponseFactory
    {
        $request->validate(['organisation' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();
        $organisation = $this->authorizedOrganisation($user, (string) $request->get('organisation'));

        OrganisationContext::set($organisation->id);

        try {
            return $this->run($request, $organisation, $user);
        } finally {
            OrganisationContext::set(null);
        }
    }

    protected function organisationSchema(JsonSchema $schema): Type
    {
        return $schema->string()
            ->description('Organisation id, from list_organisations.')
            ->required();
    }

    protected function lineIdsSchema(JsonSchema $schema): Type
    {
        return $schema->array()
            ->items($schema->string())
            ->min(1)
            ->max(LineReviewUpdater::MAX_LINES)
            ->description('line_id values exactly as returned by search_expense_lines.')
            ->required();
    }

    /**
     * The requested lines, in a stable order. Refuses the whole call when any is unknown, so an assistant
     * never believes it changed a line that it did not.
     *
     * @return list<ExpenseLineKey>
     *
     * @throws ValidationException
     */
    protected function requestedLines(Request $request, Organisation $organisation): array
    {
        $ids = $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:'.LineReviewUpdater::MAX_LINES],
            'line_ids.*' => ['required', 'string'],
        ])['line_ids'];

        $ids = array_values(array_unique($ids));
        sort($ids);

        $parsed = array_values(array_filter(array_map(ExpenseLineKey::parse(...), $ids)));
        $lines = app(LineReviewUpdater::class)->existingLines($organisation, $parsed);

        $found = array_map(fn (ExpenseLineKey $line): string => $line->toString(), $lines);
        $unknown = array_diff($ids, $found);
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'line_ids' => 'Nothing was changed. These lines do not exist in this organisation (a sync may have replaced them; search again): '.implode(', ', $unknown),
            ]);
        }

        usort($lines, fn (ExpenseLineKey $a, ExpenseLineKey $b): int => $a->toString() <=> $b->toString());

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    protected function audit(Organisation $organisation, User $user, string $summary, array $details): void
    {
        McpAuditEntry::create([
            'organisation_id' => $organisation->id,
            'user_id' => $user->id,
            'client_name' => $user->token()?->client?->name,
            'tool' => $this->name(),
            'summary' => $summary,
            'details' => $details,
        ]);
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizedOrganisation(User $user, string $publicId): Organisation
    {
        /** @var Organisation|null $organisation */
        $organisation = $user->organisations()->where('organisations.public_id', $publicId)->first();

        // One message for both cases, so ids of other organisations can't be probed.
        if ($organisation === null || Gate::forUser($user)->denies($this->ability(), $organisation)) {
            throw new AuthorizationException('Organisation not found, or the user is not a member. Use list_organisations to get valid ids.');
        }

        if (! $organisation->mcp_access->allows($this->requiredAccess())) {
            throw new AuthorizationException(sprintf(
                'AI assistant access for this organisation is set to "%s", and this tool needs "%s". An organisation admin can change it on the dashboard.',
                $organisation->mcp_access->label(),
                $this->requiredAccess()->label(),
            ));
        }

        return $organisation;
    }
}
