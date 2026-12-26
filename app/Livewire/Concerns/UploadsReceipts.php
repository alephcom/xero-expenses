<?php

namespace App\Livewire\Concerns;

use App\Services\Documents\DocumentStore;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\Documents\UnsupportedDocumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/** Receipt upload for the workspace pages. The component has an $organisation and has set its context. */
trait UploadsReceipts
{
    use WithFileUploads;

    public const MAX_FILES = 10;

    /** @var array<int, TemporaryUploadedFile> */
    public array $files = [];

    /**
     * One entry per file in the last upload, so nothing disappears without an explanation.
     *
     * @var list<array{name: string, outcome: string, message: string, id: ?string}>
     */
    public array $results = [];

    public function save(DocumentStore $store): void
    {
        $this->authorize('manageDocuments', $this->organisation);
        $this->results = [];

        $this->validate(
            [
                'files' => ['required', 'array', 'max:'.self::MAX_FILES],
                'files.*' => ['file', 'max:'.DocumentStore::MAX_KILOBYTES],
            ],
            [
                'files.required' => __('Choose at least one file.'),
                'files.max' => __('Upload at most :max files at a time.'),
                'files.*.max' => __('Each file must be 25 MB or smaller.'),
            ],
        );

        foreach ($this->files as $file) {
            $name = $file->getClientOriginalName();

            try {
                $result = $store->storeUpload($this->organisation, $file, auth()->user());

                if (! $result->duplicate) {
                    app(QueueExtraction::class)($result->document);
                }
                $this->results[] = [
                    'name' => $name,
                    'outcome' => $result->duplicate ? 'duplicate' : 'stored',
                    'message' => $result->duplicate ? __('Already uploaded.') : __('Uploaded.'),
                    'id' => $result->document->public_id,
                ];
            } catch (UnsupportedDocumentException $e) {
                $this->results[] = ['name' => $name, 'outcome' => 'failed', 'message' => $e->getMessage(), 'id' => null];
            } catch (Throwable $e) {
                report($e);
                $this->results[] = ['name' => $name, 'outcome' => 'failed', 'message' => __('Could not be saved. Please try again.'), 'id' => null];
            }
        }

        $this->reset('files');
        $this->uploaded();
    }

    /** Hook for the component once files have been stored. */
    protected function uploaded(): void {}
}
