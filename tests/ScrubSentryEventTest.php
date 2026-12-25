<?php

namespace CBFoundry\Monitoring\Tests;

use CBFoundry\Monitoring\ScrubSentryEvent;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\ViewException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\UserDataBag;
use Throwable;

class ScrubSentryEventTest extends TestCase
{
    private const NAME = 'Juan Dela Cruz';

    private const EMAIL = 'juan@example.com';

    public function test_query_exception_keeps_placeholders_only(): void
    {
        $messages = $this->messagesFor($this->failedInsert());

        $this->assertNoPersonalData($messages);
        $this->assertStringContainsString('SQLSTATE[23000]', $messages[0]);
        $this->assertStringContainsString('values (?, ?)', $messages[0]);
    }

    public function test_wrapped_query_exception_is_replaced(): void
    {
        $query = $this->failedInsert();
        $view = new ViewException($query->getMessage().' (View: /app/resources/views/x.blade.php)', 0, 1, __FILE__, __LINE__, $query);

        $this->assertNoPersonalData($this->messagesFor($view));
    }

    public function test_pdo_message_is_replaced(): void
    {
        $messages = $this->messagesFor($this->duplicateEntry());

        $this->assertNoPersonalData($messages);
        $this->assertStringContainsString('SQLSTATE[23000]', $messages[0]);
    }

    public function test_http_client_error_keeps_status_only(): void
    {
        $error = new RequestException(new Response(new PsrResponse(422, [], '{"email":"'.self::EMAIL.'"}')));

        $this->assertSame(['HTTP client error: status 422'], $this->messagesFor($error));
    }

    public function test_wrapped_http_client_error_is_replaced(): void
    {
        $error = new RequestException(new Response(new PsrResponse(422, [], '{"email":"'.self::EMAIL.'","name":"'.self::NAME.'"}')));

        $this->assertNoPersonalData($this->messagesFor(new RuntimeException('Sync failed: '.$error->getMessage(), 0, $error)));
    }

    public function test_connection_errors_keep_no_address(): void
    {
        $url = 'https://uptime.test/api/push/secret-token';
        $guzzle = new ConnectException("cURL error 28: timed out for {$url}", new PsrRequest('GET', $url));
        $laravel = new ConnectionException($guzzle->getMessage(), 0, $guzzle);

        $this->assertSame(['HTTP client error: no connection', 'HTTP client error: no connection'], $this->messagesFor($laravel));
    }

    public function test_copied_database_text_is_withheld_without_the_original(): void
    {
        $query = $this->failedInsert();

        $this->assertNoPersonalData($this->messagesFor(new RuntimeException('Import failed: '.$query->getMessage())));
        $this->assertNoPersonalData($this->messagesFor(new RuntimeException('Import failed: '.$query->errorInfo[2], 0, $query)));

        $event = Event::createEvent();
        $event->setMessage('Import failed: '.$query->getMessage());
        $this->assertNoPersonalData([(string) ScrubSentryEvent::beforeSend($event, null)?->getMessage()]);
    }

    public function test_copied_http_client_text_is_withheld_without_the_original(): void
    {
        $error = new RequestException(new Response(new PsrResponse(422, [], '{"name":"'.self::NAME.'"}')));

        $this->assertNoPersonalData($this->messagesFor(new RuntimeException('Sync failed: '.$error->getMessage())));
    }

    #[DataProvider('longNumbers')]
    public function test_long_numbers_with_separators_are_masked(string $number): void
    {
        $this->assertSame(['Ref [number] failed'], $this->messagesFor(new RuntimeException("Ref {$number} failed")));
    }

    /** @return list<array{string}> */
    public static function longNumbers(): array
    {
        return [['123456789'], ['4111 1111 1111 1111'], ['123-456-789-000'], ['(02) 8123 4567'], ['+1 415 555 0100']];
    }

    public function test_dates_and_short_numbers_stay(): void
    {
        $message = 'Job 4521 of 2026-12-25 17:22:00 ran 3 times on 2026-12-24, from 10.0.0.12';

        $this->assertSame([$message], $this->messagesFor(new RuntimeException($message)));
    }

    public function test_other_messages_are_masked(): void
    {
        $error = new RuntimeException('Mail to juan@example.com, 0917 123 4567, ref 123456789 failed');

        $this->assertSame(['Mail to [email], [phone], ref [number] failed'], $this->messagesFor($error));
    }

    public function test_plain_message_is_masked(): void
    {
        $event = Event::createEvent();
        $event->setMessage('Refused %s', [self::EMAIL], 'Refused '.self::EMAIL);

        $scrubbed = ScrubSentryEvent::beforeSend($event, null);

        $this->assertStringNotContainsString(self::EMAIL, serialize($scrubbed));
    }

    public function test_request_is_reduced(): void
    {
        $token = str_repeat('a1', 32);
        $event = Event::createEvent();
        $event->setRequest([
            'method' => 'POST',
            'url' => "https://app.test/reset-password/{$token}?email=".self::EMAIL,
            'query_string' => 'email='.self::EMAIL,
            'data' => ['email' => self::EMAIL],
            'cookies' => ['session' => 'x'],
            'headers' => ['Authorization' => ['Bearer x']],
            'env' => ['REMOTE_ADDR' => '203.0.113.9'],
        ]);

        $this->assertSame(
            ['method' => 'POST', 'url' => 'https://app.test/reset-password/[token]'],
            ScrubSentryEvent::beforeSend($event, null)?->getRequest(),
        );
    }

    public function test_numbers_in_the_path_are_masked(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['method' => 'GET', 'url' => 'https://app.test/customers/09171234567/orders/12']);

        $this->assertSame('https://app.test/customers/[phone]/orders/12', ScrubSentryEvent::beforeSend($event, null)?->getRequest()['url']);
    }

    public function test_transaction_name_holds_no_token(): void
    {
        $event = Event::createEvent();
        $event->setTransaction('/reset-password/'.str_repeat('a1', 32));
        $this->assertSame('/reset-password/[token]', ScrubSentryEvent::beforeSend($event, null)?->getTransaction());

        $event->setTransaction('/accomplishment-monitoring-report/{id}');
        $this->assertSame('/accomplishment-monitoring-report/{id}', ScrubSentryEvent::beforeSend($event, null)?->getTransaction());
    }

    public function test_event_stack_trace_arguments_are_removed(): void
    {
        $event = Event::createEvent();
        $event->setStacktrace(new Stacktrace([new Frame('store', 'app/X.php', 10, null, null, ['email' => self::EMAIL])]));

        $this->assertSame([], ScrubSentryEvent::beforeSend($event, null)?->getStacktrace()?->getFrame(0)->getVars());
    }

    public function test_only_user_id_is_sent(): void
    {
        $event = Event::createEvent();
        $event->setUser(UserDataBag::createFromArray([
            'id' => 7, 'email' => self::EMAIL, 'username' => self::NAME, 'ip_address' => '203.0.113.9', 'phone' => '0917',
        ]));

        $user = ScrubSentryEvent::beforeSend($event, null)?->getUser();

        $this->assertSame(7, $user?->getId());
        $this->assertNull($user->getEmail());
        $this->assertNull($user->getUsername());
        $this->assertNull($user->getIpAddress());
        $this->assertSame([], $user->getMetadata());
    }

    public function test_signed_in_user_is_reported_by_id_without_a_query(): void
    {
        $this->actingAs(new GenericUser(['id' => 7, 'email' => self::EMAIL]));
        DB::enableQueryLog();

        $reported = ScrubSentryEvent::beforeSend(Event::createEvent(), null)?->getUser();

        $this->assertSame(7, $reported?->getId());
        $this->assertNull($reported->getEmail());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_guest_has_no_user(): void
    {
        $this->assertNull(ScrubSentryEvent::beforeSend(Event::createEvent(), null)?->getUser());
    }

    public function test_only_machine_contexts_are_sent(): void
    {
        $event = Event::createEvent();
        $event->setContext('laravel', ['email' => self::EMAIL]);
        $event->setContext('runtime', ['name' => 'php']);

        $contexts = ScrubSentryEvent::beforeSend($event, null)?->getContexts();

        $this->assertStringNotContainsString(self::EMAIL, serialize($contexts));
        $this->assertSame(['name' => 'php'], $contexts['runtime']);
    }

    public function test_frame_arguments_and_extras_are_removed(): void
    {
        $error = new RuntimeException('x');
        $frame = new Frame('store', 'app/X.php', 10, null, null, ['email' => self::EMAIL]);
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($error, new Stacktrace([$frame]))]);
        $event->setExtra(['email' => self::EMAIL]);
        $event->setBreadcrumb([new Breadcrumb('info', 'default', 'query', 'select * from users', ['bindings' => [self::EMAIL]])]);

        $scrubbed = ScrubSentryEvent::beforeSend($event, EventHint::fromArray(['exception' => $error]));

        $this->assertSame([], $scrubbed?->getExtra());
        $this->assertSame([], $scrubbed->getExceptions()[0]->getStacktrace()?->getFrame(0)->getVars());
        $this->assertSame([], $scrubbed->getBreadcrumbs()[0]->getMetadata());
        $this->assertSame('select * from users', $scrubbed->getBreadcrumbs()[0]->getMessage());
    }

    public function test_filter_failure_drops_the_event(): void
    {
        $event = Event::createEvent();
        $event->setMessage("\xB1\x31 not valid UTF-8 ".self::EMAIL);

        $this->assertNull(ScrubSentryEvent::beforeSend($event, null));
    }

    public function test_no_messages_leave_when_they_are_switched_off(): void
    {
        config(['monitoring.send_messages' => false]);
        $error = new RuntimeException('Result for '.self::NAME.' failed', 0, $this->failedInsert());

        $this->assertSame(array_fill(0, 3, '[message withheld]'), $this->messagesFor($error));

        $event = Event::createEvent();
        $event->setMessage('Result for '.self::NAME);
        $event->setBreadcrumb([new Breadcrumb('info', 'default', 'query', 'select 1')]);
        $scrubbed = ScrubSentryEvent::beforeSend($event, null);

        $this->assertSame('[message withheld]', $scrubbed?->getMessage());
        $this->assertSame([], $scrubbed->getBreadcrumbs());
    }

    /** @return list<string> */
    private function messagesFor(Throwable $error): array
    {
        $bags = [];
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            $bags[] = new ExceptionDataBag($e);
        }
        $event = Event::createEvent();
        $event->setExceptions($bags);

        $scrubbed = ScrubSentryEvent::beforeSend($event, EventHint::fromArray(['exception' => $error]));
        $this->assertNotNull($scrubbed);

        return array_map(fn (ExceptionDataBag $bag): string => $bag->getValue(), $scrubbed->getExceptions());
    }

    /** @param list<string> $messages */
    private function assertNoPersonalData(array $messages): void
    {
        $this->assertNotEmpty($messages);
        foreach ($messages as $message) {
            $this->assertStringNotContainsString(self::NAME, $message);
            $this->assertStringNotContainsString(self::EMAIL, $message);
        }
    }

    private function duplicateEntry(): PDOException
    {
        $error = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '".self::EMAIL."' for key 'users_email_unique'");
        $error->errorInfo = ['23000', 1062, "Duplicate entry '".self::EMAIL."' for key 'users_email_unique'"];

        return $error;
    }

    private function failedInsert(): QueryException
    {
        return new QueryException('mysql', 'insert into `users` (`name`, `email`) values (?, ?)', [self::NAME, self::EMAIL], $this->duplicateEntry());
    }
}
