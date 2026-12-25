<?php

namespace CBFoundry\Monitoring;

use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PDOException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;
use Throwable;

/**
 * Removes personal data from an error report before it leaves the app. An allow-list where the report
 * has a shape (request, user, context), a replacement where the message is known to carry values
 * (database and HTTP client errors), and masking for every other message.
 *
 * Masking cannot recognise a person's name in free text, so do not put customer details in exception messages.
 */
final class ScrubSentryEvent
{
    /** The only context the SDK adds that describes the machine and not the user. */
    private const KEPT_CONTEXTS = ['os', 'runtime'];

    private const REPEATED = '[message withheld: it repeats a database or HTTP client error]';

    private const WITHHELD = '[message withheld]';

    /** Path segments this long are tokens, not names. */
    private const TOKEN_LENGTH = 20;

    public static function beforeSend(Event $event, ?EventHint $hint): ?Event
    {
        try {
            self::scrubExceptions($event, $hint?->exception);
            self::scrubMessage($event);
            self::scrubSurroundings($event);

            return $event;
        } catch (Throwable) {
            // Better no report than one that was not cleaned.
            return null;
        }
    }

    private static function scrubExceptions(Event $event, ?Throwable $exception): void
    {
        $replacements = [];
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $safe = self::safeMessage($e);
            if ($safe !== null && $e->getMessage() !== '') {
                $replacements[$e->getMessage()] = $safe;
            }
        }

        foreach ($event->getExceptions() as $bag) {
            $bag->setValue(self::cleanExceptionMessage($bag->getValue(), $replacements));

            foreach ($bag->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }
    }

    /** What to send for an exception whose message is known to carry values, or null for any other. */
    private static function safeMessage(Throwable $e): ?string
    {
        return match (true) {
            $e instanceof QueryException => self::sqlState($e).' (SQL: '.self::mask($e->getSql()).')',
            $e instanceof PDOException => self::sqlState($e),
            $e instanceof RequestException => "HTTP client error: status {$e->response->status()}",
            $e instanceof GuzzleRequestException => 'HTTP client error: status '.($e->getResponse()?->getStatusCode() ?? 'none'),
            $e instanceof ConnectionException, $e instanceof TransferException => 'HTTP client error: no connection',
            default => null,
        };
    }

    private static function sqlState(PDOException $e): string
    {
        return 'SQLSTATE['.($e->errorInfo[0] ?? $e->getCode()).']';
    }

    /** @param array<string, string> $replacements the original message => what to send instead */
    private static function cleanExceptionMessage(string $message, array $replacements): string
    {
        if (! config('monitoring.send_messages', true)) {
            return self::WITHHELD;
        }

        return $replacements[$message] ?? match (true) {
            // A wrapper, such as Blade's ViewException, copies the original into its own message.
            Str::contains($message, array_keys($replacements)) => self::REPEATED,
            default => self::mask($message),
        };
    }

    private static function scrubMessage(Event $event): void
    {
        $message = $event->getMessageFormatted() ?? $event->getMessage();

        if ($message !== null) {
            $event->setMessage(config('monitoring.send_messages', true) ? self::mask($message) : self::WITHHELD);
        }
    }

    private static function scrubSurroundings(Event $event): void
    {
        $request = $event->getRequest();
        if ($request !== []) {
            $event->setRequest([
                'method' => $request['method'] ?? null,
                'url' => self::cleanUrl((string) ($request['url'] ?? '')),
            ]);
        }

        // The package reports no user without send_default_pii, so take the ID from the guard. hasUser() never queries.
        $id = $event->getUser()?->getId() ?? (Auth::hasUser() ? Auth::id() : null);
        $event->setUser($id === null ? null : UserDataBag::createFromUserIdentifier($id));

        $event->setExtra([]);
        foreach (array_keys($event->getContexts()) as $name) {
            if (! in_array($name, self::KEPT_CONTEXTS, true)) {
                // setContext() ignores an empty array and there is no way to remove one, so overwrite it.
                $event->setContext($name, ['removed' => true]);
            }
        }

        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $crumb): Breadcrumb => new Breadcrumb(
                $crumb->getLevel(),
                $crumb->getType(),
                $crumb->getCategory(),
                $crumb->getMessage() === null ? null : self::mask($crumb->getMessage()),
                [],
                $crumb->getTimestamp(),
            ),
            config('monitoring.send_messages', true) ? $event->getBreadcrumbs() : [],
        ));
    }

    private static function cleanUrl(string $url): string
    {
        $path = strtok($url, '?#');

        return $path === false ? '' : self::replace('~(?<=/)[^/]{'.self::TOKEN_LENGTH.',}(?=/|$)~u', '[token]', self::maskEmail($path));
    }

    private static function mask(string $text): string
    {
        $text = self::maskEmail($text);
        $text = self::replace('/(?<!\d)(?:\+?63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}(?!\d)/u', '[phone]', $text);

        return self::replace('/\d{7,}/u', '[number]', $text);
    }

    private static function maskEmail(string $text): string
    {
        return self::replace('/[^\s@<>"\'(),;:\/]+(?:@|%40)[^\s@<>"\'(),;:\/]+\.[^\s@<>"\'(),;:\/]+/u', '[email]', $text);
    }

    /** preg_replace that fails loudly, so text it cannot read is never sent as it is. */
    private static function replace(string $pattern, string $with, string $text): string
    {
        return preg_replace($pattern, $with, $text) ?? throw new \UnexpectedValueException(preg_last_error_msg());
    }
}
