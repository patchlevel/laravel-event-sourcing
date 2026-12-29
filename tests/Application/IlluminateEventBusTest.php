<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\LaravelEventSourcing\Facade\CommandBus;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\ChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\CreateProfile;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\DeactivateProfile;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\NameChanged;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\ProfileCreated;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\ProfileDeactivated;
use Patchlevel\LaravelEventSourcing\Tests\Application\Listener\QueuedProfileCreatedListener;
use PHPUnit\Framework\Attributes\CoversNothing;
use RuntimeException;

use function array_map;

#[CoversNothing]
final class IlluminateEventBusTest extends ApplicationTestCase
{
    /** @var list<Message<object>> */
    private array $messages = [];

    public function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        QueuedProfileCreatedListener::$messages = [];

        $record = function (object $event, Message $message): void {
            $this->messages[] = $message;
        };

        Event::listen(ProfileCreated::class, $record);
        Event::listen(NameChanged::class, $record);
        Event::listen(ProfileDeactivated::class, $record);
        Event::listen(ProfileCreated::class, QueuedProfileCreatedListener::class);
    }

    /** @return array<string, mixed> */
    protected function defineEventSourcingConfig(): array
    {
        return [
            'event-sourcing.event_bus' => [
                'enabled' => true,
                'type' => 'illuminate',
                'service' => null,
            ],
        ];
    }

    public function testListenersGetTheEventAndTheMessage(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));
        CommandBus::dispatch(new ChangeName($id, 'Jane'));

        self::assertSame(
            [ProfileCreated::class, NameChanged::class],
            array_map(static fn (Message $message) => $message->event()::class, $this->messages),
        );

        [$created, $changed] = $this->messages;

        self::assertSame('profile-' . $id->toString(), $created->header(StreamNameHeader::class)->streamName);
        self::assertSame(1, $created->header(PlayheadHeader::class)->playhead);
        self::assertSame(2, $changed->header(PlayheadHeader::class)->playhead);
    }

    public function testQueuedListenerGetsTheMessageInTheWorker(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        self::assertCount(1, $this->messages, 'the other listeners are still called in the current process');
        self::assertSame([], QueuedProfileCreatedListener::$messages);
        self::assertSame(1, $this->queuedJobs());

        $this->runQueueWorker();

        self::assertSame(0, $this->queuedJobs());
        self::assertCount(1, QueuedProfileCreatedListener::$messages);

        $message = QueuedProfileCreatedListener::$messages[0];
        $event = $message->event();

        self::assertInstanceOf(ProfileCreated::class, $event);
        self::assertSame($id->toString(), $event->profileId->toString());
        self::assertSame('John', $event->name);
        self::assertSame('profile-' . $id->toString(), $message->header(StreamNameHeader::class)->streamName);
        self::assertSame(1, $message->header(PlayheadHeader::class)->playhead);
    }

    /**
     * The database queue uses the same connection as the store, so the listeners
     * are only queued if the events are stored.
     */
    public function testQueuedListenerTakesPartInTheApplicationTransaction(): void
    {
        try {
            DB::transaction(static function (): void {
                CommandBus::dispatch(new CreateProfile(ProfileId::generate(), 'John', 'john@example.com'));

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        self::assertSame(0, DB::table('event_store')->count());
        self::assertSame(0, $this->queuedJobs());
    }

    public function testEventIsDispatchedAfterTheCommit(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));
        $this->messages = [];

        try {
            DB::transaction(static function () use ($id): void {
                CommandBus::dispatch(new DeactivateProfile($id));

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        self::assertSame([], $this->messages, 'nothing is dispatched after a rollback');

        DB::transaction(function () use ($id): void {
            CommandBus::dispatch(new DeactivateProfile($id));

            self::assertSame([], $this->messages);
        });

        self::assertCount(1, $this->messages);
        self::assertInstanceOf(ProfileDeactivated::class, $this->messages[0]->event());
        self::assertSame(2, $this->messages[0]->header(PlayheadHeader::class)->playhead);
    }

    public function testEventIsDispatchedRightAwayWithoutTransaction(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));
        CommandBus::dispatch(new DeactivateProfile($id));

        self::assertCount(2, $this->messages);
        self::assertInstanceOf(ProfileDeactivated::class, $this->messages[1]->event());
    }
}
