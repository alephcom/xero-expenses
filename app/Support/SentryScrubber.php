<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Sentry\Event;
use Sentry\EventHint;

/** Removes customer data and secrets from an error before it leaves the app. */
final class SentryScrubber
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        unset($request['data'], $request['cookies'], $request['query_string']);

        if (isset($request['url'])) {
            // Invitation links carry their secret in the path.
            $request['url'] = preg_replace(['/[?#].*$/', '#/invite/[^/]+#'], ['', '/invite/[removed]'], $request['url']);
        }

        unset($request['headers']['Referer'], $request['headers']['referer']);
        $event->setRequest($request);

        // These messages quote query values or an API's response body.
        $exception = $hint?->exception;
        $safe = match (true) {
            $exception instanceof QueryException => 'Database error '.$exception->getCode().': '.$exception->getSql(),
            $exception instanceof RequestException => 'HTTP '.$exception->response->status().' from a remote API',
            default => null,
        };

        if ($safe !== null) {
            foreach ($event->getExceptions() as $bag) {
                $bag->setValue($safe);
            }
        }

        return $event;
    }
}
