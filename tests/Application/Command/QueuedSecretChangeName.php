<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application\Command;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\LaravelEventSourcing\Tests\Application\ProfileId;

/** Configured with the queue options of laravel. */
final class QueuedSecretChangeName implements ShouldQueueAfterCommit, ShouldBeEncrypted
{
    public string $queue = 'secret';
    public int $tries = 5;

    public function __construct(
        #[Id]
        public readonly ProfileId $profileId,
        public readonly string $name,
    ) {
    }
}
