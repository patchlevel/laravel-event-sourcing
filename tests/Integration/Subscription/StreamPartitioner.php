<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription;

use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Subscription\Partitioner\Partitioner;

/** One partition per stream. */
final class StreamPartitioner implements Partitioner
{
    public function __invoke(Message $message): string
    {
        return $message->header(StreamNameHeader::class)->streamName;
    }
}
