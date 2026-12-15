<?php

use Patchlevel\EventSourcing\Repository\AggregateOutdated;

return [
    /*
    |--------------------------------------------------------------------------
    | Connection
    |--------------------------------------------------------------------------
    |
    | The dbal connection configuration for the event store.
    | Default is the default database connection,
    | that is configured in the laravel database configuration.
    |
    */
    'connection' => [
        'type' => 'illuminate',
        'url' => env('EVENT_SOURCING_DB_URL'),
        'connection' => env(
            'EVENT_SOURCING_DB_CONNECTION',
            env('DB_CONNECTION', 'sqlite')
        ),
        'provide_dedicated_connection' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    |
    | Here you can configure the event store.
    | You can choose between different types of stores.
    | dbal_aggregate (legacy): Store events in a single table with the aggregate and aggregate id.
    | dbal_stream: Store events in a single table with a stream id using dbal.
    | illuminate_stream (default, based on dbal_stream): Store events in a single table with a stream id using illuminate.
    | in_memory: Store events in memory.
    | custom: Use a custom store, you need to provide a service.
    |
    */
    'store' => [
        'type' => 'illuminate_stream',
        'service' => null,
        'options' => [
            'table_name' => 'event_store',
        ],
        'read_only' => false,

        /*
        | Here you can configure the migration options for the event store.
        | If you enable this option you can use our migration services for a smooth migration.
        | You can specify which translators should be used for the migration process and also
        | to which store you want to migrate.
        | The same store types as above are available.
        */
        'migrate_to_new_store' => [
            'enabled' => false,
            'type' => '',
            'service' => null,
            'options' => [],
            'translators' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Events, Aggregates, Headers
    |--------------------------------------------------------------------------
    |
    | Here you can define the paths where the package should look for
    | events, aggregates and headers.
    |
    */
    'events' => [app_path()],
    'aggregates' => [app_path()],
    'headers' => [app_path()],

    /*
    |--------------------------------------------------------------------------
    | Cache
    |--------------------------------------------------------------------------
    |
    | Events, aggregates and subscribers are described with attributes, so the
    | paths above are scanned and the classes are reflected on every request.
    | Here you can cache the result.
    |
    | Warm the cache with `php artisan event-sourcing:cache`, which also runs
    | as part of `php artisan optimize`, and drop it again with
    | `php artisan event-sourcing:cache:clear`.
    |
    | Point this at a cache store of its own: clearing flushes the whole store.
    |
    */
    'cache' => [
        'enabled' => env('EVENT_SOURCING_CACHE', false),
        'store' => env('EVENT_SOURCING_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscription
    |--------------------------------------------------------------------------
    |
    | Here you can configure the subscription.
    | The subscription engine is default in pseudo sync mode,
    | which is meant for development and testing.
    | You can change it to full async mode,
    | by setting 'subscription.run_after_aggregate_save.enabled' to false.
    | In this case you need to use the `event-sourcing:subscription:run` command.
    | You should also disable 'subscription.catch_up'
    | and 'subscription.throw_on_error'.
    |
    | These development options can be switched per environment in your .env file.
    | In production, you should set them to false:
    |
    | EVENT_SOURCING_THROW_ON_ERROR=false
    | EVENT_SOURCING_CATCH_UP=false
    | EVENT_SOURCING_RUN_AFTER_AGGREGATE_SAVE=false
    | EVENT_SOURCING_AUTO_SETUP=false
    | EVENT_SOURCING_REBUILD_AFTER_FILE_CHANGE=false
    |
    | 'rebuild_after_file_change' is always disabled in the production environment.
    |
    */
    'subscription' => [
        'throw_on_error' => [
            'enabled' => env('EVENT_SOURCING_THROW_ON_ERROR', true),
        ],
        'catch_up' => [
            'enabled' => env('EVENT_SOURCING_CATCH_UP', true),
            'limit' => null,
        ],
        'retry_strategies' => [
            'default' => [
                'type' => 'clock_based',
                'options' => [
                    'base_delay' => 5,
                    'delay_factor' => 2,
                    'max_attempts' => 5,
                ],
            ],
            'no_retry' => [
                'type' => 'no_retry',
            ],
        ],
        'default_retry_strategy' => 'default',
        'store' => [
            'type' => 'illuminate',
            'service' => null,
            'options' => [
                'table_name' => 'subscriptions',
            ],
        ],
        'run_after_aggregate_save' => [
            'enabled' => env('EVENT_SOURCING_RUN_AFTER_AGGREGATE_SAVE', true),
            'ids' => null,
            'groups' => null,
            'limit' => null,
        ],
        'rebuild_after_file_change' => [
            'enabled' => env('EVENT_SOURCING_REBUILD_AFTER_FILE_CHANGE', true),
        ],
        'auto_setup' => [
            'enabled' => env('EVENT_SOURCING_AUTO_SETUP', true),
            'ids' => null,
            'groups' => null,
        ],
        'gap_detection' => [
            'enabled' => true,
            'retries_in_ms' => [0, 5, 50, 500],
            'detection_window' => 'PT5M',
        ],
        'cleanup_task_handlers' => [
            // App\Subscription\Cleanup\YourCleanupTaskHandler::class
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cryptography
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the cryptography.
    | You can also define the algorithm for the cryptography.
    | It is disabled by default, because it requires the openssl extension
    | and has a performance impact due to registered listeners.
    |
    */
    'cryptography' => [
        'enabled' => false,
        'store' => 'illuminate',
        'options' => [
            'table_name' => 'crypto_keys',
        ],
        'algorithm' => 'aes256',
        'use_encrypted_field_name' => true,
        'fallback_to_field_name' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Hydrator
    |--------------------------------------------------------------------------
    |
    | Here you can enable the extension based hydrator, which replaces the
    | legacy metadata hydrator. It is built from extensions: cryptography and
    | lifecycle are shipped and can be enabled below, your own extensions are
    | listed under "extensions" or tagged with "event_sourcing.hydrator.extension".
    |
    | The cryptography extension replaces the cryptography above. If both are
    | enabled, data encrypted by the legacy cryptography stays readable.
    |
    | Your own guessers are only used by the legacy metadata hydrator, list them
    | under "guessers" or tag them with "event_sourcing.hydrator.guesser".
    | The extension based hydrator gets its guessers from extensions.
    |
    */
    'hydrator' => [
        'enabled' => false,
        'default_lazy' => false,
        'extensions' => [
            // App\Hydrator\YourExtension::class
        ],
        'guessers' => [
            // App\Hydrator\YourGuesser::class
        ],
        'cryptography' => [
            'enabled' => false,
            'store' => 'illuminate',
            'options' => [
                'table_name' => 'cryptography_keys',
            ],
            'algorithm' => 'aes-128-gcm',
        ],
        'lifecycle' => [
            'enabled' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | CommandBus
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the command bus.
    | You can also configure the command bus regarding the retries and the handlers.
    |
    | default: Our own synchronous command bus.
    | custom: Use a custom command bus, you need to provide a service.
    |
    | With the default type the commands that implement `ShouldQueue` can be pushed to a
    | laravel queue and handled by `php artisan queue:work`. All other commands are still
    | handled in the current process. The instant retry applies to both, a queued command
    | that still fails after it is retried or marked as failed by the worker.
    |
    */
    'command_bus' => [
        'enabled' => true,
        'type' => 'default',
        'service' => null,
        'queue' => [
            'enabled' => false,
            'connection' => null,
            'queue' => null,
        ],
        'instant_retry' => [
            'max_retries' => 3,
            'exceptions' => [
                AggregateOutdated::class,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | QueryBus
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the query bus.
    |
    | default: Our own synchronous query bus.
    | custom: Use a custom query bus, you need to provide a service.
    |
    */
    'query_bus' => [
        'enabled' => true,
        'type' => 'default',
        'service' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | EventBus
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the event bus.
    | The subscription engine is highly recommended to use instead of the event bus.
    |
    | default: Our own event bus, which uses the `#[Subscribe]` attribute.
    | illuminate: The laravel event dispatcher. Listeners are registered for the event class
    |   and receive the event and the message.
    | custom: Use a custom event bus, you need to provide a service.
    |
    | With the illuminate type listeners that implement `ShouldQueue` are handled by
    | `php artisan queue:work`, like every other laravel listener.
    |
    */
    'event_bus' => [
        'enabled' => false,
        'type' => 'default',
        'service' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Clock
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the freeze clock or set a custom clock.
    | This is useful for testing purposes.
    |
    */
    'clock' => [
        'freeze' => null,
        'service' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Services
    |--------------------------------------------------------------------------
    |
    | Here you can define your own services.
    |
    | Upcaster: Upcasters are used to convert old events to new events.
    | Message Decorator: Message Decorators are used to decorate messages.
    | Listener: Listeners are used to listen to events in the event bus.
    | Subscriber: Subscribers are used to subscribe to events for subscription engine.
    | Argument Resolver: Argument Resolvers are used to resolve arguments for subscribers.
    |
    */
    'upcaster' => [
        // App\Upcaster\YourUpcaster::class
    ],
    'message_decorator' => [
        // App\MessageDecorator\YourMessageDecorator::class
    ],
    'listeners' => [
        // App\Listener\YourListener::class
    ],
    'subscribers' => [
        // App\Subscribers\YourSubscriber::class
    ],
    'argument_resolvers' => [
        // App\ArgumentResolvers\YourResolver::class
    ],
];
