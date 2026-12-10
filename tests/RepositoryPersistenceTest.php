<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\Exception\EntityMissingAssignedId;
use Doctrine\ORM\ORMInvalidArgumentException;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use rizwanjiwan\commonorm\Generation\Generator;
use Tests\Support\PersistenceObserver;
use TypeError;

/** Verify deferred writes and bounded manager state through independently specified generated models. */
class RepositoryPersistenceTest extends PackageTestCase
{
    /** Observe actual statements on only this test's connection. */
    protected TestHandler $queries;
    /** Distinguish persistence callbacks from explicit flushes and completed ORM inserts. */
    private PersistenceObserver $observer;

    /** New models receive ordinary callbacks, but no INSERT, identity value, or flush until requested.
     * @return void
     * @throws \Exception If fixture generation, persistence, or verification fails.
     */
    public function testPersistDefersInsertsGeneratedIdsAndFlushEvents(): void
    {
        $manager = $this->buildFixture(['Owner', 'Record']);
        $ownerClass = $this->generated('entities\\Owner');
        $recordClass = $this->generated('entities\\Record');
        $owner = (new $ownerClass())->setId(17)->setName('Owner');
        $record = (new $recordClass())->setOwner($owner)->setLabel('Pending');
        $ownerClass::getRepository($manager)->persist($owner);
        $recordClass::getRepository($manager)->persist($record);
        self::assertSame([], $this->statements());
        self::assertSame(2, $this->observer->getPersistCount());
        self::assertSame(0, $this->observer->getFlushCount());
        self::assertSame(0, $this->observer->getInsertCount());
        self::assertNull($record->getId());
        self::assertTrue($manager->contains($owner));
        self::assertTrue($manager->contains($record));
        self::assertCount(2, $manager->getUnitOfWork()->getScheduledEntityInsertions());
        self::assertSame(0, $recordClass::getRepository($manager)->query()->count());
        self::assertSame(0, $this->observer->getFlushCount(), 'A normal read must not flush pending writes.');
        $manager->flush();
        self::assertSame(1, $this->observer->getFlushCount());
        self::assertSame(2, $this->observer->getInsertCount());
        self::assertCount(2, $this->statements('INSERT'));
        self::assertIsInt($record->getId());
        self::assertSame(17, $record->getOwnerId());
        self::assertSame(2, $manager->getUnitOfWork()->size());
        $id = $record->getId();
        $manager->clear();
        $loaded = $recordClass::getRepository($manager)->findPk($id);
        self::assertSame('Pending', $loaded->getLabel());
        self::assertSame('Owner', $loaded->getOwner()->getName());
    }

    /** Existing save() still flushes every pending model, including an unrelated deferred model.
     * @return void
     * @throws \Exception If fixture generation or immediate persistence fails.
     */
    public function testSaveStillFlushesTheEntirePendingUnitOfWork(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\GeneratedParent');
        $repository = $class::getRepository($manager);
        $pending = (new $class())->setLabel('Unrelated pending model');
        $saved = (new $class())->setLabel('Immediately saved');
        $repository->persist($pending);
        $repository->save($saved);
        self::assertIsInt($pending->getId());
        self::assertIsInt($saved->getId());
        self::assertSame(1, $this->observer->getFlushCount());
        self::assertSame(2, $this->observer->getInsertCount());
        self::assertCount(2, $this->statements('INSERT'));
        self::assertSame(2, $repository->query()->count());
    }

    /** Supply both inherited and generated persistence validation boundaries.
     * @return iterable<string, array{string}> Repository model whose persist() must reject another model.
     */
    public static function repositoryModels(): iterable
    {
        yield 'ordinary repository' => ['Record'];
        yield 'generated composite repository' => ['CompositeRecord'];
    }

    /** Wrong-model validation precedes callbacks, SQL, and generated component access.
     * @param string $name Model whose repository receives a different generated model.
     * @return void
     * @throws \Exception If fixture creation or validation verification fails.
     */
    #[DataProvider('repositoryModels')]
    public function testWrongModelIsRejectedBeforeSchedulingAnything(string $name): void
    {
        $manager = $this->buildFixture(['Owner', $name]);
        $class = $this->generated('entities\\'.$name);
        $wrongClass = $this->generated('entities\\Owner');
        $wrong = (new $wrongClass())->setId(17)->setName('Wrong model');
        try {
            $class::getRepository($manager)->persist($wrong);
            self::fail('A repository must reject a model from a different mapping.');
        } catch (TypeError $exception) {
            self::assertStringContainsString('expects '.$class, $exception->getMessage());
        }
        self::assertSame([], $this->statements());
        self::assertSame(0, $this->observer->getPersistCount());
        self::assertSame(0, $this->observer->getFlushCount());
        self::assertSame([], $manager->getUnitOfWork()->getScheduledEntityInsertions());
        self::assertFalse($manager->contains($wrong));
    }

    /** Calling persist() for a managed model leaves its update pending until explicit flush.
     * @return void
     * @throws \Exception If fixture creation, persistence, or reload fails.
     */
    public function testManagedChangesWaitForExplicitFlush(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\GeneratedParent');
        $repository = $class::getRepository($manager);
        $model = (new $class())->setLabel('Original');
        $repository->save($model);
        $id = $model->getId();
        $this->queries->clear();
        $this->observer->reset();
        $model->setLabel('Changed');
        $repository->persist($model);
        self::assertSame([], $this->statements());
        self::assertSame(0, $this->observer->getPersistCount());
        self::assertSame(0, $this->observer->getFlushCount());
        $manager->flush();
        self::assertCount(1, $this->statements('UPDATE'));
        self::assertSame(1, $this->observer->getFlushCount());
        $manager->clear();
        self::assertSame('Changed', $repository->findPk($id)->getLabel());
    }

    /** Cover assigned composite keys with and without native generation metadata.
     * @return iterable<string, array{string}> Model supplied with both identifier components.
     */
    public static function completeCompositeModels(): iterable
    {
        yield 'fully assigned mapping' => ['AssignedPair'];
        yield 'native generated mapping with explicit ID' => ['CompositeRecord'];
    }

    /** A complete supplied composite identifier uses ordinary ORM insertion at the chosen flush.
     * @param string $name Composite model supplied with both key components.
     * @return void
     * @throws \Exception If fixture generation, persistence, or complete-key reload fails.
     */
    #[DataProvider('completeCompositeModels')]
    public function testCompleteCompositeIdentifiersCanBeDeferred(string $name): void
    {
        $manager = $this->buildFixture([$name]);
        $class = $this->generated('entities\\'.$name);
        $repository = $class::getRepository($manager);
        $model = (new $class())->setId(37)->setGroupId(8)->setLabel('Explicit ID');
        $repository->persist($model);
        self::assertSame([], $this->statements());
        self::assertSame(0, $this->observer->getFlushCount());
        self::assertTrue($manager->contains($model));
        self::assertCount(1, $manager->getUnitOfWork()->getScheduledEntityInsertions());
        $manager->flush();
        self::assertCount(1, $this->statements('INSERT'));
        self::assertSame(1, $this->observer->getInsertCount());
        $manager->clear();
        $loaded = $repository->find(['id' => 37, 'groupId' => 8]);
        self::assertSame('Explicit ID', $loaded->getLabel());
        $loaded->setLabel('Managed update');
        $this->queries->clear();
        $repository->persist($loaded);
        self::assertSame([], $this->statements());
        $manager->flush();
        self::assertCount(1, $this->statements('UPDATE'));
        self::assertCount(0, $this->statements('INSERT'));
        $manager->clear();
        self::assertSame('Managed update', $repository->find(['id' => 37, 'groupId' => 8])->getLabel());
    }

    /** Supplying the native component does not bypass Doctrine's validation of other assigned key parts.
     * @return void
     * @throws \Exception If fixture generation or failure verification fails unexpectedly.
     */
    public function testMissingAssignedCompositePartUsesDoctrineValidation(): void
    {
        $manager = $this->buildFixture(['CompositeRecord']);
        $class = $this->generated('entities\\CompositeRecord');
        $model = (new $class())->setId(37)->setLabel('Missing group ID');
        try {
            $class::getRepository($manager)->persist($model);
            self::fail('The existing Doctrine boundary must reject an incomplete assigned composite key.');
        } catch (EntityMissingAssignedId $exception) {
            self::assertStringContainsString('groupId', $exception->getMessage());
        }
        self::assertSame([], $this->statements());
        self::assertSame(0, $this->observer->getFlushCount());
        self::assertSame([], $manager->getUnitOfWork()->getScheduledEntityInsertions());
    }

    /** The unsupported native deferred path fails before touching unrelated pending work.
     * @return void
     * @throws \Exception If fixture creation or verification fails.
     */
    public function testMissingGeneratedCompositeIdIsRejectedWithoutSqlOrFlush(): void
    {
        $manager = $this->buildFixture(['GeneratedParent', 'CompositeRecord']);
        $parentClass = $this->generated('entities\\GeneratedParent');
        $class = $this->generated('entities\\CompositeRecord');
        $pending = (new $parentClass())->setLabel('Unrelated pending model');
        $parentClass::getRepository($manager)->persist($pending);
        $model = (new $class())->setGroupId(8)->setLabel('Requires native insertion');
        try {
            $class::getRepository($manager)->persist($model);
            self::fail('A missing generated composite component cannot be deferred through ORM.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('persist() cannot defer', $exception->getMessage());
            self::assertStringContainsString('use save()', $exception->getMessage());
        }
        self::assertSame([], $this->statements());
        self::assertNull($model->getId());
        self::assertNull($pending->getId());
        self::assertFalse($manager->contains($model));
        self::assertSame(0, $this->observer->getFlushCount());
        self::assertCount(1, $manager->getUnitOfWork()->getScheduledEntityInsertions());
        $manager->flush();
        self::assertCount(1, $this->statements('INSERT'));
        self::assertSame(0, $class::getRepository($manager)->query()->count());
    }

    /** Native composite save() inserts immediately without flushing or committing other pending models.
     * @return void
     * @throws \Exception If fixture creation, native insertion, rollback, or verification fails.
     */
    public function testNativeCompositeSavePreservesPendingWorkAndCallerTransaction(): void
    {
        $manager = $this->buildFixture(['GeneratedParent', 'CompositeRecord']);
        $connection = $manager->getConnection();
        $parentClass = $this->generated('entities\\GeneratedParent');
        $class = $this->generated('entities\\CompositeRecord');
        $pending = (new $parentClass())->setLabel('Unrelated pending model');
        $model = (new $class())->setGroupId(8)->setLabel('Native insert');
        $connection->beginTransaction();
        try {
            $parentClass::getRepository($manager)->persist($pending);
            $class::getRepository($manager)->save($model);
            self::assertCount(1, $this->statements('INSERT'));
            self::assertIsInt($model->getId());
            self::assertFalse($manager->contains($model));
            self::assertNull($pending->getId());
            self::assertSame(0, $this->observer->getFlushCount());
            self::assertSame(0, $this->observer->getInsertCount());
            self::assertSame(1, $connection->getTransactionNestingLevel());
            self::assertSame($connection, $manager->getConnection());
        } finally {
            $connection->rollBack();
            $manager->clear();
        }
        self::assertSame(0, $class::getRepository($manager)->query()->count());
        self::assertSame(0, $parentClass::getRepository($manager)->query()->count());
        self::assertIsInt($model->getId(), 'Rollback cannot remove an ID already assigned to a PHP object.');
    }

    /** Object references let ordinary new parents and children receive generated IDs in one flush.
     * @return void
     * @throws \Exception If fixture generation, association assignment, or persistence fails.
     */
    public function testNewRelatedModelsCanBePersistedBeforeEitherHasAnId(): void
    {
        $manager = $this->buildFixture(['GeneratedParent', 'GeneratedChild']);
        $parentClass = $this->generated('entities\\GeneratedParent');
        $childClass = $this->generated('entities\\GeneratedChild');
        $parent = (new $parentClass())->setLabel('New parent');
        $child = (new $childClass())->setParent($parent)->setLabel('New child');
        // Register the child first to exercise Doctrine's dependency ordering at flush.
        $childClass::getRepository($manager)->persist($child);
        $parentClass::getRepository($manager)->persist($parent);
        self::assertNull($parent->getId());
        self::assertNull($child->getId());
        self::assertNull($child->getParentId());
        self::assertSame([], $this->statements());
        $manager->flush();
        self::assertSame($parent->getId(), $child->getParentId());
        self::assertIsInt($child->getId());
        self::assertCount(2, $this->statements('INSERT'));
        self::assertSame(1, $this->observer->getFlushCount());
        $id = $child->getId();
        $manager->clear();
        $loaded = $childClass::getRepository($manager)->query()->filterById($id)->joinParent(true)->requireOne();
        self::assertSame('New parent', $loaded->getParent()->getLabel());
        self::assertSame('New child', $loaded->getLabel());
    }

    /** Foreign keys do not add implicit cascade-persist behavior to the repository API.
     * @return void
     * @throws \Exception If fixture creation or failure verification fails unexpectedly.
     */
    public function testUnpersistedRelatedModelUsesDoctrineFailureBoundary(): void
    {
        $manager = $this->buildFixture(['GeneratedParent', 'GeneratedChild']);
        $parentClass = $this->generated('entities\\GeneratedParent');
        $childClass = $this->generated('entities\\GeneratedChild');
        $parent = (new $parentClass())->setLabel('Not persisted');
        $child = (new $childClass())->setParent($parent)->setLabel('Child');
        $childClass::getRepository($manager)->persist($child);
        self::assertSame([], $this->statements());
        try {
            $manager->flush();
            self::fail('The application must persist a new parent or explicitly configure cascade persist.');
        } catch (ORMInvalidArgumentException $exception) {
            self::assertStringContainsString('new entity was found', $exception->getMessage());
        }
        self::assertCount(0, $this->statements('INSERT'));
        self::assertFalse($manager->contains($parent));
        self::assertSame(1, $this->observer->getFlushCount());
    }

    /** Three source chunks preload only their owners, flush once each, and release the full identity map.
     * @return void
     * @throws \Exception If fixture generation, preloading, or persistence fails.
     */
    public function testMultiChunkImportBoundsPendingAndManagedModels(): void
    {
        $manager = $this->buildFixture(['Owner', 'ReportRow', 'Record']);
        $ownerClass = $this->generated('entities\\Owner');
        $recordClass = $this->generated('entities\\Record');
        $sourceClass = $this->generated('entities\\ReportRow');
        $comparison = $this->configuration->namespace.'\\Comparison';
        $sourceRepository = $sourceClass::getRepository($manager);
        $ownerRepository = $ownerClass::getRepository($manager);
        $repository = $recordClass::getRepository($manager);
        foreach ([1, 2, 3] as $id) { $manager->persist((new $ownerClass())->setId($id)->setName('Owner '.$id)); }
        foreach ([1, 2, 3, 4, 5, 6, 7] as $number) {
            $manager->persist((new $sourceClass())->setId($number)->setOwnerId((($number - 1) % 3) + 1)->setLabel('Row '.$number));
        }
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $this->observer->reset();
        $managedCounts = [];
        $cursor = null;
        do {
            $query = $sourceRepository->query()->orderById()->limit(3);
            if ($cursor !== null) { $query->filterById($cursor, $comparison::GREATER_THAN); }
            $rows = $query->find();
            self::assertLessThanOrEqual(3, count($rows));
            $hasRows = $rows !== [];
            if ($hasRows) {
                $ownerIds = [];
                foreach ($rows as $row) { $ownerIds[] = $row->getOwnerId(); }
                $owners = $ownerRepository->findPks($ownerIds);
                self::assertSame(count($rows) * 2, $manager->getUnitOfWork()->size());
                foreach ($rows as $row) {
                    $record = (new $recordClass())->setOwner($owners->get($row->getOwnerId()))->setLabel($row->getLabel());
                    $repository->persist($record);
                    $cursor = $row->getId();
                }
                self::assertCount(count($rows), $manager->getUnitOfWork()->getScheduledEntityInsertions());
                $manager->flush();
                $managedCounts[] = $manager->getUnitOfWork()->size();
                self::assertSame([], $manager->getUnitOfWork()->getScheduledEntityInsertions());
                $manager->clear();
                self::assertSame(0, $manager->getUnitOfWork()->size());
                self::assertFalse($manager->contains($record));
                self::assertSame($repository, $recordClass::getRepository($manager), 'Clear retains this manager and its repositories.');
                // Retained source lists, lookups, or loop variables would still hold detached objects in PHP.
                unset($owners, $record, $row);
            }
            unset($rows, $query, $ownerIds);
        } while ($hasRows);
        self::assertSame([9, 9, 3], $managedCounts);
        self::assertSame(3, $this->observer->getFlushCount());
        self::assertSame(7, $this->observer->getInsertCount());
        self::assertCount(7, $this->statements('SELECT'), 'Four bounded source reads, including the empty page, and three owner preloads.');
        self::assertCount(7, $this->statements('INSERT'), 'Each row still uses its own INSERT even with fewer flushes.');
        self::assertSame(7, $repository->query()->count());
        $labels = [];
        foreach ($repository->query()->orderById()->find() as $record) { $labels[] = $record->getLabel(); }
        self::assertSame(['Row 1', 'Row 2', 'Row 3', 'Row 4', 'Row 5', 'Row 6', 'Row 7'], $labels);
    }

    /** A caller-owned transaction can roll back writes across several explicit flush boundaries.
     * @return void
     * @throws \Exception If transaction setup, persistence, rollback, or verification fails.
     */
    public function testDeferredWritesRemainOnTheCallerConnectionAndRollbackTogether(): void
    {
        $manager = $this->buildFixture();
        $connection = $manager->getConnection();
        $class = $this->generated('entities\\GeneratedParent');
        $repository = $class::getRepository($manager);
        $models = [];
        $connection->beginTransaction();
        try {
            foreach (['First chunk', 'Second chunk'] as $label) {
                $model = (new $class())->setLabel($label);
                $models[] = $model;
                $repository->persist($model);
                $manager->flush();
                self::assertSame(1, $connection->getTransactionNestingLevel());
                self::assertSame($connection, $manager->getConnection());
            }
            self::assertSame(2, $repository->query()->count());
        } finally {
            $connection->rollBack();
            $manager->clear();
        }
        self::assertSame(0, $repository->query()->count());
        self::assertCount(2, $this->statements('INSERT'));
        foreach ($models as $model) { self::assertIsInt($model->getId()); }
    }

    /** Cover both standalone failure and failure inside an outer caller transaction.
     * @return iterable<string, array{bool}> Whether the caller opens an outer transaction.
     */
    public static function transactionModes(): iterable
    {
        yield 'standalone flush' => [false];
        yield 'caller transaction' => [true];
    }

    /** A failed explicit flush closes its manager; recovery retains its connection without replaying writes.
     * @param bool $transactional Whether the caller owns an outer transaction that it must resolve.
     * @return void
     * @throws \Exception If fixture creation, recovery, or failure verification fails unexpectedly.
     */
    #[DataProvider('transactionModes')]
    public function testFailedDeferredFlushRecoveryNeverRetries(bool $transactional): void
    {
        $manager = $this->buildFixture();
        $connection = $manager->getConnection();
        $class = $this->generated('entities\\GeneratedParent');
        $repository = $class::getRepository($manager);
        $rejected = new $class();
        $fresh = null;
        if ($transactional) { $connection->beginTransaction(); }
        try {
            $repository->persist($rejected);
            self::assertSame([], $this->statements());
            self::assertSame(0, $this->observer->getFlushCount());
            try {
                $manager->flush();
                self::fail('A missing required label must fail at explicit flush.');
            } catch (NotNullConstraintViolationException) {
                self::assertFalse($manager->isOpen());
            }
            self::assertCount(1, $this->statements('INSERT'), 'A failed write is attempted once.');
            try {
                $this->project->getDefaultManager();
                self::fail('The closed default must require explicit recovery.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('Discard the closed manager', $exception->getMessage());
            }
            $fresh = $this->project->recoverAfterFailure();
            self::assertNotSame($manager, $fresh);
            self::assertSame($connection, $fresh->getConnection());
            self::assertSame($transactional ? 1 : 0, $connection->getTransactionNestingLevel());
            self::assertFalse($fresh->contains($rejected));
            self::assertNotSame($repository, $class::getRepository($fresh));
            self::assertSame([], $fresh->getUnitOfWork()->getScheduledEntityInsertions());
        } finally {
            if ($connection->isTransactionActive()) { $connection->rollBack(); }
        }
        self::assertNotNull($fresh);
        $fresh->flush();
        self::assertCount(1, $this->statements('INSERT'), 'Recovery and an empty flush must not retry the rejected INSERT.');
        self::assertSame(0, $class::getRepository($fresh)->query()->count());
        try {
            $repository->persist((new $class())->setLabel('Old repository'));
            self::fail('A retained repository must not switch silently to the replacement manager.');
        } catch (EntityManagerClosed) {
            self::assertCount(1, $this->statements('INSERT'));
        }
        $valid = (new $class())->setLabel('Fresh repository');
        $class::getRepository($fresh)->persist($valid);
        $fresh->flush();
        self::assertSame(1, $class::getRepository($fresh)->query()->count());
        self::assertCount(2, $this->statements('INSERT'));
    }

    /** An explicit new job discards pending writes and requires repositories owned by the new manager.
     * @return void
     * @throws \Exception If fixture creation or replacement-manager verification fails.
     */
    public function testManagerReplacementDiscardsPendingWorkAndOldRepositoryOwnership(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\GeneratedParent');
        $repository = $class::getRepository($manager);
        $pending = (new $class())->setLabel('Discarded at job boundary');
        $repository->persist($pending);
        $fresh = $this->project->beginJob();
        self::assertFalse($manager->isOpen());
        self::assertSame($manager->getConnection(), $fresh->getConnection());
        self::assertNotSame($repository, $class::getRepository($fresh));
        self::assertFalse($fresh->contains($pending));
        self::assertNull($pending->getId());
        // SQLite manager setup may re-enable foreign keys; observe only the following empty flush.
        $this->queries->clear();
        $fresh->flush();
        self::assertSame([], $this->statements());
        self::assertSame(0, $class::getRepository($fresh)->query()->count());
    }

    /** Rebuilding refreshes repository bases and their persistence docs while preserving concrete files.
     * @return void
     * @throws \Exception If generation, file preservation, or public contract checks fail.
     */
    public function testRegenerationPreservesConcreteClassesAndPersistenceContract(): void
    {
        $manager = $this->buildFixture(['CompositeRecord']);
        $class = $this->generated('entities\\CompositeRecord');
        $root = $this->configuration->sourceDirectory;
        $concretePaths = [$root.'/entities/CompositeRecord.php', $root.'/repositories/CompositeRecordRepository.php',
            $root.'/query/CompositeRecordQuery.php'];
        $concreteSources = [];
        foreach ($concretePaths as $path) {
            $source = file_get_contents($path)."\n// Application-owned sentinel.\n";
            file_put_contents($path, $source);
            $concreteSources[$path] = $source;
        }
        $basePath = $root.'/repositories/base/CompositeRecordRepositoryBase.php';
        file_put_contents($basePath, file_get_contents($basePath)."\n// Stale generated base.\n");
        $generator = new Generator($this->configuration);
        self::assertSame([$basePath], $generator->build(true)->changedPaths);
        $generator->build();
        self::assertSame([], $generator->build(true)->changedPaths);
        foreach ($concreteSources as $path => $source) { self::assertSame($source, file_get_contents($path)); }
        $method = new ReflectionMethod($class::getRepository($manager), 'persist');
        self::assertSame('void', $method->getReturnType()->getName());
        self::assertStringContainsString('@param \\'.$class.' $model', $method->getDocComment());
        self::assertStringContainsString('@throws \\LogicException', $method->getDocComment());
    }

    /** Build small standard XML models and observe their real connection and persistence events.
     * The source rows, assigned owner, ordinary generated parent/child, and two composite mappings distinguish
     * each supported boundary without importing a consuming application's schema or data.
     * Generate only the models needed by each test to keep retained generated classes within
     * the full suite's existing memory limit. Callers include required relationship targets.
     * @param list<string> $modelNames Fixture model names, including any relationship targets.
     * @return EntityManagerInterface Manager owning the isolated schema and both observers.
     * @throws \Exception If fixture generation, connection creation, or schema creation fails.
     */
    protected function buildFixture(array $modelNames = ['GeneratedParent']): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $definitions = [
            'Owner' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/>',
            'ReportRow' => '<id name="id" type="integer"/><field name="ownerId" column="owner_id" type="integer"/>'
                .'<field name="label" type="string" length="80"/>',
            'Record' => '<id name="id" type="integer"><generator strategy="IDENTITY"/></id>'
                .'<field name="label" type="string" length="80"/>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'">'
                .'<join-column name="owner_id" referenced-column-name="id" nullable="false"/></many-to-one>',
            'GeneratedParent' => '<id name="id" type="integer"><generator strategy="IDENTITY"/></id>'
                .'<field name="label" type="string" length="80"/>',
            'GeneratedChild' => '<id name="id" type="integer"><generator strategy="IDENTITY"/></id>'
                .'<field name="label" type="string" length="80"/>'
                .'<many-to-one field="parent" target-entity="'.$this->generated('entities\\GeneratedParent').'">'
                .'<join-column name="parent_id" referenced-column-name="id" nullable="false"/></many-to-one>',
            'AssignedPair' => '<id name="id" type="integer"/><id name="groupId" column="group_id" type="integer"/>'
                .'<field name="label" type="string" length="80"/>',
            'CompositeRecord' => '<id name="id" type="integer"><options><option name="commonormGenerated">true</option></options></id>'
                .'<id name="groupId" column="group_id" type="integer"/><field name="label" type="string" length="80"/>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($modelNames as $name) {
            $content = $definitions[$name];
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'persistence_'.strtolower($name), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('persistence-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $manager = $this->project->createManager($connection);
        $this->project->useManager($manager);
        $this->createSchema();
        $this->observer = new PersistenceObserver();
        $manager->getEventManager()->addEventListener([Events::prePersist, Events::preFlush, Events::postPersist], $this->observer);
        $this->queries->clear();
        return $manager;
    }

    /** Read actual SQL statements, optionally restricting by their leading SQL verb.
     * Transaction-only log messages are excluded; failed statement attempts are retained.
     * @param string|null $verb SQL verb to include, or null for every observed statement.
     * @return list<string> SQL statements in execution order.
     */
    private function statements(?string $verb = null): array
    {
        $statements = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql'])) {
                $sql = $record->context['sql'];
                if ($verb === null || str_starts_with(strtoupper(ltrim($sql)), $verb.' ')) { $statements[] = $sql; }
            }
        }
        return $statements;
    }
}
