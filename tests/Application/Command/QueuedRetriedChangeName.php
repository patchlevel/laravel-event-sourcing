<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application\Command;

use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\EventSourcing\Attribute\InstantRetry;
use Patchlevel\LaravelEventSourcing\Tests\Application\ProfileId;

/** Handled by a worker and retried there, when the queue of the command bus is enabled. */
#[InstantRetry]
final class QueuedRetriedChangeName implements ShouldQueue
{
    public function __construct(
        #[Id]
        public readonly ProfileId $profileId,
        public readonly string $name,
    ) {
    }
}
