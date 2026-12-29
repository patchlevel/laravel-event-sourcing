<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Unit;

use InvalidArgumentException;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Console\Command\StoreMigrateCommand;
use Patchlevel\EventSourcing\DecisionModel\Decision;
use Patchlevel\EventSourcing\DecisionModel\DecisionFactory;
use Patchlevel\EventSourcing\DecisionModel\EventAppender;
use Patchlevel\EventSourcing\DecisionModel\StoreEventAppender;
use Patchlevel\EventSourcing\Identifier\CustomId;
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Translator\ExtractEventTagTranslator;
use Patchlevel\EventSourcing\Projection\ProjectionBuilder;
use Patchlevel\EventSourcing\Projection\StoreProjectionBuilder;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\Store\Header\TagsHeader;
use Patchlevel\EventSourcing\Store\InMemoryStore;
use Patchlevel\EventSourcing\Store\ReadOnlyStore;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\TaggableDoctrineDbalStore;
use Patchlevel\EventSourcing\Subscription\Engine\CatchUpSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\EventFilteredStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\ThrowOnErrorSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\NoRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\Hydrator\Hydrator;
use Patchlevel\Hydrator\StackHydrator;
use Patchlevel\LaravelEventSourcing\Store\StreamIlluminateStore;
use Patchlevel\LaravelEventSourcing\Store\TaggableIlluminateStore;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\FooHandler;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\ProfileCreated;
use Patchlevel\LaravelEventSourcing\Tests\Fixtures\QueryFoo;
use stdClass;

final class ConfigOptionsTest extends TestCase
{
    public function testStoreIsWritableByDefault(): void
    {
        self::assertInstanceOf(StreamIlluminateStore::class, $this->app->get(Store::class));
    }

    public function testReadonlyStore(): void
    {
        $this->setConfig('event-sourcing.store.read_only', true);

        self::assertInstanceOf(ReadOnlyStore::class, $this->app->get(Store::class));
    }

    public function testStoreMigrationIsNotRegisteredByDefault(): void
    {
        self::assertFalse($this->app->bound('event_sourcing.store.new_store'));
    }

    public function testStoreMigrationIsRegisteredUnderTheStoreKey(): void
    {
        $this->setConfig('event-sourcing.store.migrate_to_new_store', [
            'enabled' => true,
            'type' => 'in_memory',
            'service' => null,
            'options' => [],
            'translators' => [],
        ]);

        self::assertInstanceOf(InMemoryStore::class, $this->app->get('event_sourcing.store.new_store'));
        self::assertInstanceOf(StoreMigrateCommand::class, $this->app->get(StoreMigrateCommand::class));
    }

    public function testCatchUpIsEnabledByDefault(): void
    {
        self::assertInstanceOf(CatchUpSubscriptionEngine::class, $this->app->get(SubscriptionEngine::class));
    }

    public function testCatchUpCanBeDisabled(): void
    {
        $this->setConfig('event-sourcing.subscription.catch_up', ['enabled' => false, 'limit' => null]);

        self::assertNotInstanceOf(CatchUpSubscriptionEngine::class, $this->app->get(SubscriptionEngine::class));
    }

    public function testCatchUpSupportsTheLegacyBoolean(): void
    {
        $this->setConfig('event-sourcing.subscription.catch_up', true);

        self::assertInstanceOf(CatchUpSubscriptionEngine::class, $this->app->get(SubscriptionEngine::class));
    }

    public function testThrowOnErrorIsEnabledByDefault(): void
    {
        $this->setConfig('event-sourcing.subscription.catch_up', ['enabled' => false, 'limit' => null]);

        self::assertInstanceOf(ThrowOnErrorSubscriptionEngine::class, $this->app->get(SubscriptionEngine::class));
    }

    public function testThrowOnErrorCanBeDisabled(): void
    {
        $this->setConfig('event-sourcing.subscription.catch_up', ['enabled' => false, 'limit' => null]);
        $this->setConfig('event-sourcing.subscription.throw_on_error', ['enabled' => false]);

        self::assertNotInstanceOf(ThrowOnErrorSubscriptionEngine::class, $this->app->get(SubscriptionEngine::class));
    }

    public function testThrowOnErrorSupportsTheLegacyBoolean(): void
    {
        $this->setConfig('event-sourcing.subscription.catch_up', ['enabled' => false, 'limit' => null]);
        $this->setConfig('event-sourcing.subscription.throw_on_error', false);

        self::assertNotInstanceOf(ThrowOnErrorSubscriptionEngine::class, $this->app->get(SubscriptionEngine::class));
    }

    public function testLegacyRetryStrategyOptionIsStillSupported(): void
    {
        $this->setConfig('event-sourcing.subscription.retry_strategies', null);
        $this->setConfig('event-sourcing.subscription.retry_strategy', [
            'base_delay' => 10,
            'delay_factor' => 3,
            'max_attempts' => 7,
        ]);

        $repository = $this->app->get(RetryStrategyRepository::class);

        self::assertInstanceOf(ClockBasedRetryStrategy::class, $repository->get('default'));
        self::assertInstanceOf(NoRetryStrategy::class, $repository->get('no_retry'));
        self::assertInstanceOf(ClockBasedRetryStrategy::class, $repository->getDefaultRetryStrategy());
    }

    public function testLegacyRetryStrategyOptionWithoutOptions(): void
    {
        $this->setConfig('event-sourcing.subscription.retry_strategies', null);
        $this->setConfig('event-sourcing.subscription.retry_strategy', ['base_delay' => 10]);

        $repository = $this->app->get(RetryStrategyRepository::class);

        self::assertInstanceOf(ClockBasedRetryStrategy::class, $repository->get('default'));
    }

    public function testRetryStrategyAndRetryStrategiesCannotBeCombined(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->setConfig('event-sourcing.subscription.retry_strategy', ['base_delay' => 5]);
    }

    public function testRetryStrategies(): void
    {
        $repository = $this->app->get(RetryStrategyRepository::class);

        self::assertInstanceOf(ClockBasedRetryStrategy::class, $repository->get('default'));
        self::assertInstanceOf(NoRetryStrategy::class, $repository->get('no_retry'));
    }

    public function testRemovedCryptographyConfigIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use "event-sourcing.hydrator.cryptography" instead.');

        $this->setConfig('event-sourcing.cryptography', ['enabled' => true]);
    }

    public function testRemovedUpcasterConfigIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use "event-sourcing.hydrator.upcasters" instead.');

        $this->setConfig('event-sourcing.upcaster', ['App\Upcaster\YourUpcaster']);
    }

    public function testConfigWithoutUpcasters(): void
    {
        $this->setConfig('event-sourcing.hydrator', [
            'default_lazy' => false,
            'extensions' => [],
            'guessers' => [],
            'cryptography' => ['enabled' => false],
            'lifecycle' => ['enabled' => false],
        ]);

        self::assertInstanceOf(StackHydrator::class, $this->app->get(Hydrator::class));
    }

    public function testIlluminateTaggableStore(): void
    {
        $this->setConfig('event-sourcing.store.type', 'illuminate_taggable');

        self::assertInstanceOf(TaggableIlluminateStore::class, $this->app->get(Store::class));
    }

    public function testDbalTaggableStore(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.connection.type' => 'dbal',
            'event-sourcing.store.type' => 'dbal_taggable',
        ]);

        self::assertInstanceOf(TaggableDoctrineDbalStore::class, $this->app->get(Store::class));
    }

    public function testTaggableStoreDoesNotSupportReadOnly(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.store.type' => 'illuminate_taggable',
            'event-sourcing.store.read_only' => true,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Taggable store type does not support read only');

        $this->app->get(Store::class);
    }

    public function testUnknownStore(): void
    {
        $this->setConfig('event-sourcing.store.type', 'foo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown store type "foo"');

        $this->app->get(Store::class);
    }

    public function testStoreMigrationToTaggableStore(): void
    {
        $this->setConfig('event-sourcing.store.migrate_to_new_store', [
            'enabled' => true,
            'type' => 'illuminate_taggable',
            'service' => null,
            'options' => ['table_name' => 'new_event_store'],
            'translators' => [ExtractEventTagTranslator::class],
        ]);

        self::assertInstanceOf(TaggableIlluminateStore::class, $this->app->get('event_sourcing.store.new_store'));
        self::assertInstanceOf(StoreMigrateCommand::class, $this->app->get(StoreMigrateCommand::class));
    }

    public function testEventsAreNotTaggedByDefault(): void
    {
        $message = $this->app->get(MessageDecorator::class)(Message::create(new ProfileCreated(new CustomId('1'))));

        self::assertFalse($message->hasHeader(TagsHeader::class));
    }

    public function testEventsAreTaggedWithTheTaggableStore(): void
    {
        $this->setConfig('event-sourcing.store.type', 'illuminate_taggable');

        $message = $this->app->get(MessageDecorator::class)(Message::create(new ProfileCreated(new CustomId('1'))));

        self::assertTrue($message->hasHeader(TagsHeader::class));
    }

    public function testDecisionModelIsNotRegisteredByDefault(): void
    {
        self::assertFalse($this->app->bound(EventAppender::class));
        self::assertFalse($this->app->bound(ProjectionBuilder::class));
    }

    public function testDecisionModel(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.store.type' => 'in_memory',
            'event-sourcing.dcb.enabled' => true,
        ]);

        self::assertInstanceOf(StoreEventAppender::class, $this->app->get(EventAppender::class));
        self::assertInstanceOf(DecisionFactory::class, $this->app->get(DecisionFactory::class));
        self::assertInstanceOf(StoreProjectionBuilder::class, $this->app->get(ProjectionBuilder::class));
    }

    public function testDecisionModelRequiresATaggableStore(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a store with tag support');

        $this->setConfig('event-sourcing.dcb.enabled', true);
    }

    public function testDecisionModelWithUnsupportedCustomStore(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.store.type' => 'custom',
            'event-sourcing.store.service' => 'app.store',
            'event-sourcing.dcb.enabled' => true,
        ]);
        $this->app->instance('app.store', new ReadOnlyStore(new InMemoryStore()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a store that implements');

        $this->app->get(DecisionFactory::class);
    }

    public function testCommandAndQueryHandler(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.store.type' => 'in_memory',
            'event-sourcing.dcb.enabled' => true,
            'event-sourcing.command_bus.handlers' => [FooHandler::class],
            'event-sourcing.query_bus.handlers' => [FooHandler::class],
        ]);

        $handler = new FooHandler();
        $this->app->instance(FooHandler::class, $handler);

        $command = new stdClass();
        $this->app->get(CommandBus::class)->dispatch($command);

        self::assertSame($command, $handler->command);
        self::assertInstanceOf(Decision::class, $handler->decision);
        self::assertSame('bar', $this->app->get(QueryBus::class)->dispatch(new QueryFoo('bar')));
    }

    public function testEventFilteredMessageLoader(): void
    {
        $this->resetApplicationWithConfig([
            'event-sourcing.subscription.gap_detection.enabled' => false,
            'event-sourcing.subscription.event_filtered_message_loader.enabled' => true,
        ]);

        self::assertInstanceOf(EventFilteredStoreMessageLoader::class, $this->app->get(MessageLoader::class));
    }

    public function testEventFilteredMessageLoaderCannotBeCombinedWithGapDetection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('can not be combined');

        $this->setConfig('event-sourcing.subscription.event_filtered_message_loader.enabled', true);
    }

    public function testEventEmitterDoesNotSupportAReadOnlyStore(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not support a read only store');

        $this->resetApplicationWithConfig([
            'event-sourcing.store.read_only' => true,
            'event-sourcing.subscription.event_emitter.enabled' => true,
        ]);
    }
}
