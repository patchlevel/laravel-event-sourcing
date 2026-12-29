<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\CommandBus;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\Attributes\Delay;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;
use ReflectionClass;

use function array_merge;
use function get_object_vars;
use function method_exists;
use function reset;

/**
 * Carries a single command to the queue worker, where it is handled in the process of the worker.
 *
 * The job brings its own `handle()` method, so the worker runs it without a handler mapped on the
 * laravel bus. The command is transported with the php serializer, like every other laravel job,
 * so it has to be serializable.
 *
 * The queue options of the command (e.g. `$tries` or `ShouldBeEncrypted`) are taken over, like laravel
 * does it for queued listeners. The worker and the queue only ever look at the job.
 *
 * The instant retry applies in the worker as well. A command that still fails after it is up to
 * the worker, which retries the job or marks it as failed.
 */
final class HandleCommandJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int|null $tries;
    /** @var int|array<int>|null */
    public int|array|null $backoff;
    public int|null $maxExceptions;
    public int|null $timeout;
    public bool $failOnTimeout;
    public DateTimeInterface|int|null $retryUntil;
    public bool $shouldBeEncrypted;

    public function __construct(
        public readonly object $command,
    ) {
        $this->connection = self::option($command, 'connection', Connection::class);
        $this->queue = self::option($command, 'queue', Queue::class);
        $this->delay = self::option($command, 'delay', Delay::class);
        $this->tries = self::methodOption($command, 'tries') ?? self::option($command, 'tries', Tries::class);
        $this->backoff = self::methodOption($command, 'backoff') ?? self::option($command, 'backoff', Backoff::class);
        $this->maxExceptions = self::option($command, 'maxExceptions', MaxExceptions::class);
        $this->timeout = self::option($command, 'timeout', Timeout::class);
        $this->failOnTimeout = self::option($command, 'failOnTimeout', FailOnTimeout::class) ?? false;
        $this->retryUntil = self::methodOption($command, 'retryUntil') ?? $command->retryUntil ?? null;
        $this->afterCommit = $command->afterCommit ?? ($command instanceof ShouldQueueAfterCommit ? true : null);
        $this->shouldBeEncrypted = $command instanceof ShouldBeEncrypted;
    }

    /**
     * Resolved in the worker, so the middleware does not have to be serializable.
     *
     * @return array<mixed>
     */
    public function middleware(): array
    {
        return array_merge(
            method_exists($this->command, 'middleware') ? $this->command->middleware() : [],
            $this->command->middleware ?? [],
        );
    }

    /**
     * Every command is carried by this job, so the command is what tells the jobs apart
     * in the failed jobs and in horizon.
     */
    public function displayName(): string
    {
        return $this->command::class;
    }

    /**
     * The bus of the worker is required explicitly. Asking for the CommandBus interface would resolve
     * back to the queued bus and push the command onto the queue again.
     */
    public function handle(InstantRetryCommandBus $commandBus): void
    {
        $commandBus->dispatch($this->command);
    }

    /** Only for the options that laravel allows as a method, `Queueable` has setters like `delay()` with the same name. */
    private static function methodOption(object $command, string $name): mixed
    {
        return method_exists($command, $name) ? $command->{$name}() : null;
    }

    /**
     * The attributes exist since laravel 13. They are only looked up by name, so older versions just don't find any.
     *
     * @param class-string $attribute
     */
    private static function option(object $command, string $name, string $attribute): mixed
    {
        if (isset($command->{$name})) {
            return $command->{$name};
        }

        for ($class = new ReflectionClass($command); $class; $class = $class->getParentClass()) {
            foreach ($class->getAttributes($attribute) as $reflection) {
                $values = get_object_vars($reflection->newInstance());

                // an attribute without a value is a flag
                return $values === [] ? true : reset($values);
            }
        }

        return null;
    }
}
