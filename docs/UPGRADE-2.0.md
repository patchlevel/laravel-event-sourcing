---
searchable: false
---
# Upgrade 2.0

This version uses `patchlevel/event-sourcing` 4 and `patchlevel/hydrator` 2.
Read the [upgrade guide of the library](/docs/event-sourcing/latest/UPGRADE-4.0) as well,
it covers the changes to aggregates, events and subscribers.
This guide only covers the changes of the laravel integration.

## PHP

The minimum PHP version is now 8.4.

## Before you upgrade

:::danger
Data encrypted with the legacy cryptography can no longer be decrypted after the upgrade.
Do not upgrade before you have migrated your events and snapshots on 1.x.
:::

The [library documentation](https://github.com/patchlevel/event-sourcing/blob/3.24.x/docs/personal-data.md#migrate-to-the-cryptography-extension)
describes all steps. In the laravel config these options belong to them:

* `hydrator.enabled` and `hydrator.cryptography.enabled` activate the new format.
* `cryptography.enabled` has to stay active in the meantime, it keeps the old data readable.
* `store.migrate_to_new_store` configures the new table for the `event-sourcing:store:migrate` command.
  Set `keep_index` to `true` in its `options`, otherwise the positions of your subscriptions no longer match.

If you use the `dbal_aggregate` store, migrate it to `dbal_stream` with the same command.
This is only possible on 1.x too.

## Configuration

Compare your `config/event-sourcing.php` with the shipped one, or publish it again:

```bash
php artisan vendor:publish --tag patchlevel-config --force
```
### Store type

The store type `dbal_aggregate` has been removed. Use `illuminate_stream` or `dbal_stream` instead.

### Cryptography

The `cryptography` option has been removed, use `hydrator.cryptography` instead.
An exception is thrown if `cryptography.enabled` is still set, otherwise your sensitive data would be stored unencrypted.

before:

```php
return [
    'cryptography' => ['enabled' => true],
];
```
after:

```php
return [
    'hydrator' => [
        'cryptography' => ['enabled' => true],
    ],
];
```
The keys are stored in the `cryptography_keys` table, the `crypto_keys` table is no longer used.

### Hydrator

The `hydrator.enabled` option has been removed, the extension based hydrator is always used.
Your own guessers under `hydrator.guessers` are now used by it.

### Upcaster

The `upcaster` option and the `event_sourcing.upcaster` tag have been removed.
Implement `Patchlevel\Hydrator\Extension\Upcast\Upcaster` and list your upcasters under `hydrator.upcasters`.
An exception is thrown if `upcaster` still contains entries.

before:

```php
use App\Upcaster\YourUpcaster;

return [
    'upcaster' => [YourUpcaster::class],
];
```
after:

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
:::warning
Services with the tag `event_sourcing.upcaster` are ignored without an exception.
Use the tag `event_sourcing.hydrator.upcaster.before_transform` instead.
:::

### Command Bus

`Patchlevel\EventSourcing\Store\AppendConditionNotMet` has been added to the default of `command_bus.instant_retry.exceptions`.
The instant retry now applies to every command, not only to commands with the `#[InstantRetry]` attribute.
Set `exceptions` to an empty list and define the exceptions in the attribute, if you want to keep the old behavior.

### Message Decorator

The split stream decorator now runs before your own message decorators, it was the last one before.
It is no longer tagged with `event_sourcing.message_decorator`.

## Schema

### Illuminate

The `subscriptions` table has new columns and there is a new `subscriptions_inbox` table.
Stop your workers and add a migration to your application:

```php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $this->caseSensitive($table->string('subscriber_id', 255))->nullable();
            $this->caseSensitive($table->string('partition_key', 255))->nullable();
        });

        DB::table('subscriptions')->update(['subscriber_id' => DB::raw('id')]);

        Schema::table('subscriptions', function (Blueprint $table): void {
            $this->caseSensitive($table->string('id', 255))->change();
            $this->caseSensitive($table->string('subscriber_id', 255))->nullable(false)->change();
            $table->bigInteger('position')->nullable()->change();
            $table->index(['partition_key', 'status']);
            $table->index(['subscriber_id', 'status', 'last_saved_at']);
        });

        Schema::create('subscriptions_inbox', function (Blueprint $table): void {
            $this->caseSensitive($table->string('subscription_id', 255));
            $table->bigInteger('message_index');
            $table->primary(['subscription_id', 'message_index']);
        });
    }

    private function caseSensitive(ColumnDefinition $column): ColumnDefinition
    {
        if (!in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $column;
        }

        return $column->charset('utf8mb4')->collation('utf8mb4_bin');
    }
};
```
On PostgreSQL new installations also use `jsonb` columns and a partial index for the event store.
Both are optional for existing installations and rewrite or scan the whole table, so plan a maintenance window:

```php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE event_store ALTER COLUMN event_payload TYPE jsonb, ALTER COLUMN custom_headers TYPE jsonb');
        DB::statement('CREATE INDEX event_store_stream_playhead_active_index ON event_store (stream, playhead) WHERE archived = false');
        DB::statement('DROP INDEX event_store_stream_playhead_archived_index');
    }
};
```
:::warning
`jsonb` rejects strings containing the null byte (`\u0000`).
The migration fails if such a string is already stored in one of the columns.
:::

### Dbal

Update the schema with the command `event-sourcing:schema:update` or your own migrations.

## Store

### StreamIlluminateStore

`Patchlevel\LaravelEventSourcing\Store\StreamIlluminateStore` implements `Store` and `ListenableStore`
instead of the removed `StreamStore` and `SubscriptionStore` interfaces.
`load()` returns a `Patchlevel\EventSourcing\Message\Stream`,
`Patchlevel\LaravelEventSourcing\Store\StreamIlluminateStoreStream` has been removed.

The methods `supportSubscription()` and `setupSubscription()` have been removed.
On PostgreSQL the store sends the notification itself when it saves messages, a trigger is no longer necessary.
You can remove the old one:

```sql
DROP TRIGGER IF EXISTS notify_trigger ON event_store;
DROP FUNCTION IF EXISTS notify_event_store();
```
## Cipher Key Store

`Patchlevel\LaravelEventSourcing\Cryptography\ExtensionIlluminateCipherKeyStore` has been renamed to
`Patchlevel\LaravelEventSourcing\Cryptography\IlluminateCipherKeyStore`.
The legacy class with this name, which used the `crypto_keys` table, has been removed.

To delete the sensitive data of a subject, call `removeWithSubjectId()`.
`remove()` now expects the id of a single cipher key.

before:

```php
use Patchlevel\Hydrator\Cryptography\Store\CipherKeyStore;

/** @var CipherKeyStore $cipherKeyStore */
$cipherKeyStore->remove($profileId);
```
after:

```php
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;

/** @var CipherKeyStore $cipherKeyStore */
$cipherKeyStore->removeWithSubjectId($profileId);
```
## Aggregate Root

`Patchlevel\LaravelEventSourcing\AggregateRoot::load()` and `has()` now expect a
`Patchlevel\EventSourcing\Identifier\Identifier` instead of an `AggregateRootId`.
