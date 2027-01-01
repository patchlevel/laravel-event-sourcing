<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application\Command;

use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\LaravelEventSourcing\Tests\Application\ProfileId;

/** Handled by a worker when the queue of the command bus is enabled. */
final class QueuedChangeName implements ShouldQueue
{
    public function __construct(
        #[Id]
        public readonly ProfileId $profileId,
        public readonly string $name,
    ) {
    }
}
