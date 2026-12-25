<?php

namespace App\Services\Documents\Extraction;

use Illuminate\Support\Carbon;

/**
 * Arithmetic and plausibility checks, done here rather than trusted to the model. Each warning is
 * something a person should look at before the figures go to Xero.
 */
class NumberChecks
{
    /** Allowed difference in cents, and the wider one where cash rounding is not printed. */
    private const TOLERANCE = 2;

    private const CASH_ROUNDING = 5;

    /** Highest rate each tax can be, as a share of the subtotal. */
    private const MAX_RATES = ['gst' => 0.05, 'hst' => 0.15, 'pst' => 0.10, 'qst' => 0.09975];

    private const AMOUNT_FIELDS = ['subtotal', 'gst', 'hst', 'pst', 'qst', 'tip', 'rounding', 'total'];

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function run(array $data): array
    {
        $warnings = [];
        $cents = [];

        foreach (self::AMOUNT_FIELDS as $field) {
            $cents[$field] = self::cents($data[$field] ?? '');

            if ($cents[$field] === null && trim((string) ($data[$field] ?? '')) !== '') {
                $warnings[] = __(':field is not a readable amount.', ['field' => $field]);
            }
        }

        if (! in_array($data['kind'] ?? '', ['receipt', 'invoice'], true)) {
            $warnings[] = __('This does not look like a receipt or invoice. Handle it by hand.');
        }

        if ((int) ($data['documents_in_file'] ?? 1) > 1) {
            $warnings[] = __('The file holds more than one document. Upload each separately.');
        }

        if (trim((string) ($data['supplier_name'] ?? '')) === '') {
            $warnings[] = __('No supplier name was found.');
        }

        $total = $cents['total'];
        $subtotal = $cents['subtotal'];
        $taxes = array_sum(array_map(fn (string $f) => $cents[$f] ?? 0, array_keys(self::MAX_RATES)));
        $extras = ($cents['tip'] ?? 0) + ($cents['rounding'] ?? 0);

        if ($total === null) {
            $warnings[] = __('No total was found.');
        }

        if ($total !== null && $subtotal !== null) {
            $allowed = $cents['rounding'] === null ? self::CASH_ROUNDING : self::TOLERANCE;

            if (abs($subtotal + $taxes + $extras - $total) > $allowed) {
                $warnings[] = __('Subtotal plus taxes and tip does not equal the total.');
            }
        }

        $this->checkLines($data, $cents, $warnings);

        if ($subtotal !== null && $subtotal > 0) {
            foreach (self::MAX_RATES as $field => $rate) {
                if (($cents[$field] ?? 0) > (int) round($subtotal * $rate) + self::CASH_ROUNDING) {
                    $warnings[] = __(':tax is higher than its rate allows.', ['tax' => strtoupper($field)]);
                }
            }
        }

        if (($cents['gst'] ?? 0) > 0 && ($cents['hst'] ?? 0) > 0) {
            $warnings[] = __('Both GST and HST are shown. Only one normally applies.');
        }

        $this->checkDetails($data, $total, $warnings);

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, ?int>  $cents
     * @param  list<string>  $warnings
     */
    private function checkLines(array $data, array $cents, array &$warnings): void
    {
        $amounts = array_map(fn ($line) => self::cents($line['amount'] ?? ''), array_values($data['lines'] ?? []));

        if ($amounts === [] || in_array(null, $amounts, true)) {
            return;
        }

        $expected = $cents['subtotal'];

        if (($data['amounts_include_tax'] ?? '') === 'yes' && $cents['total'] !== null) {
            $expected = $cents['total'] - ($cents['tip'] ?? 0) - ($cents['rounding'] ?? 0);
        }

        if ($expected !== null && abs(array_sum($amounts) - $expected) > self::TOLERANCE) {
            $warnings[] = __('The line items do not add up to the :target.', [
                'target' => ($data['amounts_include_tax'] ?? '') === 'yes' ? __('total') : __('subtotal'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $warnings
     */
    private function checkDetails(array $data, ?int $total, array &$warnings): void
    {
        $date = self::date((string) ($data['document_date'] ?? ''));

        if ($date === null) {
            $warnings[] = __('No readable document date was found.');
        } elseif ($date->isAfter(now()->addDay())) {
            $warnings[] = __('The date is in the future.');
        } elseif ($date->isBefore(now()->subYear())) {
            $warnings[] = __('The date is more than a year ago.');
        }

        if (! preg_match('/^[A-Z]{3}$/', (string) ($data['currency'] ?? ''))) {
            $warnings[] = __('No currency was found.');
        }

        $gstNumber = preg_replace('/[\s-]+/', '', strtoupper((string) ($data['supplier_tax_number'] ?? '')));

        if ($gstNumber !== '' && ! preg_match('/^\d{9}RT\d{4}$/', $gstNumber)) {
            $warnings[] = __('The GST/HST number is not in the expected form.');
        } elseif ($gstNumber === '' && $total !== null && $total >= 10_000) {
            $warnings[] = __('No GST/HST number on a purchase of $100 or more. It may be needed to claim the tax.');
        }

        $qstNumber = preg_replace('/[\s-]+/', '', strtoupper((string) ($data['supplier_qst_number'] ?? '')));

        // Suppliers list registrations for provinces they did not charge, so this only matters when QST was.
        if (self::cents($data['qst'] ?? '') && $qstNumber !== '' && ! preg_match('/^\d{10}TQ\d{4}$/', $qstNumber)) {
            $warnings[] = __('The QST number is not in the expected form.');
        }
    }

    public static function cents(mixed $value): ?int
    {
        $decimal = self::decimal($value);

        return $decimal === null ? null : (int) round((float) $decimal * 100);
    }

    /** A plain decimal string, or null if the value is not an amount. */
    public static function decimal(mixed $value): ?string
    {
        $value = (string) preg_replace('/[$\s\x{00A0}\x{202F}]+/u', '', (string) $value);

        // "12,50" is a French decimal comma; "1,250" and "1,250.00" use commas for thousands.
        $value = preg_match('/^-?\d+,\d{1,2}$/', $value) ? str_replace(',', '.', $value) : str_replace(',', '', $value);

        return preg_match('/^-?\d{1,11}(\.\d{1,4})?$/', $value) ? $value : null;
    }

    public static function date(string $value): ?Carbon
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $value);
    }
}
