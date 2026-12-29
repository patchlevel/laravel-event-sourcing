<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription;

use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\Criteria\StreamCriterion;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Remove;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\LaravelEventSourcing\EventSourcingServiceProvider;
use Patchlevel\LaravelEventSourcing\Tests\Integration\IntegrationTestCase;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Events\NotificationSent;
use Patchlevel\LaravelEventSourcing\Tests\Integration\Subscription\Subscriber\NotificationEmittingProjection;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class EventEmitterTest extends IntegrationTestCase
{
    protected function getPackageProviders($app): array
    {
        return [EventSourcingServiceProvider::class];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $config = require __DIR__ . '/../../../config/event-sourcing.php';
        $config['connection']['provide_dedicated_connection'] = false;
        $config['events'] = [__DIR__ . '/Events'];
        $config['aggregates'] = [__DIR__];
        $config['headers'] = [];
        $config['subscribers'] = [NotificationEmittingProjection::class];
        $config['subscription']['run_after_aggregate_save']['enabled'] = false;
        $config['subscription']['event_emitter']['enabled'] = true;

        $app['config']->set('event-sourcing', $config);
    }

    public function testEmitAndRemove(): void
    {
        $store = $this->app->get(Store::class);
        $engine = $this->app->get(SubscriptionEngine::class);

        $engine->execute(new Setup());
        $engine->execute(new Boot());

        $profileId = ProfileId::generate();
        $this->app->get(RepositoryManager::class)->get(Profile::class)->save(Profile::create($profileId, 'John'));

        $engine->execute(new Run());

        $messages = $store->load(new Criteria(new StreamCriterion('subscription_emitting')))->toList();

        self::assertCount(1, $messages);
        self::assertEquals(new NotificationSent($profileId), $messages[0]->event());

        $engine->execute(new Remove());

        self::assertNotContains('subscription_emitting', $store->streams());
    }
}
