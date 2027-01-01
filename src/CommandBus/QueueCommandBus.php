<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\CommandBus;

use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\HandlerNotFound;
use Patchlevel\EventSourcing\CommandBus\HandlerProvider;
use Patchlevel\EventSourcing\CommandBus\MultipleHandlersFound;
use Psr\Log\LoggerInterface;

use function count;
use function is_array;
use function iterator_to_array;

/**
 * Command bus that pushes commands implementing `Illuminate\Contracts\Queue\ShouldQueue` onto a
 * laravel queue, where they are picked up by a worker and handed to the synchronous command bus.
 * Every other command is handled in the current process.
 *
 * The handler is looked up before the command is pushed, so a command without a handler is
 * reported to the caller and does not end up as a failed job.
 *
 * The instant retry is only for the commands that are handled in the current process, so it belongs into
 * the given command bus. It must not wrap this bus, the queue has its own retries.
 */
final class QueueCommandBus implements CommandBus
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly HandlerProvider $handlerProvider,
        private readonly Factory $queue,
        private readonly string|null $connection = null,
        private readonly string|null $queueName = null,
        private readonly LoggerInterface|null $logger = null,
    ) {
    }

    /**
     * @throws HandlerNotFound
     * @throws MultipleHandlersFound
     */
    public function dispatch(object $command): void
    {
        if (!$command instanceof ShouldQueue) {
            $this->commandBus->dispatch($command);

            return;
        }

        $handlers = $this->handlerProvider->handlerForCommand($command::class);

        if (!is_array($handlers)) {
            $handlers = iterator_to_array($handlers, false);
        }

        $count = count($handlers);

        if ($count === 0) {
            throw new HandlerNotFound($command::class);
        }

        if ($count > 1) {
            throw new MultipleHandlersFound($command::class);
        }

        $this->logger?->debug('CommandBus: push command to queue', ['command' => $command::class]);

        $job = new HandleCommandJob($command);
        $queue = $this->queue->connection($job->connection ?? $this->connection);
        $queueName = $job->queue ?? $this->queueName;

        /** @var DateTimeInterface|DateInterval|int|null $delay */
        $delay = $job->delay;

        if ($delay === null) {
            $queue->push($job, '', $queueName);

            return;
        }

        $queue->later($delay, $job, '', $queueName);
    }
}
