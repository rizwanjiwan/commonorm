<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use ReflectionMethod;
use ReflectionProperty;
use rizwanjiwan\commonorm\EntityInterface;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Query\Query;
use Tests\Support\LoadObserver;

/** Execute correlated child predicates on independent rows and observe their actual SQL cost. */
class RelatedQueryTest extends PackageTestCase
{
    /** Captured statements belong only to this fixture's explicitly configured connection. */
    private TestHandler $queries;

    /** A type match and an age match on different children must not qualify their parent.
     * @return void
     * @throws \Exception If generation, conversion, or query execution fails.
     */
    public function testRestrictionsApplyToOneChildAndComposeInEitherOrder(): void
    {
        $this->buildFixture();
        foreach ([true, false] as $rootFirst) {
            $query = $this->fileQuery();
            if ($rootFirst) { $query->filterByTenantId(1); }
            $query->useCommunicationQuery()->asExists()->filterByType('Email')
                ->filterByOlderThan(new DateTimeImmutable('2026-01-02 12:00:00'))->end();
            if (!$rootFirst) { $query->filterByTenantId(1); }
            self::assertSame(['both'], $this->names($query->orderById()->find()));
            self::assertSame(1, $query->count());
            self::assertTrue($query->exists());
        }
    }

    /** NOT EXISTS includes empty parents and parents whose children do not satisfy the full scope.
     * @return void
     * @throws \Exception If fixture creation or query execution fails.
     */
    public function testNotExistsAndUnrestrictedEmptyChildSets(): void
    {
        $this->buildFixture();
        $query = $this->fileQuery()->filterByTenantId(1);
        $query->useCommunicationQuery()->filterByType('Email')
            ->filterByOlderThan(new DateTimeImmutable('2026-01-02 12:00:00'))->asNotExists()->end();
        self::assertSame(['split', 'fresh', 'empty', 'sms-old', 'boundary'], $this->names($query->orderById()->find()));
        $empty = $this->fileQuery()->filterByTenantId(1);
        $empty->useCommunicationQuery()->asNotExists()->end();
        self::assertSame(['empty'], $this->names($empty->find()));
        $populated = $this->fileQuery()->filterByTenantId(1);
        $populated->useCommunicationQuery()->asExists()->end();
        self::assertSame(['both', 'split', 'fresh', 'sms-old', 'boundary'], $this->names($populated->orderById()->find()));
    }

    /** Child OR branches cannot escape correlation, and unfinished child groups cannot be attached.
     * @return void
     * @throws \Exception If fixture creation or completed query execution fails.
     */
    public function testChildOrGroupsKeepEveryBranchCorrelated(): void
    {
        $this->buildFixture();
        $empty = $this->fileQuery()->filterById(4);
        $child = $empty->useCommunicationQuery()->asExists()->beginTypeGroup()->filterByType('Email')->filterByType('Sms');
        $this->queries->clear();
        try { $child->end(); self::fail('A child OR group must finish before attachment.'); }
        catch (LogicException $exception) { self::assertStringContainsString('Finish child OR groups', $exception->getMessage()); }
        self::assertCount(1, $this->builder($empty)->getParameters(), 'Failed attachment must retain only the parent ID binding.');
        self::assertSame([], $this->selectSql());
        $child->endTypeGroup()->end();
        self::assertFalse($empty->exists(), 'Other files and an orphan communication cannot satisfy this parent.');
        $all = $this->fileQuery()->filterByTenantId(1)->orderById();
        $all->useCommunicationQuery()->asExists()->beginTypeGroup()->filterByType('Email')->filterByType('Sms')->endTypeGroup()->end();
        self::assertSame(['both', 'split', 'fresh', 'sms-old', 'boundary'], $this->names($all->find()));
    }

    /** Multiple matching children require only count plus row selection, with no child hydration.
     * @return void
     * @throws \Exception If persistence, pagination, or event observation fails.
     */
    public function testOrdinaryPagesUseTwoSelectsWithoutDuplicatingRoots(): void
    {
        $manager = $this->buildFixture();
        $file = $this->generated('entities\\File');
        $this->communication($manager, 20, $file::getRepository($manager)->findPk(3), 'Email', new DateTimeImmutable('2026-01-01'));
        $manager->flush();
        $manager->clear();
        $observer = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $observer);
        $query = $this->fileQuery()->filterByTenantId(1)->orderById();
        $query->useCommunicationQuery()->asExists()->filterByType('Email')
            ->filterByOlderThan(new DateTimeImmutable('2026-01-02 12:00:00'))->end();
        $this->queries->clear();
        $page = $query->paginate(2, 1);
        self::assertSame(2, $page->getTotal());
        self::assertSame(['fresh'], $this->names($page->getResults()));
        $sql = $this->selectSql();
        self::assertCount(2, $sql);
        self::assertStringContainsString('EXISTS', strtoupper($sql[1]));
        self::assertStringNotContainsString('DISTINCT', strtoupper($sql[1]));
        self::assertStringNotContainsString(' JOIN ', strtoupper($sql[1]));
        self::assertSame(1, $observer->count());
        self::assertSame([$file], array_keys($manager->getUnitOfWork()->getIdentityMap()));
        self::assertSame(['both', 'fresh'], $this->names($query->find()), 'Pagination must not limit the retained parent.');
    }

    /** A named OR combines a core-column branch with EXISTS and owns every imported child binding.
     * @return void
     * @throws \Exception If group replacement, parameter conversion, or execution fails.
     */
    public function testCoreColumnOrGroupsReplaceAndClearChildBindings(): void
    {
        $this->buildFixture();
        $cutoff = new DateTimeImmutable('2026-01-02 12:00:00');
        $query = $this->fileQuery()->filterByTenantId(1)->filterByCommunicationSearch('empty', ['Email'], $cutoff)->orderById();
        self::assertSame(['both', 'empty'], $this->names($query->find()));
        $query->filterByCommunicationSearch('absent', ['Sms'], $cutoff);
        self::assertSame(['split', 'sms-old'], $this->names($query->find()));
        self::assertCount(4, $this->builder($query)->getParameters());
        $query->clearCommunicationSearch();
        self::assertSame(['both', 'split', 'fresh', 'empty', 'sms-old', 'boundary'], $this->names($query->find()));
        self::assertCount(1, $this->builder($query)->getParameters());
        $query->filterByCommunicationSearch('empty', ['Email'], $cutoff);
        self::assertSame(2, $query->count());
    }

    /** Completed parent clones retain independent groups, parameters, and future child namespaces.
     * @return void
     * @throws \Exception If cloning, replacement, or execution fails.
     */
    public function testClonesAndRetainedChildBuildersCannotChangeCapturedPredicates(): void
    {
        $this->buildFixture();
        $cutoff = new DateTimeImmutable('2026-01-02 12:00:00');
        $query = $this->fileQuery()->filterByTenantId(1)->filterByCommunicationSearch('empty', ['Email'], $cutoff)->orderById();
        $copy = clone $query;
        self::assertNotSame($this->builder($query)->getParameters()->first(), $this->builder($copy)->getParameters()->first());
        $copy->filterByCommunicationSearch('absent', ['Sms'], $cutoff);
        $copy->useCommunicationQuery()->asNotExists()->filterByType('Email')->end();
        self::assertSame(['sms-old'], $this->names($copy->find()));
        self::assertSame(['both', 'empty'], $this->names($query->find()));
        $copy->clearCommunicationSearch();
        self::assertSame(['empty', 'sms-old'], $this->names($copy->find()));

        $captured = $this->fileQuery()->filterByTenantId(1);
        $child = $captured->useCommunicationQuery()->asExists()->filterByType('Email')->filterByOlderThan($cutoff);
        $child->end();
        foreach ($this->builder($child)->getParameters() as $parameter) {
            if ($parameter->getValue() === 'Email') { $parameter->setValue('Sms', $parameter->getType()); }
        }
        $this->builder($child)->where('1 = 0');
        self::assertSame(['both'], $this->names($captured->find()));
    }

    /** Independent sibling predicates retain distinct aliases, bindings, and ordinary parent filters.
     * @return void
     * @throws \Exception If binding transfer or query execution fails.
     */
    public function testMultipleChildScopesKeepTheirBindingsAndAliasesDistinct(): void
    {
        $this->buildFixture();
        $query = $this->fileQuery()->filterByTenantId(1);
        $query->useCommunicationQuery()->asExists()->filterByType('Email')->end();
        $query->useCommunicationQuery()->asNotExists()->filterByType('Sms')->end();
        $query->filterByName('%', $this->generated('Comparison')::LIKE)->orderById();
        self::assertSame(['both', 'fresh', 'boundary'], $this->names($query->find()));
        $names = [];
        foreach ($this->builder($query)->getParameters() as $parameter) { $names[] = $parameter->getName(); }
        self::assertSame($names, array_values(array_unique($names)));
        self::assertCount(4, $names);
    }

    /** Rebuild stale query bases and child subtypes while preserving concrete application classes.
     * Child subtypes retain inherited application methods and end(): void; ordinary queries keep
     * their existing API without related-only mode or completion methods.
     * @return void
     * @throws \Exception If generation, file preservation, reflection, or execution fails.
     */
    public function testGeneratedSubtypeAndConcreteFilesSurviveRebuilds(): void
    {
        $this->buildFixture();
        $ordinary = $this->generated('query\\CommunicationQuery');
        $childClass = $this->generated('query\\child\\CommunicationChildQuery');
        self::assertTrue(is_subclass_of($childClass, $ordinary));
        self::assertFalse(method_exists($ordinary, 'asExists'));
        self::assertFalse(method_exists($ordinary, 'asNotExists'));
        self::assertFalse(method_exists($ordinary, 'end'));
        foreach (['asExists', 'asNotExists', 'end'] as $operation) {
            try { $childClass::create($this->project->getDefaultManager())->$operation(); self::fail('A standalone child subtype has no related scope.'); }
            catch (LogicException $exception) { self::assertStringContainsString($operation === 'end' ? 'asExists()' : 'use...Query()', $exception->getMessage()); }
        }
        try { $childClass::create($this->project->getDefaultManager())->exists(); self::fail('Standalone child subtypes must also reject terminal execution.'); }
        catch (LogicException $exception) { self::assertStringContainsString('child query scopes cannot execute', $exception->getMessage()); }
        self::assertSame($childClass, (string) (new ReflectionMethod($this->generated('query\\FileQuery'), 'useCommunicationQuery'))->getReturnType());
        self::assertSame('void', (string) (new ReflectionMethod($childClass, 'end'))->getReturnType());
        $root = $this->configuration->sourceDirectory;
        $concreteSources = [];
        foreach (['entities/Communication.php', 'query/CommunicationQuery.php', 'query/FileQuery.php', 'repositories/CommunicationRepository.php'] as $relativePath) {
            $path = $root.'/'.$relativePath;
            $source = file_get_contents($path)."\n// Application-owned related-query fixture.\n";
            file_put_contents($path, $source);
            $concreteSources[$path] = $source;
        }
        $generatedSources = [];
        foreach (['query/base/FileQueryBase.php', 'query/child/CommunicationChildQuery.php'] as $relativePath) {
            $path = $root.'/'.$relativePath;
            $source = file_get_contents($path);
            $generatedSources[$path] = $source;
            file_put_contents($path, $source."\n// Stale generated query fixture.\n");
        }
        $generator = new Generator($this->configuration);
        self::assertEqualsCanonicalizing(array_keys($generatedSources), $generator->build(true)->changedPaths);
        $generator->build();
        foreach ($generatedSources as $path => $source) { self::assertSame($source, file_get_contents($path)); }
        foreach ($concreteSources as $path => $source) { self::assertSame($source, file_get_contents($path)); }
        self::assertSame([], $generator->build(true)->changedPaths);
        $query = $this->fileQuery()->filterById(1);
        $query->useCommunicationQuery()->asExists()->joinFile()->filterByFileId(1)
            ->filterByOlderThan(new DateTimeImmutable('2026-01-02'))->end();
        self::assertSame(['both'], $this->names($query->find()));
    }

    /** Explicit association suffixes distinguish two child relationships to the same parent type.
     * @return void
     * @throws \Exception If generation or correlated execution fails.
     */
    public function testAmbiguousRelationshipsReceiveExplicitEntryPoints(): void
    {
        $this->buildFixture();
        $source = $this->fileQuery()->orderById();
        self::assertFalse(method_exists($source, 'useTransferQuery'));
        $source->useTransferViaSourceFileQuery()->asExists()->end();
        self::assertSame(['both', 'fresh'], $this->names($source->find()));
        $destination = $this->fileQuery()->orderById();
        $destination->useTransferViaDestinationFileQuery()->asExists()->end();
        self::assertSame(['both', 'split'], $this->names($destination->find()));
    }

    /** Mapped enum lists, timestamp lists, and exclusive cutoff precision keep their DBAL conversions.
     * @return void
     * @throws \Exception If fixture creation, conversion, or query execution fails.
     */
    public function testEnumDateListsAndEmptyListsKeepTheirMeaning(): void
    {
        $manager = $this->buildFixture();
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT type FROM related_communication WHERE id = 1'));
        $comparison = $this->generated('Comparison');
        $query = $this->fileQuery()->filterByTenantId(1);
        $query->useCommunicationQuery()->filterByType(['Email'], $comparison::IN)
            ->filterByCreated([new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-01 06:00:00')], $comparison::IN)
            ->asExists()->end();
        self::assertSame(['both'], $this->names($query->find()));
        foreach ([true, false] as $negated) {
            $empty = $this->fileQuery()->filterByTenantId(1);
            $child = $empty->useCommunicationQuery()->filterByType([], $comparison::IN);
            if ($negated) { $child->asNotExists(); } else { $child->asExists(); }
            $child->end();
            self::assertSame($negated ? 6 : 0, $empty->count());
        }
        // The existing mapped TIMESTAMP preserves microseconds on SQLite and whole seconds on
        // MySQL. Exercise the exclusive boundary at each platform's supported storage precision.
        $microseconds = $manager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
        $stored = new DateTimeImmutable($microseconds ? '2026-01-02 12:00:00.123455' : '2026-01-02 12:00:01');
        $cutoff = new DateTimeImmutable($microseconds ? '2026-01-02 12:00:00.123456' : '2026-01-02 12:00:02');
        $file = $this->generated('entities\\File');
        $this->communication($manager, 20, $file::getRepository($manager)->findPk(7), 'Email', $stored);
        $manager->flush();
        $before = $this->fileQuery()->filterById(7);
        $before->useCommunicationQuery()->asExists()->filterByCreated($cutoff, $comparison::LESS_THAN)
            ->filterByCreated(new DateTimeImmutable('2026-01-02 12:00:00'), $comparison::GREATER_THAN)->end();
        self::assertTrue($before->exists());
        $equal = $this->fileQuery()->filterById(7);
        $equal->useCommunicationQuery()->asExists()->filterByCreated($stored, $comparison::LESS_THAN)
            ->filterByCreated(new DateTimeImmutable('2026-01-02 12:00:00'), $comparison::GREATER_THAN)->end();
        self::assertFalse($equal->exists());
    }

    /** Unfinished scopes can be completed, while closed children reject all execution and reuse.
     * Every rejected operation must stop before SQL, including child deletes and cloning after end().
     * @return void
     * @throws \Exception If fixture setup or the recovered query fails.
     */
    public function testUnfinishedAndClosedScopesCannotExecuteOrClone(): void
    {
        $this->buildFixture();
        $query = $this->fileQuery();
        $child = $query->useCommunicationQuery()->filterByType('Email');
        $this->queries->clear();
        foreach ([$query, $child] as $scope) {
            foreach (['find', 'findOne', 'exists', 'count', 'paginate', 'delete', 'deleteBulk', 'clone'] as $operation) {
                try {
                    match ($operation) {
                        'find' => $scope->find(), 'findOne' => $scope->findOne(), 'exists' => $scope->exists(),
                        'count' => $scope->count(), 'paginate' => $scope->paginate(1, 1), 'delete' => $scope->delete(),
                        'deleteBulk' => $scope->deleteBulk(), 'clone' => clone $scope,
                    };
                    self::fail('Unfinished parent and child scopes must reject '.$operation.'.');
                } catch (LogicException $exception) { self::assertStringContainsString('child', $exception->getMessage()); }
            }
        }
        try { $child->end(); self::fail('A child requires an explicit mode.'); }
        catch (LogicException $exception) { self::assertStringContainsString('asExists()', $exception->getMessage()); }
        self::assertSame([], $this->queries->getRecords());
        $child->asNotExists()->asExists()->end();
        self::assertTrue($query->exists());
        $this->queries->clear();
        foreach (['end', 'asExists', 'asNotExists', 'filterByType'] as $operation) {
            try {
                if ($operation === 'filterByType') { $child->filterByType('Sms'); } else { $child->$operation(); }
                self::fail('A closed child must reject '.$operation.'.');
            } catch (LogicException $exception) { self::assertStringContainsString('closed', $exception->getMessage()); }
        }
        foreach (['find', 'findOne', 'exists', 'count', 'paginate', 'delete', 'deleteBulk', 'clone'] as $operation) {
            try {
                match ($operation) {
                    'find' => $child->find(), 'findOne' => $child->findOne(), 'exists' => $child->exists(),
                    'count' => $child->count(), 'paginate' => $child->paginate(1, 1), 'delete' => $child->delete(),
                    'deleteBulk' => $child->deleteBulk(), 'clone' => clone $child,
                };
                self::fail('A closed child must reject '.$operation.'.');
            } catch (LogicException $exception) { self::assertStringContainsString('child query scopes cannot execute or clone', $exception->getMessage()); }
        }
        self::assertSame([], $this->queries->getRecords());
    }

    /** Unsupported child shapes fail without SQL or changes to existing parent predicates/bindings.
     * Include HAVING and INDEX BY alongside the public ordering, selection, and pagination boundaries.
     * @return void
     * @throws \Exception If fixture generation fails.
     */
    public function testUnsupportedChildShapesAndParentEditsFailBeforeSql(): void
    {
        $this->buildFixture();
        $this->queries->clear();
        foreach (['limit', 'offset', 'ordering', 'fetch', 'distinct', 'collection', 'group', 'having', 'index', 'hint', 'selection'] as $shape) {
            $parent = $this->fileQuery()->filterByTenantId(1);
            $parentBuilder = $this->builder($parent);
            $parentDql = $parentBuilder->getDQL();
            $parentParameter = $parentBuilder->getParameters()->first();
            $child = $parent->useCommunicationQuery()->asExists()->filterByType('Email');
            $builder = $this->builder($child);
            $alias = $builder->getRootAliases()[0];
            match ($shape) {
                'limit' => $child->limit(1), 'offset' => $builder->setFirstResult(1), 'ordering' => $child->orderById(),
                'fetch' => $child->joinFile(true), 'distinct' => $child->distinct(), 'collection' => $child->withCollectionPagination(),
                'group' => $builder->groupBy($alias.'.id'), 'having' => $builder->having('1 = 1'),
                'index' => $builder->indexBy($alias, $alias.'.id'), 'hint' => $builder->setHint('unsupported', true),
                'selection' => $builder->select('1'),
            };
            try { $child->end(); self::fail('Unsupported child '.$shape.' must be rejected.'); }
            catch (LogicException $exception) { self::assertStringContainsString('Child predicates require', $exception->getMessage()); }
            self::assertSame($parentDql, $parentBuilder->getDQL());
            self::assertSame([$parentParameter], $parentBuilder->getParameters()->toArray());
            self::assertSame(1, $parentParameter->getValue());
            self::assertSame([], $this->queries->getRecords());
        }
        $parent = $this->fileQuery();
        $child = $parent->useCommunicationQuery()->asExists();
        foreach (['filter', 'group', 'child'] as $operation) {
            try {
                match ($operation) {
                    'filter' => $parent->filterByTenantId(1), 'group' => $parent->clearCommunicationSearch(),
                    'child' => $parent->useCommunicationQuery(),
                };
                self::fail('Parent edits must wait for its open child.');
            } catch (LogicException $exception) { self::assertStringContainsString('open child', $exception->getMessage()); }
        }
        $child->end();
        self::assertSame([], $this->queries->getRecords());
    }

    /** Reserved aliases are skipped and manually conflicting aliases/bindings fail before attachment.
     * @return void
     * @throws \Exception If fixture generation or recovered execution fails.
     */
    public function testAliasAndParameterCollisionsAreExplicitAndRecoverable(): void
    {
        $this->buildFixture();
        $parent = $this->fileQuery()->filterById(1);
        $this->builder($parent)->leftJoin($this->generated('entities\\Communication'), 'commonorm_child_0', 'WITH', '1 = 0');
        $child = $parent->useCommunicationQuery()->asExists()->filterByType('Email');
        self::assertSame(['commonorm_child_1'], $this->builder($child)->getRootAliases());
        $parameter = $this->builder($child)->getParameters()->first();
        $this->builder($parent)->setParameter($parameter->getName(), 'Sms', $parameter->getType());
        try { $child->end(); self::fail('A conflicting binding must not be overwritten.'); }
        catch (LogicException $exception) { self::assertStringContainsString('parameter collides', $exception->getMessage()); }
        self::assertSame('Sms', $this->builder($parent)->getParameter($parameter->getName())->getValue());
        $this->builder($parent)->getParameters()->removeElement($this->builder($parent)->getParameter($parameter->getName()));
        $alias = $this->builder($child)->getRootAliases()[0];
        $this->builder($child)->leftJoin($alias.'.file', 'e');
        try { $child->end(); self::fail('A child join must not shadow the parent.'); }
        catch (LogicException $exception) { self::assertStringContainsString('alias collides', $exception->getMessage()); }
        $this->builder($child)->resetDQLPart('join');
        $child->end();
        self::assertSame(['both'], $this->names($parent->find()));
        $this->builder($parent)->leftJoin($this->generated('entities\\Communication'), $alias, 'WITH', '1 = 0');
        $this->queries->clear();
        try { $parent->find(); self::fail('Later parent joins must not shadow captured child aliases.'); }
        catch (LogicException $exception) { self::assertStringContainsString('alias collides', $exception->getMessage()); }
        self::assertSame([], $this->selectSql());
    }

    /** Derived parent identifiers, composite child keys, and nested self-relations remain correlated.
     * @return void
     * @throws \Exception If generation, schema creation, or query execution fails.
     */
    public function testDerivedCompositeAndNestedRelationships(): void
    {
        $manager = $this->buildFixture(true);
        $fileClass = $this->generated('entities\\File');
        $file = $fileClass::getRepository($manager)->findPk(1);
        $profileClass = $this->generated('entities\\Profile');
        $profile = (new $profileClass())->setFile($file);
        $manager->persist($profile);
        $manager->flush();
        $noteClass = $this->generated('entities\\Note');
        $manager->persist((new $noteClass())->setId(1)->setProfile($profile)->setLabel('match'));
        $attachmentClass = $this->generated('entities\\Attachment');
        $manager->persist((new $attachmentClass())->setFile($file)->setSequence(1));
        $manager->persist((new $attachmentClass())->setFile($file)->setSequence(2));
        $nodeClass = $this->generated('entities\\Node');
        $root = (new $nodeClass())->setId(1)->setName('root');
        $middle = (new $nodeClass())->setId(2)->setName('middle')->setParent($root);
        $leaf = (new $nodeClass())->setId(3)->setName('leaf')->setParent($middle);
        foreach ([$root, $middle, $leaf] as $node) { $manager->persist($node); }
        $manager->flush();
        $profileQuery = $this->generated('query\\ProfileQuery')::create($manager);
        $profileQuery->useNoteQuery()->asExists()->filterByLabel('match')->end();
        self::assertSame(1, $profileQuery->count());
        $files = $this->fileQuery();
        $files->useAttachmentQuery()->asExists()->end();
        self::assertSame(['both'], $this->names($files->find()));
        $nodes = $this->generated('query\\NodeQuery')::create($manager);
        $child = $nodes->useNodeQuery()->asExists()->filterByName('middle');
        $child->useNodeQuery()->asExists()->filterByName('leaf')->end();
        $child->end();
        self::assertSame(['root'], $this->names($nodes->find()));
    }

    /** Build standard XML, concrete query extensions, and independently specified fixture rows.
     * @param bool $extended Whether to include derived/composite/self-referencing relationship fixtures.
     * @return EntityManagerInterface Fixture-owned manager with persisted rows and an empty identity map.
     * @throws \Exception If generation, schema creation, or persistence fails.
     */
    protected function buildFixture(bool $extended = false): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $enumType = 'related_type_'.substr(hash('sha256', $this->configuration->namespace), 0, 12);
        $definitions = [
            'File' => '<id name="id" type="integer"/><field name="name" type="string" length="80"/><field name="tenantId" column="tenant_id" type="integer"/>',
            'Communication' => '<id name="id" type="integer"/><field name="created" type="commonorm_timestamp"/>'
                .'<field name="type" type="'.$enumType.'"><options><option name="commonormEnumValues"><option name="0">Sms</option><option name="1">Email</option></option></options></field>'
                .'<many-to-one field="file" target-entity="'.$this->generated('entities\\File').'"><join-column name="file_id" referenced-column-name="id" nullable="true"/></many-to-one>',
            'Transfer' => '<id name="id" type="integer"/>'
                .'<many-to-one field="sourceFile" target-entity="'.$this->generated('entities\\File').'"><join-column name="source_file_id" referenced-column-name="id" nullable="false"/></many-to-one>'
                .'<many-to-one field="destinationFile" target-entity="'.$this->generated('entities\\File').'"><join-column name="destination_file_id" referenced-column-name="id" nullable="false"/></many-to-one>',
        ];
        if ($extended) {
            $definitions['Profile'] = '<id name="file" association-key="true"/><one-to-one field="file" target-entity="'.$this->generated('entities\\File').'"><join-column name="file_id" referenced-column-name="id" nullable="false"/></one-to-one>';
            $definitions['Note'] = '<id name="id" type="integer"/><field name="label" type="string" length="80"/><many-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'"><join-column name="profile_id" referenced-column-name="file_id" nullable="false"/></many-to-one>';
            $definitions['Attachment'] = '<id name="file" association-key="true"/><id name="sequence" type="integer"/><many-to-one field="file" target-entity="'.$this->generated('entities\\File').'"><join-column name="file_id" referenced-column-name="id" nullable="false"/></many-to-one>';
            $definitions['Node'] = '<id name="id" type="integer"/><field name="name" type="string" length="80"/><many-to-one field="parent" target-entity="'.$this->generated('entities\\Node').'"><join-column name="parent_id" referenced-column-name="id" nullable="true"/></many-to-one>';
        }
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'related_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        foreach (['File', 'Communication'] as $name) {
            $source = file_get_contents(__DIR__.'/Fixtures/queries/Related'.$name.'Query.php.tpl');
            file_put_contents($this->configuration->sourceDirectory.'/query/'.$name.'Query.php', str_replace('NAMESPACE', $this->configuration->namespace, $source));
        }
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('related-query-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        $manager = $this->createSchema();
        $fileClass = $this->generated('entities\\File');
        $files = [];
        foreach ([1 => 'both', 2 => 'split', 3 => 'fresh', 4 => 'empty', 5 => 'other-tenant', 6 => 'sms-old', 7 => 'boundary'] as $id => $name) {
            $files[$id] = (new $fileClass())->setId($id)->setName($name)->setTenantId($id === 5 ? 2 : 1);
            $manager->persist($files[$id]);
        }
        $old = new DateTimeImmutable('2026-01-01');
        $fresh = new DateTimeImmutable('2026-01-03');
        $this->communication($manager, 1, $files[1], 'Email', $old);
        $this->communication($manager, 2, $files[1], 'Email', new DateTimeImmutable('2026-01-01 06:00:00'));
        $this->communication($manager, 3, $files[2], 'Email', $fresh);
        $this->communication($manager, 4, $files[2], 'Sms', $old);
        $this->communication($manager, 5, $files[3], 'Email', $fresh);
        $this->communication($manager, 6, $files[5], 'Email', $old);
        $this->communication($manager, 7, $files[6], 'Sms', $old);
        $this->communication($manager, 8, null, 'Email', $old);
        $this->communication($manager, 9, $files[7], 'Email', new DateTimeImmutable('2026-01-02 12:00:00'));
        $transferClass = $this->generated('entities\\Transfer');
        $manager->persist((new $transferClass())->setId(1)->setSourceFile($files[1])->setDestinationFile($files[2]));
        $manager->persist((new $transferClass())->setId(2)->setSourceFile($files[3])->setDestinationFile($files[1]));
        $manager->flush();
        $manager->clear();
        return $manager;
    }

    /** Schedule one independently chosen child row without flushing other fixture work.
     * @param EntityManagerInterface $manager Fixture-owned manager.
     * @param int $id Explicit child identifier.
     * @param EntityInterface|null $file Parent file, or an unassociated communication.
     * @param string $type Public mapped enum label.
     * @param DateTimeImmutable $created Complete immutable creation timestamp.
     * @return void
     * @throws \Exception If enum validation or persistence fails.
     */
    private function communication(EntityManagerInterface $manager, int $id, ?EntityInterface $file, string $type, DateTimeImmutable $created): void
    {
        $class = $this->generated('entities\\Communication');
        $manager->persist((new $class())->setId($id)->setFile($file)->setType($type)->setCreated($created));
    }

    /** Start a concrete file query using this fixture's explicitly owned manager.
     * @return Query<object> Concrete generated query with fixture application methods.
     * @throws \Exception If manager setup fails.
     */
    private function fileQuery(): Query
    {
        return $this->generated('query\\FileQuery')::create($this->project->getDefaultManager());
    }

    /** Compare independently expected result labels instead of generated DQL implementation details.
     * @param list<object> $models Fetched fixture files or nodes.
     * @return list<string> Names in result order.
     */
    private function names(array $models): array
    {
        $names = [];
        foreach ($models as $model) { $names[] = $model->getName(); }
        return $names;
    }

    /** Inspect framework state without adding diagnostic API to production query classes.
     * @param Query<object> $query Fixture query or child scope.
     * @return QueryBuilder Existing Doctrine builder, used only for targeted ownership assertions.
     */
    private function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }

    /** Read executed SELECT statements while ignoring connection and transaction log records.
     * @return list<string> Actual SELECT SQL in execution order.
     */
    private function selectSql(): array
    {
        $statements = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql']) && str_starts_with(strtoupper($record->context['sql']), 'SELECT ')) {
                $statements[] = $record->context['sql'];
            }
        }
        return $statements;
    }
}
