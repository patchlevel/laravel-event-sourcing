<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Middleware;

use Closure;
use Illuminate\Http\Request;
use Patchlevel\EventSourcing\Metadata\Subscriber\AttributeSubscriberMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadataFactory;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Remove;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\RunMode;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

use function cache;
use function filemtime;

final class SubscriptionRebuildAfterFileChangeMiddleware
{
    /** @param iterable<object> $subscribers */
    public function __construct(
        private readonly SubscriptionEngine $subscriptionEngine,
        private readonly iterable $subscribers,
        private readonly SubscriberMetadataFactory $metadataFactory = new AttributeSubscriberMetadataFactory(),
    ) {
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $toRemove = [];
        $cacheData = [];

        foreach ($this->subscribers as $subscriber) {
            $metadata = $this->metadataFactory->metadata($subscriber::class);

            if ($metadata->runMode !== RunMode::FromBeginning) {
                continue;
            }

            /** @var int|null $lastModified */
            $lastModified = cache($metadata->id);

            if ($lastModified === null) {
                cache()->put($metadata->id, $this->getLastModifiedTime($subscriber));

                continue;
            }

            $currentModified = $this->getLastModifiedTime($subscriber);

            if ($lastModified === $currentModified) {
                continue;
            }

            $toRemove[] = $metadata->id;
            $cacheData[$metadata->id] = $currentModified;
        }

        $this->subscriptionEngine->execute(new Remove($toRemove));
        $this->subscriptionEngine->execute(new Setup($toRemove));
        $this->subscriptionEngine->execute(new Boot($toRemove));

        foreach ($cacheData as $id => $lastModified) {
            cache()->put($id, $lastModified);
        }

        return $next($request);
    }

    private function getLastModifiedTime(object $subscriber): int|null
    {
        $filename = (new ReflectionClass($subscriber))->getFileName();

        if ($filename === false) {
            return null;
        }

        $lastModified = filemtime($filename);

        if ($lastModified === false) {
            return null;
        }

        return $lastModified;
    }
}
