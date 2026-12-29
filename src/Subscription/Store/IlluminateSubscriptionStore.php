<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Subscription\Store;

use Closure;
use DateTime;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Patchlevel\EventSourcing\Clock\SystemClock;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\InboxStats;
use Patchlevel\EventSourcing\Subscription\Store\PartitionInboxStore;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionAlreadyExists;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionNotFound;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStats;
use Patchlevel\EventSourcing\Subscription\Store\TransactionCommitNotPossible;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Subscription\SubscriptionError;
use PDOException;
use Psr\Clock\ClockInterface;
use Throwable;

use function array_chunk;
use function array_map;
use function array_shift;
use function array_values;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function serialize;
use function sort;
use function sprintf;
use function unserialize;

use const JSON_THROW_ON_ERROR;

/** @phpstan-type Row = object{
 *     id: string,
 *     group_name: string,
 *     run_mode: string,
 *     position: int|string|null,
 *     status: string,
 *     error_message: string|null,
 *     error_previous_status: string|null,
 *     error_context: string|array<string, mixed>|null,
 *     retry_attempt: int|string,
 *     last_saved_at: mixed,
 *     cleanup_tasks?: string|null,
 *     subscriber_id: string,
 *     partition_key: string|null,
 * }
 */
final class IlluminateSubscriptionStore implements PartitionInboxStore
{
    use DetectsConcurrencyErrors;

    /** How many inbox rows or conditions go into one statement, far below the parameter limits of the databases. */
    private const INBOX_CHUNK = 500;

    /** How many partitions are read with one union, SQLite allows at most 500 selects. */
    private const INBOX_UNION_CHUNK = 100;

    private readonly string $inboxTableName;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly string $tableName = 'subscriptions',
        string|null $inboxTableName = null,
    ) {
        $this->inboxTableName = $inboxTableName ?? $tableName . '_inbox';
    }

    public function get(string $subscriptionId): Subscription
    {
        /** @var Row|null $result */
        $result = $this->connection->table($this->tableName)
            ->select('*')
            ->where('id', '=', $subscriptionId)
            ->first();

        if ($result === null) {
            throw new SubscriptionNotFound($subscriptionId);
        }

        return $this->createSubscription($result);
    }

    /**
     * With pendingPartitionsOnly, the main subscriptions come first, then the partitions with messages in their inbox.
     *
     * @return list<Subscription>
     */
    public function find(SubscriptionCriteria|null $criteria = null): array
    {
        $builder = $this->connection->table($this->tableName)
            ->select($this->tableName . '.*')
            ->orderBy($this->tableName . '.id');

        if ($criteria === null) {
            return $this->fetch($builder);
        }

        $this->applyCriteria($builder, $criteria);

        if (!$criteria->pendingPartitionsOnly) {
            return $this->fetch($builder);
        }

        // the inbox only holds the unprocessed messages, so the join costs as much as there is work,
        // not as many partitions as there are
        $pending = $this->connection->table($this->inboxTableName)
            ->select('subscription_id')
            ->selectRaw('MAX(message_index) AS last_index')
            ->groupBy('subscription_id');

        $partitions = (clone $builder)
            ->whereNotNull('partition_key')
            ->joinSub($pending, 'pending', function (JoinClause $join): void {
                $join->on('pending.subscription_id', '=', $this->tableName . '.id')
                    ->on('pending.last_index', '>', $this->tableName . '.position');
            });

        return [
            ...$this->fetch((clone $builder)->whereNull('partition_key')),
            ...$this->fetch($partitions),
        ];
    }

    public function stats(SubscriptionCriteria $criteria): SubscriptionStats
    {
        $builder = $this->connection->table($this->tableName)
            ->select('status')
            ->selectRaw('COUNT(*) AS number')
            ->groupBy('status');

        $this->applyCriteria($builder, $criteria);

        $status = [];

        /** @var object{status: string, number: int|string} $row */
        foreach ($builder->get() as $row) {
            $status[Status::from($row->status)->value] = (int)$row->number;
        }

        return new SubscriptionStats($status);
    }

    /**
     * @param non-empty-list<string> $ids
     *
     * @return list<Subscription>
     */
    public function claim(array $ids, SubscriptionCriteria $criteria, bool $wait = false): array
    {
        $builder = $this->connection->table($this->tableName)
            ->select('*')
            ->whereIn('id', $ids)
            ->orderBy('id');

        $this->applyCriteria($builder, $criteria);

        // a partition is only claimed if its inbox has messages after its position
        if ($criteria->pendingPartitionsOnly) {
            $builder->where(function (Builder $query): void {
                $query->whereNull('partition_key')->orWhereExists(function (Builder $inbox): void {
                    $inbox->selectRaw('1')
                        ->from($this->inboxTableName)
                        ->whereColumn($this->inboxTableName . '.subscription_id', $this->tableName . '.id')
                        ->whereColumn($this->inboxTableName . '.message_index', '>', $this->tableName . '.position');
                });
            });
        }

        if ($this->connection->getDriverName() !== 'sqlite') {
            $builder->lock($wait ? 'for update' : 'for update skip locked');
        }

        return $this->fetch($builder);
    }

    public function add(Subscription ...$subscriptions): void
    {
        foreach ($subscriptions as $subscription) {
            $subscription->updateLastSavedAt($this->clock->now());

            try {
                $this->connection->table($this->tableName)->insert([
                    'id' => $subscription->id(),
                    'subscriber_id' => $subscription->subscriberId(),
                    'partition_key' => $subscription->partitionKey(),
                    ...$this->values($subscription),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                throw new SubscriptionAlreadyExists($subscription->id(), $e);
            }
        }
    }

    /** The inbox of an updated partition is cleared up to its position. */
    public function update(Subscription ...$subscriptions): void
    {
        $processed = [];

        foreach ($subscriptions as $subscription) {
            $subscription->updateLastSavedAt($this->clock->now());

            $position = $subscription->position();

            if ($position !== null && $subscription->isPartition()) {
                $processed[$subscription->id()] = $position;
            }

            $effectedRows = $this->connection->table($this->tableName)
                ->where('id', '=', $subscription->id())
                ->update($this->values($subscription));

            if ($effectedRows !== 0) {
                continue;
            }

            // mysql and mariadb count the changed rows, not the matched ones.
            // so an update without any change also affects no rows, even if the subscription exists.
            $exists = $this->connection->table($this->tableName)
                ->where('id', '=', $subscription->id())
                ->exists();

            if (!$exists) {
                throw new SubscriptionNotFound($subscription->id());
            }
        }

        $this->removeFromInbox($processed);
    }

    /** The inbox of a removed partition is removed as well. */
    public function remove(Subscription ...$subscriptions): void
    {
        $ids = array_map(
            static fn (Subscription $subscription): string => $subscription->id(),
            array_values($subscriptions),
        );

        foreach (array_chunk($ids, self::INBOX_CHUNK) as $chunk) {
            $this->connection->table($this->tableName)->whereIn('id', $chunk)->delete();
            $this->connection->table($this->inboxTableName)->whereIn('subscription_id', $chunk)->delete();
        }
    }

    /** @param array<string, non-empty-list<int>> $indices */
    public function addToInbox(array $indices): void
    {
        $rows = [];

        foreach ($indices as $subscriptionId => $messageIndices) {
            foreach ($messageIndices as $messageIndex) {
                $rows[] = ['subscription_id' => (string)$subscriptionId, 'message_index' => $messageIndex];
            }
        }

        foreach (array_chunk($rows, self::INBOX_CHUNK) as $chunk) {
            $this->connection->table($this->inboxTableName)->insert($chunk);
        }
    }

    /**
     * @param array<string, int> $afterIndex
     * @param positive-int       $limit
     *
     * @return array<string, non-empty-list<int>>
     */
    public function inbox(array $afterIndex, int $limit): array
    {
        $inbox = [];

        foreach (array_chunk($afterIndex, self::INBOX_UNION_CHUNK, true) as $chunk) {
            $builders = [];

            // every partition reads only up to its limit, no matter how many messages wait in its inbox
            foreach ($chunk as $subscriptionId => $index) {
                $builders[] = $this->connection->table($this->inboxTableName)
                    ->select('subscription_id', 'message_index')
                    ->where('subscription_id', '=', (string)$subscriptionId)
                    ->where('message_index', '>', $index)
                    ->orderBy('message_index')
                    ->limit($limit);
            }

            $union = array_shift($builders);

            foreach ($builders as $builder) {
                $union->unionAll($builder);
            }

            /** @var object{subscription_id: string, message_index: int|string} $row */
            foreach ($union->get() as $row) {
                $inbox[$row->subscription_id][] = (int)$row->message_index;
            }
        }

        // the order of the rows across the partitions is not guaranteed
        foreach ($inbox as &$indices) {
            sort($indices);
        }

        unset($indices);

        return $inbox;
    }

    public function inboxStats(SubscriptionCriteria $criteria): InboxStats
    {
        $builder = $this->connection->table($this->tableName)
            ->join($this->inboxTableName, function (JoinClause $join): void {
                $join->on($this->inboxTableName . '.subscription_id', '=', $this->tableName . '.id')
                    ->on($this->inboxTableName . '.message_index', '>', $this->tableName . '.position');
            })
            ->selectRaw('COUNT(*) AS messages, COUNT(DISTINCT subscription_id) AS partitions');

        $this->applyCriteria($builder, $criteria);

        /** @var object{messages: int|string, partitions: int|string} $row */
        $row = $builder->first();

        return new InboxStats((int)$row->messages, (int)$row->partitions);
    }

    /**
     * @param positive-int $idleSeconds
     * @param positive-int $limit
     */
    public function removeIdlePartitions(string $subscriberId, int $idleSeconds, int $limit): int
    {
        $builder = $this->connection->table($this->tableName)
            ->where('subscriber_id', '=', $subscriberId)
            ->whereNotNull('partition_key')
            ->where('status', '=', Status::Active->value)
            ->where('last_saved_at', '<', $this->clock->now()->modify(sprintf('-%d seconds', $idleSeconds)))
            ->whereNotExists(function (Builder $inbox): void {
                $inbox->selectRaw('1')
                    ->from($this->inboxTableName)
                    ->whereColumn($this->inboxTableName . '.subscription_id', $this->tableName . '.id');
            })
            ->orderBy('id')
            ->limit($limit);

        // a partition a worker is processing right now is not idle
        if ($this->connection->getDriverName() !== 'sqlite') {
            $builder->lock('for update skip locked');
        }

        $ids = $builder->pluck('id')->all();

        if ($ids === []) {
            return 0;
        }

        return $this->connection->table($this->tableName)->whereIn('id', $ids)->delete();
    }

    /**
     * @param Closure():T $closure
     *
     * @return T
     *
     * @throws TransactionCommitNotPossible
     *
     * @template T
     */
    public function inLock(Closure $closure): mixed
    {
        $this->connection->beginTransaction();

        try {
            return $closure();
        } catch (TransactionCommitNotPossible $e) {
            throw $e;
        } catch (Throwable $e) {
            // the engine retries deadlocks and lock timeouts on the next run
            if ($this->causedByConcurrencyError($e)) {
                throw new TransactionCommitNotPossible($e);
            }

            throw $e;
        } finally {
            try {
                $this->connection->commit();
            } catch (PDOException $e) {
                throw new TransactionCommitNotPossible($e);
            }
        }
    }

    /**
     * Deletes exactly the rows that were read before. A range delete would also lock the next row after the range,
     * often a message the main subscription has just routed, and MariaDB with snapshot isolation
     * (default since 11.6) fails on that row with "Record has changed since last read".
     *
     * @param array<string, int> $toIndex
     */
    private function removeFromInbox(array $toIndex): void
    {
        foreach ($toIndex as $subscriptionId => $index) {
            $indices = $this->connection->table($this->inboxTableName)
                ->where('subscription_id', '=', (string)$subscriptionId)
                ->where('message_index', '<=', $index)
                ->pluck('message_index')
                ->all();

            foreach (array_chunk($indices, self::INBOX_CHUNK) as $chunk) {
                $this->connection->table($this->inboxTableName)
                    ->where('subscription_id', '=', (string)$subscriptionId)
                    ->whereIn('message_index', $chunk)
                    ->delete();
            }
        }
    }

    private function applyCriteria(Builder $builder, SubscriptionCriteria $criteria): void
    {
        if ($criteria->ids !== null) {
            $builder->where(static function (Builder $query) use ($criteria): void {
                $query->whereIn('id', $criteria->ids)->orWhereIn('subscriber_id', $criteria->ids);
            });
        }

        if ($criteria->groups !== null) {
            $builder->whereIn('group_name', $criteria->groups);
        }

        if ($criteria->status !== null) {
            $builder->whereIn(
                'status',
                array_map(static fn (Status $status) => $status->value, $criteria->status),
            );
        }

        if ($criteria->partitions === null) {
            return;
        }

        if ($criteria->partitions) {
            $builder->whereNotNull('partition_key');
        } else {
            $builder->whereNull('partition_key');
        }
    }

    /** @return list<Subscription> */
    private function fetch(Builder $builder): array
    {
        /** @var list<Row> $result */
        $result = $builder->get()->all();

        return array_map(
            fn (object $data) => $this->createSubscription($data),
            $result,
        );
    }

    /** @return array<string, mixed> the columns that can change */
    private function values(Subscription $subscription): array
    {
        $subscriptionError = $subscription->subscriptionError();

        return [
            'group_name' => $subscription->group(),
            'run_mode' => $subscription->runMode()->value,
            'status' => $subscription->status()->value,
            'position' => $subscription->position(),
            'error_message' => $subscriptionError?->errorMessage,
            'error_previous_status' => $subscriptionError?->previousStatus?->value,
            'error_context' => $subscriptionError?->errorContext !== null ? json_encode($subscriptionError->errorContext, JSON_THROW_ON_ERROR) : null,
            'retry_attempt' => $subscription->retryAttempt(),
            'last_saved_at' => $subscription->lastSavedAt(),
            'cleanup_tasks' => $subscription->cleanupTasks() !== null ? serialize($subscription->cleanupTasks()) : null,
        ];
    }

    /** @param Row $row */
    private function createSubscription(object $row): Subscription
    {
        $context = $this->decodeErrorContext($row->error_context);

        return new Subscription(
            $row->id,
            $row->group_name,
            RunMode::from($row->run_mode),
            Status::from($row->status),
            $row->position !== null ? (int)$row->position : null,
            $row->error_message !== null ? new SubscriptionError(
                $row->error_message,
                $row->error_previous_status !== null ? Status::from($row->error_previous_status) : Status::New,
                $context,
            ) : null,
            (int)$row->retry_attempt,
            self::normalizeDateTime($row->last_saved_at),
            isset($row->cleanup_tasks) && $row->cleanup_tasks !== null ? unserialize($row->cleanup_tasks) : null,
            $row->partition_key,
        );
    }

    /** @return array<string, mixed>|null */
    private function decodeErrorContext(mixed $value): array|null
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        }

        return null;
    }

    private static function normalizeDateTime(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTime) {
            return DateTimeImmutable::createFromMutable($value);
        }

        return new DateTimeImmutable((string)$value);
    }
}
