<?php

namespace App\Console\Commands;

use App\Models\Organisation;
use App\Models\XeroTaxRate;
use App\Models\XeroTransaction;
use App\Services\Documents\Extraction\NumberChecks;
use Illuminate\Console\Command;

/** For checking the local copy against Xero's own reports. */
class SummariseXeroTransactionsCommand extends Command
{
    protected $signature = 'xero:transactions {organisation : Organisation public_id (ULID) or legacy slug} {--from=} {--to=}';

    protected $description = 'Count and total the synced spend money transactions and bills';

    public function handle(): int
    {
        $key = $this->argument('organisation');
        $organisation = Organisation::where('public_id', $key)->orWhere('slug', $key)->firstOrFail();

        $dates = [];
        foreach (['from', 'to'] as $option) {
            $value = $this->option($option);
            if ($value !== null && NumberChecks::date($value) === null) {
                $this->error("--{$option} must be a real date written as YYYY-MM-DD.");

                return self::FAILURE;
            }
            $dates[$option] = $value;
        }

        $query = XeroTransaction::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->when($dates['from'], fn ($q, $from) => $q->whereDate('occurred_on', '>=', $from))
            ->when($dates['to'], fn ($q, $to) => $q->whereDate('occurred_on', '<=', $to));

        $rows = (clone $query)->current()
            ->selectRaw('source_kind, status, currency_code, COUNT(*) as transactions, SUM(total) as total, SUM(total_tax) as tax')
            ->groupBy('source_kind', 'status', 'currency_code')
            ->orderBy('source_kind')->orderBy('status')->orderBy('currency_code')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                $row->source_kind, $row->status, $row->currency_code, $row->transactions,
                number_format((float) $row->total, 2), number_format((float) $row->tax, 2),
            ]);

        $this->table(['Kind', 'Status', 'Currency', 'Count', 'Total', 'Tax'], $rows->all());
        $this->line('No longer returned by Xero (deleted, voided, or moved to a date not yet synced): '.(clone $query)->whereNotNull('removed_at')->count());
        $this->line('Tax rates: '.XeroTaxRate::withoutGlobalScopes()->where('organisation_id', $organisation->id)->count());

        return self::SUCCESS;
    }
}
