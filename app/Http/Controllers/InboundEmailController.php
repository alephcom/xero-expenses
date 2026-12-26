<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessInboundEmailJob;
use App\Models\Document;
use App\Models\InboundAddress;
use App\Models\InboundEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Receives raw messages from the Cloudflare Email Worker. Answers 2xx only once a message is stored,
 * because the Worker then forgets it.
 */
class InboundEmailController extends Controller
{
    public const MAX_BYTES = 26 * 1024 * 1024;

    private const MAX_AGE_SECONDS = 300;

    public function __invoke(Request $request): JsonResponse
    {
        $secrets = array_values(array_filter((array) config('services.inbound_email.secrets')));
        abort_if($secrets === [] || ! config('services.inbound_email.domain'), 404);

        abort_if((int) $request->header('Content-Length') > self::MAX_BYTES, 413);
        $raw = $request->getContent();
        abort_if(strlen($raw) > self::MAX_BYTES, 413);

        $timestamp = (string) $request->header('X-Inbound-Timestamp');
        $key = (string) $request->header('X-Inbound-Key');
        $from = (string) $request->header('X-Inbound-From');
        $to = (string) $request->header('X-Inbound-To');
        $signature = (string) $request->header('X-Inbound-Signature');

        $signed = implode("\n", [$timestamp, $key, $from, $to, hash('sha256', $raw)]);
        $valid = false;

        foreach ($secrets as $secret) {
            $valid = hash_equals(hash_hmac('sha256', $signed, $secret), $signature) || $valid;
        }

        abort_unless($valid, 401);
        abort_unless(ctype_digit($timestamp) && abs(now()->getTimestamp() - (int) $timestamp) <= self::MAX_AGE_SECONDS, 401);
        abort_if($raw === '' || $key === '' || strlen($key) > 191, 422);

        if (($existing = $this->findDelivery($key)) !== null) {
            return $this->alreadyReceived($existing);
        }

        $organisationId = $this->organisationFor($to);
        $disk = Storage::disk(Document::DISK);
        // Mail for an unknown address is only listed, so strangers cannot fill the disk.
        $path = $organisationId === null ? '' : 'inbound/'.Str::ulid().'.eml';

        if ($path !== '' && ! $disk->put($path, $raw)) {
            throw new RuntimeException('Could not store an inbound message.');
        }

        try {
            // Together, so the database queue never holds a message without its job.
            DB::transaction(function () use ($organisationId, $key, $to, $from, $path, $raw): void {
                $email = InboundEmail::create([
                    'organisation_id' => $organisationId,
                    'delivery_key' => $key,
                    'recipient' => mb_substr(mb_scrub($to), 0, 191),
                    'envelope_from' => $from === '' ? null : mb_substr(mb_scrub($from), 0, 191),
                    'status' => $organisationId === null ? InboundEmail::STATUS_DISCARDED : InboundEmail::STATUS_RECEIVED,
                    'reason' => $organisationId === null ? 'Unknown or disabled address.' : null,
                    'raw_path' => $path,
                    'size' => strlen($raw),
                ]);

                if ($organisationId !== null) {
                    ProcessInboundEmailJob::dispatch($email->id);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same delivery arrived twice at once.
            if ($path !== '') {
                $disk->delete($path);
            }

            return $this->alreadyReceived($this->findDelivery($key) ?? throw $e);
        } catch (Throwable $e) {
            // Keep the file if the row was saved: a retry will queue it.
            if ($path !== '' && ! InboundEmail::withoutGlobalScopes()->where('raw_path', $path)->exists()) {
                $disk->delete($path);
            }

            throw $e;
        }

        return response()->json(['status' => 'stored']);
    }

    private function findDelivery(string $key): ?InboundEmail
    {
        return InboundEmail::withoutGlobalScopes()->where('delivery_key', $key)->first();
    }

    /**
     * The first attempt may have stored the message and then failed to queue it, so a waiting
     * message is queued again. The job ignores anything already dealt with.
     */
    private function alreadyReceived(InboundEmail $email): JsonResponse
    {
        if ($email->status === InboundEmail::STATUS_RECEIVED) {
            ProcessInboundEmailJob::dispatch($email->id);
        }

        return response()->json(['status' => 'already_received']);
    }

    private function organisationFor(string $recipient): ?int
    {
        [$token, $domain] = array_pad(explode('@', mb_strtolower($recipient), 2), 2, '');

        if ($domain !== mb_strtolower((string) config('services.inbound_email.domain'))) {
            return null;
        }

        return InboundAddress::withoutGlobalScopes()
            ->where('token', $token)
            ->whereNull('disabled_at')
            ->value('organisation_id');
    }
}
