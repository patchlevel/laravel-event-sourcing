<?php

namespace Patchlevel\LaravelEventSourcing\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\Aggregate\CustomId;

class QueuedCreateProfile implements ShouldQueue
{
    public function __construct(
        public readonly CustomId $id,
    ) {

    }
}
