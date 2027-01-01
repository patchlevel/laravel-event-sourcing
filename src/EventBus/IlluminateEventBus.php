<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\EventBus;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\DatabaseTransactionsManager;
use Patchlevel\EventSourcing\EventBus\EventBus;
use Patchlevel\EventSourcing\Message\Message;
use Psr\Log\LoggerInterface;

/**
 * Event bus that pushes every message through the laravel event dispatcher.
 *
 * The message is dispatched under the name of the concrete event class, so listeners can be
 * registered for the event they care about instead of for the generic message. Both the event
 * and the message are passed to the listener:
 *
 * ```php
 * Event::listen(ProfileCreated::class, function (ProfileCreated $event, Message $message): void {});
 * ```
 *
 * Laravel handles `ShouldDispatchAfterCommit` only if the event itself is dispatched. It is dispatched
 * by its name here, to pass the message as well, so the bus has to wait for the commit.
 */
final class IlluminateEventBus implements EventBus
{
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly LoggerInterface|null $logger = null,
        private readonly DatabaseTransactionsManager|null $transactions = null,
    ) {
    }

    /** @param Message<object> ...$messages */
    public function dispatch(Message ...$messages): void
    {
        foreach ($messages as $message) {
            $event = $message->event();

            $this->logger?->debug('EventBus: dispatch message', ['event' => $event::class]);

            if ($event instanceof ShouldDispatchAfterCommit && $this->transactions !== null) {
                // called right away without an open transaction
                $this->transactions->addCallback(function () use ($event, $message): void {
                    $this->dispatcher->dispatch($event::class, [$event, $message]);
                });

                continue;
            }

            $this->dispatcher->dispatch($event::class, [$event, $message]);
        }
    }
}
