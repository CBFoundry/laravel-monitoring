# Laravel Monitoring

Two things for a Laravel app in production, both off until you set a key:

- **Error reports without personal data.** Exceptions go to any server that accepts the Sentry protocol, such as a
  self-hosted [Bugsink](https://www.bugsink.com), through the official `sentry/sentry-laravel` package. A filter removes
  personal data inside your app, before anything is sent.
- **Heartbeats.** The scheduler and the queue each call an address every five minutes, for example an
  [Uptime Kuma](https://github.com/louislam/uptime-kuma) push monitor. When a call stops coming, you get an alert.

Needs PHP 8.2 and Laravel 12 or 13.

## Install

```bash
composer require cbfoundry/laravel-monitoring
```

Report exceptions from `bootstrap/app.php`:

```php
use Sentry\Laravel\Integration;

->withExceptions(function (Exceptions $exceptions): void {
    Integration::handles($exceptions);
})
```

Set the keys in production only. Everything is off without them.

```dotenv
SENTRY_LARAVEL_DSN=https://key@errors.example.com/1
MONITORING_SCHEDULER_HEARTBEAT_URL=https://uptime.example.com/api/push/token-1
MONITORING_QUEUE_HEARTBEAT_URL=https://uptime.example.com/api/push/token-2
```

The heartbeat command is scheduled for you. You need a running scheduler, and a worker on the default queue.

## What is removed

| Part of a report | What is sent |
|---|---|
| Request | The method and the path. Path segments of 20 or more characters become `[token]`, and numbers are masked as below. No query string, body, cookies or headers. |
| User | The ID only |
| Database errors | The SQLSTATE code and the SQL with placeholders. Laravel's own message contains the bound values. |
| HTTP client errors | The status code. The original message contains part of the response. |
| Other messages | Email addresses, Philippine mobile numbers and numbers of 7 or more digits are masked, also with spaces or dashes in them. Dates are kept. A message that copies the text of a database or HTTP client error is not sent. |
| Stack trace | Files, lines and code, without function arguments |
| Extra data and contexts | Only the operating system and the PHP version |

If the filter fails, the report is dropped.

> [!WARNING]
> Masking cannot recognise a person's name in free text. Keep customer details out of exception messages. Where that is
> not enough, set `MONITORING_SEND_MESSAGES=false` to send the class and stack trace with no message at all.

Raw SQL that you build by joining values into the string has no placeholders, so those values are not removed.

Also set `zend.exception_ignore_args = On` in `php.ini`, which keeps function arguments out of your own logs too.

## Settings

The package fixes the Sentry options that affect personal data, and turns tracing off. They win over your own
`config/sentry.php`, so a published file cannot undo them. Everything else in that file still works. Connection timeouts
default to 1 second, and 2 seconds in total. That is for each report: code that reports many errors in one request waits
for each of them when the server does not answer.

The release is the first of these that exists: `SENTRY_RELEASE`, a `REVISION` file in the project root, or `version` in
`composer.json`. To record the commit, let your deploy run `git rev-parse --short HEAD > REVISION`.

## Tests

```bash
composer install && composer test
```

## License

MIT
