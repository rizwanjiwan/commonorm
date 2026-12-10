<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionUnionType;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Exercise typed repository lookups and actual SQL counts using independent standard XML models. */
class FindPkTest extends PackageTestCase
{
    /** SQL observation belongs only to this test's disposable connection. */
    protected TestHandler $queries;

    /** Cover accepted scalar inputs, including zero, numeric strings, and large signed BIGINT values.
     * @return iterable<string, array{string, int|string, string}> DBAL type, input key, and expected PHP type.
     */
    public static function identifierTypes(): iterable
    {
        yield 'integer' => ['integer', 17, 'int'];
        yield 'zero integer' => ['integer', 0, 'int'];
        yield 'smallint' => ['smallint', 17, 'int'];
        yield 'tinyint' => ['commonorm_tinyint', 17, 'int'];
        yield 'string' => ['string', 'owner-key', 'string'];
        yield 'numeric string with leading zeros' => ['string', '00017', 'string'];
        yield 'guid' => ['guid', '1d5e0fe0-88cf-4f59-9833-5affdfab2c18', 'string'];
        yield 'bigint integer' => ['bigint', 9223372036854775806, 'int|string'];
        yield 'bigint numeric string' => ['bigint', '9223372036854775806', 'int|string'];
    }

    /** Cold scalar and derived lookups load once; repeated and inherited lookups reuse the managed object.
     * @param string $type DBAL type of the root identifier, whose property is deliberately not named id.
     * @param int|string $id Complete scalar key, also used by both levels of derived identifiers.
     * @param string $phpType Expected public parameter declaration before PHP normalizes union order.
     * @return void
     * @throws \Exception If generation, schema creation, persistence, or lookup fails.
     */
    #[DataProvider('identifierTypes')]
    public function testScalarAndDerivedLookupsReuseManagedEntities(string $type, int|string $id, string $phpType): void
    {
        $manager = $this->buildFixture($type);
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $detailClass = $this->generated('entities\\Detail');
        $owner = (new $ownerClass())->setKey($id)->setLabel('Owner')->setTenantId(1)->setState('Active');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->flush();
        $manager->persist((new $detailClass())->setProfile($profile)->setLabel('Detail'));
        $manager->flush();

        foreach (['Owner', 'Profile', 'Detail'] as $name) {
            $manager->clear();
            $this->queries->clear();
            $class = $this->generated('entities\\'.$name);
            $repository = $class::getRepository($manager);
            $loaded = $repository->findPk($id);
            self::assertInstanceOf($class, $loaded);
            self::assertSame($name, $loaded->getLabel());
            $key = $name === 'Owner' ? $loaded->getKey() : ($name === 'Profile' ? $loaded->getOwnerId() : $loaded->getProfileId());
            self::assertSame((string) $id, (string) $key);
            self::assertSame(1, $this->selectCount(), 'A cold complete key requires one SELECT.');
            self::assertSame($loaded, $repository->findPk($id));
            self::assertSame($loaded, $repository->find($id));
            self::assertSame($repository, $class::getRepository($manager));
            self::assertSame(1, $this->selectCount(), 'Managed lookups and repository resolution require no additional SQL.');

            // Reflection checks the callable contract, rather than only matching generated source text.
            $method = new ReflectionMethod($repository, 'findPk');
            $parameter = $method->getParameters()[0];
            $parameterType = $parameter->getType();
            $members = $parameterType instanceof ReflectionUnionType ? $parameterType->getTypes() : [$parameterType];
            $actualTypes = [];
            foreach ($members as $member) { $actualTypes[] = $member->getName(); }
            $expectedTypes = explode('|', $phpType);
            sort($actualTypes);
            sort($expectedTypes);
            self::assertSame($expectedTypes, $actualTypes);
            self::assertFalse($parameter->allowsNull());
            self::assertSame($class, $method->getReturnType()->getName());
            self::assertTrue($method->getReturnType()->allowsNull());
        }
    }

    /** A missing scalar or derived row returns null, including an existing owner without a profile.
     * Repeated misses still query Doctrine; this API adds no separate cache for absent rows.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testMissingKeysReturnNullWithoutCachingAbsence(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Owner');
        $class::getRepository($manager)->save((new $class())->setKey(17)->setLabel('Owner')->setTenantId(1)->setState('Active'));
        foreach (['Owner' => 999, 'Profile' => 17, 'Detail' => 17] as $name => $id) {
            $manager->clear();
            $this->queries->clear();
            $class = $this->generated('entities\\'.$name);
            $repository = $class::getRepository($manager);
            self::assertNull($repository->findPk($id));
            self::assertSame(1, $this->selectCount());
            self::assertNull($repository->findPk($id));
            self::assertSame(2, $this->selectCount());
        }
    }

    /** Primary-key reuse must never replace database queries that include tenant or state restrictions.
     * @return void
     * @throws \Exception If fixture creation, persistence, or filtered execution fails.
     */
    public function testFilteredQueriesStillExecuteAndRespectAdditionalPredicates(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Owner');
        $repository = $class::getRepository($manager);
        $repository->save((new $class())->setKey(17)->setLabel('Owner')->setTenantId(1)->setState('Active'));
        $manager->clear();
        $this->queries->clear();
        $loaded = $repository->findPk(17);
        self::assertSame(1, $this->selectCount());
        self::assertNull($repository->query()->filterByKey(17)->filterByTenantId(2)->findOne());
        self::assertSame(2, $this->selectCount());
        self::assertNull($repository->query()->filterByKey(17)->filterByState('Inactive')->findOne());
        self::assertSame(3, $this->selectCount());
        $query = $repository->query()->filterByKey(17)->filterByTenantId(1)->filterByState('Active');
        self::assertSame($loaded, $query->findOne());
        self::assertSame($loaded, $query->findOne());
        self::assertSame(5, $this->selectCount(), 'Repeated filtered reads must still execute their SQL predicates.');
        self::assertSame($loaded, $repository->findPk(17));
        self::assertSame(5, $this->selectCount());
    }

    /** Lookups reuse pending managed state without flushing; clear() discards it while retaining the repository.
     * @return void
     * @throws \Exception If fixture creation, persistence, lookup, or database verification fails.
     */
    public function testUnflushedChangesAndAssignedInsertsFollowDoctrineFind(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('entities\\Owner');
        $repository = $class::getRepository($manager);
        $repository->save((new $class())->setKey(17)->setLabel('Stored')->setTenantId(1)->setState('Active'));
        $manager->clear();
        $loaded = $repository->findPk(17);
        $loaded->setLabel('Pending');
        $this->queries->clear();
        self::assertSame($loaded, $repository->findPk(17));
        self::assertSame('Pending', $repository->findPk(17)->getLabel());
        self::assertSame([], $this->queries->getRecords(), 'Managed lookups neither SELECT nor flush pending writes.');
        self::assertNull($repository->query()->filterByKey(17)->filterByLabel('Pending')->findOne());
        self::assertSame($loaded, $repository->query()->filterByKey(17)->filterByLabel('Stored')->findOne());
        self::assertSame('Pending', $loaded->getLabel(), 'A filtered read does not refresh an existing managed object.');
        self::assertSame(2, $this->selectCount());

        $pending = (new $class())->setKey(18)->setLabel('Not inserted')->setTenantId(1)->setState('Active');
        $this->queries->clear();
        $manager->persist($pending);
        self::assertSame($pending, $repository->findPk(18));
        self::assertSame([], $this->queries->getRecords(), 'An assigned-key managed insert is reusable before any INSERT.');
        $manager->clear();
        self::assertSame($repository, $class::getRepository($manager));
        self::assertNull($repository->findPk(18));
        $reloaded = $repository->findPk(17);
        self::assertNotSame($loaded, $reloaded);
        self::assertSame('Stored', $reloaded->getLabel());
        self::assertSame(2, $this->selectCount(), 'After clear(), lookups consult the database again.');
    }

    /** Each repository keeps its injected manager when static scope or the project's default changes.
     * @return void
     * @throws \Exception If fixture creation, persistence, manager replacement, or lookup fails.
     */
    public function testExplicitManagersAndReplacementKeepRepositoryOwnership(): void
    {
        $original = $this->buildFixture();
        $class = $this->generated('entities\\Owner');
        $firstRepository = $class::getRepository($original);
        $firstRepository->save((new $class())->setKey(17)->setLabel('Owner')->setTenantId(1)->setState('Active'));
        $original->clear();
        $replacement = $this->project->createManager($original->getConnection());
        Scope::reset();
        $secondRepository = $class::getRepository($replacement);
        self::assertNotSame($firstRepository, $secondRepository);
        $this->queries->clear();
        $first = $firstRepository->findPk(17);
        $second = $secondRepository->findPk(17);
        self::assertInstanceOf($class, $first);
        self::assertInstanceOf($class, $second);
        self::assertNotSame($first, $second);
        self::assertSame(2, $this->selectCount());
        self::assertFalse(Scope::isCurrent($original));
        self::assertFalse(Scope::isCurrent($replacement));

        $this->project->useManager($replacement);
        self::assertSame($replacement, $this->project->getDefaultManager());
        self::assertSame($secondRepository, $class::getRepository());
        self::assertSame($second, $class::getRepository()->findPk(17));
        self::assertSame($first, $firstRepository->findPk(17));
        self::assertSame(2, $this->selectCount());
        $original->clear();
        self::assertSame($firstRepository, $class::getRepository($original));
        self::assertNotSame($first, $firstRepository->findPk(17));
        self::assertSame($second, $secondRepository->findPk(17));
        self::assertSame(3, $this->selectCount(), 'Clearing one manager must leave the other manager\'s entity intact.');
    }

    /** Stale repository bases are detected without writes, rebuilt, and never replace concrete application files.
     * @return void
     * @throws \Exception If fixture generation, file access, or rebuilding fails.
     */
    public function testRegenerationRefreshesRepositoryBasesAndPreservesConcreteFiles(): void
    {
        $this->buildFixture();
        $concrete = [];
        foreach (['entities/Owner.php', 'query/OwnerQuery.php', 'repositories/OwnerRepository.php'] as $relative) {
            $path = $this->configuration->sourceDirectory.'/'.$relative;
            $concrete[$path] = file_get_contents($path)."\n// Application-owned behavior remains here.\n";
            file_put_contents($path, $concrete[$path]);
        }
        $base = $this->configuration->sourceDirectory.'/repositories/base/OwnerRepositoryBase.php';
        $expected = file_get_contents($base);
        $stale = str_replace('public function findPk(', 'public function previousLookup(', $expected);
        self::assertNotSame($expected, $stale);
        file_put_contents($base, $stale);
        $generator = new Generator($this->configuration);
        $this->queries->clear();
        self::assertSame([$base], $generator->build(true)->changedPaths);
        self::assertSame($stale, file_get_contents($base), 'Check mode must not write stale bases.');
        self::assertSame([$base], $generator->build()->changedPaths);
        self::assertSame($expected, file_get_contents($base));
        self::assertSame([], $generator->build(true)->changedPaths);
        foreach ($concrete as $path => $contents) { self::assertSame($contents, file_get_contents($path)); }
        self::assertSame([], $this->queries->getRecords(), 'Regeneration must not query the database.');
    }

    /** Composite scalar, mixed association, and generated identifiers must never expose a partial findPk().
     * @return void
     * @throws \Exception If fixture generation, mapping validation, or class loading fails.
     */
    public function testCompositeRepositoriesOmitFindPkAndRetainInheritedFind(): void
    {
        $this->buildFixture();
        $definitions = [
            'Pair' => '<id name="tenantId" column="tenant_id" type="integer"/><id name="key" column="record_key" type="string"/>',
            'OwnedPair' => '<id name="owner" association-key="true"/><id name="sequence" type="integer"/>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'">'
                .'<join-column name="owner_key" referenced-column-name="owner_key" nullable="false"/></many-to-one>',
            'GeneratedPair' => '<id name="id" type="integer"><options><option name="commonormGenerated">true</option></options></id>'
                .'<id name="tenantId" column="tenant_id" type="integer"/>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'lookup_'.strtolower($name), $content], $template);
            $path = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml';
            file_put_contents($path, $xml);
        }
        (new Generator($this->configuration))->build();
        foreach (array_keys($definitions) as $name) {
            $class = $this->generated('repositories\\'.$name.'Repository');
            self::assertFalse(method_exists($class, 'findPk'), $name.' requires every identifier component.');
            self::assertSame(\Doctrine\ORM\EntityRepository::class, (new ReflectionMethod($class, 'find'))->getDeclaringClass()->getName());
        }
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
    }

    /** PHP rejects null, compound keys, and incompatible scalar types before executing SQL.
     * @param string $type DBAL type determining the generated parameter declaration.
     * @param mixed $id Invalid input supplied directly from a strict PHP caller.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    #[DataProvider('invalidIdentifiers')]
    public function testInvalidIdentifierTypesFailBeforeSql(string $type, mixed $id): void
    {
        $manager = $this->buildFixture($type);
        $class = $this->generated('entities\\Owner');
        $repository = $class::getRepository($manager);
        $this->queries->clear();
        try {
            $repository->findPk($id);
            self::fail('The generated identifier type must reject this input.');
        } catch (\TypeError) {
            self::assertSame([], $this->queries->getRecords());
        }
    }

    /** Invalid inputs cover nullable, compound, and narrowing mistakes at the generated method boundary.
     * @return iterable<string, array{string, mixed}> DBAL type and deliberately incompatible input.
     */
    public static function invalidIdentifiers(): iterable
    {
        yield 'null integer' => ['integer', null];
        yield 'numeric string for integer' => ['integer', '17'];
        yield 'integer for string' => ['string', 17];
        yield 'array for integer' => ['integer', [17]];
        yield 'floating point bigint' => ['bigint', 17.5];
    }

    /** Generate independent scalar and two-level derived keys, then observe SQL at the DBAL boundary.
     * @param string $type Registered scalar DBAL identifier type.
     * @param bool $unsigned Whether the root BIGINT uses MySQL's unsigned range.
     * @return EntityManagerInterface Manager owning the fixture's initially empty schema.
     * @throws \Exception If XML validation, generation, connection setup, or schema creation fails.
     */
    protected function buildFixture(string $type = 'integer', bool $unsigned = false): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $options = $unsigned ? '<options><option name="unsigned">true</option></options>' : '';
        $definitions = [
            'Owner' => '<id name="key" column="owner_key" type="'.$type.'" length="80">'.$options.'</id>'
                .'<field name="label" type="string" length="80"/>'
                .'<field name="tenantId" column="tenant_id" type="integer"/><field name="state" type="string" length="20"/>',
            'Profile' => '<id name="owner" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'">'
                .'<join-column name="owner_key" referenced-column-name="owner_key" nullable="false"/></one-to-one>',
            'Detail' => '<id name="profile" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'">'
                .'<join-column name="profile_key" referenced-column-name="owner_key" nullable="false"/></one-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, 'lookup_'.strtolower($name), $content], $template);
            $path = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml';
            file_put_contents($path, $xml);
        }
        (new Generator($this->configuration))->build();
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('find-pk-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        return $this->createSchema();
    }

    /** Count real SELECT statements without depending on Doctrine's aliases or SQL formatting.
     * @return int Number of SELECT statements since the SQL records were last cleared.
     */
    protected function selectCount(): int
    {
        $count = 0;
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql']) && str_starts_with(strtoupper(ltrim($record->context['sql'])), 'SELECT')) { $count++; }
        }
        return $count;
    }
}
