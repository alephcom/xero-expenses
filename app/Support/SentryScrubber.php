<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Sentry\Event;
use Sentry\EventHint;

/** Removes customer data and secrets from an error before it leaves the app. */
final class SentryScrubber
{
    private const SAFE_HEADERS = ['accept', 'content-length', 'content-type', 'host', 'user-agent'];

    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        unset($request['data'], $request['cookies'], $request['query_string']);

        if (isset($request['url'])) {
            // Invitation links carry their secret in the path.
            $request['url'] = preg_replace(['/[?#].*$/', '#/invite/[^/]+#'], ['', '/invite/[removed]'], $request['url']);
        }

        // Referer can carry an invitation link, and the inbound email headers carry addresses.
        $request['headers'] = array_filter(
            $request['headers'] ?? [],
            fn (string $name): bool => in_array(strtolower($name), self::SAFE_HEADERS, true),
            ARRAY_FILTER_USE_KEY,
        );
        if ($request['headers'] === []) {
            unset($request['headers']);
        }
        $event->setRequest($request);

        // These messages quote query values or an API's response body. Wrappers such as a view
        // error copy the message, so look through the whole chain.
        $safe = null;
        for ($exception = $hint?->exception; $exception !== null && $safe === null; $exception = $exception->getPrevious()) {
            $safe = match (true) {
                $exception instanceof QueryException => 'Database error '.$exception->getCode().': '.$exception->getSql(),
                $exception instanceof RequestException => 'HTTP '.$exception->response->status().' from a remote API',
                default => null,
            };
        }

        if ($safe !== null) {
            foreach ($event->getExceptions() as $bag) {
                $bag->setValue($safe);
            }
        }

        return $event;
    }
}
