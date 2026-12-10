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
use Tests\Support\AggregateReport;
use Tests\Support\LoadObserver;

/** Verify unified owning relationship scopes with actual SQL, cold entities, and independent mappings. */
class RelationshipScopeTest extends PackageTestCase
{
    /** SQL records from this fixture's own connection, excluding source construction and getters. */
    protected TestHandler $queries;

    /** Nested fetching must return typed task roots and fetch each displayed role in one SELECT.
     * @return void
     * @throws \Exception If fixture generation, persistence, or nested fetching fails.
     */
    public function testNestedFetchingAndOptionalReviewerUseOneSelect(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $owner = $query->useOwnerQuery()->asInnerJoin(fetch: true)->filterByActive();
        $owner->useTeamQuery()->asInnerJoin(fetch: true)->filterByName('Support')->end();
        $owner->end();
        $query->useReviewerQuery()->asLeftJoin(fetch: true)->end();
        $manager->clear();
        $loads = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        $this->queries->clear();
        $rows = $query->orderById()->find();
        self::assertSame([1, 6], $this->ids($rows));
        self::assertSame('Alice', $rows[0]->getOwner()->getName());
        self::assertSame('Support', $rows[0]->getOwner()->getTeam()->getName());
        self::assertNull($rows[0]->getReviewer());
        self::assertSame('Bob', $rows[1]->getReviewer()->getName());
        self::assertCount(1, $this->statements());
        self::assertSame(3, substr_count($this->statements()[0], ' JOIN '));
        self::assertStringNotContainsString('DISTINCT', $this->statements()[0]);
        self::assertSame(5, $loads->count());
    }

    /** Owning EXISTS and NOT EXISTS keep root multiplicity and include NULL relationships appropriately.
     * @param bool $negated Whether to require absence of an active owner.
     * @param list<int> $expected Expected task identifiers in ascending order.
     * @return void
     * @throws \Exception If fixture setup or existence evaluation fails.
     */
    #[DataProvider('existenceModes')]
    public function testOwningExistenceModesDoNotHydrateOwners(bool $negated, array $expected): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $scope = $query->useOwnerQuery();
        if ($negated) { $scope->asNotExists(); } else { $scope->asExists(); }
        $scope->filterByActive()->end();
        $manager->clear();
        $loads = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        $this->queries->clear();
        self::assertSame($expected, $this->ids($query->orderById()->find()));
        self::assertCount(1, $this->statements());
        self::assertStringContainsString($negated ? 'NOT' : 'EXISTS', $this->statements()[0]);
        self::assertStringNotContainsString(' JOIN ', $this->statements()[0]);
        self::assertSame(count($expected), $loads->count(), 'Only task roots are hydrated; their normal lazy references may be registered.');
        self::assertArrayNotHasKey($this->generated('entities\\Team'), $manager->getUnitOfWork()->getIdentityMap());
    }

    /** Include unassigned owners in the negative existence case.
     * @return iterable<string, array{bool, list<int>}> Mode and independently expected root identifiers.
     */
    public static function existenceModes(): iterable
    {
        yield 'matching active owner' => [false, [1, 3, 6]];
        yield 'no matching active owner' => [true, [2, 4]];
    }

    /** A nested join may live inside EXISTS, and an inverse EXISTS may live inside a fetched owning join.
     * @return void
     * @throws \Exception If nested condition ownership, binding, or SQL compilation fails.
     */
    public function testMixedNestedExistenceAndJoinModes(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $owner = $query->useOwnerQuery()->asExists()->filterByActive();
        $owner->useTeamQuery()->asInnerJoin()->filterByName('Support')->end();
        $owner->end();
        self::assertSame([1, 6], $this->ids($query->orderById()->find()));

        $query = $class::create($manager)->filterByTenantId(1);
        $owner = $query->useOwnerQuery()->asInnerJoin(fetch: true);
        $owner->useTaskViaOwnerQuery()->asExists()->filterByLabel('first')->end();
        $owner->end();
        self::assertSame([1, 6], $this->ids($query->orderById()->find()));

        $query = $class::create($manager)->filterByTenantId(1);
        $owner = $query->useOwnerQuery()->asExists();
        $owner->useTeamQuery()->asExists()->filterByName('Support')->end();
        $owner->filterByActive()->end();
        self::assertSame([1, 6], $this->ids($query->orderById()->find()));
    }

    /** ON filters preserve unmatched tasks while WHERE filters restrict them; actual owner getters stay truthful.
     * @return void
     * @throws \Exception If conditional join attachment or hydration fails.
     */
    public function testOnConditionsAndExplicitAliasesDoNotHideActualRelationships(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create($manager)->filterByTenantId(1);
        $query->useOwnerQuery('active_owner')->asLeftJoin()->asJoinCondition()->filterByActive()->end();
        $query->useOwnerQuery('active_owner')->asLeftJoin()->filterById(null, $comparison::ISNULL)->end();
        $query->joinOwner(fetch: true);
        $manager->clear();
        $this->queries->clear();
        $rows = $query->orderById()->find();
        self::assertSame([2, 4], $this->ids($rows));
        self::assertSame('Bob', $rows[0]->getOwner()->getName());
        self::assertNull($rows[1]->getOwner());
        self::assertCount(1, $this->statements());
        self::assertSame(2, substr_count($this->statements()[0], ' LEFT JOIN '));
    }

    /** Replacing WHERE searches must retain ON restrictions and their independently owned bindings.
     * @return void
     * @throws \Exception If named-group replacement or report execution fails.
     */
    public function testPersistentOnBindingsSurviveNamedGroupReplacementAndClones(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $query->useOwnerQuery()->asLeftJoin()->asJoinCondition()->filterByActive()->end();
        $query->filterByLabelOrOwner('Alice');
        self::assertSame([1, 6], $this->ids($query->orderById()->find()));
        $copy = clone $query;
        $copy->filterByLabelOrOwner('unassigned');
        self::assertSame([4], $this->ids($copy->find()));
        $query->filterByLabelOrOwner('');
        self::assertSame([1, 2, 3, 4, 6], $this->ids($query->find()));
        self::assertCount(2, $this->builder($query)->getParameters());
        self::assertSame([4], $this->ids($copy->find()));
    }

    /** Custom order bindings persist with the join but are pruned from count/existence/report execution clones.
     * @return void
     * @throws \Exception If grouped replacement, parameter ownership, or root operations fail.
     */
    public function testOrderingBindingsRemainIndependentOfWhereGroups(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1)->filterByLabelOrOwner('Alice', 1)->orderById();
        self::assertSame([1, 6], $this->ids($query->find()));
        $query->filterByLabelOrOwner('');
        self::assertSame([4, 1, 6, 2, 3], $this->ids($query->find()));
        self::assertCount(2, $this->builder($query)->getParameters());
        self::assertSame(5, $query->count());
        self::assertTrue($query->exists());
        self::assertSame(5, $query->aggregate()->countRows('rows')->findAs(AggregateReport::class)[0]->rows);
        self::assertSame([4], $this->ids($query->paginate(1, 1)->getResults()));
        self::assertCount(2, $this->builder($query)->getParameters(), 'Execution must not remove the source sorting binding.');
    }

    /** A sort parameter also used by WHERE must stay bound when a root operation omits ordering.
     * @return void
     * @throws \Exception If fixture setup or retained-parameter execution fails.
     */
    public function testOrderingBindingAlsoUsedByPredicateIsRetained(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $owner = $query->useOwnerQuery()->asInnerJoin();
        $builder = $this->builder($owner);
        $alias = $builder->getRootAliases()[0];
        $builder->where($alias.'.id >= :threshold')->addOrderBy('ABS('.$alias.'.id - :threshold)')
            ->setParameter('threshold', 1, Types::INTEGER);
        $owner->end();
        self::assertSame(4, $query->count());
        self::assertTrue($query->exists());
        self::assertSame(4, $query->aggregate()->countRows('rows')->findAs(AggregateReport::class)[0]->rows);
    }

    /** Self-relations, target-field ordering, and old direct shorthand share stable reusable joins.
     * @return void
     * @throws \Exception If role aliases, ordering transfer, or fetching fails.
     */
    public function testSelfRelationsOrderingAndDirectJoinReuse(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $join = $this->generated('JoinType');
        $sort = $this->generated('SortDirection');
        $query = $class::create($manager)->filterByTenantId(1)->joinOwner(type: $join::INNER);
        $owner = $query->useOwnerQuery()->asInnerJoin(fetch: true)->orderByName($sort::DESC);
        $owner->useManagerQuery()->asLeftJoin(fetch: true)->end();
        $owner->end();
        $query->joinOwner(true)->joinOwner(true)->orderById();
        $manager->clear();
        $this->queries->clear();
        $rows = $query->find();
        self::assertSame([3, 2, 1, 6], $this->ids($rows));
        self::assertSame('Dana', $rows[2]->getOwner()->getManager()->getName());
        self::assertCount(1, $this->statements());
        self::assertSame(2, substr_count($this->statements()[0], ' JOIN '));
        self::assertSame(2, substr_count(explode(' FROM ', $this->builder($query)->getDQL())[0], 'related_owner'));
    }

    /** Copied bindings and captured expressions must be immune to a retained closed child builder.
     * @return void
     * @throws \Exception If fixture setup, cloning, or predicate capture fails.
     */
    public function testClosedScopeAndSourceClonesKeepIndependentBindings(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $scope = $query->useOwnerQuery()->asInnerJoin()->filterByName('Alice');
        $scope->end();
        foreach ($this->builder($scope)->getParameters() as $parameter) { $parameter->setValue('Bob'); }
        $this->builder($scope)->where('1 = 0');
        $copy = clone $query;
        $copy->useReviewerQuery()->asExists()->end();
        self::assertSame([1, 6], $this->ids($query->orderById()->find()));
        self::assertSame([6], $this->ids($copy->orderById()->find()));
        try { $scope->filterByName('Bob'); self::fail('Closed relationship scope must remain immutable.'); }
        catch (\LogicException $exception) { self::assertStringContainsString('closed child', $exception->getMessage()); }
    }

    /** Typed enum/date lists use normal conversion even when attached through a joined target scope.
     * @return void
     * @throws \Exception If typed parameter conversion or joined execution fails.
     */
    public function testTypedTargetFiltersAndModeSpecificEmptySets(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create($manager)->filterByTenantId(1);
        $query->useOwnerQuery()->asInnerJoin()->filterByState(['active'], $comparison::IN)
            ->filterByCreated([new DateTimeImmutable('2026-01-01')], $comparison::IN)->end();
        self::assertSame([1, 6], $this->ids($query->orderById()->find()));
        $query = $class::create($manager)->filterByTenantId(1);
        $query->useOwnerQuery()->asNotExists()->filterById([], $comparison::IN)->end();
        self::assertSame([1, 2, 3, 4, 6], $this->ids($query->orderById()->find()));
    }

    /** Joined filters must work with count, pagination, aggregates, and existing bounded deletion without extra windows.
     * @return void
     * @throws \Exception If joined reads, counts, report conversion, or bounded deletion fails.
     */
    public function testExistingRootOperationsRetainTheirContracts(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1)->orderById();
        $query->useOwnerQuery()->asInnerJoin(fetch: true)->filterByActive()->end();
        $manager->clear();
        $this->queries->clear();
        self::assertSame(3, $query->count());
        self::assertCount(1, $this->statements());
        $this->queries->clear();
        $page = $query->paginate(2, 1);
        self::assertSame([3], $this->ids($page->getResults()));
        self::assertSame(3, $page->getTotal());
        self::assertCount(2, $this->statements());
        self::assertTrue($query->exists());
        self::assertSame(1, $query->findOne()->getId());
        self::assertSame(3, $query->aggregate()->countRows('rows')->findAs(AggregateReport::class)[0]->rows);
        $manager->clear();
        self::assertSame(1, $query->limit(1)->deleteBulk());
        self::assertSame([3, 6], $this->ids($query->limit(null)->find()));
    }

    /** Generated scopes have an explicit capability surface and never pollute ordinary entity queries.
     * @return void
     * @throws \Exception If generation, reflection, or rebuild checking fails.
     */
    public function testGenerationPreservesConcreteQueriesAndScopeCapabilities(): void
    {
        $this->buildFixture();
        $ordinary = $this->generated('query\\UserQuery');
        $related = $this->generated('query\\related\\UserRelatedQuery');
        $inverse = $this->generated('query\\child\\UserChildQuery');
        self::assertTrue(is_subclass_of($related, $ordinary));
        self::assertFalse(method_exists($ordinary, 'asInnerJoin'));
        self::assertFalse(method_exists($inverse, 'asInnerJoin'));
        self::assertTrue(method_exists($related, 'asInnerJoin'));
        self::assertTrue(method_exists($related, 'filterByActive'));
        $path = $this->configuration->sourceDirectory.'/query/UserQuery.php';
        $before = file_get_contents($path);
        (new Generator($this->configuration))->build();
        self::assertSame($before, file_get_contents($path));
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
        self::assertSame('void', (string) (new \ReflectionMethod($related, 'end'))->getReturnType());
    }

    /** A rejected scope attachment keeps its parent intact and can be corrected before end() is retried.
     * @return void
     * @throws \Exception If fixture setup or corrected attachment fails.
     */
    public function testRejectedScopeCanBeCorrectedWithoutChangingParent(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $before = $this->builder($query)->getDQL();
        $scope = $query->useOwnerQuery()->asInnerJoin()->filterByActive()->limit(1);
        $this->queries->clear();
        try { $scope->end(); self::fail('An independent child limit must be rejected.'); }
        catch (\LogicException $exception) { self::assertStringContainsString('unbounded', $exception->getMessage()); }
        self::assertSame($before, $this->builder($query)->getDQL());
        self::assertCount(1, $this->builder($query)->getParameters());
        self::assertSame([], $this->statements());
        $scope->limit(null)->end();
        self::assertSame([1, 3, 6], $this->ids($query->orderById()->find()));
    }

    /** Owning EXISTS correlates through association-derived targets and does not depend on the parent's key width.
     * @return void
     * @throws \Exception If metadata extension, native fixture setup, or existence queries fail.
     */
    public function testAssociationIdentifiedTargetAndCompositeParent(): void
    {
        $manager = $this->buildFixture();
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        $definitions = [
            'Profile' => '<id name="user" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="user" target-entity="'.$this->generated('entities\\User').'"><join-column name="user_id" referenced-column-name="id" nullable="false"/></one-to-one>',
            'Pair' => '<id name="leftId" column="left_id" type="integer"/><id name="rightId" column="right_id" type="integer"/>'
                .'<many-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'"><join-column name="profile_id" referenced-column-name="user_id" nullable="true"/></many-to-one>',
        ];
        foreach ($definitions as $name => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'relationship_'.strtolower($name), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $connection = $manager->getConnection();
        $connection->executeStatement('CREATE TABLE relationship_profile (user_id INT NOT NULL PRIMARY KEY, label VARCHAR(80) NOT NULL, FOREIGN KEY (user_id) REFERENCES relationship_user(id))');
        $connection->executeStatement('CREATE TABLE relationship_pair (left_id INT NOT NULL, right_id INT NOT NULL, profile_id INT NULL, PRIMARY KEY (left_id, right_id), FOREIGN KEY (profile_id) REFERENCES relationship_profile(user_id))');
        $connection->executeStatement('INSERT INTO relationship_profile (user_id, label) VALUES (1, :label)', ['label' => 'matching']);
        $connection->executeStatement('INSERT INTO relationship_pair (left_id, right_id, profile_id) VALUES (1, 1, 1), (1, 2, NULL)');
        $manager = $this->project->createManager($connection);
        $class = $this->generated('query\\PairQuery');
        $query = $class::create($manager);
        $profile = $query->useProfileQuery()->asExists()->filterByLabel('matching');
        $profile->useUserQuery()->asInnerJoin()->filterByActive()->end();
        $profile->end();
        self::assertSame(1, $query->count());
        self::assertTrue($query->exists());
        $query = $class::create($manager);
        $query->useProfileQuery()->asNotExists()->end();
        self::assertSame(1, $query->count());
    }

    /** Invalid scopes, modes, aliases, query shapes, and fetching combinations fail before any SQL.
     * @param string $case Invalid caller action arranged on its own fixture.
     * @return void
     * @throws \Exception If independent fixture construction fails unexpectedly.
     */
    #[DataProvider('invalidScopes')]
    public function testInvalidScopesFailBeforeSql(string $case): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $join = $this->generated('JoinType');
        $query = $class::create($manager)->filterByTenantId(1);
        $this->queries->clear();
        try {
            $scope = $query->useOwnerQuery();
            match ($case) {
                'missing mode' => $scope->filterByActive(),
                'missing mode end' => $scope->end(),
                'late mode' => $scope->asExists()->filterByActive()->asLeftJoin(),
                'limit' => $scope->asInnerJoin()->limit(1)->end(),
                'offset' => $this->invalidBuilderShape($scope->asInnerJoin(), 'offset'),
                'group' => $this->invalidBuilderShape($scope->asInnerJoin(), 'group'),
                'scalar' => $this->invalidBuilderShape($scope->asInnerJoin(), 'scalar'),
                'arbitrary' => $this->invalidBuilderShape($scope->asInnerJoin(), 'arbitrary'),
                'missing root' => $this->invalidBuilderShape($scope->asInnerJoin(fetch: true), 'missing root'),
                'nested fetch' => $scope->asInnerJoin()->useTeamQuery()->asLeftJoin(fetch: true),
                'existence fetch' => $scope->asExists()->useTeamQuery()->asLeftJoin(fetch: true),
                'on fetching' => $scope->asLeftJoin(fetch: true)->asJoinCondition(),
                'on existence' => $scope->asExists()->asJoinCondition(),
                'on late' => $scope->asLeftJoin()->filterByActive()->asJoinCondition(),
                'on nested' => $scope->asLeftJoin()->asJoinCondition()->joinTeam(),
                'on nested scope' => $scope->asLeftJoin()->asJoinCondition()->useTeamQuery()->asInnerJoin(),
                'parent editing' => $query->filterById(1),
                'parent execute' => $query->find(),
                'child execute' => $scope->asInnerJoin()->count(),
                'child clone' => clone $scope,
                'child aggregate' => $scope->asInnerJoin()->aggregate(),
            };
            self::fail('Invalid relationship use must fail: '.$case);
        } catch (\LogicException $exception) {
            self::assertNotSame('', $exception->getMessage());
            self::assertSame([], $this->statements());
        }
    }

    /** Supply distinct misuses without asserting private implementation details.
     * @return iterable<string, array{string}> Invalid scope cases.
     */
    public static function invalidScopes(): iterable
    {
        foreach (['missing mode', 'missing mode end', 'late mode', 'limit', 'offset', 'group', 'scalar', 'arbitrary', 'missing root',
            'nested fetch', 'existence fetch', 'on fetching', 'on existence', 'on late', 'on nested', 'on nested scope', 'parent editing',
            'parent execute', 'child execute', 'child clone', 'child aggregate'] as $case) { yield $case => [$case]; }
    }

    /** Alias/type conflicts and attempts to fetch conditional targets fail without mutating a valid source.
     * @param string $case Conflicting join request.
     * @return void
     * @throws \Exception If fixture setup fails unexpectedly.
     */
    #[DataProvider('invalidJoins')]
    public function testConflictingJoinsFailBeforeSql(string $case): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\TaskQuery');
        $join = $this->generated('JoinType');
        $query = $class::create($manager)->filterByTenantId(1);
        $this->queries->clear();
        try {
            match ($case) {
                'type' => $query->joinOwner()->joinOwner(type: $join::INNER),
                'path' => $query->joinOwner(alias: 'role')->joinReviewer(alias: 'role'),
                'root alias' => $query->joinOwner(alias: 'e'),
                'bad alias' => $query->useOwnerQuery('owner; DROP TABLE task')->asInnerJoin(),
                'fetch on' => $this->invalidConditionalFetch($query),
            };
            self::fail('Conflicting join must fail: '.$case);
        } catch (\LogicException $exception) {
            self::assertNotSame('', $exception->getMessage());
            self::assertSame([], $this->statements());
        }
    }

    /** Enumerate conflicts that could otherwise change SQL meaning or hydrate a missing relationship.
     * @return iterable<string, array{string}> Invalid join cases.
     */
    public static function invalidJoins(): iterable
    {
        foreach (['type', 'path', 'root alias', 'bad alias', 'fetch on'] as $case) { yield $case => [$case]; }
    }

    /** Arrange unsupported direct builder edits without exposing a public query-builder API.
     * @param Query<object> $scope Owning scope already using an INNER join mode.
     * @param string $shape Unsupported shape to attach.
     * @return void
     * @throws \LogicException When end() validates this deliberately invalid scope.
     */
    private function invalidBuilderShape(Query $scope, string $shape): void
    {
        $builder = $this->builder($scope);
        $alias = $builder->getRootAliases()[0];
        if ($shape === 'missing root') { $scope->joinTeam(); }
        match ($shape) {
            'offset' => $builder->setFirstResult(1),
            'group' => $builder->groupBy($alias.'.id'),
            'scalar' => $builder->select($alias.'.id'),
            'arbitrary' => $builder->innerJoin($this->generated('entities\\User'), 'peer', 'WITH', 'peer.id = '.$alias.'.id'),
            'missing root' => $builder->select($alias.'_related_team'),
        };
        $scope->end();
    }

    /** Attach an ON-filtered relationship then request fetching of that same alias.
     * @param Query<object> $query Root task query.
     * @return void
     * @throws \LogicException When the conditional relationship is requested for hydration.
     */
    private function invalidConditionalFetch(Query $query): void
    {
        $query->useOwnerQuery()->asLeftJoin()->asJoinCondition()->filterByActive()->end();
        $query->joinOwner(true);
    }

    /** Generate and seed a complete independent relationship graph using an observed native connection.
     * @return EntityManagerInterface Fixture manager with empty managed state after seeding.
     * @throws \Exception If mapping generation, schema creation, or persistence fails.
     */
    protected function buildFixture(): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $state = 'relationship_state_'.substr(hash('sha256', $this->configuration->namespace), 0, 12);
        $definitions = [
            'Team' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/>',
            'User' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/>'
                .'<field name="isActive" column="is_active" type="boolean"/><field name="created" type="datetime_immutable"/>'
                .'<field name="state" type="'.$state.'"><options><option name="commonormEnumValues"><option name="0">inactive</option><option name="1">active</option></option></options></field>'
                .'<many-to-one field="team" target-entity="'.$this->generated('entities\\Team').'"><join-column name="team_id" referenced-column-name="id" nullable="true"/></many-to-one>'
                .'<many-to-one field="manager" target-entity="'.$this->generated('entities\\User').'"><join-column name="manager_id" referenced-column-name="id" nullable="true"/></many-to-one>',
            'Task' => '<id name="id" type="integer"/><field name="tenantId" column="tenant_id" type="integer"/><field name="label" type="string" length="80"/>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\User').'"><join-column name="owner_id" referenced-column-name="id" nullable="true"/></many-to-one>'
                .'<many-to-one field="reviewer" target-entity="'.$this->generated('entities\\User').'"><join-column name="reviewer_id" referenced-column-name="id" nullable="true"/></many-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'relationship_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        foreach (['Task', 'User'] as $model) {
            $custom = file_get_contents(__DIR__.'/Fixtures/queries/Relationship'.$model.'Query.php.tpl');
            file_put_contents($this->configuration->sourceDirectory.'/query/'.$model.'Query.php', str_replace('NAMESPACE', $this->configuration->namespace, $custom));
        }
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('relationship-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        $manager = $this->createSchema();
        $team = $this->generated('entities\\Team');
        $support = (new $team())->setId(10)->setName('Support');
        $sales = (new $team())->setId(20)->setName('Sales');
        $manager->persist($support);
        $manager->persist($sales);
        $user = $this->generated('entities\\User');
        $users = [];
        foreach ([1 => 'Alice', 2 => 'Bob', 3 => 'Carl', 4 => 'Dana'] as $id => $name) {
            $users[$id] = (new $user())->setId($id)->setName($name)->setIsActive($id !== 2)->setState($id === 2 ? 'inactive' : 'active')
                ->setCreated(new DateTimeImmutable('2026-01-0'.$id))->setTeam($id === 3 ? $sales : $support);
            $manager->persist($users[$id]);
        }
        $users[1]->setManager($users[4]);
        $task = $this->generated('entities\\Task');
        foreach ([1 => 'first', 2 => 'second', 3 => 'sales', 4 => 'unassigned', 5 => 'other', 6 => 'repeat'] as $id => $label) {
            $owner = match ($id) { 2 => $users[2], 3 => $users[3], 4 => null, default => $users[1] };
            $reviewer = match ($id) { 1 => null, 3, 6 => $users[2], default => $users[1] };
            $manager->persist((new $task())->setId($id)->setTenantId($id === 5 ? 2 : 1)->setLabel($label)->setOwner($owner)->setReviewer($reviewer));
        }
        $manager->flush();
        $manager->clear();
        return $manager;
    }

    /** Read identifiers only from already loaded fixture entities.
     * @param list<object> $models Typed root entities returned by a query.
     * @return list<int> Root identifiers in query order; no SQL is executed.
     */
    protected function ids(array $models): array
    {
        $ids = [];
        foreach ($models as $model) { $ids[] = $model->getId(); }
        return $ids;
    }

    /** Access native builder state solely to arrange invalid shapes and verify immutable capture.
     * @param Query<object> $query Root or relationship query from this fixture.
     * @return QueryBuilder Existing builder, without changing the public package API.
     */
    private function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }

    /** Extract observed SQL without exposing bound credentials or row values.
     * @return list<string> Statements in execution order.
     */
    protected function statements(): array
    {
        $sql = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql'])) { $sql[] = $record->context['sql']; }
        }
        return $sql;
    }
}
