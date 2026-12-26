<?php

namespace App\Services\Documents\Matching;

use App\Models\Document;
use App\Models\DocumentMatchDismissal;
use App\Models\ExpenseLine;
use App\Models\Organisation;
use App\Models\XeroContact;
use App\Models\XeroTransaction;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\Extraction\NumberChecks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Finds the synced spend money and bills that a reviewed document may belong to. It never writes. */
class TransactionMatcher
{
    public const SUGGEST_AT = 75;

    public const SUGGEST_LEAD = 15;

    public const LIKELY_AT = 50;

    private const DAYS_BEFORE = 7;

    private const DAYS_AFTER = 10;

    private const NUMBER_DAYS = 90;

    private const LIMIT = 10;

    public function match(Document $document): MatchResult
    {
        return $this->matchAll($document->organisation_id, collect([$document]))[$document->id];
    }

    /**
     * Match several documents of one organisation, reading the synced data once.
     *
     * @param  Collection<int, Document>  $documents
     * @return array<int, MatchResult> Keyed by document id
     */
    public function matchAll(int $organisationId, Collection $documents): array
    {
        $results = $documents->mapWithKeys(fn (Document $d): array => [$d->id => new MatchResult(collect(), collect())])->all();
        $matchable = $documents->filter(fn (Document $d): bool => $d->organisation_id === $organisationId && self::canMatch($d));

        if ($matchable->isEmpty()) {
            return $results;
        }

        $transactions = XeroTransaction::withoutGlobalScopes()
            ->current()
            ->where('organisation_id', $organisationId)
            ->where(fn (Builder $q) => $q->whereNull('status')->orWhereNotIn('status', ['DELETED', 'VOIDED']))
            ->whereDate('occurred_on', '>=', $matchable->min('document_date')->copy()->subDays(self::NUMBER_DAYS)->toDateString())
            ->whereDate('occurred_on', '<=', $matchable->max('document_date')->copy()->addDays(self::NUMBER_DAYS)->toDateString())
            ->get();

        $names = XeroContact::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->whereIn('xero_contact_id', $transactions->pluck('xero_contact_id')->filter()->unique()->values())
            ->pluck('name', 'xero_contact_id');

        $base = Organisation::query()->whereKey($organisationId)->value('base_currency');

        $dismissed = DocumentMatchDismissal::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->whereIn('document_id', $matchable->pluck('id'))
            ->get()
            ->groupBy('document_id');

        foreach ($matchable as $document) {
            $results[$document->id] = $this->score(
                $document,
                $transactions->whereNotIn('xero_transaction_id', $dismissed->get($document->id)?->pluck('xero_transaction_id') ?? []),
                $names,
                $base,
            );
        }

        return $results;
    }

    /** Credit notes and statements are handled in Xero by hand. */
    public static function canMatch(Document $document): bool
    {
        return $document->document_date !== null && $document->total !== null
            && ! in_array($document->kind, ['credit_note', 'statement'], true);
    }

    /**
     * @param  Collection<int, XeroTransaction>  $transactions
     * @param  Collection<string, string>  $names
     */
    private function score(Document $document, Collection $transactions, Collection $names, ?string $base): MatchResult
    {
        $date = $document->document_date;
        $foreign = $base !== null && $document->currency_code !== null && $document->currency_code !== $base;
        $supplier = $this->supplierKey((string) $document->supplier_name);
        $total = NumberChecks::cents((string) $document->total);

        $likely = collect();
        $others = collect();

        foreach ($transactions as $transaction) {
            $days = (int) round($date->copy()->startOfDay()->diffInDays($transaction->occurred_on->copy()->startOfDay()));
            $inWindow = $days >= -self::DAYS_BEFORE && $days <= self::DAYS_AFTER;
            $sameNumber = $document->invoice_key !== null
                && DocumentFields::key((string) $transaction->reference) === $document->invoice_key;

            if (abs($days) > self::NUMBER_DAYS || (! $inWindow && ! $sameNumber)) {
                continue;
            }

            $score = 0;
            $reasons = [];
            $name = $transaction->xero_contact_id !== null ? $names->get($transaction->xero_contact_id) : null;

            if ($document->currency_code === $transaction->currency_code) {
                $difference = abs(NumberChecks::cents((string) $transaction->total) - $total);

                if ($difference === 0) {
                    $score += 50;
                    $reasons[] = __('Same amount');
                } elseif ($difference <= 5) {
                    $score += 35;
                    $reasons[] = __('Amount within 0.05');
                }
            }

            if ($sameNumber) {
                $score += 30;
                $reasons[] = __('Same number');
            }

            $supplierScore = $this->supplierScore($supplier, $this->supplierKey((string) $name));
            if ($supplierScore > 0) {
                $score += $supplierScore;
                $reasons[] = $supplierScore === 20 ? __('Same supplier') : __('Similar supplier name');
            }

            $dateScore = $this->dateScore($transaction->source_kind, $days);
            if ($dateScore > 0) {
                $score += $dateScore;
                $reasons[] = $days === 0 ? __('Same date') : __('Close date');
            }

            $candidate = new MatchCandidate($transaction, $score, $reasons, $name);

            if ($score >= self::LIKELY_AT) {
                $likely->push($candidate);
            } elseif ($inWindow && ($supplierScore > 0 || $sameNumber
                // A foreign charge paid from a home-currency account differs in amount, so offer what is near.
                || ($foreign && $transaction->currency_code === $base && $days >= 0 && $days <= 5))) {
                $others->push($candidate);
            }
        }

        $likely = $this->ranked($likely);
        $first = $likely->first();
        $second = $likely->get(1);
        $suggested = $first !== null && $first->score >= self::SUGGEST_AT
            && ($second === null || $first->score - $second->score >= self::SUGGEST_LEAD) ? $first : null;

        return new MatchResult($likely, $this->ranked($others), $suggested);
    }

    /**
     * @param  Collection<int, MatchCandidate>  $candidates
     * @return Collection<int, MatchCandidate>
     */
    private function ranked(Collection $candidates): Collection
    {
        return $candidates
            ->sortBy([
                fn (MatchCandidate $a, MatchCandidate $b) => $b->score <=> $a->score,
                fn (MatchCandidate $a, MatchCandidate $b) => $a->transaction->id <=> $b->transaction->id,
            ])
            ->take(self::LIMIT)
            ->values();
    }

    private function dateScore(string $kind, int $days): int
    {
        if ($kind === ExpenseLine::SOURCE_BILL) {
            return $days === 0 ? 15 : (abs($days) <= 7 ? 8 : 0);
        }

        // Card purchases reach the bank on the day or shortly after.
        return $days >= 0 && $days <= 3 ? 15 : ($days >= -3 && $days <= self::DAYS_AFTER ? 8 : 0);
    }

    private function supplierScore(?string $document, ?string $contact): int
    {
        if ($document === null || $contact === null) {
            return 0;
        }

        if ($document === $contact) {
            return 20;
        }

        $shorter = mb_strlen($document) < mb_strlen($contact) ? $document : $contact;
        $longer = $shorter === $document ? $contact : $document;

        return mb_strlen($shorter) >= 4 && str_contains($longer, $shorter) ? 10 : 0;
    }

    /** "Eleven Labs Inc." and "ElevenLabs" are the same supplier. */
    private function supplierKey(string $name): ?string
    {
        return DocumentFields::key((string) preg_replace('/\b(incorporated|inc|limited|ltd|llc|corporation|corp|company|co|ulc|pty)\b\.?/iu', ' ', $name));
    }
}
