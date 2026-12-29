<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription;

use DateTimeImmutable;
use Illuminate\Database\Connection;
use Patchlevel\EventSourcing\Attribute\Setup;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Attribute\Teardown;
use Patchlevel\EventSourcing\Clock\FrozenClock;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventRegistryFactory;
use Patchlevel\EventSourcing\Repository\DefaultRepositoryManager;
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;
use Patchlevel\EventSourcing\Subscription\Engine\CatchUpSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Reactivate;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Refresh;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Remove;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup as SetupCommand;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Teardown as TeardownCommand;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\EventFilteredStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\StoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngineCriteria;
use Patchlevel\EventSourcing\Subscription\Engine\ThrowOnErrorSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\LookupResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\LaravelEventSourcing\Store\StreamIlluminateStore;
use Patchlevel\LaravelEventSourcing\Subscription\Cleanup\Illuminate\DropTableTask;
use Patchlevel\LaravelEventSourcing\Subscription\Cleanup\Illuminate\IlluminateCleanupTaskHandler;
use Patchlevel\LaravelEventSourcing\Subscription\Store\IlluminateSubscriptionStore;
use Patchlevel\LaravelEventSourcing\Tests\DatabaseManager;
use Patchlevel\LaravelEventSourcing\Tests\Integration\IntegrationTestCase;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\ErrorProducerSubscriber;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\ErrorProducerWithSelfRecoverySubscriber;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\LookupSubscriber;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\MigrateStoreSubscriber;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\PartitionedProfileProjection;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\ProfileNewProjection;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\ProfileProcessor;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\ProfileProjection;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\ProfileProjectionWithCleanup;
use PHPUnit\Framework\Attributes\CoversNothing;
use RuntimeException;

use function gc_collect_cycles;
use function iterator_to_array;
use function sprintf;

#[CoversNothing]
final class SubscriptionTest extends IntegrationTestCase
{
    private Connection $projectionConnection;

    public function setUp(): void
    {
        parent::setUp();

        $this->projectionConnection = DatabaseManager::createConnection(forceNewConnection: true);
    }

    public function tearDown(): void
    {
        parent::tearDown();

        gc_collect_cycles();
    }

    public function testHappyPath(): void
    {
        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);

        $subscriberRepository = new MetadataSubscriberAccessorRepository([new ProfileProjection($this->projectionConnection)]);

        $engine = new DefaultSubscriptionEngine(
            new EventFilteredStoreMessageLoader($store, new AttributeEventMetadataFactory(), $subscriberRepository),
            $subscriptionStore,
            $subscriberRepository,
        );

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $result = $engine->execute(new SetupCommand());

        self::assertEquals([], $result->errors);

        $result = $engine->execute(new Boot());

        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');
        $repository->save($profile);

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $result = $this->projectionConnection->selectOne(
            'SELECT * FROM projection_profile_1 WHERE id = ?',
            [$profileId->toString()],
        );

        self::assertIsObject($result);
        self::assertObjectHasProperty('id', $result);
        self::assertSame($profileId->toString(), $result->id);
        self::assertSame('John', $result->name);

        $result = $engine->execute(new Remove());
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::New,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );


        self::assertFalse(
            $this->projectionConnection->getSchemaBuilder()->hasTable('projection_profile_1'),
        );
    }

    public function testGapResolver(): void
    {
        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);

        $subscriberRepository = new MetadataSubscriberAccessorRepository([new ProfileProjection($this->projectionConnection)]);

        $engine = new DefaultSubscriptionEngine(
            new GapResolverStoreMessageLoader($store),
            $subscriptionStore,
            $subscriberRepository,
        );

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $result = $engine->execute(new SetupCommand());

        self::assertEquals([], $result->errors);

        $result = $engine->execute(new Boot());

        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');
        $repository->save($profile);

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $result = $this->projectionConnection->selectOne(
            'SELECT * FROM projection_profile_1 WHERE id = ?',
            [$profileId->toString()],
        );

        self::assertIsObject($result);
        self::assertObjectHasProperty('id', $result);
        self::assertSame($profileId->toString(), $result->id);
        self::assertSame('John', $result->name);

        $result = $engine->execute(new Remove());
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::New,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        self::assertFalse(
            $this->projectionConnection->getSchemaBuilder()->hasTable('projection_profile_1'),
        );
    }

    public function testErrorHandling(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );



        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $subscriber = new ErrorProducerSubscriber();

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new RetryStrategyRepository(['default' => new ClockBasedRetryStrategy(
                $clock,
                ClockBasedRetryStrategy::DEFAULT_BASE_DELAY,
                ClockBasedRetryStrategy::DEFAULT_DELAY_FACTOR,
                2,
            )]),
        );

        $result = $engine->execute(new SetupCommand());
        self::assertEquals([], $result->errors);

        $result = $engine->execute(new Boot());
        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Active, $subscription->status());
        self::assertEquals(null, $subscription->subscriptionError());
        self::assertEquals(0, $subscription->retryAttempt());

        $repository = $manager->get(Profile::class);

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $subscriber->subscribeError = true;

        // first run, error

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals('subscribe error', $error->message);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Error, $subscription->status());
        self::assertEquals('subscribe error', $subscription->subscriptionError()?->errorMessage);
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(0, $subscription->retryAttempt());

        // second run, time has not passed yet, no retry, no error

        $result = $engine->execute(new Run());

        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Error, $subscription->status());
        self::assertEquals('subscribe error', $subscription->subscriptionError()?->errorMessage);
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(0, $subscription->retryAttempt());

        // third run, time has passed, 1. retry, error again

        $clock->sleep(5);
        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals('subscribe error', $error->message);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Error, $subscription->status());
        self::assertEquals('subscribe error', $subscription->subscriptionError()?->errorMessage);
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(1, $subscription->retryAttempt());

        // fourth run, time has passed, 2. retry, max retries reached, failed

        $clock->sleep(10);
        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals('subscribe error', $error->message);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Failed, $subscription->status());
        self::assertEquals('subscribe error', $subscription->subscriptionError()?->errorMessage);
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(2, $subscription->retryAttempt());

        // fifth run, time has passed, skip failed subscription

        $clock->sleep(20);
        $result = $engine->execute(new Run());

        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Failed, $subscription->status());
        self::assertEquals('subscribe error', $subscription->subscriptionError()?->errorMessage);
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(2, $subscription->retryAttempt());

        // reactivated subscription

        $engine->execute(new Reactivate(['error_producer']));

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Active, $subscription->status());
        self::assertEquals(null, $subscription->subscriptionError());
        self::assertEquals(0, $subscription->retryAttempt());

        // sixth run, error again

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals('subscribe error', $error->message);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Error, $subscription->status());
        self::assertEquals('subscribe error', $subscription->subscriptionError()?->errorMessage);
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(0, $subscription->retryAttempt());

        // seventh run, time has passed, error fixed, 1. retry, no error

        $clock->sleep(5);
        $subscriber->subscribeError = false;

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Active, $subscription->status());
        self::assertEquals(null, $subscription->subscriptionError());
        self::assertEquals(0, $subscription->retryAttempt());
    }

    public function testSelfRecovery(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );



        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $subscriber = new ErrorProducerWithSelfRecoverySubscriber();

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new RetryStrategyRepository(['default' => new ClockBasedRetryStrategy(
                $clock,
                ClockBasedRetryStrategy::DEFAULT_BASE_DELAY,
                ClockBasedRetryStrategy::DEFAULT_DELAY_FACTOR,
                0,
            )]),
        );

        $result = $engine->execute(new SetupCommand(skipBooting: true));
        self::assertEquals([], $result->errors);

        // add data

        $repository = $manager->get(Profile::class);

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $subscriber->subscribeError = true;

        // first run, failed -> self recovery

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals('subscribe error', $error->message);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Active, $subscription->status());
        self::assertEquals(0, $subscription->retryAttempt());
        self::assertEquals(1, $subscription->position());

        // change data

        $profile->changeName('Jane');
        $repository->save($profile);

        // second run, failed -> self recovery failed

        $subscriber->onFailedError = true;
        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals('subscribe error', $error->message);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Failed, $subscription->status());
        self::assertEquals(0, $subscription->retryAttempt());
        self::assertEquals(1, $subscription->position());
    }

    public function testLargeErrorMessage(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );



        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $subscriber = new #[Subscriber('error_producer', RunMode::FromBeginning)]
        class {
            public bool $subscribeError = false;

            #[Setup]
            public function setup(): void
            {
            }

            #[Teardown]
            public function teardown(): void
            {
            }

            #[Subscribe('*')]
            public function subscribe(): void
            {
                if ($this->subscribeError) {
                    throw new RuntimeException('subscribe error: as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration.');
                }
            }
        };

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new RetryStrategyRepository(['default' => new ClockBasedRetryStrategy(
                $clock,
                ClockBasedRetryStrategy::DEFAULT_BASE_DELAY,
                ClockBasedRetryStrategy::DEFAULT_DELAY_FACTOR,
                2,
            )]),
        );

        $result = $engine->execute(new SetupCommand());
        self::assertEquals([], $result->errors);

        $result = $engine->execute(new Boot());
        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Active, $subscription->status());
        self::assertEquals(null, $subscription->subscriptionError());
        self::assertEquals(0, $subscription->retryAttempt());

        $repository = $manager->get(Profile::class);

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $subscriber->subscribeError = true;

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals('error_producer', $error->subscriptionId);
        self::assertEquals(
            'subscribe error: as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration.',
            $error->message,
        );

        $subscription = self::findSubscription($engine->subscriptions(), 'error_producer');

        self::assertEquals(Status::Error, $subscription->status());
        self::assertEquals(
            'subscribe error: as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration, as an extra long message exceeding 255 varchar configuration.',
            $subscription->subscriptionError()?->errorMessage,
        );
        self::assertEquals(Status::Active, $subscription->subscriptionError()?->previousStatus);
        self::assertEquals(0, $subscription->retryAttempt());
    }

    public function testProcessor(): void
    {
        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));
        $subscriptionStore = new IlluminateSubscriptionStore($this->connection, $clock);

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
            null,
            null,
        );

        $subscriberAccessorRepository = new MetadataSubscriberAccessorRepository([new ProfileProcessor($manager)]);

        $repository = $manager->get(Profile::class);

        $engine = new CatchUpSubscriptionEngine(
            new DefaultSubscriptionEngine(
                new StoreMessageLoader($store),
                $subscriptionStore,
                $subscriberAccessorRepository,
            ),
        );

        self::assertEquals(
            [
                new Subscription(
                    'profile',
                    'processor',
                    RunMode::FromNow,
                    Status::Active,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $engine->execute(new Run());

        $subscriptions = $engine->subscriptions();

        self::assertCount(1, $subscriptions);
        self::assertArrayHasKey(0, $subscriptions);

        $subscription = $subscriptions[0];

        self::assertEquals('profile', $subscription->id());

        self::assertEquals(Status::Active, $subscription->status());

        /** @var list<Message> $messages */
        $messages = iterator_to_array($store->load(), false);

        self::assertCount(3, $messages);
        self::assertArrayHasKey(2, $messages);
    }

    public function testBlueGreenDeployment(): void
    {
        // Test Setup

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));
        $subscriptionStore = new IlluminateSubscriptionStore($this->connection, $clock);

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);

        $firstEngine = new ThrowOnErrorSubscriptionEngine(new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new ProfileProjection($this->projectionConnection)]),
        ));

        // Deploy first version

        $firstEngine->execute(new SetupCommand());
        $firstEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // Run first version

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $firstEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // deploy second version

        $secondEngine = new ThrowOnErrorSubscriptionEngine(new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new ProfileNewProjection($this->projectionConnection)]),
        ));

        $secondEngine->execute(new SetupCommand());
        $secondEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // switch traffic

        $secondEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Detached,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $secondEngine->subscriptions(),
        );

        // shutdown first version

        $firstEngine->execute(new TeardownCommand());

        self::assertEquals(
            [
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $secondEngine->subscriptions(),
        );
    }

    public function testBlueGreenDeploymentRollback(): void
    {
        // Test Setup

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);



        $firstEngine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new ProfileProjection($this->projectionConnection)]),
        );

        // Deploy first version

        $firstEngine->execute(new SetupCommand());
        $firstEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // Run first version

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $firstEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // deploy second version

        $secondEngine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new ProfileNewProjection($this->projectionConnection)]),
        );

        $secondEngine->execute(new SetupCommand());
        $secondEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // switch traffic

        $secondEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Detached,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $secondEngine->subscriptions(),
        );

        // rollback

        $firstEngine->execute(new SetupCommand());
        $firstEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Detached,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // reactivating detached subscription

        $firstEngine->execute(new Reactivate(['profile_1']));

        // switch traffic

        $firstEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Detached,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // shutdown second version

        $secondEngine->execute(new TeardownCommand());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );
    }

    public function testCleanup(): void
    {
        // Test Setup

        $cleaner = new DefaultCleaner([
            new IlluminateCleanupTaskHandler(
                $this->projectionConnection,
            ),
        ]);

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);

        $firstEngine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new ProfileProjectionWithCleanup($this->projectionConnection)]),
            cleaner: $cleaner,
        );

        // Deploy first version

        $firstEngine->execute(new SetupCommand());
        $firstEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                    cleanupTasks: [new DropTableTask('projection_profile_1')],
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // Run first version

        $profile = Profile::create(ProfileId::generate(), 'John');
        $repository->save($profile);

        $firstEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                    cleanupTasks: [new DropTableTask('projection_profile_1')],
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // deploy second version

        $secondEngine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new ProfileNewProjection($this->projectionConnection)]),
            cleaner: $cleaner,
        );

        $secondEngine->execute(new SetupCommand());
        $secondEngine->execute(new Boot());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                    cleanupTasks: [new DropTableTask('projection_profile_1')],
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $firstEngine->subscriptions(),
        );

        // switch traffic

        $secondEngine->execute(new Run());

        self::assertEquals(
            [
                new Subscription(
                    'profile_1',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Detached,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                    cleanupTasks: [new DropTableTask('projection_profile_1')],
                ),
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $secondEngine->subscriptions(),
        );

        // shutdown second version (with cleanup)

        $secondEngine->execute(new TeardownCommand());

        self::assertEquals(
            [
                new Subscription(
                    'profile_2',
                    'projector',
                    RunMode::FromBeginning,
                    Status::Active,
                    1,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $secondEngine->subscriptions(),
        );

        self::assertFalse(
            $this->projectionConnection->getSchemaBuilder()->hasTable('projection_profile_1'),
        );
    }

    public function testPipeline(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $targetStore = new StreamIlluminateStore(
            $this->projectionConnection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
            config: ['table_name' => 'new_eventstore'],
        );

        $subscriptionStore = new IlluminateSubscriptionStore($this->connection, $clock);

        $manager = new DefaultRepositoryManager(new AggregateRootRegistry(['profile' => Profile::class]), $store);
        $repository = $manager->get(Profile::class);

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new MigrateStoreSubscriber($targetStore, $this->projectionConnection)]),
        );

        self::assertEquals(
            [
                new Subscription(
                    'migrate',
                    'default',
                    RunMode::Once,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        $result = $engine->execute(new SetupCommand());

        self::assertEquals([], $result->errors);

        self::assertTrue($this->projectionConnection->getSchemaBuilder()->hasTable('new_eventstore'));

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');

        for ($i = 1; $i < 1_000; $i++) {
            $profile->changeName(sprintf('John %d', $i));
        }

        $repository->save($profile);

        $result = $engine->execute(new Boot());

        self::assertEquals(1_000, $result->processedMessages);

        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'migrate',
                    'default',
                    RunMode::Once,
                    Status::Finished,
                    1_000,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        // target store check

        $result = $engine->execute(new Remove());
        self::assertEquals([], $result->errors);

        self::assertEquals(
            [
                new Subscription(
                    'migrate',
                    'default',
                    RunMode::Once,
                    Status::New,
                    lastSavedAt: new DateTimeImmutable('2021-01-01T00:00:00'),
                ),
            ],
            $engine->subscriptions(),
        );

        self::assertFalse(
            $this->projectionConnection->getSchemaBuilder()->hasTable('new_eventstore'),
        );
    }

    public function testPartitions(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $subscriptionStore = new IlluminateSubscriptionStore($this->connection, $clock);

        $manager = new DefaultRepositoryManager(new AggregateRootRegistry(['profile' => Profile::class]), $store);
        $repository = $manager->get(Profile::class);

        $projection = new PartitionedProfileProjection();

        $engine = new CatchUpSubscriptionEngine(new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([$projection]),
        ));

        $engine->execute(new SetupCommand(skipBooting: true));

        $healthyId = ProfileId::generate();
        $healthy = Profile::create($healthyId, 'John');
        $healthy->changeName('Jane');
        $repository->save($healthy);

        $brokenId = ProfileId::generate();
        $repository->save(Profile::create($brokenId, 'broken'));

        $engine->execute(new Run());

        $healthyStream = 'profile-' . $healthyId->toString();
        $brokenStream = 'profile-' . $brokenId->toString();

        self::assertSame([$healthyStream => ['John', 'Jane']], $projection->processed);

        $main = $subscriptionStore->get('partitioned_profile');
        self::assertSame(Status::Active, $main->status());
        self::assertSame(3, $main->position());

        $healthyPartition = $subscriptionStore->get(Subscription::partitionId('partitioned_profile', $healthyStream));
        self::assertSame(Status::Active, $healthyPartition->status());
        self::assertSame([], $subscriptionStore->inbox([$healthyPartition->id() => -1], 10));

        $brokenPartition = $subscriptionStore->get(Subscription::partitionId('partitioned_profile', $brokenStream));
        self::assertSame(Status::Failed, $brokenPartition->status());
        self::assertSame([$brokenPartition->id() => [3]], $subscriptionStore->inbox([$brokenPartition->id() => -1], 10));
    }

    public function testLookup(): void
    {
        $eventRegistry = (new AttributeEventRegistryFactory())->create([__DIR__ . '/Events']);
        $serializer = new DefaultEventSerializer($eventRegistry);

        $store = new StreamIlluminateStore($this->connection, $serializer);

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $subscriptionStore = new IlluminateSubscriptionStore($this->connection, $clock);
        $manager = new DefaultRepositoryManager(new AggregateRootRegistry(['profile' => Profile::class]), $store);

        $repository = $manager->get(Profile::class);

        $subscriberRepository = new MetadataSubscriberAccessorRepository(
            [
                new LookupSubscriber($this->projectionConnection),
            ],
        );

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            $subscriberRepository,
            argumentResolvers: [
                new LookupResolver(
                    $store,
                    $eventRegistry,
                ),
            ],
        );

        $result = $engine->execute(new SetupCommand());

        self::assertEquals([], $result->errors);

        $result = $engine->execute(new Boot());

        self::assertEquals(0, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');
        $repository->save($profile);

        $result = $engine->execute(new Run());

        self::assertEquals(1, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $result = $this->projectionConnection->selectOne(
            'SELECT * FROM projection_lookup WHERE id = ?',
            [$profileId->toString()],
        );

        self::assertNull($result);

        $profile->changeName('Hans');
        $profile->promoteToAdmin();
        $repository->save($profile);

        $result = $engine->execute(new Run());

        self::assertEquals(2, $result->processedMessages);
        self::assertEquals([], $result->errors);

        $result = $this->projectionConnection->selectOne(
            'SELECT * FROM projection_lookup WHERE id = ?',
            [$profileId->toString()],
        );

        self::assertIsObject($result);
        self::assertObjectHasProperty('id', $result);
        self::assertSame($profileId->toString(), $result->id);
        self::assertSame('Hans', $result->name);
    }

    public function testRefreshSubscriptions(): void
    {
        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events']),
        );

        $clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));

        $subscriptionStore = new IlluminateSubscriptionStore(
            $this->connection,
            $clock,
        );



        $subscriber = new #[Subscriber('test', RunMode::FromBeginning, group: 'default')]
        class {
        };

        $subscriberRepository = new MetadataSubscriberAccessorRepository([$subscriber]);

        $engine = new DefaultSubscriptionEngine(
            $this->createStub(MessageLoader::class),
            $subscriptionStore,
            $subscriberRepository,
        );

        $engine->execute(new SetupCommand());

        $subscriptions = $engine->subscriptions();
        self::assertCount(1, $subscriptions);
        self::assertEquals('test', $subscriptions[0]->id());
        self::assertEquals('default', $subscriptions[0]->group());
        self::assertEquals(RunMode::FromBeginning, $subscriptions[0]->runMode());

        // change subscriber metadata
        $newSubscriber = new #[Subscriber('test', RunMode::FromNow, group: 'new-group')]
        class {
        };

        $newSubscriberRepository = new MetadataSubscriberAccessorRepository([$newSubscriber]);

        $engine = new DefaultSubscriptionEngine(
            $this->createStub(MessageLoader::class),
            $subscriptionStore,
            $newSubscriberRepository,
        );

        $engine->execute(new Refresh());

        $subscriptions = $engine->subscriptions();
        self::assertCount(1, $subscriptions);
        self::assertEquals('test', $subscriptions[0]->id());
        self::assertEquals('new-group', $subscriptions[0]->group());
        self::assertEquals(RunMode::FromNow, $subscriptions[0]->runMode());
    }

    /** @param list<Subscription> $subscriptions */
    private static function findSubscription(array $subscriptions, string $id): Subscription
    {
        foreach ($subscriptions as $subscription) {
            if ($subscription->id() === $id) {
                return $subscription;
            }
        }

        self::fail('subscription not found');
    }
}
