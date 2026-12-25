<?php

namespace App\Console\Commands;

use App\Models\Organisation;
use App\Models\XeroTaxRate;
use App\Models\XeroTransaction;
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

        $query = XeroTransaction::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->when($this->option('from'), fn ($q, $from) => $q->whereDate('occurred_on', '>=', $from))
            ->when($this->option('to'), fn ($q, $to) => $q->whereDate('occurred_on', '<=', $to));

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
        $this->line('Removed from Xero since first seen: '.(clone $query)->whereNotNull('removed_at')->count());
        $this->line('Tax rates: '.XeroTaxRate::withoutGlobalScopes()->where('organisation_id', $organisation->id)->count());

        return self::SUCCESS;
    }
}
