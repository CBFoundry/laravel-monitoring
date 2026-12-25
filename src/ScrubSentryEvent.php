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
use Sentry\Stacktrace;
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

    /** Text that database and HTTP client errors start with. Code can copy it without passing the original on. */
    private const CARRIES_VALUES = ['SQLSTATE[', "Duplicate entry '", 'HTTP request returned status code'];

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
            if ($e instanceof PDOException && filled($e->errorInfo[2] ?? null)) {
                $replacements[(string) $e->errorInfo[2]] = self::sqlState($e);
            }
        }

        foreach ($event->getExceptions() as $bag) {
            $bag->setValue(self::cleanMessage($bag->getValue(), $replacements));

            self::dropArguments($bag->getStacktrace());
        }

        self::dropArguments($event->getStacktrace());
    }

    private static function dropArguments(?Stacktrace $trace): void
    {
        foreach ($trace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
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
    private static function cleanMessage(string $message, array $replacements = []): string
    {
        return match (true) {
            ! config('monitoring.send_messages', true) => self::WITHHELD,
            isset($replacements[$message]) => $replacements[$message],
            // A wrapper, such as Blade's ViewException, copies the original into its own message.
            Str::contains($message, [...array_keys($replacements), ...self::CARRIES_VALUES]) => self::REPEATED,
            default => self::mask($message),
        };
    }

    private static function scrubMessage(Event $event): void
    {
        $message = $event->getMessageFormatted() ?? $event->getMessage();

        if ($message !== null) {
            $event->setMessage(self::cleanMessage($message));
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

        // The route's pattern, or the raw path when no route matched.
        if (($transaction = $event->getTransaction()) !== null) {
            $event->setTransaction(self::cleanUrl($transaction, onlyWithDigits: true));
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

    /** @param bool $onlyWithDigits keep long segments that are words, as a route pattern has */
    private static function cleanUrl(string $url, bool $onlyWithDigits = false): string
    {
        $path = (string) strtok($url, '?#');
        $token = '~(?<=/)'.($onlyWithDigits ? '(?=[^/]*\d)' : '').'[^/]{'.self::TOKEN_LENGTH.',}(?=/|$)~u';

        return self::mask(self::replace($token, '[token]', $path));
    }

    private static function mask(string $text): string
    {
        $text = self::maskEmail($text);
        $text = self::replace('/(?<!\d)(?:\+?63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}(?!\d)/u', '[phone]', $text);

        // Seven or more digits, also when spaces, dashes or brackets split them. Dates and times are kept.
        $date = '(?<!\d)\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?(?!\d)';

        return self::replace("/{$date}(*SKIP)(*FAIL)|\\+?\\(?\\d(?:[ ()-]{0,2}\\d){6,}/u", '[number]', $text);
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
