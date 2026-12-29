<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Events;

use Patchlevel\EventSourcing\Attribute\Event;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\ProfileId;

#[Event('profile.notification_sent')]
final class NotificationSent
{
    public function __construct(
        public ProfileId $profileId,
    ) {
    }
}
