<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Unit;

use Doctrine\DBAL\Connection;
use Illuminate\Contracts\Console\Kernel;
use Patchlevel\EventSourcing\Clock\SystemClock;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;
use Patchlevel\EventSourcing\Console\Command\DatabaseCreateCommand;
use Patchlevel\EventSourcing\Console\Command\DatabaseDropCommand;
use Patchlevel\EventSourcing\Console\Command\DebugCommand;
use Patchlevel\EventSourcing\Console\Command\SchemaCreateCommand;
use Patchlevel\EventSourcing\Console\Command\SchemaDropCommand;
use Patchlevel\EventSourcing\Console\Command\SchemaUpdateCommand;
use Patchlevel\EventSourcing\Console\Command\ShowAggregateCommand;
use Patchlevel\EventSourcing\Console\Command\ShowCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionBootCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionPauseCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionReactivateCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionRefreshCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionRemoveCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionRunCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionSetupCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionStatusCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionTeardownCommand;
use Patchlevel\EventSourcing\Console\Command\WatchCommand;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;
use Patchlevel\EventSourcing\EventBus\AttributeListenerProvider;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\EventBus\DefaultConsumer;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;
use Patchlevel\EventSourcing\EventBus\EventBus;
use Patchlevel\EventSourcing\EventBus\ListenerProvider;
use Patchlevel\EventSourcing\Message\Decorator\ChainMessageDecorator;
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataAwareMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\EventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\EventRegistry;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistry;
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\AttributeSubscriberMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadataFactory;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\QueryBus\SyncQueryBus;
use Patchlevel\EventSourcing\Repository\MessageDecorator\SplitStreamDecorator;
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Schema\ChainDoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaDirector;
use Patchlevel\EventSourcing\Schema\SchemaDirector;
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Serializer\Encoder\Encoder;
use Patchlevel\EventSourcing\Serializer\Encoder\JsonEncoder;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\EventSourcing\Snapshot\SnapshotStore;
use Patchlevel\EventSourcing\Store\Dbal\PostgreSQLPlatformMiddleware;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\StreamDoctrineDbalStore;
use Patchlevel\EventSourcing\Subscription\Cleanup\Cleaner;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DbalCleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;
use Patchlevel\EventSourcing\Subscription\Engine\CatchUpSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Repository\RunSubscriptionEngineRepositoryManager;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscriber\SubscriberAccessorRepository;
use Patchlevel\Hydrator\Extension\Cryptography\BaseCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\Cryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;
use Patchlevel\Hydrator\Hydrator;
use Patchlevel\Hydrator\StackHydrator;
use Patchlevel\LaravelEventSourcing\Middleware\AutoSetupMiddleware;
use Patchlevel\LaravelEventSourcing\Middleware\EventSourcingMiddleware;
use Patchlevel\LaravelEventSourcing\Middleware\SubscriptionRebuildAfterFileChangeMiddleware;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\Profile;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\ProfileProcessor;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\ProfileProjector;
use PHPUnit\Framework\Attributes\DataProvider;

final class DbalServicesTest extends TestCase
{
    /**
     * @param class-string|string $serviceClass
     * @param class-string $concreteClass
     */
    #[DataProvider('provideServices')]
    public function testServiceIsAvailable(string $serviceClass, string $concreteClass): void
    {
        $this->configureDbal();
        $this->setConfig('event-sourcing.event_bus.enabled', true);
        $this->setConfig('event-sourcing.hydrator.cryptography.enabled', true);

        $service = $this->app->get($serviceClass);

        self::assertNotNull($service);
        self::assertInstanceOf($concreteClass, $service);
    }

    /**
     * @return iterable<array{0: class-string|string, 1: class-string}>
     */
    public static function provideServices(): iterable
    {
        yield [EventMetadataFactory::class, AttributeEventMetadataFactory::class];
        yield [Encoder::class, JsonEncoder::class];
        yield [MessageHeaderRegistryFactory::class, AttributeMessageHeaderRegistryFactory::class];
        yield [AggregateRootMetadataFactory::class, AggregateRootMetadataAwareMetadataFactory::class];
        yield [SubscriberMetadataFactory::class, AttributeSubscriberMetadataFactory::class];
        yield ['event_sourcing.connection', Connection::class];
        yield ['event_sourcing.public_connection', Connection::class];
        yield ['event_sourcing.dbal_connection', Connection::class];
        yield ['event_sourcing.dbal_public_connection', Connection::class];
        yield [Store::class, StreamDoctrineDbalStore::class];
        yield [EventRegistry::class, EventRegistry::class];
        yield [EventSerializer::class, DefaultEventSerializer::class];
        yield [MessageHeaderRegistry::class, MessageHeaderRegistry::class];
        yield [HeadersSerializer::class, DefaultHeadersSerializer::class];
        yield [Hydrator::class, StackHydrator::class];
        yield ['event_sourcing.clock', SystemClock::class];
        yield [AggregateRootRegistry::class, AggregateRootRegistry::class];
        yield [RepositoryManager::class, RunSubscriptionEngineRepositoryManager::class];
        yield [DoctrineSchemaConfigurator::class, ChainDoctrineSchemaConfigurator::class];
        yield [SchemaDirector::class, DoctrineSchemaDirector::class];
        yield [DatabaseCreateCommand::class, DatabaseCreateCommand::class];
        yield [DatabaseDropCommand::class, DatabaseDropCommand::class];
        yield [SchemaCreateCommand::class, SchemaCreateCommand::class];
        yield [SchemaUpdateCommand::class, SchemaUpdateCommand::class];
        yield [SchemaDropCommand::class, SchemaDropCommand::class];
        yield [ShowCommand::class, ShowCommand::class];
        yield [ShowAggregateCommand::class, ShowAggregateCommand::class];
        yield [WatchCommand::class, WatchCommand::class];
        yield [DebugCommand::class, DebugCommand::class];
        yield [MessageDecorator::class, ChainMessageDecorator::class];
        yield [SplitStreamDecorator::class, SplitStreamDecorator::class];
        yield [CommandBus::class, InstantRetryCommandBus::class];
        yield [QueryBus::class, SyncQueryBus::class];
        yield [MessageLoader::class, GapResolverStoreMessageLoader::class];
        yield [ListenerProvider::class, AttributeListenerProvider::class];
        yield [Consumer::class, DefaultConsumer::class];
        yield [EventBus::class, DefaultEventBus::class];
        yield [SnapshotStore::class, DefaultSnapshotStore::class];
        yield [RetryStrategyRepository::class, RetryStrategyRepository::class];
        yield [SubscriptionStore::class, DoctrineSubscriptionStore::class];
        yield [Cleaner::class, DefaultCleaner::class];
        yield [DbalCleanupTaskHandler::class, DbalCleanupTaskHandler::class];
        yield [SubscriberAccessorRepository::class, MetadataSubscriberAccessorRepository::class];
        yield [SubscriptionEngine::class, CatchUpSubscriptionEngine::class];
        yield [AutoSetupMiddleware::class, AutoSetupMiddleware::class];
        yield [SubscriptionRebuildAfterFileChangeMiddleware::class, SubscriptionRebuildAfterFileChangeMiddleware::class];
        yield [EventSourcingMiddleware::class, EventSourcingMiddleware::class];
        yield [SubscriptionSetupCommand::class, SubscriptionSetupCommand::class];
        yield [SubscriptionBootCommand::class, SubscriptionBootCommand::class];
        yield [SubscriptionRunCommand::class, SubscriptionRunCommand::class];
        yield [SubscriptionTeardownCommand::class, SubscriptionTeardownCommand::class];
        yield [SubscriptionRemoveCommand::class, SubscriptionRemoveCommand::class];
        yield [SubscriptionStatusCommand::class, SubscriptionStatusCommand::class];
        yield [SubscriptionPauseCommand::class, SubscriptionPauseCommand::class];
        yield [SubscriptionReactivateCommand::class, SubscriptionReactivateCommand::class];
        yield [SubscriptionRefreshCommand::class, SubscriptionRefreshCommand::class];
        yield [Cryptographer::class, BaseCryptographer::class];
        yield [CipherKeyStore::class, DoctrineCipherKeyStore::class];
    }

    public function testDbalConnectionIdsAreAliases(): void
    {
        $this->configureDbal();

        self::assertSame(
            $this->app->get('event_sourcing.connection'),
            $this->app->get('event_sourcing.dbal_connection'),
        );
        self::assertSame(
            $this->app->get('event_sourcing.public_connection'),
            $this->app->get('event_sourcing.dbal_public_connection'),
        );
    }

    public function testPublicConnectionIsNotSameAsPrivate(): void
    {
        $this->configureDbal();
        /** @var Connection $private */
        $private = $this->app->get('event_sourcing.connection');
        /** @var Connection $public */
        $public = $this->app->get('event_sourcing.public_connection');

        self::assertNotSame($public, $private);
        self::assertEquals($public->getParams(), $private->getParams());
    }

    public function testPlatformMiddlewareIsNotUsedByDefault(): void
    {
        $this->configureDbal();
        self::assertSame([], $this->app->get('event_sourcing.connection')->getConfiguration()->getMiddlewares());
        self::assertSame([], $this->app->get('event_sourcing.public_connection')->getConfiguration()->getMiddlewares());
    }

    public function testPlatformMiddlewareIsUsedForTheTaggableStore(): void
    {
        $this->configureDbal();
        $this->setConfig('event-sourcing.store.type', 'dbal_taggable');

        self::assertEquals(
            [new PostgreSQLPlatformMiddleware()],
            $this->app->get('event_sourcing.connection')->getConfiguration()->getMiddlewares(),
        );
        self::assertSame([], $this->app->get('event_sourcing.public_connection')->getConfiguration()->getMiddlewares());
    }

    public function testPlatformMiddlewareIsUsedForTheMigrationToTheTaggableStore(): void
    {
        $this->configureDbal();
        $this->setConfig('event-sourcing.store.migrate_to_new_store', [
            'enabled' => true,
            'type' => 'dbal_taggable',
            'service' => null,
            'options' => ['table_name' => 'new_event_store'],
            'translators' => [],
        ]);

        self::assertEquals(
            [new PostgreSQLPlatformMiddleware()],
            $this->app->get('event_sourcing.connection')->getConfiguration()->getMiddlewares(),
        );
    }

    public function testAttributeProjectionConnectionInjection(): void
    {
        $this->configureDbal();
        $public = $this->app->get('event_sourcing.public_connection');
        $service = $this->app->get(ProfileProjector::class);

        self::assertSame($public, $service->connection);
    }

    public function testAttributeAggregateRepositoryInjection(): void
    {
        $this->configureDbal();
        $service = $this->app->get(ProfileProcessor::class);
        $public = $this->app->get(RepositoryManager::class)->get(Profile::class);

        self::assertEquals($public, $service->repository);
    }

    public function testConsoleCommandsAreResolvable(): void
    {
        $this->configureDbal();

        $this->artisan('list')->assertSuccessful();

        $commands = $this->app[Kernel::class]->all();

        self::assertArrayHasKey('event-sourcing:subscription:setup', $commands);
        self::assertArrayHasKey('event-sourcing:database:create', $commands);
        self::assertArrayHasKey('event-sourcing:database:drop', $commands);
        self::assertArrayHasKey('event-sourcing:schema:create', $commands);
        self::assertArrayHasKey('event-sourcing:schema:update', $commands);
        self::assertArrayHasKey('event-sourcing:schema:drop', $commands);
    }
}
