<?php

use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Store\AppendConditionNotMet;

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
    | dbal_stream: Store events in a single table with a stream id using dbal.
    | illuminate_stream (default, based on dbal_stream): Store events in a single table with a stream id using illuminate.
    | dbal_taggable, illuminate_taggable: Like the stream stores, but also store the tags of the events.
    | These are required for the dynamic consistency boundary and need the "tags" column of the migration.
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
    | Dynamic Consistency Boundary (experimental)
    |--------------------------------------------------------------------------
    |
    | Here you can enable the decision model. Your command handlers can then
    | read projections and append events with a decision.
    | It requires a store with tag support, e.g. "illuminate_taggable".
    |
    */
    'dcb' => [
        'enabled' => false,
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
        // only loads the events the subscribers are interested in, can not be combined with 'gap_detection'
        'event_filtered_message_loader' => [
            'enabled' => false,
        ],
        // allows subscribers to emit events into their own stream
        'event_emitter' => [
            'enabled' => false,
        ],
        'cleanup_task_handlers' => [
            // App\Subscription\Cleanup\YourCleanupTaskHandler::class
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Hydrator
    |--------------------------------------------------------------------------
    |
    | The hydrator is built from extensions: cryptography and lifecycle are
    | shipped and can be enabled below, your own extensions are listed under
    | "extensions" or tagged with "event_sourcing.hydrator.extension".
    |
    | Upcasters convert the stored data of old events. "before_encoding" gets the
    | raw stored payload, "before_transform" the already decrypted one.
    |
    | List your own guessers under "guessers" or tag them
    | with "event_sourcing.hydrator.guesser".
    |
    */
    'hydrator' => [
        'default_lazy' => false,
        'extensions' => [
            // App\Hydrator\YourExtension::class
        ],
        'guessers' => [
            // App\Hydrator\YourGuesser::class
        ],
        'upcasters' => [
            'before_encoding' => [],
            'before_transform' => [
                // App\Upcaster\YourUpcaster::class
            ],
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
    | Aggregates are registered automatically, other services with handlers are listed
    | under "handlers" or tagged with "event_sourcing.command_handler".
    |
    */
    'command_bus' => [
        'enabled' => true,
        'handlers' => [
            // App\CommandHandler\YourCommandHandler::class
        ],
        'instant_retry' => [
            'max_retries' => 3,
            'exceptions' => [
                AggregateOutdated::class,
                AppendConditionNotMet::class,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | QueryBus
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the query bus.
    | Subscribers are registered automatically, other services with handlers are listed
    | under "handlers" or tagged with "event_sourcing.query_handler".
    |
    */
    'query_bus' => [
        'enabled' => true,
        'handlers' => [
            // App\QueryHandler\YourQueryHandler::class
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | EventBus
    |--------------------------------------------------------------------------
    |
    | Here you can enable or disable the event bus.
    | The subscription engine is highly recommended to use instead of the event bus.
    |
    */
    'event_bus' => [
        'enabled' => false,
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
    | Message Decorator: Message Decorators are used to decorate messages.
    | Listener: Listeners are used to listen to events in the event bus.
    | Subscriber: Subscribers are used to subscribe to events for subscription engine.
    | Argument Resolver: Argument Resolvers are used to resolve arguments for subscribers.
    |
    */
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
