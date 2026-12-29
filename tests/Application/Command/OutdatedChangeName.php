<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application\Command;

use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\EventSourcing\Attribute\InstantRetry;
use Patchlevel\LaravelEventSourcing\Tests\Application\ProfileId;

/** The aggregate is outdated on every attempt. */
#[InstantRetry(3)]
final class OutdatedChangeName
{
    public function __construct(
        #[Id]
        public readonly ProfileId $profileId,
    ) {
    }
}
