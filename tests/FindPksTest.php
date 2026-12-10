<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\PrimaryKeyLookup;
use rizwanjiwan\commonorm\Runtime\Scope;
use Tests\Support\BatchInsertObserver;

/** Verify batch membership, managed objects, and real SQL with independent package mappings. */
class FindPksTest extends PackageTestCase
{
    /** Observe only this fixture's database traffic. */
    protected TestHandler $queries;

    /** Supply independent present/missing keys, including strings whose leading zeros matter.
     * @return iterable<string, array{string, int|string, int|string, int|string}> Type, two present keys, and one absent key.
     */
    public static function identifierTypes(): iterable
    {
        yield 'integer' => ['integer', 17, 22, 9];
        yield 'zero integer' => ['integer', 0, 22, 9];
        yield 'smallint' => ['smallint', 17, 22, 9];
        yield 'tinyint' => ['commonorm_tinyint', 17, 22, 9];
        yield 'string' => ['string', 'account-a', 'account-b', 'account-c'];
        yield 'numeric strings' => ['string', '00017', '17', '0017'];
        yield 'guid' => ['guid', 'db753aa0-93e6-48d8-9340-e003d612dd01', 'db753aa0-93e6-48d8-9340-e003d612dd02', 'db753aa0-93e6-48d8-9340-e003d612dd03'];
        yield 'bigint' => ['bigint', 9223372036854775806, '9223372036854775805', '9223372036854775804'];
    }

    /** A batch distinguishes found, absent, and unrequested keys and never queries while reading its result.
     * @param string $type Root DBAL identifier type.
     * @param int|string $first First stored key.
     * @param int|string $second Second stored key.
     * @param int|string $missing Key deliberately absent from all three tables.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    #[DataProvider('identifierTypes')]
    public function testMixedResultsPreserveRequestOrderWithoutPerRowQueries(string $type, int|string $first, int|string $second, int|string $missing): void
    {
        $manager = $this->buildFixture($type);
        $this->saveRows($manager, [$first, $second]);
        foreach (['Account', 'AccountProfile', 'ProfileDetail'] as $name) {
            $manager->clear();
            $this->queries->clear();
            $class = $this->generated('entities\\'.$name);
            $repository = $class::getRepository($manager);
            $lookup = $repository->findPks([$second, $missing, $first, $second]);
            self::assertInstanceOf(PrimaryKeyLookup::class, $lookup);
            self::assertSame([$second, $missing, $first], $lookup->getRequestedIds());
            self::assertSame([$missing], $lookup->getMissingIds());
            self::assertSame([$lookup->get($second), $lookup->get($first)], $lookup->getResults());
            self::assertInstanceOf($class, $lookup->get($first));
            self::assertSame($name, $lookup->get($first)->getLabel());
            self::assertNull($lookup->get($missing));
            self::assertSame($lookup->get($first), $repository->findPk($first));
            $expectedQueries = in_array($type, ['string', 'guid'], true) ? 2 : 1;
            self::assertCount($expectedQueries, $this->selectRecords(), 'Derived-key correlation must not load parent objects one at a time.');
            for ($read = 0; $read < 3; $read++) {
                self::assertNull($lookup->get($missing));
                self::assertSame($lookup->get($second), $lookup->getResults()[0]);
                self::assertSame([$missing], $lookup->getMissingIds());
            }
            try {
                $lookup->get($type === 'string' || $type === 'guid' ? 'never-requested' : 999);
                self::fail('An unrequested key must not look like a known missing row.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('not requested', $exception->getMessage());
            }
            self::assertCount($expectedQueries, $this->selectRecords());
            $method = new ReflectionMethod($repository, 'findPks');
            self::assertSame(PrimaryKeyLookup::class, $method->getReturnType()->getName());
            self::assertStringContainsString('\\'.$class.'>', $method->getDocComment());
        }
    }

    /** Empty requests produce a completed empty result without database traffic.
     * @return void
     * @throws \Exception If the fixture cannot be created.
     */
    public function testEmptyInputExecutesNoSql(): void
    {
        $manager = $this->buildFixture();
        $this->queries->clear();
        foreach (['Account', 'AccountProfile', 'ProfileDetail'] as $name) {
            $class = $this->generated('entities\\'.$name);
            $lookup = $class::getRepository($manager)->findPks([]);
            self::assertSame([], $lookup->getRequestedIds());
            self::assertSame([], $lookup->getResults());
            self::assertSame([], $lookup->getMissingIds());
        }
        self::assertSame([], $this->queries->getRecords());
        // An empty batch must also work when touching the connection would fail.
        $coldManager = self::createMock(EntityManagerInterface::class);
        $coldManager->expects(self::never())->method('getConnection');
        $repositoryClass = $this->generated('repositories\\AccountRepository');
        $repository = new $repositoryClass($coldManager, $manager->getClassMetadata($this->generated('entities\\Account')));
        self::assertSame([], $repository->findPks([])->getResults());
    }

    /** Decimal BIGINT spellings share identity without losing the first requested representation.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testBigintNormalizationDoesNotUsePhpArrayKeyCoercion(): void
    {
        $manager = $this->buildFixture('bigint');
        $this->saveRows($manager, [17, 0, -9], false);
        $class = $this->generated('entities\\Account');
        $manager->clear();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findPks(['+00017', 17, '17', '-0', 0, '-0009', -9, '00018', 18]);
        self::assertSame(['+00017', '-0', '-0009', '00018'], $lookup->getRequestedIds());
        self::assertSame(['00018'], $lookup->getMissingIds());
        self::assertSame($lookup->get(17), $lookup->get('00017'));
        self::assertSame($lookup->get(0), $lookup->get('+0'));
        self::assertSame($lookup->get(-9), $lookup->get('-9'));
        self::assertNull($lookup->get(18));
        self::assertCount(3, $lookup->getResults());
        self::assertCount(1, $this->selectRecords());
    }

    /** Exercise both sides of each fixed query-size boundary.
     * @return iterable<string, array{int}> Number of unique requested keys.
     */
    public static function batchSizes(): iterable
    {
        yield 'one' => [1];
        yield 'below budget' => [899];
        yield 'at budget' => [900];
        yield 'over budget' => [901];
        yield 'three chunks' => [1801];
    }

    /** Deduplication happens before chunking, and every SELECT stays inside the documented parameter budget.
     * @param int $size Number of unique requested identifiers.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    #[DataProvider('batchSizes')]
    public function testLargeBatchesBoundParametersAndRetainOrder(int $size): void
    {
        $manager = $this->buildFixture();
        $storedIds = [];
        foreach ([1801, 901, 900, 1] as $id) {
            if ($id <= $size) { $storedIds[] = $id; }
        }
        $this->saveRows($manager, $storedIds, false);
        $class = $this->generated('entities\\Account');
        $ids = array_reverse(range(1, $size));
        $manager->clear();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findPks(array_merge($ids, $ids));
        self::assertSame($ids, $lookup->getRequestedIds());
        $expectedMissing = [];
        foreach ($ids as $id) {
            if (!in_array($id, $storedIds, true)) { $expectedMissing[] = $id; }
        }
        self::assertSame($expectedMissing, $lookup->getMissingIds());
        $foundIds = [];
        foreach ($lookup->getResults() as $model) { $foundIds[] = $model->getKey(); }
        self::assertSame($storedIds, $foundIds, 'Found order must span chunks and follow the request, rather than SQL row order.');
        self::assertCount((int) ceil($size / 900), $this->selectRecords());
        foreach ($this->selectRecords() as $record) {
            self::assertLessThanOrEqual(900, count($record->context['params']));
            self::assertLessThanOrEqual(900, substr_count($record->context['sql'], '?'));
        }
    }

    /** Invalid members include a late error beyond the first chunk and nondecimal BIGINT text.
     * @return iterable<string, array{string, array<mixed>}> DBAL type and invalid request.
     */
    public static function invalidInputs(): iterable
    {
        yield 'associative array' => ['integer', ['id' => 17]];
        yield 'integer numeric string' => ['integer', [17, '18']];
        yield 'null member' => ['integer', [17, null]];
        yield 'boolean member' => ['integer', [false]];
        yield 'nested member' => ['integer', [[17]]];
        yield 'late invalid member' => ['integer', array_merge(range(1, 901), ['invalid'])];
        yield 'string integer' => ['string', ['17', 18]];
        yield 'bigint fraction' => ['bigint', ['17.5']];
        yield 'bigint exponent' => ['bigint', ['1e3']];
        yield 'bigint whitespace' => ['bigint', [' 17']];
        yield 'bigint float' => ['bigint', [17.0]];
        yield 'bigint empty string' => ['bigint', ['']];
    }

    /** Reject the complete invalid input before the first SQL statement, including late invalid elements.
     * @param string $type DBAL identifier type.
     * @param array<mixed> $ids Deliberately invalid batch.
     * @return void
     * @throws \Exception If fixture creation fails.
     */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputsExecuteNoSql(string $type, array $ids): void
    {
        $manager = $this->buildFixture($type);
        $class = $this->generated('entities\\Account');
        $this->queries->clear();
        try {
            $class::getRepository($manager)->findPks($ids);
            self::fail('Invalid batch input must be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->queries->getRecords());
        }
    }

    /** Found membership reuses managed edits, while unflushed inserts remain absent from database results.
     * The old result remains readable after clear/replacement but does not become a new manager's cache.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testManagedStateAndManagerBoundaries(): void
    {
        $manager = $this->buildFixture();
        $this->saveRows($manager, [17], false);
        $class = $this->generated('entities\\Account');
        $repository = $class::getRepository($manager);
        $stored = $repository->findPk(17)->setLabel('Pending edit');
        $pending = (new $class())->setKey(18)->setLabel('Not inserted');
        $manager->persist($pending);
        $this->queries->clear();
        $lookup = $repository->findPks([17, 18]);
        self::assertSame($stored, $lookup->get(17));
        self::assertSame('Pending edit', $lookup->get(17)->getLabel());
        self::assertNull($lookup->get(18));
        self::assertCount(1, $this->queries->getRecords(), 'Batch reads must not flush pending inserts or edits.');
        $stored->setLabel('Later edit');
        self::assertSame('Later edit', $lookup->get(17)->getLabel());
        $manager->clear();
        $fresh = $repository->findPks([17, 18]);
        self::assertNotSame($stored, $fresh->get(17));
        self::assertSame('Account', $fresh->get(17)->getLabel());
        self::assertSame($stored, $lookup->get(17), 'Result membership retains its original object reference.');
        $replacement = $this->project->createManager($manager->getConnection());
        Scope::reset();
        $replacementLookup = $class::getRepository($replacement)->findPks([17, 18]);
        self::assertNotSame($fresh->get(17), $replacementLookup->get(17));
        self::assertNull($replacementLookup->get(18));
        self::assertCount(3, $this->selectRecords());
    }

    /** A later committed insert changes a new lookup, while repeated reads retain the old known absence.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testKnownAbsenceIsAnExplicitResultSnapshot(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Account');
        $repository = $class::getRepository($manager);
        $lookup = $repository->findPks([17]);
        self::assertNull($lookup->get(17));
        $repository->save((new $class())->setKey(17)->setLabel('Inserted later'));
        $this->queries->clear();
        self::assertNull($lookup->get(17));
        self::assertSame([17], $lookup->getMissingIds());
        self::assertSame([], $this->queries->getRecords());
        $fresh = $repository->findPks([17]);
        self::assertSame('Inserted later', $fresh->get(17)->getLabel());
        self::assertSame([], $fresh->getMissingIds());
        self::assertCount(1, $this->selectRecords(), 'Even a managed hit may be requeried by a fresh batch.');
    }

    /** A row inserted during hydration is later data, not proof of a collation alias in the original selection.
     * @return void
     * @throws \Exception If fixture creation, lifecycle insertion, or lookup fails.
     */
    public function testInsertBetweenSelectionAndCollationCheckKeepsOriginalMembership(): void
    {
        $manager = $this->buildFixture('string');
        $this->saveRows($manager, ['account-old'], false);
        $class = $this->generated('entities\\Account');
        $manager->clear();
        $manager->getEventManager()->addEventListener([Events::postLoad], new BatchInsertObserver($class, 'account-new'));
        $this->queries->clear();
        $repository = $class::getRepository($manager);
        $lookup = $repository->findPks(['account-old', 'account-new']);
        self::assertSame(['account-new'], $lookup->getMissingIds());
        self::assertNull($lookup->get('account-new'));
        self::assertCount(2, $this->selectRecords());
        self::assertSame('Concurrent insert', $repository->findPks(['account-new'])->get('account-new')->getLabel());
        self::assertNull($lookup->get('account-new'));
    }

    /** Getter arrays cannot mutate membership, and get() enforces the original mapped key type.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testResultMembershipIsImmutable(): void
    {
        $manager = $this->buildFixture();
        $this->saveRows($manager, [17], false);
        $class = $this->generated('entities\\Account');
        $lookup = $class::getRepository($manager)->findPks([17, 18]);
        $this->queries->clear();
        $requested = $lookup->getRequestedIds();
        $missing = $lookup->getMissingIds();
        $models = $lookup->getResults();
        $requested[] = 19;
        $missing[0] = 17;
        $models = [];
        self::assertSame([17, 18], $lookup->getRequestedIds());
        self::assertSame([18], $lookup->getMissingIds());
        self::assertCount(1, $lookup->getResults());
        try {
            $lookup->get('17');
            self::fail('A string must not silently alias an INT identifier.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->queries->getRecords());
        }
        self::assertSame($lookup->getResults()[0], $lookup->get(17));
    }

    /** A fresh job must execute a new batch and observe new rows without inheriting prior absence.
     * @return void
     * @throws \Exception If fixture creation, job replacement, or persistence fails.
     */
    public function testJobReplacementDoesNotRetainKnownAbsence(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Account');
        $old = $class::getRepository($manager)->findPks([17]);
        $nextManager = $this->project->beginJob();
        self::assertFalse($manager->isOpen());
        $class::getRepository($nextManager)->save((new $class())->setKey(17)->setLabel('New job'));
        $this->queries->clear();
        $next = $class::getRepository()->findPks([17]);
        self::assertSame('New job', $next->get(17)->getLabel());
        self::assertNull($old->get(17), 'Retaining an old result explicitly preserves its old membership.');
        self::assertCount(1, $this->selectRecords());
    }

    /** Keys resembling SQL remain bound data and cannot broaden a lookup.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testStringKeysAreBoundWithoutLosingBytes(): void
    {
        $manager = $this->buildFixture('string');
        $key = "x') OR 1=1 --";
        $this->saveRows($manager, [$key, 'unrequested'], false);
        $class = $this->generated('entities\\Account');
        $manager->clear();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findPks([$key]);
        self::assertSame([$key], $lookup->getRequestedIds());
        self::assertCount(1, $lookup->getResults());
        self::assertSame($key, $lookup->get($key)->getKey());
        self::assertCount(1, $this->selectRecords());
        self::assertStringNotContainsString($key, $this->selectRecords()[0]->context['sql']);
    }

    /** Database collation aliases cannot become false known misses, even alongside the canonical spelling.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testCollationAliasesHaveExplicitBehavior(): void
    {
        $manager = $this->buildFixture('string');
        $this->saveRows($manager, ['account-a'], false);
        $class = $this->generated('entities\\Account');
        $manager->clear();
        foreach ([['ACCOUNT-A'], ['account-a', 'ACCOUNT-A']] as $ids) {
            $this->queries->clear();
            if ($manager->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                try {
                    $class::getRepository($manager)->findPks($ids);
                    self::fail('The fixture MySQL collation matches this noncanonical spelling.');
                } catch (\InvalidArgumentException $exception) {
                    self::assertStringContainsString('stored spelling', $exception->getMessage());
                }
            } else {
                $lookup = $class::getRepository($manager)->findPks($ids);
                self::assertSame(['ACCOUNT-A'], $lookup->getMissingIds(), 'The fixture SQLite column uses exact string comparison.');
            }
            self::assertLessThanOrEqual(2, count($this->selectRecords()));
        }
    }

    /** Unsupported keys retain their existing APIs and reject batches before SQL or partial-key matching.
     * @return void
     * @throws \Exception If generation or repository creation fails.
     */
    public function testCompositeAndOtherUnsupportedKeysRejectBatches(): void
    {
        $manager = $this->buildFixture();
        $definitions = [
            'Pair' => '<id name="tenantId" type="integer"/><id name="key" type="string"/>',
            'OwnedPair' => '<id name="account" association-key="true"/><id name="sequence" type="integer"/>'
                .'<many-to-one field="account" target-entity="'.$this->generated('entities\\Account').'">'
                .'<join-column name="account_key" referenced-column-name="account_key" nullable="false"/></many-to-one>',
            'GeneratedPair' => '<id name="key" type="integer"><options><option name="commonormGenerated">true</option></options></id><id name="tenantId" type="integer"/>',
            'DecimalKey' => '<id name="key" type="decimal"/>',
            'DateKey' => '<id name="key" type="date_immutable"/>',
            'BooleanKey' => '<id name="key" type="boolean"/>',
            'FloatKey' => '<id name="key" type="float"/>',
        ];
        $this->writeMappings($definitions);
        (new Generator($this->configuration))->build();
        $this->queries->clear();
        foreach (array_keys($definitions) as $name) {
            $class = $this->generated('entities\\'.$name);
            foreach ([[], [17]] as $ids) {
                try {
                    $class::getRepository($manager)->findPks($ids);
                    self::fail('Unsupported batch keys must be rejected clearly.');
                } catch (\LogicException $exception) {
                    self::assertStringContainsString('findPks()', $exception->getMessage());
                }
            }
        }
        self::assertSame([], $this->queries->getRecords());
    }

    /** Refresh stale repository bases without writing in check mode or replacing handwritten concrete files.
     * @return void
     * @throws \Exception If fixture generation, file access, or rebuilding fails.
     */
    public function testRegenerationPreservesConcreteFiles(): void
    {
        $this->buildFixture();
        $base = $this->configuration->sourceDirectory.'/repositories/base/AccountRepositoryBase.php';
        $concrete = $this->configuration->sourceDirectory.'/repositories/AccountRepository.php';
        $originalConcrete = file_get_contents($concrete)."\n// Keep application behavior.\n";
        file_put_contents($concrete, $originalConcrete);
        $expected = file_get_contents($base);
        $stale = str_replace('public function findPks(', 'public function previousBatchLookup(', $expected);
        self::assertNotSame($expected, $stale);
        file_put_contents($base, $stale);
        $generator = new Generator($this->configuration);
        $this->queries->clear();
        self::assertSame([$base], $generator->build(true)->changedPaths);
        self::assertSame($stale, file_get_contents($base));
        self::assertSame([$base], $generator->build()->changedPaths);
        self::assertSame($expected, file_get_contents($base));
        self::assertSame($originalConcrete, file_get_contents($concrete));
        self::assertSame([], $generator->build(true)->changedPaths);
        self::assertSame([], $this->queries->getRecords());
    }

    /** Generate independent assigned, one-level derived, and two-level derived identifier mappings.
     * @param string $type Root scalar identifier's DBAL type.
     * @param bool $unsigned Whether to use MySQL's unsigned BIGINT storage.
     * @return EntityManagerInterface Manager with an empty, fixture-owned schema.
     * @throws \Exception If mapping generation, connection creation, or schema creation fails.
     */
    protected function buildFixture(string $type = 'integer', bool $unsigned = false): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $options = $unsigned ? '<options><option name="unsigned">true</option></options>' : '';
        $this->writeMappings([
            'Account' => '<id name="key" column="account_key" type="'.$type.'" length="80">'.$options.'</id><field name="label" type="string" length="80"/>',
            'AccountProfile' => '<id name="account" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="account" target-entity="'.$this->generated('entities\\Account').'">'
                .'<join-column name="account_key" referenced-column-name="account_key" nullable="false"/></one-to-one>',
            'ProfileDetail' => '<id name="profile" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="profile" target-entity="'.$this->generated('entities\\AccountProfile').'">'
                .'<join-column name="profile_key" referenced-column-name="account_key" nullable="false"/></one-to-one>',
        ]);
        (new Generator($this->configuration))->build();
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('find-pks-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        return $this->createSchema();
    }

    /** Write standard XML definitions without deriving the fixture's expectations from generated output.
     * @param array<string, string> $definitions Model names mapped to their XML members.
     * @return void
     * @throws \Exception If template reading or mapping writes fail.
     */
    private function writeMappings(array $definitions): void
    {
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'batch_'.strtolower($name), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
    }

    /** Persist independently specified keys, optionally including rows at both levels of derived identity.
     * @param EntityManagerInterface $manager Fixture manager.
     * @param list<int|string> $ids Complete root identifiers to store.
     * @param bool $derived Whether both associated tables should contain matching rows.
     * @return void
     * @throws \Exception If typed assignment or persistence fails.
     */
    protected function saveRows(EntityManagerInterface $manager, array $ids, bool $derived = true): void
    {
        $accountClass = $this->generated('entities\\Account');
        $profileClass = $this->generated('entities\\AccountProfile');
        $detailClass = $this->generated('entities\\ProfileDetail');
        $profiles = [];
        foreach ($ids as $id) {
            $account = (new $accountClass())->setKey($id)->setLabel('Account');
            $manager->persist($account);
            if ($derived) {
                $profile = (new $profileClass())->setAccount($account)->setLabel('AccountProfile');
                $manager->persist($profile);
                $profiles[] = $profile;
            }
        }
        $manager->flush();
        foreach ($profiles as $profile) {
            $manager->persist((new $detailClass())->setProfile($profile)->setLabel('ProfileDetail'));
        }
        if ($derived) { $manager->flush(); }
    }

    /** Read actual SELECT observations without coupling assertions to generated SQL aliases.
     * @return list<LogRecord> SELECT records since the logger was last cleared.
     */
    protected function selectRecords(): array
    {
        $records = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql']) && str_starts_with(strtoupper(ltrim($record->context['sql'])), 'SELECT')) {
                $records[] = $record;
            }
        }
        return $records;
    }
}
