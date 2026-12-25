# Changelog

## 0.1.2 - 2026-12-25

Privacy fixes. Update as soon as you can.

- Messages that copy the text of a database or HTTP client error are withheld, also when the original error is not attached.
- Tracing cannot be switched on with `traces_sampler` or `enable_tracing`. Traces do not pass the filter.
- Long numbers are masked when spaces, dashes or brackets split them, and in request paths.
- The transaction name and the event's own stack trace are cleaned.

## 0.1.1 - 2026-12-25

- Fixed: `SENTRY_RELEASE` was ignored when this package registered before `sentry/sentry-laravel`, which is the usual order.

## 0.1.0 - 2026-12-25

- Error reports with personal data removed, scheduler and queue heartbeats, and a switch that sends no messages.
