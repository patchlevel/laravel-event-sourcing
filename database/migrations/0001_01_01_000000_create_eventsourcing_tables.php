<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_store', function (Blueprint $table) {
            $table->bigInteger('id', true);
            $table->string('stream', 255);
            $table->integer('playhead')->nullable();
            $table->string('event_id', 255);
            $table->string('event_name', 255);
            $table->jsonb('event_payload');
            $table->dateTimeTz('recorded_on');
            $table->boolean('archived')->default(false);
            $table->jsonb('custom_headers');

            // needed by the taggable store (config: store.type)
            // $table->jsonb('tags')->nullable();
            // $table->index('event_name');

            $table->unique('event_id');
            $table->unique(['stream', 'playhead']);

            if (Schema::getConnection()->getDriverName() !== 'pgsql') {
                $table->index(['stream', 'playhead', 'archived']);
            }
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            $table = Schema::getConnection()->getTablePrefix() . 'event_store';

            // loading an aggregate only reads events that are not archived
            DB::statement(sprintf(
                'CREATE INDEX %1$s_stream_playhead_active_index ON %1$s (stream, playhead) WHERE archived = false',
                $table,
            ));

            // needed by the taggable store (config: store.type)
            // DB::statement(sprintf(
            //     'CREATE INDEX %1$s_tags_gin_idx ON %1$s USING gin (tags jsonb_path_ops)',
            //     $table,
            // ));
        }

        Schema::create('subscriptions', function (Blueprint $table) {
            $this->caseSensitive($table->string('id', 255));
            $this->caseSensitive($table->string('subscriber_id', 255));
            $this->caseSensitive($table->string('partition_key', 255))->nullable();
            $table->string('group_name', 32);
            $table->string('run_mode', 16);
            $table->string('status', 32);
            $table->bigInteger('position')->nullable();
            $table->longText('error_message')->nullable();
            $table->string('error_previous_status', 32)->nullable();
            $table->json('error_context')->nullable();
            $table->integer('retry_attempt');
            $table->dateTimeTz('last_saved_at');
            $table->text('cleanup_tasks')->nullable();
            $table->index('group_name');
            $table->index('status');
            $table->index(['partition_key', 'status']);
            $table->index(['subscriber_id', 'status', 'last_saved_at']);
            $table->primary('id');
        });

        // the messages the partitions of a subscriber still have to process
        Schema::create('subscriptions_inbox', function (Blueprint $table) {
            $this->caseSensitive($table->string('subscription_id', 255));
            $table->bigInteger('message_index');
            $table->primary(['subscription_id', 'message_index']);
        });

        // needed by the cryptography extension of the hydrator (config: hydrator.cryptography)
        // Schema::create('cryptography_keys', function (Blueprint $table) {
        //     $table->string('id', 255);
        //     $table->string('subject_id', 255);
        //     $table->string('crypto_key', 255);
        //     $table->string('crypto_method', 255);
        //     $table->dateTimeTz('created_at');
        //     $table->primary('id');
        //     $table->index('subject_id');
        // });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_store');
        Schema::dropIfExists('subscriptions_inbox');
        Schema::dropIfExists('subscriptions');
        // Schema::dropIfExists('cryptography_keys');
    }

    /**
     * The default collations of MySQL and MariaDB compare ids that only differ in case as equal.
     */
    private function caseSensitive(ColumnDefinition $column): ColumnDefinition
    {
        if (!in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $column;
        }

        return $column->charset('utf8mb4')->collation('utf8mb4_bin');
    }
};
