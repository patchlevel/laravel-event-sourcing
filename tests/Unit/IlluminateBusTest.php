<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Unit;

use DateTimeImmutable;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue as Queueing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Patchlevel\EventSourcing\Aggregate\CustomId;
use Patchlevel\EventSourcing\CommandBus\AggregateHandlerProvider;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\HandlerDescriptor;
use Patchlevel\EventSourcing\CommandBus\HandlerNotFound;
use Patchlevel\EventSourcing\CommandBus\HandlerProvider;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;
use Patchlevel\EventSourcing\CommandBus\MultipleHandlersFound;
use Patchlevel\EventSourcing\CommandBus\SyncCommandBus;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;
use Patchlevel\EventSourcing\EventBus\EventBus;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\QueryBus\SyncQueryBus;
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\LaravelEventSourcing\CommandBus\HandleCommandJob;
use Patchlevel\LaravelEventSourcing\CommandBus\QueueCommandBus;
use Patchlevel\LaravelEventSourcing\EventBus\IlluminateEventBus;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\CreateProfile;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\CustomCommandBus;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\Profile;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\ProfileCreated;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\ProfileProjector;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueryFoo;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueuedCommandWithAttributes;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueuedCommandWithInheritedAttributes;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueuedCommandWithMethods;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueuedCommandWithProperties;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueuedCreateProfile;
use Psr\Log\LoggerInterface;

use function class_exists;

final class IlluminateBusTest extends TestCase
{
    /**
     * A config file that was published before the type option existed has no type at all,
     * because `mergeConfigFrom()` merges only the first level.
     */
    public function testConfigWithoutTypeKeepsTheDefaultBus(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.command_bus' => [
                'enabled' => true,
                'instant_retry' => ['max_retries' => 3, 'exceptions' => []],
            ],
            'event-sourcing.query_bus' => ['enabled' => true],
            'event-sourcing.event_bus' => ['enabled' => true],
        ]);

        self::assertInstanceOf(InstantRetryCommandBus::class, $this->app->get(CommandBus::class));
        self::assertInstanceOf(SyncQueryBus::class, $this->app->get(QueryBus::class));
        self::assertInstanceOf(DefaultEventBus::class, $this->app->get(EventBus::class));
    }

    public function testNothingIsRegisteredOnTheLaravelBus(): void
    {
        $this->useQueuedCommandBus();

        $this->app->get(CommandBus::class);
        $this->app->get(QueryBus::class);

        self::assertFalse(Bus::hasCommandHandler(new CreateProfile(new CustomId('1'))));
        self::assertFalse(Bus::hasCommandHandler(new QueuedCreateProfile(new CustomId('1'))));
        self::assertFalse(Bus::hasCommandHandler(new QueryFoo('bar')));
    }

    public function testQueuedCommandIsHandledInTheCurrentProcessWithoutQueue(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.store.type' => 'in_memory',
            'event-sourcing.subscription.store.type' => 'in_memory',
        ]);

        Queue::fake();

        $id = new CustomId('1');

        $this->app->get(CommandBus::class)->dispatch(new QueuedCreateProfile($id));

        Queue::assertNothingPushed();
        self::assertTrue($this->app->get(RepositoryManager::class)->get(Profile::class)->has($id));
    }

    public function testQueuedCommandIsPushedToTheConfiguredQueue(): void
    {
        $this->useQueuedCommandBus();

        Queue::fake();

        $id = new CustomId('1');
        $command = new QueuedCreateProfile($id);

        $this->app->get(CommandBus::class)->dispatch($command);

        Queue::assertPushedOn(
            'commands',
            HandleCommandJob::class,
            static fn (HandleCommandJob $job) => $job->command === $command,
        );
        self::assertFalse($this->app->get(RepositoryManager::class)->get(Profile::class)->has($id));
    }

    public function testCommandWithoutShouldQueueIsHandledInTheCurrentProcess(): void
    {
        $this->useQueuedCommandBus();

        Queue::fake();

        $id = new CustomId('1');

        $this->app->get(CommandBus::class)->dispatch(new CreateProfile($id));

        Queue::assertNothingPushed();
        self::assertTrue($this->app->get(RepositoryManager::class)->get(Profile::class)->has($id));
    }

    public function testQueuedCommandWithoutHandlerIsNotPushed(): void
    {
        $this->useQueuedCommandBus();

        Queue::fake();

        try {
            $this->app->get(CommandBus::class)->dispatch(new class implements ShouldQueue {
            });
            self::fail('HandlerNotFound expected');
        } catch (HandlerNotFound) {
            // expected
        }

        Queue::assertNothingPushed();
    }

    public function testQueuedCommandWithMultipleHandlersIsNotPushed(): void
    {
        $handlerProvider = new class implements HandlerProvider {
            /** @return iterable<HandlerDescriptor> */
            public function handlerForCommand(string $commandClass): iterable
            {
                // providers are allowed to yield the same key more than once
                yield 0 => new HandlerDescriptor(static function (): void {
                });

                yield 0 => new HandlerDescriptor(static function (): void {
                });
            }
        };

        $factory = $this->createMock(QueueFactory::class);
        $factory->expects(self::never())->method('connection');

        $syncCommandBus = $this->createMock(CommandBus::class);
        $syncCommandBus->expects(self::never())->method('dispatch');

        $this->expectException(MultipleHandlersFound::class);

        (new QueueCommandBus(
            $syncCommandBus,
            $handlerProvider,
            $factory,
        ))->dispatch(new QueuedCreateProfile(new CustomId('1')));
    }

    public function testQueuedCommandUsesTheConfiguredConnection(): void
    {
        $this->useQueuedCommandBus();

        $command = new QueuedCreateProfile(new CustomId('1'));

        $queue = $this->createMock(Queueing::class);
        $queue->expects(self::once())
            ->method('push')
            ->with(
                self::callback(static fn (HandleCommandJob $job) => $job->command === $command),
                '',
                'commands',
            );

        $factory = $this->createMock(QueueFactory::class);
        $factory->expects(self::once())
            ->method('connection')
            ->with('redis')
            ->willReturn($queue);

        $syncCommandBus = $this->createMock(CommandBus::class);
        $syncCommandBus->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('debug')
            ->with('CommandBus: push command to queue', ['command' => QueuedCreateProfile::class]);

        (new QueueCommandBus(
            $syncCommandBus,
            $this->app->get(AggregateHandlerProvider::class),
            $factory,
            'redis',
            'commands',
            $logger,
        ))->dispatch($command);
    }

    public function testQueuedJobIsNamedAfterTheCommand(): void
    {
        $job = new HandleCommandJob(new QueuedCreateProfile(new CustomId('1')));

        self::assertSame(QueuedCreateProfile::class, $job->displayName());
    }

    public function testJobTakesOverThePropertiesOfTheCommand(): void
    {
        $job = new HandleCommandJob(new QueuedCommandWithProperties());

        self::assertSame('redis', $job->connection);
        self::assertSame('vip', $job->queue);
        self::assertSame(60, $job->delay);
        self::assertSame(5, $job->tries);
        self::assertSame([1, 5], $job->backoff);
        self::assertSame(2, $job->maxExceptions);
        self::assertSame(30, $job->timeout);
        self::assertTrue($job->failOnTimeout);
        self::assertSame(1893456000, $job->retryUntil);
        self::assertTrue($job->afterCommit);
        self::assertTrue($job->shouldBeEncrypted);
        self::assertSame(['property_middleware'], $job->middleware());
    }

    public function testJobTakesOverTheAttributesOfTheCommand(): void
    {
        if (!class_exists(Tries::class)) {
            self::markTestSkipped('The queue attributes exist since laravel 13.');
        }

        $job = new HandleCommandJob(new QueuedCommandWithAttributes());

        self::assertSame('redis', $job->connection);
        self::assertSame('vip', $job->queue);
        self::assertSame(60, $job->delay);
        self::assertSame(5, $job->tries);
        self::assertSame([1, 5], $job->backoff);
        self::assertSame(2, $job->maxExceptions);
        self::assertSame(30, $job->timeout);
        self::assertTrue($job->failOnTimeout);

        $job = new HandleCommandJob(new QueuedCommandWithInheritedAttributes());

        self::assertSame(7, $job->tries);
        self::assertSame('vip', $job->queue);
    }

    public function testJobTakesOverTheMethodsOfTheCommand(): void
    {
        $job = new HandleCommandJob(new QueuedCommandWithMethods());

        self::assertNull($job->delay);
        self::assertSame(5, $job->tries);
        self::assertSame(7, $job->backoff);
        self::assertEquals(new DateTimeImmutable('2030-01-01'), $job->retryUntil);
        self::assertSame(['method_middleware'], $job->middleware());
    }

    /** Laravel is not consistent here, the job follows its precedence. */
    public function testJobUsesThePrecedenceOfLaravelForMethodsAndProperties(): void
    {
        $job = new HandleCommandJob(new class implements ShouldQueue {
            public int $tries = 1;
            public int $backoff = 2;
            public int $retryUntil = 3;

            public function tries(): int
            {
                return 10;
            }

            public function backoff(): int
            {
                return 20;
            }

            public function retryUntil(): int
            {
                return 30;
            }
        });

        self::assertSame(10, $job->tries);
        self::assertSame(20, $job->backoff);
        self::assertSame(3, $job->retryUntil);
    }

    public function testJobHasNoOptionsByDefault(): void
    {
        $job = new HandleCommandJob(new QueuedCreateProfile(new CustomId('1')));

        self::assertNull($job->connection);
        self::assertNull($job->queue);
        self::assertNull($job->delay);
        self::assertNull($job->tries);
        self::assertNull($job->backoff);
        self::assertNull($job->maxExceptions);
        self::assertNull($job->timeout);
        self::assertFalse($job->failOnTimeout);
        self::assertNull($job->retryUntil);
        self::assertNull($job->afterCommit);
        self::assertFalse($job->shouldBeEncrypted);
        self::assertSame([], $job->middleware());
    }

    public function testOptionsOfTheCommandWinOverTheConfig(): void
    {
        $command = new QueuedCommandWithProperties();

        $handlerProvider = $this->createMock(HandlerProvider::class);
        $handlerProvider->expects(self::once())
            ->method('handlerForCommand')
            ->with(QueuedCommandWithProperties::class)
            ->willReturn([
                new HandlerDescriptor(static function (): void {
                }),
            ]);

        $queue = $this->createMock(Queueing::class);
        $queue->expects(self::never())->method('push');
        $queue->expects(self::once())
            ->method('later')
            ->with(
                60,
                self::callback(static fn (HandleCommandJob $job) => $job->command === $command),
                '',
                'vip',
            );

        $factory = $this->createMock(QueueFactory::class);
        $factory->expects(self::once())
            ->method('connection')
            ->with('redis')
            ->willReturn($queue);

        $syncCommandBus = $this->createMock(CommandBus::class);
        $syncCommandBus->expects(self::never())->method('dispatch');

        (new QueueCommandBus(
            $syncCommandBus,
            $handlerProvider,
            $factory,
            'database',
            'commands',
        ))->dispatch($command);
    }

    public function testQueuedCommandIsHandledByTheBusOfTheWorker(): void
    {
        $this->useQueuedCommandBus();

        $id = new CustomId('1');

        (new HandleCommandJob(new QueuedCreateProfile($id)))->handle($this->app->get(SyncCommandBus::class));

        self::assertTrue($this->app->get(RepositoryManager::class)->get(Profile::class)->has($id));
    }

    public function testQueueIsOnlySupportedForTheDefaultType(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.command_bus.type' => 'custom',
            'event-sourcing.command_bus.service' => CustomCommandBus::class,
            'event-sourcing.command_bus.queue.enabled' => true,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The command bus queue is only supported for the default type.');

        $this->app->get(CommandBus::class);
    }

    public function testEventBusCallsListenerWithEventAndMessage(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.event_bus.enabled' => true,
            'event-sourcing.event_bus.type' => 'illuminate',
        ]);

        $received = [];

        Event::listen(
            ProfileCreated::class,
            static function (ProfileCreated $event, Message $message) use (&$received): void {
                $received[] = [$event, $message];
            },
        );

        $eventBus = $this->app->get(EventBus::class);
        $message = Message::create(new ProfileCreated(new CustomId('1')));

        self::assertInstanceOf(IlluminateEventBus::class, $eventBus);

        $eventBus->dispatch($message);

        self::assertCount(1, $received);
        self::assertSame($message->event(), $received[0][0]);
        self::assertSame($message, $received[0][1]);
    }

    public function testEventBusLogsTheDispatchedEvent(): void
    {
        $message = Message::create(new ProfileCreated(new CustomId('1')));

        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(ProfileCreated::class, [$message->event(), $message]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('debug')
            ->with('EventBus: dispatch message', ['event' => ProfileCreated::class]);

        (new IlluminateEventBus($dispatcher, $logger))->dispatch($message);
    }

    public function testEventBusWaitsForTheCommitOnlyForMarkedEvents(): void
    {
        $event = new class implements ShouldDispatchAfterCommit {
        };
        $message = Message::create($event);
        $otherMessage = Message::create(new ProfileCreated(new CustomId('1')));

        $received = [];

        Event::listen(
            [$event::class, ProfileCreated::class],
            static function (object $event, Message $message) use (&$received): void {
                $received[] = $message;
            },
        );

        $transactions = new DatabaseTransactionsManager();
        $transactions->begin('default', 1);

        (new IlluminateEventBus(
            $this->app->get(EventDispatcher::class),
            transactions: $transactions,
        ))->dispatch($message, $otherMessage);

        self::assertSame([$otherMessage], $received);

        $transactions->commit('default', 1, 0);

        self::assertSame([$otherMessage, $message], $received);
    }

    public function testCustomTypeNeedsAService(): void
    {
        $this->setConfig('event-sourcing.command_bus.type', 'custom');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "command_bus.service" option is required for the custom type.');

        $this->app->get(CommandBus::class);
    }

    public function testCustomServiceIsUsed(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.command_bus.type' => 'custom',
            'event-sourcing.command_bus.service' => CustomCommandBus::class,
        ]);

        $customBus = new CustomCommandBus();
        $this->app->instance(CustomCommandBus::class, $customBus);

        $command = new CreateProfile(new CustomId('1'));

        $this->app->get(CommandBus::class)->dispatch($command);

        self::assertSame([$command], $customBus->commands);
    }

    public function testCustomQueryBusIsUsed(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.query_bus.type' => 'custom',
            'event-sourcing.query_bus.service' => 'my_query_bus',
        ]);

        $customBus = $this->createMock(QueryBus::class);
        $customBus->expects(self::never())->method('dispatch');
        $this->app->instance('my_query_bus', $customBus);

        self::assertSame($customBus, $this->app->get(QueryBus::class));
    }

    public function testCustomEventBusIsUsed(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.event_bus.enabled' => true,
            'event-sourcing.event_bus.type' => 'custom',
            'event-sourcing.event_bus.service' => 'my_event_bus',
        ]);

        $customBus = $this->createMock(EventBus::class);
        $customBus->expects(self::never())->method('dispatch');
        $this->app->instance('my_event_bus', $customBus);

        self::assertSame($customBus, $this->app->get(EventBus::class));
    }

    public function testCustomServiceHasToImplementTheBus(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.command_bus.type' => 'custom',
            'event-sourcing.command_bus.service' => ProfileProjector::class,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an instance of');

        $this->app->get(CommandBus::class);
    }

    public function testUnknownTypeIsRejected(): void
    {
        $this->setConfig('event-sourcing.query_bus.type', 'illuminate');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Query bus type "illuminate" is not supported.');

        $this->app->get(QueryBus::class);
    }

    private function useQueuedCommandBus(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.command_bus.queue' => ['enabled' => true, 'connection' => null, 'queue' => 'commands'],
            'event-sourcing.store.type' => 'in_memory',
            'event-sourcing.subscription.store.type' => 'in_memory',
        ]);
    }
}
