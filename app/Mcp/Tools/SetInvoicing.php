<?php

namespace App\Mcp\Tools;

use App\Enums\LineReviewPush;
use App\Mcp\Support\ExpenseLinePresenter;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroContact;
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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('set_invoicing')]
#[Description('Flag expense lines to be invoiced to a customer, or remove the flag. This changes Xero: flagging creates or updates a billable expense for the customer, and removing the flag deletes it. It does not create an invoice. Lines already on an invoice in Xero are skipped. Needs two calls: a preview, then a confirmation.')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld]
class SetInvoicing extends XeroWriteTool
{
    public function __construct(
        private readonly LineReviewUpdater $reviews,
        private readonly ExpenseLineReviewListQuery $query,
        private readonly ExpenseLinePresenter $presenter,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'line_ids' => $this->lineIdsSchema($schema),
            'needs_invoicing' => $schema->boolean()->description('true to flag the lines, false to remove the flag.')->required(),
            'contact_id' => $schema->string()
                ->description('Customer to invoice, from search_contacts. Only with needs_invoicing true. Leave out to keep the customer each line already has.'),
            'confirmation_token' => $this->confirmationSchema($schema),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $request->validate([
            'needs_invoicing' => ['required', 'boolean'],
            'contact_id' => ['nullable', 'uuid'],
        ]);
        $needsInvoicing = $request->boolean('needs_invoicing');
        $contactId = $request->get('contact_id');

        if ($contactId !== null && ! $needsInvoicing) {
            throw ValidationException::withMessages(['contact_id' => 'contact_id can only be given when needs_invoicing is true.']);
        }
        if ($contactId !== null && ! $this->reviews->contactExists($organisation, $contactId)) {
            throw ValidationException::withMessages(['contact_id' => 'That contact does not exist in this organisation. Use search_contacts.']);
        }

        $lines = $this->requestedLines($request, $organisation);
        $lineIds = array_map(fn (ExpenseLineKey $line): string => $line->toString(), $lines);

        return $this->previewThenApply($request, $organisation, $user, [
            'organisation' => $organisation->id,
            'line_ids' => $lineIds,
            'needs_invoicing' => $needsInvoicing,
            'contact_id' => $contactId,
        ], fn (): array => $this->preview($organisation, $lines, $needsInvoicing, $contactId), fn (): ResponseFactory => $this->apply($organisation, $user, $lines, $needsInvoicing, $contactId));
    }

    /**
     * @param  list<ExpenseLineKey>  $lines
     */
    private function apply(Organisation $organisation, User $user, array $lines, bool $needsInvoicing, ?string $contactId): ResponseFactory
    {
        $result = $this->reviews->updateInvoicing($organisation, $user, $lines, [
            'needs_invoicing' => $needsInvoicing,
            ...($contactId !== null ? ['selected_contact_id' => $contactId] : []),
        ], LineReviewPush::Invoicing);

        $updated = array_map(fn (ExpenseLineKey $line): string => $line->toString(), $result['updated']);
        $skipped = array_map(fn (ExpenseLineKey $line): string => $line->toString(), $result['skipped']);

        if ($updated !== []) {
            $this->audit($organisation, $user, trans_choice(
                $needsInvoicing ? ':count line flagged for invoicing|:count lines flagged for invoicing' : 'Invoicing flag removed from :count line|Invoicing flag removed from :count lines',
                count($updated),
            ), ['line_ids' => $updated, 'needs_invoicing' => $needsInvoicing, 'contact_id' => $contactId]);
        }

        return Response::structured([
            'status' => 'queued_for_xero',
            'message' => 'Saved here and queued to be sent to Xero. get_sync_status lists any that fail.',
            'updated' => $updated,
            'skipped_already_invoiced' => $skipped,
        ]);
    }

    /**
     * @param  list<ExpenseLineKey>  $lines
     * @return array<string, mixed>
     */
    private function preview(Organisation $organisation, array $lines, bool $needsInvoicing, ?string $contactId): array
    {
        $newCustomer = $contactId === null ? null : XeroContact::query()
            ->where('organisation_id', $organisation->id)
            ->where('xero_contact_id', $contactId)
            ->value('name');

        return [
            'needs_invoicing' => $needsInvoicing,
            'customer' => $newCustomer,
            'lines' => $this->query->forLines($organisation->id, $lines)->map(function (object $row) use ($organisation, $needsInvoicing, $newCustomer): array {
                $line = $this->presenter->present($organisation, $row);
                $customer = $newCustomer ?? $line['invoice_to']['name'] ?? null;

                return [
                    'line_id' => $line['line_id'],
                    'date' => $line['date'],
                    'supplier' => $line['supplier'],
                    'description' => $line['description'],
                    'amount' => $line['amount'],
                    'currency' => $line['currency'],
                    // Also what makes a confirmation lapse when someone changes either one.
                    'currently_flagged' => $line['needs_invoicing'],
                    'current_customer' => $line['invoice_to'],
                    'effect' => match (true) {
                        $line['invoiced_in_xero'] => 'Skipped: already on an invoice in Xero.',
                        ! $needsInvoicing => 'Flag removed, and any billable expense for it in Xero deleted.',
                        $customer === null => 'Flagged here only. Nothing goes to Xero until a customer is chosen.',
                        default => "Billable expense for {$customer} created or updated in Xero.",
                    },
                ];
            })->all(),
        ];
    }
}
