<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary;

use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\DecisionModel\DecisionFactory;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Projection\ProjectionBuilder;
use Patchlevel\EventSourcing\Store\AppendConditionNotMet;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Header\TagsHeader;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\LaravelEventSourcing\EventSourcingServiceProvider;
use Patchlevel\LaravelEventSourcing\Store\TaggableIlluminateStore;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Command\ChangeCourseCapacity;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Command\DefineCourse;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Command\SubscribeStudentToCourse;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\CourseId;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Event\CourseCapacityChanged;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Event\CourseDefined;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Event\StudentSubscribedToCourse;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Handler\ChangeCourseCapacityHandler;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Handler\DefineCourseHandler;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Handler\SubscribeStudentToCourseHandler;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Projection\CourseStudentsProjection;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\Projection\StudentCoursesProjection;
use Patchlevel\LaravelEventSourcing\Tests\Integration\DynamicConsistencyBoundary\Course\StudentId;
use Patchlevel\LaravelEventSourcing\Tests\Integration\IntegrationTestCase;
use Patchlevel\LaravelEventSourcing\Tests\PhpunitHelper;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class DynamicConsistencyBoundaryTest extends IntegrationTestCase
{
    use PhpunitHelper;

    protected function getPackageProviders($app): array
    {
        return [EventSourcingServiceProvider::class];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $config = require __DIR__ . '/../../../config/event-sourcing.php';
        $config['connection']['provide_dedicated_connection'] = false;
        $config['store']['type'] = 'illuminate_taggable';
        $config['store']['options']['default_stream_name'] = 'course';
        $config['dcb']['enabled'] = true;
        $config['events'] = [__DIR__ . '/Course/Event'];
        $config['aggregates'] = [];
        $config['headers'] = [];
        $config['command_bus']['handlers'] = [
            DefineCourseHandler::class,
            ChangeCourseCapacityHandler::class,
            SubscribeStudentToCourseHandler::class,
        ];

        $app['config']->set('event-sourcing', $config);
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->addTagsColumn();
    }

    public function testCommandHandlersWithDecision(): void
    {
        $commandBus = $this->app->get(CommandBus::class);
        $store = $this->app->get(Store::class);

        self::assertInstanceOf(TaggableIlluminateStore::class, $store);

        $courseId = CourseId::generate();
        $student1Id = StudentId::generate();
        $student2Id = StudentId::generate();

        $commandBus->dispatch(new DefineCourse($courseId, 10));
        $commandBus->dispatch(new ChangeCourseCapacity($courseId, 2));
        $commandBus->dispatch(new SubscribeStudentToCourse($student1Id, $courseId));
        $commandBus->dispatch(new SubscribeStudentToCourse($student2Id, $courseId));

        self::assertStreamEquals([
            Message::create(new CourseDefined($courseId, 10))
                ->withHeader(new StreamNameHeader('course')),
            Message::create(new CourseCapacityChanged($courseId, 2))
                ->withHeader(new StreamNameHeader('course')),
            Message::create(new StudentSubscribedToCourse($student1Id, $courseId))
                ->withHeader(new StreamNameHeader('course')),
            Message::create(new StudentSubscribedToCourse($student2Id, $courseId))
                ->withHeader(new StreamNameHeader('course')),
        ], $store->load());

        self::assertSame(
            ['course:' . $courseId->toString()],
            $store->load()->toList()[0]->header(TagsHeader::class)->tags,
        );

        self::assertEquals(
            ['students' => [$student1Id, $student2Id]],
            $this->app->get(ProjectionBuilder::class)->build(['students' => new CourseStudentsProjection($courseId)]),
        );
    }

    public function testChainedReadsDetectConcurrentChangeOfFirstRead(): void
    {
        $commandBus = $this->app->get(CommandBus::class);

        $course1Id = CourseId::generate();
        $course2Id = CourseId::generate();
        $student1Id = StudentId::generate();
        $student2Id = StudentId::generate();

        $commandBus->dispatch(new DefineCourse($course1Id, 10));
        $commandBus->dispatch(new DefineCourse($course2Id, 10));
        $commandBus->dispatch(new SubscribeStudentToCourse($student1Id, $course1Id));

        $decision = $this->app->get(DecisionFactory::class)->begin();

        self::assertEquals([$student1Id], $decision->read(new CourseStudentsProjection($course1Id)));

        // matches only the first read: student 2 is never looked at
        $commandBus->dispatch(new SubscribeStudentToCourse($student2Id, $course1Id));
        // matches only the second read and moves the head past the event above
        $commandBus->dispatch(new SubscribeStudentToCourse($student1Id, $course2Id));

        $decision->read(new StudentCoursesProjection($student1Id));

        $this->expectException(AppendConditionNotMet::class);

        $decision->append([new CourseCapacityChanged($course1Id, 5)]);
    }
}
