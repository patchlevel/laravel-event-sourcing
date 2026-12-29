# Configuration

:::note
You can find out more about event sourcing in the library
[documentation](/docs/event-sourcing/latest).
This documentation is limited to the laravel integration and configuration.
:::

:::tip
We provide a [default configuration](installation.md#configuration) that should work for most projects.
:::

## Aggregate

A path must be specified for Event Sourcing to know where to look for your aggregates.
If you want you can use glob patterns to specify multiple paths.

```php
return [
    'aggregates' => [app_path()],
];
```
Or use an array to specify multiple paths.

```php
return [
    'aggregates' => [
        app_path() . 'src/Hotel/Domain',
        app_path() . 'src/Room/Domain',
    ],
];
```
:::note
The library will automatically register all classes marked with the `#[Aggregate]` attribute in the specified paths.
:::

:::tip
If you want to learn more about aggregates, read the [library documentation](/docs/event-sourcing/latest/aggregate).
:::

## Events

A path must be specified for Event Sourcing to know where to look for your events.
If you want you can use glob patterns to specify multiple paths.

```php
return [
    'events' => [app_path()],
];
```
Or use an array to specify multiple paths.

```php
return [
    'events' => [
        app_path() . 'src/Hotel/Domain/Event',
        app_path() . 'src/Room/Domain/Event',
    ],
];
```
:::tip
If you want to learn more about events, read the [library documentation](/docs/event-sourcing/latest/events).
:::

## Custom Headers

If you want to implement custom headers for your application, you must specify the
paths to look for those headers.
If you want you can use glob patterns to specify multiple paths.

```php
return [
    'headers' => [app_path()],
];
```
Or use an array to specify multiple paths.

```php
return [
    'headers' => [
        app_path() . 'src/Hotel/Domain/Header',
        app_path() . 'src/Room/Domain/Header',
    ],
];
```
:::tip
If you want to learn more about custom headers, read the [library documentation](/docs/event-sourcing/latest/message#custom-headers).
:::

## Cache

Aggregates, events and subscribers are described with attributes. That means the paths above are
scanned and the classes are reflected on every request. You can cache the result.

```php
return [
    'cache' => [
        'enabled' => true,
        'store' => 'event-sourcing',
    ],
];
```
`store` is the name of a laravel cache store from your `config/cache.php`. Leave it out to use the
default store.

:::warning
Give the cache a store of its own. Clearing it flushes the whole store, because the metadata is kept
under one key per class and those keys cannot be enumerated.
:::

Warm the cache with:

```bash
php artisan event-sourcing:cache
```
The command is also hooked into `php artisan optimize`, so a deployment that already runs that
picks it up automatically. It is only added there when the cache is enabled.

To drop the cache again:

```bash
php artisan event-sourcing:cache:clear
```
This is also run by `php artisan optimize:clear`.

:::note
The cache is only read at boot, so a deployment that changes aggregates, events or subscribers has
to clear it. Keep it disabled while developing.
:::

## Connection

By default the event store uses the laravel database connection.
You can pick which connection from `database.connections` should be used.

```php
return [
    'connection' => [
        'type' => 'illuminate',
        'connection' => env('EVENT_SOURCING_DB_CONNECTION', env('DB_CONNECTION', 'sqlite')),
    ],
];
```
Following connection types are available:

- `illuminate` *default*: uses the laravel database connection
- `dbal`: creates a dedicated doctrine dbal connection

The `dbal` type expects a connection url instead:

```php
return [
    'connection' => [
        'type' => 'dbal',
        'url' => env('EVENT_SOURCING_DB_URL'),
    ],
];
```
:::note
You can find out more about how to create a
[dbal connection](https://www.doctrine-project.org/projects/doctrine-dbal/en/latest/reference/configuration.html).
:::

:::warning
The connection type has to fit the store type.
The `illuminate_stream` store needs an `illuminate` connection,
the `dbal_*` stores need a `dbal` connection.
:::

The connection type also decides how the tables are created.
The `event-sourcing:schema:*` and `event-sourcing:database:*` commands are only registered
for the `dbal` connection type.
With `illuminate` you manage the schema with the shipped laravel migration instead.
:::tip
How to create the tables for both connection types is described in the
[installation guide](installation.md#schema).
:::

### Connection for Projections

Per default, our event sourcing connection is not available to use in your application.
But you can create a dedicated connection that you can use for your projections.

```php
return [
    'connection' => [
        'url' => env('EVENT_SOURCING_DB_URL'),
        'provide_dedicated_connection' => true,
    ],
];
```
:::warning
If you use doctrine migrations, you should exclude you projection tables from the schema generation.
The schema is managed by the subscription engine and should not be managed by doctrine.
:::

:::tip
You can autowire the connection in your services like this:

```php
use Doctrine\DBAL\Connection;
use Patchlevel\LaravelEventSourcing\Attribute\ProjectionConnection;

final class MyService
{
    public function __construct(
        #[ProjectionConnection]
        private readonly Connection $connection,
    ) {
    }
}
```
:::

## Store

The store and schema is configurable.

### Change Store type

You can change the store type of the event store.

```php
return [
    'store' => ['type' => 'dbal_stream'],
];
```
Following store types are available:

- `illuminate_stream` *default*
- `illuminate_taggable`
- `dbal_stream`
- `dbal_taggable`
- `in_memory`
- `custom`

:::note
`illuminate_stream` and `dbal_stream` use the same table layout.
They only differ in the database abstraction they build on:
`illuminate_stream` uses the laravel connection, `dbal_stream` uses doctrine dbal.
:::

:::note
If you use `custom` store type, you need to set the service id under `store.service`.
:::

### Taggable Store

:::experimental
This feature is still experimental and may change in the future.
Use it with caution.
:::

The `illuminate_taggable` and `dbal_taggable` stores also save the tags of the events.
They are required for the [dynamic consistency boundary](#dynamic-consistency-boundary).

```php
return [
    'store' => ['type' => 'illuminate_taggable'],
];
```
The store needs an additional `tags` column.
With the `illuminate` connection type, enable the commented out lines for the taggable store in the published migration.
With the `dbal` connection type, the column is part of the schema.

If you already have events, they have no tags and are not found by a decision.
Create a new table with the `tags` column, move them with the [data migration](#data-migration)
and add the tags with the `ExtractEventTagTranslator`:

```php
use Patchlevel\EventSourcing\Message\Translator\ExtractEventTagTranslator;

return [
    'store' => [
        'type' => 'illuminate_stream',
        'read_only' => true,
        'options' => ['table_name' => 'event_store'],
        'migrate_to_new_store' => [
            'enabled' => true,
            'type' => 'illuminate_taggable',
            'options' => ['table_name' => 'taggable_event_store'],
            'translators' => [ExtractEventTagTranslator::class],
        ],
    ],
];
```
:::warning
The read only mode is not supported by the taggable stores.
:::

### Change table Name

You can change the table name of the event store.

```php
return [
    'store' => [
        'type' => 'dbal_stream',
        'options' => ['table_name' => 'my_event_store'],
    ],
];
```
:::warning
With the `illuminate` connection type, the table is created by the published migration.
If you change the table name here, you have to change it in the migration as well.
:::

### Read Only Mode

For the `illuminate_stream` and `dbal_stream` store types you can activate the read only mode.
Readings are possible, but if you try to write, an exception `StoreIsReadOnly` is thrown.

```php
return [
    'store' => [
        'type' => 'dbal_stream',
        'read_only' => true,
    ],
];
```
:::tip
This is useful if you have maintenance work on the event store and you want to avoid side effects.
:::

### Data Migration

If you want to migrate from your current store to a new store, you can use the following configuration.
This registers a new store and a new cli command `event-sourcing:store:migrate`.
You can define translators to change the messages during the migration.
Here is an example that moves the events to a new table.

```php
return [
    'store' => [
        'type' => 'dbal_stream',
        'read_only' => true,
        'options' => ['table_name' => 'old_store'],
        'migrate_to_new_store' => [
            'enabled' => true,
            'type' => 'dbal_stream',
            'options' => ['table_name' => 'my_stream_store'],
            'translators' => [
                // App\Translator\YourTranslator::class
            ],
        ],
    ],
];
```
:::danger
Make sure that you use different table names for the old and new store.
Otherwise your event store will be destroyed.
:::

:::tip
Set the `read_only` flag to `true` for the old store to avoid side effects
and missing events during the migration.
:::

## Subscription

:::tip
You can find out more about subscriptions in the library
[documentation](/docs/event-sourcing/latest/subscription).
:::

### Store

You can change where the subscription engine stores its necessary information about the subscription.
Default is `illuminate`, which means it stores it in the same DB that is used by the event store.

Otherwise you can choose between the following stores:

- `illuminate` *default*
- `dbal`
- `in_memory`
- `static_in_memory`
- `custom`

```php
return [
    'subscription' => [
        'store' => [
            'type' => 'custom', // default is 'illuminate'
            'service' => 'my_subscription_store',
            'options' => ['table_name' => 'my_subscription_store'],
        ],
    ],
];
```
:::tip
You can use the `static_in_memory` store for testing, if you are using transactions to rollback changes.
:::

### Development Options

The following options are enabled by default, so you don't need a worker or any manual steps while developing:
[catch up](#catch-up), [throw on error](#throw-on-error), [run after aggregate save](#run-after-aggregate-save),
[auto setup](#auto-setup) and [rebuild after file change](#rebuild-after-file-change).

In production you should disable them and run the subscription engine with a worker instead.
Each option can be switched with an environment variable, so you only need to adjust the `.env` file of your production environment:

```bash
EVENT_SOURCING_THROW_ON_ERROR=false
EVENT_SOURCING_CATCH_UP=false
EVENT_SOURCING_RUN_AFTER_AGGREGATE_SAVE=false
EVENT_SOURCING_AUTO_SETUP=false
EVENT_SOURCING_REBUILD_AFTER_FILE_CHANGE=false
```
:::note
If you run `php artisan config:cache`, the environment variables are read when the cache is created.
:::

:::warning
[Rebuild after file change](#rebuild-after-file-change) is always disabled if the application runs in the `production` environment,
because a deployment changes the modification time of every file, which would rebuild all projections within a request.
:::

### Catch Up

If aggregates are used in the processors and new events are generated there,
then they are not part of the current subscription engine `run` and will only be processed during the next run or boot.
This is usually not a problem in prod environment because a worker is used
and these events will be processed at some point. But in testing it is not so easy.
For this reason, you can activate the `catch_up` option. For local dev this is also very handy.

```php
return [
    'subscription' => [
        'catch_up' => [
            'enabled' => true,
            'limit' => null, // define a limit to catch up only a limited number of events
        ],
    ],
];
```
### Throw on Error

You can activate the `throw_on_error` option to throw an exception if a subscription engine run has an error.
This is useful for testing and development to get direct feedback if something is wrong.

```php
return [
    'subscription' => [
        'throw_on_error' => ['enabled' => true],
    ],
];
```
:::warning
This option should not be used in production. The normal behavior is to log the error and continue.
:::

### Run After Aggregate Save

If you want to run the subscription engine after an aggregate is saved, you can activate this option.
This is useful for testing and development, so you don't have to run a worker to process the events.

```php
return [
    'subscription' => [
        'run_after_aggregate_save' => [
            'enabled' => true,
            'ids' => null, // limit to specific subscriptions ids
            'groups' => null, // limit to specific subscriptions groups
            'limit' => null, // limit how many events should be processed
        ],
    ],
];
```
### Auto Setup

If you want to automatically setup the subscription engine, you can activate this option.
This is useful for development, so you don't have to setup the subscription engine manually.

```php
return [
    'subscription' => [
        'auto_setup' => [
            'enabled' => true,
            'ids' => null, // limit to specific subscriptions ids
            'groups' => null, // limit to specific subscriptions groups
        ],
    ],
];
```
:::note
This works only before each http requests and not if you use the console commands.
:::

### Rebuild After File Change

If you want to rebuild the subscription engine after a file change, you can activate this option.
This is also useful for development, so you don't have to rebuild the projections manually.
It is always disabled in the `production` environment, see [development options](#development-options).

```php
return [
    'subscription' => [
        'rebuild_after_file_change' => ['enabled' => true],
    ],
];
```
:::note
This works only before each http requests and not if you use the console commands.
:::

:::tip
This is using the cache system to store the latest file change time. You can change the cache pool with the `cache_pool` option.
:::

### Event Emitter

A subscriber can emit its own events. Enable the event emitter to inject it into your subscribers.

```php
return [
    'subscription' => [
        'event_emitter' => ['enabled' => true],
    ],
];
```
The events are saved in the stream `subscription_<subscriber id>`.
The stream is deleted when the subscription is removed.

:::note
You can find out more about the event emitter [here](/docs/event-sourcing/latest/subscription#event-emitter-resolver).
:::

### Event Filtered Message Loader

By default, the subscription engine loads all events, even if no subscriber is interested in them.
With this option only the relevant events are loaded.

```php
return [
    'subscription' => [
        'gap_detection' => ['enabled' => false],
        'event_filtered_message_loader' => ['enabled' => true],
    ],
];
```
:::warning
The event filtered message loader can not be combined with the gap detection, which is enabled by default.
:::

### Gap Detection

Depending on the database you are using for the eventstore it may be happening that your subscriptions are skipping some
events. This is due to how auto-increments work in these databases in combination with e.g. longer open transactions.
Even when not working with longer open transactions, this may occur if load is high on the database. We already have a
locking mechanism in place to prevent this behavior which throttles write speed. Gap Detection operates differently, it
checks if a gap between the last message handled and the current message is present. If so it waits a reasonable amount
of time and re-fetches the message. This results in slower updates for the subscriptions but creates more resilience.

```php
return [
    'subscription' => [
        'gap_detection' => ['enabled' => true],
    ],
];
```
:::note
For more context you can read more about this in [this issue](https://github.com/patchlevel/event-sourcing/issues/727#issuecomment-2757297536).
:::

:::tip
You can use both techniques locking and gap detecion to mitigate gaps happening in the subscriptions.
:::

You can also define how often the gap detection should re-check the gap and how long it should wait, in this example we
instantly retry the first time, then we wait 500ms and after that we check a last time after 1 second.

```php
return [
    'subscription' => [
        'gap_detection' => [
            'enabled' => true,
            'retries_in_ms' => [0, 5, 50, 500],
        ],
    ],
];
```
Another config option is to define the detection window. The option defines the timeframe from now if we should check
for a gap. It's defined as an [DateInterval](https://www.php.net/manual/en/class.dateinterval.php) so you need to
provide a valid `string` for it.

```php
return [
    'subscription' => [
        'gap_detection' => [
            'enabled' => true,
            'detection_window' => 'PT5M',
        ],
    ],
];
```
## Command Bus

You can enable the command bus integration to use your aggregates as command handlers.

```php
return [
    'subscription' => [
        'command_bus' => ['enabled' => true],
    ],
];
```
For now, we *do not* provide a laravel/queue integration, but we are open for suggestions.

:::note
You can find out more about the command bus and the aggregate handlers [here](/docs/event-sourcing/latest/command-bus).
:::

### Command Handlers

Aggregates are registered automatically. List other services with command handlers under `handlers`
or tag them with `event_sourcing.command_handler`.

```php
return [
    'command_bus' => [
        'enabled' => true,
        'handlers' => [
            // App\CommandHandler\YourCommandHandler::class
        ],
    ],
];
```
### Instant Retry

You can define the default instant retry configuration for the command bus.
This will be used if you don't define a retry configuration for a specific command.

```php
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Store\AppendConditionNotMet;

return [
    'command_bus' => [
        'enabled' => true,
        'instant_retry' => [
            'max_retries' => 3,
            'exceptions' => [
                AggregateOutdated::class,
                AppendConditionNotMet::class,
            ],
        ],
    ],
];
```
:::note
You can find out more about instant retry [here](/docs/event-sourcing/latest/command-bus#instant-retry).
:::

## Query Bus

You can enable the query bus integration to use queries to retrieve data from your system.

```php
return [
    'subscription' => [
        'query_bus' => ['enabled' => true],
    ],
];
```
For now, we *do not* provide a laravel/queue integration, but we are open for suggestions.

:::note
You can find out more about the query bus [here](/docs/event-sourcing/latest/query-bus).
:::

### Query Handlers

Subscribers are registered automatically. List other services with query handlers under `handlers`
or tag them with `event_sourcing.query_handler`.

```php
return [
    'query_bus' => [
        'enabled' => true,
        'handlers' => [
            // App\QueryHandler\YourQueryHandler::class
        ],
    ],
];
```
## Dynamic Consistency Boundary

:::experimental
This feature is still experimental and may change in the future.
Use it with caution.
:::

With the dynamic consistency boundary, a command handler reads its state from projections
and appends events with a decision, without an aggregate.
It requires a [taggable store](#taggable-store).

```php
return [
    'store' => ['type' => 'illuminate_taggable'],
    'dcb' => ['enabled' => true],
    'command_bus' => [
        'handlers' => [
            // App\CommandHandler\YourCommandHandler::class
        ],
    ],
];
```
The command bus passes a `Decision` to every handler parameter with this type.
Outside of the command bus you can inject the `DecisionFactory`.

:::note
You can find out more about the dynamic consistency boundary [here](/docs/event-sourcing/latest/dynamic-consistency-boundary).
:::

## Event Bus

You can enable the event bus to listen for events and messages synchronously.
The subscription engine is highly recommended to use instead of the event bus.

```php
return [
    'subscription' => [
        'event_bus' => ['enabled' => true],
    ],
];
```
:::note
Default is the patchlevel [event bus](/docs/event-sourcing/latest/event-bus).
:::

## Snapshot

You only need to tell the aggregate that it should use this snapshot store.

```php
namespace App\Profile\Domain;

use Patchlevel\EventSourcing\Aggregate\BasicAggregateRoot;
use Patchlevel\EventSourcing\Attribute\Aggregate;
use Patchlevel\EventSourcing\Attribute\Snapshot;

#[Aggregate(name: 'profile')]
#[Snapshot('default')]
final class Profile extends BasicAggregateRoot
{
    // ...
}
```
:::note
You can find out more about snapshots [here](/docs/event-sourcing/latest/snapshots).
:::

## Hydrator

The hydrator converts events and snapshots to arrays and back. It is built from extensions.

### Default Lazy

You can enable lazy hydration by default. This means that values are only hydrated when they are accessed.

```php
return [
    'hydrator' => ['default_lazy' => true],
];
```
### Cryptography

The hydrator brings its own cryptography extension to encrypt and decrypt sensitive data.
You can enable it and optionally choose the algorithm.

```php
return [
    'hydrator' => [
        'cryptography' => [
            'enabled' => true,
            'algorithm' => 'aes-128-gcm',
        ],
    ],
];
```
The cipher keys are stored in the `cryptography_keys` table.
The published migration contains this table commented out, uncomment it before you run the migration.
You can change the store implementation and the table name:

```php
return [
    'hydrator' => [
        'cryptography' => [
            'enabled' => true,
            'store' => 'illuminate', // or 'dbal'
            'options' => ['table_name' => 'cryptography_keys'],
        ],
    ],
];
```
:::note
You can find out more about sensitive data [here](/docs/event-sourcing/latest/sensitive-data).
:::

### Upcasting

Upcasters convert the stored data of old events. They have to implement `Patchlevel\Hydrator\Extension\Upcast\Upcaster`.

```php
use App\Upcaster\YourUpcaster;

return [
    'hydrator' => [
        'upcasters' => [
            'before_encoding' => [],
            'before_transform' => [YourUpcaster::class],
        ],
    ],
];
```
Upcasters under `before_transform` get the decrypted data, this is the right place for most of them.
Upcasters under `before_encoding` get the data as it is stored, so sensitive data is still encrypted.

Alternatively you can tag them in a service provider:

```php
$this->app->tag(YourUpcaster::class, ['event_sourcing.hydrator.upcaster.before_transform']);
```
### Lifecycle

You can enable the lifecycle extension to run lifecycle hooks during hydration.

```php
return [
    'hydrator' => [
        'lifecycle' => ['enabled' => true],
    ],
];
```
### Custom Extensions

You can add your own extensions. They have to implement `Patchlevel\Hydrator\Extension`.

```php
use App\Hydrator\YourExtension;

return [
    'hydrator' => [
        'extensions' => [YourExtension::class],
    ],
];
```
Alternatively you can tag them in a service provider:

```php
$this->app->tag(YourExtension::class, ['event_sourcing.hydrator.extension']);
```
### Custom Guessers

A guesser picks a normalizer for a property without a normalizer attribute.
Your own guessers are used before the built-in one.
They have to implement `Patchlevel\Hydrator\Guesser\Guesser`.

```php
use App\Hydrator\YourGuesser;

return [
    'hydrator' => [
        'guessers' => [YourGuesser::class],
    ],
];
```
Alternatively you can tag them in a service provider:

```php
$this->app->tag(YourGuesser::class, ['event_sourcing.hydrator.guesser']);
```
## Clock

The clock is used to return the current time as `DateTimeImmutable`.

### Freeze Clock

You can freeze the clock for testing purposes:

```php
return [
    'clock' => ['freeze' => '2020-01-01 22:00:00'],
];
```
:::note
If freeze is not set, then the system clock is used.
:::

### PSR-20

You can also use your own implementation of your choice.
They only have to implement the interface of the [psr-20](https://www.php-fig.org/psr/psr-20/).
You can then specify this service here:

```php
return [
    'clock' => ['service' => 'my_own_clock_service_id'],
];
```