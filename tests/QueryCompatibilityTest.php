<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Query\Page;
use rizwanjiwan\commonorm\Query\PaginationMode;
use Tests\Support\CheckpointTestCase;
use Tests\Support\RemovalObserver;

/** Verify legacy endpoint behavior and ORM-aware deletion against real generated SQLite models. */
class QueryCompatibilityTest extends CheckpointTestCase
{
    /** Strict pages retain the existing contract while Propel boundaries are an explicit choice.
     * @return void
     * @throws \Exception If query execution fails.
     */
    public function testPaginationPoliciesAndUnlimitedExports(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $query = $class::create()->filterByTenantId(1)->orderById();
        $strict = $query->paginate(99, 2);
        self::assertSame(99, $strict->getPage());
        self::assertSame([], $strict->getResults());
        self::assertSame(5, $strict->getTotal());
        self::assertSame([1, 2, 3], $strict->getLinks());
        $clamped = $query->paginate(99, 2, PaginationMode::PROPEL);
        self::assertSame(3, $clamped->getPage());
        self::assertSame(['missing'], $this->names($clamped->getResults()));
        $negative = $query->paginate(-1, 2, PaginationMode::PROPEL);
        self::assertSame(-1, $negative->getPage());
        self::assertSame(['primary-match', 'secondary-match'], $this->names($negative->getResults()));
        $unlimited = $query->limit(1)->paginate(0, 2, PaginationMode::PROPEL);
        self::assertCount(5, $unlimited->getResults());
        self::assertSame(0, $unlimited->getPage());
        self::assertSame(0, $unlimited->getLastPage());
        self::assertSame([], $unlimited->getLinks());
        self::assertCount(1, $query->find());
        $empty = $query->filterByName('absent')->paginate(9, 2, PaginationMode::PROPEL);
        self::assertSame(0, $empty->getPage());
        self::assertSame([], $empty->getLinks());
        self::assertSame([], $empty->getResults());
    }

    /** Invalid page metadata fails before SQL execution rather than being silently normalized.
     * @param int $page Requested strict page.
     * @param int $size Requested maximum result count.
     * @return void
     */
    #[DataProvider('invalidPages')]
    public function testStrictPaginationRejectsInvalidInput(int $page, int $size): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $this->expectException(\InvalidArgumentException::class);
        $class::create()->paginate($page, $size);
    }

    /** Cover zero/negative pages and page sizes independently.
     * @return iterable<string, array{int, int}> Invalid page requests.
     */
    public static function invalidPages(): iterable
    {
        yield 'zero page' => [0, 2];
        yield 'negative page' => [-1, 2];
        yield 'zero size' => [1, 0];
        yield 'negative size' => [1, -1];
    }

    /** Navigation retains a full centered window near either end of a long result set.
     * @return void
     */
    public function testNavigationWindows(): void
    {
        self::assertSame([1, 2, 3, 4, 5], (new Page([], 1, 10, 100))->getLinks());
        self::assertSame([3, 4, 5, 6, 7], (new Page([], 5, 10, 100))->getLinks());
        self::assertSame([6, 7, 8, 9, 10], (new Page([], 10, 10, 100))->getLinks());
        self::assertSame([4, 5, 6], (new Page([], 5, 10, 100))->getLinks(3));
        self::assertSame([], (new Page([], 1, 10, 0))->getLinks());
        $this->expectException(\InvalidArgumentException::class);
        (new Page([], 1, 10, 100))->getLinks(0);
    }

    /** Root windows remain full when a custom join repeats every matching root five times.
     * @return void
     * @throws \Exception If query execution fails.
     */
    public function testDistinctAndCollectionPaginationPreventShortPages(): void
    {
        $class = $this->generated('query\\WorkItemQuery');
        $query = $class::create()->filterByTenantId(1)->withSameTenantItems()->orderById();
        self::assertCount(1, $query->paginate(1, 2)->getResults(), 'The fixture must reproduce a short SQL-row page without either remedy.');
        $distinct = clone $query;
        self::assertSame(['primary-match', 'secondary-match'], $this->names($distinct->distinct()->paginate(1, 2)->getResults()));
        $query->withCollectionPagination();
        self::assertSame(5, $query->count());
        self::assertSame(['primary-match', 'secondary-match'], $this->names($query->paginate(1, 2)->getResults()));
        self::assertSame(['fresh', 'complete'], $this->names($query->paginate(2, 2)->getResults()));
        self::assertSame(['missing'], $this->names($query->paginate(3, 2)->getResults()));
        self::assertCount(5, $query->find());
        self::assertCount(2, $query->limit(2)->find());
        self::assertSame('primary-match', $query->findOne()->getName());
        self::assertCount(2, $query->find(), 'findOne() must not change the original limit.');
        self::assertSame([], $query->limit(0)->find());
        $query->limit(2);
        self::assertCount(1, $query->withCollectionPagination(false)->find());
    }

    /** Filtered deletion dispatches ORM events, leaves unrelated roots, and retains referenced rows.
     * @return void
     * @throws \Exception If selection or persistence fails.
     */
    public function testDeleteUsesFiltersLimitsAndLifecycleHooks(): void
    {
        $manager = $this->project->getDefaultManager();
        $observer = new RemovalObserver();
        $manager->getEventManager()->addEventListener([Events::preRemove], $observer);
        $class = $this->generated('query\\WorkItemQuery');
        $comparison = $this->generated('Comparison');
        self::assertSame(2, $class::create()->filterByTenantId(1)->filterByName('%match%', $comparison::LIKE)->delete());
        self::assertSame(2, $observer->count());
        self::assertSame(['fresh', 'complete', 'other-tenant', 'missing'], $this->names($class::create()->orderById()->find()));
        self::assertSame(4, $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM checkpoints'));
        self::assertSame(1, $class::create()->filterByTenantId(1)->orderById()->limit(1)->delete());
        self::assertSame(0, $class::create()->filterByName('absent')->delete());
        self::assertSame(3, $observer->count());
    }

    /** Restricting foreign keys still reject removal; a failed flush does not erase referenced rows.
     * @return void
     * @throws \Exception If verification fails unexpectedly.
     */
    public function testDeleteKeepsForeignKeysEnabled(): void
    {
        $class = $this->generated('query\\CheckpointQuery');
        try {
            $class::create()->delete();
            self::fail('Referenced checkpoints must not be deleted.');
        } catch (ForeignKeyConstraintViolationException) {
            $manager = $this->project->recoverAfterFailure();
            self::assertSame(1, $manager->getConnection()->fetchOne('PRAGMA foreign_keys'));
            self::assertSame(4, $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM checkpoints'));
            self::assertSame(6, $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM work_items'));
        }
    }
}
