<?php

declare(strict_types=1);

namespace Patchlevel\LaravelEventSourcing\Tests\Integration\PersonalData;

use Illuminate\Database\Connection;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Repository\DefaultRepositoryManager;
use Patchlevel\EventSourcing\Schema\ChainDoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaDirector;
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Snapshot\Adapter\InMemorySnapshotAdapter;
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\EventSourcing\Store\DoctrineDbalStore;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\StoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\Hydrator\CoreExtension;
use Patchlevel\Hydrator\Extension\Cryptography\BaseCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\CryptographyExtension;
use Patchlevel\Hydrator\StackHydratorBuilder;
use Patchlevel\LaravelEventSourcing\Cryptography\IlluminateCipherKeyStore;
use Patchlevel\LaravelEventSourcing\Store\StreamIlluminateStore;
use Patchlevel\LaravelEventSourcing\Subscription\Store\IlluminateSubscriptionStore;
use Patchlevel\LaravelEventSourcing\Tests\DatabaseManager;
use Patchlevel\LaravelEventSourcing\Tests\Integration\IntegrationTestCase;
use Patchlevel\LaravelEventSourcing\Tests\Integration\PersonalData\Processor\DeletePersonalDataProcessor;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class PersonalDataTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->createCryptographyKeysTable();
    }

    public function testSuccessfulWithEvent(): void
    {
        $cipherKeyStore = new IlluminateCipherKeyStore($this->connection);
        $hydrator = (new StackHydratorBuilder())
            ->useExtension(new CoreExtension())
            ->useExtension(new CryptographyExtension(BaseCryptographer::createWithOpenssl($cipherKeyStore)))
            ->build();

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events'], $hydrator),
        );

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');

        $repository->save($profile);

        $profile = $repository->load($profileId);

        self::assertInstanceOf(Profile::class, $profile);
        self::assertEquals($profileId, $profile->aggregateRootId());
        self::assertSame(1, $profile->playhead());
        self::assertSame('John', $profile->name());

        $result = $this->connection->select('SELECT * FROM event_store');

        self::assertCount(1, $result);
        self::assertArrayHasKey(0, $result);

        $row = $result[0];

        self::assertStringNotContainsString('John', $row->event_payload);
    }

    public function testRemoveKeyWithEvent(): void
    {
        $cipherKeyStore = new IlluminateCipherKeyStore($this->connection);
        $hydrator = (new StackHydratorBuilder())
            ->useExtension(new CoreExtension())
            ->useExtension(new CryptographyExtension(BaseCryptographer::createWithOpenssl($cipherKeyStore)))
            ->build();

        $subscriptionStore = new IlluminateSubscriptionStore($this->connection);

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events'], $hydrator),
        );

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
        );

        $repository = $manager->get(Profile::class);

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new DeletePersonalDataProcessor($cipherKeyStore)]),
        );

        $engine->execute(new Setup(skipBooting: true));

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');

        $repository->save($profile);
        $engine->execute(new Run());

        $profile = $repository->load($profileId);

        self::assertInstanceOf(Profile::class, $profile);
        self::assertEquals($profileId, $profile->aggregateRootId());
        self::assertSame(1, $profile->playhead());
        self::assertSame('John', $profile->name());

        $profile->removePersonalData();
        $repository->save($profile);
        $engine->execute(new Run());

        $profile = $repository->load($profileId);

        self::assertInstanceOf(Profile::class, $profile);
        self::assertEquals($profileId, $profile->aggregateRootId());
        self::assertSame(2, $profile->playhead());
        self::assertSame('unknown', $profile->name());

        $profile->changeName('hallo');
        $repository->save($profile);

        $profile = $repository->load($profileId);

        self::assertInstanceOf(Profile::class, $profile);
        self::assertEquals($profileId, $profile->aggregateRootId());
        self::assertSame(3, $profile->playhead());
        self::assertSame('hallo', $profile->name());
    }

    public function testRemoveKeyWithEventAndSnapshot(): void
    {
        $cipherKeyStore = new IlluminateCipherKeyStore($this->connection);
        $hydrator = (new StackHydratorBuilder())
            ->useExtension(new CoreExtension())
            ->useExtension(new CryptographyExtension(BaseCryptographer::createWithOpenssl($cipherKeyStore)))
            ->build();

        $subscriptionStore = new IlluminateSubscriptionStore($this->connection);

        $store = new StreamIlluminateStore(
            $this->connection,
            DefaultEventSerializer::createFromPaths([__DIR__ . '/Events'], $hydrator),
        );

        $snapshotAdapter = new InMemorySnapshotAdapter();

        $manager = new DefaultRepositoryManager(
            new AggregateRootRegistry(['profile' => Profile::class]),
            $store,
            null,
            DefaultSnapshotStore::createDefault(
                ['default' => $snapshotAdapter],
                $hydrator,
            ),
        );

        $repository = $manager->get(Profile::class);

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader($store),
            $subscriptionStore,
            new MetadataSubscriberAccessorRepository([new DeletePersonalDataProcessor($cipherKeyStore)]),
        );

        $engine->execute(new Setup(skipBooting: true));

        $profileId = ProfileId::generate();
        $profile = Profile::create($profileId, 'John');
        $profile->changeName('John 2');

        $repository->save($profile);
        $engine->execute(new Run());

        $profile = $repository->load($profileId);

        self::assertInstanceOf(Profile::class, $profile);
        self::assertEquals($profileId, $profile->aggregateRootId());
        self::assertSame(2, $profile->playhead());
        self::assertSame('John 2', $profile->name());

        $cipherKeyStore->removeWithSubjectId($profileId->toString());

        $profile = $repository->load($profileId);

        self::assertInstanceOf(Profile::class, $profile);
        self::assertEquals($profileId, $profile->aggregateRootId());
        self::assertSame(2, $profile->playhead());
        self::assertSame('unknown', $profile->name());
    }
}
