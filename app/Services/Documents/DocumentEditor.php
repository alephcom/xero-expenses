<?php

namespace App\Services\Documents;

use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Saves what a person typed. The caller must already have authorised them and validated the values. */
class DocumentEditor
{
    public function __construct(private readonly DocumentFields $fields) {}

    /**
     * @param  array<string, string>  $form
     * @param  list<array{description: string, quantity: string, unit_amount: string, amount: string}>  $lines
     * @param  int  $revision  The revision the form was loaded from
     * @param  list<string>|null  $acceptedWarnings  Not null to mark the document ready
     *
     * @throws StaleDocumentException
     */
    public function save(Document $document, array $form, array $lines, int $revision, User $user, ?array $acceptedWarnings = null): void
    {
        DB::transaction(function () use ($document, $form, $lines, $revision, $user, $acceptedWarnings): void {
            $fresh = Document::withoutGlobalScopes()->lockForUpdate()->findOrFail($document->id);

            if ($fresh->revision !== $revision || in_array($fresh->status, Document::PENDING_STATUSES, true)) {
                throw new StaleDocumentException;
            }

            $before = $this->fields->formFrom($fresh);
            $beforeLines = $this->fields->linesFrom($fresh);

            $fresh->fill($this->fields->attributes($form));
            $this->fields->replaceLines($fresh, $lines);

            $after = $this->fields->formFrom($fresh);
            $changes = [];
            foreach ($after as $key => $value) {
                if ($value !== $before[$key]) {
                    $changes[$key] = [$before[$key], $value];
                }
            }
            $linesChanged = $this->fields->linesFrom($fresh) !== $beforeLines;
            if ($linesChanged) {
                $changes['lines'] = [$beforeLines, $this->fields->linesFrom($fresh)];
            }

            if ($changes !== []) {
                $fresh->edited_at = now();
                $fresh->revision++;
                $this->record($fresh, DocumentEvent::EDITED, $user, ['changes' => $changes]);

                // A change after review needs reviewing again.
                if ($fresh->status === Document::STATUS_READY) {
                    $fresh->status = Document::STATUS_NEEDS_REVIEW;
                    $fresh->reviewed_by = $fresh->reviewed_at = null;
                }
            }

            if ($acceptedWarnings !== null) {
                $fresh->status = Document::STATUS_READY;
                $fresh->reviewed_by = $user->id;
                $fresh->reviewed_at = now();
                $fresh->failure_message = null;
                $this->record($fresh, DocumentEvent::MARKED_READY, $user, ['accepted_warnings' => $acceptedWarnings]);
            }

            $fresh->save();
        });

        $document->refresh();
    }

    /**
     * Replace a person's edits with a reading they asked for, all or nothing.
     *
     * @param  array<string, mixed>  $data
     * @param  int  $revision  The revision the page was showing
     *
     * @throws StaleDocumentException
     */
    public function restoreReading(Document $document, array $data, int $revision, User $user): void
    {
        DB::transaction(function () use ($document, $data, $revision, $user): void {
            // Holding the row also stops a new read being queued until this is done.
            $fresh = Document::withoutGlobalScopes()->lockForUpdate()->findOrFail($document->id);

            if ($fresh->revision !== $revision || in_array($fresh->status, Document::PENDING_STATUSES, true)) {
                throw new StaleDocumentException;
            }

            $this->fields->applyReading($fresh, $data, overwriteEdits: true);
            $fresh->update(['status' => Document::STATUS_NEEDS_REVIEW, 'failure_message' => null]);
            $this->record($fresh, DocumentEvent::READING_RESTORED, $user);
        });

        $document->refresh();
    }

    /** @param  array<string, mixed>|null  $meta */
    private function record(Document $document, string $event, User $user, ?array $meta = null): void
    {
        DocumentEvent::create([
            'organisation_id' => $document->organisation_id,
            'document_id' => $document->id,
            'user_id' => $user->id,
            'event' => $event,
            'meta' => $meta,
        ]);
    }
}
