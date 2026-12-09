<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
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

/** Verify one-row scalar existence reads on independent models with cold ORM identity maps. */
class ExistsQueryTest extends PackageTestCase
{
    /** SQL records from this fixture's own DBAL connection, cleared before each existence read. */
    private TestHandler $queries;

    /** Existing and missing rows must each execute once without hydrating even fetched associations.
     * @param string $name Exact record name to search for.
     * @param bool $expected Whether the independently seeded record exists.
     * @return void
     * @throws \Exception If fixture generation, persistence, or query execution fails.
     */
    #[DataProvider('matchingNames')]
    public function testTrueAndFalseUseOneScalarSelect(string $name, bool $expected): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ExistsRecordQuery');
        $query = $class::create($manager)->joinOwner(true)->filterByName($name)->orderByName()->limit(0);
        $this->assertScalarExists($query, $expected);
        self::assertSame([], $query->find(), 'exists() must leave limit(0) on the source query.');

        // Verify that the event observer can detect ordinary hydration on this exact fixture.
        $observer = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $observer);
        $query->limit(null)->find();
        $expectedLoads = $expected ? ($name === 'Alpha' ? 2 : 1) : 0;
        self::assertSame($expectedLoads, $observer->count());
    }

    /** Include a zero identifier so existence cannot depend on the truthiness of a scalar key.
     * @return iterable<string, array{string, bool}> Present, nullable-association, and absent records.
     */
    public static function matchingNames(): iterable
    {
        yield 'zero identifier and fetched owner' => ['Alpha', true];
        yield 'null owner retained by LEFT JOIN' => ['Gamma', true];
        yield 'missing record' => ['Absent', false];
    }

    /** Offsets must count SQL rows normally and distinct root identifiers when requested.
     * @param bool $distinct Whether SQL removes duplicate root rows.
     * @param bool $collection Whether limited entity reads use collection pagination.
     * @param int $offset Native Doctrine offset to retain.
     * @param bool $expected Whether a row remains under the existing findOne() semantics.
     * @return void
     * @throws \Exception If fixture creation, reference loading, or scalar execution fails.
     */
    #[DataProvider('offsetCases')]
    public function testDuplicateJoinsPreserveOffsetSemantics(bool $distinct, bool $collection, int $offset, bool $expected): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ExistsRecordQuery');
        $query = $class::create($manager)->filterByTenantId(1)->withPeers()->joinOwner(true)
            ->distinct($distinct)->withCollectionPagination($collection)->orderByName()->orderById()->offset($offset)->limit(7);
        $this->assertScalarExists($query, $expected);
    }

    /** Two roots each join two peers, giving four SQL rows but two distinct root identifiers.
     * @return iterable<string, array{bool, bool, int, bool}> Duplicate policy and offset boundaries.
     */
    public static function offsetCases(): iterable
    {
        yield 'ordinary first row' => [false, false, 0, true];
        yield 'ordinary third row is a duplicate' => [false, false, 2, true];
        yield 'ordinary last SQL row' => [false, false, 3, true];
        yield 'ordinary SQL rows exhausted' => [false, false, 4, false];
        yield 'distinct second root' => [true, false, 1, true];
        yield 'distinct roots exhausted' => [true, false, 2, false];
        yield 'collection first root' => [false, true, 0, true];
        yield 'collection second root' => [false, true, 1, true];
        yield 'collection roots exhausted' => [false, true, 2, false];
        yield 'distinct collection roots exhausted' => [true, true, 2, false];
    }

    /** Named-group replacement, compound criteria, converted lists, and clones retain their bindings.
     * @return void
     * @throws \Exception If fixture creation, parameter conversion, or query execution fails.
     */
    public function testGroupsConvertedBindingsAndClonesRemainIndependent(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ExistsRecordQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create($manager)->filterByTenantId(1)->filterBySearch('Alpha', 'Closed')
            ->filterByCreated([new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02')], $comparison::IN)
            ->orderByName()->limit(2);
        $this->assertScalarExists($query, true);
        $copy = clone $query;
        $copy->filterBySearch('Absent', '')->filterByState(['Open', 'Closed'], $comparison::IN);
        $this->assertScalarExists($copy, false);
        $copy->filterBySearch('Beta', '');
        $this->assertScalarExists($copy, true);
        $this->assertScalarExists($query, true);
        $query->filterBySearch('', 'Open')->filterByOwnerId(17);
        $this->assertScalarExists($query, true);
        $query->filterBySearch('Absent', '');
        $this->assertScalarExists($query, false);
        $query->filterBySearch('', '');
        $this->assertScalarExists($query, true);
        self::assertSame(2, $query->count());
        self::assertCount(2, $query->find());
    }

    /** Nullable association predicates must survive replacing fetched selections with scalar keys.
     * @return void
     * @throws \Exception If fixture creation or query execution fails.
     */
    public function testNullableAssociationFiltersRemainEffective(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\ExistsRecordQuery');
        $this->assertScalarExists($class::create($manager)->joinOwner(true)->filterByOwner(null)->filterByName('Gamma'), true);
        $this->assertScalarExists($class::create($manager)->joinOwner(true)->filterByOwner(null)->filterByName('Alpha'), false);
        $this->assertScalarExists($class::create($manager)->joinOwner()->filterByOwnerId(17)->filterByName('Gamma'), false);
    }

    /** A full composite tuple must remain distinct even when one identifier component repeats.
     * @return void
     * @throws \Exception If fixture creation or scalar identifier selection fails.
     */
    public function testCompositeIdentifiersSelectOnlyTheirCompleteScalarKeys(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\PairQuery');
        $this->assertScalarExists($class::create($manager)->filterByLeftId(1)->filterByRightId(2), true, 2);
        $this->assertScalarExists($class::create($manager)->filterByLeftId(2)->filterByRightId(2), false, 2);
        $query = $class::create($manager)->distinct()->orderByLabel();
        $builder = $this->builder($query);
        $builder->setFirstResult(2);
        $this->assertScalarExists($query, true, 2);
        $builder->setFirstResult(3);
        $this->assertScalarExists($query, false, 2);
    }

    /** Association-based identifiers, including a nested derived key, must not load their parents.
     * @return void
     * @throws \Exception If fixture creation or derived identifier execution fails.
     */
    public function testDerivedIdentifiersUseScalarForeignKeys(): void
    {
        $manager = $this->buildFixture();
        foreach (['Profile', 'Detail'] as $model) {
            $class = $this->generated('query\\'.$model.'Query');
            $this->assertScalarExists($class::create($manager)->filterByLabel($model), true);
            $this->assertScalarExists($class::create($manager)->filterByLabel('Absent'), false);
        }
    }

    /** An unfinished group must fail before any SQL, using the same clone boundary as findOne().
     * @return void
     * @throws \Exception If fixture creation fails unexpectedly.
     */
    public function testUnfinishedGroupsKeepTheExistingFailureBoundary(): void
    {
        $this->buildFixture();
        $class = $this->generated('query\\ExistsRecordQuery');
        $query = $class::create()->beginIncompleteGroup();
        $this->queries->clear();
        try {
            $query->exists();
            self::fail('An unfinished search must not execute.');
        } catch (\LogicException $exception) {
            self::assertSame('Finish the active OR group before executing or cloning a query.', $exception->getMessage());
            self::assertSame([], $this->queries->getRecords());
        }
    }

    /** Build small standard XML models, observe DBAL SQL, and persist independently chosen rows.
     * Invoked by each test after setUp(), allowing the MySQL subclass to configure its owned database.
     * @return EntityManagerInterface Fixture manager with seeded rows and a cold identity map.
     * @throws \Exception If XML generation, schema creation, or persistence fails.
     */
    protected function buildFixture(): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $enumType = 'exists_state_'.substr(hash('sha256', $this->configuration->namespace), 0, 12);
        $definitions = [
            'Owner' => '<id name="id" type="integer"/><field name="label" type="string" length="80"/>',
            'ExistsRecord' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/>'
                .'<field name="tenantId" column="tenant_id" type="integer"/><field name="created" type="commonorm_timestamp"/>'
                .'<field name="state" type="'.$enumType.'"><options><option name="commonormEnumValues"><option name="0">Open</option><option name="1">Closed</option></option></options></field>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="true"/></many-to-one>',
            'Pair' => '<id name="leftId" column="left_id" type="integer"/><id name="rightId" column="right_id" type="integer"/><field name="label" type="string" length="80"/>',
            'Profile' => '<id name="owner" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="false"/></one-to-one>',
            'Detail' => '<id name="profile" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'"><join-column name="profile_id" referenced-column-name="owner_id" nullable="false"/></one-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'exists_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $querySource = file_get_contents(__DIR__.'/Fixtures/queries/ExistsRecordQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/ExistsRecordQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $querySource));
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('exists-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        $manager = $this->createSchema();
        $ownerClass = $this->generated('entities\\Owner');
        $owner = (new $ownerClass())->setId(17)->setLabel('Owner');
        $profileClass = $this->generated('entities\\Profile');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $detailClass = $this->generated('entities\\Detail');
        $detail = (new $detailClass())->setProfile($profile)->setLabel('Detail');
        $recordClass = $this->generated('entities\\ExistsRecord');
        $alpha = (new $recordClass())->setId(0)->setName('Alpha')->setTenantId(1)->setState('Open')->setCreated(new DateTimeImmutable('2026-01-01'))->setOwner($owner);
        $beta = (new $recordClass())->setId(1)->setName('Beta')->setTenantId(1)->setState('Closed')->setCreated(new DateTimeImmutable('2026-01-02'))->setOwner($owner);
        $gamma = (new $recordClass())->setId(2)->setName('Gamma')->setTenantId(2)->setState('Open')->setCreated(new DateTimeImmutable('2026-01-03'));
        $pairClass = $this->generated('entities\\Pair');
        $first = (new $pairClass())->setLeftId(1)->setRightId(1)->setLabel('First');
        $second = (new $pairClass())->setLeftId(1)->setRightId(2)->setLabel('Second');
        $third = (new $pairClass())->setLeftId(2)->setRightId(1)->setLabel('Third');
        foreach ([$owner, $profile, $detail, $alpha, $beta, $gamma, $first, $second, $third] as $model) { $manager->persist($model); }
        $manager->flush();
        $manager->clear();
        return $manager;
    }

    /** Compare legacy results, SQL cost, hydration, and source-query state for one existence call.
     * @param Query<object> $query Completed generated fixture query.
     * @param bool $expected Independently expected presence after the retained offset.
     * @param int $identifierColumns Number of scalar key components allowed in the SELECT list.
     * @return void
     * @throws \Exception If reference loading or existence execution fails.
     */
    private function assertScalarExists(Query $query, bool $expected, int $identifierColumns = 1): void
    {
        self::assertSame($expected, $query->findOne() !== null, 'The fixture must establish the existing findOne() result.');
        $manager = $this->project->getDefaultManager();
        $manager->clear();
        $builder = $this->builder($query);
        $dql = $builder->getDQL();
        $offset = $builder->getFirstResult();
        $limit = $builder->getMaxResults();
        $parameters = $builder->getParameters()->toArray();
        $observer = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $observer);
        $this->queries->clear();
        try {
            self::assertSame($expected, $query->exists());
            self::assertSame([], $manager->getUnitOfWork()->getIdentityMap(), 'exists() must not attach any entity.');
            self::assertSame(0, $observer->count(), 'exists() must not dispatch postLoad.');
            $statements = [];
            foreach ($this->queries->getRecords() as $record) {
                if (isset($record->context['sql'])) { $statements[] = $record->context['sql']; }
            }
            self::assertCount(1, $statements, 'Both matching and missing reads must execute exactly one statement.');
            $sql = $statements[0];
            self::assertMatchesRegularExpression('/^SELECT\s/i', $sql);
            self::assertMatchesRegularExpression('/\bLIMIT 1\b/i', $sql);
            $selection = substr($sql, 0, stripos($sql, ' FROM '));
            self::assertSame($identifierColumns, substr_count($selection, ',') + 1, 'Only scalar identifier columns may be selected.');
            self::assertStringNotContainsString('.name', $selection);
            self::assertStringNotContainsString('.label', $selection);
            self::assertSame($dql, $builder->getDQL());
            self::assertSame($offset, $builder->getFirstResult());
            self::assertSame($limit, $builder->getMaxResults());
            self::assertSame($parameters, $builder->getParameters()->toArray());
        } finally {
            $manager->getEventManager()->removeEventListener([Events::postLoad], $observer);
        }
    }

    /** Inspect Doctrine's builder without adding diagnostic methods to the package's public API.
     * @param Query<object> $query Generated query whose source state is being checked.
     * @return QueryBuilder Existing framework builder, used only by these package tests.
     */
    private function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }
}
