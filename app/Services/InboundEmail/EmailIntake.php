<?php

namespace App\Services\InboundEmail;

use App\Models\Document;
use App\Models\InboundEmail;
use App\Models\InboundEmailPart;
use App\Models\Organisation;
use App\Services\Documents\DocumentStore;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\Documents\UnsupportedDocumentException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/** Turns one stored email into documents. Safe to run again after a failure part way through. */
class EmailIntake
{
    /** Inline images below either size are logos and signatures. */
    private const SMALL_IMAGE_BYTES = 50 * 1024;

    private const SMALL_IMAGE_EDGE = 300;

    private const MAX_PARTS = 50;

    /** Longer than the job may run (300s), so the lock cannot lapse while a file is being stored. */
    private const LIMIT_LOCK_SECONDS = 360;

    public function __construct(
        private readonly DocumentStore $store,
        private readonly QueueExtraction $queueExtraction,
        private readonly SenderCheck $senders,
        private readonly TextPdf $textPdf,
    ) {}

    public function process(InboundEmail $email): void
    {
        $organisation = Organisation::find($email->organisation_id);
        $disk = Storage::disk(Document::DISK);
        $raw = $disk->exists($email->raw_path) ? $disk->get($email->raw_path) : null;

        if ($organisation === null || $raw === null) {
            $this->finish($email, InboundEmail::STATUS_FAILED, __('The stored message is missing.'));

            return;
        }

        // Kept as failed, so it can be retried once the organisation is restored.
        if ($organisation->isSuspended()) {
            $this->finish($email, InboundEmail::STATUS_FAILED, __('This organisation is suspended.'));

            return;
        }

        $message = ParsedMessage::parse($raw);
        $from = $message->from();
        $results = $message->firstAuthenticationResults();

        $email->update([
            'header_from' => $this->limit($from),
            'subject' => $this->limit($message->subject()),
            'message_id' => $this->limit($message->messageId()),
            'auth_results' => $results === null ? null : mb_substr(mb_scrub($results), 0, 2000),
        ]);

        // An admin releasing a held message vouches for it.
        $released = $email->released_at !== null;

        if (! $released && ! $this->senders->accepts($organisation, $from, $email->envelope_from, $results)) {
            $this->finish($email, InboundEmail::STATUS_HELD, __('The sender is not allowed, or could not be verified.'));

            return;
        }

        $all = $message->attachments();
        $attachments = array_slice($all, 0, self::MAX_PARTS);
        $hasDocument = false;

        foreach ($attachments as $position => $attachment) {
            $hasDocument = $this->attachment($email, $organisation, $position, $attachment, $released) || $hasDocument;
        }

        // With nothing usable attached, the receipt may be the message itself.
        if (! $hasDocument && ! $this->hasUnsupported($email)) {
            $this->body($email, $organisation, count($attachments), $message, $from, $released);
        }

        $this->queueUnread($email);
        $this->conclude($email, count($all) > self::MAX_PARTS);
    }

    /** Whether the part became (or already was) a document, or is waiting for room under the daily limit. */
    private function attachment(InboundEmail $email, Organisation $organisation, int $position, Attachment $attachment, bool $released): bool
    {
        $part = $this->part($email, $position, $attachment->name, $attachment->mime, $attachment->contents);

        if ($part->exists && $part->outcome !== InboundEmailPart::OVER_LIMIT) {
            return $part->outcome === InboundEmailPart::DOCUMENT;
        }

        if ($attachment->inline && $this->isDecoration($attachment)) {
            $this->save($part, InboundEmailPart::IGNORED, __('Logo or signature image.'));

            return false;
        }

        // Calendar invitations and signature blocks are never receipts.
        if (preg_match('#^(text/calendar|application/(ics|pgp-signature|pkcs7-signature|x-pkcs7-signature))$#', $attachment->mime)) {
            $this->save($part, InboundEmailPart::IGNORED, __('Not a receipt.'));

            return false;
        }

        if (str_starts_with($attachment->contents, '%PDF') && preg_match('#/Encrypt\b#', $attachment->contents)) {
            $this->save($part, InboundEmailPart::UNSUPPORTED, __('The PDF is password protected or encrypted.'));

            return false;
        }

        return $this->document($email, $organisation, $part, $attachment->contents, $attachment->name, $released);
    }

    private function body(InboundEmail $email, Organisation $organisation, int $position, ParsedMessage $message, ?string $from, bool $released): void
    {
        $text = $message->bodyText();

        // Without an amount there is no receipt here, only perhaps a link to one. Links are never fetched.
        if (! preg_match('/(\$|€|£|\bCAD\b|\bUSD\b)\s?\d|\b\d{1,3}([ ,.]?\d{3}){0,4}[.,]\d{2}\b/u', $text)) {
            return;
        }

        // Hashed on the text, not the PDF, so the same message delivered twice is recognised.
        $hashed = $email->message_id === null ? $email->delivery_key."\n".$text : $email->message_id."\n".$text;
        $part = $this->part($email, $position, __('Message text'), 'text/plain', $hashed);

        if ($part->exists && $part->outcome !== InboundEmailPart::OVER_LIMIT) {
            return;
        }

        $earlier = InboundEmailPart::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where('sha256', $part->sha256)
            ->where('outcome', InboundEmailPart::DOCUMENT)
            ->whereNotNull('document_id')
            ->first();

        if ($earlier !== null) {
            $part->document_id = $earlier->document_id;
            $this->save($part, InboundEmailPart::DOCUMENT, __('Already received.'));

            return;
        }

        $subject = (string) $message->subject();
        $name = (trim(mb_substr($subject, 0, 80)) ?: __('Email receipt')).'.pdf';

        $this->document($email, $organisation, $part, $this->textPdf->make((string) $from, $subject, $text), $name, $released);
    }

    private function document(InboundEmail $email, Organisation $organisation, InboundEmailPart $part, string $contents, string $name, bool $released): bool
    {
        try {
            // Counting and storing together, so two workers cannot both take the last place.
            $result = Cache::lock('inbound-email-limit:'.$organisation->id, self::LIMIT_LOCK_SECONDS)->block(30, fn () => ! $released && $this->overDailyLimit($organisation, $contents)
                ? null
                : $this->store->storeEmail($organisation, $contents, $name, $email->id));
        } catch (UnsupportedDocumentException $e) {
            $this->save($part, InboundEmailPart::UNSUPPORTED, $e->getMessage());

            return false;
        }

        if ($result === null) {
            $this->save($part, InboundEmailPart::OVER_LIMIT, __('The daily limit for emailed documents was reached.'));

            return true;
        }

        $part->document_id = $result->document->id;
        $this->save($part, InboundEmailPart::DOCUMENT, $result->duplicate ? __('Already uploaded.') : null);

        if (! $result->duplicate) {
            ($this->queueExtraction)($result->document);
        }

        return true;
    }

    /** Also covers a run that stopped between saving a document and queueing it. */
    private function queueUnread(InboundEmail $email): void
    {
        foreach ($email->parts()->with('document')->get() as $part) {
            if ($part->document?->status === Document::STATUS_RECEIVED) {
                ($this->queueExtraction)($part->document);
            }
        }
    }

    private function overDailyLimit(Organisation $organisation, string $contents): bool
    {
        $documents = Document::withoutGlobalScopes()->where('organisation_id', $organisation->id);

        // A file already held costs nothing to receive again.
        if ((clone $documents)->where('sha256', hash('sha256', $contents))->exists()) {
            return false;
        }

        return $documents->where('source', Document::SOURCE_EMAIL)->where('created_at', '>', now()->subDay())->count()
            >= (int) config('services.inbound_email.daily_limit');
    }

    private function isDecoration(Attachment $attachment): bool
    {
        if (! str_starts_with($attachment->mime, 'image/')) {
            return false;
        }

        if (strlen($attachment->contents) < self::SMALL_IMAGE_BYTES) {
            return true;
        }

        $size = @getimagesizefromstring($attachment->contents);

        return $size !== false && max($size[0], $size[1]) < self::SMALL_IMAGE_EDGE;
    }

    private function part(InboundEmail $email, int $position, string $name, string $mime, string $hashed): InboundEmailPart
    {
        $part = InboundEmailPart::withoutGlobalScopes()->firstOrNew(['inbound_email_id' => $email->id, 'position' => $position]);

        if (! $part->exists) {
            $part->fill([
                'organisation_id' => $email->organisation_id,
                'name' => $this->limit($name) ?? 'attachment',
                'mime' => mb_substr(mb_scrub($mime), 0, 150),
                'size' => strlen($hashed),
                'sha256' => hash('sha256', $hashed),
            ]);
        }

        return $part;
    }

    private function save(InboundEmailPart $part, string $outcome, ?string $reason = null): void
    {
        $part->fill(['outcome' => $outcome, 'reason' => $this->limit($reason)])->save();
    }

    private function hasUnsupported(InboundEmail $email): bool
    {
        return $email->parts()->where('outcome', InboundEmailPart::UNSUPPORTED)->exists();
    }

    private function conclude(InboundEmail $email, bool $truncated): void
    {
        $outcomes = $email->parts()->pluck('outcome');

        [$status, $reason] = match (true) {
            $outcomes->contains(InboundEmailPart::OVER_LIMIT) => [InboundEmail::STATUS_HELD, __('The daily limit for emailed documents was reached.')],
            $truncated => [InboundEmail::STATUS_NEEDS_ATTENTION, __('Only the first :count attachments were read. Upload the others.', ['count' => self::MAX_PARTS])],
            $outcomes->contains(InboundEmailPart::UNSUPPORTED) => [InboundEmail::STATUS_NEEDS_ATTENTION, __('A file in this message could not be accepted.')],
            $outcomes->contains(InboundEmailPart::DOCUMENT) => [InboundEmail::STATUS_PROCESSED, null],
            default => [InboundEmail::STATUS_NEEDS_ATTENTION, __('No receipt was found. If the message only links to one, download it and upload it.')],
        };

        $this->finish($email, $status, $reason);
    }

    private function finish(InboundEmail $email, string $status, ?string $reason): void
    {
        $email->update(['status' => $status, 'reason' => $reason]);
    }

    private function limit(?string $value): ?string
    {
        return $value === null ? null : mb_substr(mb_scrub($value), 0, 191);
    }
}
