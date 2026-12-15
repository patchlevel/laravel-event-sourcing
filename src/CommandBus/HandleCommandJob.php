<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\CommandBus;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;

/**
 * Carries a single command to the queue worker, where it is handled in the process of the worker.
 *
 * The job brings its own `handle()` method, so the worker runs it without a handler mapped on the
 * laravel bus. The command is transported with the php serializer, like every other laravel job,
 * so it has to be serializable.
 *
 * The instant retry applies in the worker as well. A command that still fails after it is up to
 * the worker, which retries the job or marks it as failed.
 */
final class HandleCommandJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly object $command,
    ) {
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
}
