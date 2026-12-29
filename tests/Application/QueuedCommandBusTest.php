<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Patchlevel\EventSourcing\CommandBus\HandlerNotFound;
use Patchlevel\EventSourcing\QueryBus\InvalidQueryHandler;
use Patchlevel\EventSourcing\Repository\AggregateNotFound;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\LaravelEventSourcing\Facade\CommandBus;
use Patchlevel\LaravelEventSourcing\Facade\QueryBus;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\ChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\CreateProfile;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\OutdatedChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedOutdatedChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Command\QueuedSecretChangeName;
use Patchlevel\LaravelEventSourcing\Tests\Application\Query\QueryProfileName;
use PHPUnit\Framework\Attributes\CoversNothing;

use function json_decode;

use const JSON_THROW_ON_ERROR;

#[CoversNothing]
final class QueuedCommandBusTest extends ApplicationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    /** @return array<string, mixed> */
    protected function defineEventSourcingConfig(): array
    {
        return [
            'event-sourcing.command_bus.queue' => [
                'enabled' => true,
                'connection' => null,
                'queue' => null,
            ],
        ];
    }

    public function testCommandIsHandledInTheCurrentProcess(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        self::assertSame('John', Profile::load($id)->name());
        self::assertSame(['John'], $this->projector()->names());
        self::assertSame(0, $this->queuedJobs());
    }

    public function testQueuedCommandIsHandledByTheWorker(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));
        CommandBus::dispatch(new QueuedChangeName($id, 'Jane'));

        self::assertSame('John', Profile::load($id)->name());
        self::assertSame(['John'], $this->projector()->names());
        self::assertSame(1, $this->queuedJobs());

        $this->runQueueWorker();

        $profile = Profile::load($id);

        self::assertSame('Jane', $profile->name());
        self::assertSame(2, $profile->playhead());
        self::assertSame(['Jane'], $this->projector()->names());
        self::assertSame(0, $this->queuedJobs());
    }

    public function testQueuedCommandIsPushedToTheConfiguredQueue(): void
    {
        $this->reloadApplicationWithConfig(['event-sourcing.command_bus.queue.queue' => 'commands']);

        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));
        CommandBus::dispatch(new QueuedChangeName($id, 'Jane'));

        self::assertSame(0, $this->queuedJobs());
        self::assertSame(1, $this->queuedJobs('commands'));

        $this->runQueueWorker('commands');

        self::assertSame('Jane', Profile::load($id)->name());
    }

    public function testQueuedCommandIsHandledInTheCurrentProcessWithoutQueue(): void
    {
        $this->reloadApplicationWithConfig(['event-sourcing.command_bus.queue.enabled' => false]);

        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));
        CommandBus::dispatch(new QueuedChangeName($id, 'Jane'));

        self::assertSame('Jane', Profile::load($id)->name());
        self::assertSame(0, $this->queuedJobs());
    }

    public function testQueuedCommandWithoutHandlerIsRejectedBeforeItIsQueued(): void
    {
        try {
            CommandBus::dispatch(new class implements ShouldQueue {
            });
            self::fail('HandlerNotFound expected');
        } catch (HandlerNotFound) {
            // expected
        }

        self::assertSame(0, $this->queuedJobs());
    }

    /** The queue has its own retries, the instant retry is only for the current process. */
    public function testQueuedCommandIsNotInstantlyRetriedInTheWorker(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        Profile::$outdatedAttempts = 0;

        CommandBus::dispatch(new QueuedOutdatedChangeName($id));

        $this->runQueueWorker();

        self::assertSame(1, Profile::$outdatedAttempts);
        self::assertStringContainsString(
            AggregateOutdated::class,
            DB::table('failed_jobs')->sole()->exception,
        );
    }

    /** The sync connection runs the job while it is pushed, the instant retry must not wrap it. */
    public function testQueuedCommandIsNotInstantlyRetriedWithTheSyncConnection(): void
    {
        $this->reloadApplicationWithConfig(['event-sourcing.command_bus.queue.connection' => 'sync']);

        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        Profile::$outdatedAttempts = 0;

        try {
            CommandBus::dispatch(new QueuedOutdatedChangeName($id));
            self::fail('AggregateOutdated expected');
        } catch (AggregateOutdated) {
            // expected
        }

        self::assertSame(1, Profile::$outdatedAttempts);
    }

    public function testCommandIsInstantlyRetriedInTheCurrentProcess(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        Profile::$outdatedAttempts = 0;

        try {
            CommandBus::dispatch(new OutdatedChangeName($id));
            self::fail('AggregateOutdated expected');
        } catch (AggregateOutdated) {
            // expected
        }

        self::assertSame(4, Profile::$outdatedAttempts, 'one attempt and three retries');
    }

    public function testQueuedCommandUsesTheQueueOptionsOfTheCommand(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        DB::transaction(function () use ($id): void {
            CommandBus::dispatch(new QueuedSecretChangeName($id, 'Jane'));

            self::assertSame(0, $this->queuedJobs('secret'), 'pushed after the commit');
        });

        self::assertSame(1, $this->queuedJobs('secret'));

        $payload = DB::table('jobs')->value('payload');

        self::assertSame(5, json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['maxTries']);
        self::assertStringNotContainsString('Jane', $payload);

        $this->runQueueWorker('secret');

        self::assertSame('Jane', Profile::load($id)->name());
    }

    public function testQueuedCommandFailsInTheWorker(): void
    {
        CommandBus::dispatch(new QueuedChangeName(ProfileId::generate(), 'Jane'));

        $this->runQueueWorker();

        self::assertSame(0, $this->queuedJobs());

        $failedJob = DB::table('failed_jobs')->sole();

        self::assertSame(
            QueuedChangeName::class,
            json_decode($failedJob->payload, true, flags: JSON_THROW_ON_ERROR)['displayName'],
        );
        self::assertStringContainsString(AggregateNotFound::class, $failedJob->exception);
    }

    /** Commands and queries each have their own handlers, nothing is mapped on the laravel bus. */
    public function testCommandsAndQueriesAreNotMixed(): void
    {
        $id = ProfileId::generate();

        CommandBus::dispatch(new CreateProfile($id, 'John', 'john@example.com'));

        self::assertFalse(Bus::hasCommandHandler(new ChangeName($id, 'Jane')));
        self::assertFalse(Bus::hasCommandHandler(new QueuedChangeName($id, 'Jane')));
        self::assertFalse(Bus::hasCommandHandler(new QueryProfileName($id)));

        try {
            QueryBus::dispatch(new ChangeName($id, 'Jane'));
            self::fail('InvalidQueryHandler expected');
        } catch (InvalidQueryHandler) {
            // expected
        }

        try {
            CommandBus::dispatch(new QueryProfileName($id));
            self::fail('HandlerNotFound expected');
        } catch (HandlerNotFound) {
            // expected
        }

        self::assertSame('John', Profile::load($id)->name());
        self::assertSame('John', QueryBus::dispatch(new QueryProfileName($id)));
    }
}
