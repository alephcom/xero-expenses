<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Models\InboundAddress;
use App\Models\Organisation;
use App\Models\User;
use App\Queries\ExpenseReview\ExpenseLineReviewListCriteria;
use App\Queries\ExpenseReview\ExpenseLineReviewListQuery;
use App\Services\Documents\Matching\ReceiptOverview;
use App\Services\Xero\XeroWebTransactionUrl;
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

#[Name('find_missing_receipts')]
#[Description('List purchases (bank spend and supplier bills) that have no receipt: no file in Xero as of the last sync, and none waiting in this app that looks like a match. Purchases and suppliers marked in the app as needing no receipt are left out. Give date_from and date_to, or a date_preset; the default is last month. Also returns receipt_email, the address receipts can be forwarded to.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class FindMissingReceipts extends OrganisationTool
{
    public function __construct(
        private readonly ExpenseLineReviewListQuery $lines,
        private readonly ReceiptOverview $receipts,
        private readonly XeroWebTransactionUrl $urls,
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
            'search' => $schema->string()->max(255)
                ->description('Text in the description, reference, account, supplier or customer.'),
            'page' => $schema->integer()->min(1)->default(1),
            'per_page' => $schema->integer()->min(1)->max(100)->default(25),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $input = $request->validate([
            'date_preset' => ['nullable', Rule::in(ExpenseReviewDatePresets::presetKeys())],
            'date_from' => ['nullable', 'date_format:Y-m-d', 'required_with:date_to'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'required_with:date_from', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:255'],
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
            hasLink: 'all',
            needsInvoicing: 'all',
            reviewed: 'all',
            search: $input['search'] ?? '',
            sortColumn: 'occurred_on',
            sortDirection: 'desc',
            exceptTransactions: $this->receipts->for($organisation->id)->notMissing(),
            hasFileInXero: false,
            receiptNotNeeded: false,
        );

        $page = $this->lines->paginatePurchases($criteria, (int) ($input['per_page'] ?? 25), (int) ($input['page'] ?? 1));
        $descriptions = $this->lines
            ->linesOfPurchases($criteria, array_column($page->items(), 'parent_transaction_id'))
            ->groupBy(fn (object $line): string => $line->source_kind.'|'.$line->parent_transaction_id);

        $receiptEmail = config('services.inbound_email.domain')
            ? InboundAddress::activeFor($organisation)?->address()
            : null;

        return Response::structured([
            'organisation' => ['id' => $organisation->getRouteKey(), 'name' => $organisation->name],
            'date_from' => $from,
            'date_to' => $to,
            'last_synced_at' => $organisation->last_synced_at?->toIso8601String(),
            'receipt_email' => $receiptEmail,
            'receipt_email_help' => $receiptEmail === null
                ? 'Forwarding receipts by email is not set up for this organisation. The user can upload files in the app instead.'
                : 'Forward from the email address the user signs in to this app with ('.$user->email.'); mail from other addresses can be held for an admin. Attachments and receipts written in the message are read, but links are not followed. At most '.(int) config('services.inbound_email.daily_limit').' emailed files a day are read without an admin.',
            'missing' => $page->total(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'purchases' => array_map(fn (object $purchase): array => [
                'transaction_id' => (string) $purchase->parent_transaction_id,
                'type' => (string) $purchase->source_kind,
                'date' => substr((string) $purchase->occurred_on, 0, 10),
                'supplier' => $purchase->contact_name,
                'reference' => $purchase->parent_reference,
                'total' => number_format((float) $purchase->total, 2, '.', ''),
                'currency' => $purchase->currency_code,
                'descriptions' => ($descriptions[$purchase->source_kind.'|'.$purchase->parent_transaction_id] ?? collect())
                    ->pluck('description')->filter()->unique()->take(5)->values()->all(),
                'xero_url' => $this->urls->forLine($organisation->xero_short_code, (string) $purchase->source_kind, (string) $purchase->parent_transaction_id),
            ], $page->items()),
        ]);
    }
}
