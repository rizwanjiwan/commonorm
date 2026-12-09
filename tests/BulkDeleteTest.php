<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Query\Query;
use Tests\Support\LoadObserver;
use Tests\Support\RemovalObserver;

/** Exercise bounded bulk writes, SQL counts, and manager ownership using independent package data. */
class BulkDeleteTest extends PackageTestCase
{
    /** Real SQL records from this fixture's own DBAL middleware, reset before measured operations. */
    private TestHandler $queries;

    /** A filtered fetch join must select only keys, bypass hooks/cascades, and preserve the source.
     * @return void
     * @throws \Exception If generation, persistence, or deletion fails.
     */
    public function testBoundedSelectionSkipsHydrationEventsAndOrmCascades(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\BulkRecordQuery');
        $query = $class::create($manager)->joinOwner(true)->filterByTenantId(1)->filterByName('Alpha')
            ->orderByName()->distinct()->limit(1);
        $builder = $this->builder($query);
        $dql = $builder->getDQL();
        $parameters = $builder->getParameters()->toArray();
        $loads = new LoadObserver();
        $removals = new RemovalObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        $manager->getEventManager()->addEventListener([Events::preRemove], $removals);
        $this->queries->clear();
        self::assertSame(1, $query->deleteBulk());
        $this->assertIdentifierStatements(1);
        self::assertSame(0, $loads->count());
        self::assertSame(0, $removals->count());
        self::assertSame([], $manager->getUnitOfWork()->getIdentityMap());
        self::assertSame($dql, $builder->getDQL());
        self::assertSame($parameters, $builder->getParameters()->toArray());
        self::assertSame(1, $builder->getMaxResults());
        self::assertSame(0, $builder->getFirstResult());
        self::assertSame([1, 2, 3], $this->recordIds());
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM bulk_owner'));
        // The XML explicitly maps cascade-remove from a record to its owner. Bulk writes bypass it.
        self::assertNotEmpty($manager->getClassMetadata($this->generated('entities\\BulkRecord'))->getAssociationMapping('owner')->cascade);
    }

    /** A usual 500-row cleanup needs one key SELECT and one DELETE even with large payload values.
     * @return void
     * @throws \Exception If fixture creation, insertion, or deletion fails.
     */
    public function testFiveHundredRowsUseTwoStatements(): void
    {
        $manager = $this->buildFixture();
        $this->seedBatch(501);
        $class = $this->generated('query\\BulkRecordQuery');
        $this->queries->clear();
        self::assertSame(500, $class::create($manager)->filterByTenantId(9)->orderById()->limit(500)->deleteBulk());
        $this->assertIdentifierStatements(1);
        self::assertSame([1500], $manager->getConnection()->fetchFirstColumn('SELECT id FROM bulk_bulkrecord WHERE tenant_id = 9'));
    }

    /** Empty results execute one SELECT; a zero limit executes neither SQL nor transaction commands.
     * @param int $limit Requested bounded maximum.
     * @param int $expectedStatements Number of SQL statements permitted for this empty operation.
     * @return void
     * @throws \Exception If fixture creation or deletion fails.
     */
    #[DataProvider('emptyWindows')]
    public function testEmptyWindowsDoNotWrite(int $limit, int $expectedStatements): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\BulkRecordQuery');
        $this->queries->clear();
        self::assertSame(0, $class::create($manager)->filterByName('Absent')->limit($limit)->deleteBulk());
        self::assertCount($expectedStatements, $this->statements());
        if ($limit === 0) { self::assertSame([], $this->queries->getRecords()); }
        self::assertSame([0, 1, 2, 3], $this->recordIds());
    }

    /** Supply both empty-selection routes independently of the bulk implementation.
     * @return iterable<string, array{int, int}> Limit and independently expected SQL count.
     */
    public static function emptyWindows(): iterable
    {
        yield 'no matches' => [5, 1];
        yield 'zero limit' => [0, 0];
    }

    /** Root ordering, identifier tie breakers, and a concrete offset define the exact deleted window.
     * @param string $order Root field and direction, or empty for default identifier order.
     * @param int $offset Number of matching roots to retain before the window.
     * @param list<int> $remaining Independently expected surviving identifiers.
     * @return void
     * @throws \Exception If fixture setup or deletion fails.
     */
    #[DataProvider('orderedWindows')]
    public function testStableRootWindows(string $order, int $offset, array $remaining): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\BulkRecordQuery');
        $query = $class::create($manager)->offset($offset)->limit(1);
        if ($order !== '') { $this->builder($query)->orderBy('e.'.substr($order, 0, strpos($order, ' ')), substr($order, strpos($order, ' ') + 1)); }
        $dql = $this->builder($query)->getDQL();
        self::assertSame(1, $query->deleteBulk());
        self::assertSame($remaining, $this->recordIds());
        self::assertSame($dql, $this->builder($query)->getDQL());
        self::assertSame($offset, $this->builder($query)->getFirstResult());
    }

    /** Distinguish default order, tied names, descending order, and retained offsets.
     * @return iterable<string, array{string, int, list<int>}> Order, offset, and survivors.
     */
    public static function orderedWindows(): iterable
    {
        yield 'default zero key' => ['', 0, [1, 2, 3]];
        yield 'tied names use identifier' => ['name ASC', 1, [0, 2, 3]];
        yield 'descending names' => ['name DESC', 1, [0, 1, 2]];
        yield 'descending identifier retained' => ['id DESC', 1, [0, 1, 3]];
    }

    /** Named OR groups, immutable dates, enum lists, and joined filters keep their DBAL types.
     * @return void
     * @throws \Exception If fixture setup, conversion, or deletion fails.
     */
    public function testConvertedBindingsAndNamedSearches(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\BulkRecordQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create($manager)->filterByOwnerLabel('Owner')->filterByOwnerId(17)->filterByTenantId(1)
            ->filterBySearch('Absent', 'Open')->filterByState(['Open', 'Closed'], $comparison::IN)
            ->filterByCreated([new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02')], $comparison::IN)
            ->orderByOwnerId()->orderById()->limit(5);
        self::assertSame(1, $query->deleteBulk());
        self::assertSame([1, 2, 3], $this->recordIds());
    }

    /** Complete tuples prevent a crossed pair from being removed by separate component IN lists.
     * @return void
     * @throws \Exception If fixture setup or deletion fails.
     */
    public function testCompositeIdentifiersStayPaired(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\PairQuery');
        $this->queries->clear();
        self::assertSame(2, $class::create($manager)->orderByLabel()->limit(2)->deleteBulk());
        $this->assertIdentifierStatements(2);
        self::assertSame([['left_id' => 1, 'right_id' => 2], ['left_id' => 2, 'right_id' => 1]],
            $manager->getConnection()->fetchAllAssociative('SELECT left_id, right_id FROM bulk_pair ORDER BY left_id, right_id'));
    }

    /** Scalar enum identifiers must round-trip through conversion rather than binding stored ordinals.
     * @return void
     * @throws \Exception If enum conversion, fixture setup, or deletion fails.
     */
    public function testCustomIdentifierTypeIsConverted(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\EnumKeyQuery');
        self::assertSame(1, $class::create($manager)->filterById('Open')->limit(1)->deleteBulk());
        self::assertSame([1], $manager->getConnection()->fetchFirstColumn('SELECT id FROM bulk_enumkey'));
    }

    /** Parameter-budget chunking preserves the exact root count for both scalar and composite keys.
     * @param bool $composite Whether each complete identifier consumes two parameters.
     * @return void
     * @throws \Exception If insertion, conversion, or chunked deletion fails.
     */
    #[DataProvider('keyShapes')]
    public function testParameterBudgetChunksCompleteKeys(bool $composite): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\'.($composite ? 'Pair' : 'BulkRecord'));
        for ($index = 0; $index < 901; $index++) {
            $model = $composite
                ? (new $class())->setLeftId(1000 + $index)->setRightId(7)->setLabel('Batch')
                : (new $class())->setId(1000 + $index)->setName('Batch')->setTenantId(9)->setState('Open')
                    ->setCreated(new DateTimeImmutable('2026-01-01'))->setPayload('batch')->setVersion(1);
            $manager->persist($model);
        }
        $manager->flush();
        $manager->clear();
        $queryClass = $this->generated('query\\'.($composite ? 'PairQuery' : 'BulkRecordQuery'));
        $query = $queryClass::create($manager)->limit(901);
        if ($composite) { $query->filterByRightId(7); }
        else { $query->filterByTenantId(9); }
        $this->queries->clear();
        self::assertSame(901, $query->deleteBulk());
        $this->assertIdentifierStatements($composite ? 2 : 1, $composite ? 3 : 2);
        self::assertSame(4, $queryClass::create($manager)->count());
    }

    /** Exercise one-parameter and paired-parameter key budgets.
     * @return iterable<string, array{bool}> Whether the tested key is composite.
     */
    public static function keyShapes(): iterable
    {
        yield 'single scalar' => [false];
        yield 'complete composite' => [true];
    }

    /** A caller can roll back the deletion on the same connection without the method committing it.
     * @return void
     * @throws \Exception If fixture setup, transaction handling, or deletion fails.
     */
    public function testCallerRollbackRetainsConnectionAndTransaction(): void
    {
        $manager = $this->buildFixture();
        $connection = $manager->getConnection();
        $class = $this->generated('query\\BulkRecordQuery');
        $connection->beginTransaction();
        try {
            self::assertSame(2, $class::create($manager)->limit(2)->deleteBulk());
            self::assertSame($connection, $manager->getConnection());
            self::assertSame(1, $connection->getTransactionNestingLevel());
            self::assertSame([2, 3], $this->recordIds());
        } finally { $connection->rollBack(); }
        self::assertSame([0, 1, 2, 3], $this->recordIds());
    }

    /** Repeated calls advance a bounded deterministic cleanup without changing the source query.
     * @return void
     * @throws \Exception If fixture creation, selection, or deletion fails.
     */
    public function testRepeatedBatchesKeepTheSameQueryDefinition(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\BulkRecordQuery');
        $query = $class::create($manager)->filterByTenantId(1)->limit(1);
        $dql = $this->builder($query)->getDQL();
        self::assertSame(1, $query->deleteBulk());
        self::assertSame([1, 2, 3], $this->recordIds());
        self::assertSame(1, $query->deleteBulk());
        self::assertSame([2, 3], $this->recordIds());
        self::assertSame(1, $query->deleteBulk());
        self::assertSame([2], $this->recordIds());
        self::assertSame(0, $query->deleteBulk());
        self::assertSame($dql, $this->builder($query)->getDQL());
    }

    /** The documented dedicated manager shares the caller transaction and preserves its pending edit.
     * @return void
     * @throws \Exception If fixture setup, manager creation, deletion, or rollback fails.
     */
    public function testDedicatedManagerPreservesOtherManagedWork(): void
    {
        $manager = $this->buildFixture();
        $recordClass = $this->generated('entities\\BulkRecord');
        $target = $manager->find($recordClass, 0);
        $unrelated = $manager->find($recordClass, 2);
        $unrelated->setName('Pending edit');
        $connection = $manager->getConnection();
        $connection->beginTransaction();
        $cleanupManager = $this->project->createManager($connection);
        try {
            $class = $this->generated('query\\BulkRecordQuery');
            self::assertSame(1, $class::create($cleanupManager)->filterById(0)->limit(1)->deleteBulk());
            self::assertSame($connection, $cleanupManager->getConnection());
            self::assertSame(1, $connection->getTransactionNestingLevel());
            self::assertSame([], $cleanupManager->getUnitOfWork()->getIdentityMap());
            self::assertSame($target, $manager->find($recordClass, 0), 'Other managers also retain stale objects after a bulk write.');
            self::assertSame('Pending edit', $unrelated->getName());
            self::assertSame('Gamma', $connection->fetchOne('SELECT name FROM bulk_bulkrecord WHERE id = 2'));
            self::assertSame([1, 2, 3], $this->recordIds());
        } finally {
            $cleanupManager->close();
            $connection->rollBack();
        }
        self::assertTrue($manager->isOpen());
        self::assertTrue($manager->contains($unrelated));
        self::assertSame([0, 1, 2, 3], $this->recordIds());
    }

    /** Default execution rejects loaded models, pending inserts, and scheduled removals before SQL.
     * @param string $state Kind of existing manager state that a dedicated cleanup manager avoids.
     * @return void
     * @throws \Exception If fixture setup or manager-state preparation fails.
     */
    #[DataProvider('managedStates')]
    public function testManagedStateNeedsExplicitPermission(string $state): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Owner');
        if ($state === 'pending insert') {
            $pendingClass = $this->generated('entities\\PendingRecord');
            $manager->persist((new $pendingClass())->setLabel('Pending'));
            self::assertSame(0, $manager->getUnitOfWork()->size(), 'A generated-ID insert is pending outside the identity map.');
        }
        else {
            $owner = $manager->find($class, 17);
            if ($state === 'scheduled removal') { $manager->remove($owner); }
        }
        $queryClass = $this->generated('query\\BulkRecordQuery');
        $this->queries->clear();
        try {
            $queryClass::create($manager)->limit(1)->deleteBulk();
            self::fail('Existing managed state needs explicit permission.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('allowStaleManagedState', $exception->getMessage());
            self::assertSame([], $this->queries->getRecords());
        }
        self::assertSame([0, 1, 2, 3], $this->recordIds());
    }

    /** Include pending rows that do not yet appear in the manager's identity map.
     * @return iterable<string, array{string}> Independently prepared managed-state categories.
     */
    public static function managedStates(): iterable
    {
        yield 'loaded model' => ['loaded'];
        yield 'scheduled insert' => ['pending insert'];
        yield 'scheduled removal' => ['scheduled removal'];
    }

    /** Explicit acceptance leaves stale targets, unrelated edits, inserts, and removals untouched.
     * @return void
     * @throws \Exception If setup, loading, persistence scheduling, or deletion fails.
     */
    public function testAcceptedManagedStateIsNeitherFlushedNorCleared(): void
    {
        $manager = $this->buildFixture();
        $recordClass = $this->generated('entities\\BulkRecord');
        $target = $manager->find($recordClass, 0);
        $unrelated = $manager->find($recordClass, 2);
        $unrelated->setName('Pending edit');
        $ownerClass = $this->generated('entities\\Owner');
        $pending = (new $ownerClass())->setId(99)->setLabel('Pending insert');
        $manager->persist($pending);
        $pairClass = $this->generated('entities\\Pair');
        $removedLater = $manager->find($pairClass, ['leftId' => 1, 'rightId' => 1]);
        $manager->remove($removedLater);
        $identityMap = $manager->getUnitOfWork()->getIdentityMap();
        $insertions = $manager->getUnitOfWork()->getScheduledEntityInsertions();
        $deletions = $manager->getUnitOfWork()->getScheduledEntityDeletions();
        $queryClass = $this->generated('query\\BulkRecordQuery');
        self::assertSame(1, $queryClass::create($manager)->filterById(0)->limit(1)->deleteBulk(allowStaleManagedState: true));
        self::assertSame($target, $manager->find($recordClass, 0), 'The identity map intentionally still returns the deleted model.');
        self::assertTrue($manager->contains($target));
        self::assertSame($identityMap, $manager->getUnitOfWork()->getIdentityMap());
        self::assertSame($insertions, $manager->getUnitOfWork()->getScheduledEntityInsertions());
        self::assertSame($deletions, $manager->getUnitOfWork()->getScheduledEntityDeletions());
        self::assertSame('Pending edit', $unrelated->getName());
        self::assertSame('Gamma', $manager->getConnection()->fetchOne('SELECT name FROM bulk_bulkrecord WHERE id = 2'));
        self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM bulk_owner WHERE id = 99'));
        self::assertSame(4, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM bulk_pair'));
        self::assertSame([1, 2, 3], $this->recordIds());
    }

    /** Database versions do not add an implicit optimistic check to an explicitly accepted bulk write.
     * @return void
     * @throws \Exception If fixture setup, loading, SQL mutation, or deletion fails.
     */
    public function testImplicitVersionChecksAreBypassed(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\BulkRecord');
        $model = $manager->find($class, 0);
        $manager->getConnection()->executeStatement('UPDATE bulk_bulkrecord SET version = 99 WHERE id = 0');
        $queryClass = $this->generated('query\\BulkRecordQuery');
        self::assertSame(1, $queryClass::create($manager)->filterById(0)->limit(1)->deleteBulk(allowStaleManagedState: true));
        self::assertSame(1, $model->getVersion());
        self::assertSame([1, 2, 3], $this->recordIds());
    }

    /** Database cascades remain enabled and their child deletions are excluded from the root return.
     * @return void
     * @throws \Exception If fixture setup, native DDL, or deletion fails.
     */
    public function testDatabaseCascadesApplyWithoutInflatingTheCount(): void
    {
        $manager = $this->buildFixture();
        $connection = $manager->getConnection();
        $connection->executeStatement('CREATE TABLE bulk_children (id INTEGER NOT NULL PRIMARY KEY, record_id INTEGER NOT NULL, FOREIGN KEY (record_id) REFERENCES bulk_bulkrecord (id) ON DELETE CASCADE)');
        $connection->executeStatement('INSERT INTO bulk_children (id, record_id) VALUES (1, 0), (2, 0), (3, 1)');
        $class = $this->generated('query\\BulkRecordQuery');
        self::assertSame(2, $class::create($manager)->limit(2)->deleteBulk());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM bulk_children'));
        self::assertSame([2, 3], $this->recordIds());
    }

    /** A late foreign-key failure rolls back owned chunks and leaves caller transactions caller-owned.
     * @param bool $callerTransaction Whether the test, rather than deleteBulk(), owns the transaction.
     * @return void
     * @throws \Exception If fixture creation, insertion, or transaction cleanup fails unexpectedly.
     */
    #[DataProvider('transactionOwners')]
    public function testLateChunkFailurePropagatesWithoutRetries(bool $callerTransaction): void
    {
        $manager = $this->buildFixture();
        $this->seedBatch(901);
        $connection = $manager->getConnection();
        $connection->executeStatement('CREATE TABLE bulk_references (record_id INTEGER NOT NULL, FOREIGN KEY (record_id) REFERENCES bulk_bulkrecord (id))');
        $connection->executeStatement('INSERT INTO bulk_references (record_id) VALUES (1900)');
        $class = $this->generated('query\\BulkRecordQuery');
        if ($callerTransaction) { $connection->beginTransaction(); }
        $this->queries->clear();
        try {
            $class::create($manager)->filterByTenantId(9)->limit(901)->deleteBulk();
            self::fail('The last chunk must fail on its database foreign key.');
        } catch (ForeignKeyConstraintViolationException) {
            self::assertSame(3, count($this->statements()), 'One SELECT and two attempted DELETEs establish that the failure was not retried.');
            self::assertSame($callerTransaction, $connection->isTransactionActive());
            if ($callerTransaction) {
                self::assertSame(1, $connection->getTransactionNestingLevel());
                self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM bulk_bulkrecord WHERE tenant_id = 9'));
            }
        } finally {
            if ($callerTransaction && $connection->isTransactionActive()) { $connection->rollBack(); }
        }
        self::assertSame(901, (int) $connection->fetchOne('SELECT COUNT(*) FROM bulk_bulkrecord WHERE tenant_id = 9'));
        self::assertTrue($manager->isOpen());
    }

    /** Distinguish automatic whole-batch rollback from rollback owned by an existing caller.
     * @return iterable<string, array{bool}> Whether the caller begins the transaction.
     */
    public static function transactionOwners(): iterable
    {
        yield 'owned batch' => [false];
        yield 'caller transaction' => [true];
    }

    /** Unsupported query shapes must be rejected before selecting identifiers or attempting writes.
     * @param string $shape Independently constructed unsupported query modification.
     * @return void
     * @throws \Exception If fixture generation or unsupported-shape preparation fails unexpectedly.
     */
    #[DataProvider('unsupportedShapes')]
    public function testUnsupportedShapesDoNotExecuteSql(string $shape): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\BulkRecordQuery');
        $query = $class::create($manager)->limit(2);
        $builder = $this->builder($query);
        if ($shape === 'unbounded') { $query->limit(null); }
        elseif ($shape === 'negative native limit') { $builder->setMaxResults(-1); }
        elseif ($shape === 'negative native offset') { $builder->setFirstResult(-1); }
        elseif ($shape === 'grouping') { $builder->groupBy('e.tenantId'); }
        elseif ($shape === 'having') { $builder->having('COUNT(e.id) > 0'); }
        elseif ($shape === 'multiple roots') { $builder->from($this->generated('entities\\Owner'), 'another'); }
        elseif ($shape === 'arbitrary multiplying join') { $builder->innerJoin($this->generated('entities\\BulkRecord'), 'peer', 'WITH', 'peer.tenantId = e.tenantId'); }
        elseif ($shape === 'related ordering') { $query->joinOwner(); $builder->orderBy('related_owner.label', 'ASC'); }
        elseif ($shape === 'expression ordering') { $builder->orderBy('LOWER(e.name)', 'ASC'); }
        elseif ($shape === 'aggregate selection') { $builder->addSelect('COUNT(e.id)'); }
        elseif ($shape === 'root indexing') { $builder->indexBy('e', 'e.id'); }
        elseif ($shape === 'join indexing') { $builder->leftJoin('e.owner', 'owner', null, null, 'owner.id'); }
        elseif ($shape === 'query hint') { $builder->setHint(\Doctrine\ORM\Query::HINT_FORCE_PARTIAL_LOAD, true); }
        elseif ($shape === 'association identifier') { $profileClass = $this->generated('query\\ProfileQuery'); $query = $profileClass::create($manager)->limit(2); }
        elseif ($shape === 'unfinished group') { $query->beginIncompleteGroup(); }
        elseif ($shape === 'collection join') {
            $ownerClass = $this->generated('entities\\Owner');
            $manager->getClassMetadata($ownerClass)->mapOneToMany(['fieldName' => 'records', 'targetEntity' => $this->generated('entities\\BulkRecord'), 'mappedBy' => 'owner']);
            $ownerQuery = $this->generated('query\\OwnerQuery');
            $query = $ownerQuery::create($manager)->limit(2);
            $this->builder($query)->leftJoin('e.records', 'record');
        }
        $this->queries->clear();
        try {
            $query->deleteBulk();
            self::fail('Unsupported shape must not reach a write: '.$shape);
        } catch (LogicException) { self::assertSame([], $this->queries->getRecords()); }
        self::assertSame([0, 1, 2, 3], $this->recordIds());
    }

    /** Cover shape changes that would otherwise discard bounds or change selected root semantics.
     * @return iterable<string, array{string}> Unsupported query shapes.
     */
    public static function unsupportedShapes(): iterable
    {
        foreach (['unbounded', 'negative native limit', 'negative native offset', 'grouping', 'having', 'multiple roots', 'arbitrary multiplying join', 'related ordering',
            'expression ordering', 'aggregate selection', 'root indexing', 'join indexing', 'query hint',
            'association identifier', 'unfinished group', 'collection join'] as $shape) {
            yield $shape => [$shape];
        }
    }

    /** Generate standalone XML models and seed an intentionally chosen order, relationships, and keys.
     * Called after setUp() so the MySQL subclass can first select its uniquely owned test database.
     * @return EntityManagerInterface Seeded manager with an empty identity map and observed DBAL SQL.
     * @throws \Exception If mapping generation, schema creation, type registration, or persistence fails.
     */
    protected function buildFixture(): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $enumType = 'bulk_state_'.substr(hash('sha256', $this->configuration->namespace), 0, 12);
        $enumOptions = '<options><option name="commonormEnumValues"><option name="0">Open</option><option name="1">Closed</option></option></options>';
        $definitions = [
            'Owner' => '<id name="id" type="integer"/><field name="label" type="string" length="80"/>',
            'PendingRecord' => '<id name="id" type="integer"><generator strategy="IDENTITY"/></id><field name="label" type="string" length="80"/>',
            'BulkRecord' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/>'
                .'<field name="tenantId" column="tenant_id" type="integer"/><field name="created" type="commonorm_timestamp"/>'
                .'<field name="state" type="'.$enumType.'">'.$enumOptions.'</field><field name="payload" type="text"/>'
                .'<field name="version" type="integer" version="true"/>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><cascade><cascade-remove/></cascade><join-column name="owner_id" referenced-column-name="id" nullable="true"/></many-to-one>',
            'Pair' => '<id name="leftId" column="left_id" type="integer"/><id name="rightId" column="right_id" type="integer"/><field name="label" type="string" length="80"/>',
            'EnumKey' => '<id name="id" type="'.$enumType.'">'.$enumOptions.'</id><field name="label" type="string" length="80"/>',
            'Profile' => '<id name="owner" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="false"/></one-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'bulk_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $querySource = file_get_contents(__DIR__.'/Fixtures/queries/BulkRecordQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/BulkRecordQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $querySource));
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('bulk-delete-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        $manager = $this->createSchema();
        $ownerClass = $this->generated('entities\\Owner');
        $owner = (new $ownerClass())->setId(17)->setLabel('Owner');
        $manager->persist($owner);
        $profileClass = $this->generated('entities\\Profile');
        $manager->persist((new $profileClass())->setOwner($owner)->setLabel('Profile'));
        $recordClass = $this->generated('entities\\BulkRecord');
        foreach ([0 => 'Alpha', 1 => 'Alpha', 2 => 'Gamma', 3 => 'Beta'] as $id => $name) {
            $record = (new $recordClass())->setId($id)->setName($name)->setTenantId($id === 2 ? 2 : 1)
                ->setCreated(new DateTimeImmutable('2026-01-0'.($id + 1)))->setState($id === 1 ? 'Closed' : 'Open')
                ->setPayload(str_repeat('Discarded payload. ', 200))->setVersion(1);
            if ($id < 2) { $record->setOwner($owner); }
            $manager->persist($record);
        }
        $pairClass = $this->generated('entities\\Pair');
        $manager->persist((new $pairClass())->setLeftId(1)->setRightId(1)->setLabel('A'));
        $manager->persist((new $pairClass())->setLeftId(2)->setRightId(2)->setLabel('B'));
        $manager->persist((new $pairClass())->setLeftId(1)->setRightId(2)->setLabel('C'));
        $manager->persist((new $pairClass())->setLeftId(2)->setRightId(1)->setLabel('D'));
        $enumClass = $this->generated('entities\\EnumKey');
        $manager->persist((new $enumClass())->setId('Open')->setLabel('Zero'));
        $manager->persist((new $enumClass())->setId('Closed')->setLabel('One'));
        $manager->flush();
        $manager->clear();
        return $manager;
    }

    /** Add a bounded batch with independent tenant and identifier values for count/failure tests.
     * @param int $count Number of rows, starting at identifier 1000 in tenant 9.
     * @return void
     * @throws \Exception If persistence fails.
     */
    private function seedBatch(int $count): void
    {
        $manager = $this->project->getDefaultManager();
        $class = $this->generated('entities\\BulkRecord');
        for ($index = 0; $index < $count; $index++) {
            $manager->persist((new $class())->setId(1000 + $index)->setName('Batch')->setTenantId(9)->setState('Open')
                ->setCreated(new DateTimeImmutable('2026-01-01'))->setPayload(str_repeat('Large payload. ', 200))->setVersion(1));
        }
        $manager->flush();
        $manager->clear();
    }

    /** Check SELECT column count and actual DELETE count, excluding transaction log records.
     * @param int $keyColumns Number of identifier components allowed in the SELECT list.
     * @param int $deleteCount Independently expected DELETE statements for the tested batch.
     * @return void
     */
    private function assertIdentifierStatements(int $keyColumns, int $deleteCount = 1): void
    {
        $statements = $this->statements();
        self::assertCount(1 + $deleteCount, $statements);
        self::assertMatchesRegularExpression('/^SELECT\s/i', $statements[0]);
        $selection = substr($statements[0], 0, stripos($statements[0], ' FROM '));
        self::assertSame($keyColumns, substr_count($selection, ',') + 1);
        self::assertStringNotContainsString('.payload', $selection);
        self::assertStringNotContainsString('.name', $selection);
        self::assertStringNotContainsString('.label', $selection);
        self::assertStringNotContainsString('.version', $selection);
        foreach (array_slice($statements, 1) as $statement) {
            self::assertMatchesRegularExpression('/^DELETE\s/i', $statement);
            self::assertLessThanOrEqual(900, substr_count($statement, '?'));
        }
    }

    /** Extract only executed SQL from the real middleware's framework log records.
     * @return list<string> SQL statements in execution order, excluding transaction-only messages.
     */
    private function statements(): array
    {
        $statements = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql'])) { $statements[] = $record->context['sql']; }
        }
        return $statements;
    }

    /** Read surviving identifiers without loading ORM entities or changing their managed state.
     * @return list<int> Independently stored record identifiers in numeric order.
     * @throws \Doctrine\DBAL\Exception If verification SQL fails.
     */
    private function recordIds(): array
    {
        return $this->project->getDefaultManager()->getConnection()->fetchFirstColumn('SELECT id FROM bulk_bulkrecord ORDER BY id');
    }

    /** Inspect a concrete query's builder without adding diagnostic operations to the public API.
     * @param Query<object> $query Generated fixture query under test.
     * @return QueryBuilder Existing Doctrine builder owned by that query.
     */
    private function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }
}
