<?php

namespace App\Console\Commands;

use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Extraction\ExtractionException;
use App\Services\Documents\Extraction\ExtractionSchema;
use App\Services\Documents\Extraction\FilePreparer;
use App\Services\Documents\Extraction\NumberChecks;
use finfo;
use Illuminate\Console\Command;

/**
 * Tries extraction on local sample files without storing anything. Put the right answers for
 * receipt.jpg in receipt.expected.json to have them scored.
 */
class EvaluateExtractionCommand extends Command
{
    protected $signature = 'documents:evaluate
        {path : A receipt file, or a folder of them}
        {--model=* : Model ID; repeat to compare. Defaults to the configured model}
        {--force : Do not ask before sending}';

    protected $description = 'Read sample receipts with Claude and score them against expected values';

    public function handle(DocumentExtractor $extractor, FilePreparer $preparer, NumberChecks $checks): int
    {
        $path = (string) $this->argument('path');
        $files = is_dir($path) ? glob(rtrim($path, '/').'/*') : (is_file($path) ? [$path] : []);
        $files = array_values(array_filter($files ?: [], fn (string $f) => is_file($f) && ! str_ends_with($f, '.json')));

        if ($files === []) {
            $this->error('No files found.');

            return self::FAILURE;
        }

        $models = $this->option('model') ?: [(string) config('services.anthropic.model')];
        $calls = count($files) * count($models);

        if (! $this->option('force') && ! $this->confirm("This sends {$calls} paid request(s) to the Claude API. Continue?")) {
            return self::FAILURE;
        }

        foreach ($models as $model) {
            $this->newLine();
            $this->info($model);
            $right = $wrong = [];
            $cost = 0.0;
            $failures = 0;

            foreach ($files as $file) {
                $contents = (string) file_get_contents($file);

                try {
                    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
                    $result = $extractor->extract($preparer->prepare($contents, $mime), $model);
                } catch (ExtractionException $e) {
                    $failures++;
                    $this->line('  '.basename($file).': '.$e->getMessage());

                    continue;
                }

                $cost += (float) $result->costUsd();
                $expectedFile = preg_replace('/\.[^.\/]+$/', '', $file).'.expected.json';
                $expected = is_file($expectedFile) ? json_decode((string) file_get_contents($expectedFile), true) : null;

                if (! is_array($expected)) {
                    $this->line('  '.basename($file).': '.json_encode($result->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                } else {
                    $missed = [];

                    foreach ($expected as $field => $value) {
                        if ($this->matches($field, $value, $result->data[$field] ?? '')) {
                            $right[$field] = ($right[$field] ?? 0) + 1;
                        } else {
                            $wrong[$field] = ($wrong[$field] ?? 0) + 1;
                            $missed[] = $field.' (got '.json_encode($result->data[$field] ?? '', JSON_UNESCAPED_UNICODE).')';
                        }
                    }

                    $this->line('  '.basename($file).': '.($missed === [] ? 'all correct' : 'wrong '.implode(', ', $missed)));
                }

                foreach ($checks->run($result->data) as $warning) {
                    $this->line('    check: '.$warning);
                }
            }

            $rows = [];
            foreach (array_unique([...array_keys($right), ...array_keys($wrong)]) as $field) {
                $rows[] = [$field, ($right[$field] ?? 0).'/'.(($right[$field] ?? 0) + ($wrong[$field] ?? 0))];
            }

            if ($rows !== []) {
                $this->table(['Field', 'Correct'], $rows);
            }

            $this->line(sprintf('  Failed: %d. Estimated cost: US$%.4f', $failures, $cost));
        }

        return self::SUCCESS;
    }

    private function matches(string $field, mixed $expected, mixed $actual): bool
    {
        if (in_array($field, ['subtotal', 'gst', 'hst', 'pst', 'qst', 'tip', 'rounding', 'total'], true)) {
            return NumberChecks::cents($expected) === NumberChecks::cents($actual);
        }

        if (! is_scalar($actual) || ! is_scalar($expected)) {
            return false;
        }

        $normalise = fn (mixed $v) => mb_strtolower((string) preg_replace('/[\s\-.,#]+/u', '', (string) $v));

        return array_key_exists($field, ExtractionSchema::FIELDS) || in_array($field, ['kind', 'amounts_include_tax', 'documents_in_file'], true)
            ? $normalise($expected) === $normalise($actual)
            : false;
    }
}
