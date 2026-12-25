<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Mcp\Support\ExpenseLinePresenter;
use App\Models\Organisation;
use App\Models\User;
use App\Queries\ExpenseReview\ExpenseLineReviewListCriteria;
use App\Queries\ExpenseReview\ExpenseLineReviewListQuery;
use App\Support\ExpenseReviewDatePresets;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_expense_lines')]
#[Description('Search an organisation\'s expense lines (bank spend and supplier bills) synced from Xero, with their review status. Give date_from and date_to, or a date_preset; the default is last month. Returns one page of lines plus the count and totals of every matching line.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class SearchExpenseLines extends OrganisationTool
{
    private const TRI_STATE = ['all', 'yes', 'no'];

    public function __construct(
        private readonly ExpenseLineReviewListQuery $lines,
        private readonly ExpenseLinePresenter $presenter,
    ) {}

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Read;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'date_preset' => $schema->string()->enum(ExpenseReviewDatePresets::presetKeys())
                ->description('Previous full week, month, quarter or year. Ignored when date_from and date_to are given.'),
            'date_from' => $schema->string()->format('date')->description('YYYY-MM-DD, inclusive. Needs date_to.'),
            'date_to' => $schema->string()->format('date')->description('YYYY-MM-DD, inclusive. Needs date_from.'),
            'reviewed' => $schema->string()->enum(self::TRI_STATE)->default('all'),
            'needs_invoicing' => $schema->string()->enum(self::TRI_STATE)->default('all')
                ->description('Flagged to be invoiced to a customer, and not yet invoiced.'),
            'linked' => $schema->string()->enum(self::TRI_STATE)->default('all')
                ->description('Has a billable expense link in Xero.'),
            'search' => $schema->string()->max(255)
                ->description('Text in the description, reference, account, supplier or customer.'),
            'sort' => $schema->string()->enum(ExpenseLineReviewListQuery::SORTABLE)->default('occurred_on'),
            'direction' => $schema->string()->enum(['asc', 'desc'])->default('desc'),
            'page' => $schema->integer()->min(1)->default(1),
            'per_page' => $schema->integer()->min(1)->max(100)->default(25),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        return Response::structured($this->results($request, $organisation));
    }

    /**
     * @return array<string, mixed>
     */
    protected function results(Request $request, Organisation $organisation): array
    {
        $input = $request->validate([
            'date_preset' => ['nullable', Rule::in(ExpenseReviewDatePresets::presetKeys())],
            'date_from' => ['nullable', 'date_format:Y-m-d', 'required_with:date_to'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'required_with:date_from', 'after_or_equal:date_from'],
            'reviewed' => ['nullable', Rule::in(self::TRI_STATE)],
            'needs_invoicing' => ['nullable', Rule::in(self::TRI_STATE)],
            'linked' => ['nullable', Rule::in(self::TRI_STATE)],
            'search' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', Rule::in(ExpenseLineReviewListQuery::SORTABLE)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        [$from, $to] = isset($input['date_from'], $input['date_to'])
            ? [$input['date_from'], $input['date_to']]
            : ExpenseReviewDatePresets::rangeFor($input['date_preset'] ?? ExpenseReviewDatePresets::LAST_MONTH);

        $criteria = new ExpenseLineReviewListCriteria(
            organisationId: $organisation->id,
            dateFrom: $from,
            dateTo: $to,
            hasLink: $input['linked'] ?? 'all',
            needsInvoicing: $input['needs_invoicing'] ?? 'all',
            reviewed: $input['reviewed'] ?? 'all',
            search: $input['search'] ?? '',
            sortColumn: $input['sort'] ?? 'occurred_on',
            sortDirection: $input['direction'] ?? 'desc',
        );

        $page = $this->lines->paginate($criteria, (int) ($input['per_page'] ?? 25), (int) ($input['page'] ?? 1));

        return [
            'organisation' => ['id' => $organisation->getRouteKey(), 'name' => $organisation->name],
            'date_from' => $from,
            'date_to' => $to,
            'last_synced_at' => $organisation->last_synced_at?->toIso8601String(),
            'matching_lines' => $page->total(),
            // An object even when empty, so the shape doesn't depend on the data.
            'matching_totals_by_currency' => (object) $this->lines->totalsByCurrency($criteria),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'lines' => array_map(
                fn (object $row): array => $this->presenter->present($organisation, $row),
                $page->items(),
            ),
        ];
    }
}
