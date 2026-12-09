<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CheckpointTestCase;
use rizwanjiwan\commonorm\Types\TimestampType;

/** Execute custom AND/OR trees and typed bindings through generated queries on real SQLite rows. */
class CompoundQueryTest extends CheckpointTestCase
{
    /** Each joined branch requires both conditions; outer generated filters work in either call order.
     * @return void
     * @throws \Exception If query execution fails.
     */
    public function testCompoundGroupsComposeWithGeneratedFiltersInEitherOrder(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $cutoff = new DateTimeImmutable('2026-01-02 12:00:00');
        $before = $class::create()->filterByTenantId(1)->filterByCheckpointAge(['Waiting'], $cutoff)->orderById();
        $after = $class::create()->filterByCheckpointAge(['Waiting'], $cutoff)->filterByTenantId(1)->orderById();
        self::assertSame(['primary-match', 'secondary-match'], $this->names($before->find()));
        self::assertSame(['primary-match', 'secondary-match'], $this->names($after->find()));
        self::assertSame(2, $after->count());
        self::assertTrue($before->exists());
        self::assertTrue($after->exists());
        self::assertFalse($class::create()->filterByTenantId(2)
            ->filterByCheckpointAge(['Done'], $cutoff)->exists());
    }

    /** Replacing/clearing a compound group removes its bindings without changing other restrictions.
     * @return void
     * @throws \Exception If query execution fails or obsolete parameters survive replacement.
     */
    public function testReplacingAndClearingGroupsPreservesOtherBindings(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create()->filterByTenantId(1)->filterByName('%match%', $comparison::LIKE)
            ->filterByCheckpointAge(['Waiting'], new DateTimeImmutable('2026-01-02 12:00:00'))->orderById();
        self::assertSame(['primary-match', 'secondary-match'], $this->names($query->find()));
        $query->filterByCheckpointAge(['Done'], new DateTimeImmutable('2026-01-02 12:00:00'));
        self::assertSame(['secondary-match'], $this->names($query->find()));
        $query->clearCheckpointAge();
        self::assertSame(['primary-match', 'secondary-match'], $this->names($query->find()));
        self::assertCount(2, $query->boundParameters());
        $query->filterByCheckpointAge(['Waiting'], new DateTimeImmutable('2026-01-02 12:00:00'));
        self::assertSame(2, $query->count());
    }

    /** Clones and pagination retain the original compound criteria, bindings, and query limit.
     * @return void
     * @throws \Exception If query execution fails.
     */
    public function testClonesAndPaginationKeepCompoundSearchesIndependent(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $query = $class::create()->filterByTenantId(1)
            ->filterByCheckpointAge(['Waiting'], new DateTimeImmutable('2026-01-02 12:00:00'))->orderById();
        $copy = clone $query;
        $copy->filterByCheckpointAge(['Done'], new DateTimeImmutable('2026-01-02 12:00:00'));
        self::assertSame(['secondary-match', 'fresh', 'complete'], $this->names($copy->find()));
        self::assertNotSame($query->boundParameters()->first(), $copy->boundParameters()->first());
        $page = $query->paginate(2, 1);
        self::assertSame(2, $page->getTotal());
        self::assertSame('secondary-match', $page->getResults()[0]->getName());
        self::assertSame(['primary-match', 'secondary-match'], $this->names($query->find()));
        $copy->clearCheckpointAge();
        self::assertSame(2, $query->count());
    }

    /** Native integer enums, string-list enums, and registered timestamp types retain distinct bindings.
     * @return void
     * @throws \Exception If query execution or native type conversion fails.
     */
    public function testNativeAndMappedBindingTypesShareUniqueParameters(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $model = $class::create()->filterByName('primary-match')->requireOne();
        $query = $class::create()->filterByTenantId(1)->filterByNativeTenantId(1)->filterByNativeIds([$model->getId()])
            ->filterByCheckpointAge(['Waiting'], new DateTimeImmutable('2026-01-02 12:00:00'));
        $names = [];
        $types = [];
        foreach ($query->boundParameters() as $parameter) {
            $names[] = $parameter->getName();
            $types[] = $parameter->getType();
        }
        self::assertCount(count($names), array_unique($names));
        self::assertContains(ParameterType::INTEGER, $types);
        self::assertContains(ArrayParameterType::STRING, $types);
        self::assertContains(ArrayParameterType::INTEGER, $types);
        self::assertContains(TimestampType::NAME, $types);
        self::assertSame(1, $query->count());
    }

    /** Empty lists match no checkpoint, and SQL-like status text remains a bound value.
     * @return void
     * @throws \Exception If list binding or query execution fails.
     */
    public function testEmptyAndSqlLikeListsDoNotBroadenTheSearch(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $query = $class::create()->filterByTenantId(1)
            ->filterByCheckpointAge([], new DateTimeImmutable('2026-01-02 12:00:00'));
        self::assertSame([], $query->find());
        $query->filterByCheckpointAge(["Waiting') OR 1=1 --"], new DateTimeImmutable('2026-01-02 12:00:00'));
        self::assertSame(0, $query->count());
        self::assertSame(0, $class::create()->filterByNativeIds([])->count());
    }

    /** Immutable timestamp parameters preserve the exclusive cutoff down to SQLite microseconds.
     * @return void
     * @throws \Exception If timestamp conversion or query execution fails.
     */
    public function testTypedTimestampBindingsPreserveTheCutoffBoundary(): void
    {
        $this->workItem('precision-before', 1, $this->checkpoint('Waiting', new DateTimeImmutable('2026-01-02 12:00:00.123455')), null);
        $this->workItem('precision-equal', 1, $this->checkpoint('Waiting', new DateTimeImmutable('2026-01-02 12:00:00.123456')), null);
        $this->workItem('precision-after', 1, $this->checkpoint('Waiting', new DateTimeImmutable('2026-01-02 12:00:00.123457')), null);
        $class = $this->generated('query\\WorkItemQuery');
        $comparison = $this->generated('Comparison');
        $query = $class::create()->filterByCheckpointAge(['Waiting'], new DateTimeImmutable('2026-01-02 12:00:00.123456'))
            ->filterByName('precision-%', $comparison::LIKE)->orderById();
        self::assertSame(['precision-before'], $this->names($query->find()));
    }

    /** Appended expression trees are captured before caller mutation, inside and outside groups.
     * @param bool $grouped Whether the expression belongs to a named OR group.
     * @return void
     * @throws \Exception If query execution fails.
     */
    #[DataProvider('conditionLocations')]
    public function testAppendedExpressionsAreSnapshots(bool $grouped): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $query = $class::create()->filterByCapturedName('primary-match', $grouped)->filterByTenantId(1);
        $copy = clone $query;
        self::assertSame(['primary-match'], $this->names($query->find()));
        self::assertSame(['primary-match'], $this->names($copy->find()));
    }

    /** Exercise the two supported ownership locations without inspecting private implementation state.
     * @return iterable<string, array{bool}> Outer and grouped append cases.
     */
    public static function conditionLocations(): iterable
    {
        yield 'outer AND' => [false];
        yield 'named OR' => [true];
    }

    /** Empty predicates fail immediately rather than producing invalid SQL at execution time.
     * @param bool $object Whether to use an empty expression object.
     * @return void
     */
    #[DataProvider('emptyConditions')]
    public function testEmptyConditionsAreRejected(bool $object): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $this->expectException(\InvalidArgumentException::class);
        $class::create()->filterByEmptyCondition($object);
    }

    /** Both blank DQL and empty Doctrine composites lack a condition to append.
     * @return iterable<string, array{bool}> Empty predicate forms.
     */
    public static function emptyConditions(): iterable
    {
        yield 'blank DQL' => [false];
        yield 'empty AND expression' => [true];
    }

    /** Incomplete custom groups retain the same execution and cloning guard as generated filters.
     * @param string $operation Operation forbidden while a group is open.
     * @return void
     */
    #[DataProvider('unfinishedOperations')]
    public function testUnfinishedCompoundGroupsCannotExecuteOrClone(string $operation): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $query = $class::create()->beginIncompleteGroup();
        $this->expectException(\LogicException::class);
        match ($operation) {
            'find' => $query->find(),
            'exists' => $query->exists(),
            'count' => $query->count(),
            'paginate' => $query->paginate(1, 10),
            'clone' => clone $query,
        };
    }

    /** Cover direct execution and the helpers that clone queries internally.
     * @return iterable<string, array{string}> Guarded query operations.
     */
    public static function unfinishedOperations(): iterable
    {
        yield 'find' => ['find'];
        yield 'exists' => ['exists'];
        yield 'count' => ['count'];
        yield 'paginate' => ['paginate'];
        yield 'clone' => ['clone'];
    }

}
