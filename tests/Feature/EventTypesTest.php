<?php

use Forest\Apm\Tests\Fixtures\ForestInvoicePaid;
use Forest\Apm\Tests\Fixtures\ForestWelcomeMail;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

it('records outgoing requests and propagates traceparent', function () {
    Http::fake(['api.example.com/*' => Http::response(['ok' => true], 201)]);
    Route::get('/out', function () {
        Http::get('https://api.example.com/v1/items?api_key=abc&page=2');

        return 'ok';
    });

    $this->get('/out')->assertOk();

    $root = $this->transport->spansOfType('request')[0];
    $out = $this->transport->spansOfType('outgoing_request')[0];

    expect($out['kind'])->toBe(3)
        ->and($out['parentSpanId'])->toBe($root['spanId'])
        ->and($out['attrs'])->toMatchArray([
            'http.request.method' => 'GET',
            'http.response.status_code' => 201,
            'server.address' => 'api.example.com',
            'url.full' => 'https://api.example.com/v1/items?api_key=%5Bredacted%5D&page=2',
        ]);

    Http::assertSent(fn ($request) => $request->header('traceparent')[0] === '00-'.$root['traceId'].'-'.$out['spanId'].'-01');
});

it('records mail', function () {
    Route::get('/mail', function () {
        Mail::to(['a@example.com', 'b@example.com'])->cc('c@example.com')->send(new ForestWelcomeMail);

        return 'ok';
    });

    $this->get('/mail')->assertOk();

    $mail = $this->transport->spansOfType('mail')[0];
    expect($mail['kind'])->toBe(1)
        ->and($mail['attrs'])->toMatchArray([
            'forest.mail.class' => ForestWelcomeMail::class,
            'forest.mail.recipients_count' => 3,
            'forest.mail.mailer' => 'array',
        ]);
});

it('records notifications sent and failed', function () {
    Route::get('/notify', function () {
        $notifiable = (new AnonymousNotifiable)->route('mail', 'x@example.com');
        $notifiable->notify(new ForestInvoicePaid);
        event(new NotificationFailed($notifiable, new ForestInvoicePaid, 'vonage', []));

        return 'ok';
    });

    $this->get('/notify')->assertOk();

    $notifications = collect($this->transport->spansOfType('notification'));
    expect($notifications->first(fn ($s) => $s['attrs']['forest.notification.status'] === 'sent')['attrs'])->toMatchArray([
        'forest.notification.class' => ForestInvoicePaid::class,
        'forest.notification.channel' => 'mail',
        'forest.notification.status' => 'sent',
    ]);

    $failed = $notifications->first(fn ($s) => $s['attrs']['forest.notification.status'] === 'failed');
    expect($failed['attrs']['forest.notification.channel'])->toBe('vonage')
        ->and($failed['status']['code'])->toBe(2);
});

it('records cache hit, miss, write and forget', function () {
    Route::get('/cache', function () {
        Cache::get('missing');
        Cache::put('present', 1, 60);
        Cache::get('present');
        Cache::forget('present');

        return 'ok';
    });

    $this->get('/cache')->assertOk();

    $ops = collect($this->transport->spansOfType('cache'))->map(fn ($s) => [$s['attrs']['forest.cache.op'], $s['attrs']['forest.cache.key'], $s['attrs']['forest.cache.store']])->all();

    expect($ops)->toContain(['miss', 'missing', 'array'], ['write', 'present', 'array'], ['hit', 'present', 'array'], ['forget', 'present', 'array']);
});

function rerouteCommandEvents($app): void
{
    // Laravel skips re-routing Symfony console events while running unit tests.
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->rerouteSymfonyCommandEvents();
}

it('records artisan commands as their own trace with exit code', function () {
    rerouteCommandEvents($this->app);
    Artisan::command('forest:ok', fn () => 0);
    Artisan::command('forest:bad', fn () => 3);

    Artisan::call('forest:ok');
    Artisan::call('forest:bad');

    $commands = collect($this->transport->spansOfType('command'))->keyBy(fn ($s) => $s['attrs']['forest.command.name']);

    expect($commands['forest:ok']['attrs']['process.exit.code'])->toBe(0)
        ->and($commands['forest:ok'])->not->toHaveKey('parentSpanId')
        ->and($commands['forest:ok']['status']['code'])->toBe(0)
        ->and($commands['forest:bad']['attrs']['process.exit.code'])->toBe(3)
        ->and($commands['forest:bad']['status']['code'])->toBe(2)
        ->and($commands['forest:ok']['traceId'])->not->toBe($commands['forest:bad']['traceId']);
});

it('records scheduled tasks run by schedule:run', function () {
    rerouteCommandEvents($this->app);
    $ran = false;
    $this->app->make(Schedule::class)->call(function () use (&$ran) {
        $ran = true;
    })->everyMinute()->name('forest-cleanup');

    Artisan::call('schedule:run');
    expect($ran)->toBeTrue();

    $task = $this->transport->spansOfType('scheduled_task')[0];
    $command = collect($this->transport->spansOfType('command'))->first(fn ($s) => $s['attrs']['forest.command.name'] === 'schedule:run');

    expect($task['attrs'])->toMatchArray([
        'forest.event.type' => 'scheduled_task',
        'forest.schedule.name' => 'forest-cleanup',
        'forest.schedule.expression' => '* * * * *',
        'forest.schedule.status' => 'finished',
    ])->and($task['parentSpanId'])->toBe($command['spanId']);
});

it('records failed and skipped scheduled tasks as standalone traces', function () {
    $event = new ScheduleEvent($this->app->make(\Illuminate\Console\Scheduling\CacheEventMutex::class), 'php artisan forest:nightly');
    $event->dailyAt('03:00');

    event(new \Illuminate\Console\Events\ScheduledTaskStarting($event));
    event(new ScheduledTaskFailed($event, new RuntimeException('nightly failed')));
    event(new ScheduledTaskSkipped($event));

    $tasks = collect($this->transport->spansOfType('scheduled_task'))->keyBy(fn ($s) => $s['attrs']['forest.schedule.status']);

    expect($tasks['failed']['status']['code'])->toBe(2)
        ->and($tasks['failed']['attrs']['forest.schedule.expression'])->toBe('0 3 * * *')
        ->and(collect($tasks['failed']['events'])->firstWhere('name', 'exception')['attrs']['forest.exception.handled'])->toBeFalse()
        ->and($tasks['skipped']['attrs']['forest.schedule.name'])->toBe('php artisan forest:nightly');
});

it('ships logs as OTLP logs correlated with the active span', function () {
    Route::get('/log', function () {
        Log::warning('payment slow', ['order' => 7, 'password' => 'hunter2']);

        return 'ok';
    });

    $this->get('/log')->assertOk();

    $root = $this->transport->spansOfType('request')[0];
    $record = collect($this->transport->logRecords())->firstWhere('body.stringValue', 'payment slow');

    expect($record['severityNumber'])->toBe(13)
        ->and($record['severityText'])->toBe('WARNING')
        ->and($record['traceId'])->toBe($root['traceId'])
        ->and($record['spanId'])->toBe($root['spanId'])
        ->and($record['attrs']['forest.context.order'])->toBe(7)
        ->and($record['attrs']['forest.context.password'])->toBe('[redacted]');
});
