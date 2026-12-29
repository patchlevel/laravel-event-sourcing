<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Command;

use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\CourseId;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\StudentId;

final class SubscribeStudentToCourse
{
    public function __construct(
        public readonly StudentId $studentId,
        public readonly CourseId $courseId,
    ) {
    }
}
