<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Fixtures;

use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** `Queueable` brings setters that are named like the options, e.g. `delay()`. */
final class QueuedCommandWithMethods implements ShouldQueue
{
    use Queueable;

    public function tries(): int
    {
        return 5;
    }

    public function backoff(): int
    {
        return 7;
    }

    public function retryUntil(): DateTimeImmutable
    {
        return new DateTimeImmutable('2030-01-01');
    }

    /** @return list<string> */
    public function middleware(): array
    {
        return ['method_middleware'];
    }
}
