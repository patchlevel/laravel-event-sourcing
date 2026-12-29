<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use Patchlevel\EventSourcing\Clock\FrozenClock;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\InboxStats;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionAlreadyExists;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionNotFound;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\LaravelEventSourcing\Subscription\Cleanup\Illuminate\DropIndexTask;
use Patchlevel\LaravelEventSourcing\Subscription\Cleanup\Illuminate\DropTableTask;
use Patchlevel\LaravelEventSourcing\Subscription\Store\IlluminateSubscriptionStore;
use Patchlevel\LaravelEventSourcing\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

use function array_map;
use function str_repeat;

/**
 * Mirrors the DoctrineSubscriptionStoreTest of patchlevel/event-sourcing, so both stores fulfill the same contract.
 * The schema tests are left out, the schema is managed by the laravel migration here.
 */
#[CoversNothing]
final class IlluminateSubscriptionStoreTest extends IntegrationTestCase
{
    private FrozenClock $clock;
    private IlluminateSubscriptionStore $store;

    public function setUp(): void
    {
        parent::setUp();

        $this->clock = new FrozenClock(new DateTimeImmutable('2021-01-01T00:00:00'));
        $this->store = new IlluminateSubscriptionStore($this->connection, $this->clock);
    }

    public function testAddAndGet(): void
    {
        $this->store->add(new Subscription(
            'foo',
            'bar',
            RunMode::FromNow,
            Status::Active,
            10,
            null,
            2,
            null,
            [new DropTableTask('baz')],
        ));

        $loaded = $this->store->get('foo');

        self::assertSame('foo', $loaded->id());
        self::assertSame('bar', $loaded->group());
        self::assertSame(RunMode::FromNow, $loaded->runMode());
        self::assertSame(Status::Active, $loaded->status());
        self::assertSame(10, $loaded->position());
        self::assertNull($loaded->subscriptionError());
        self::assertSame(2, $loaded->retryAttempt());
        self::assertEquals(new DateTimeImmutable('2021-01-01T00:00:00'), $loaded->lastSavedAt());
        self::assertEquals([new DropTableTask('baz')], $loaded->cleanupTasks());
    }

    public function testLastSavedAtKeepsTheWallClockTime(): void
    {
        $now = new DateTimeImmutable('2020-01-01 10:00:00', new DateTimeZone('America/New_York'));
        $store = new IlluminateSubscriptionStore($this->connection, new FrozenClock($now));

        $store->add(new Subscription('foo'));

        $lastSavedAt = $store->get('foo')->lastSavedAt();

        self::assertNotNull($lastSavedAt);
        self::assertSame($now->format('Y-m-d H:i:s'), $lastSavedAt->format('Y-m-d H:i:s'));
    }

    public function testAddSetsLastSavedAt(): void
    {
        $subscription = new Subscription('foo');

        $this->store->add($subscription);

        self::assertEquals(new DateTimeImmutable('2021-01-01T00:00:00'), $subscription->lastSavedAt());
    }

    public function testAddDuplicateSubscription(): void
    {
        $this->store->add(new Subscription('foo', position: 42));

        $exception = null;

        try {
            $this->store->add(new Subscription('foo'));
        } catch (SubscriptionAlreadyExists $e) {
            $exception = $e;
        }

        self::assertInstanceOf(SubscriptionAlreadyExists::class, $exception);
        self::assertInstanceOf(UniqueConstraintViolationException::class, $exception->getPrevious());
        self::assertSame(42, $this->store->get('foo')->position());
    }

    public function testGetUnknownSubscription(): void
    {
        $this->expectException(SubscriptionNotFound::class);

        $this->store->get('foo');
    }

    public function testUpdate(): void
    {
        $this->store->add(new Subscription('foo'));

        $subscription = $this->store->get('foo');
        $subscription->active();
        $subscription->changePosition(42);

        $this->store->update($subscription);

        $loaded = $this->store->get('foo');

        self::assertSame(Status::Active, $loaded->status());
        self::assertSame(42, $loaded->position());
    }

    public function testUpdateWithoutChanges(): void
    {
        $this->store->add(new Subscription('foo'));

        // the clock is frozen, so all values stay the same and mysql reports no affected rows
        $this->store->update($this->store->get('foo'));
        $this->store->update($this->store->get('foo'));

        self::assertSame('foo', $this->store->get('foo')->id());
    }

    public function testUpdateUnknownSubscription(): void
    {
        $this->expectException(SubscriptionNotFound::class);

        $this->store->update(new Subscription('foo'));
    }

    public function testUpdateAllFields(): void
    {
        $this->store->add(new Subscription('foo'));

        $subscription = $this->store->get('foo');
        $subscription->changeGroup('bar');
        $subscription->changeRunMode(RunMode::Once);
        $subscription->changePosition(42);
        $subscription->replaceCleanupTasks([new DropTableTask('baz')]);

        $this->store->update($subscription);

        $loaded = $this->store->get('foo');

        self::assertSame('bar', $loaded->group());
        self::assertSame(RunMode::Once, $loaded->runMode());
        self::assertSame(42, $loaded->position());
        self::assertEquals([new DropTableTask('baz')], $loaded->cleanupTasks());
    }

    public function testUpdateWithError(): void
    {
        $this->store->add(new Subscription('foo', status: Status::Active));

        $subscription = $this->store->get('foo');
        $subscription->error(new RuntimeException('error message'));

        $this->store->update($subscription);

        $loaded = $this->store->get('foo');

        self::assertSame(Status::Error, $loaded->status());

        $error = $loaded->subscriptionError();

        self::assertNotNull($error);
        self::assertSame('error message', $error->errorMessage);
        self::assertSame(Status::Active, $error->previousStatus);
        self::assertNotNull($error->errorContext);
        self::assertSame(RuntimeException::class, $error->errorContext[0]['class']);
        self::assertSame('error message', $error->errorContext[0]['message']);
    }

    public function testUpdateWithFailedFromString(): void
    {
        $this->store->add(new Subscription('foo', status: Status::Active));

        $subscription = $this->store->get('foo');
        $subscription->failed('error message');

        $this->store->update($subscription);

        $loaded = $this->store->get('foo');

        self::assertSame(Status::Failed, $loaded->status());

        $error = $loaded->subscriptionError();

        self::assertNotNull($error);
        self::assertSame('error message', $error->errorMessage);
        self::assertSame(Status::Active, $error->previousStatus);
        self::assertNull($error->errorContext);
    }

    public function testUpdateWithNestedErrors(): void
    {
        $this->store->add(new Subscription('foo', status: Status::Booting));

        $subscription = $this->store->get('foo');
        $subscription->error(new RuntimeException('outer', 0, new LogicException('inner')));

        $this->store->update($subscription);

        $error = $this->store->get('foo')->subscriptionError();

        self::assertNotNull($error);
        self::assertSame('outer', $error->errorMessage);
        self::assertSame(Status::Booting, $error->previousStatus);
        self::assertNotNull($error->errorContext);
        self::assertCount(2, $error->errorContext);
        self::assertSame(RuntimeException::class, $error->errorContext[0]['class']);
        self::assertSame('outer', $error->errorContext[0]['message']);
        self::assertSame(LogicException::class, $error->errorContext[1]['class']);
        self::assertSame('inner', $error->errorContext[1]['message']);
    }

    public function testUpdateWithLongUnicodeErrorMessage(): void
    {
        // no 4-byte characters like emojis, the ci uses charset=utf8 (utf8mb3) for mariadb
        $message = str_repeat('Fehler: äöü ß € ', 1000);

        $this->store->add(new Subscription('foo'));

        $subscription = $this->store->get('foo');
        $subscription->error(new RuntimeException($message));

        $this->store->update($subscription);

        $error = $this->store->get('foo')->subscriptionError();

        self::assertNotNull($error);
        self::assertSame($message, $error->errorMessage);
        self::assertNotNull($error->errorContext);
        self::assertSame($message, $error->errorContext[0]['message']);
    }

    public function testUpdateRefreshesLastSavedAt(): void
    {
        $this->store->add(new Subscription('foo'));

        $this->clock->update(new DateTimeImmutable('2021-01-02T12:30:00'));

        $subscription = $this->store->get('foo');
        $this->store->update($subscription);

        self::assertEquals(new DateTimeImmutable('2021-01-02T12:30:00'), $subscription->lastSavedAt());
        self::assertEquals(new DateTimeImmutable('2021-01-02T12:30:00'), $this->store->get('foo')->lastSavedAt());
    }

    public function testUpdateAfterRetry(): void
    {
        $this->store->add(new Subscription('foo', status: Status::Active));

        $subscription = $this->store->get('foo');
        $subscription->error('error message');
        $this->store->update($subscription);

        $subscription = $this->store->get('foo');
        $subscription->doRetry();
        $this->store->update($subscription);

        $loaded = $this->store->get('foo');

        self::assertSame(Status::Active, $loaded->status());
        self::assertNull($loaded->subscriptionError());
        self::assertSame(1, $loaded->retryAttempt());
    }

    public function testUpdateResetCleanupTasks(): void
    {
        $this->store->add(new Subscription('foo', cleanupTasks: [new DropTableTask('baz')]));

        $subscription = $this->store->get('foo');
        $subscription->replaceCleanupTasks(null);

        $this->store->update($subscription);

        self::assertNull($this->store->get('foo')->cleanupTasks());
    }

    public function testUpdateWithChangesAfterUpdateWithoutChanges(): void
    {
        $this->store->add(new Subscription('foo'));

        $this->store->update($this->store->get('foo'));

        $subscription = $this->store->get('foo');
        $subscription->changePosition(42);
        $this->store->update($subscription);

        self::assertSame(42, $this->store->get('foo')->position());
    }

    public function testUpdateDoesNotAffectOtherSubscriptions(): void
    {
        $this->store->add(new Subscription('foo'));
        $this->store->add(new Subscription('bar'));

        $subscription = $this->store->get('foo');
        $subscription->changePosition(42);
        $this->store->update($subscription);

        self::assertSame(42, $this->store->get('foo')->position());
        self::assertNull($this->store->get('bar')->position());
    }

    public function testUpdateRemovedSubscription(): void
    {
        $this->store->add(new Subscription('foo'));

        $subscription = $this->store->get('foo');
        $this->store->remove($subscription);

        $this->expectException(SubscriptionNotFound::class);

        $this->store->update($subscription);
    }

    public function testRemove(): void
    {
        $this->store->add(new Subscription('foo'));
        $this->store->add(new Subscription('bar'));

        $this->store->remove($this->store->get('foo'));

        self::assertSame(['bar'], $this->ids($this->store->find()));
    }

    public function testRemoveUnknownSubscription(): void
    {
        $this->store->add(new Subscription('foo'));

        $this->store->remove(new Subscription('bar'));

        self::assertSame(['foo'], $this->ids($this->store->find()));
    }

    public function testRemoveAndAddAgain(): void
    {
        $this->store->add(new Subscription('foo', position: 42));
        $this->store->remove($this->store->get('foo'));

        $this->store->add(new Subscription('foo'));

        self::assertNull($this->store->get('foo')->position());
    }

    public function testFindWithoutCriteria(): void
    {
        $this->store->add(new Subscription('c'));
        $this->store->add(new Subscription('a'));
        $this->store->add(new Subscription('b'));

        self::assertSame(['a', 'b', 'c'], $this->ids($this->store->find()));
    }

    public function testFindEmpty(): void
    {
        self::assertSame([], $this->store->find());
    }

    public function testFindByIds(): void
    {
        $this->store->add(new Subscription('a'));
        $this->store->add(new Subscription('b'));
        $this->store->add(new Subscription('c'));

        self::assertSame(
            ['a', 'c'],
            $this->ids($this->store->find(new SubscriptionCriteria(ids: ['a', 'c', 'unknown']))),
        );
    }

    public function testFindByGroups(): void
    {
        $this->store->add(new Subscription('a', 'foo'));
        $this->store->add(new Subscription('b', 'bar'));
        $this->store->add(new Subscription('c', 'baz'));

        self::assertSame(
            ['a', 'b'],
            $this->ids($this->store->find(new SubscriptionCriteria(groups: ['foo', 'bar']))),
        );
    }

    public function testFindByUnknownGroup(): void
    {
        $this->store->add(new Subscription('foo'));

        self::assertSame([], $this->store->find(new SubscriptionCriteria(groups: ['unknown'])));
    }

    public function testFindByStatus(): void
    {
        $this->store->add(new Subscription('a', status: Status::Active));
        $this->store->add(new Subscription('b', status: Status::Error));
        $this->store->add(new Subscription('c', status: Status::New));

        self::assertSame(
            ['a', 'b'],
            $this->ids($this->store->find(new SubscriptionCriteria(status: [Status::Active, Status::Error]))),
        );
    }

    public function testFindByCombinedCriteria(): void
    {
        $this->store->add(new Subscription('a', 'foo', status: Status::Active));
        $this->store->add(new Subscription('b', 'foo', status: Status::New));
        $this->store->add(new Subscription('c', 'bar', status: Status::Active));
        $this->store->add(new Subscription('d', 'foo', status: Status::Active));

        self::assertSame(
            ['a'],
            $this->ids($this->store->find(new SubscriptionCriteria(
                ids: ['a', 'b', 'c'],
                groups: ['foo'],
                status: [Status::Active],
            ))),
        );
    }

    public function testFindWithEmptyCriteriaLists(): void
    {
        $this->store->add(new Subscription('a'));

        self::assertSame([], $this->store->find(new SubscriptionCriteria(ids: [])));
        self::assertSame([], $this->store->find(new SubscriptionCriteria(groups: [])));
        self::assertSame([], $this->store->find(new SubscriptionCriteria(status: [])));
    }

    public function testFindHydratesAllFields(): void
    {
        $subscription = new Subscription(
            'foo',
            'bar',
            RunMode::Once,
            Status::Active,
            10,
            null,
            3,
            null,
            [new DropTableTask('baz')],
        );
        $subscription->error('error message');

        $this->store->add($subscription);

        $found = $this->store->find(new SubscriptionCriteria(ids: ['foo']));

        self::assertCount(1, $found);
        self::assertEquals($subscription, $found[0]);
    }

    public function testInLock(): void
    {
        $this->store->add(new Subscription('foo'));

        $result = $this->store->inLock(function (): string {
            $subscription = $this->store->find(new SubscriptionCriteria(ids: ['foo']))[0];
            $subscription->changePosition(42);
            $this->store->update($subscription);

            return $subscription->id();
        });

        self::assertSame('foo', $result);
        self::assertSame(42, $this->store->get('foo')->position());
        self::assertSame(0, $this->connection->transactionLevel());
    }

    public function testInLockWithUpdateWithoutChanges(): void
    {
        $this->store->add(new Subscription('foo'));

        $this->store->inLock(function (): void {
            foreach ($this->store->find() as $subscription) {
                $this->store->update($subscription);
            }
        });

        self::assertSame(0, $this->connection->transactionLevel());
        self::assertSame('foo', $this->store->get('foo')->id());
    }

    public function testInLockCommitsWhenClosureThrows(): void
    {
        $this->store->add(new Subscription('foo'));

        $exception = null;

        try {
            $this->store->inLock(function (): void {
                $subscription = $this->store->get('foo');
                $subscription->changePosition(42);
                $this->store->update($subscription);

                throw new RuntimeException('error');
            });
        } catch (RuntimeException $e) {
            $exception = $e;
        }

        self::assertNotNull($exception);
        self::assertSame('error', $exception->getMessage());
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertSame(42, $this->store->get('foo')->position());
    }

    public function testInLockDoesNotWrapExceptionsFromAfterCommitCallbacks(): void
    {
        $exception = null;

        try {
            $this->store->inLock(function (): void {
                $this->store->add(new Subscription('foo'));

                $this->connection->afterCommit(static function (): void {
                    throw new LogicException('after commit');
                });
            });
        } catch (Throwable $e) {
            $exception = $e;
        }

        // the commit itself worked, so the exception must not be reported as TransactionCommitNotPossible
        self::assertInstanceOf(LogicException::class, $exception);
        self::assertSame('after commit', $exception->getMessage());
        self::assertSame(0, $this->connection->transactionLevel());
        self::assertSame('foo', $this->store->get('foo')->id());
    }

    public function testCustomTableName(): void
    {
        // the schema comes from the migration, so its table is renamed instead of created
        $this->connection->getSchemaBuilder()->rename('subscriptions', 'custom_subscriptions');
        $this->connection->getSchemaBuilder()->rename('subscriptions_inbox', 'custom_subscriptions_inbox');

        $store = new IlluminateSubscriptionStore($this->connection, $this->clock, 'custom_subscriptions');

        $store->add(new Subscription('foo'));

        $subscription = $store->get('foo');
        $subscription->changePosition(42);
        $store->update($subscription);

        self::assertSame(42, $store->get('foo')->position());
        self::assertSame(1, $this->connection->table('custom_subscriptions')->count());
    }

    #[DataProvider('statusProvider')]
    public function testStatusRoundTrip(Status $status): void
    {
        $this->store->add(new Subscription('foo', status: $status));

        self::assertSame($status, $this->store->get('foo')->status());
        self::assertSame(['foo'], $this->ids($this->store->find(new SubscriptionCriteria(status: [$status]))));
    }

    public static function statusProvider(): Generator
    {
        foreach (Status::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('runModeProvider')]
    public function testRunModeRoundTrip(RunMode $runMode): void
    {
        $this->store->add(new Subscription('foo', runMode: $runMode));

        self::assertSame($runMode, $this->store->get('foo')->runMode());
    }

    public static function runModeProvider(): Generator
    {
        foreach (RunMode::cases() as $runMode) {
            yield $runMode->value => [$runMode];
        }
    }

    public function testMaxValues(): void
    {
        $id = str_repeat('a', 255);
        $group = str_repeat('b', 32);

        $this->store->add(new Subscription($id, $group, position: 2147483647, retryAttempt: 2147483647));

        $loaded = $this->store->get($id);

        self::assertSame($id, $loaded->id());
        self::assertSame($group, $loaded->group());
        self::assertSame(2147483647, $loaded->position());
        self::assertSame(2147483647, $loaded->retryAttempt());
    }

    public function testMultipleCleanupTasks(): void
    {
        $tasks = [
            new DropTableTask('foo', 'connection'),
            new DropIndexTask('bar_idx', 'bar'),
        ];

        $this->store->add(new Subscription('foo', cleanupTasks: $tasks));

        self::assertEquals($tasks, $this->store->get('foo')->cleanupTasks());
    }

    public function testPositionAndInboxBeyondInteger(): void
    {
        $main = new Subscription('foo', status: Status::Active);
        $partition = Subscription::partition($main, 'a', 2147483647);

        $this->store->add($main, $partition);
        $this->store->addToInbox(['foo#a' => [2147483648, 2147483649, 2147483650]]);

        $main->changePosition(2147483650);
        $partition->changePosition(2147483648);

        $this->store->update($main, $partition);

        self::assertSame(2147483650, $this->store->get('foo')->position());
        self::assertSame(2147483648, $this->store->get('foo#a')->position());
        self::assertSame(
            ['foo#a' => [2147483649, 2147483650]],
            $this->store->inbox(['foo#a' => 2147483648], 10),
        );
    }

    public function testFindPartitions(): void
    {
        $main = new Subscription('profile', status: Status::Active, position: 0);
        $partition = Subscription::partition($main, 'tenant-a', 0);
        $other = new Subscription('other');

        $this->store->add($other);
        $this->store->add($main);
        $this->store->add($partition);

        self::assertSame(
            ['profile', 'profile#tenant-a'],
            array_map(static fn (Subscription $s) => $s->id(), $this->store->find(new SubscriptionCriteria(ids: ['profile']))),
            'the subscriber id includes its partitions',
        );
        self::assertSame(
            ['profile#tenant-a'],
            array_map(static fn (Subscription $s) => $s->id(), $this->store->find(new SubscriptionCriteria(ids: ['profile#tenant-a']))),
            'a single partition can be targeted by its id',
        );
        self::assertSame(
            ['other', 'profile'],
            array_map(static fn (Subscription $s) => $s->id(), $this->store->find(new SubscriptionCriteria(partitions: false))),
        );
        self::assertSame(
            ['profile#tenant-a'],
            array_map(static fn (Subscription $s) => $s->id(), $this->store->find(new SubscriptionCriteria(partitions: true))),
        );

        $found = $this->store->get('profile#tenant-a');
        self::assertSame('profile', $found->subscriberId());
        self::assertSame('tenant-a', $found->partitionKey());
    }

    public function testInbox(): void
    {
        $main = new Subscription('profile', status: Status::Active, position: 0);
        $a = Subscription::partition($main, 'a', 0);
        $b = Subscription::partition($main, 'b', 0);
        $this->store->add($main, $a, $b);

        $this->store->addToInbox(['profile#a' => [5, 3, 9], 'profile#b' => [4]]);

        self::assertSame(['profile#a' => [3, 5, 9]], $this->store->inbox(['profile#a' => -1], 10));
        self::assertSame(['profile#a' => [5, 9]], $this->store->inbox(['profile#a' => 3], 10));
        self::assertSame(
            ['profile#a' => [3, 5], 'profile#b' => [4]],
            $this->store->inbox(['profile#a' => -1, 'profile#b' => -1], 2),
            'the limit applies to every subscription',
        );
        self::assertSame([], $this->store->inbox(['profile#c' => -1], 10), 'an empty inbox is left out');

        $a->changePosition(5);
        $b->changePosition(3);
        $this->store->update($a, $b);

        self::assertSame(
            ['profile#a' => [9], 'profile#b' => [4]],
            $this->store->inbox(['profile#a' => -1, 'profile#b' => -1], 10),
            'updating a partition clears its inbox up to its position',
        );
    }

    public function testInboxOfManyPartitions(): void
    {
        $afterIndex = [];
        $expected = [];

        for ($i = 0; $i < 150; $i++) {
            $id = Subscription::partitionId('profile', 'k' . $i);
            $this->store->addToInbox([$id => [1000 + $i, $i + 1]]);
            $afterIndex[$id] = 0;
            $expected[$id] = [$i + 1];
        }

        self::assertEquals($expected, $this->store->inbox($afterIndex, 1), 'more partitions than one query reads');
    }

    public function testPendingPartitionsOnly(): void
    {
        $main = new Subscription('profile', status: Status::Active, position: 0);
        $this->store->add($main);
        $this->store->add(Subscription::partition($main, 'pending', 3));
        $this->store->add(Subscription::partition($main, 'processed', 7));
        $this->store->add(Subscription::partition($main, 'empty', 0));

        $this->store->addToInbox(['profile#pending' => [4], 'profile#processed' => [7]]);

        self::assertSame(
            ['profile', 'profile#pending'],
            array_map(
                static fn (Subscription $s) => $s->id(),
                $this->store->find(new SubscriptionCriteria(pendingPartitionsOnly: true)),
            ),
        );

        self::assertNotSame([], $this->store->claim(['profile#pending'], new SubscriptionCriteria(pendingPartitionsOnly: true)));
        self::assertSame([], $this->store->claim(['profile#empty'], new SubscriptionCriteria(pendingPartitionsOnly: true)));
    }

    public function testRemoveAlsoRemovesTheInbox(): void
    {
        $partition = Subscription::partition(new Subscription('profile'), 'a', 0);
        $this->store->add($partition);
        $this->store->addToInbox([$partition->id() => [1, 2]]);

        $this->store->remove($partition);
        $this->store->add($partition);

        self::assertSame([], $this->store->inbox([$partition->id() => -1], 10));
    }

    public function testRemoveIdlePartitions(): void
    {
        $main = new Subscription('profile', status: Status::Active, position: 10);
        $other = new Subscription('other', status: Status::Active, position: 10);
        $idle = Subscription::partition($main, 'idle', 1);
        $withInbox = Subscription::partition($main, 'inbox', 1);
        $failing = Subscription::partition($main, 'error', 1);
        $failing->error('broken');
        $otherIdle = Subscription::partition($other, 'idle', 1);
        $this->store->add($main, $other, $idle, $withInbox, $failing, $otherIdle);
        $this->store->addToInbox([$withInbox->id() => [5]]);

        $this->clock->sleep(30);
        $recent = Subscription::partition($main, 'recent', 1);
        $this->store->add($recent);

        $this->clock->sleep(40);

        self::assertSame(1, $this->store->removeIdlePartitions('profile', 60, 10));
        self::assertSame(
            ['other', 'other#idle', 'profile', 'profile#error', 'profile#inbox', 'profile#recent'],
            array_map(static fn (Subscription $subscription): string => $subscription->id(), $this->store->find()),
        );
        self::assertSame(0, $this->store->removeIdlePartitions('profile', 60, 10), 'nothing left to remove');
    }

    public function testStats(): void
    {
        $main = new Subscription('profile', status: Status::Active, position: 10);
        $broken = Subscription::partition($main, 'broken', 3);
        $broken->error('database down');

        $this->store->add(
            $main,
            Subscription::partition($main, 'a', 5),
            Subscription::partition($main, 'b', 6),
            $broken,
            new Subscription('other', status: Status::Paused),
        );

        $stats = $this->store->stats(new SubscriptionCriteria(ids: ['profile'], partitions: true));

        self::assertEquals(['active' => 2, 'error' => 1], $stats->status);
        self::assertSame(3, $stats->total());
        self::assertSame([], $this->store->stats(new SubscriptionCriteria(ids: ['unknown']))->status);
        self::assertSame(1, $this->store->stats(new SubscriptionCriteria(status: [Status::Paused]))->total());
    }

    public function testInboxStats(): void
    {
        $main = new Subscription('profile', status: Status::Active, position: 10);
        $broken = Subscription::partition($main, 'broken', 3);
        $broken->error('database down');

        $this->store->add(
            $main,
            Subscription::partition($main, 'a', 5),
            Subscription::partition($main, 'b', 6),
            $broken,
            new Subscription('other', status: Status::Paused),
        );
        $this->store->addToInbox([
            'profile#a' => [6, 7],
            'profile#b' => [6, 8],
            'profile#broken' => [9],
        ]);

        self::assertEquals(
            new InboxStats(4, 3),
            $this->store->inboxStats(new SubscriptionCriteria(ids: ['profile'], partitions: true)),
            'messages up to the position of a partition are not counted',
        );
        self::assertEquals(new InboxStats(1, 1), $this->store->inboxStats(new SubscriptionCriteria(status: [Status::Error])));
        self::assertEquals(new InboxStats(), $this->store->inboxStats(new SubscriptionCriteria(ids: ['other'])));
    }

    public function testClaimAll(): void
    {
        $this->store->add(new Subscription('a', status: Status::Active));
        $this->store->add(new Subscription('b', status: Status::Paused));
        $this->store->add(new Subscription('c', status: Status::Active));

        self::assertSame(
            ['a', 'c'],
            array_map(
                static fn (Subscription $s) => $s->id(),
                $this->store->claim(['a', 'b', 'c', 'unknown'], new SubscriptionCriteria(status: [Status::Active])),
            ),
        );
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<string>
     */
    private function ids(array $subscriptions): array
    {
        return array_map(static fn (Subscription $subscription) => $subscription->id(), $subscriptions);
    }
}
