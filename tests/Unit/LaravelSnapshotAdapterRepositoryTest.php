<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Unit;

use InvalidArgumentException;
use Patchlevel\EventSourcing\Snapshot\Adapter\Psr16SnapshotAdapter;
use Patchlevel\EventSourcing\Snapshot\AdapterNotFound;
use Patchlevel\LaravelEventSourcing\LaravelSnapshotAdapterRepository;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(LaravelSnapshotAdapterRepository::class)]
final class LaravelSnapshotAdapterRepositoryTest extends TestCase
{
    public function testGet(): void
    {
        $repository = new LaravelSnapshotAdapterRepository();
        $adapter = $repository->get('default');

        self::assertInstanceOf(Psr16SnapshotAdapter::class, $adapter);
        self::assertSame($adapter, $repository->get('default'));
    }

    public function testAdapterNotFound(): void
    {
        try {
            (new LaravelSnapshotAdapterRepository())->get('unknown');
            self::fail('Expected AdapterNotFound to be thrown');
        } catch (AdapterNotFound $e) {
            self::assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
        }
    }
}
