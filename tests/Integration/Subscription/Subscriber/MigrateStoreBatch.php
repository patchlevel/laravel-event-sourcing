<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber;

use Patchlevel\EventSourcing\Message\Message;

final class MigrateStoreBatch
{
    /** @var list<Message> */
    public array $messages = [];
}
