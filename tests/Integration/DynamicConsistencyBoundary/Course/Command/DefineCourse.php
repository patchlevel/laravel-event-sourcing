<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Command;

use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\CourseId;

final class DefineCourse
{
    public function __construct(
        public readonly CourseId $courseId,
        public readonly int $capacity,
    ) {
    }
}
