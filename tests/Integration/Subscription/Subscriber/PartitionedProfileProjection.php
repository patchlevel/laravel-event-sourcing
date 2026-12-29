<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber;

use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Events\NameChanged;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Events\ProfileCreated;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\StreamPartitioner;
use RuntimeException;

#[Projector(self::SUBSCRIBER_ID)]
#[Partition(new StreamPartitioner())]
final class PartitionedProfileProjection
{
    public const SUBSCRIBER_ID = 'partitioned_profile';

    /** @var array<string, list<string>> stream => processed names in processing order */
    public array $processed = [];

    #[Subscribe(ProfileCreated::class)]
    #[Subscribe(NameChanged::class)]
    public function handle(Message $message): void
    {
        $event = $message->event();

        if ($event->name === 'broken') {
            throw new RuntimeException('Forced failure');
        }

        $this->processed[$message->header(StreamNameHeader::class)->streamName][] = $event->name;
    }
}
