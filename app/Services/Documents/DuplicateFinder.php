<?php

namespace App\Services\Documents;

use App\Models\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Other documents in the organisation that look like the same purchase. */
class DuplicateFinder
{
    public const SAME_NUMBER = 'number';

    public const SAME_DATE_AND_TOTAL = 'date_total';

    /**
     * @param  array<string, ?string>  $attributes  Column values, saved or still on the form
     * @return Collection<int, array{document: Document, reason: string}>
     */
    public function find(Document $document, array $attributes): Collection
    {
        $supplier = $attributes['supplier_key'] ?? null;

        $number = $attributes['invoice_key'] ?? null;
        $date = $attributes['document_date'] ?? null;
        $total = $attributes['total'] ?? null;
        $byDateAndTotal = $date !== null && $total !== null;

        if ($supplier === null || ($number === null && ! $byDateAndTotal)) {
            return collect();
        }

        return Document::withoutGlobalScopes()
            ->where('organisation_id', $document->organisation_id)
            ->where('supplier_key', $supplier)
            ->whereKeyNot($document->id)
            // Match in the query, so a long supplier history cannot push a match past the limit.
            ->where(function (Builder $query) use ($number, $date, $total, $byDateAndTotal): void {
                if ($number !== null) {
                    $query->orWhere('invoice_key', $number);
                }
                if ($byDateAndTotal) {
                    $query->orWhere(fn (Builder $same) => $same
                        ->whereDate('document_date', $date)
                        ->whereBetween('total', [(float) $total - 0.004, (float) $total + 0.004]));
                }
            })
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (Document $other): array => [
                'document' => $other,
                'reason' => $number !== null && $other->invoice_key === $number ? self::SAME_NUMBER : self::SAME_DATE_AND_TOTAL,
            ]);
    }
}
