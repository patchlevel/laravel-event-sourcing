<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Patchlevel\EventSourcing\Attribute\Event;
use Patchlevel\LaravelEventSourcing\Tests\Application\ProfileId;

#[Event('profile.deactivated')]
final class ProfileDeactivated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public ProfileId $profileId,
    ) {
    }
}
