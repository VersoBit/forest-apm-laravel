<?php

namespace Forest\Apm\Tests\Fixtures;

class ForestRetryJob extends ForestTestJob
{
    public $tries = 3;
}
