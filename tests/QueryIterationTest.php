<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Query\Query;
use Tests\Support\FailingLoadObserver;
use Tests\Support\LoadObserver;

/** Exercise public generated iteration APIs against independent mappings and observed native SQL. */
class QueryIterationTest extends PackageTestCase
{
    /** Records only this fixture connection's traffic; never retains hydrated models. */
    protected TestHandler $queries;

    /** Fetch joined owners with bounded roots, preserving filters and avoiding per-owner queries.
     * @return void
     * @throws \Exception If generation, hydration, cursor conversion, or assertions fail.
     */
    public function testBatchesUseBoundedSelectsAndExplicitManagerCleanup(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1)->joinOwner(fetch: true);
        $ids = [];
        $sizes = [];
        foreach ($query->batches(2) as $rows) {
            $sizes[] = count($rows);
            self::assertLessThanOrEqual(5, $manager->getUnitOfWork()->size(), 'Three roots including lookahead, plus at most two owners.');
            foreach ($rows as $row) {
                $ids[] = $row->getId();
                self::assertSame('Owner '.$row->getOwnerId(), $row->getOwner()->getName());
            }
            $manager->clear();
            unset($rows, $row);
        }
        self::assertSame([0, 7, 11, 22, 40], $ids);
        self::assertSame([2, 2, 1], $sizes);
        $this->assertSelectShape(3, 3);
        foreach ($this->statements() as $sql) { self::assertSame(1, substr_count($sql, ' JOIN ')); }
        self::assertSame(0, $manager->getUnitOfWork()->size());
        self::assertSame([], $this->builder($query)->getDQLPart('orderBy'), 'Default ordering belongs to the snapshot only.');
    }

    /** Complete multiples need no empty read; limits cap all batches together, including zero.
     * @param int $tenant Authorized partition, including an empty tenant.
     * @param int|null $limit Total output cap.
     * @param list<int> $expected Expected root IDs.
     * @param int $selects Expected SELECT count.
     * @return void
     * @throws \Exception If fixture or bounded traversal fails.
     */
    #[DataProvider('batchBounds')]
    public function testBatchLimitsAndEmptyInput(int $tenant, ?int $limit, array $expected, int $selects): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $ids = [];
        foreach ($class::create($manager)->filterByTenantId($tenant)->limit($limit)->batches(2) as $rows) {
            self::assertNotSame([], $rows);
            foreach ($rows as $row) { $ids[] = $row->getId(); }
            $manager->clear();
            unset($rows, $row);
        }
        self::assertSame($expected, $ids);
        self::assertCount($selects, $this->statements());
    }

    /** Enumerate independently expected boundary results, rather than deriving them from implementation.
     * @return iterable<string, array{int, int|null, list<int>, int}> Tenant, cap, IDs, and query count.
     */
    public static function batchBounds(): iterable
    {
        yield 'exact multiple' => [2, null, [3, 15, 30, 50], 2];
        yield 'cap across pages' => [1, 3, [0, 7, 11], 2];
        yield 'cap at boundary' => [1, 2, [0, 7], 1];
        yield 'zero cap' => [1, 0, [], 0];
        yield 'empty partition' => [99, null, [], 1];
    }

    /** Nonunique field ordering receives a stable primary-key tie breaker, in both directions.
     * @param string $field Generated ordering suffix.
     * @param bool $descending Whether the requested field order is descending.
     * @param list<int> $expected Literal expected ordering, including tied field values.
     * @return void
     * @throws \Exception If sorting or cursor conversion fails.
     */
    #[DataProvider('sortOrders')]
    public function testTiedOrderingAndDateConversion(string $field, bool $descending, array $expected): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $direction = $this->generated('SortDirection');
        $query = $class::create($manager)->filterByTenantId(1);
        $method = 'orderBy'.$field;
        $query->$method($descending ? $direction::DESC : $direction::ASC);
        $ids = [];
        foreach ($query->batches(2) as $rows) {
            foreach ($rows as $row) { $ids[] = $row->getId(); }
            $manager->clear();
            unset($rows, $row);
        }
        self::assertSame($expected, $ids);
        $this->assertSelectShape(3, 3);
    }

    /** Cover mapped integer and date ordering as well as an explicitly descending identifier.
     * @return iterable<string, array{string, bool, list<int>}> Ordering method suffix, direction, IDs.
     */
    public static function sortOrders(): iterable
    {
        yield 'integer ties' => ['Bucket', false, [7, 11, 0, 22, 40]];
        yield 'descending ties' => ['Bucket', true, [40, 0, 22, 7, 11]];
        yield 'date ties' => ['CreatedAt', false, [7, 11, 0, 22, 40]];
        yield 'descending key' => ['Id', true, [40, 22, 11, 7, 0]];
    }

    /** Snapshot filters and limits immediately, even if the source is changed before consumption.
     * @param bool $batched Whether to consume batches or the single SELECT iterator.
     * @return void
     * @throws \Exception If snapshot construction or execution fails.
     */
    #[DataProvider('iterationModes')]
    public function testSourceChangesDoNotAlterLazySnapshot(bool $batched): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1)->orderById()->limit(3);
        $results = $batched ? $query->batches(2) : $query->iterate();
        self::assertSame([], $this->statements(), 'Creating either iterable executes no SELECT.');
        $query->filterByTenantId(2)->limit(0);
        $ids = [];
        foreach ($results as $result) {
            $rows = $batched ? $result : [$result];
            foreach ($rows as $row) { $ids[] = $row->getId(); }
        }
        self::assertSame([0, 7, 11], $ids);
        self::assertCount($batched ? 2 : 1, $this->statements());
        self::assertSame(0, $this->builder($query)->getMaxResults());
    }

    /** The next cursor cannot be moved by edits to the last returned model or its sort field.
     * @return void
     * @throws \Exception If cursor capture or continued traversal fails.
     */
    public function testContinuationIsCapturedBeforeCallerChangesModels(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $ids = [];
        foreach ($class::create($manager)->filterByTenantId(1)->orderByBucket()->batches(2) as $rows) {
            foreach ($rows as $row) { $ids[] = $row->getId(); }
            $rows[count($rows) - 1]->setId(999)->setBucket(999);
            $manager->clear();
            unset($rows, $row);
        }
        self::assertSame([7, 11, 0, 22, 40], $ids);
        self::assertCount(3, $this->statements());
    }

    /** String cursors preserve leading zeroes and values beyond the PHP integer range.
     * @return void
     * @throws \Exception If string-key persistence or traversal fails.
     */
    public function testStringKeysAreNeverCastToIntegers(): void
    {
        $manager = $this->buildFixture(Types::STRING);
        $entity = $this->generated('entities\\ReportRow');
        $owner = $this->generated('entities\\Owner');
        $large = '922337203685477580812345';
        $manager->persist((new $entity())->setId($large)->setTenantId(1)->setLabel('Large key')->setBucket(1)
            ->setCreatedAt(new DateTimeImmutable('2026-01-01'))->setOwner($manager->getReference($owner, 101)));
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $class = $this->generated('query\\ReportRowQuery');
        $ids = [];
        foreach ($class::create($manager)->filterByTenantId(1)->batches(2) as $rows) {
            foreach ($rows as $row) { $ids[] = $row->getId(); }
            $manager->clear();
            unset($rows, $row);
        }
        $expected = [];
        foreach ([0, 7, 11, 22, 40] as $id) { $expected[] = str_pad((string) $id, 24, '0', STR_PAD_LEFT); }
        $expected[] = $large;
        self::assertSame($expected, $ids);
        self::assertCount(3, $this->statements());
    }

    /** EXISTS and conditional joins retain their bindings across cursor pages without fetching children.
     * @return void
     * @throws \Exception If nested predicates or their parameter bindings are lost.
     */
    public function testRelationshipPredicatesArePreservedAcrossBatches(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $query->useOwnerQuery()->asExists()->filterByName('Owner 101')->end();
        $query->useOwnerQuery('selected_owner')->asLeftJoin()->asJoinCondition()->filterByName('Owner 101')->end();
        $ids = [];
        foreach ($query->batches(1) as $rows) { $ids[] = $rows[0]->getId(); $manager->clear(); }
        self::assertSame([0, 11, 22], $ids);
        self::assertCount(3, $this->statements());
        foreach ($this->statements() as $sql) {
            self::assertStringContainsString('EXISTS', $sql);
            self::assertStringContainsString(' LEFT JOIN ', $sql);
        }
    }

    /** Streaming returns one entity at a time and can clear a dedicated manager without extra owner reads.
     * @return void
     * @throws \Exception If incremental hydration or listener cleanup fails.
     */
    public function testIterateUsesOneSelectAndIncrementalHydration(): void
    {
        $manager = $this->buildFixture();
        $loads = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        $class = $this->generated('query\\ReportRowQuery');
        $iterator = $class::create($manager)->filterByTenantId(1)->joinOwner(fetch: true)->orderById()->iterate();
        self::assertSame(0, $loads->count());
        $iterator->rewind();
        self::assertSame(2, $loads->count(), 'Only the first root and its fetched owner have been hydrated.');
        $ids = [];
        foreach ($iterator as $row) {
            $ids[] = $row->getId();
            self::assertSame('Owner '.$row->getOwnerId(), $row->getOwner()->getName());
            self::assertLessThanOrEqual(2, $manager->getUnitOfWork()->size());
            $manager->clear();
        }
        self::assertSame([0, 7, 11, 22, 40], $ids);
        self::assertCount(1, $this->statements());
        self::assertCount(0, $manager->getEventManager()->getListeners(Events::onClear));
    }

    /** An abandoned iterator must release Doctrine's hydrator listener without closing caller resources.
     * @param bool $batched Whether to stop after one batch or one streamed model.
     * @return void
     * @throws \Exception If first consumption or resource verification fails.
     */
    #[DataProvider('iterationModes')]
    public function testEarlyReleaseDoesNotReadAheadIntoAnotherQuery(bool $batched): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $iterator = $batched ? $query->batches(2) : $query->iterate();
        $iterator->rewind();
        self::assertCount(1, $this->statements());
        unset($iterator);
        self::assertCount(0, $manager->getEventManager()->getListeners(Events::onClear));
        self::assertTrue($manager->isOpen());
        self::assertTrue($manager->getConnection()->isConnected());
        self::assertSame(5, $query->count(), 'The caller connection remains usable after early release.');
    }

    /** Iteration must never flush or discard pending work, and zero limits execute no SELECT.
     * @param bool $batched Whether to use cursor batches or a single result.
     * @return void
     * @throws \Exception If fixture access or lifecycle assertions fail.
     */
    #[DataProvider('iterationModes')]
    public function testPendingWorkAndZeroLimitsRemainCallerOwned(bool $batched): void
    {
        $manager = $this->buildFixture();
        $owner = $this->generated('entities\\Owner');
        $pending = (new $owner())->setId(999)->setName('Pending');
        $manager->persist($pending);
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1)->limit(0);
        self::assertSame([], iterator_to_array($batched ? $query->batches() : $query->iterate()));
        self::assertSame([], $this->statements());
        $query->limit(1);
        iterator_to_array($batched ? $query->batches() : $query->iterate());
        self::assertContains($pending, $manager->getUnitOfWork()->getScheduledEntityInsertions());
        self::assertTrue($manager->contains($pending));
        self::assertFalse($manager->getConnection()->isTransactionActive());
        foreach ($this->queries->getRecords() as $record) { self::assertStringNotContainsString('INSERT', $record->context['sql'] ?? ''); }
    }

    /** Name both public traversal paths for contracts shared by their snapshot and lifecycle behavior.
     * @return iterable<string, array{bool}> Whether to use bounded batches.
     */
    public static function iterationModes(): iterable
    {
        yield 'single SELECT' => [false];
        yield 'bounded SELECTs' => [true];
    }

    /** Unsupported reads must fail at iterable creation, before any SELECT or partial output.
     * @param bool $batched Whether to request cursor batches.
     * @param string $shape Deliberately invalid builder shape.
     * @return void
     * @throws \Exception If independent fixture setup fails.
     */
    #[DataProvider('invalidShapes')]
    public function testUnsupportedShapesFailBeforeSql(bool $batched, string $shape): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager);
        $builder = $this->builder($query);
        match ($shape) {
            'scalar' => $builder->select('e.id'),
            'missing root' => $builder->select('related_owner'),
            'group' => $builder->groupBy('e.id'),
            'having' => $builder->having('COUNT(e.id) > 0'),
            'offset' => $builder->setFirstResult(1),
            'hint' => $builder->setHint('custom', true),
            'extra root' => $builder->from($this->generated('entities\\Owner'), 'peer'),
            'arbitrary join' => $builder->innerJoin($this->generated('entities\\Owner'), 'peer', 'WITH', 'peer.id = e.id'),
            'collection' => $query->withCollectionPagination(),
            'unfinished relation' => $query->useOwnerQuery()->asExists(),
            'nullable order' => $builder->orderBy('e.optionalLabel', 'ASC'),
            'expression order' => $builder->orderBy('ABS(e.id)', 'ASC'),
            'related order' => $builder->orderBy('related_owner.name', 'ASC'),
            'repeated order' => $builder->orderBy('e.id', 'ASC')->addOrderBy('e.id', 'DESC'),
            'reserved binding' => $builder->where('e.id > :dctrn_cursor_0')->setParameter('dctrn_cursor_0', 0),
            'composite key' => $manager->getClassMetadata($this->generated('entities\\ReportRow'))->setIdentifier(['id', 'tenantId']),
        };
        try {
            if ($batched) { $query->batches(); } else { $query->iterate(); }
            self::fail('Unsupported shape must fail: '.$shape);
        } catch (\LogicException $exception) {
            self::assertNotSame('', $exception->getMessage());
            self::assertSame([], $this->statements());
        }
    }

    /** Enumerate unsupported shapes independently of validator internals.
     * @return iterable<string, array{bool, string}> API mode and invalid shape.
     */
    public static function invalidShapes(): iterable
    {
        foreach (['scalar', 'missing root', 'group', 'having', 'offset', 'hint', 'extra root', 'arbitrary join', 'collection', 'unfinished relation'] as $shape) {
            yield 'stream '.$shape => [false, $shape];
            yield 'batch '.$shape => [true, $shape];
        }
        foreach (['nullable order', 'expression order', 'related order', 'repeated order', 'reserved binding', 'composite key'] as $shape) {
            yield 'batch '.$shape => [true, $shape];
        }
    }

    /** Invalid windows fail before SQL and cannot overflow Doctrine's lookahead arithmetic.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    public function testInvalidBatchSizesFailBeforeSql(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        foreach ([0, -1, PHP_INT_MAX] as $size) {
            try { $class::create($manager)->batches($size); self::fail('Invalid batch size must fail.'); }
            catch (\InvalidArgumentException $exception) { self::assertStringContainsString('batch size', $exception->getMessage()); }
        }
        self::assertSame([], $this->statements());
    }

    /** Hydration failures release their result/listener and cannot turn into an implicit retry.
     * @param bool $batched Whether to fail a cursor page or a streaming result.
     * @return void
     * @throws \Exception If fixture setup or the verification read fails.
     */
    #[DataProvider('iterationModes')]
    public function testHydrationFailureReleasesResourcesAndDoesNotRetry(bool $batched): void
    {
        $manager = $this->buildFixture();
        $manager->getEventManager()->addEventListener([Events::postLoad], new FailingLoadObserver());
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $iterator = $batched ? $query->batches(2) : $query->iterate();
        try { $iterator->rewind(); self::fail('The hydration hook must fail.'); }
        catch (\RuntimeException $exception) { self::assertSame('Fixture postLoad failure.', $exception->getMessage()); }
        self::assertCount(1, $this->statements());
        self::assertCount(0, $manager->getEventManager()->getListeners(Events::onClear));
        $iterator->next();
        self::assertFalse($iterator->valid());
        self::assertCount(1, $this->statements(), 'A failed traversal cannot retry the SELECT.');
        unset($iterator);
        self::assertTrue($manager->isOpen());
        self::assertSame(5, $query->count());
    }

    /** Rewinding a batch iterator after consumption must not repeat already processed models.
     * @return void
     * @throws \Exception If fixture setup or initial consumption fails.
     */
    public function testBatchIteratorCannotRewindOrReadWithoutStarting(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $iterator = $class::create($manager)->filterByTenantId(1)->batches(2);
        try { $iterator->next(); self::fail('Unstarted iteration must reject next().'); }
        catch (\LogicException $exception) { self::assertStringContainsString('Start batch iteration', $exception->getMessage()); }
        self::assertSame([], $this->statements());
        $iterator->rewind();
        self::assertSame(0, $iterator->key());
        self::assertTrue($iterator->valid());
        self::assertCount(2, $iterator->current());
        try { $iterator->rewind(); self::fail('A second traversal must be explicit.'); }
        catch (\LogicException $exception) { self::assertStringContainsString('single-pass', $exception->getMessage()); }
        self::assertCount(1, $this->statements());
    }

    /** Rebuilt bases retain the model generic while explaining each inherited iteration contract.
     * @return void
     * @throws \Exception If independent generation fails.
     */
    public function testGeneratedQueriesDocumentTypedInheritedIteration(): void
    {
        $this->buildFixture();
        $source = file_get_contents($this->configuration->sourceDirectory.'/query/base/ReportRowQueryBase.php');
        self::assertStringContainsString('Inherits iterate(): single-pass models from one SELECT', $source);
        self::assertStringContainsString('Inherits batches(): bounded keyset SELECTs without COUNT/OFFSET', $source);
        self::assertStringContainsString('@extends \\rizwanjiwan\\commonorm\\Query\\Query<\\'.$this->generated('entities\\ReportRow').'>', $source);
    }

    /** Approximate cursor values must fail before repeated rows can be exposed by rounded bindings.
     * @param string $type Numeric field type whose converted cursor cannot be promised exact.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    #[DataProvider('unsafeNumericOrders')]
    public function testApproximateNumericOrderingIsRejected(string $type): void
    {
        $manager = $this->buildFixture(bucketType: $type);
        $class = $this->generated('query\\ReportRowQuery');
        try { $class::create($manager)->orderByBucket()->batches(); self::fail('Potentially rounded cursors must fail.'); }
        catch (\LogicException $exception) { self::assertStringContainsString('ordering types', $exception->getMessage()); }
        self::assertSame([], $this->statements());
        self::assertCount(9, iterator_to_array($class::create($manager)->orderByBucket()->iterate()), 'Single SELECT iteration needs no numeric cursor.');
    }

    /** Both binary floating-point and SQLite decimal storage can lose exact cursor pivot values.
     * @return iterable<string, array{string}> Rejected numeric ordering mappings.
     */
    public static function unsafeNumericOrders(): iterable
    {
        yield 'floating point' => [Types::FLOAT];
        yield 'decimal' => [Types::DECIMAL];
    }

    /** Streaming can hydrate actual composite roots while cursor batching explicitly defers that shape.
     * @return void
     * @throws \Exception If composite generation, schema creation, or streaming fails.
     */
    public function testStreamingSupportsCompositeRootsWithoutPromisingCompositeBatches(): void
    {
        $manager = $this->buildFixture(composite: true);
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1)->orderById();
        $ids = [];
        foreach ($query->iterate() as $row) { $ids[] = $row->getId(); }
        self::assertSame([0, 7, 11, 22, 40], $ids);
        self::assertCount(1, $this->statements());
        $this->queries->clear();
        try { $query->batches(); self::fail('Composite cursor batching needs a separate contract.'); }
        catch (\LogicException $exception) { self::assertStringContainsString('scalar primary key', $exception->getMessage()); }
        self::assertSame([], $this->statements());
    }

    /** Traversal on a caller's transaction must not commit it, roll it back, or change its nesting.
     * @param bool $batched Whether to use cursor batches or a streaming result.
     * @return void
     * @throws \Exception If transaction setup, traversal, or rollback fails.
     */
    #[DataProvider('iterationModes')]
    public function testCallerTransactionRemainsActive(bool $batched): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ReportRowQuery');
        $connection = $manager->getConnection();
        $connection->beginTransaction();
        try {
            $query = $class::create($manager)->filterByTenantId(1);
            iterator_to_array($batched ? $query->batches(2) : $query->iterate());
            self::assertTrue($connection->isTransactionActive());
            self::assertSame(1, $connection->getTransactionNestingLevel());
        } finally { $connection->rollBack(); }
    }

    /** Generate a small authorized report graph on this test's own native observed connection.
     * @param string $keyType Integer or string root identifier mapping.
     * @param string $bucketType Integer normally, or a numeric mapping used to verify cursor rejection.
     * @param bool $composite Whether tenant membership also belongs to the root's primary key.
     * @return EntityManagerInterface Empty fixture manager after committed seed data.
     * @throws \Exception If mapping generation, schema creation, or persistence fails.
     */
    protected function buildFixture(string $keyType = Types::INTEGER, string $bucketType = Types::INTEGER, bool $composite = false): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $tenant = $composite ? '<id name="tenantId" column="tenant_id" type="integer"/>' : '<field name="tenantId" column="tenant_id" type="integer"/>';
        $bucketOptions = $bucketType === Types::DECIMAL ? ' precision="20" scale="18"' : '';
        $definitions = [
            'Owner' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/>',
            'ReportRow' => '<id name="id" type="'.$keyType.'" length="80"/>'.$tenant
                .'<field name="label" type="string" length="80"/><field name="bucket" type="'.$bucketType.'"'.$bucketOptions.'/>'
                .'<field name="createdAt" column="created_at" type="datetime_immutable"/>'
                .'<field name="optionalLabel" column="optional_label" type="string" nullable="true"/>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id"/></many-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'iteration_'.strtolower($name), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('iteration-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        $manager = $this->createSchema();
        $owner = $this->generated('entities\\Owner');
        $owners = [];
        foreach ([101, 202] as $id) { $owners[$id] = (new $owner())->setId($id)->setName('Owner '.$id); $manager->persist($owners[$id]); }
        $entity = $this->generated('entities\\ReportRow');
        foreach ([0 => 1, 3 => 2, 7 => 1, 11 => 1, 15 => 2, 22 => 1, 30 => 2, 40 => 1, 50 => 2] as $id => $tenant) {
            $key = $keyType === Types::STRING ? str_pad((string) $id, 24, '0', STR_PAD_LEFT) : $id;
            $bucket = match ($id) { 0, 22 => 2, 40 => 3, default => 1 };
            $ownerId = in_array($id, [0, 11, 22], true) ? 101 : 202;
            $manager->persist((new $entity())->setId($key)->setTenantId($tenant)->setLabel('Row '.$id)->setBucket($bucketType === Types::DECIMAL ? (string) $bucket : $bucket)
                ->setCreatedAt(new DateTimeImmutable('2026-01-0'.$bucket))->setOwner($owners[$ownerId]));
        }
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        return $manager;
    }

    /** Access the protected builder only to arrange deliberately unsupported extension queries.
     * @param Query<object> $query Generated root query under test.
     * @return QueryBuilder This query's builder, never exposed by the public package API.
     */
    protected function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }

    /** Select only executed SELECT statements from DBAL's framework logging records.
     * @return list<string> SELECT text in execution order.
     */
    protected function statements(): array
    {
        $statements = [];
        foreach ($this->queries->getRecords() as $record) {
            $sql = $record->context['sql'] ?? '';
            if (str_starts_with($sql, 'SELECT')) { $statements[] = $sql; }
        }
        return $statements;
    }

    /** Assert count-free, offset-free, bounded and authorized native SQL for each batch.
     * @param int $count Expected SELECT count.
     * @param int $limit Expected maximum roots selected, including lookahead.
     * @return void
     */
    protected function assertSelectShape(int $count, int $limit): void
    {
        self::assertCount($count, $this->statements());
        foreach ($this->statements() as $sql) {
            self::assertStringContainsString('tenant_id = ?', $sql);
            self::assertStringContainsString('LIMIT '.$limit, $sql);
            self::assertStringNotContainsString('OFFSET', strtoupper($sql));
            self::assertStringNotContainsString('COUNT(', strtoupper($sql));
        }
    }
}
