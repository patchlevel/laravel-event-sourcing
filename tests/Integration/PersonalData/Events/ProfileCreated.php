<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\PersonalData\Events;

use Patchlevel\EventSourcing\Attribute\Event;
use Patchlevel\Hydrator\Extension\Cryptography\Attribute\DataSubjectId;
use Patchlevel\Hydrator\Extension\Cryptography\Attribute\SensitiveData;
use Patchlevel\LaravelEventSourcing\Tests\Integration\PersonalData\ProfileId;

#[Event('profile.created')]
final class ProfileCreated
{
    public function __construct(
        #[DataSubjectId]
        public ProfileId $profileId,
        #[SensitiveData(fallback: 'unknown')]
        public string $name,
    ) {
    }
}
