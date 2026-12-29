<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\Attributes\Delay;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

#[Connection('redis')]
#[Queue('vip')]
#[Delay(60)]
#[Tries(5)]
#[Backoff(1, 5)]
#[MaxExceptions(2)]
#[Timeout(30)]
#[FailOnTimeout]
class QueuedCommandWithAttributes implements ShouldQueue
{
}
