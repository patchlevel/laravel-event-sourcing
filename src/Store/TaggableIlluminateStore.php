<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Store;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException as IlluminateUniqueConstraintViolationException;
use Patchlevel\EventSourcing\Clock\SystemClock;
use Patchlevel\EventSourcing\Message\HeaderNotFound;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Metadata\Event\EventRegistry;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Serializer\SerializedEvent;
use Patchlevel\EventSourcing\Store\AppendCondition;
use Patchlevel\EventSourcing\Store\AppendConditionNotMet;
use Patchlevel\EventSourcing\Store\AppendStore;
use Patchlevel\EventSourcing\Store\ArchivedHeader;
use Patchlevel\EventSourcing\Store\Criteria\ArchivedCriterion;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\Criteria\EventIdCriterion;
use Patchlevel\EventSourcing\Store\Criteria\EventsCriterion;
use Patchlevel\EventSourcing\Store\Criteria\FromIndexCriterion;
use Patchlevel\EventSourcing\Store\Criteria\FromPlayheadCriterion;
use Patchlevel\EventSourcing\Store\Criteria\IndexCriterion;
use Patchlevel\EventSourcing\Store\Criteria\StreamCriterion;
use Patchlevel\EventSourcing\Store\Criteria\TagCriterion;
use Patchlevel\EventSourcing\Store\Criteria\ToIndexCriterion;
use Patchlevel\EventSourcing\Store\Criteria\ToPlayheadCriterion;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\IndexHeader;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\RecordedOnHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Header\TagsHeader;
use Patchlevel\EventSourcing\Store\ListenableStore;
use Patchlevel\EventSourcing\Store\LockCouldNotBeAcquired;
use Patchlevel\EventSourcing\Store\LockCouldNotBeFreed;
use Patchlevel\EventSourcing\Store\LockingNotImplemented;
use Patchlevel\EventSourcing\Store\MissingDataForStorage;
use Patchlevel\EventSourcing\Store\Query;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\UniqueConstraintViolation;
use Patchlevel\EventSourcing\Store\UnsupportedCriterion;
use PDO;
use Pdo\Pgsql;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use stdClass;
use WeakReference;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function current;
use function floor;
use function implode;
use function in_array;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_contains;
use function str_replace;
use function usleep;

use const JSON_THROW_ON_ERROR;

/**
 * @phpstan-type Row = array{
 *      stream: string,
 *      playhead: int|null,
 *      event_id: string,
 *      event_name: string,
 *      event_payload: string,
 *      recorded_on: DateTimeImmutable|string,
 *      archived: bool,
 *      tags: string,
 *      custom_headers: string,
 *      id?: int
 *  }
 * @experimental
 */
final class TaggableIlluminateStore implements Store, ListenableStore, AppendStore
{
    /**
     * PostgreSQL has a limit of 65535 parameters in a single query.
     */
    private const MAX_UNSIGNED_SMALL_INT = 65_535;

    /**
     * Default lock id for advisory lock.
     */
    private const DEFAULT_LOCK_ID = 133742;

    /**
     * MariaDB does not support an infinite (negative) lock timeout. Very large values such as
     * PHP_INT_MAX overflow its internal timeout arithmetic and make GET_LOCK return NULL. We
     * therefore use a large but safe value (INT32_MAX minus a small buffer) as "effectively
     * infinite" wait.
     */
    private const INFINITE_MARIADB_LOCK_TIMEOUT = 2_147_482_647;

    private readonly HeadersSerializer $headersSerializer;

    private readonly ClockInterface $clock;

    /** @var array{table_name: string, locking: bool, lock_id: int, lock_timeout: int, keep_index: bool, default_stream_name: string} */
    private readonly array $config;

    private bool $hasLock = false;

    /** @var WeakReference<PDO>|null */
    private WeakReference|null $listeningConnection = null;

    /** @param array{table_name?: string, locking?: bool, lock_id?: int, lock_timeout?: int, keep_index?: bool, default_stream_name?: string} $config */
    public function __construct(
        private readonly Connection $connection,
        private readonly EventSerializer $eventSerializer,
        private readonly EventRegistry $eventRegistry,
        HeadersSerializer|null $headersSerializer = null,
        ClockInterface|null $clock = null,
        array $config = [],
    ) {
        $this->headersSerializer = $headersSerializer ?? DefaultHeadersSerializer::createDefault();
        $this->clock = $clock ?? new SystemClock();

        $this->config = [
            'table_name' => 'event_store',
            'locking' => true,
            'lock_id' => self::DEFAULT_LOCK_ID,
            'lock_timeout' => -1,
            'keep_index' => false,
            'default_stream_name' => 'main',
            ...$config,
        ];
    }

    public function load(
        Criteria|null $criteria = null,
        int|null $limit = null,
        int|null $offset = null,
        bool $backwards = false,
    ): Stream {
        $builder = $this->connection
            ->table($this->config['table_name'])
            ->select('*')
            ->orderBy('id', $backwards ? 'desc' : 'asc');

        $this->applyCriteria($builder, $criteria ?? new Criteria());

        if ($limit !== null) {
            $builder->limit($limit);
        }

        if ($offset !== null) {
            $builder->offset($offset);
        }

        return new Stream($this->buildGenerator($builder->cursor()));
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function count(Criteria|null $criteria = null): int
    {
        $builder = $this->connection
            ->table($this->config['table_name']);

        $this->applyCriteria($builder, $criteria ?? new Criteria());

        return $builder->count();
    }

    public function save(Message ...$messages): void
    {
        if ($messages === []) {
            return;
        }

        $this->transactional(function () use ($messages): void {
            $columnsLength = $this->config['keep_index'] ? 10 : 9;
            $batchSize = (int)floor(self::MAX_UNSIGNED_SMALL_INT / $columnsLength);

            $rows = [];
            foreach ($messages as $message) {
                $row = $this->row($message);

                if ($this->config['keep_index']) {
                    try {
                        $row['id'] = $message->header(IndexHeader::class)->index;
                    } catch (HeaderNotFound $e) {
                        throw new MissingDataForStorage($e->name, $e);
                    }
                }

                $rows[] = $row;

                if (count($rows) !== $batchSize) {
                    continue;
                }

                $this->executeSave($rows);
                $rows = [];
            }

            if ($rows !== []) {
                $this->executeSave($rows);
            }

            $this->notify();

            if (!$this->config['keep_index'] || $this->driverName() !== 'pgsql') {
                return;
            }

            $this->connection->statement(sprintf(
                "SELECT setval('%s', (SELECT MAX(id) FROM %s));",
                sprintf('%s_id_seq', $this->tableName()),
                $this->tableName(),
            ));
        });
    }

    /** @param iterable<Message> $messages */
    public function append(iterable $messages, AppendCondition|null $appendCondition = null): void
    {
        $this->transactional(function () use ($messages, $appendCondition): void {
            $casts = $this->driverName() === 'pgsql' ? [
                'playhead' => '::int',
                'event_payload' => '::jsonb',
                'tags' => '::jsonb',
                'recorded_on' => '::timestamptz',
                'archived' => '::boolean',
                'custom_headers' => '::jsonb',
            ] : [];

            $columns = [];
            $selects = [];
            $bindings = [];

            foreach ($messages as $message) {
                $placeholders = [];

                foreach ($this->row($message) as $column => $value) {
                    $placeholders[$column] = '?' . ($casts[$column] ?? '') . ' AS ' . $column;
                    $bindings[] = $value;
                }

                $columns = array_keys($placeholders);
                $selects[] = 'SELECT ' . implode(', ', $placeholders);
            }

            if ($selects === []) {
                return;
            }

            // The rows are wrapped in a derived table so that the append condition
            // below applies to the whole batch. Appending it straight after a
            // `UNION ALL` chain would bind it to the last SELECT only, letting every
            // earlier event bypass the check.
            $columnList = implode(', ', $columns);

            $query = sprintf(
                'INSERT INTO %s (%s) SELECT %s FROM (%s) AS data',
                $this->tableName(),
                $columnList,
                $columnList,
                implode(' UNION ALL ', $selects),
            );

            if ($appendCondition instanceof AppendCondition) {
                $builder = $this->connection
                    ->table($this->config['table_name'], 'events')
                    ->select('events.id')
                    ->where('events.id', '>', $appendCondition->after);

                $this->applyQuery($builder, $appendCondition->query);

                $query .= ' WHERE NOT EXISTS (' . $builder->toSql() . ')';
                $bindings = [...$bindings, ...$builder->getBindings()];
            }

            try {
                $affectedRows = $this->connection->affectingStatement($query, $bindings);
            } catch (IlluminateUniqueConstraintViolationException $e) {
                throw new UniqueConstraintViolation($e);
            }

            if ($affectedRows === 0 && $appendCondition instanceof AppendCondition) {
                throw new AppendConditionNotMet($appendCondition);
            }

            $this->notify();
        });
    }

    /** @param positive-int|0 $from */
    public function query(Query $query, int $from = 0): Stream
    {
        $builder = $this->connection
            ->table($this->config['table_name'], 'events')
            ->select('events.*')
            ->orderBy('events.id');

        $this->applyQuery($builder, $query);

        if ($from > 0) {
            $builder->where('events.id', '>=', $from);
        }

        return new Stream($this->buildGenerator($builder->cursor()));
    }

    /** @return positive-int|0 */
    public function head(): int
    {
        /** @var positive-int|numeric-string|null $head */
        $head = $this->connection->table($this->config['table_name'])->max('id');

        /** @var positive-int|0 $index */
        $index = (int)$head;

        return $index;
    }

    public function transactional(Closure $function): void
    {
        if ($this->hasLock || !$this->config['locking']) {
            $this->connection->transaction($function);

            return;
        }

        if ($this->driverName() === 'mariadb' || $this->driverName() === 'mysql') {
            // GET_LOCK is bound to the session, not the transaction. It must be released after the commit,
            // otherwise other writers can commit before this transaction is visible.
            $this->lock();

            try {
                $this->connection->transaction($function);
            } finally {
                $this->unlock();
            }

            return;
        }

        $this->connection->transaction(function () use ($function): void {
            $this->lock();

            try {
                $function();
            } finally {
                $this->unlock();
            }
        });
    }

    /** @return list<string> */
    public function streams(): array
    {
        /** @var list<string> $streams */
        $streams = $this->connection
            ->table($this->config['table_name'])
            ->select('stream')
            ->distinct()
            ->orderBy('stream')
            ->pluck('stream')
            ->all();

        return $streams;
    }

    public function remove(Criteria|null $criteria = null): void
    {
        $builder = $this->connection->table($this->config['table_name']);

        $this->applyCriteria($builder, $criteria ?? new Criteria());

        $builder->delete();
    }

    public function archive(Criteria|null $criteria = null): void
    {
        $builder = $this->connection->table($this->config['table_name']);

        $this->applyCriteria($builder, $criteria ?? new Criteria());

        $builder->update(['archived' => true]);
    }

    public function wait(int $timeoutMilliseconds): void
    {
        if ($this->driverName() !== 'pgsql') {
            usleep($timeoutMilliseconds * 1000);

            return;
        }

        $nativeConnection = $this->connection->getPdo();

        // LISTEN only receives notifications sent after it was executed. Events committed before
        // would be missed, so the first call returns immediately and lets the caller load them first.
        // The native connection is compared to listen again after a reconnect.
        if ($this->listeningConnection?->get() !== $nativeConnection) {
            $this->connection->statement(sprintf('LISTEN "%s"', $this->tableName()));
            $this->listeningConnection = WeakReference::create($nativeConnection);

            return;
        }

        if (!$this->receiveNotification($nativeConnection, $timeoutMilliseconds)) {
            return;
        }

        // The caller loads all new events anyway, so queued notifications can be discarded.
        do {
            $received = $this->receiveNotification($nativeConnection, 0);
        } while ($received);
    }

    private function receiveNotification(PDO $nativeConnection, int $timeoutMilliseconds): bool
    {
        if ($nativeConnection instanceof Pgsql) {
            return $nativeConnection->getNotify(PDO::FETCH_ASSOC, $timeoutMilliseconds) !== false;
        }

        /** @var array<string, mixed>|false $notification the stub is missing the false return type */
        $notification = $nativeConnection->pgsqlGetNotify(PDO::FETCH_ASSOC, $timeoutMilliseconds);

        return $notification !== false;
    }

    private function notify(): void
    {
        if ($this->driverName() !== 'pgsql') {
            return;
        }

        $this->connection->statement(sprintf('NOTIFY "%s"', $this->tableName()));
    }

    /**
     * Illuminate formats dates without their offset. PostgreSQL stores the column as timestamptz,
     * so the offset is passed along to keep the point in time, like the doctrine dbal store does.
     */
    private function formatRecordedOn(DateTimeImmutable $recordedOn): DateTimeImmutable|string
    {
        if ($this->driverName() === 'pgsql') {
            return $recordedOn->format('Y-m-d H:i:sO');
        }

        return $recordedOn;
    }

    /** @return list<object> */
    private function getCustomHeaders(Message $message): array
    {
        $filteredHeaders = [
            IndexHeader::class,
            StreamNameHeader::class,
            EventIdHeader::class,
            PlayheadHeader::class,
            RecordedOnHeader::class,
            ArchivedHeader::class,
            TagsHeader::class,
        ];

        return array_values(
            array_filter(
                $message->headers(),
                static fn (object $header): bool => !in_array($header::class, $filteredHeaders, true),
            ),
        );
    }

    private function applyCriteria(Builder $builder, Criteria $criteria): void
    {
        foreach ($criteria->all() as $criterion) {
            switch ($criterion::class) {
                case StreamCriterion::class:
                    if ($criterion->all()) {
                        break;
                    }

                    if ($criterion->streamName === []) {
                        break;
                    }

                    $builder->where(static function (Builder $query) use ($criterion): void {
                        foreach ($criterion->streamName as $streamName) {
                            if (str_contains($streamName, '*')) {
                                $query->orWhere('stream', 'LIKE', str_replace('*', '%', $streamName));
                            } else {
                                $query->orWhere('stream', '=', $streamName);
                            }
                        }
                    });

                    break;
                case FromPlayheadCriterion::class:
                    $builder->where('playhead', '>', $criterion->fromPlayhead);
                    break;
                case ToPlayheadCriterion::class:
                    $builder->where('playhead', '<', $criterion->toPlayhead);
                    break;
                case ArchivedCriterion::class:
                    $builder->where('archived', '=', $criterion->archived);
                    break;
                case FromIndexCriterion::class:
                    $builder->where('id', '>', $criterion->fromIndex);
                    break;
                case ToIndexCriterion::class:
                    $builder->where('id', '<', $criterion->toIndex);
                    break;
                case IndexCriterion::class:
                    $builder->whereIn('id', $criterion->indices);
                    break;
                case EventsCriterion::class:
                    $builder->whereIn('event_name', $criterion->events);
                    break;
                case EventIdCriterion::class:
                    $builder->where('event_id', '=', $criterion->eventId);
                    break;
                case TagCriterion::class:
                    $this->whereTags($builder, $criterion->tags);
                    break;
                default:
                    throw new UnsupportedCriterion($criterion::class);
            }
        }
    }

    private function applyQuery(Builder $builder, Query $query): void
    {
        if ($query->subQueries === []) {
            return;
        }

        foreach ($query->subQueries as $subQuery) {
            if ($subQuery->empty() && !$subQuery->onlyLastEvent) {
                return; // an empty sub query matches all events, same as SubQuery::match()
            }
        }

        $union = null;

        foreach ($query->subQueries as $subQuery) {
            $subBuilder = $this->connection->table($this->config['table_name']);

            if ($subQuery->onlyLastEvent) {
                $subBuilder->selectRaw('MAX(id) AS id');
            } else {
                $subBuilder->select('id');
            }

            if ($subQuery->streamName !== null) {
                $subBuilder->where('stream', '=', $subQuery->streamName);
            }

            if ($subQuery->tags !== []) {
                $this->whereTags($subBuilder, $subQuery->tags);
            }

            if ($subQuery->events !== []) {
                $subBuilder->whereIn(
                    'event_name',
                    array_map($this->eventRegistry->eventName(...), $subQuery->events),
                );
            }

            $union = $union === null ? $subBuilder : $union->unionAll($subBuilder);
        }

        $builder->joinSub(
            $this->connection->query()->fromSub($union, 'j')->select('j.id')->groupBy('j.id'),
            'ej',
            'ej.id',
            '=',
            'events.id',
        );
    }

    /** @param list<string> $tags */
    private function whereTags(Builder $builder, array $tags): void
    {
        $driver = $this->driverName();

        $condition = match ($driver) {
            'sqlite' => 'NOT EXISTS(SELECT value FROM JSON_EACH(?) WHERE value NOT IN (SELECT value FROM JSON_EACH(tags)))',
            'pgsql' => 'tags @> ?::jsonb',
            'mysql', 'mariadb' => 'JSON_CONTAINS(tags, ?)',
            default => throw new RuntimeException(sprintf('The database driver "%s" does not support tags.', $driver)),
        };

        $builder->whereRaw($condition, [json_encode($tags, JSON_THROW_ON_ERROR)]);
    }

    /** @return Row */
    private function row(Message $message): array
    {
        $data = $this->eventSerializer->serialize($message->event());

        return [
            'stream' => $message->hasHeader(StreamNameHeader::class)
                ? $message->header(StreamNameHeader::class)->streamName
                : $this->config['default_stream_name'],
            'playhead' => $message->hasHeader(PlayheadHeader::class)
                ? $message->header(PlayheadHeader::class)->playhead
                : null,
            'event_id' => $message->hasHeader(EventIdHeader::class)
                ? $message->header(EventIdHeader::class)->eventId
                : Uuid::uuid7()->toString(),
            'event_name' => $data->name,
            'event_payload' => $data->payload,
            'tags' => json_encode(
                $message->hasHeader(TagsHeader::class) ? $message->header(TagsHeader::class)->tags : [],
                JSON_THROW_ON_ERROR,
            ),
            'recorded_on' => $this->formatRecordedOn(
                $message->hasHeader(RecordedOnHeader::class)
                    ? $message->header(RecordedOnHeader::class)->recordedOn
                    : $this->clock->now(),
            ),
            'archived' => $message->hasHeader(ArchivedHeader::class),
            'custom_headers' => $this->headersSerializer->serialize($this->getCustomHeaders($message)),
        ];
    }

    /** @param list<Row> $rows */
    private function executeSave(array $rows): void
    {
        try {
            $this->connection->table($this->config['table_name'])->insert($rows);
        } catch (IlluminateUniqueConstraintViolationException $e) {
            throw new UniqueConstraintViolation($e);
        }
    }

    private function lock(): void
    {
        $driver = $this->driverName();

        if ($driver === 'pgsql') {
            $this->connection->select('SELECT pg_advisory_xact_lock(?)', [$this->config['lock_id']]);

            $this->hasLock = true;

            return;
        }

        if ($driver === 'mariadb' || $driver === 'mysql') {
            $lockTimeout = $this->config['lock_timeout'];

            if ($lockTimeout < 0 && $this->isMariaDb()) {
                $lockTimeout = self::INFINITE_MARIADB_LOCK_TIMEOUT;
            }

            $result = $this->fetchLockResult(
                'SELECT GET_LOCK(?, ?)',
                [
                    (string)$this->config['lock_id'],
                    $lockTimeout,
                ],
            );

            if ($result === 0) {
                throw LockCouldNotBeAcquired::byTimeout($this->config['lock_id'], $this->config['lock_timeout']);
            }

            if ($result !== 1) {
                throw LockCouldNotBeAcquired::byError($this->config['lock_id']);
            }

            $this->hasLock = true;

            return;
        }

        if ($driver === 'sqlite') {
            $this->hasLock = true;

            return; // sql locking is not needed because of file locking
        }

        throw new LockingNotImplemented($this->connection::class);
    }

    private function unlock(): void
    {
        $this->hasLock = false;

        $driver = $this->driverName();

        if ($driver === 'pgsql') {
            return; // lock is released automatically after transaction
        }

        if ($driver === 'mariadb' || $driver === 'mysql') {
            $result = $this->fetchLockResult(
                'SELECT RELEASE_LOCK(?)',
                [(string)$this->config['lock_id']],
            );

            if ($result === 0) {
                throw LockCouldNotBeFreed::notOurs($this->config['lock_id']);
            }

            if ($result !== 1) {
                throw LockCouldNotBeFreed::notExist($this->config['lock_id']);
            }

            return;
        }

        if ($driver === 'sqlite') {
            return; // sql locking is not needed because of file locking
        }

        throw new LockingNotImplemented($this->connection::class);
    }

    /**
     * GET_LOCK and RELEASE_LOCK return 1 on success, 0 on timeout / foreign lock
     * and NULL on error. The driver may hand the value back as int or string.
     *
     * @param list<mixed> $bindings
     */
    private function fetchLockResult(string $query, array $bindings): int|null
    {
        $row = $this->connection->selectOne($query, $bindings);

        if (!$row instanceof stdClass) {
            return null;
        }

        $value = current((array)$row);

        if ($value === null || $value === false) {
            return null;
        }

        return (int)$value;
    }

    /**
     * The query builder prefixes the table itself, raw statements have to do it on their own.
     */
    private function tableName(): string
    {
        return $this->connection->getTablePrefix() . $this->config['table_name'];
    }

    private function driverName(): string
    {
        return $this->connection->getDriverName();
    }

    /**
     * A MariaDB server is commonly reached through the "mysql" driver, so the driver name alone
     * is not enough to tell both apart. Illuminate detects it by the reported server version.
     */
    private function isMariaDb(): bool
    {
        if ($this->driverName() === 'mariadb') {
            return true;
        }

        return $this->connection instanceof MySqlConnection && $this->connection->isMaria();
    }

    /**
     * @param iterable<object> $rows
     *
     * @return Generator<int, Message>
     */
    private function buildGenerator(iterable $rows): Generator
    {
        foreach ($rows as $row) {
            /** @var array{id: int|string, stream: string, playhead: positive-int|numeric-string|null, event_id: string, event_name: string, event_payload: string, recorded_on: string|DateTimeInterface, archived: bool|int|string, tags: string|null, custom_headers: string} $data */
            $data = (array)$row;

            /** @var positive-int $index */
            $index = (int)$data['id'];

            $message = Message::create($this->eventSerializer->deserialize(new SerializedEvent(
                $data['event_name'],
                $data['event_payload'],
            )))
                ->withHeader(new IndexHeader($index))
                ->withHeader(new StreamNameHeader($data['stream']))
                ->withHeader(new RecordedOnHeader($this->parseRecordedOn($data['recorded_on'])))
                ->withHeader(new EventIdHeader($data['event_id']));

            if ($data['playhead'] !== null) {
                /** @var positive-int $playhead */
                $playhead = (int)$data['playhead'];

                $message = $message->withHeader(new PlayheadHeader($playhead));
            }

            if ($data['archived']) {
                $message = $message->withHeader(new ArchivedHeader());
            }

            // events that were stored before the column was added have no tags
            if ($data['tags'] !== null && $data['tags'] !== '[]') {
                /** @var list<string> $tags */
                $tags = json_decode($data['tags'], true, 512, JSON_THROW_ON_ERROR);

                $message = $message->withHeader(new TagsHeader($tags));
            }

            yield $index => $message->withHeaders($this->headersSerializer->deserialize($data['custom_headers']));
        }
    }

    private function parseRecordedOn(string|DateTimeInterface $recordedOn): DateTimeImmutable
    {
        if ($recordedOn instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($recordedOn);
        }

        return new DateTimeImmutable($recordedOn);
    }
}
