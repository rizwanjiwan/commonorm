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
use Tests\Support\LoadObserver;

/** Verify database counts and source-query independence on small, independently seeded mappings. */
class CountQueryTest extends PackageTestCase
{
    /** SQL records from this fixture's connection, cleared before each measured count. */
    private TestHandler $queries;

    /** Empty and populated tables must each return one scalar count without hydrating root or related models.
     * @param string $model Generated model whose identifier shape is under test.
     * @param int $expected Independently seeded number of complete root identities.
     * @return void
     * @throws \Exception If fixture creation, persistence, or counting fails.
     */
    #[DataProvider('identifierModels')]
    public function testEmptyAndPopulatedIdentifiersUseOneDatabaseCount(string $model, int $expected): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\'.$model.'Query');
        $query = $class::create($manager);
        $this->assertScalarCount($query, 0, $model === 'Owner');
        $this->seedRows($manager);
        $this->assertScalarCount($query, $expected, $model === 'Owner');
        if ($model === 'AuditRecord') { $query->filterByDetails('Absent'); }
        else { $query->filterByLabel('Absent'); }
        $this->assertScalarCount($query, 0, $model === 'Owner');

        // Confirm that the observer used below detects ordinary hydration on this same mapping.
        $loads = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        try {
            self::assertCount($expected, $class::create($manager)->find());
            self::assertSame($expected, $loads->count());
        } finally {
            $manager->getEventManager()->removeEventListener([Events::postLoad], $loads);
        }
    }

    /** Include scalar, owning-association, nested derived-association, and generated composite keys.
     * @return iterable<string, array{string, int}> Model name and independently expected populated count.
     */
    public static function identifierModels(): iterable
    {
        yield 'single scalar' => ['Owner', 2];
        yield 'single derived association' => ['Profile', 2];
        yield 'scalar composite' => ['Pair', 3];
        yield 'association composite' => ['Note', 3];
        yield 'nested association composite' => ['DerivedNote', 3];
        yield 'native generated composite' => ['AuditRecord', 3];
    }

    /** Simple filtered counts ignore bounds and DISTINCT while preserving typed and ordering-only bindings.
     * @return void
     * @throws \Exception If fixture setup, count execution, or pagination fails.
     */
    public function testSimpleFilteredCountAndPaginationPreserveSource(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\OwnerQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create($manager)->filterByLabel('Absent', $comparison::NOT_EQUAL)
            ->filterById([17, 22], $comparison::IN)->distinct()->limit(0);
        $builder = $this->builder($query);
        $builder->addOrderBy('CASE WHEN e.label = :priority THEN 0 ELSE 1 END', 'ASC')
            ->setParameter('priority', 'Second owner', Types::STRING)->setFirstResult(8);
        $this->assertScalarCount($query, 2, true);
        $copy = clone $query;
        $copy->filterByLabel('First owner');
        $this->assertScalarCount($copy, 1, true);
        $this->assertScalarCount($query, 2, true);
        $page = $query->paginate(2, 1);
        self::assertSame(2, $page->getTotal());
        self::assertSame(2, $page->getLastPage());
        self::assertCount(1, $page->getResults());
        self::assertSame('First owner', $page->getResults()[0]->getLabel());
        self::assertSame(8, $builder->getFirstResult());
        self::assertSame(0, $builder->getMaxResults());
        self::assertSame([], $query->find());
    }

    /** Scalar keys alone must not bypass the wrapper for custom selections, hints, grouping, or joins.
     * @return void
     * @throws \Exception If setup or either counting strategy fails.
     */
    public function testSingleScalarKeyComplexShapesRetainWrapper(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\OwnerQuery');
        $joined = $class::create($manager)->limit(1);
        $this->builder($joined)->innerJoin($this->generated('entities\\Pair'), 'peer', 'WITH', 'peer.owner = e')->addSelect('peer');
        $this->assertScalarCount($joined, 2);
        $hinted = $class::create($manager);
        $this->builder($hinted)->setHint(\Doctrine\ORM\Query::HINT_READ_ONLY, true);
        $this->assertScalarCount($hinted, 2);
        $selected = $class::create($manager);
        $this->builder($selected)->addSelect('e.label AS HIDDEN labelOrder');
        $this->assertScalarCount($selected, 2);
        $grouped = $class::create($manager);
        $this->builder($grouped)->groupBy('e')->having('COUNT(e.id) >= :minimum')->setParameter('minimum', 1, Types::INTEGER);
        $this->assertScalarCount($grouped, 2);
        $this->assertScalarCount($class::create($manager)->withCollectionPagination(), 2);
    }

    /** Repeated values in either key position must still identify different root models.
     * @return void
     * @throws \Exception If fixture creation, persistence, or filtered counting fails.
     */
    public function testCompleteCompositeIdentitiesRemainDistinct(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $pair = $this->generated('query\\PairQuery');
        $note = $this->generated('query\\NoteQuery');
        $derived = $this->generated('query\\DerivedNoteQuery');
        $this->assertScalarCount($pair::create($manager)->filterByLeftId(17), 2);
        $this->assertScalarCount($pair::create($manager)->filterByRightId(1), 2);
        $this->assertScalarCount($pair::create($manager)->filterByLeftId(22)->filterByRightId(2), 0);
        $this->assertScalarCount($note::create($manager)->filterByOwnerId(17), 2);
        $this->assertScalarCount($note::create($manager)->filterBySlot(1), 2);
        $this->assertScalarCount($derived::create($manager)->filterByProfileId(17), 2);
        $this->assertScalarCount($derived::create($manager)->filterBySlot(1), 2);
    }

    /** Count full root identities despite multiplying joins, fetched parents, and source bounds.
     * @param bool $distinct Whether the source requests DISTINCT.
     * @param bool $collection Whether limited entity reads would use collection pagination.
     * @return void
     * @throws \Exception If fixture creation, persistence, or counting fails.
     */
    #[DataProvider('duplicatePolicies')]
    public function testDuplicateJoinsIgnoreBoundsAndPreserveSourceState(bool $distinct, bool $collection): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $conditions = ['Pair' => 'peer.leftId = e.leftId', 'Note' => 'peer.owner = e.owner', 'DerivedNote' => 'peer.profile = e.profile'];
        foreach ($conditions as $model => $condition) {
            $class = $this->generated('query\\'.$model.'Query');
            $query = $class::create($manager)->distinct($distinct)->withCollectionPagination($collection)->orderByLabel()->limit(0);
            if ($model === 'DerivedNote') { $query->joinProfile(true); }
            else { $query->joinOwner(true); }
            $builder = $this->builder($query);
            $builder->innerJoin($this->generated('entities\\'.$model), 'peer', 'WITH', $condition)->addSelect('peer')->setFirstResult(50);
            $this->assertScalarCount($query, 3);
            $query->limit(1);
            $this->assertScalarCount($query, 3);
        }
    }

    /** Distinct selection and collection-pagination hints must not control root-count deduplication.
     * @return iterable<string, array{bool, bool}> Source duplicate and pagination policies.
     */
    public static function duplicatePolicies(): iterable
    {
        yield 'ordinary' => [false, false];
        yield 'distinct' => [true, false];
        yield 'collection' => [false, true];
        yield 'distinct collection' => [true, true];
    }

    /** Completed groups, converted enum/date/list bindings, and cloned searches remain independent.
     * @return void
     * @throws \Exception If generation, persistence, parameter conversion, or counting fails.
     */
    public function testNamedGroupsTypedBindingsAndClonesRemainIndependent(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PairQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create($manager)->filterByLeftId([17], $comparison::IN)->filterBySearch('First', 'Closed')
            ->filterByCreated([new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02')], $comparison::IN)
            ->orderByLabel()->limit(1);
        $this->builder($query)->setFirstResult(7);
        $this->assertScalarCount($query, 2);
        $copy = clone $query;
        $copy->filterBySearch('Absent', '');
        $this->assertScalarCount($copy, 0);
        $copy->filterBySearch('Second', '')->filterByState(['Closed'], $comparison::IN);
        $this->assertScalarCount($copy, 1);
        $this->assertScalarCount($query, 2);
        $query->filterBySearch('', 'Open');
        $this->assertScalarCount($query, 1);
        $query->filterBySearch('', '');
        $this->assertScalarCount($query, 2);
        $this->assertScalarCount($copy, 1);
        self::assertSame([], $query->find(), 'The source offset must still exclude the fixture rows.');
        $this->builder($query)->setFirstResult(0);
        self::assertSame('First', $query->find()[0]->getLabel());
    }

    /** GROUP BY of complete roots and HAVING must retain their own parameter and clone semantics.
     * @return void
     * @throws \Exception If fixture creation, persistence, or grouped counting fails.
     */
    public function testGroupedRootsAndHavingRemainEffective(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PairQuery');
        $query = $class::create($manager)->orderByLabel()->limit(1);
        $builder = $this->builder($query);
        $builder->innerJoin($this->generated('entities\\Pair'), 'peer', 'WITH', 'peer.leftId = e.leftId')
            ->groupBy('e')->having('COUNT(peer.leftId) >= :minimum')->setParameter('minimum', 2, Types::INTEGER)->setFirstResult(9);
        $this->assertScalarCount($query, 2);
        $copy = clone $query;
        $this->builder($copy)->setParameter('minimum', 3, Types::INTEGER);
        $this->assertScalarCount($copy, 0);
        $this->assertScalarCount($query, 2);
    }

    /** An incomplete named group must use the existing guard before attempting any database read.
     * @return void
     * @throws \Exception If fixture creation fails unexpectedly.
     */
    public function testUnfinishedGroupFailsBeforeSql(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\PairQuery');
        $query = $class::create($manager)->beginIncompleteGroup();
        $this->queries->clear();
        try {
            $query->count();
            self::fail('An unfinished search must not execute.');
        } catch (\LogicException $exception) {
            self::assertSame('Finish the active OR group before executing or cloning a query.', $exception->getMessage());
            self::assertSame([], $this->queries->getRecords());
        }
    }

    /** Build independent XML mappings and an observed connection after MySQL subclasses configure their database.
     * @return EntityManagerInterface Empty fixture manager ready for explicit test seeding.
     * @throws \Exception If mapping generation, connection creation, or schema creation fails.
     */
    protected function buildFixture(): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $enumType = 'count_state_'.substr(hash('sha256', $this->configuration->namespace), 0, 12);
        $definitions = [
            'Owner' => '<id name="id" type="integer"/><field name="label" type="string" length="80"/>',
            'Profile' => '<id name="owner" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="false"/></one-to-one>',
            'Pair' => '<id name="leftId" column="left_id" type="integer"/><id name="rightId" column="right_id" type="integer"/>'
                .'<field name="label" type="string" length="80"/><field name="created" type="commonorm_timestamp"/>'
                .'<field name="state" type="'.$enumType.'"><options><option name="commonormEnumValues"><option name="0">Open</option><option name="1">Closed</option></option></options></field>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="true"/></many-to-one>',
            'Note' => '<id name="owner" association-key="true"/><id name="slot" type="integer"/><field name="label" type="string" length="80"/>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="false"/></many-to-one>',
            'DerivedNote' => '<id name="profile" association-key="true"/><id name="slot" type="integer"/><field name="label" type="string" length="80"/>'
                .'<many-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'"><join-column name="profile_id" referenced-column-name="owner_id" nullable="false"/></many-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'count_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        $audit = file_get_contents(__DIR__.'/Fixtures/audit/AuditRecord.dcm.xml.tpl');
        file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\AuditRecord')).'.dcm.xml', str_replace('NAMESPACE', $this->configuration->namespace, $audit));
        (new Generator($this->configuration))->build();
        $query = file_get_contents(__DIR__.'/Fixtures/queries/CountPairQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/PairQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $query));
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('count-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        return $this->createSchema();
    }

    /** Persist known scalar and association tuples; repository saves generate audit IDs on the native database.
     * @param EntityManagerInterface $manager Fixture manager owning all rows and associations.
     * @return void
     * @throws \Exception If persistence, generated insertion, or flushing fails.
     */
    private function seedRows(EntityManagerInterface $manager): void
    {
        $ownerClass = $this->generated('entities\\Owner');
        $firstOwner = (new $ownerClass())->setId(17)->setLabel('First owner');
        $secondOwner = (new $ownerClass())->setId(22)->setLabel('Second owner');
        $profileClass = $this->generated('entities\\Profile');
        $firstProfile = (new $profileClass())->setOwner($firstOwner)->setLabel('First profile');
        $secondProfile = (new $profileClass())->setOwner($secondOwner)->setLabel('Second profile');
        foreach ([$firstOwner, $secondOwner, $firstProfile, $secondProfile] as $model) { $manager->persist($model); }
        $pairClass = $this->generated('entities\\Pair');
        $noteClass = $this->generated('entities\\Note');
        $derivedClass = $this->generated('entities\\DerivedNote');
        for ($number = 1; $number <= 3; $number++) {
            $slot = $number === 2 ? 2 : 1;
            $label = $number === 1 ? 'First' : ($number === 2 ? 'Second' : 'Third');
            $owner = $number === 3 ? $secondOwner : $firstOwner;
            $profile = $number === 3 ? $secondProfile : $firstProfile;
            $pair = (new $pairClass())->setLeftId($owner->getId())->setRightId($slot)->setOwner($owner)->setLabel($label)
                ->setState($number === 2 ? 'Closed' : 'Open')->setCreated(new DateTimeImmutable('2026-01-0'.$number));
            $manager->persist($pair);
            $manager->persist((new $noteClass())->setOwner($owner)->setSlot($slot)->setLabel($label));
            $manager->persist((new $derivedClass())->setProfile($profile)->setSlot($slot)->setLabel($label));
        }
        $manager->flush();
        $auditClass = $this->generated('entities\\AuditRecord');
        for ($number = 1; $number <= 3; $number++) {
            $audit = (new $auditClass())->setFileId($number === 3 ? 22 : 17)->setDetails('Audit '.$number)->setCreated(new DateTimeImmutable('2026-01-01'));
            $auditClass::getRepository($manager)->save($audit);
            self::assertGreaterThan(0, $audit->getId(), 'The database must generate this identifier component.');
        }
        $manager->clear();
    }

    /** Require one outer COUNT SELECT, no entity loads, and identical source state after execution.
     * @param Query<object> $query Completed generated fixture query.
     * @param int $expected Count established by the fixture rows and predicates.
     * @param bool $direct Whether SQL must count the table directly instead of using a derived table.
     * @return void
     * @throws \Exception If count execution or parameter conversion fails.
     */
    private function assertScalarCount(Query $query, int $expected, bool $direct = false): void
    {
        $manager = $this->project->getDefaultManager();
        $manager->clear();
        $builder = $this->builder($query);
        $dql = $builder->getDQL();
        $offset = $builder->getFirstResult();
        $limit = $builder->getMaxResults();
        $hints = $builder->getHints();
        $parameters = $builder->getParameters()->toArray();
        $parameterState = serialize($parameters);
        $loads = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        $this->queries->clear();
        try {
            self::assertSame($expected, $query->count());
            self::assertSame([], $manager->getUnitOfWork()->getIdentityMap(), 'count() must not attach entities.');
            self::assertSame(0, $loads->count(), 'count() must not dispatch postLoad.');
            $statements = [];
            foreach ($this->queries->getRecords() as $record) {
                if (isset($record->context['sql'])) { $statements[] = $record->context['sql']; }
            }
            self::assertCount(1, $statements, 'A count must execute exactly one database statement.');
            if ($direct) {
                self::assertMatchesRegularExpression('/^SELECT\s+COUNT\s*\(\s*\*\s*\)\s+AS\s+\w+\s+FROM\s+count_owner\b/i', $statements[0]);
                self::assertStringNotContainsString('DISTINCT', strtoupper($statements[0]));
            } else {
                self::assertMatchesRegularExpression('/^SELECT\s+COUNT\s*\(\s*\*\s*\)\s+AS\s+\w+\s+FROM\s*\(/i', $statements[0], 'Complex shapes must retain the scalar wrapper.');
            }
            self::assertDoesNotMatchRegularExpression('/\b(?:ORDER BY|LIMIT|OFFSET)\b/i', $statements[0]);
            self::assertSame($dql, $builder->getDQL());
            self::assertSame($offset, $builder->getFirstResult());
            self::assertSame($limit, $builder->getMaxResults());
            self::assertSame($hints, $builder->getHints());
            self::assertSame($parameters, $builder->getParameters()->toArray());
            self::assertSame($parameterState, serialize($builder->getParameters()->toArray()), 'Parameter names, values, and types must stay unchanged.');
        } finally {
            $manager->getEventManager()->removeEventListener([Events::postLoad], $loads);
        }
    }

    /** Inspect native builder state without adding diagnostic methods to the public query API.
     * @param Query<object> $query Generated query whose builder is being checked or configured.
     * @return QueryBuilder Source builder owned by this test query.
     */
    private function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }
}
