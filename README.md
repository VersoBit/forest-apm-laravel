# versobit/forest-apm-laravel

Forest APM supports Laravel 12 on PHP 8.2+ and Laravel 13 on PHP 8.3+. It captures the following events.

- requests, with a timeline
- queries, with N+1 hints
- jobs and their attempts
- outgoing HTTP
- mail and notifications
- cache
- artisan commands and scheduled tasks
- exceptions, with the user
- logs

It writes them as **OTLP/HTTP JSON** to the local `forest-agent` over its unix socket, and only after the response has been sent.

It has no dependency on the OpenTelemetry SDK, `ext-grpc` or `ext-protobuf`. The hot path only appends small structs. Redaction, N+1 analysis and JSON encoding happen at flush time.

## Install

```bash
composer require versobit/forest-apm-laravel
php artisan vendor:publish --tag=forest-apm-config   # optional
```

The service provider is auto-discovered. With no configuration, it sends to `unix:/run/forest/otlp.sock` and falls back to `http://127.0.0.1:4318`.

## How it sends

- Each request, job, command or scheduled task is buffered in memory as one trace.
- Flushes happen:
  - in `terminating` callbacks, which run after the response is sent (after `fastcgi_finish_request` on FPM)
  - after every queue job (the worker job boundary)
  - after every top-level command and scheduled task
  - on Octane `RequestTerminated`
  - in a shutdown safety net
- Transport is HTTP/1.1 over `stream_socket_client`, with a **250 ms** budget for connect, write and read on each endpoint. If the send fails, the payload is **dropped silently**. The package never throws into the app, including when the agent is down.
- Octane: all state is reset on `RequestReceived`, `TaskReceived` and `TickReceived`.

## What is captured

Event spans use `forest.event.type`. Request timeline spans use `forest.timeline.phase`. The [telemetry contract](https://github.com/VersoBit/forest/blob/main/contracts/telemetry/README.md) defines the attributes for each event.

| Type | Source | Attributes |
|---|---|---|
| `request` (SERVER) | global middleware prepended to the kernel | `http.request.method`, `http.route`, `http.response.status_code`, `url.path`, `enduser.id`, `forest.route.name`, `forest.route.action`; 5xx → ERROR. Child spans `bootstrap` → `middleware` → `controller` → `response` (`forest.timeline.phase`) |
| `query` (CLIENT) | `QueryExecuted` | `db.system.name`, `db.query.text` (placeholders only; bindings are never captured and quoted literals are stripped), `db.namespace`, `forest.query.connection`, `forest.query.repeat_count` (identical SQL in the same trace, for N+1 detection) |
| `job` (CONSUMER) | `JobProcessing` / `Processed` / `Failed` / `ReleasedAfterException` / `ExceptionOccurred` | `messaging.destination.name`, `forest.job.class`, `forest.job.attempt`, `forest.job.status` (`processed`\|`released`\|`failed`). Each async job is **its own trace**, linked to the dispatching trace through `forest.traceparent` in the job payload. `sync` jobs are child spans |
| `outgoing_request` (CLIENT) | global Guzzle middleware on the `Http` client | `http.request.method`, `url.full` (query redacted), `http.response.status_code`, `server.address`. Sends the W3C `traceparent` header |
| `mail` | `MessageSending` / `MessageSent` | `forest.mail.class`, `forest.mail.recipients_count`, `forest.mail.mailer` |
| `notification` | `NotificationSending` / `Sent` / `Failed` | `forest.notification.class`, `forest.notification.channel`, `forest.notification.status` (`sent`\|`failed`) |
| `cache` | `CacheHit` / `CacheMissed` / `KeyWritten` / `KeyForgotten` (timed via `RetrievingKey`/`WritingKey`/`ForgettingKey`) | `forest.cache.op` (`hit`\|`miss`\|`write`\|`forget`), `forest.cache.key`, `forest.cache.store` |
| `command` | `CommandStarting` / `CommandFinished` | `forest.command.name`, `process.exit.code`; non-zero → ERROR |
| `scheduled_task` | `ScheduledTaskStarting` / `Finished` / `Failed` / `Skipped` | `forest.schedule.name`, `forest.schedule.expression`, `forest.schedule.status` (`finished`\|`failed`\|`skipped`) |

- **Exceptions.** A `reportable()` callback adds an OTel `exception` span event to the current span with `exception.type`, `exception.message`, `exception.stacktrace` and `forest.exception.handled=true`. An exception that escapes the application is flipped to `handled=false` and its span is set to ERROR. That covers exceptions the kernel renders into the response, failed and released jobs, failed scheduled tasks, and a non-zero command exit. PHP fatals are captured in the shutdown handler.
- **Logs.** Everything that goes through Laravel's logger is sent as OTLP logs with `traceId`/`spanId` from the active span. Context is redacted and stored as `forest.context.*`. If you want to wire only some channels, set `logs_via=handler` and add the Monolog handler:

  ```php
  'channels' => ['forest' => ['driver' => 'monolog', 'handler' => Forest\Apm\Logging\OtlpHandler::class]],
  ```

- **Trace context.** An incoming `traceparent` is continued. Queued jobs carry the dispatcher's context. Outgoing HTTP propagates it.

## Configuration (`config/forest-apm.php`)

| Key | Env | Default |
|---|---|---|
| `enabled` | `FOREST_APM_ENABLED` | `true` |
| `service_name` | `FOREST_APM_SERVICE_NAME` / `OTEL_SERVICE_NAME` | slug of `app.name` |
| `socket` | `FOREST_APM_OTLP_SOCKET` | `unix:/run/forest/otlp.sock` |
| `fallback_endpoint` | `FOREST_APM_OTLP_ENDPOINT` | `http://127.0.0.1:4318` (`null` disables it) |
| `timeout` | `FOREST_APM_TIMEOUT` | `0.25` s |
| `sample_rates.{request,job,command,scheduled_task}` | `FOREST_APM_*_SAMPLE_RATE` | `1.0`. Decides whether the whole trace is kept |
| `sample_rates.{query,outgoing_request,cache,mail,notification}` | | `1.0`, sampled per span |
| `sample_rates.logs` | `FOREST_APM_LOG_SAMPLE_RATE` | `1.0` |
| `events.*` | | all `true`. A disabled type registers no listeners |
| `timeline` | | `true` |
| `max_spans_per_trace` | `FOREST_APM_MAX_SPANS` | `1000` (extra spans are counted in `forest.trace.dropped_spans`) |
| `max_logs`, `log_level`, `logs_via` | `FOREST_APM_LOG_LEVEL`, `FOREST_APM_LOGS_VIA` | `1000`, `debug`, `listener` |
| `redaction.keys` | | `password, token, secret, authorization, cookie, api_key` |
| `redaction.cache_keys` | | `[]` (`Str::is` patterns) |
| `redaction.query_literals` | | `true` |
| `redaction.callbacks` | | `[]`: `fn (array $attributes, string $eventType): array` |
| `ignore.paths` / `ignore.commands` / `ignore.jobs` | | `up`, `telescope*`, `horizon*`… / `queue:work`, `horizon`, `octane:*`… / `[]` |

To register a redaction callback at runtime:

```php
app(Forest\Apm\Recorder::class)->redactUsing(function (array $attributes, string $type) {
    unset($attributes['client.address']);
    return $attributes;
});
```

Resource attributes are read from `FOREST_ORG_ID`, `FOREST_SITE_ID`, `FOREST_SERVER_ID`, `FOREST_DEPLOYMENT_ID` and `FOREST_RELEASE_ID`. Deployments inject them, and the agent also sets them authoritatively.

## Tests

```bash
composer install
vendor/bin/pest
```

The suite includes a fake OTLP receiver (`tests/Fixtures/fake-otlp-server.php`). It runs as a real process, listens on a unix socket or TCP, and the tests assert on the exact HTTP bytes it receives.

## Credits & Attribution

Forest APM for Laravel is a derivative work of [Falak APM for Laravel](https://github.com/falak-sh/falak-apm-laravel), originally created by Othman Haba and the Falak contributors, including Abdurahman Ibrahem, and licensed under the Apache License 2.0. We gratefully acknowledge their past work.

Copyright 2026 Rylea Stark and VersoBit. Forest is currently maintained by Rylea Stark and VersoBit.
