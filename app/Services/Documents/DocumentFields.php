<?php

namespace App\Services\Documents;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Services\Documents\Extraction\ExtractionSchema;
use App\Services\Documents\Extraction\NumberChecks;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Converts between what was read, what is on the review form and what is stored. The form uses the
 * same keys as the extraction schema, so the same number checks run on both.
 */
class DocumentFields
{
    public const TEXT = ['kind', 'supplier_name', 'supplier_tax_number', 'supplier_qst_number', 'invoice_number', 'amounts_include_tax'];

    public const DATES = ['document_date', 'due_date'];

    public const AMOUNTS = ['subtotal', 'gst', 'hst', 'pst', 'qst', 'tip', 'rounding', 'total'];

    public const LINE_AMOUNTS = ['quantity' => 'quantity', 'unit_amount' => 'unit_amount', 'amount' => 'line_amount'];

    public const MAX_LINES = 200;

    /**
     * Reduce untrusted values (from the model or the browser) to the known keys, as trimmed strings.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public function cleanForm(array $data): array
    {
        $form = [];

        foreach ([...self::TEXT, ...self::DATES, 'currency', ...self::AMOUNTS] as $key) {
            $form[$key] = $this->text($data[$key] ?? '', 255);
        }

        $form['currency'] = strtoupper($form['currency']);

        if (! in_array($form['kind'], ExtractionSchema::KINDS, true)) {
            $form['kind'] = 'other';
        }

        if (! in_array($form['amounts_include_tax'], ['yes', 'no'], true)) {
            $form['amounts_include_tax'] = 'unknown';
        }

        return $form;
    }

    /**
     * Validation that refuses values which would be silently dropped when stored.
     *
     * @return array<string, list<mixed>>
     */
    public function valueRules(string $prefix = ''): array
    {
        $rules = [$prefix.'currency' => ['nullable', 'regex:/^[A-Z]{3}$/']];

        foreach (self::AMOUNTS as $key) {
            $rules[$prefix.$key] = ['nullable', fn (string $attribute, mixed $value, Closure $fail) => NumberChecks::decimal($value) === null
                ? $fail(__('Enter a number such as 1234.50.'))
                : null];
        }
        foreach (self::DATES as $key) {
            $rules[$prefix.$key] = ['nullable', fn (string $attribute, mixed $value, Closure $fail) => NumberChecks::date((string) $value) === null
                ? $fail(__('Enter a valid date.'))
                : null];
        }

        return $rules;
    }

    /**
     * @return list<array{description: string, quantity: string, unit_amount: string, amount: string}>
     */
    public function cleanLines(mixed $lines): array
    {
        $clean = [];

        foreach (array_slice(is_array($lines) ? array_values($lines) : [], 0, self::MAX_LINES) as $line) {
            $line = is_array($line) ? $line : [];
            $clean[] = [
                'description' => $this->text($line['description'] ?? '', 1000),
                'quantity' => $this->text($line['quantity'] ?? '', 30),
                'unit_amount' => $this->text($line['unit_amount'] ?? '', 30),
                'amount' => $this->text($line['amount'] ?? '', 30),
            ];
        }

        return $clean;
    }

    /** @return array<string, string> */
    public function formFrom(Document $document): array
    {
        $data = [];

        foreach (self::TEXT as $key) {
            $data[$key] = $document->{$key} ?? '';
        }
        foreach (self::DATES as $key) {
            $data[$key] = $document->{$key}?->format('Y-m-d') ?? '';
        }
        foreach (self::AMOUNTS as $key) {
            $data[$key] = self::display($document->{$key});
        }
        $data['currency'] = $document->currency_code ?? '';

        return $this->cleanForm($data);
    }

    /** @return list<array{description: string, quantity: string, unit_amount: string, amount: string}> */
    public function linesFrom(Document $document): array
    {
        return DocumentLine::withoutGlobalScopes()
            ->where('organisation_id', $document->organisation_id)
            ->where('document_id', $document->id)
            ->orderBy('position')
            ->get()
            ->map(fn (DocumentLine $line) => [
                'description' => (string) $line->description,
                'quantity' => self::display($line->quantity, 0),
                'unit_amount' => self::display($line->unit_amount),
                'amount' => self::display($line->line_amount),
            ])
            ->all();
    }

    /**
     * Column values for a cleaned form. Anything unreadable is stored as empty.
     *
     * @param  array<string, string>  $form
     * @return array<string, ?string>
     */
    public function attributes(array $form): array
    {
        $attributes = [];

        foreach (self::TEXT as $key) {
            $attributes[$key] = $form[$key] === '' ? null : $form[$key];
        }
        foreach (self::DATES as $key) {
            $attributes[$key] = NumberChecks::date($form[$key])?->format('Y-m-d');
        }
        foreach (self::AMOUNTS as $key) {
            $attributes[$key] = NumberChecks::decimal($form[$key]);
        }
        $attributes['currency_code'] = preg_match('/^[A-Z]{3}$/', $form['currency']) ? $form['currency'] : null;
        $attributes['supplier_key'] = self::key($form['supplier_name']);
        $attributes['invoice_key'] = self::key($form['invoice_number']);

        return $attributes;
    }

    /** @param  list<array{description: string, quantity: string, unit_amount: string, amount: string}>  $lines */
    public function replaceLines(Document $document, array $lines): void
    {
        DocumentLine::withoutGlobalScopes()
            ->where('organisation_id', $document->organisation_id)
            ->where('document_id', $document->id)
            ->delete();

        foreach ($lines as $position => $line) {
            $amounts = [];
            foreach (self::LINE_AMOUNTS as $key => $column) {
                $amounts[$column] = NumberChecks::decimal($line[$key]);
            }

            DocumentLine::create([
                'organisation_id' => $document->organisation_id,
                'document_id' => $document->id,
                'position' => $position,
                'description' => $line['description'] === '' ? null : $line['description'],
                ...$amounts,
            ]);
        }
    }

    /**
     * Fill a document from a reading, unless a person has edited it.
     *
     * @param  array<string, mixed>  $data
     */
    public function applyReading(Document $document, array $data, bool $overwriteEdits = false): void
    {
        DB::transaction(function () use ($document, $data, $overwriteEdits): void {
            $fresh = Document::withoutGlobalScopes()->lockForUpdate()->find($document->id);

            if ($fresh === null || ($fresh->edited_at !== null && ! $overwriteEdits)) {
                return;
            }

            $fresh->update([
                ...$this->attributes($this->cleanForm($data)),
                'revision' => $fresh->revision + 1,
                'edited_at' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ]);
            $this->replaceLines($fresh, $this->cleanLines($data['lines'] ?? []));
        });

        $document->refresh();
    }

    /** At least two decimals (unless none are wanted), keeping any further significant ones. */
    public static function display(mixed $value, int $minimumDecimals = 2): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        [$whole, $fraction] = explode('.', number_format((float) $value, 4, '.', ''));
        $fraction = str_pad(rtrim($fraction, '0'), $minimumDecimals, '0');

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    /** Lower case letters and digits only, so spacing and punctuation do not hide a duplicate. */
    public static function key(string $value): ?string
    {
        $key = mb_substr(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value)), 0, 255);

        return $key === '' ? null : $key;
    }

    private function text(mixed $value, int $limit): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value), 0, $limit) : '';
    }
}
