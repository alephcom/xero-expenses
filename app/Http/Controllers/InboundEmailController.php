<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessInboundEmailJob;
use App\Models\Document;
use App\Models\InboundAddress;
use App\Models\InboundEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        if (InboundEmail::withoutGlobalScopes()->where('delivery_key', $key)->exists()) {
            return response()->json(['status' => 'already_received']);
        }

        $organisationId = $this->organisationFor($to);
        $path = 'inbound/'.Str::ulid().'.eml';
        $disk = Storage::disk(Document::DISK);

        if (! $disk->put($path, $raw)) {
            throw new RuntimeException('Could not store an inbound message.');
        }

        try {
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
        } catch (Throwable $e) {
            $disk->delete($path);

            // The same delivery arrived twice at once.
            if ($e instanceof UniqueConstraintViolationException) {
                return response()->json(['status' => 'already_received']);
            }

            throw $e;
        }

        if ($organisationId !== null) {
            ProcessInboundEmailJob::dispatch($email->id);
        }

        return response()->json(['status' => 'stored']);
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
