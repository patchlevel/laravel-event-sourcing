<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Fixtures;

/** The property of the command wins over the inherited attribute. */
final class QueuedCommandWithInheritedAttributes extends QueuedCommandWithAttributes
{
    public int $tries = 7;
}
