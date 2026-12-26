<?php

namespace App\Services\Documents;

use App\Models\Document;
use App\Models\DocumentExtraction;
use App\Services\Documents\Extraction\NumberChecks;

/** What a person should look at before a document's values are relied on. */
class DocumentWarnings
{
    public function __construct(
        private readonly DocumentFields $fields,
        private readonly NumberChecks $checks,
        private readonly DuplicateFinder $duplicates,
    ) {}

    /**
     * @param  array<string, string>  $form  Cleaned values, saved or still on the form
     * @param  list<array<string, string>>  $lines
     * @return list<string>
     */
    public function for(Document $document, array $form, array $lines): array
    {
        $reading = $this->latestReading($document);

        // Nothing read and nothing typed yet: a list of missing values is only noise.
        if ($reading === null && $document->edited_at === null && $lines === [] && $form['supplier_name'] === '' && $form['total'] === '') {
            return [];
        }

        $warnings = $this->checks->run([
            ...$form,
            'lines' => $lines,
            'documents_in_file' => $reading?->data['documents_in_file'] ?? 1,
        ]);

        $warnings = [...$warnings, ...$this->readingGaps($reading, $form, $lines)];

        foreach ($this->duplicates->find($document, $this->fields->attributes($form)) as $match) {
            $warnings[] = $match['reason'] === DuplicateFinder::SAME_NUMBER
                ? __('Possible duplicate: same supplier and number as :file.', ['file' => $match['document']->original_filename])
                : __('Possible duplicate: same supplier, date and total as :file.', ['file' => $match['document']->original_filename]);
        }

        return $warnings;
    }

    /**
     * Things the reading held that the form cannot: these would otherwise vanish without a trace.
     *
     * @param  array<string, string>  $form
     * @param  list<array<string, string>>  $lines
     * @return list<string>
     */
    private function readingGaps(?DocumentExtraction $reading, array $form, array $lines): array
    {
        $gaps = [];
        $unreadable = fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== '' && NumberChecks::decimal($value) === null;

        foreach (DocumentFields::AMOUNTS as $key) {
            $value = $reading?->data[$key] ?? '';

            if ($form[$key] === '' && $unreadable($value)) {
                $gaps[] = __(':field could not be read from the document (it shows “:value”).', ['field' => $key, 'value' => mb_substr((string) $value, 0, 40)]);
            }
        }

        $due = $reading?->data['due_date'] ?? '';
        if ($form['due_date'] === '' && is_string($due) && $due !== '' && NumberChecks::date($due) === null) {
            $gaps[] = __('The due date could not be read from the document.');
        }

        $read = array_values($reading?->data['lines'] ?? []);

        foreach (array_slice($read, 0, DocumentFields::MAX_LINES) as $index => $line) {
            foreach (array_keys(DocumentFields::LINE_AMOUNTS) as $key) {
                if (($lines[$index][$key] ?? null) === '' && $unreadable($line[$key] ?? '')) {
                    $gaps[] = __('Some line amounts could not be read from the document.');
                    break 2;
                }
            }
        }

        if (count($read) > DocumentFields::MAX_LINES) {
            $gaps[] = __('The document has :count lines but only the first :max are kept. Check the rest against the original.', [
                'count' => count($read), 'max' => DocumentFields::MAX_LINES,
            ]);
        }

        return $gaps;
    }

    /** The last successful reading, which stays available while a newer attempt runs or fails. */
    public function latestReading(Document $document): ?DocumentExtraction
    {
        return DocumentExtraction::withoutGlobalScopes()
            ->where('organisation_id', $document->organisation_id)
            ->where('document_id', $document->id)
            ->whereNotNull('data')
            ->latest('id')
            ->first();
    }
}
