<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Patchlevel\EventSourcing\Clock\FrozenClock;
use Patchlevel\EventSourcing\Clock\SystemClock;
use Patchlevel\EventSourcing\CommandBus\AggregateHandlerProvider;
use Patchlevel\EventSourcing\CommandBus\ChainHandlerProvider;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\HandlerProvider;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;
use Patchlevel\EventSourcing\CommandBus\ServiceHandlerProvider as CommandServiceHandlerProvider;
use Patchlevel\EventSourcing\CommandBus\SyncCommandBus;
use Patchlevel\EventSourcing\Console\Command\DatabaseCreateCommand;
use Patchlevel\EventSourcing\Console\Command\DatabaseDropCommand;
use Patchlevel\EventSourcing\Console\Command\DebugCommand;
use Patchlevel\EventSourcing\Console\Command\SchemaCreateCommand;
use Patchlevel\EventSourcing\Console\Command\SchemaDropCommand;
use Patchlevel\EventSourcing\Console\Command\SchemaUpdateCommand;
use Patchlevel\EventSourcing\Console\Command\ShowAggregateCommand;
use Patchlevel\EventSourcing\Console\Command\ShowCommand;
use Patchlevel\EventSourcing\Console\Command\StoreMigrateCommand;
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
use Patchlevel\EventSourcing\Console\DoctrineHelper;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;
use Patchlevel\EventSourcing\DecisionModel\DecisionFactory;
use Patchlevel\EventSourcing\DecisionModel\DecisionParameterResolver;
use Patchlevel\EventSourcing\DecisionModel\EventAppender;
use Patchlevel\EventSourcing\DecisionModel\StoreEventAppender;
use Patchlevel\EventSourcing\EventBus\AttributeListenerProvider;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\EventBus\DefaultConsumer;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;
use Patchlevel\EventSourcing\EventBus\EventBus;
use Patchlevel\EventSourcing\EventBus\ListenerProvider;
use Patchlevel\EventSourcing\Message\Decorator\ChainMessageDecorator;
use Patchlevel\EventSourcing\Message\Decorator\EventTagDecorator;
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataAwareMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AttributeAggregateRootRegistryFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\Psr16AggregateRootMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\Psr16AggregateRootRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Event\EventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\EventRegistry;
use Patchlevel\EventSourcing\Metadata\Event\Psr16EventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\Psr16EventRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistry;
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\AttributeSubscriberMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\Psr16SubscriberMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadataFactory;
use Patchlevel\EventSourcing\Projection\ProjectionBuilder;
use Patchlevel\EventSourcing\Projection\StoreProjectionBuilder;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\QueryBus\ServiceHandlerProvider;
use Patchlevel\EventSourcing\QueryBus\SyncQueryBus;
use Patchlevel\EventSourcing\Repository\DefaultRepositoryManager;
use Patchlevel\EventSourcing\Repository\MessageDecorator\SplitStreamDecorator;
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Schema\ChainDoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaDirector;
use Patchlevel\EventSourcing\Schema\SchemaDirector;
use Patchlevel\EventSourcing\Serializer\AttributeEventTagExtractor;
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Serializer\Encoder\Encoder;
use Patchlevel\EventSourcing\Serializer\Encoder\JsonEncoder;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Serializer\EventTagExtractor;
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\EventSourcing\Snapshot\SnapshotStore;
use Patchlevel\EventSourcing\Store\AppendStore;
use Patchlevel\EventSourcing\Store\Dbal\PostgreSQLPlatformMiddleware;
use Patchlevel\EventSourcing\Store\InMemoryStore;
use Patchlevel\EventSourcing\Store\ReadOnlyStore;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\StreamDoctrineDbalStore;
use Patchlevel\EventSourcing\Store\TaggableDoctrineDbalStore;
use Patchlevel\EventSourcing\Subscription\Cleanup\Cleaner;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DbalCleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;
use Patchlevel\EventSourcing\Subscription\Engine\CatchUpSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnSubscriptionRemoved;
use Patchlevel\EventSourcing\Subscription\Engine\EventFilteredStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\Listener\RemoveSubscriptionStreamListener;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\StoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\ThrowOnErrorSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Repository\RunSubscriptionEngineRepositoryManager;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\NoRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Store\InMemorySubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\EventArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\EventEmitterResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\LookupResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\MessageArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\RecordedOnArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscriber\SubscriberAccessorRepository;
use Patchlevel\Hydrator\CoreExtension;
use Patchlevel\Hydrator\Extension;
use Patchlevel\Hydrator\Extension\Cryptography\BaseCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\Cryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\CryptographyExtension;
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;
use Patchlevel\Hydrator\Extension\Lifecycle\LifecycleExtension;
use Patchlevel\Hydrator\Extension\Upcast\Upcaster;
use Patchlevel\Hydrator\Extension\Upcast\UpcastExtension;
use Patchlevel\Hydrator\Guesser\Guesser;
use Patchlevel\Hydrator\Hydrator;
use Patchlevel\Hydrator\StackHydratorBuilder;
use Patchlevel\LaravelEventSourcing\Console\CacheClearCommand;
use Patchlevel\LaravelEventSourcing\Console\CacheCommand;
use Patchlevel\LaravelEventSourcing\Cryptography\IlluminateCipherKeyStore;
use Patchlevel\LaravelEventSourcing\Middleware\AutoSetupMiddleware;
use Patchlevel\LaravelEventSourcing\Middleware\EventSourcingMiddleware;
use Patchlevel\LaravelEventSourcing\Middleware\SubscriptionRebuildAfterFileChangeMiddleware;
use Patchlevel\LaravelEventSourcing\Store\StreamIlluminateStore;
use Patchlevel\LaravelEventSourcing\Store\TaggableIlluminateStore;
use Patchlevel\LaravelEventSourcing\Subscription\Cleanup\Illuminate\IlluminateCleanupTaskHandler;
use Patchlevel\LaravelEventSourcing\Subscription\StaticInMemorySubscriptionStoreFactory;
use Patchlevel\LaravelEventSourcing\Subscription\Store\IlluminateSubscriptionStore;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function app;
use function array_filter;
use function array_key_exists;
use function config;
use function config_path;
use function database_path;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;
use function str_starts_with;

class EventSourcingServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        EventMetadataFactory::class => AttributeEventMetadataFactory::class,
        Encoder::class => JsonEncoder::class,
        MessageHeaderRegistryFactory::class => AttributeMessageHeaderRegistryFactory::class,
        AggregateRootMetadataFactory::class => AggregateRootMetadataAwareMetadataFactory::class,
        SubscriberMetadataFactory::class => AttributeSubscriberMetadataFactory::class,
        EventTagExtractor::class => AttributeEventTagExtractor::class,
    ];

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/event-sourcing.php' => config_path('event-sourcing.php'),
        ], 'patchlevel-config');

        $this->publishesMigrations([
            __DIR__ . '/../database/migrations/' => database_path('migrations'),
        ], 'patchlevel-migrations');

        if (!$this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            ShowCommand::class,
            ShowAggregateCommand::class,
            WatchCommand::class,
            DebugCommand::class,
            SubscriptionSetupCommand::class,
            SubscriptionBootCommand::class,
            SubscriptionRunCommand::class,
            SubscriptionTeardownCommand::class,
            SubscriptionRemoveCommand::class,
            SubscriptionStatusCommand::class,
            SubscriptionPauseCommand::class,
            SubscriptionReactivateCommand::class,
            SubscriptionRefreshCommand::class,
            StoreMigrateCommand::class,
            CacheCommand::class,
            CacheClearCommand::class,
        ]);

        if (config('event-sourcing.connection.type') === 'dbal') {
            $this->commands([
                DatabaseCreateCommand::class,
                DatabaseDropCommand::class,
                SchemaCreateCommand::class,
                SchemaUpdateCommand::class,
                SchemaDropCommand::class,
            ]);
        }

        if (!config('event-sourcing.cache.enabled')) {
            return;
        }

        $this->optimizes(
            optimize: 'event-sourcing:cache',
            clear: 'event-sourcing:cache:clear',
            key: 'event-sourcing',
        );
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/event-sourcing.php', 'event-sourcing');
        $this->assertNoRemovedConfig();

        $this->registerCache();
        $this->registerHydrator();
        $this->registerSerializer();
        $this->registerMessageDecorator();
        $this->registerCommandBus();
        $this->registerEventBus();
        $this->registerQueryBus();
        $this->registerConnection();
        $this->registerStore();
        $this->registerDecisionModel();
        $this->registerSnapshots();
        $this->registerAggregates();
        $this->registerDebugCommands();
        // add maybe telescope integration?
        $this->registerClock();
        $this->registerSchema();
        $this->registerMessageLoader();
        $this->registerSubscription();
        // do we want to add doctrine migrations?
        // $this->registerValueResolver(); in symf bundle we have an id route resolver - this seems not easy possible
        $this->registerStoreMigration();
    }

    /**
     * A config that was published for 1.x may still contain options that no longer have an effect.
     * Ignoring these would store sensitive data unencrypted or skip upcasters without any notice.
     */
    private function assertNoRemovedConfig(): void
    {
        if (config('event-sourcing.cryptography.enabled')) {
            throw new InvalidArgumentException(
                'The config "event-sourcing.cryptography" has been removed. Use "event-sourcing.hydrator.cryptography" instead.',
            );
        }

        if (config('event-sourcing.upcaster')) {
            throw new InvalidArgumentException(
                'The config "event-sourcing.upcaster" has been removed. Use "event-sourcing.hydrator.upcasters" instead.',
            );
        }
    }

    /**
     * The laravel cache repository is a psr-16 cache, so it can be handed to the caching factories
     * of the library as is. The metadata factories are decorated instead of rebound, because they
     * are registered through the `$singletons` property, which is applied after `register()`.
     */
    private function registerCache(): void
    {
        $this->app->singleton('event_sourcing.cache', static function () {
            /** @var string|null $store */
            $store = config('event-sourcing.cache.store');

            return Cache::store($store);
        });

        if (!config('event-sourcing.cache.enabled')) {
            return;
        }

        $this->app->extend(
            EventMetadataFactory::class,
            static fn (EventMetadataFactory $factory) => new Psr16EventMetadataFactory(
                $factory,
                app('event_sourcing.cache'),
            ),
        );

        $this->app->extend(
            AggregateRootMetadataFactory::class,
            static fn (AggregateRootMetadataFactory $factory) => new Psr16AggregateRootMetadataFactory(
                $factory,
                app('event_sourcing.cache'),
            ),
        );

        $this->app->extend(
            SubscriberMetadataFactory::class,
            static fn (SubscriberMetadataFactory $factory) => new Psr16SubscriberMetadataFactory(
                $factory,
                app('event_sourcing.cache'),
            ),
        );
    }

    private function registerCommandBus(): void
    {
        if (!config('event-sourcing.command_bus.enabled')) {
            return;
        }

        /** @var list<class-string> $handlers */
        $handlers = config('event-sourcing.command_bus.handlers') ?? [];
        $this->app->tag($handlers, ['event_sourcing.command_handler']);

        $this->app->singleton(HandlerProvider::class, static fn ($app) => new ChainHandlerProvider([
            app(AggregateHandlerProvider::class),
            new CommandServiceHandlerProvider(
                $app->tagged('event_sourcing.command_handler'),
                config('event-sourcing.dcb.enabled') ? new DecisionParameterResolver(app(DecisionFactory::class)) : null,
            ),
        ]));

        $this->app->singleton(
            CommandBus::class,
            static fn () => new InstantRetryCommandBus(
                new SyncCommandBus(app(HandlerProvider::class)),
                config('event-sourcing.command_bus.instant_retry.max_retries'),
                config('event-sourcing.command_bus.instant_retry.exceptions'),
            ),
        );
    }

    private function registerQueryBus(): void
    {
        if (!config('event-sourcing.query_bus.enabled')) {
            return;
        }

        /** @var list<class-string> $handlers */
        $handlers = config('event-sourcing.query_bus.handlers') ?? [];
        $this->app->tag($handlers, ['event_sourcing.query_handler']);

        $this->app->singleton(
            QueryBus::class,
            static fn ($app) => new SyncQueryBus(
                new ServiceHandlerProvider([
                    ...$app->tagged('event_sourcing.subscriber'),
                    ...$app->tagged('event_sourcing.query_handler'),
                ]),
                app('log'),
            ),
        );
    }

    private function registerConnection(): void
    {
        /** @var string $type */
        $type = config('event-sourcing.connection.type');
        $provideDedicatedConnection = (bool)config('event-sourcing.connection.provide_dedicated_connection');

        if ($type === 'dbal') {
            /** @param list<Middleware> $middlewares */
            $createConnection = static function (array $middlewares): DbalConnection {
                $configuration = (new DbalConfiguration())->setMiddlewares($middlewares);

                $url = config('event-sourcing.connection.url');

                if (is_string($url)) {
                    return DriverManager::getConnection(
                        (new DsnParser())->parse($url),
                        $configuration,
                    );
                }

                /** @var array<string, array{url: string|null, driver: string, database?: string|null, username?: string|null, password?: string|null, host?: string|null, port?: int|null}> $connections */
                $connections = config('database.connections');

                /** @var string $connectionKey */
                $connectionKey = config('event-sourcing.connection.connection');

                if (!array_key_exists($connectionKey, $connections)) {
                    throw new InvalidArgumentException(sprintf('Connection "%s" not found', $connectionKey));
                }

                $connectionParams = $connections[$connectionKey];

                if ($connectionParams['url'] ?? false) {
                    return DriverManager::getConnection(
                        (new DsnParser())->parse($connectionParams['url']),
                        $configuration,
                    );
                }

                /** @var 'pdo_mysql'|'pdo_pgsql'|'pdo_sqlite' $driver */
                $driver = match ($connectionParams['driver']) {
                    'mysql', 'mariadb' => 'pdo_mysql',
                    'pgsql' => 'pdo_pgsql',
                    'sqlite' => 'pdo_sqlite',
                    default => $connectionParams['driver'],
                };

                return DriverManager::getConnection(
                    array_filter(
                        [
                            'driver' => $driver,
                            'dbname' => $connectionParams['database'] ?? null,
                            'path' => $connectionParams['database'] ?? null,
                            'user' => $connectionParams['username'] ?? null,
                            'password' => $connectionParams['password'] ?? null,
                            'host' => $connectionParams['host'] ?? null,
                            'port' => $connectionParams['port'] ?? null,
                        ],
                        static fn (mixed $value) => $value !== null,
                    ),
                    $configuration,
                );
            };

            $usesTaggableStore = config('event-sourcing.store.type') === 'dbal_taggable' || (
                config('event-sourcing.store.migrate_to_new_store.enabled')
                && config('event-sourcing.store.migrate_to_new_store.type') === 'dbal_taggable'
            );

            // the taggable store needs the platform middleware to create a gin index for the tags on postgres
            $middlewares = $usesTaggableStore ? [new PostgreSQLPlatformMiddleware()] : [];

            $connectionCreationCallback = static fn () => $createConnection($middlewares);
            $publicConnectionCreationCallback = static fn () => $createConnection([]);
        } elseif ($type === 'illuminate') {
            $connectionCreationCallback = static fn () => DB::connection();

            if ($provideDedicatedConnection) {
                $base = config('database.connections.' . config('database.default'));
                Config::set('database.connections.event_sourcing_public', $base);
                DB::purge('event_sourcing_public');
            }

            $publicConnectionCreationCallback = static fn () => DB::connection('event_sourcing_public');
        } else {
            throw new InvalidArgumentException(sprintf('Unknown connection type "%s"', $type));
        }

        // the generic ids are always available, the type specific one only for the active type
        $this->app->singleton('event_sourcing.connection', $connectionCreationCallback);
        $this->app->alias('event_sourcing.connection', sprintf('event_sourcing.%s_connection', $type));

        if (!$provideDedicatedConnection) {
            return;
        }

        $this->app->singleton('event_sourcing.public_connection', $publicConnectionCreationCallback);
        $this->app->alias('event_sourcing.public_connection', sprintf('event_sourcing.%s_public_connection', $type));
    }

    private function registerStore(): void
    {
        $this->app->singleton(Store::class, static function () {
            /** @var string $type */
            $type = config('event-sourcing.store.type');

            if ($type === 'custom') {
                if (config('event-sourcing.store.read_only')) {
                    throw new InvalidArgumentException('Custom store type does not support read only');
                }

                /** @var string $service */
                $service = config('event-sourcing.store.service');

                return app($service);
            }

            /** @var array<string, mixed> $options */
            $options = config('event-sourcing.store.options');
            $store = self::createStore($type, $options);

            if (!config('event-sourcing.store.read_only')) {
                return $store;
            }

            if ($type === 'in_memory') {
                throw new InvalidArgumentException('In memory store type does not support read only');
            }

            if ($store instanceof AppendStore) {
                throw new InvalidArgumentException('Taggable store type does not support read only');
            }

            return new ReadOnlyStore($store, app('log'));
        });

        /** @var string $type */
        $type = config('event-sourcing.store.type');

        if (!str_starts_with($type, 'dbal_')) {
            return;
        }

        $this->app->tag(Store::class, ['event_sourcing.doctrine_schema_configurator']);
    }

    /** @param array<string, mixed> $options */
    private static function createStore(string $type, array $options): Store
    {
        return match ($type) {
            'in_memory' => new InMemoryStore(
                [],
                app(EventRegistry::class),
                app('event_sourcing.clock'),
            ),
            'dbal_stream' => new StreamDoctrineDbalStore(
                app('event_sourcing.connection'),
                app(EventSerializer::class),
                app(HeadersSerializer::class),
                app('event_sourcing.clock'),
                $options,
            ),
            'dbal_taggable' => new TaggableDoctrineDbalStore(
                app('event_sourcing.connection'),
                app(EventSerializer::class),
                app(EventRegistry::class),
                app(HeadersSerializer::class),
                app('event_sourcing.clock'),
                $options,
            ),
            'illuminate_stream' => new StreamIlluminateStore(
                app('event_sourcing.connection'),
                app(EventSerializer::class),
                app(HeadersSerializer::class),
                app('event_sourcing.clock'),
                $options,
            ),
            'illuminate_taggable' => new TaggableIlluminateStore(
                app('event_sourcing.connection'),
                app(EventSerializer::class),
                app(EventRegistry::class),
                app(HeadersSerializer::class),
                app('event_sourcing.clock'),
                $options,
            ),
            default => throw new InvalidArgumentException(sprintf('Unknown store type "%s"', $type)),
        };
    }

    private function registerDecisionModel(): void
    {
        if (!config('event-sourcing.dcb.enabled')) {
            return;
        }

        if (in_array(config('event-sourcing.store.type'), ['dbal_stream', 'illuminate_stream'], true)) {
            throw new InvalidArgumentException(
                'The config "event-sourcing.dcb" requires a store with tag support, e.g. "illuminate_taggable".',
            );
        }

        $this->app->singleton(AppendStore::class, static function () {
            $store = app(Store::class);

            if (!$store instanceof AppendStore) {
                throw new InvalidArgumentException(sprintf(
                    'The config "event-sourcing.dcb" requires a store that implements "%s".',
                    AppendStore::class,
                ));
            }

            return $store;
        });

        $this->app->singleton(EventAppender::class, static function () {
            /** @var string $defaultStreamName */
            $defaultStreamName = config('event-sourcing.store.options.default_stream_name') ?? 'main';

            return new StoreEventAppender(
                app(AppendStore::class),
                app(EventTagExtractor::class),
                $defaultStreamName,
                self::customMessageDecorator(),
            );
        });

        $this->app->singleton(
            DecisionFactory::class,
            static fn () => new DecisionFactory(app(AppendStore::class), app(EventAppender::class)),
        );

        $this->app->singleton(
            ProjectionBuilder::class,
            static fn () => new StoreProjectionBuilder(app(AppendStore::class)),
        );
    }

    private function registerSerializer(): void
    {
        $this->app->singleton(EventRegistry::class, static function () {
            /** @var list<string> $paths */
            $paths = config('event-sourcing.events');

            $factory = new AttributeEventRegistryFactory();

            if (config('event-sourcing.cache.enabled')) {
                return (new Psr16EventRegistryFactory($factory, app('event_sourcing.cache')))->create($paths);
            }

            return $factory->create($paths);
        });

        $this->app->singleton(EventSerializer::class, static function () {
            return new DefaultEventSerializer(
                app(EventRegistry::class),
                app(Hydrator::class),
                app(Encoder::class),
            );
        });

        $this->app->singleton(MessageHeaderRegistry::class, static function () {
            return (new AttributeMessageHeaderRegistryFactory())->create(config('event-sourcing.headers'));
        });

        $this->app->singleton(HeadersSerializer::class, static function () {
            return new DefaultHeadersSerializer(
                app(MessageHeaderRegistry::class),
                app(Hydrator::class),
                app(Encoder::class),
            );
        });
    }

    private function registerHydrator(): void
    {
        $this->app->singleton(CoreExtension::class);
        $this->app->tag(CoreExtension::class, ['event_sourcing.hydrator.extension']);

        if (config('event-sourcing.hydrator.cryptography.enabled')) {
            $this->registerHydratorCryptography();
        }

        if (config('event-sourcing.hydrator.lifecycle.enabled')) {
            $this->app->singleton(LifecycleExtension::class);
            $this->app->tag(LifecycleExtension::class, ['event_sourcing.hydrator.extension']);
        }

        /** @var list<class-string<Upcaster>> $beforeEncoding */
        $beforeEncoding = config('event-sourcing.hydrator.upcasters.before_encoding', []);
        $this->app->tag($beforeEncoding, ['event_sourcing.hydrator.upcaster.before_encoding']);

        /** @var list<class-string<Upcaster>> $beforeTransform */
        $beforeTransform = config('event-sourcing.hydrator.upcasters.before_transform', []);
        $this->app->tag($beforeTransform, ['event_sourcing.hydrator.upcaster.before_transform']);

        $this->app->singleton(UpcastExtension::class, static function () {
            /** @var list<Upcaster> $beforeEncoding */
            $beforeEncoding = [...app()->tagged('event_sourcing.hydrator.upcaster.before_encoding')];

            /** @var list<Upcaster> $beforeTransform */
            $beforeTransform = [...app()->tagged('event_sourcing.hydrator.upcaster.before_transform')];

            return new UpcastExtension($beforeEncoding, $beforeTransform);
        });
        $this->app->tag(UpcastExtension::class, ['event_sourcing.hydrator.extension']);

        /** @var list<class-string<Guesser>> $guessers */
        $guessers = config('event-sourcing.hydrator.guessers');

        if ($guessers !== []) {
            $this->app->tag($guessers, ['event_sourcing.hydrator.guesser']);
        }

        /** @var list<class-string<Extension>> $extensions */
        $extensions = config('event-sourcing.hydrator.extensions');

        if ($extensions !== []) {
            $this->app->tag($extensions, ['event_sourcing.hydrator.extension']);
        }

        $this->app->singleton(StackHydratorBuilder::class, static function () {
            $builder = (new StackHydratorBuilder())
                ->enableDefaultLazy(config('event-sourcing.hydrator.default_lazy'));

            if (config('event-sourcing.cache.enabled')) {
                $builder->setCache(app('event_sourcing.cache'));
            }

            /** @var Extension $extension */
            foreach (app()->tagged('event_sourcing.hydrator.extension') as $extension) {
                $builder->useExtension($extension);
            }

            /** @var Guesser $guesser */
            foreach (app()->tagged('event_sourcing.hydrator.guesser') as $guesser) {
                $builder->addGuesser($guesser);
            }

            return $builder;
        });

        $this->app->singleton(Hydrator::class, static fn () => app(StackHydratorBuilder::class)->build());
    }

    private function registerHydratorCryptography(): void
    {
        /** @var string $tableName */
        $tableName = config('event-sourcing.hydrator.cryptography.options.table_name') ?? 'cryptography_keys';

        $storeType = config('event-sourcing.hydrator.cryptography.store');

        if ($storeType === 'dbal') {
            $storeCallback = static fn () => new DoctrineCipherKeyStore(
                app('event_sourcing.connection'),
                $tableName,
            );
        } elseif ($storeType === 'illuminate') {
            $storeCallback = static fn () => new IlluminateCipherKeyStore(
                app('event_sourcing.connection'),
                $tableName,
            );
        } else {
            throw new InvalidArgumentException('Hydrator cryptography store type is unknown.');
        }

        $this->app->singleton(CipherKeyStore::class, $storeCallback);

        if ($storeType === 'dbal') {
            $this->app->tag(CipherKeyStore::class, ['event_sourcing.doctrine_schema_configurator']);
        }

        $this->app->singleton(
            Cryptographer::class,
            static fn () => BaseCryptographer::createWithOpenssl(
                app(CipherKeyStore::class),
                config('event-sourcing.hydrator.cryptography.algorithm'),
            ),
        );

        $this->app->singleton(
            CryptographyExtension::class,
            static fn () => new CryptographyExtension(
                app(Cryptographer::class),
            ),
        );

        $this->app->tag(CryptographyExtension::class, ['event_sourcing.hydrator.extension']);
    }

    private function registerClock(): void
    {
        $this->app->singleton('event_sourcing.clock', static function () {
            $freeze = config('event-sourcing.clock.freeze');

            if ($freeze !== null) {
                return new FrozenClock(new DateTimeImmutable($freeze));
            }

            $service = config('event-sourcing.clock.service');

            if ($service !== null) {
                return app($service);
            }

            return new SystemClock();
        });
    }

    private function registerAggregates(): void
    {
        $this->app->singleton(AggregateRootRegistry::class, static function () {
            /** @var list<string> $paths */
            $paths = config('event-sourcing.aggregates');

            $factory = new AttributeAggregateRootRegistryFactory();

            if (config('event-sourcing.cache.enabled')) {
                return (new Psr16AggregateRootRegistryFactory($factory, app('event_sourcing.cache')))->create($paths);
            }

            return $factory->create($paths);
        });

        $this->app->singleton(RepositoryManager::class, static function () {
            return new DefaultRepositoryManager(
                app(AggregateRootRegistry::class),
                app(Store::class),
                config('event-sourcing.event_bus.enabled') ? app(EventBus::class) : null,
                app(SnapshotStore::class),
                app(MessageDecorator::class),
                app('event_sourcing.clock'),
                app(AggregateRootMetadataFactory::class),
                app('log'),
            );
        });
    }

    private function registerSchema(): void
    {
        if (config('event-sourcing.connection.type') !== 'dbal') {
            return;
        }

        $this->app->singleton(DoctrineSchemaConfigurator::class, function () {
            return new ChainDoctrineSchemaConfigurator(
                $this->app->tagged('event_sourcing.doctrine_schema_configurator'),
            );
        });

        $this->app->singleton(SchemaDirector::class, static function () {
            return new DoctrineSchemaDirector(
                app('event_sourcing.connection'),
                app(DoctrineSchemaConfigurator::class),
            );
        });

        $this->app->singleton(DatabaseCreateCommand::class, static function () {
            return new DatabaseCreateCommand(
                app('event_sourcing.connection'),
                new DoctrineHelper(),
            );
        });

        $this->app->singleton(DatabaseDropCommand::class, static function () {
            return new DatabaseDropCommand(
                app('event_sourcing.connection'),
                new DoctrineHelper(),
            );
        });

        $this->app->singleton(SchemaCreateCommand::class, static function () {
            return new SchemaCreateCommand(
                app(SchemaDirector::class),
            );
        });

        $this->app->singleton(SchemaUpdateCommand::class, static function () {
            return new SchemaUpdateCommand(
                app(SchemaDirector::class),
            );
        });

        $this->app->singleton(SchemaDropCommand::class, static function () {
            return new SchemaDropCommand(
                app(SchemaDirector::class),
            );
        });
    }

    private function registerDebugCommands(): void
    {
        $this->app->singleton(ShowCommand::class, static function () {
            return new ShowCommand(
                app(Store::class),
                app(EventSerializer::class),
                app(HeadersSerializer::class),
            );
        });

        $this->app->singleton(ShowAggregateCommand::class, static function () {
            return new ShowAggregateCommand(
                app(Store::class),
                app(EventSerializer::class),
                app(HeadersSerializer::class),
                app(AggregateRootRegistry::class),
                app(AggregateRootMetadataFactory::class),
            );
        });

        $this->app->singleton(WatchCommand::class, static function () {
            return new WatchCommand(
                app(Store::class),
                app(EventSerializer::class),
                app(HeadersSerializer::class),
            );
        });

        $this->app->singleton(DebugCommand::class, static function () {
            return new DebugCommand(
                app(AggregateRootRegistry::class),
                app(EventRegistry::class),
                app(SubscriberAccessorRepository::class),
            );
        });
    }

    private function registerMessageDecorator(): void
    {
        /** @var class-string $class */
        foreach (config('event-sourcing.message_decorator') as $class) {
            $this->app->tag($class, 'event_sourcing.message_decorator');
        }

        $this->app->singleton(SplitStreamDecorator::class, static function () {
            return new SplitStreamDecorator(
                app(EventMetadataFactory::class),
            );
        });

        $this->app->singleton(
            EventTagDecorator::class,
            static fn () => new EventTagDecorator(app(EventTagExtractor::class)),
        );

        $this->app->singleton(MessageDecorator::class, static function () {
            // events saved by aggregates need tags to be found by the dynamic consistency boundary
            $tagEvents = config('event-sourcing.dcb.enabled')
                || in_array(config('event-sourcing.store.type'), ['dbal_taggable', 'illuminate_taggable'], true);

            $decorators = [app(SplitStreamDecorator::class)];

            if ($tagEvents) {
                $decorators[] = app(EventTagDecorator::class);
            }

            return new ChainMessageDecorator([...$decorators, self::customMessageDecorator()]);
        });
    }

    /**
     * The decorators for the write paths besides the repository. The built-in decorators are left out there: a
     * stream is only split by a repository, and the events of a decision are tagged by the appender.
     */
    private static function customMessageDecorator(): MessageDecorator
    {
        return new ChainMessageDecorator(app()->tagged('event_sourcing.message_decorator'));
    }

    private function registerEventBus(): void
    {
        if (!config('event-sourcing.event_bus.enabled')) {
            return;
        }

        /** @var class-string $class */
        foreach (config('event-sourcing.listeners') as $class) {
            $this->app->tag($class, 'event_sourcing.listener');
        }

        $this->app->singleton(ListenerProvider::class, function () {
            return new AttributeListenerProvider(
                $this->app->tagged('event_sourcing.listener'),
            );
        });

        $this->app->singleton(Consumer::class, static function () {
            return new DefaultConsumer(
                app(ListenerProvider::class),
                app('log'),
            );
        });

        $this->app->singleton(EventBus::class, static function () {
            return new DefaultEventBus(
                app(Consumer::class),
                app('log'),
            );
        });
    }

    private function registerSnapshots(): void
    {
        $this->app->singleton(SnapshotStore::class, static function () {
            return new DefaultSnapshotStore(
                new LaravelSnapshotAdapterRepository(),
                app(Hydrator::class),
                app(AggregateRootMetadataFactory::class),
            );
        });
    }

    private function registerMessageLoader(): void
    {
        $gapDetection = config('event-sourcing.subscription.gap_detection.enabled');

        if (config('event-sourcing.subscription.event_filtered_message_loader.enabled')) {
            if ($gapDetection) {
                throw new InvalidArgumentException(
                    'The config "event-sourcing.subscription.gap_detection" and "event-sourcing.subscription.event_filtered_message_loader" can not be combined.',
                );
            }

            $this->app->singleton(MessageLoader::class, static function () {
                return new EventFilteredStoreMessageLoader(
                    app(Store::class),
                    app(EventMetadataFactory::class),
                    app(SubscriberAccessorRepository::class),
                );
            });

            return;
        }

        if ($gapDetection) {
            $this->app->singleton(MessageLoader::class, static function () {
                return new GapResolverStoreMessageLoader(
                    app(Store::class),
                    app('event_sourcing.clock'),
                    config('event-sourcing.subscription.gap_detection.retries_in_ms', [0, 5, 50, 500]),
                    new DateInterval(config('event-sourcing.subscription.gap_detection.detection_window', 'PT5M')),
                );
            });

            return;
        }

        $this->app->singleton(MessageLoader::class, static function () {
            return new StoreMessageLoader(app(Store::class));
        });
    }

    private function registerSubscription(): void
    {
        /** @var class-string $class */
        foreach (config('event-sourcing.subscribers') as $class) {
            $this->app->tag($class, 'event_sourcing.subscriber');
        }

        if (config('event-sourcing.subscription.retry_strategy') && config('event-sourcing.subscription.retry_strategies')) {
            throw new InvalidArgumentException('Cannot use "retry_strategies" and "retry_strategy" at the same time. Use only "retry_strategies".');
        }

        $strategies = [];

        if (config('event-sourcing.subscription.retry_strategy')) {
            $strategies['default'] = new ClockBasedRetryStrategy(
                app('event_sourcing.clock'),
                config('event-sourcing.subscription.retry_strategy.base_delay') ?? ClockBasedRetryStrategy::DEFAULT_BASE_DELAY,
                config('event-sourcing.subscription.retry_strategy.delay_factor') ?? ClockBasedRetryStrategy::DEFAULT_DELAY_FACTOR,
                config('event-sourcing.subscription.retry_strategy.max_attempts') ?? ClockBasedRetryStrategy::DEFAULT_MAX_ATTEMPTS,
            );
            $strategies['no_retry'] = new NoRetryStrategy();
        }

        foreach (config('event-sourcing.subscription.retry_strategies') ?? [] as $name => $config) {
            if ($config['type'] === 'custom') {
                $strategies[$name] = app($config['service']);

                continue;
            }

            if ($config['type'] === 'clock_based') {
                $strategies[$name] = new ClockBasedRetryStrategy(
                    app('event_sourcing.clock'),
                    $config['options']['base_delay'] ?? 5,
                    $config['options']['delay_factor'] ?? 2,
                    $config['options']['max_attempts'] ?? 5,
                );

                continue;
            }

            if ($config['type'] === 'no_retry') {
                $strategies[$name] = new NoRetryStrategy();

                continue;
            }

            throw new InvalidArgumentException(sprintf('Unknown retry strategy type "%s"', $config['type']));
        }

        $this->app->singleton(
            RetryStrategyRepository::class,
            static fn () => new RetryStrategyRepository(
                $strategies,
                config('event-sourcing.subscription.default_retry_strategy'),
            ),
        );

        $subscriptionStoreType = config('event-sourcing.subscription.store.type');

        if ($subscriptionStoreType === 'custom') {
            if (config('event-sourcing.subscription.store.service') === null) {
                throw new InvalidArgumentException('Custom subscription store type requires a service');
            }

            $storeCallback = static fn () => app(config('event-sourcing.subscription.store.service'));
        } elseif ($subscriptionStoreType === 'in_memory') {
            $storeCallback = static fn () => new InMemorySubscriptionStore([], app('event_sourcing.clock'));
        } elseif ($subscriptionStoreType === 'static_in_memory') {
            $storeCallback = static fn () => StaticInMemorySubscriptionStoreFactory::create();
        } elseif ($subscriptionStoreType === 'dbal') {
            $storeCallback = static fn () => new DoctrineSubscriptionStore(
                app('event_sourcing.connection'),
                app('event_sourcing.clock'),
                config('event-sourcing.subscription.store.options.table_name'),
            );
        } elseif ($subscriptionStoreType === 'illuminate') {
            $storeCallback = static fn () => new IlluminateSubscriptionStore(
                app('event_sourcing.connection'),
                app('event_sourcing.clock'),
                config('event-sourcing.subscription.store.options.table_name'),
            );
        } else {
            throw new InvalidArgumentException('Subscription store type is unknown.');
        }

        $this->app->singleton(SubscriptionStore::class, $storeCallback);

        if ($subscriptionStoreType === 'dbal') {
            $this->app->tag(SubscriptionStore::class, ['event_sourcing.doctrine_schema_configurator']);
        }

        $this->registerCleaner();

        $this->app->tag(
            [
                LookupResolver::class,
                RecordedOnArgumentResolver::class,
                EventArgumentResolver::class,
                MessageArgumentResolver::class,
            ],
            'event_sourcing.argument_resolver',
        );

        /** @var class-string $class */
        foreach (config('event-sourcing.argument_resolvers') as $class) {
            $this->app->tag($class, 'event_sourcing.argument_resolver');
        }

        $eventEmitter = (bool)config('event-sourcing.subscription.event_emitter.enabled');

        if ($eventEmitter) {
            if (config('event-sourcing.store.read_only')) {
                throw new InvalidArgumentException(
                    'The config "event-sourcing.subscription.event_emitter" does not support a read only store.',
                );
            }

            $this->app->singleton(
                EventEmitterResolver::class,
                static fn () => new EventEmitterResolver(app(Store::class), self::customMessageDecorator()),
            );
            $this->app->tag(EventEmitterResolver::class, ['event_sourcing.argument_resolver']);
        }

        $this->app->singleton('event_sourcing.subscription.event_dispatcher', static function () use ($eventEmitter) {
            $eventDispatcher = new EventDispatcher();

            if ($eventEmitter) {
                $eventDispatcher->addListener(
                    OnSubscriptionRemoved::class,
                    new RemoveSubscriptionStreamListener(app(Store::class), app('log')),
                );
            }

            return $eventDispatcher;
        });

        $this->app->singleton(SubscriberAccessorRepository::class, function () {
            return new MetadataSubscriberAccessorRepository(
                $this->app->tagged('event_sourcing.subscriber'),
                app(SubscriberMetadataFactory::class),
            );
        });

        $this->app->singleton(SubscriptionEngine::class, function () {
            return new DefaultSubscriptionEngine(
                app(MessageLoader::class),
                app(SubscriptionStore::class),
                app(SubscriberAccessorRepository::class),
                app(RetryStrategyRepository::class),
                app('log'),
                app(Cleaner::class),
                app('event_sourcing.subscription.event_dispatcher'),
                $this->app->tagged('event_sourcing.argument_resolver'),
            );
        });

        if ($this->optionEnabled('event-sourcing.subscription.throw_on_error')) {
            $this->app->extend(SubscriptionEngine::class, static function (SubscriptionEngine $engine) {
                return new ThrowOnErrorSubscriptionEngine($engine);
            });
        }

        if ($this->optionEnabled('event-sourcing.subscription.catch_up')) {
            $this->app->extend(SubscriptionEngine::class, static function (SubscriptionEngine $engine) {
                return new CatchUpSubscriptionEngine($engine, config('event-sourcing.subscription.catch_up.limit'));
            });
        }

        if (config('event-sourcing.subscription.run_after_aggregate_save.enabled')) {
            $this->app->extend(RepositoryManager::class, static function (RepositoryManager $manager) {
                return new RunSubscriptionEngineRepositoryManager(
                    $manager,
                    app(SubscriptionEngine::class),
                    config('event-sourcing.subscription.run_after_aggregate_save.ids'),
                    config('event-sourcing.subscription.run_after_aggregate_save.groups'),
                    config('event-sourcing.subscription.run_after_aggregate_save.limit'),
                );
            });
        }

        $this->app->singleton(AutoSetupMiddleware::class, static function () {
            return new AutoSetupMiddleware(
                app(SubscriptionEngine::class),
                config('event-sourcing.subscription.auto_setup.ids'),
                config('event-sourcing.subscription.auto_setup.groups'),
            );
        });

        $this->app->singleton(SubscriptionRebuildAfterFileChangeMiddleware::class, function () {
            return new SubscriptionRebuildAfterFileChangeMiddleware(
                app(SubscriptionEngine::class),
                $this->app->tagged('event_sourcing.subscriber'),
                app(SubscriberMetadataFactory::class),
            );
        });

        $this->app->singleton(EventSourcingMiddleware::class, static function () {
            $autoSetup = config('event-sourcing.subscription.auto_setup.enabled');

            // a deployment changes the modification time of every file, which would rebuild
            // all projections within a web request. so this is never done in production.
            $rebuildAfterFileChange = config('event-sourcing.subscription.rebuild_after_file_change.enabled')
                && !app()->isProduction();

            return new EventSourcingMiddleware(
                $autoSetup ? app(AutoSetupMiddleware::class) : null,
                $rebuildAfterFileChange ? app(SubscriptionRebuildAfterFileChangeMiddleware::class) : null,
            );
        });

        $this->app->singleton(
            SubscriptionSetupCommand::class,
            static fn () => new SubscriptionSetupCommand(
                app(SubscriptionEngine::class),
            ),
        );

        $this->app->singleton(
            SubscriptionBootCommand::class,
            static fn () => new SubscriptionBootCommand(
                app(SubscriptionEngine::class),
            ),
        );

        $this->app->singleton(
            SubscriptionRunCommand::class,
            static fn () => new SubscriptionRunCommand(
                app(SubscriptionEngine::class),
                app(Store::class),
            ),
        );

        $this->app->singleton(
            SubscriptionTeardownCommand::class,
            static fn () => new SubscriptionTeardownCommand(
                app(SubscriptionEngine::class),
            ),
        );

        $this->app->singleton(
            SubscriptionRemoveCommand::class,
            static fn () => new SubscriptionRemoveCommand(
                app(SubscriptionEngine::class),
            ),
        );

        $this->app->singleton(
            SubscriptionStatusCommand::class,
            static fn () => new SubscriptionStatusCommand(
                app(SubscriptionEngine::class),
            ),
        );

        $this->app->singleton(
            SubscriptionPauseCommand::class,
            static fn () => new SubscriptionPauseCommand(
                app(SubscriptionEngine::class),
            ),
        );

        $this->app->singleton(
            SubscriptionReactivateCommand::class,
            static fn () => new SubscriptionReactivateCommand(app(SubscriptionEngine::class)),
        );

        $this->app->singleton(
            SubscriptionRefreshCommand::class,
            static fn () => new SubscriptionRefreshCommand(app(SubscriptionEngine::class)),
        );
    }

    /**
     * Reads an "enabled" flag from an option that is configured as an array.
     * Older published configs may still hold a plain bool, so both shapes are accepted.
     */
    private function optionEnabled(string $key): bool
    {
        $value = config($key);

        if (is_array($value)) {
            return (bool)($value['enabled'] ?? false);
        }

        return (bool)$value;
    }

    private function registerCleaner(): void
    {
        if (config('event-sourcing.connection.type') === 'dbal') {
            $this->app->singleton(
                DbalCleanupTaskHandler::class,
                static fn () => new DbalCleanupTaskHandler(app('event_sourcing.connection')),
            );

            $this->app->tag(DbalCleanupTaskHandler::class, ['event_sourcing.cleanup_task_handler']);
        } else {
            $this->app->singleton(
                IlluminateCleanupTaskHandler::class,
                static fn () => new IlluminateCleanupTaskHandler(app('db')),
            );

            $this->app->tag(IlluminateCleanupTaskHandler::class, ['event_sourcing.cleanup_task_handler']);
        }

        /** @var class-string $class */
        foreach (config('event-sourcing.subscription.cleanup_task_handlers') ?? [] as $class) {
            $this->app->tag($class, 'event_sourcing.cleanup_task_handler');
        }

        $this->app->singleton(Cleaner::class, function () {
            return new DefaultCleaner(
                $this->app->tagged('event_sourcing.cleanup_task_handler'),
            );
        });
    }

    private function registerStoreMigration(): void
    {
        if (!config('event-sourcing.store.migrate_to_new_store.enabled')) {
            return;
        }

        $id = 'event_sourcing.store.new_store';

        foreach (config('event-sourcing.store.migrate_to_new_store.translators') as $class) {
            $this->app->tag($class, 'event_sourcing.translator');
        }

        /** @var string $storeType */
        $storeType = config('event-sourcing.store.migrate_to_new_store.type');
        if ($storeType === 'custom') {
            if (config('event-sourcing.store.migrate_to_new_store.service') === null) {
                throw new InvalidArgumentException('Custom store type requires a service');
            }

            $this->app->singleton($id, static fn () => app(config('event-sourcing.store.migrate_to_new_store.service')));
        } else {
            $this->app->singleton($id, static function () use ($storeType) {
                /** @var array<string, mixed> $options */
                $options = config('event-sourcing.store.migrate_to_new_store.options');

                return self::createStore($storeType, $options);
            });
        }

        if (str_starts_with($storeType, 'dbal_')) {
            $this->app->tag($id, ['event_sourcing.doctrine_schema_configurator']);
        }

        $this->app->singleton(
            StoreMigrateCommand::class,
            static fn ($app) => new StoreMigrateCommand(
                app(Store::class),
                app($id),
                $app->tagged('event_sourcing.translator'),
            ),
        );
    }
}
