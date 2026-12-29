<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Patchlevel\EventSourcing\Attribute\BatchBegin;
use Patchlevel\EventSourcing\Attribute\BatchFlush;
use Patchlevel\EventSourcing\Attribute\BatchState;
use Patchlevel\EventSourcing\Attribute\Setup;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Attribute\Teardown;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\RunMode;


#[Subscriber('migrate', RunMode::Once)]
final class MigrateStoreSubscriber
{
    public function __construct(
        private readonly Store $targetStore,
        private readonly Connection $connection,
    ) {
    }

    #[BatchBegin]
    public function beginBatch(): MigrateStoreBatch
    {
        return new MigrateStoreBatch();
    }

    #[Subscribe('*')]
    public function handle(Message $message, #[BatchState] MigrateStoreBatch $batch): void
    {
        $batch->messages[] = $message;
    }

    #[BatchFlush(afterMessages: 10_000)]
    public function flush(MigrateStoreBatch $batch): void
    {
        $this->targetStore->save(...$batch->messages);
    }

    #[Setup]
    public function setup(): void
    {
        $this->connection->getSchemaBuilder()->create('new_eventstore', function (Blueprint $table): void {
            $table->bigInteger('id', true);
            $table->string('stream', 255);
            $table->integer('playhead')->nullable();
            $table->string('event_id', 255);
            $table->string('event_name', 255);
            $table->json('event_payload');
            $table->dateTimeTz('recorded_on');
            $table->boolean('archived')->default(false);
            $table->json('custom_headers');

            $table->unique('event_id');
            $table->unique(['stream', 'playhead']);
            $table->unique(['stream', 'playhead', 'archived']);
        });
    }

    #[Teardown]
    public function teardown(): void
    {
        $this->connection->getSchemaBuilder()->drop('new_eventstore');
    }
}
