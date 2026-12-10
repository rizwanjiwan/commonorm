<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use rizwanjiwan\commonorm\ChildLookup;
use rizwanjiwan\commonorm\EntityInterface;
use rizwanjiwan\commonorm\Generation\Generator;
use Tests\Support\ChildVisibilityFilter;

/** Exercise generated child batches against independent mappings and observed database traffic. */
class ChildLookupTest extends PackageTestCase
{
    /** Observe only this fixture's database statements. */
    protected TestHandler $queries;

    /** Supply complete owner keys with an existing empty owner and a nonexistent owner.
     * @return iterable<string, array{string, int|string, int|string, int|string, int|string}> Type, two populated keys, empty key, and missing key.
     */
    public static function identifierTypes(): iterable
    {
        yield 'integer' => ['integer', 17, 22, 9, 8];
        yield 'zero' => ['integer', 0, 22, 9, 8];
        yield 'smallint' => ['smallint', 17, 22, 9, 8];
        yield 'tinyint' => ['commonorm_tinyint', 17, 22, 9, 8];
        yield 'bigint' => ['bigint', 9223372036854775806, '9223372036854775805', '9223372036854775804', '9223372036854775803'];
        yield 'string' => ['string', 'owner-a', 'owner-b', 'owner-c', 'owner-d'];
        yield 'numeric strings' => ['string', '00017', '17', '0017', '017'];
        yield 'ascii' => ['ascii_string', 'owner-a', 'owner-b', 'owner-c', 'owner-d'];
        yield 'guid' => ['guid', 'db753aa0-93e6-48d8-9340-e003d612dd01', 'db753aa0-93e6-48d8-9340-e003d612dd02',
            'db753aa0-93e6-48d8-9340-e003d612dd03', 'db753aa0-93e6-48d8-9340-e003d612dd04'];
    }

    /** Every requested owner has a complete ordered list; repeated reads and parent-free grouping add no SQL.
     * @param string $type Root DBAL owner-key type.
     * @param int|string $first Owner with two children.
     * @param int|string $second Owner with one child.
     * @param int|string $empty Existing owner with no children.
     * @param int|string $missing Key absent from the owner table.
     * @return void
     * @throws \Exception If generation, persistence, or lookup fails.
     */
    #[DataProvider('identifierTypes')]
    public function testCompleteOrderedListsAndKnownEmptyOwners(string $type, int|string $first, int|string $second, int|string $empty, int|string $missing): void
    {
        $manager = $this->buildFixture($type);
        [$firstOwner, $secondOwner] = $this->saveOwners($manager, [$first, $second, $empty]);
        $class = $this->generated('entities\\Child');
        foreach ([30, 20] as $id) { $manager->persist((new $class())->setId($id)->setOwner($firstOwner)->setLabel('First')); }
        $manager->persist((new $class())->setId(10)->setOwner($secondOwner)->setLabel('Second'));
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds([$second, $empty, $first, $missing, $second]);
        self::assertInstanceOf(ChildLookup::class, $lookup);
        self::assertSame([$second, $empty, $first, $missing], $lookup->getRequestedIds());
        self::assertSame([$empty, $missing], $lookup->getEmptyIds());
        $expectedQueries = in_array($type, ['string', 'ascii_string', 'guid'], true) ? 2 : 1;
        self::assertCount($expectedQueries, $this->selectRecords());
        for ($read = 0; $read < 3; $read++) {
            self::assertSame([20, 30], $this->childIds($lookup->get($first)));
            self::assertSame([10], $this->childIds($lookup->get($second)));
            self::assertSame([], $lookup->get($empty));
            self::assertSame([], $lookup->get($missing));
        }
        $child = $lookup->get($first)[0];
        self::assertTrue($manager->getUnitOfWork()->isUninitializedObject($child->getOwner()), 'Grouping must not load each owner.');
        try {
            $lookup->get(is_string($missing) && $type !== 'bigint' ? 'never-requested' : 999);
            self::fail('Unrequested owners must not look empty.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('not requested', $exception->getMessage());
        }
        self::assertCount($expectedQueries, $this->selectRecords());
        $method = new ReflectionMethod($class::getRepository($manager), 'findByOwnerIds');
        self::assertSame(ChildLookup::class, $method->getReturnType()->getName());
        self::assertStringContainsString('\\'.$class.'>', $method->getDocComment());
    }

    /** Empty supported requests do not resolve a database connection, and all-missing requests remain explicit.
     * @return void
     * @throws \Exception If fixture creation or lookup fails.
     */
    public function testEmptyAndAllMissingRequests(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Child');
        $this->queries->clear();
        $empty = $class::getRepository($manager)->findByOwnerIds([]);
        self::assertSame([], $empty->getRequestedIds());
        self::assertSame([], $empty->getEmptyIds());
        self::assertSame([], $this->queries->getRecords());
        $cold = self::createMock(EntityManagerInterface::class);
        $cold->expects(self::never())->method('getConnection');
        $repositoryClass = $this->generated('repositories\\ChildRepository');
        $repository = new $repositoryClass($cold, $manager->getClassMetadata($class));
        self::assertSame([], $repository->findByOwnerIds([])->getRequestedIds());
        $lookup = $class::getRepository($manager)->findByOwnerIds([17, 18, 17]);
        self::assertSame([17, 18], $lookup->getEmptyIds());
        self::assertSame([], $lookup->get(17));
        self::assertSame([], $lookup->get(18));
        self::assertCount(1, $this->selectRecords());
    }

    /** BIGINT spellings deduplicate without losing the first request representation or truncating digits.
     * @return void
     * @throws \Exception If generation, persistence, or lookup fails.
     */
    public function testBigintNormalization(): void
    {
        $manager = $this->buildFixture('bigint');
        [$owner] = $this->saveOwners($manager, [17]);
        $class = $this->generated('entities\\Child');
        $manager->persist((new $class())->setId(1)->setOwner($owner)->setLabel('Child'));
        $manager->flush();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds(['+00017', 17, '17', '-0', 0, '-0009', -9]);
        self::assertSame(['+00017', '-0', '-0009'], $lookup->getRequestedIds());
        self::assertSame(['-0', '-0009'], $lookup->getEmptyIds());
        self::assertSame($lookup->get(17), $lookup->get('00017'));
        self::assertSame([], $lookup->get('+0'));
        self::assertSame([], $lookup->get(-9));
        self::assertCount(1, $this->selectRecords());
    }

    /** Check both sides of the documented expanded-parameter budget.
     * @return iterable<string, array{int}> Unique owner count.
     */
    public static function batchSizes(): iterable
    {
        yield 'one' => [1];
        yield 'below budget' => [899];
        yield 'at budget' => [900];
        yield 'over budget' => [901];
        yield 'three chunks' => [1801];
    }

    /** Owner deduplication precedes chunking; child counts never introduce per-owner SELECTs or truncation.
     * @param int $size Unique requested owners, in reverse order.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    #[DataProvider('batchSizes')]
    public function testQueryAndParameterBounds(int $size): void
    {
        $manager = $this->buildFixture();
        $storedIds = [];
        foreach ([1801, 901, 900, 1] as $id) { if ($id <= $size) { $storedIds[] = $id; } }
        $owners = $this->saveOwners($manager, $storedIds);
        $class = $this->generated('entities\\Child');
        $childId = 1;
        foreach ($owners as $owner) {
            for ($number = 0; $number < 2; $number++) {
                $manager->persist((new $class())->setId($childId++)->setOwner($owner)->setLabel('Child'));
            }
        }
        $manager->flush();
        $manager->clear();
        $ids = array_reverse(range(1, $size));
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds(array_merge($ids, $ids));
        self::assertSame($ids, $lookup->getRequestedIds());
        $emptyIds = [];
        foreach ($ids as $id) {
            if (in_array($id, $storedIds, true)) { self::assertCount(2, $lookup->get($id)); }
            else { $emptyIds[] = $id; self::assertSame([], $lookup->get($id)); }
        }
        self::assertSame($emptyIds, $lookup->getEmptyIds());
        self::assertCount((int) ceil($size / 900), $this->selectRecords());
        foreach ($this->selectRecords() as $record) {
            self::assertLessThanOrEqual(900, count($record->context['params']));
            self::assertLessThanOrEqual(900, substr_count($record->context['sql'], '?'));
        }
    }

    /** A single owner may have more children than the owner-key parameter budget.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testManyChildrenAreNotLimitedToTheOwnerChunkSize(): void
    {
        $manager = $this->buildFixture();
        [$owner] = $this->saveOwners($manager, [17]);
        $class = $this->generated('entities\\Child');
        for ($id = 925; $id > 0; $id--) { $manager->persist((new $class())->setId($id)->setOwner($owner)->setLabel('Child')); }
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds([17]);
        self::assertSame(range(1, 925), $this->childIds($lookup->get(17)));
        self::assertCount(1, $this->selectRecords());
    }

    /** Reject invalid input even when a bad member occurs beyond the first chunk.
     * @return iterable<string, array{string, array<mixed>}> Mapped type and invalid input.
     */
    public static function invalidInputs(): iterable
    {
        yield 'map' => ['integer', ['owner' => 17]];
        yield 'integer string' => ['integer', [17, '18']];
        yield 'null' => ['integer', [null]];
        yield 'boolean' => ['integer', [false]];
        yield 'nested' => ['integer', [[17]]];
        yield 'late invalid' => ['integer', array_merge(range(1, 901), ['invalid'])];
        yield 'string integer' => ['string', ['17', 18]];
        yield 'fraction' => ['bigint', ['17.5']];
        yield 'exponent' => ['bigint', ['1e3']];
        yield 'whitespace' => ['bigint', [' 17']];
        yield 'float' => ['bigint', [17.0]];
    }

    /** Invalid requests fail before any SQL and preserve the existing exception boundary.
     * @param string $type Owner-key DBAL type.
     * @param array<mixed> $ids Deliberately invalid list or map.
     * @return void
     * @throws \Exception If fixture creation fails.
     */
    #[DataProvider('invalidInputs')]
    public function testInvalidRequestsExecuteNoSql(string $type, array $ids): void
    {
        $manager = $this->buildFixture($type);
        $class = $this->generated('entities\\Child');
        $this->queries->clear();
        try {
            $class::getRepository($manager)->findByOwnerIds($ids);
            self::fail('Invalid owner keys must fail before querying.');
        } catch (InvalidArgumentException) { self::assertSame([], $this->queries->getRecords()); }
    }

    /** Two relationships to one target stay independent, including null relationships.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testMultipleRelationshipsToTheSameTarget(): void
    {
        $manager = $this->buildFixture();
        [$first, $second] = $this->saveOwners($manager, [17, 22]);
        $class = $this->generated('entities\\Child');
        $manager->persist((new $class())->setId(1)->setOwner($first)->setReviewer($second)->setLabel('First'));
        $manager->persist((new $class())->setId(2)->setOwner($second)->setReviewer($first)->setLabel('Second'));
        $manager->persist((new $class())->setId(3)->setReviewer($first)->setLabel('No owner'));
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $repository = $class::getRepository($manager);
        $owners = $repository->findByOwnerIds([17, 22]);
        $reviewers = $repository->findByReviewerIds([17, 22]);
        self::assertSame([1], $this->childIds($owners->get(17)));
        self::assertSame([2], $this->childIds($owners->get(22)));
        self::assertSame([2, 3], $this->childIds($reviewers->get(17)));
        self::assertSame([1], $this->childIds($reviewers->get(22)));
        self::assertSame($owners->get(17)[0], $reviewers->get(22)[0]);
        self::assertCount(2, $this->selectRecords());
    }

    /** Derived owner identifiers and every component of a composite child key preserve bounded grouping and order.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testDerivedOwnersAndCompositeChildren(): void
    {
        $manager = $this->buildFixture();
        [$owner] = $this->saveOwners($manager, [17, 22]);
        $profileClass = $this->generated('entities\\Profile');
        $profileChild = $this->generated('entities\\ProfileChild');
        $pairClass = $this->generated('entities\\PairChild');
        $profile = (new $profileClass())->setOwner($owner);
        $manager->persist($profile);
        $manager->flush();
        foreach ([9, 3] as $id) { $manager->persist((new $profileChild())->setId($id)->setProfile($profile)); }
        $manager->persist((new $pairClass())->setSection(2)->setPosition(1)->setOwner($owner));
        $manager->persist((new $pairClass())->setSection(1)->setPosition(2)->setOwner($owner));
        $manager->persist((new $pairClass())->setSection(1)->setPosition(1)->setOwner($owner));
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $profiles = $profileClass::getRepository($manager)->findByOwnerIds([22, 17]);
        $children = $profileChild::getRepository($manager)->findByProfileIds([22, 17]);
        $pairs = $pairClass::getRepository($manager)->findByOwnerIds([22, 17]);
        self::assertCount(1, $profiles->get(17));
        self::assertSame([], $profiles->get(22));
        self::assertSame([3, 9], $this->childIds($children->get(17)));
        self::assertSame([], $children->get(22));
        $positions = [];
        foreach ($pairs->get(17) as $pair) { $positions[] = [$pair->getSection(), $pair->getPosition()]; }
        self::assertSame([[1, 1], [1, 2], [2, 1]], $positions);
        self::assertSame([], $pairs->get(22));
        self::assertCount(3, $this->selectRecords());
    }

    /** Stored grouping stays fixed while managed objects and later batches reflect their normal lifecycle.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testManagedEditsSnapshotAndManagerReplacement(): void
    {
        $manager = $this->buildFixture();
        [$first, $second] = $this->saveOwners($manager, [17, 22]);
        $class = $this->generated('entities\\Child');
        $child = (new $class())->setId(1)->setOwner($first)->setLabel('Stored');
        $manager->persist($child);
        $manager->flush();
        $child->setOwner($second)->setLabel('Pending edit');
        $manager->persist((new $class())->setId(2)->setOwner($second)->setLabel('Pending insert'));
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds([17, 22]);
        self::assertSame([$child], $lookup->get(17));
        self::assertSame('Pending edit', $lookup->get(17)[0]->getLabel());
        self::assertSame([], $lookup->get(22));
        self::assertCount(1, $this->queries->getRecords(), 'Reads must not flush pending changes.');
        $copied = $lookup->get(17);
        $copied[] = $child;
        $requested = $lookup->getRequestedIds();
        $requested[] = 99;
        $empty = $lookup->getEmptyIds();
        $empty[] = 99;
        self::assertSame([$child], $lookup->get(17));
        self::assertSame([17, 22], $lookup->getRequestedIds());
        self::assertSame([22], $lookup->getEmptyIds());
        $manager->flush();
        $manager->clear();
        $replacement = $this->project->createManager($manager->getConnection());
        $fresh = $class::getRepository($replacement)->findByOwnerIds([17, 22]);
        self::assertSame([], $fresh->get(17));
        self::assertSame([1, 2], $this->childIds($fresh->get(22)));
        self::assertNotSame($child, $fresh->get(22)[0]);
        $this->queries->clear();
        self::assertSame([$child], $lookup->get(17));
        self::assertSame([], $lookup->get(22));
        self::assertSame([], $this->queries->getRecords());
    }

    /** Enabled Doctrine filters apply to the selection; independent generated queries do not scope repository batches.
     * @return void
     * @throws \Exception If fixture creation, persistence, filter configuration, or lookup fails.
     */
    public function testDoctrineFiltersDefineVisibleMembership(): void
    {
        $manager = $this->buildFixture();
        [$first, $second] = $this->saveOwners($manager, [17, 22]);
        $class = $this->generated('entities\\Child');
        $manager->persist((new $class())->setId(1)->setOwner($first)->setLabel('Visible'));
        $manager->persist((new $class())->setId(2)->setOwner($first)->setLabel('Hidden'));
        $manager->persist((new $class())->setId(3)->setOwner($second)->setLabel('Hidden'));
        $manager->flush();
        $manager->clear();
        $manager->getConfiguration()->addFilter('child_visibility', ChildVisibilityFilter::class);
        $manager->getFilters()->enable('child_visibility')->setParameter('hidden', 'Hidden');
        $repository = $class::getRepository($manager);
        $repository->query()->filterByLabel('Unrelated predicate');
        $this->queries->clear();
        $lookup = $repository->findByOwnerIds([17, 22]);
        self::assertSame([1], $this->childIds($lookup->get(17)));
        self::assertSame([], $lookup->get(22));
        self::assertSame([22], $lookup->getEmptyIds());
        self::assertCount(1, $this->selectRecords());
        $manager->getFilters()->disable('child_visibility');
        self::assertSame([1, 2], $this->childIds($repository->findByOwnerIds([17])->get(17)));
        self::assertSame([1], $this->childIds($lookup->get(17)));
    }

    /** Matched collation aliases cannot silently receive a false complete empty list.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testStringCollationAliases(): void
    {
        $manager = $this->buildFixture('string');
        [$owner] = $this->saveOwners($manager, ['owner-a']);
        $class = $this->generated('entities\\Child');
        $manager->persist((new $class())->setId(1)->setOwner($owner)->setLabel('Child'));
        $manager->flush();
        $manager->clear();
        $mysql = $manager->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        foreach ([['OWNER-A'], ['owner-a', 'OWNER-A']] as $ids) {
            $this->queries->clear();
            if ($mysql) {
                try {
                    $class::getRepository($manager)->findByOwnerIds($ids);
                    self::fail('Matched text aliases must be rejected.');
                } catch (InvalidArgumentException $exception) { self::assertStringContainsString('stored spelling', $exception->getMessage()); }
            } else {
                $lookup = $class::getRepository($manager)->findByOwnerIds($ids);
                self::assertSame([], $lookup->get($ids[count($ids) - 1]));
            }
        }
    }

    /** TEXT owner keys are supported where the platform permits them as referenced primary keys.
     * @return void
     * @throws \Exception If SQLite generation, persistence, or lookup fails.
     */
    public function testTextKeysOnSqlite(): void
    {
        if (($this->configuration->connection['driver'] ?? '') === 'pdo_mysql') {
            self::markTestSkipped('MySQL does not permit TEXT primary keys without an index prefix or referenced TEXT foreign keys.');
        }
        $manager = $this->buildFixture('text');
        [$owner] = $this->saveOwners($manager, ['00017', '17']);
        $class = $this->generated('entities\\Child');
        $manager->persist((new $class())->setId(1)->setOwner($owner)->setLabel('Child'));
        $manager->flush();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds(['17', '00017']);
        self::assertSame([], $lookup->get('17'));
        self::assertSame([1], $this->childIds($lookup->get('00017')));
        self::assertCount(2, $this->selectRecords());
    }

    /** Unsupported primitive owner types receive explicit generated failures, including for empty requests.
     * @return void
     * @throws \Exception If fixture generation fails.
     */
    public function testUnsupportedOwnerTypes(): void
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $definitions = [];
        foreach (['decimal', 'boolean', 'float', 'date_immutable'] as $number => $type) {
            $ownerName = 'Owner'.$number;
            $definitions[$ownerName] = '<id name="id" type="'.$type.'"/>';
            $definitions['Child'.$number] = '<id name="id" type="integer"/><many-to-one field="owner" target-entity="'
                .$this->generated('entities\\'.$ownerName).'"><join-column name="owner_id" referenced-column-name="id"/></many-to-one>';
        }
        $this->writeMappings($definitions);
        (new Generator($this->configuration))->build();
        $manager = $this->project->getDefaultManager();
        foreach ([0, 1, 2, 3] as $number) {
            $class = $this->generated('entities\\Child'.$number);
            foreach ([[], [1]] as $ids) {
                try {
                    $class::getRepository($manager)->findByOwnerIds($ids);
                    self::fail('Unsupported owner-key shapes must fail explicitly.');
                } catch (\LogicException $exception) { self::assertStringContainsString('findByOwnerIds()', $exception->getMessage()); }
            }
        }
    }

    /** A composite owner cannot be matched by one convenient component of its identifier.
     * @return void
     * @throws \Exception If fixture writes fail.
     */
    public function testCompositeOwnerRejectsPartialRelationship(): void
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $this->writeMappings([
            'Owner' => '<id name="tenant" type="integer"/><id name="id" type="integer"/>',
            'Child' => '<id name="id" type="integer"/><many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'">'
                .'<join-column name="owner_id" referenced-column-name="id"/></many-to-one>',
        ]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Associations must reference a single primary-key column');
        (new Generator($this->configuration))->build();
    }

    /** Explicit scalar accessor names also determine the generated child lookup name.
     * @return void
     * @throws \Exception If fixture generation, persistence, or lookup fails.
     */
    public function testConfiguredScalarAccessorNames(): void
    {
        $manager = $this->buildFixture();
        [$owner] = $this->saveOwners($manager, [17]);
        $this->writeMappings(['CustomChild' => '<id name="id" type="integer"/><many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'">'
            .'<join-column name="owner_key" referenced-column-name="owner_key"/></many-to-one>'
            .'<options><option name="commonormScalarNames"><option name="owner">contactId</option></option></options>']);
        (new Generator($this->configuration))->build();
        // A fresh manager loads the added mapping; only the fixture's new table is needed.
        $fresh = $this->project->createManager($manager->getConnection());
        $class = $this->generated('entities\\CustomChild');
        (new \Doctrine\ORM\Tools\SchemaTool($fresh))->createSchema([$fresh->getClassMetadata($class)]);
        $fresh->persist((new $class())->setId(1)->setOwner($fresh->getReference($owner::class, 17)));
        $fresh->flush();
        $this->queries->clear();
        $lookup = $class::getRepository($fresh)->findByContactIds([17, 22]);
        self::assertSame([1], $this->childIds($lookup->get(17)));
        self::assertSame([], $lookup->get(22));
        self::assertCount(1, $this->selectRecords());
    }

    /** Rebuild checks detect stale methods and preserve concrete application files.
     * @return void
     * @throws \Exception If fixture generation, checking, or rebuilding fails.
     */
    public function testRegenerationPreservesConcreteFiles(): void
    {
        $this->buildFixture();
        $base = $this->configuration->sourceDirectory.'/repositories/base/ChildRepositoryBase.php';
        $concrete = $this->configuration->sourceDirectory.'/repositories/ChildRepository.php';
        $original = file_get_contents($concrete)."\n// Preserve application behavior.\n";
        file_put_contents($concrete, $original);
        $expected = file_get_contents($base);
        $stale = str_replace('public function findByOwnerIds(', 'public function oldChildBatch(', $expected);
        file_put_contents($base, $stale);
        $generator = new Generator($this->configuration);
        $this->queries->clear();
        self::assertSame([$base], $generator->build(true)->changedPaths);
        self::assertSame($stale, file_get_contents($base));
        self::assertSame([$base], $generator->build()->changedPaths);
        self::assertSame($expected, file_get_contents($base));
        self::assertSame($original, file_get_contents($concrete));
        self::assertSame([], $generator->build(true)->changedPaths);
        self::assertSame([], $this->queries->getRecords());
    }

    /** The result boundary rejects malformed lists/maps rather than carrying invalid completed membership.
     * @return void
     * @throws \Exception If fixture generation fails.
     */
    public function testResultValidationAndStrictReadTypes(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Child');
        $model = new $class();
        foreach ([[serialize(18) => [$model]], [serialize(17) => ['invalid']], [serialize(17) => ['named' => $model]], [serialize(17) => $model]] as $map) {
            try { new ChildLookup('integer', [17], $map); self::fail('Invalid child membership must be rejected.'); }
            catch (InvalidArgumentException) { self::assertTrue(true); }
        }
        $lookup = new ChildLookup('integer', [17], [serialize(17) => [$model]]);
        $this->queries->clear();
        try { $lookup->get('17'); self::fail('String input must not alias an integer owner key.'); }
        catch (InvalidArgumentException) { self::assertSame([], $this->queries->getRecords()); }
        try { new ChildLookup('decimal', [], []); self::fail('Unsupported empty membership must be rejected.'); }
        catch (\LogicException) { self::assertSame([], $this->queries->getRecords()); }
    }

    /** Generate independent ordinary, derived-owner, composite-child, and same-target relationship mappings.
     * @param string $type Root owner's DBAL key type.
     * @param bool $unsigned Whether MySQL BIGINT keys use unsigned storage.
     * @return EntityManagerInterface Manager with a package-owned schema and SQL observer.
     * @throws \Exception If generation, connection setup, or schema creation fails.
     */
    protected function buildFixture(string $type = 'integer', bool $unsigned = false): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $options = $unsigned ? '<options><option name="unsigned">true</option></options>' : '';
        $owner = $this->generated('entities\\Owner');
        $this->writeMappings([
            'Owner' => '<id name="key" column="owner_key" type="'.$type.'" length="80">'.$options.'</id>'
                .'<field name="name" type="string" length="80" nullable="true"/>',
            'Child' => '<id name="id" type="integer"/><field name="label" type="string" length="80"/>'
                .'<many-to-one field="owner" target-entity="'.$owner.'"><join-column name="owner_key" referenced-column-name="owner_key"/></many-to-one>'
                .'<many-to-one field="reviewer" target-entity="'.$owner.'"><join-column name="reviewer_key" referenced-column-name="owner_key"/></many-to-one>',
            'Profile' => '<id name="owner" association-key="true"/><one-to-one field="owner" target-entity="'.$owner.'">'
                .'<join-column name="owner_key" referenced-column-name="owner_key" nullable="false"/></one-to-one>',
            'ProfileChild' => '<id name="id" type="integer"/><many-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'">'
                .'<join-column name="profile_key" referenced-column-name="owner_key"/></many-to-one>',
            'PairChild' => '<id name="section" type="integer"/><id name="position" type="integer"/><id name="owner" association-key="true"/>'
                .'<many-to-one field="owner" target-entity="'.$owner.'"><join-column name="owner_key" referenced-column-name="owner_key" nullable="false"/></many-to-one>',
        ]);
        (new Generator($this->configuration))->build();
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('child-lookup-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        return $this->createSchema();
    }

    /** Write standard XML fixtures whose behavior is specified independently from generated code.
     * @param array<string, string> $definitions Model short names mapped to XML members.
     * @return void
     * @throws \Exception If template reading or fixture writes fail.
     */
    protected function writeMappings(array $definitions): void
    {
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $members) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'children_'.strtolower($name), $members], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
    }

    /** Store explicit owner keys and return the managed objects in the supplied order.
     * @param EntityManagerInterface $manager Fixture manager.
     * @param list<int|string> $ids Complete owner keys.
     * @return list<EntityInterface> Generated owners in input order.
     * @throws \Exception If typed assignment or persistence fails.
     */
    protected function saveOwners(EntityManagerInterface $manager, array $ids): array
    {
        $class = $this->generated('entities\\Owner');
        $owners = [];
        foreach ($ids as $id) {
            $owner = (new $class())->setKey($id);
            $manager->persist($owner);
            $owners[] = $owner;
        }
        $manager->flush();
        return $owners;
    }

    /** Read generated child IDs without callbacks or relationship access.
     * @param list<EntityInterface> $children Ordinary generated Child or ProfileChild objects.
     * @return list<int> Complete child IDs in their existing order.
     */
    protected function childIds(array $children): array
    {
        $ids = [];
        foreach ($children as $child) { $ids[] = $child->getId(); }
        return $ids;
    }

    /** Observe real SELECT statements without asserting Doctrine's chosen SQL aliases.
     * @return list<LogRecord> SELECT observations since the handler was cleared.
     */
    protected function selectRecords(): array
    {
        $records = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql']) && str_starts_with(strtoupper(ltrim($record->context['sql'])), 'SELECT')) { $records[] = $record; }
        }
        return $records;
    }
}
