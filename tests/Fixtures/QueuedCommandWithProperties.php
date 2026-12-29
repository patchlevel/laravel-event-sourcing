<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

final class QueuedCommandWithProperties implements ShouldQueueAfterCommit, ShouldBeEncrypted
{
    public string $connection = 'redis';
    public string $queue = 'vip';
    public int $delay = 60;
    public int $tries = 5;
    /** @var list<int> */
    public array $backoff = [1, 5];
    public int $maxExceptions = 2;
    public int $timeout = 30;
    public bool $failOnTimeout = true;
    public int $retryUntil = 1893456000;
    /** @var list<string> */
    public array $middleware = ['property_middleware'];
}
