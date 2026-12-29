<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application;

use Patchlevel\EventSourcing\Attribute\Aggregate;
use Patchlevel\EventSourcing\Attribute\Apply;
use Patchlevel\EventSourcing\Attribute\Handle;
use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\LaravelEventSourcing\AggregateRoot;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\ChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\CreateProfile;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\DeactivateProfile;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedOutdatedChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedRetriedChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedSecretChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\NameChanged;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\ProfileCreated;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\ProfileDeactivated;

#[Aggregate('profile')]
final class Profile extends AggregateRoot
{
    /** Lets the next retried change fail once, like a concurrent write would. */
    public static bool $outdatedOnNextRetriedChangeName = false;
    public static int $outdatedAttempts = 0;

    #[Id]
    private ProfileId $id;
    private string $name;

    #[Handle]
    public static function create(CreateProfile $command): self
    {
        $self = new self();
        $self->recordThat(new ProfileCreated($command->profileId, $command->name, $command->email));

        return $self;
    }

    #[Handle]
    public function changeName(ChangeName $command): void
    {
        $this->recordThat(new NameChanged($this->id, $command->name));
    }

    #[Handle]
    public function queuedChangeName(QueuedChangeName $command): void
    {
        $this->recordThat(new NameChanged($this->id, $command->name));
    }

    #[Handle]
    public function queuedRetriedChangeName(QueuedRetriedChangeName $command): void
    {
        if (self::$outdatedOnNextRetriedChangeName) {
            self::$outdatedOnNextRetriedChangeName = false;

            throw new AggregateOutdated(self::class, $this->id);
        }

        $this->recordThat(new NameChanged($this->id, $command->name));
    }

    #[Handle]
    public function queuedOutdatedChangeName(QueuedOutdatedChangeName $command): void
    {
        self::$outdatedAttempts++;

        throw new AggregateOutdated(self::class, $this->id);
    }

    #[Handle]
    public function queuedSecretChangeName(QueuedSecretChangeName $command): void
    {
        $this->recordThat(new NameChanged($this->id, $command->name));
    }

    #[Handle]
    public function deactivate(DeactivateProfile $command): void
    {
        $this->recordThat(new ProfileDeactivated($this->id));
    }

    #[Apply]
    protected function applyProfileDeactivated(ProfileDeactivated $event): void
    {
    }

    #[Apply]
    protected function applyProfileCreated(ProfileCreated $event): void
    {
        $this->id = $event->profileId;
        $this->name = $event->name;
    }

    #[Apply]
    protected function applyNameChanged(NameChanged $event): void
    {
        $this->name = $event->name;
    }

    public function name(): string
    {
        return $this->name;
    }
}
