<?php

namespace App\Services\Documents;

use App\Models\Document;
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

        if ($supplier === null) {
            return collect();
        }

        $number = $attributes['invoice_key'] ?? null;
        $date = $attributes['document_date'] ?? null;
        $total = $attributes['total'] ?? null;

        return Document::withoutGlobalScopes()
            ->where('organisation_id', $document->organisation_id)
            ->where('supplier_key', $supplier)
            ->whereKeyNot($document->id)
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(function (Document $other) use ($number, $date, $total): ?array {
                if ($number !== null && $other->invoice_key === $number) {
                    return ['document' => $other, 'reason' => self::SAME_NUMBER];
                }

                if ($date !== null && $total !== null && $other->total !== null
                    && $other->document_date?->format('Y-m-d') === $date
                    && abs((float) $other->total - (float) $total) < 0.005) {
                    return ['document' => $other, 'reason' => self::SAME_DATE_AND_TOTAL];
                }

                return null;
            })
            ->filter()
            ->values();
    }
}
