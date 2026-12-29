<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Fixtures;

use Patchlevel\EventSourcing\Attribute\Answer;
use Patchlevel\EventSourcing\Attribute\Handle;
use Patchlevel\EventSourcing\DecisionModel\Decision;
use stdClass;

final class FooHandler
{
    public object|null $command = null;
    public Decision|null $decision = null;

    #[Handle]
    public function handle(CreateProfile $command): void
    {
        $this->command = $command;
    }

    #[Handle]
    public function handleWithDecision(stdClass $command, Decision $decision): void
    {
        $this->command = $command;
        $this->decision = $decision;
    }

    #[Answer]
    public function answer(QueryFoo $query): string
    {
        return $query->result;
    }
}
