<?php

namespace App\Services\Documents;

use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\Organisation;
use App\Models\User;
use finfo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class DocumentStore
{
    public const MAX_KILOBYTES = 25600;

    /** @var array<string, string> Detected content type => stored extension. */
    private const TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
    ];

    /**
     * Store an uploaded file once per organisation. The caller must already have authorised the user.
     *
     * @throws UnsupportedDocumentException
     */
    public function storeUpload(Organisation $organisation, UploadedFile $file, User $user): DocumentStoreResult
    {
        return $this->store($organisation, (string) $file->get(), $file->getClientOriginalName(), $user, null);
    }

    /**
     * Store a file received by email, once per organisation. The caller must already have checked the sender.
     *
     * @throws UnsupportedDocumentException
     */
    public function storeEmail(Organisation $organisation, string $contents, string $filename, int $inboundEmailId): DocumentStoreResult
    {
        return $this->store($organisation, $contents, $filename, null, $inboundEmailId);
    }

    private function store(Organisation $organisation, string $contents, string $filename, ?User $user, ?int $inboundEmailId): DocumentStoreResult
    {
        $size = strlen($contents);

        if ($size === 0) {
            throw new UnsupportedDocumentException(__('The file is empty.'));
        }

        if ($size > self::MAX_KILOBYTES * 1024) {
            throw new UnsupportedDocumentException(__('The file is larger than 25 MB.'));
        }

        // Judge by content: the file name and the browser's content type are not trustworthy.
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        if (! isset(self::TYPES[$mime])) {
            throw new UnsupportedDocumentException(__('Only PDF, JPEG, PNG, GIF, WebP and HEIC files are supported.'));
        }

        $sha256 = hash('sha256', $contents);

        if ($existing = $this->findByHash($organisation, $sha256)) {
            return $this->duplicateOf($existing, $contents, $filename, $user);
        }

        $publicId = (string) Str::ulid();
        $path = $organisation->id.'/'.$publicId.'/original.'.self::TYPES[$mime];
        $disk = Storage::disk(Document::DISK);

        // File first, so a row never points at a file that was not written.
        $disk->put($path, $contents);

        try {
            $document = DB::transaction(function () use ($organisation, $publicId, $filename, $mime, $size, $sha256, $path, $user, $inboundEmailId): Document {
                $document = Document::create([
                    'organisation_id' => $organisation->id,
                    'public_id' => $publicId,
                    'source' => $inboundEmailId === null ? Document::SOURCE_UPLOAD : Document::SOURCE_EMAIL,
                    'inbound_email_id' => $inboundEmailId,
                    'status' => Document::STATUS_RECEIVED,
                    'original_filename' => $this->cleanFilename($filename),
                    'mime' => $mime,
                    'size' => $size,
                    'sha256' => $sha256,
                    'storage_path' => $path,
                    'uploaded_by' => $user?->id,
                ]);

                $this->record($document, $user === null ? DocumentEvent::EMAILED : DocumentEvent::UPLOADED, $user);

                return $document;
            });
        } catch (Throwable $e) {
            $disk->deleteDirectory(dirname($path));

            // Someone else uploaded the same file between the check and the insert.
            if ($e instanceof UniqueConstraintViolationException && ($existing = $this->findByHash($organisation, $sha256))) {
                return $this->duplicateOf($existing, $contents, $filename, $user);
            }

            throw $e;
        }

        return new DocumentStoreResult($document, duplicate: false);
    }

    private function findByHash(Organisation $organisation, string $sha256): ?Document
    {
        return Document::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where('sha256', $sha256)
            ->first();
    }

    private function duplicateOf(Document $existing, string $contents, string $filename, ?User $user): DocumentStoreResult
    {
        $disk = Storage::disk(Document::DISK);

        // Re-uploading repairs a stored file that has gone missing (for example after a partial restore).
        if (! $disk->exists($existing->storage_path)) {
            $disk->put($existing->storage_path, $contents);
            $this->record($existing, DocumentEvent::FILE_RESTORED, $user);
        }

        $this->record($existing, $user === null ? DocumentEvent::DUPLICATE_EMAIL : DocumentEvent::DUPLICATE_UPLOAD, $user, [
            'filename' => $this->cleanFilename($filename),
        ]);

        return new DocumentStoreResult($existing, duplicate: true);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function record(Document $document, string $event, ?User $user, ?array $meta = null): void
    {
        DocumentEvent::create([
            'organisation_id' => $document->organisation_id,
            'document_id' => $document->id,
            'user_id' => $user?->id,
            'event' => $event,
            'meta' => $meta,
        ]);
    }

    private function cleanFilename(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', mb_scrub($name)));

        return $name === '' ? 'document' : mb_substr($name, -200);
    }
}
