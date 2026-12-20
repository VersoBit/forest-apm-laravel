<?php

namespace Forest\Apm\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ForestTestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public function __construct(public string $mode = 'ok')
    {
    }

    public function handle(): void
    {
        DB::select('select 1');

        if ($this->mode === 'fail') {
            throw new RuntimeException('job exploded');
        }
    }
}
