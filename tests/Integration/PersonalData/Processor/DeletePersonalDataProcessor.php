<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\PersonalData\Processor;

use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;
use Patchlevel\LaravelEventSourcing\Tests\Integration\PersonalData\Events\PersonalDataRemoved;

#[Processor('delete_personal_data')]
final class DeletePersonalDataProcessor
{
    public function __construct(
        private readonly CipherKeyStore $cipherKeyStore,
    ) {
    }

    #[Subscribe(PersonalDataRemoved::class)]
    public function handleProfileCreated(PersonalDataRemoved $event): void
    {
        $this->cipherKeyStore->removeWithSubjectId($event->profileId->toString());
    }
}
