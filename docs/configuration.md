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
- `dbal_stream`
- `dbal_aggregate` *(deprecated)*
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

For the `illuminate_stream`, `dbal_aggregate` and `dbal_stream` store types you can activate the read only mode.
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
You can define translators to translate the old events to the new store.
Here is an example for a migration from `dbal_aggregate` to `dbal_stream`.

```php
use Patchlevel\EventSourcing\Message\Translator\AggregateToStreamHeaderTranslator;

return [
    'store' => [
        'type' => 'dbal_aggregate',
        'read_only' => true,
        'options' => ['table_name' => 'old_store'],
        'migrate_to_new_store' => [
            'enabled' => true,
            'type' => 'dbal_stream',
            'options' => ['table_name' => 'my_stream_store'],
            'translators' => [
                AggregateToStreamHeaderTranslator::class,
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
    'command_bus' => ['enabled' => true],
];
```
:::note
You can find out more about the command bus and the aggregate handlers [here](/docs/event-sourcing/latest/command-bus).
:::

### Patchlevel (Default) Command Bus

By default our own synchronous command bus is used. It resolves the aggregate handlers itself
and handles every command in the current process.

```php
return [
    'command_bus' => [
        'enabled' => true,
        'type' => 'default',
    ],
];
```
### Queued Commands

Commands can also be handled in the background by a [laravel queue worker](https://laravel.com/docs/queues).
Enable the queue and mark the commands that should be queued with `Illuminate\Contracts\Queue\ShouldQueue`.

```php
return [
    'command_bus' => [
        'enabled' => true,
        'queue' => [
            'enabled' => true,
            'connection' => 'redis',
            'queue' => 'commands',
        ],
    ],
];
```
```php
namespace App\Profile\Domain\Command;

use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\Attribute\Id;

final class ChangeName implements ShouldQueue
{
    public function __construct(
        #[Id]
        public readonly ProfileId $id,
        public readonly string $name,
    ) {
    }
}
```
You still dispatch the command with our command bus. A queued command is wrapped in a job and pushed to the queue,
every other command is handled in the current process like before. The handler is looked up before the command is
pushed, so a command without a handler is reported right away and does not end up as a failed job.

The job is handled by the usual laravel worker, which hands the command to our synchronous command bus.

```bash
php artisan queue:work redis --queue=commands
```
The aggregate handlers are not registered on the laravel bus, so commands, queries and events never share one handler
map. This also means that `Bus::dispatch()` and the `Dispatchable` trait do not reach your aggregates.

:::warning
A queued command is transported with the php serializer, like every other laravel job,
so the command and everything it holds has to be serializable.
:::

:::note
The [instant retry](#instant-retry) does not apply to queued commands. It only prevents the race in a synchronous
process, a queue has better options for that: configure the retries and failures of the job with `--tries` and
`--backoff` or on the command.
:::

The command is configured like any other laravel job, its options win over the config and the worker.

```php
namespace App\Profile\Domain\Command;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Patchlevel\EventSourcing\Attribute\Id;

final class ChangeEmail implements ShouldQueueAfterCommit, ShouldBeEncrypted
{
    public string $queue = 'profile';
    public int $tries = 3;

    public function __construct(
        #[Id]
        public readonly ProfileId $id,
        public readonly string $email,
    ) {
    }
}
```
Supported are `connection`, `queue`, `delay`, `tries`, `backoff`, `maxExceptions`, `timeout`, `failOnTimeout`,
`retryUntil`, `afterCommit` and `middleware`, as a property, as a method or as an attribute like `#[Tries(3)]`
where laravel allows it, and the interfaces `ShouldQueueAfterCommit` and `ShouldBeEncrypted`.
`ShouldBeUnique` is not supported.

:::warning
These names are reserved for the options on a queued command, so don't use them for the data of the command.
:::

The queue is only available for the default command bus.

#### Repeated Commands

A queue delivers a job at least once, so a queued command can be handled more than once. This happens if something fails
after the events were stored: the worker is killed before it removes the job, or a synchronous listener or subscriber
throws an exception. The job is then retried if `tries` allows it, or later by hand with `php artisan queue:retry`,
and the events are recorded again.

If this is a problem for a command, give it a unique reference and let the aggregate ignore the ones it already knows.

```php
namespace App\Account\Domain;

use App\Account\Domain\Command\Deposit;
use App\Account\Domain\Event\MoneyDeposited;
use Patchlevel\EventSourcing\Attribute\Aggregate;
use Patchlevel\EventSourcing\Attribute\Apply;
use Patchlevel\EventSourcing\Attribute\Handle;
use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\LaravelEventSourcing\AggregateRoot;

#[Aggregate('account')]
final class Account extends AggregateRoot
{
    #[Id]
    private AccountId $id;
    /** @var array<string, true> */
    private array $references = [];

    #[Handle]
    public function deposit(Deposit $command): void
    {
        if (isset($this->references[$command->reference])) {
            return;
        }

        $this->recordThat(new MoneyDeposited($this->id, $command->amount, $command->reference));
    }

    #[Apply]
    protected function applyMoneyDeposited(MoneyDeposited $event): void
    {
        $this->references[$event->reference] = true;
    }
}
```
#### Commands in a Transaction

With the `database` queue connection the job is written with the same database connection as the events, so both are
stored or rolled back together. With any other queue connection, e.g. `redis` or `sqs`, the job is pushed right away,
even if your database transaction is still open. The worker can then handle the command before the transaction is
committed and does not find the aggregate, and it handles the command even if the transaction is rolled back.

If you dispatch commands within a transaction, let laravel push the job after the commit. Either for a single command
with `ShouldQueueAfterCommit`, or for all jobs of the queue connection in `config/queue.php`:

```php
return [
    'connections' => [
        'redis' => [
            'driver' => 'redis',
            'after_commit' => true,
        ],
    ],
];
```
#### Multiple Workers

If multiple workers handle commands for the same aggregate at the same time, only one of them can store its events.
The others fail with `AggregateOutdated`. Nothing was stored in this case, so they can safely be retried.
Set `tries` and `backoff` for these commands, the worker tries a job only once by default.

:::tip
With many commands for the same aggregate you can also put them on a queue of their own that is handled by a single
worker, then there is no conflict between them.
:::

### Custom Command Bus

You can also provide your own command bus. The service has to implement
`Patchlevel\EventSourcing\CommandBus\CommandBus`.

```php
use App\CommandBus\MyCommandBus;

return [
    'command_bus' => [
        'enabled' => true,
        'type' => 'custom',
        'service' => MyCommandBus::class,
    ],
];
```
### Instant Retry

You can define the default instant retry configuration for the command bus.
This will be used if you don't define a retry configuration for a specific command.
It only applies to commands that are handled in the current process, not to [queued commands](#queued-commands).

```php
use Patchlevel\EventSourcing\Repository\AggregateOutdated;

return [
    'command_bus' => [
        'enabled' => true,
        'instant_retry' => [
            'max_retries' => 3,
            'exceptions' => [
                AggregateOutdated::class,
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
    'query_bus' => ['enabled' => true],
];
```
:::note
You can find out more about the query bus [here](/docs/event-sourcing/latest/query-bus).
:::

### Patchlevel (Default) Query Bus

By default our own synchronous query bus is used. A query always needs its result,
so it is always handled in the current process.

```php
return [
    'query_bus' => [
        'enabled' => true,
        'type' => 'default',
    ],
];
```
### Custom Query Bus

The service has to implement `Patchlevel\EventSourcing\QueryBus\QueryBus`.

```php
use App\QueryBus\MyQueryBus;

return [
    'query_bus' => [
        'enabled' => true,
        'type' => 'custom',
        'service' => MyQueryBus::class,
    ],
];
```
## Event Bus

:::warning
Use the [subscription engine](/docs/event-sourcing/latest/subscription) to react to events, not the event bus.
Every subscription remembers its position in the event store: no event is lost, a failed subscriber is retried
and a new subscriber catches up from the first event. The event bus offers none of that.
It is disabled by default and only still part of the library, because many know the concept from elsewhere.
:::

If you want to use it anyway, you can enable the event bus.
The listeners are then called synchronously, right after the events were stored.

```php
return [
    'event_bus' => ['enabled' => true],
];
```
:::note
Default is the patchlevel [event bus](/docs/event-sourcing/latest/event-bus).
:::

### Patchlevel (Default) Event Bus

Our own event bus calls the listeners that are marked with the `#[Subscribe]` attribute.

```php
return [
    'event_bus' => [
        'enabled' => true,
        'type' => 'default',
    ],
];
```
### Laravel Event Bus

You can also push the messages through the laravel event dispatcher.

```php
return [
    'event_bus' => [
        'enabled' => true,
        'type' => 'illuminate',
    ],
];
```
Since the event bus was replaced, our own attributes no longer work. The message is dispatched
under the name of the concrete event class, so you can listen for the event you care about and
still get the message with all its headers.

```php
use Illuminate\Support\Facades\Event;
use Patchlevel\EventSourcing\Message\Message;

Event::listen(
    ProfileCreated::class,
    static function (ProfileCreated $event, Message $message): void {
        // ...
    },
);
```
### Queued Listeners

A listener that implements `Illuminate\Contracts\Queue\ShouldQueue` is handled by a worker, like every other
[queued laravel listener](https://laravel.com/docs/events#queued-event-listeners). The other listeners of the same
event are still called in the current process.

```php
namespace App\Profile\Listener;

use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\Message\Message;

final class SendWelcomeMail implements ShouldQueue
{
    public string $queue = 'mails';

    public function handle(ProfileCreated $event, Message $message): void
    {
        // ...
    }
}
```
Connection, queue, retries and failures are configured on the listener, as laravel describes it.

If the event implements `Illuminate\Contracts\Events\ShouldDispatchAfterCommit`, all its listeners are called after the
open database transaction is committed, and not at all if it is rolled back.

:::warning
The event and the message are transported with the php serializer, so your events and headers have to be
serializable.
:::

Queued listeners are fire and forget: they are pushed after the events were stored, and there is no guarantee that
they reach the queue.

* With the `database` queue connection the jobs are written with the same database connection as the events.
  Inside a transaction both are stored or rolled back together.
* With any other queue connection, e.g. `redis` or `sqs`, the event store and the queue are two separate systems.
  If pushing fails or the process dies after the events were stored, the listener is never called.
  And if you save inside a transaction that is rolled back afterwards, the listener was already queued
  for events that were never stored.

This is known as the dual write problem. The usual solution is an outbox: the messages are stored in the same
transaction as the events and a separate process pushes them to the queue afterwards. We don't ship an outbox for the
event bus on purpose, reliable delivery is the job of the bus or queue you use.

:::tip
If you need to reliably react to events, use the [subscription engine](/docs/event-sourcing/latest/subscription)
instead. The event store is the outbox there: every subscription remembers its position and continues where it
stopped, so no event is lost. If you want to hand events over to a queue, do it in a processor.
:::

### Custom Event Bus

The service has to implement `Patchlevel\EventSourcing\EventBus\EventBus`.

```php
use App\EventBus\MyEventBus;

return [
    'event_bus' => [
        'enabled' => true,
        'type' => 'custom',
        'service' => MyEventBus::class,
    ],
];
```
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

## Cryptography

You can use the library to encrypt and decrypt sensitive data.
For this you need to enable the crypto shredding.

```php
return [
    'cryptography' => [
        'enabled' => true,
        'use_encrypted_field_name' => true,
        'fallback_to_field_name' => false,
    ],
];
```
:::tip
You should activate `use_encrypted_field_name` to mark the fields that are encrypted.
That allows you later to migrate not encrypted fields to encrypted fields.
If you have already encrypted fields, you can activate `fallback_to_field_name` to use the old field name as fallback.
:::

If you want to use another algorithm, you can specify this here:

```php
return [
    'cryptography' => [
        'enabled' => true,
        'algorithm' => 'aes256',
    ],
];
```
The cipher keys are stored in the `crypto_keys` table.
You can change the store implementation and the table name:

```php
return [
    'cryptography' => [
        'enabled' => true,
        'store' => 'illuminate', // or 'dbal'
        'options' => ['table_name' => 'crypto_keys'],
    ],
];
```
:::note
You can find out more about sensitive data [here](/docs/event-sourcing/latest/personal-data).
:::

## Hydrator

You can enable the extension based hydrator, which replaces the legacy metadata hydrator.

```php
return [
    'hydrator' => ['enabled' => true],
];
```
### Default Lazy

You can enable lazy hydration by default. This means that values are only hydrated when they are accessed.

```php
return [
    'hydrator' => [
        'enabled' => true,
        'default_lazy' => true,
    ],
];
```
### Cryptography

The hydrator brings its own cryptography extension to encrypt and decrypt sensitive data.
You can enable it and optionally choose the algorithm.

```php
return [
    'hydrator' => [
        'enabled' => true,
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
        'enabled' => true,
        'cryptography' => [
            'enabled' => true,
            'store' => 'illuminate', // or 'dbal'
            'options' => ['table_name' => 'cryptography_keys'],
        ],
    ],
];
```
:::tip
If you switch from the [legacy cryptography](#cryptography), keep it enabled as well.
Data it encrypted stays readable, new data is encrypted by the extension.
:::

### Lifecycle

You can enable the lifecycle extension to run lifecycle hooks during hydration.

```php
return [
    'hydrator' => [
        'enabled' => true,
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
        'enabled' => true,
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
The legacy metadata hydrator uses your own guessers before the built-in one.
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
:::note
The extension based hydrator does not use these guessers.
Add them with an extension instead: `$builder->addGuesser(new YourGuesser())`.
:::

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