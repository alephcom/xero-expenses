<?php

namespace App\Livewire\Org;

use App\Livewire\Concerns\SyncsFromXero;
use App\Livewire\Concerns\UploadsReceipts;
use App\Models\Document;
use App\Models\ExpenseLine;
use App\Models\Organisation;
use App\Models\ReceiptExemption;
use App\Models\SyncRun;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Queries\ExpenseReview\ExpenseLineReviewListCriteria;
use App\Queries\ExpenseReview\ExpenseLineReviewListQuery;
use App\Queries\ExpenseReview\OrganisationExpenseTotalsQuery;
use App\Services\Documents\DocumentStore;
use App\Services\Documents\Matching\ReceiptOverview;
use App\Services\Documents\Matching\ReceiptSummary;
use App\Services\ExpenseReview\LineReviewUpdater;
use App\Services\ExpenseReview\SyncRequester;
use App\Services\Xero\XeroWebTransactionUrl;
use App\Support\ExpenseLineKey;
use App\Support\ExpenseReviewDatePresets;
use App\Support\OrganisationContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class ExpenseLineReview extends Component
{
    use AuthorizesRequests;
    use SyncsFromXero;
    use UploadsReceipts;
    use WithPagination;

    public const MAX_NOTES_LENGTH = LineReviewUpdater::MAX_NOTES_LENGTH;

    private const MAX_SELECTED = 1000;

    public const MAX_SYNC_RANGE_DAYS = SyncRequester::MAX_RANGE_DAYS;

    public Organisation $organisation;

    #[Url(as: 'preset', except: '')]
    public string $datePreset = ExpenseReviewDatePresets::LAST_MONTH;

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    #[Url(as: 'link', except: 'all')]
    public string $hasLink = 'all';

    #[Url(as: 'invoice', except: 'all')]
    public string $needsInvoicingFilter = 'all';

    #[Url(as: 'reviewed', except: 'all')]
    public string $reviewedFilter = 'all';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'sort', except: 'occurred_on')]
    public string $sortColumn = 'occurred_on';

    #[Url(as: 'dir', except: 'desc')]
    public string $sortDirection = 'desc';

    /**
     * Bulk-selected lines on the current page, as "source_kind|parent_transaction_id|line_item_id".
     *
     * @var list<string>
     */
    public array $selected = [];

    /** @var list<string> */
    public array $expandedLineKeys = [];

    #[Url(as: 'receipt', except: 'all')]
    public string $receiptFilter = 'all';

    /** The purchase shown in the side panel, as "source_kind|transaction_id". */
    #[Url(as: 'purchase', except: '')]
    public string $openPurchase = '';

    /** A receipt picked or uploaded for the open purchase. */
    public string $openDocument = '';

    /** @var TemporaryUploadedFile|null */
    public $purchaseFile = null;

    public const RECEIPT_FILTERS = ['all', 'missing', 'match', 'attached', 'not_needed'];

    /**
     * Optional table columns that are visible (date and amount are always shown).
     *
     * @var list<string>
     */
    public array $columnToggles = [];

    private bool $applyingDatePreset = false;

    /** @var list<string> */
    private const DATA_COLUMN_KEYS = [
        'type',
        'ref',
        'total',
        'receipt',
        'xero',
        'linked',
        'reviewed',
        'invoice',
        'invoice_to',
        'notes',
    ];

    /** @var list<string> */
    private const REQUIRED_DATA_COLUMNS = ['total', 'receipt'];

    /** @var list<string> "account" is shown beside each line's description rather than as a column. */
    private const OPTIONAL_DATA_COLUMNS = [
        'type',
        'ref',
        'xero',
        'account',
        'linked',
        'reviewed',
        'invoice',
        'invoice_to',
        'notes',
    ];

    /** @var list<string> */
    private const OPTIONAL_COLUMNS_HIDDEN_BY_DEFAULT = ['type', 'ref', 'xero', 'linked', 'notes'];

    /**
     * Runs on every Livewire update request (not on the initial mount): membership can be revoked
     * while the page is open, and the route middleware does not run for those requests.
     */
    public function hydrate(): void
    {
        $this->authorize('view', $this->organisation);
        OrganisationContext::set($this->organisation->id);
    }

    public function dehydrate(): void
    {
        OrganisationContext::set(null);
    }

    public function mount(Organisation $organisation): void
    {
        $this->authorize('view', $organisation);
        OrganisationContext::set($organisation->id);
        $this->organisation = $organisation;
        $this->hydrateColumnTogglesFromCookie();

        $raw = request()->cookie($this->filterCookieName());

        if ($raw === null || $raw === '' || ! $this->hydrateFiltersFromCookie($raw)) {
            $this->applyDefaultDateRange();
        }

        // Filters in the URL (shared links, back/forward, refresh) take priority over the saved cookie.
        $this->overlayFiltersFromQuery(request()->query());
        $this->hydrateActiveSyncRunFromDatabase();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function overlayFiltersFromQuery(array $query): void
    {
        $str = fn (string $k): ?string => isset($query[$k]) && is_string($query[$k]) ? $query[$k] : null;

        // A link with any filter is a complete description of the view: start from defaults so the
        // recipient's saved cookie can't leak into filters the sender left at their default.
        if (array_intersect(['preset', 'from', 'to', 'link', 'invoice', 'reviewed', 'receipt', 'q', 'sort', 'dir'], array_keys($query)) !== []) {
            $this->hasLink = $this->needsInvoicingFilter = $this->reviewedFilter = $this->receiptFilter = 'all';
            $this->search = '';
            $this->sortColumn = 'occurred_on';
            $this->sortDirection = 'desc';
            $this->applyDefaultDateRange();
        }

        foreach (['link' => 'hasLink', 'invoice' => 'needsInvoicingFilter', 'reviewed' => 'reviewedFilter'] as $key => $prop) {
            if (($v = $str($key)) !== null) {
                $this->{$prop} = $this->coerceTriState($v);
            }
        }

        if (($v = $str('receipt')) !== null) {
            $this->receiptFilter = $this->coerceReceiptFilter($v);
        }

        if (($v = $str('q')) !== null) {
            $this->search = mb_substr($v, 0, 255);
        }

        if (($v = $str('sort')) !== null) {
            $this->sortColumn = in_array($v, ExpenseLineReviewListQuery::SORTABLE, true) ? $v : 'occurred_on';
        }

        if (($v = $str('dir')) !== null) {
            $this->sortDirection = in_array($v, ['asc', 'desc'], true) ? $v : 'desc';
        }

        $preset = $str('preset');
        $from = $str('from');
        $to = $str('to');

        if ($from !== null && $to !== null
            && $this->isValidDateString($from) && $this->isValidDateString($to) && $from <= $to) {
            $this->dateFrom = $from;
            $this->dateTo = $to;
            $this->datePreset = $preset !== null && in_array($preset, ExpenseReviewDatePresets::presetKeys(), true)
                ? $preset
                : ExpenseReviewDatePresets::CUSTOM;
        } elseif ($preset !== null && in_array($preset, ExpenseReviewDatePresets::presetKeys(), true)) {
            $this->datePreset = $preset;
            [$this->dateFrom, $this->dateTo] = ExpenseReviewDatePresets::rangeFor($preset);
        }
    }

    public function updatedDatePreset(): void
    {
        if ($this->datePreset === ExpenseReviewDatePresets::CUSTOM) {
            $this->resetPage();
            $this->persistFiltersToCookie();

            return;
        }

        if (! in_array($this->datePreset, ExpenseReviewDatePresets::presetKeys(), true)) {
            return;
        }

        $this->applyingDatePreset = true;
        [$from, $to] = ExpenseReviewDatePresets::rangeFor($this->datePreset);
        $this->dateFrom = $from;
        $this->dateTo = $to;
        $this->applyingDatePreset = false;
        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public function updatedDateFrom(): void
    {
        if (! $this->applyingDatePreset) {
            $this->datePreset = ExpenseReviewDatePresets::CUSTOM;
        }
        $this->resetPage();
        if (! $this->applyingDatePreset) {
            $this->persistFiltersToCookie();
        }
    }

    public function updatedDateTo(): void
    {
        if (! $this->applyingDatePreset) {
            $this->datePreset = ExpenseReviewDatePresets::CUSTOM;
        }
        $this->resetPage();
        if (! $this->applyingDatePreset) {
            $this->persistFiltersToCookie();
        }
    }

    public function updatedHasLink(): void
    {
        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public function updatedNeedsInvoicingFilter(): void
    {
        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public function updatedReviewedFilter(): void
    {
        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public function updatedReceiptFilter(): void
    {
        $this->receiptFilter = $this->coerceReceiptFilter($this->receiptFilter);
        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public function updatedColumnToggles(): void
    {
        $this->columnToggles = array_values(array_intersect($this->columnToggles, self::OPTIONAL_DATA_COLUMNS));
        $this->persistColumnsToCookie();
    }

    /**
     * @return list<string>
     */
    public static function defaultColumnToggles(): array
    {
        return array_values(array_diff(self::OPTIONAL_DATA_COLUMNS, self::OPTIONAL_COLUMNS_HIDDEN_BY_DEFAULT));
    }

    /**
     * @return list<string>
     */
    public function orderedVisibleDataColumns(): array
    {
        $visible = array_flip(array_merge(self::REQUIRED_DATA_COLUMNS, $this->columnToggles));

        return array_values(array_filter(self::DATA_COLUMN_KEYS, fn (string $k): bool => isset($visible[$k])));
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function optionalColumnsForPicker(): array
    {
        $labels = [
            'type' => __('Type'),
            'ref' => __('Ref'),
            'xero' => __('Xero'),
            'account' => __('Account'),
            'linked' => __('Linked customer'),
            'reviewed' => __('Reviewed'),
            'invoice' => __('Invoice'),
            'invoice_to' => __('Invoice to'),
            'notes' => __('Notes'),
        ];

        return collect(self::OPTIONAL_DATA_COLUMNS)
            ->map(fn (string $key): array => ['key' => $key, 'label' => $labels[$key]])
            ->all();
    }

    private function columnsCookieName(): string
    {
        return 'expense_line_review_columns_'.$this->organisation->id;
    }

    private function hydrateColumnTogglesFromCookie(): void
    {
        $raw = request()->cookie($this->columnsCookieName());
        if ($raw === null || $raw === '') {
            $this->columnToggles = self::defaultColumnToggles();

            return;
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            $this->columnToggles = self::defaultColumnToggles();

            return;
        }

        $keys = array_values(array_filter($data, fn (mixed $k): bool => is_string($k)));
        $this->columnToggles = array_values(array_intersect($keys, self::OPTIONAL_DATA_COLUMNS));
    }

    private function persistColumnsToCookie(): void
    {
        Cookie::queue(cookie(
            $this->columnsCookieName(),
            json_encode($this->columnToggles, JSON_THROW_ON_ERROR),
            60 * 24 * 365,
            '/',
            null,
            config('session.secure'),
            true,
            false,
            'lax'
        ));
    }

    public function sort(string $column): void
    {
        if (! in_array($column, ExpenseLineReviewListQuery::SORTABLE, true)) {
            return;
        }

        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = in_array($column, ['occurred_on', 'line_amount'], true) ? 'desc' : 'asc';
        }

        $this->resetPage();
        $this->persistFiltersToCookie();
    }

    public static function lineItemKey(string $sourceKind, string $parentTransactionId, string $lineItemId): string
    {
        return 'el-'.$sourceKind.'-'.$parentTransactionId.'-'.$lineItemId;
    }

    public static function parentGroupKey(object $row): string
    {
        return (string) $row->source_kind.'|'.(string) $row->parent_transaction_id;
    }

    /**
     * Visual grouping metadata for each line on the current page (same order as paginator items).
     *
     * @param  Collection<int, object>  $lines
     * @return list<array{key: string, is_start: bool, is_end: bool, stripe: int}>
     */
    public static function buildParentGroupLineMeta(Collection $lines): array
    {
        $items = $lines->values();
        $n = $items->count();
        if ($n === 0) {
            return [];
        }

        $meta = [];
        $stripeCounter = -1;
        $prevKey = null;

        for ($i = 0; $i < $n; $i++) {
            /** @var object $row */
            $row = $items[$i];
            $key = self::parentGroupKey($row);
            $isStart = $prevKey === null || $key !== $prevKey;
            if ($isStart) {
                $stripeCounter++;
            }
            $nextRow = $i < $n - 1 ? $items[$i + 1] : null;
            $nextKey = $nextRow !== null ? self::parentGroupKey($nextRow) : null;
            $isEnd = $nextKey === null || $nextKey !== $key;

            $meta[] = [
                'key' => $key,
                'is_start' => $isStart,
                'is_end' => $isEnd,
                'stripe' => $stripeCounter % 2,
            ];
            $prevKey = $key;
        }

        return $meta;
    }

    public function toggleExpandedLine(string $sourceKind, string $parentTransactionId, string $lineItemId): void
    {
        $key = self::lineItemKey($sourceKind, $parentTransactionId, $lineItemId);
        if (in_array($key, $this->expandedLineKeys, true)) {
            $this->expandedLineKeys = array_values(array_diff($this->expandedLineKeys, [$key]));
        } else {
            $this->expandedLineKeys[] = $key;
            $this->showPurchase($sourceKind, $parentTransactionId);
        }
    }

    /** Open a purchase in the side panel, with its first line ready to edit. */
    public function openPanel(string $sourceKind, string $transactionId): void
    {
        $lines = app(ExpenseLineReviewListQuery::class)->linesOfPurchase($this->organisation->id, $sourceKind, $transactionId);

        if ($lines->isEmpty()) {
            return;
        }

        $this->showPurchase($sourceKind, $transactionId);
        $first = self::lineItemKey($sourceKind, $transactionId, (string) $lines->first()->line_item_id);
        $this->expandedLineKeys = array_values(array_unique([...$this->expandedLineKeys, $first]));
    }

    public function closePanel(): void
    {
        $this->openPurchase = $this->openDocument = '';
        $this->expandedLineKeys = [];
        $this->reset('results');
    }

    public function setPurchaseReceiptNotNeeded(string $sourceKind, string $transactionId, bool $value): void
    {
        $this->setReceiptNotNeeded($sourceKind, $transactionId, ReceiptExemption::SCOPE_PURCHASE, $value);
    }

    /** Applies to every purchase from the supplier of this one, past and future. */
    public function setSupplierReceiptNotNeeded(string $sourceKind, string $transactionId, bool $value): void
    {
        $this->setReceiptNotNeeded($sourceKind, $transactionId, ReceiptExemption::SCOPE_SUPPLIER, $value);
    }

    private function setReceiptNotNeeded(string $sourceKind, string $transactionId, string $scope, bool $value): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $line = app(ExpenseLineReviewListQuery::class)
            ->linesOfPurchase($this->organisation->id, $sourceKind, $transactionId)
            ->first();
        $xeroId = $scope === ReceiptExemption::SCOPE_SUPPLIER ? $line?->parent_contact_id : $line?->parent_transaction_id;

        if ($xeroId !== null) {
            ReceiptExemption::set($this->organisation->id, (int) auth()->id(), $scope, (string) $xeroId, $value);
        }
    }

    /** Offer a receipt that is not attached yet for the open purchase. */
    public function chooseDocument(string $publicId): void
    {
        $this->openDocument = Document::findForOrganisation($this->organisation, $publicId)->public_id;
    }

    /** A receipt added from a purchase's panel. */
    public function uploadForPurchase(DocumentStore $store): void
    {
        if ($this->purchaseFile === null) {
            return;
        }

        $this->files = [$this->purchaseFile];
        $this->purchaseFile = null;
        $this->save($store);
        $this->openDocument = $this->results[0]['id'] ?? $this->openDocument;
    }

    #[On('receipts-changed')]
    public function refreshReceipts(): void {}

    #[On('match-dismissed')]
    public function forgetChosenDocument(): void
    {
        $this->openDocument = '';
    }

    protected function syncRange(): array
    {
        return [$this->dateFrom, $this->dateTo];
    }

    protected function syncReturnUrl(): string
    {
        return route('orgs.expenses', $this->organisation);
    }

    private function showPurchase(string $sourceKind, string $transactionId): void
    {
        $purchase = $sourceKind.'|'.$transactionId;

        if ($this->openPurchase !== $purchase) {
            $this->openPurchase = $purchase;
            $this->openDocument = '';
            $this->reset('results');
        }
    }

    public function isLineExpanded(object $row): bool
    {
        $key = self::lineItemKey(
            (string) $row->source_kind,
            (string) $row->parent_transaction_id,
            (string) $row->line_item_id
        );

        return in_array($key, $this->expandedLineKeys, true);
    }

    public function toggleNeedsInvoicing(string $sourceKind, string $parentTransactionId, string $lineItemId, bool $value): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $line = $this->validatedLine($sourceKind, $parentTransactionId, $lineItemId);

        $this->updateInvoicing($line, ['needs_invoicing' => $value]);
    }

    public function toggleReviewed(string $sourceKind, string $parentTransactionId, string $lineItemId, bool $value): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $line = $this->validatedLine($sourceKind, $parentTransactionId, $lineItemId);

        $this->reviews()->setReviewed($this->organisation, auth()->user(), [$line], $value);
    }

    public function updateSelectedContact(string $sourceKind, string $parentTransactionId, string $lineItemId, ?string $contactId): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $line = $this->validatedLine($sourceKind, $parentTransactionId, $lineItemId);

        $contactId = $contactId !== null && $contactId !== '' ? $contactId : null;

        if ($contactId !== null) {
            Validator::make(
                ['contact_id' => $contactId],
                [
                    'contact_id' => [
                        'uuid',
                        Rule::exists('xero_contacts', 'xero_contact_id')
                            ->where('organisation_id', $this->organisation->id),
                    ],
                ],
            )->validate();
        }

        $this->updateInvoicing($line, ['selected_contact_id' => $contactId]);
    }

    public function updateNotes(string $sourceKind, string $parentTransactionId, string $lineItemId, string $notes): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $line = $this->validatedLine($sourceKind, $parentTransactionId, $lineItemId);

        Validator::make(
            ['notes' => $notes],
            ['notes' => ['string', 'max:'.self::MAX_NOTES_LENGTH]],
        )->validate();

        $this->reviews()->setNotes($this->organisation, auth()->user(), $line, $notes);
        session()->flash('status', __('Your changes will be sent to Xero shortly.'));
    }

    public function updateAccount(string $sourceKind, string $parentTransactionId, string $lineItemId, ?string $accountId): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $line = $this->validatedLine($sourceKind, $parentTransactionId, $lineItemId);
        $accountId = $accountId !== null && $accountId !== '' ? $accountId : null;

        if ($accountId !== null) {
            Validator::make(
                ['account_id' => $accountId],
                ['account_id' => [Rule::in($this->reviews()->selectableAccounts($this->organisation)->pluck('xero_account_id')->all())]],
            )->validate();
        }

        if (! $this->reviews()->setAccount($this->organisation, auth()->user(), $line, $accountId)) {
            session()->flash('billable_expense_locked', $this->reviews()->recodingLockReason($this->organisation, $line));
        }
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function bulkSetReviewed(bool $value): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $lines = $this->resolveSelectedLines();
        foreach (array_chunk($lines, LineReviewUpdater::MAX_LINES) as $batch) {
            $this->reviews()->setReviewed($this->organisation, auth()->user(), $batch, $value);
        }

        $this->selected = [];
        session()->flash('status', trans_choice(
            $value ? ':count line marked as reviewed.|:count lines marked as reviewed.' : ':count line marked as not reviewed.|:count lines marked as not reviewed.',
            count($lines)
        ));
    }

    public function bulkSetNeedsInvoicing(bool $value): void
    {
        $this->authorize('updateReviews', $this->organisation);

        $updated = $skipped = 0;
        foreach (array_chunk($this->resolveSelectedLines(), LineReviewUpdater::MAX_LINES) as $batch) {
            $result = $this->reviews()->updateInvoicing($this->organisation, auth()->user(), $batch, ['needs_invoicing' => $value]);
            $updated += count($result['updated']);
            $skipped += count($result['skipped']);
        }

        $this->selected = [];
        if ($updated > 0) {
            session()->flash('status', trans_choice(':count line updated; changes will be sent to Xero shortly.|:count lines updated; changes will be sent to Xero shortly.', $updated));
        }
        if ($skipped > 0) {
            session()->flash('billable_expense_locked', trans_choice(':count line was skipped because it is already invoiced in Xero.|:count lines were skipped because they are already invoiced in Xero.', $skipped));
        }
    }

    /**
     * Selected keys that are well-formed and exist in this organisation.
     *
     * @return list<ExpenseLineKey>
     */
    private function resolveSelectedLines(): array
    {
        $keys = array_slice(array_unique(array_filter($this->selected, 'is_string')), 0, self::MAX_SELECTED);
        $lines = array_values(array_filter(array_map(ExpenseLineKey::parse(...), $keys)));
        $existing = [];

        foreach (array_chunk($lines, LineReviewUpdater::MAX_LINES) as $batch) {
            $existing = [...$existing, ...$this->reviews()->existingLines($this->organisation, $batch)];
        }

        return $existing;
    }

    /**
     * @param  array{needs_invoicing?: bool, selected_contact_id?: ?string}  $changes
     */
    private function updateInvoicing(ExpenseLineKey $line, array $changes): void
    {
        $result = $this->reviews()->updateInvoicing($this->organisation, auth()->user(), [$line], $changes);

        if ($result['skipped'] !== []) {
            session()->flash('billable_expense_locked', __('This line is already invoiced in Xero. Billable link settings cannot be changed here.'));

            return;
        }

        session()->flash('status', __('Your changes will be sent to Xero shortly.'));
    }

    private function reviews(): LineReviewUpdater
    {
        return app(LineReviewUpdater::class);
    }

    private function validatedLine(string $sourceKind, string $parentTransactionId, string $lineItemId): ExpenseLineKey
    {
        Validator::make(
            [
                'source_kind' => $sourceKind,
                'parent_transaction_id' => $parentTransactionId,
                'line_item_id' => $lineItemId,
            ],
            [
                'source_kind' => ['required', 'string', Rule::in([ExpenseLine::SOURCE_SPEND, ExpenseLine::SOURCE_BILL])],
                'parent_transaction_id' => ['required', 'uuid'],
                'line_item_id' => [
                    'required',
                    'uuid',
                    Rule::exists('expense_lines', 'line_item_id')
                        ->where('organisation_id', $this->organisation->id)
                        ->where('source_kind', $sourceKind)
                        ->where('parent_transaction_id', $parentTransactionId),
                ],
            ],
        )->validate();

        return new ExpenseLineKey($sourceKind, $parentTransactionId, $lineItemId);
    }

    private function filterCookieName(): string
    {
        return 'expense_line_review_filters_'.$this->organisation->id;
    }

    private function applyDefaultDateRange(): void
    {
        $this->datePreset = ExpenseReviewDatePresets::LAST_MONTH;
        [$this->dateFrom, $this->dateTo] = ExpenseReviewDatePresets::rangeFor(ExpenseReviewDatePresets::LAST_MONTH);
    }

    private function hydrateFiltersFromCookie(string $raw): bool
    {
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return false;
        }

        $from = isset($data['date_from']) && is_string($data['date_from']) ? $data['date_from'] : '';
        $to = isset($data['date_to']) && is_string($data['date_to']) ? $data['date_to'] : '';
        if (! $this->isValidDateString($from) || ! $this->isValidDateString($to) || $from > $to) {
            return false;
        }

        $allowedPresets = [...ExpenseReviewDatePresets::presetKeys(), ExpenseReviewDatePresets::CUSTOM];
        $preset = isset($data['date_preset']) && is_string($data['date_preset']) ? $data['date_preset'] : ExpenseReviewDatePresets::LAST_MONTH;
        if (! in_array($preset, $allowedPresets, true)) {
            $preset = ExpenseReviewDatePresets::CUSTOM;
        }

        $this->datePreset = $preset;
        $this->dateFrom = $from;
        $this->dateTo = $to;
        $this->hasLink = $this->coerceTriState($data['has_link'] ?? 'all');
        $this->needsInvoicingFilter = $this->coerceTriState($data['needs_invoicing'] ?? 'all');
        $this->reviewedFilter = $this->coerceTriState($data['reviewed'] ?? 'all');
        $this->receiptFilter = $this->coerceReceiptFilter($data['receipt'] ?? 'all');
        $this->search = isset($data['search']) && is_string($data['search']) ? $data['search'] : '';

        $sortCol = isset($data['sort_column']) && is_string($data['sort_column']) ? $data['sort_column'] : 'occurred_on';
        $this->sortColumn = in_array($sortCol, ExpenseLineReviewListQuery::SORTABLE, true) ? $sortCol : 'occurred_on';

        $dir = isset($data['sort_direction']) && is_string($data['sort_direction']) ? $data['sort_direction'] : 'desc';
        $this->sortDirection = in_array($dir, ['asc', 'desc'], true) ? $dir : 'desc';

        return true;
    }

    private function persistFiltersToCookie(): void
    {
        $payload = json_encode([
            'date_preset' => $this->datePreset,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'has_link' => $this->hasLink,
            'needs_invoicing' => $this->needsInvoicingFilter,
            'reviewed' => $this->reviewedFilter,
            'receipt' => $this->receiptFilter,
            'search' => $this->search,
            'sort_column' => $this->sortColumn,
            'sort_direction' => $this->sortDirection,
        ], JSON_THROW_ON_ERROR);

        Cookie::queue(cookie(
            $this->filterCookieName(),
            $payload,
            60 * 24 * 365,
            '/',
            null,
            config('session.secure'),
            true,
            false,
            'lax'
        ));
    }

    private function coerceReceiptFilter(mixed $value): string
    {
        return in_array($value, self::RECEIPT_FILTERS, true) ? $value : 'all';
    }

    private function coerceTriState(mixed $value): string
    {
        if ($value === 'yes' || $value === 'no' || $value === 'all') {
            return $value;
        }

        return 'all';
    }

    /**
     * Loaded once by the page's Alpine store rather than embedded in every render (polling re-renders
     * every two seconds during a sync, and organisations can have thousands of contacts).
     *
     * @return list<array{id: string, name: string}>
     */
    #[Renderless]
    public function loadContactsForPicker(): array
    {
        $this->authorize('view', $this->organisation);

        return resolve(ExpenseLineReviewListQuery::class)->contactsForPicker($this->organisation->id);
    }

    /**
     * @return array{rows: LengthAwarePaginator, pageSelectionKeys: list<string>}
     */
    protected function viewData(): array
    {
        $query = resolve(ExpenseLineReviewListQuery::class);
        $receipts = app(ReceiptOverview::class)->for($this->organisation->id);
        $criteria = $this->listCriteria($receipts);
        $purchases = $query->paginatePurchases($criteria);

        // Bulk updates can empty the last page (e.g. under a "not reviewed" filter); step back to a real page.
        if ($purchases->isEmpty() && $purchases->currentPage() > 1) {
            $this->setPage(max(1, $purchases->lastPage()));
            $purchases = $query->paginatePurchases($criteria);
        }

        // Lines follow the order of their purchases, so each purchase's lines sit together.
        $order = $purchases->getCollection()
            ->map(fn (object $purchase): string => self::parentGroupKey($purchase))
            ->flip();
        $rows = $query->linesOfPurchases($criteria, $purchases->getCollection()->pluck('parent_transaction_id')->all())
            ->filter(fn (object $row): bool => $order->has(self::parentGroupKey($row)))
            ->sortBy(fn (object $row): int => $order[self::parentGroupKey($row)])
            ->values();

        $panel = $this->panelData($receipts);
        $onScreen = $rows->concat($panel['lines'] ?? []);

        $keys = $onScreen->map(fn (object $row): string => self::lineItemKey(
            (string) $row->source_kind,
            (string) $row->parent_transaction_id,
            (string) $row->line_item_id
        ))->all();
        $this->expandedLineKeys = array_values(array_intersect($this->expandedLineKeys, $keys));

        $selectionKeys = fn (Collection $lines): array => $lines
            ->map(fn (object $row): string => $row->source_kind.'|'.$row->parent_transaction_id.'|'.$row->line_item_id)
            ->all();
        $pageSelectionKeys = $selectionKeys($rows);
        $this->selected = array_values(array_intersect($this->selected, $pageSelectionKeys));

        return [
            'purchases' => $purchases,
            'rows' => $rows,
            'pageSelectionKeys' => $pageSelectionKeys,
            'receiptStatuses' => $purchases->getCollection()->mapWithKeys(fn (object $purchase): array => [
                self::parentGroupKey($purchase) => $receipts->statusFor($purchase->parent_transaction_id, (bool) $purchase->has_file, (bool) $purchase->receipt_not_needed),
            ])->all(),
            'panel' => $panel,
            'unmatchedCount' => Document::unattached($this->organisation->id)->count(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function panelData(ReceiptSummary $receipts): ?array
    {
        [$sourceKind, $transactionId] = array_pad(explode('|', $this->openPurchase, 2), 2, '');
        $lines = $transactionId === ''
            ? collect()
            : app(ExpenseLineReviewListQuery::class)->linesOfPurchase($this->organisation->id, $sourceKind, $transactionId);

        if ($lines->isEmpty()) {
            return null;
        }

        $transaction = XeroTransaction::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->where('xero_transaction_id', $transactionId)
            ->first();
        $notNeeded = $lines->first()->purchase_exemption_id !== null || $lines->first()->supplier_exemption_id !== null;
        $status = $receipts->statusFor($transactionId, (bool) $transaction?->has_attachments, $notNeeded);

        $documents = fn (array $ids) => Document::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (Document $d): int => (int) array_search($d->id, $ids, true))
            ->values();
        $published = fn (string $publicationStatus): array => $receipts->publications
            ->where('xero_transaction_id', $transactionId)
            ->where('status', $publicationStatus)
            ->pluck('document_id')
            ->all();

        $attached = $documents($published(XeroPublication::STATUS_DONE));
        $unsettled = $documents([...$published(XeroPublication::STATUS_PENDING), ...$published(XeroPublication::STATUS_FAILED)]);
        $matches = $documents($receipts->documentsMatching($transactionId));

        // What the receipt panel works on: a choice made here, then an attempt under way, then a match.
        $current = $this->openDocument !== ''
            ? Document::findForOrganisation($this->organisation, $this->openDocument)
            : ($unsettled->first() ?? $matches->first());

        return [
            'sourceKind' => $sourceKind,
            'transactionId' => $transactionId,
            'transaction' => $transaction,
            'lines' => $lines,
            'status' => $status,
            'attached' => $attached,
            'current' => $current,
            'otherMatches' => $matches->reject(fn (Document $d): bool => $d->id === $current?->id)->values(),
            'choices' => $current === null
                ? Document::unattached($this->organisation->id)->latest('id')->limit(50)->get()
                : collect(),
        ];
    }

    private function listCriteria(ReceiptSummary $receipts): ExpenseLineReviewListCriteria
    {
        $published = $receipts->transactionsWith(XeroPublication::STATUS_DONE, XeroPublication::STATUS_PENDING, XeroPublication::STATUS_FAILED);

        [$only, $except, $hasFile, $also, $notNeeded] = match ($this->receiptFilter) {
            'missing' => [null, $receipts->notMissing(), false, [], false],
            'match' => [array_values(array_diff($receipts->matchedTransactions(), $published)), [], null, [], null],
            'attached' => [null, [], true, $receipts->transactionsWith(XeroPublication::STATUS_DONE), null],
            'not_needed' => [null, $receipts->notMissing(), false, [], true],
            default => [null, [], null, [], null],
        };

        return new ExpenseLineReviewListCriteria(
            organisationId: $this->organisation->id,
            dateFrom: $this->dateFrom,
            dateTo: $this->dateTo,
            hasLink: $this->hasLink,
            needsInvoicing: $this->needsInvoicingFilter,
            reviewed: $this->reviewedFilter,
            search: $this->search,
            sortColumn: $this->sortColumn,
            sortDirection: $this->sortDirection,
            onlyTransactions: $only,
            exceptTransactions: $except,
            hasFileInXero: $hasFile,
            alsoTransactions: $also,
            receiptNotNeeded: $notNeeded,
        );
    }

    public function render()
    {
        $data = $this->viewData();
        $data['xeroWebTransactionUrl'] = resolve(XeroWebTransactionUrl::class);

        $activeSyncRun = null;
        if ($this->activeSyncRunId !== null) {
            $activeSyncRun = SyncRun::withoutGlobalScopes()
                ->where('organisation_id', $this->organisation->id)
                ->whereKey($this->activeSyncRunId)
                ->first();
        }

        $stepKey = $activeSyncRun !== null
            ? ($activeSyncRun->meta['step'] ?? ($activeSyncRun->status === SyncRun::STATUS_QUEUED ? 'queued' : null))
            : null;
        $data['activeSyncRun'] = $activeSyncRun;
        $data['activeSyncRunStepLabel'] = $this->labelForSyncStep($stepKey);
        $data['accountChoices'] = $data['panel'] ?? null ? $this->reviews()->selectableAccounts($this->organisation) : collect();
        $data['visibleCols'] = $this->orderedVisibleDataColumns();
        $data['optionalColumnsForPicker'] = $this->optionalColumnsForPicker();

        $data['organisationExpenseTotalsStats'] = app(OrganisationExpenseTotalsQuery::class)
            ->forOrganisationIds([$this->organisation->id])[$this->organisation->id];

        return view('livewire.org.expense-line-review', $data);
    }
}
