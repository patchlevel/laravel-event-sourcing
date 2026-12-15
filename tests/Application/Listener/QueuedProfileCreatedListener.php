<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Application\Listener;

use Illuminate\Contracts\Queue\ShouldQueue;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\LaravelEventSourcing\Tests\Application\Events\ProfileCreated;

/**
 * A laravel listener that is handled by a worker. The worker runs in the test process,
 * so the received messages are kept statically.
 */
final class QueuedProfileCreatedListener implements ShouldQueue
{
    /** @var list<Message<ProfileCreated>> */
    public static array $messages = [];

    /** @param Message<ProfileCreated> $message */
    public function handle(ProfileCreated $event, Message $message): void
    {
        self::$messages[] = $message;
    }
}
