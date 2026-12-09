<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\EntityInterface;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Exercises generated methods against real SQLite rows rather than comparing generated source strings. */
class RuntimeQueryTest extends PackageTestCase
{
    /** @var list<EntityInterface> Independent user rows owned by this test. */
    private array $users = [];

    /** Build native schema and representative rows before each independent behavior test.
     * @return void
     * @throws \Exception If generation, schema setup, or persistence fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReference();
        $namespace = $this->configuration->namespace;
        $queryPath = $this->configuration->sourceDirectory.'/query/UserQuery.php';
        file_put_contents($queryPath, str_replace("\n}\n", <<<'PHP'

    /** Compose and replace a named OR search through generated methods.
     * @param string $search Literal test substring; empty clears this group.
     * @return static This query.
     * @throws \Exception If a generated filter rejects the comparison.
     */
    public function filterBySearch(string $search): static
    {
        $this->beginOrGroup('search');
        if ($search !== '') {
            $this->filterByName('%'.$search.'%', \NAMESPACE\Comparison::LIKE)
                ->filterByEmail('%'.$search.'%', \NAMESPACE\Comparison::LIKE);
        }
        $this->endOrGroup();
        return $this;
    }
}

PHP, file_get_contents($queryPath)));
        file_put_contents($queryPath, str_replace('NAMESPACE', $namespace, file_get_contents($queryPath)));
        $manager = $this->createSchema();
        $class = $this->generated('entities\\User');
        foreach (['Ada', 'Bob', 'Cara'] as $position => $name) {
            $user = (new $class())->setName($name)->setFirstName($name)->setLastName('Example')
                ->setEmail(strtolower($name).'@example.test')->setPhone($position === 1 ? '123' : null)
                ->setIsDeleted($position === 1 ? $class::IS_DELETED_TRUE : $class::IS_DELETED_FALSE)
                ->setCreated(new DateTimeImmutable('2026-01-0'.($position + 1).' 12:34:56.123456'))
                ->setUpdated(new DateTimeImmutable('2026-01-01 00:00:00'));
            $class::getRepository($manager)->save($user);
            $this->users[] = $user;
        }
        $manager->clear();
    }

    /** Keep operator expectations independent from generated expression code.
     * @return iterable<string, array{string, mixed, list<string>}> Comparison cases.
     */
    public static function comparisons(): iterable
    {
        yield 'equal' => ['=', 'Bob', ['Bob']];
        yield 'not equal' => ['<>', 'Bob', ['Ada', 'Cara']];
        yield 'greater' => ['>', 'Bob', ['Cara']];
        yield 'greater equal' => ['>=', 'Bob', ['Bob', 'Cara']];
        yield 'less' => ['<', 'Bob', ['Ada']];
        yield 'less equal' => ['<=', 'Bob', ['Ada', 'Bob']];
        yield 'like' => ['LIKE', '%a%', ['Ada', 'Cara']];
        yield 'not like' => ['NOT LIKE', '%a%', ['Bob']];
        yield 'in' => ['IN', ['Ada', 'Cara'], ['Ada', 'Cara']];
        yield 'not in' => ['NOT IN', ['Ada', 'Cara'], ['Bob']];
        yield 'empty in' => ['IN', [], []];
        yield 'empty not in' => ['NOT IN', [], ['Ada', 'Bob', 'Cara']];
    }

    /** Verify each public comparison against expected real rows.
     * @param string $operator Backed operator value supplied by PHPUnit.
     * @param mixed $value Scalar or list fixture.
     * @param list<string> $expected Independently expected names.
     * @return void
     * @throws \Exception If query execution fails.
     */
    #[DataProvider('comparisons')]
    public function testBoundComparisons(string $operator, mixed $value, array $expected): void
    {
        $query = $this->generated('query\\UserQuery');
        $comparison = $this->generated('Comparison');
        $results = $query::create()->filterByName($value, $comparison::from($operator))->orderById()->find();
        $names = [];
        foreach ($results as $user) { $names[] = $user->getName(); }
        self::assertSame($expected, $names);
    }

    /** Preserve zero-based enum storage, immutable timestamp precision, and named null filters.
     * @return void
     * @throws \Exception If execution fails.
     */
    public function testEnumsDatesAndNullChecks(): void
    {
        $query = $this->generated('query\\UserQuery');
        $comparison = $this->generated('Comparison');
        $class = $this->generated('entities\\User');
        self::assertSame(2, $query::create()->filterByPhone(null, $comparison::ISNULL)->count());
        self::assertSame(1, $query::create()->filterByPhone(null, $comparison::ISNOTNULL)->count());
        self::assertSame(1, $query::create()->filterByIsDeleted($class::IS_DELETED_TRUE)->count());
        $user = $query::create()->filterByCreated(new DateTimeImmutable('2026-01-02 12:34:56.123456'))->requireOne();
        self::assertSame('Bob', $user->getName());
        self::assertInstanceOf(DateTimeImmutable::class, $user->getCreated());
        self::assertSame('123456', $user->getCreated()->format('u'));
        self::assertSame([0, 1, 0], Scope::manager()->getConnection()->fetchFirstColumn('SELECT is_deleted FROM users ORDER BY id'));
    }

    /** Integer arrays bind once while enum and date arrays retain their per-value conversion.
     * @return void
     * @throws \Exception If generated list binding or native SQLite execution fails.
     */
    public function testIntegerArraysAndConvertedMembershipLists(): void
    {
        $queryClass = $this->generated('query\\UserQuery');
        $comparison = $this->generated('Comparison');
        $class = $this->generated('entities\\User');
        $query = $queryClass::create()->filterById(range(1, 20000), $comparison::IN);
        $builder = (new \ReflectionProperty(\rizwanjiwan\commonorm\Query\Query::class, 'query'))->getValue($query);
        self::assertCount(1, $builder->getParameters());
        self::assertSame(\Doctrine\DBAL\ArrayParameterType::INTEGER, $builder->getParameters()->first()->getType());
        self::assertSame(3, $query->count());
        self::assertSame(2, $queryClass::create()->filterByIsDeleted([$class::IS_DELETED_FALSE], $comparison::IN)->count());
        self::assertSame(1, $queryClass::create()->filterByIsDeleted([$class::IS_DELETED_FALSE], $comparison::NOT_IN)->count());
        $dates = [new DateTimeImmutable('2026-01-01 12:34:56.123456'), new DateTimeImmutable('2026-01-03 12:34:56.123456')];
        $dated = $queryClass::create()->filterByCreated($dates, $comparison::IN)->orderById();
        $builder = (new \ReflectionProperty(\rizwanjiwan\commonorm\Query\Query::class, 'query'))->getValue($dated);
        self::assertCount(2, $builder->getParameters());
        self::assertSame(2, $dated->count());
        self::assertSame('Bob', $queryClass::create()->filterByCreated($dates, $comparison::NOT_IN)->requireOne()->getName());
    }

    /** Keep replacement groups, clones, and existing AND filters independent.
     * @return void
     * @throws \Exception If search composition fails.
     */
    public function testSearchGroupReplacementAndCloning(): void
    {
        $query = $this->generated('query\\UserQuery');
        $class = $this->generated('entities\\User');
        $search = $query::create()->filterByIsDeleted($class::IS_DELETED_FALSE)->filterBySearch('a');
        self::assertSame(2, $search->count());
        $copy = clone $search;
        $copy->filterBySearch('Bob');
        self::assertSame(0, $copy->count());
        self::assertSame(2, $search->count());
        $copy->filterBySearch('');
        self::assertSame(2, $copy->count());
    }

    /** Pagination and findOne must not leave a hidden limit on exports or count queries.
     * @return void
     * @throws \Exception If query execution fails.
     */
    public function testPaginationDoesNotMutateSourceQuery(): void
    {
        $queryClass = $this->generated('query\\UserQuery');
        $query = $queryClass::create()->orderById();
        self::assertSame('Ada', $query->findOne()->getName());
        self::assertCount(3, $query->find());
        $page = $query->paginate(2, 2);
        self::assertSame(3, $page->getTotal());
        self::assertSame(2, $page->getLastPage());
        self::assertSame('Cara', $page->getResults()[0]->getName());
        self::assertCount(3, $query->find());
        self::assertSame(3, $query->limit(1)->count());
    }

    /** Typed list filters must reject values that bypass PHP's scalar parameter check through an array.
     * @return void
     */
    public function testWrongListElementTypeIsRejected(): void
    {
        $query = $this->generated('query\\UserQuery');
        $comparison = $this->generated('Comparison');
        $this->expectException(\InvalidArgumentException::class);
        $query::create()->filterByName([1, 2], $comparison::IN);
    }

    /** Unknown enum labels fail before a generated property can contain an invalid value.
     * @return void
     */
    public function testUnknownEnumLabelIsRejected(): void
    {
        $class = $this->generated('entities\\User');
        $this->expectException(\InvalidArgumentException::class);
        (new $class())->setIsDeleted('unknown');
    }

    /** Repository lookup is cached by Doctrine, while wrong-model writes are rejected at runtime.
     * @return void
     */
    public function testDoctrineRepositoryCacheAndWrongModelRejection(): void
    {
        $userClass = $this->generated('entities\\User');
        $adminClass = $this->generated('entities\\Admin');
        self::assertSame($userClass::getRepository(), $userClass::getRepository());
        $this->expectException(\TypeError::class);
        $userClass::getRepository()->save(new $adminClass());
    }

    /** User-controlled text is a bound value, including quotes and SQL-like syntax.
     * @return void
     * @throws \Exception If query execution fails.
     */
    public function testFilterTextIsBoundAsData(): void
    {
        $query = $this->generated('query\\UserQuery');
        self::assertSame(0, $query::create()->filterByName("Ada' OR 1=1 --")->count());
        self::assertSame(3, $query::create()->count());
    }

    /** Stored enum corruption must surface during hydration instead of returning a different label.
     * @return void
     */
    public function testUnknownStoredOrdinalIsRejected(): void
    {
        Scope::manager()->getConnection()->executeStatement('UPDATE users SET is_deleted = 7 WHERE name = ?', ['Ada']);
        Scope::manager()->clear();
        $query = $this->generated('query\\UserQuery');
        $this->expectException(\UnexpectedValueException::class);
        $query::create()->filterByName('Ada')->requireOne();
    }
}
