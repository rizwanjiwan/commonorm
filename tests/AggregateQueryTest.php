<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Query\AggregateSelection;
use rizwanjiwan\commonorm\Query\Query;
use Tests\Support\AggregateReport;
use Tests\Support\ChildVisibilityFilter;
use Tests\Support\CustomerPaymentSummary;
use Tests\Support\LoadObserver;

/** Exercise scalar reports against independent XML models, observed SQL, and native database values. */
class AggregateQueryTest extends PackageTestCase
{
    /** Connection-level SQL observation excludes report construction and result object reads. */
    protected TestHandler $queries;

    /** The approved grouped report must use one narrow SELECT, preserve source bounds, and attach no entities.
     * @return void
     * @throws \Exception If fixture setup or report execution fails.
     */
    public function testGroupedPaymentReportUsesOneNarrowSelectAndPreservesSource(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $comparison = $this->generated('Comparison');
        $sort = $this->generated('SortDirection');
        $query = $class::create($manager)->filterByTenantId(1)->filterByIsPaid(true)
            ->filterByPaidAt(new DateTimeImmutable('2026-01-01'), $comparison::GREATER_EQUAL)->joinCustomer(true)->orderById()->limit(0);
        $source = $this->builder($query);
        $source->setFirstResult(9);
        $before = serialize([$source->getDQL(), $source->getFirstResult(), $source->getMaxResults(), $source->getParameters()->toArray()]);
        $report = $query->aggregate()->groupByCustomerId()->sumAmountCents('totalPaidCents')->countRows('paymentCount')
            ->havingSumAmountCents('100000', $comparison::GREATER_EQUAL)->orderBySumAmountCents($sort::DESC)->orderByCustomerId();
        $manager->clear();
        $loads = new LoadObserver();
        $manager->getEventManager()->addEventListener([Events::postLoad], $loads);
        $this->queries->clear();
        $rows = $report->findAs(CustomerPaymentSummary::class);
        self::assertCount(1, $rows);
        self::assertSame(10, $rows[0]->customerId);
        self::assertSame('130000', $rows[0]->totalPaidCents);
        self::assertSame(2, $rows[0]->paymentCount);
        self::assertSame([], $manager->getUnitOfWork()->getIdentityMap());
        self::assertSame(0, $loads->count());
        $statements = $this->statements();
        self::assertCount(1, $statements);
        $select = explode(' FROM ', $statements[0])[0];
        self::assertSame(3, substr_count($select, ' AS '));
        self::assertStringNotContainsString('paid_at', $select);
        self::assertStringNotContainsString('label', $select);
        self::assertStringContainsString('GROUP BY', $statements[0]);
        self::assertStringContainsString('HAVING', $statements[0]);
        self::assertSame($before, serialize([$source->getDQL(), $source->getFirstResult(), $source->getMaxResults(), $source->getParameters()->toArray()]));

        // A direct SQL oracle uses the same predicates and grouping; object conversion adds no database work.
        $direct = $manager->getConnection()->fetchAllAssociative('SELECT customer_id, SUM(amount_cents) AS total, COUNT(*) AS payments'
            .' FROM aggregate_payment WHERE tenant_id = 1 AND is_paid = 1 AND paid_at >= :since'
            .' GROUP BY customer_id HAVING SUM(amount_cents) >= 100000 ORDER BY SUM(amount_cents) DESC, customer_id',
            ['since' => '2026-01-01 00:00:00']);
        self::assertSame($rows[0]->totalPaidCents, (string) $direct[0]['total']);
        self::assertSame($rows[0]->paymentCount, (int) $direct[0]['payments']);
    }

    /** Basic functions, nullable counts, duplicate values, and negative inputs must retain SQL semantics.
     * @return void
     * @throws \Exception If fixture setup or report execution fails.
     */
    public function testAllNumericAggregatesAndNullableCounts(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $row = $class::create($manager)->filterByTenantId(1)->aggregate()->countRows('rows')->countOptionalAmount('values')
            ->countDistinctOptionalAmount('distinctValues')->sumAmountCents('total')->avgAmountCents('average')
            ->minAmountCents('minimum')->maxAmountCents('maximum')->findAs(AggregateReport::class)[0];
        self::assertSame(5, $row->rows);
        self::assertSame(3, $row->values);
        self::assertSame(2, $row->distinctValues);
        self::assertSame('239995', $row->total);
        self::assertEqualsWithDelta(47999.0, (float) $row->average, 0.00001);
        self::assertSame(-5, $row->minimum);
        self::assertSame(90000, $row->maximum);
        self::assertSame(73, $row->defaulted);
    }

    /** Decimal outputs remain strings, floating outputs remain floats, and immutable extrema are converted.
     * @return void
     * @throws \Exception If fixture setup or typed conversion fails.
     */
    public function testDecimalFloatBigintDateAndEnumConversions(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $row = $class::create($manager)->filterByTenantId(1)->aggregate()->sumDecimalAmount('total')
            ->avgDecimalAmount('average')->sumRatio('floating')->minPaidAt('date')->maxBigNumber('big')->findAs(AggregateReport::class)[0];
        self::assertIsString($row->total);
        self::assertEqualsWithDelta(3.375, (float) $row->total, 0.000001);
        self::assertIsString($row->average);
        self::assertEqualsWithDelta(1.6875, (float) $row->average, 0.000001);
        self::assertSame(3.75, $row->floating);
        self::assertSame('2026-01-01', $row->date->format('Y-m-d'));
        self::assertSame('9007199254740993', (string) $row->big);
        $enums = $class::create($manager)->filterByTenantId(1)->aggregate()->groupByState('label')->countRows('rows')
            ->orderByState()->findAs(AggregateReport::class);
        self::assertSame(['pending', 'paid'], [$enums[0]->label, $enums[1]->label]);
        self::assertSame([1, 4], [$enums[0]->rows, $enums[1]->rows]);
        self::assertSame('pending', $class::create($manager)->aggregate()->minState('label')->findAs(AggregateReport::class)[0]->label);
    }

    /** Empty tables, all-NULL inputs, grouped absence, and zero limits have deliberately different results.
     * @return void
     * @throws \Exception If fixture setup or empty aggregation fails.
     */
    public function testEmptyAndAllNullReports(): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\PaymentQuery');
        $report = $class::create($manager)->aggregate()->countRows('rows')->sumAmountCents('total')->avgAmountCents('average')
            ->minPaidAt('date')->countPaidAt('values')->countDistinctCustomerId('distinctValues');
        $row = $report->findAs(AggregateReport::class)[0];
        self::assertSame(0, $row->rows);
        self::assertSame(0, $row->values);
        self::assertSame(0, $row->distinctValues);
        self::assertNull($row->total);
        self::assertNull($row->average);
        self::assertNull($row->date);
        self::assertSame([], $class::create($manager)->aggregate()->groupByCustomerId()->countRows('rows')->findAs(AggregateReport::class));
        self::assertSame([], $report->limit(0)->findAs(AggregateReport::class));
        $this->seedRows($manager);
        $row = $class::create($manager)->filterById(4)->aggregate()->sumOptionalAmount('total')->countOptionalAmount('values')
            ->findAs(AggregateReport::class)[0];
        self::assertNull($row->total);
        self::assertSame(0, $row->values);
    }

    /** Group order, multiple grouping keys, limits, and cloned HAVING parameters remain independent.
     * @return void
     * @throws \Exception If fixture setup or grouped execution fails.
     */
    public function testMultipleGroupsHavingAndCloneIndependence(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $comparison = $this->generated('Comparison');
        $sort = $this->generated('SortDirection');
        $source = $class::create($manager)->filterByTenantId(1)->filterByNamedSearch('First');
        $report = $source->aggregate()->groupByIsPaid('flag')->groupByCustomerId()->sumAmountCents('total')->countRows('rows')
            ->havingSumAmountCents('-10', $comparison::GREATER_THAN)->havingCountRows(0, $comparison::GREATER_THAN)
            ->orderBySumAmountCents($sort::DESC)->orderByCustomerId();
        $copy = clone $report;
        $copy->havingSumAmountCents('100000', $comparison::GREATER_EQUAL)->limit(1);
        $source->filterByNamedSearch('Absent');
        $rows = $report->findAs(AggregateReport::class);
        self::assertCount(2, $rows);
        self::assertSame('60000', $rows[0]->total);
        self::assertSame('-5', $rows[1]->total);
        self::assertSame([], $copy->findAs(AggregateReport::class));
        self::assertCount(2, $report->findAs(AggregateReport::class));
        self::assertSame(1, $source->count());
        $report = $class::create($manager)->filterByTenantId(1)->aggregate()->groupByIsPaid('flag')->countRows('rows')->orderByCountRows($sort::DESC);
        self::assertSame([4, 1], [$report->findAs(AggregateReport::class)[0]->rows, $report->findAs(AggregateReport::class)[1]->rows]);
        self::assertCount(1, $report->limit(1)->findAs(AggregateReport::class));
        self::assertCount(2, $report->limit(null)->findAs(AggregateReport::class));
    }

    /** EXISTS predicates and enabled Doctrine filters remain part of the one report SELECT.
     * @return void
     * @throws \Exception If fixture setup, filter registration, or subquery execution fails.
     */
    public function testRelatedExistsAndDoctrineFiltersAreRetained(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $manager->getConfiguration()->addFilter('report_visibility', ChildVisibilityFilter::class);
        $manager->getFilters()->enable('report_visibility')->setParameter('hidden', 'Hidden');
        $class = $this->generated('query\\PaymentQuery');
        $source = $class::create($manager)->filterByTenantId(1);
        $source->useNoteQuery()->asExists()->filterByLabel('match')->end();
        $this->queries->clear();
        $rows = $source->aggregate()->countRows('rows')->sumAmountCents('total')->findAs(AggregateReport::class);
        self::assertSame(1, $rows[0]->rows);
        self::assertSame('60000', $rows[0]->total);
        self::assertCount(1, $this->statements());
        self::assertStringContainsString('EXISTS', $this->statements()[0]);
    }

    /** Nullable keys retain their own group, and count variants distinguish rows, values, and distinct owners.
     * @return void
     * @throws \Exception If fixture setup or grouped conversion fails.
     */
    public function testNullableGroupingKeysAndForeignKeyCounts(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $rows = $class::create($manager)->filterByTenantId(1)->aggregate()->groupByOptionalAmount('minimum')->countRows('rows')
            ->orderByOptionalAmount()->findAs(AggregateReport::class);
        self::assertCount(3, $rows);
        self::assertSame([null, 7, 9], [$rows[0]->minimum, $rows[1]->minimum, $rows[2]->minimum]);
        self::assertSame([2, 2, 1], [$rows[0]->rows, $rows[1]->rows, $rows[2]->rows]);
        $row = $class::create($manager)->filterByTenantId(1)->aggregate()->countRows('rows')->countCustomerId('values')
            ->countDistinctCustomerId('distinctValues')->findAs(AggregateReport::class)[0];
        self::assertSame(5, $row->rows);
        self::assertSame(4, $row->values);
        self::assertSame(2, $row->distinctValues);
        $dates = $class::create($manager)->filterById(1)->aggregate()->groupByPaidAt('date')->countRows('rows')->findAs(AggregateReport::class);
        self::assertSame('2026-01-01', $dates[0]->date->format('Y-m-d'));
        $object = $class::create($manager)->aggregate()->minPaidAt('dateObject')->findAs(AggregateReport::class)[0]->dateObject;
        self::assertInstanceOf(DateTimeImmutable::class, $object);
    }

    /** Enum/date membership and bound owning joins preserve conversions and independent Parameter wrappers.
     * @return void
     * @throws \Exception If fixture setup, binding conversion, or joined aggregation fails.
     */
    public function testTypedMembershipAndBoundToOneJoinSnapshots(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $comparison = $this->generated('Comparison');
        $source = $class::create($manager)->filterByTenantId(1)->filterById([1, 2, 3], $comparison::IN)
            ->filterByState(['paid'], $comparison::IN)
            ->filterByPaidAt([new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02')], $comparison::IN);
        $builder = $this->builder($source);
        $builder->innerJoin('e.customer', 'named_customer', 'WITH', 'named_customer.label = :customerLabel')
            ->setParameter('customerLabel', 'Alice', Types::STRING);
        $report = $source->aggregate()->sumAmountCents('total')->countRows('rows');
        $builder->getParameter('customerLabel')->setValue('Bob');
        $row = $report->findAs(AggregateReport::class)[0];
        self::assertSame('130000', $row->total);
        self::assertSame(2, $row->rows);
        self::assertSame(0, $source->count());
    }

    /** HAVING NULL checks work without selecting extra outputs, and rejected values do not poison a report.
     * @return void
     * @throws \Exception If fixture setup or HAVING execution fails.
     */
    public function testHavingNullAndRejectedThresholdRecovery(): void
    {
        $manager = $this->buildFixture();
        $this->seedRows($manager);
        $class = $this->generated('query\\PaymentQuery');
        $comparison = $this->generated('Comparison');
        $report = $class::create($manager)->filterById(4)->aggregate()->countRows('rows');
        self::assertSame(1, (clone $report)->havingSumOptionalAmount(null, $comparison::ISNULL)->findAs(AggregateReport::class)[0]->rows);
        self::assertSame([], (clone $report)->havingSumOptionalAmount(null, $comparison::ISNOTNULL)->findAs(AggregateReport::class));
        try { $report->havingSumAmountCents('1e9999', $comparison::GREATER_THAN); self::fail('Exact numeric thresholds must be decimal strings.'); }
        catch (\InvalidArgumentException $exception) { self::assertStringContainsString('Numeric aggregate', $exception->getMessage()); }
        self::assertSame(1, $report->havingMinAmountCents(1, $comparison::GREATER_THAN)->findAs(AggregateReport::class)[0]->rows);
    }

    /** Aliases, DTO contracts, operator combinations, and unfinished scopes must fail before SQL.
     * @param string $failure Invalid use to construct on an independent fixture.
     * @return void
     * @throws \Exception If fixture creation fails unexpectedly.
     */
    #[DataProvider('invalidReports')]
    public function testInvalidReportsFailBeforeSql(string $failure): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\PaymentQuery');
        $comparison = $this->generated('Comparison');
        $source = $class::create($manager);
        $this->queries->clear();
        try {
            $report = $source->aggregate();
            match ($failure) {
                'alias' => $report->sumAmountCents('total; DROP TABLE payment'),
                'duplicate' => $report->sumAmountCents('total')->countRows('total'),
                'duplicate group' => $report->groupByTenantId()->groupByTenantId('rows'),
                'dto missing' => $report->countRows('unknown')->findAs(AggregateReport::class),
                'dto required' => $report->countRows('paymentCount')->findAs(CustomerPaymentSummary::class),
                'dto type' => $report->sumAmountCents('rows')->findAs(AggregateReport::class),
                'dto null' => $report->minCustomerId('customerId')->sumAmountCents('totalPaidCents')->countRows('paymentCount')->findAs(CustomerPaymentSummary::class),
                'dto class' => $report->countRows('rows')->findAs(\stdClass::class),
                'empty' => $report->findAs(AggregateReport::class),
                'ungrouped order' => $report->countRows('rows')->orderById()->findAs(AggregateReport::class),
                'negative limit' => $report->limit(-1),
                'operator' => $report->havingSumAmountCents('1', $comparison::LIKE),
                'null operator' => $report->havingSumAmountCents('1', $comparison::ISNULL),
                'null ordering' => $report->havingSumAmountCents(null, $comparison::GREATER_THAN),
                'numeric' => $report->havingSumAmountCents('not a number'),
                'unfinished' => $source->incompleteSearch()->aggregate(),
                'child' => $source->useNoteQuery()->asExists()->aggregate(),
                'collection' => $source->withCollectionPagination()->aggregate(),
            };
            self::fail('Invalid report must fail: '.$failure);
        } catch (\InvalidArgumentException|\LogicException $exception) {
            self::assertNotSame('', $exception->getMessage());
            self::assertSame([], $this->statements());
        }
    }

    /** Enumerate distinct caller mistakes rather than duplicating the implementation's validation logic.
     * @return iterable<string, array{string}> Invalid report cases.
     */
    public static function invalidReports(): iterable
    {
        foreach (['alias', 'duplicate', 'duplicate group', 'dto missing', 'dto required', 'dto type', 'dto null', 'dto class',
            'empty', 'ungrouped order', 'negative limit', 'operator', 'null operator', 'null ordering', 'numeric', 'unfinished', 'child', 'collection'] as $case) {
            yield $case => [$case];
        }
    }

    /** Arbitrary joins can multiply equal-valued payments; GROUP BY/HAVING or scalar input also changes meaning.
     * @param string $shape Unsupported source query shape.
     * @return void
     * @throws \Exception If fixture setup fails unexpectedly.
     */
    #[DataProvider('unsupportedSources')]
    public function testUnsupportedSourceShapesFailBeforeSql(string $shape): void
    {
        $manager = $this->buildFixture();
        $class = $this->generated('query\\PaymentQuery');
        $source = $class::create($manager);
        $builder = $this->builder($source);
        match ($shape) {
            'join' => $builder->innerJoin($this->generated('entities\\Payment'), 'peer', 'WITH', 'peer.tenantId = e.tenantId'),
            'group' => $builder->groupBy('e.tenantId'),
            'having' => $builder->having('COUNT(e.id) > 1'),
            'scalar' => $builder->select('e.id'),
            'roots' => $builder->from($this->generated('entities\\Customer'), 'c'),
            'hint' => $builder->setHint('report_test', true),
        };
        $this->queries->clear();
        try { $source->aggregate(); self::fail('Unsupported report input must fail.'); }
        catch (\LogicException $exception) {
            self::assertStringContainsString('Aggregate input', $exception->getMessage());
            self::assertSame([], $this->statements());
        }
    }

    /** Provide source shapes that could otherwise silently produce misleading totals.
     * @return iterable<string, array{string}> Unsupported source cases.
     */
    public static function unsupportedSources(): iterable
    {
        foreach (['join', 'group', 'having', 'scalar', 'roots', 'hint'] as $shape) { yield $shape => [$shape]; }
    }

    /** Exact sums must not narrow to PHP integers; SQLite integer overflow must remain an explicit failure.
     * @return void
     * @throws \Exception If fixture setup or MySQL exact summation fails.
     */
    public function testTotalsBeyondPhpIntegerRange(): void
    {
        $manager = $this->buildFixture();
        $payment = $this->generated('entities\\Payment');
        foreach ([101, 102] as $id) {
            $manager->persist((new $payment())->setId($id)->setTenantId(99)->setAmountCents(1)->setIsPaid(true)->setBigNumber('6000000000000000000'));
        }
        $manager->flush();
        $class = $this->generated('query\\PaymentQuery');
        $report = $class::create($manager)->filterByTenantId(99)->aggregate()->sumBigNumber('total');
        if ($manager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->expectException(\Doctrine\DBAL\Exception::class);
            $report->findAs(AggregateReport::class);
        } else {
            self::assertSame('12000000000000000000', $report->findAs(AggregateReport::class)[0]->total);
        }
    }

    /** Count conversion must reject a raw overflowing value before DBAL's integer cast can truncate it.
     * @return void
     */
    public function testCountConversionRejectsOverflow(): void
    {
        $selection = new AggregateSelection('COUNT(1)', 'rows', Types::INTEGER, 'int', false, false);
        self::assertSame(0, $selection->convert('0', new SQLitePlatform()));
        self::assertSame(PHP_INT_MAX, $selection->convert((string) PHP_INT_MAX, new SQLitePlatform()));
        $this->expectException(\UnexpectedValueException::class);
        $selection->convert('9223372036854775808', new SQLitePlatform());
    }

    /** Rebuilding owned report methods must preserve concrete searches and keep entity-only APIs separate.
     * @return void
     * @throws \Exception If independent fixture generation or its verification fails.
     */
    public function testGenerationRemainsDeterministicAndPreservesApplicationQueries(): void
    {
        $this->buildFixture();
        $path = $this->configuration->sourceDirectory.'/query/PaymentQuery.php';
        $before = file_get_contents($path);
        (new Generator($this->configuration))->build();
        self::assertSame($before, file_get_contents($path));
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
        $aggregate = $this->generated('query\\aggregate\\PaymentAggregateQuery');
        self::assertFalse(method_exists($aggregate, 'delete'));
        self::assertFalse(method_exists($aggregate, 'find'));
        self::assertFalse(method_exists($aggregate, 'filterByTenantId'));
        self::assertTrue(method_exists($aggregate, 'sumAmountCents'));
        self::assertTrue(method_exists($aggregate, 'minPaidAt'));
        self::assertFalse(method_exists($aggregate, 'sumState'));
        self::assertFalse(method_exists($aggregate, 'sumLabel'));
        $sort = new \ReflectionMethod($aggregate, 'orderByCountRows');
        self::assertSame($this->generated('SortDirection'), $sort->getParameters()[0]->getType()->getName());
    }

    /** Build independent mappings and an observed connection after MySQL subclasses configure their fixture.
     * @return EntityManagerInterface Empty fixture manager with native schema.
     * @throws \Exception If mapping generation, connection creation, or schema creation fails.
     */
    protected function buildFixture(): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $enum = 'aggregate_state_'.substr(hash('sha256', $this->configuration->namespace), 0, 12);
        $definitions = [
            'Customer' => '<id name="id" type="integer"/><field name="label" type="string" length="80"/>',
            'Payment' => '<id name="id" type="integer"/><field name="tenantId" column="tenant_id" type="integer"/>'
                .'<field name="amountCents" column="amount_cents" type="integer"/><field name="optionalAmount" type="integer" nullable="true"/>'
                .'<field name="decimalAmount" type="decimal" precision="20" scale="4" nullable="true"/><field name="ratio" type="float" nullable="true"/>'
                .'<field name="bigNumber" type="bigint" nullable="true"/><field name="label" type="string" length="80" nullable="true"/>'
                .'<field name="isPaid" column="is_paid" type="boolean"/><field name="paidAt" column="paid_at" type="datetime_immutable" nullable="true"/>'
                .'<field name="state" type="'.$enum.'" nullable="true"><options><option name="commonormEnumValues"><option name="0">pending</option><option name="1">paid</option></option></options></field>'
                .'<many-to-one field="customer" target-entity="'.$this->generated('entities\\Customer').'"><join-column name="customer_id" referenced-column-name="id" nullable="true"/></many-to-one>',
            'Note' => '<id name="id" type="integer"/><field name="label" type="string" length="80"/>'
                .'<many-to-one field="payment" target-entity="'.$this->generated('entities\\Payment').'"><join-column name="payment_id" referenced-column-name="id" nullable="false"/></many-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'aggregate_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $custom = file_get_contents(__DIR__.'/Fixtures/queries/AggregatePaymentQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/PaymentQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $custom));
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('aggregate-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        return $this->createSchema();
    }

    /** Seed independently chosen totals, NULLs, equal values, another tenant, and related predicates.
     * @param EntityManagerInterface $manager Manager owning this disposable fixture.
     * @return void
     * @throws \Exception If fixture persistence fails.
     */
    private function seedRows(EntityManagerInterface $manager): void
    {
        $customer = $this->generated('entities\\Customer');
        $alice = (new $customer())->setId(10)->setLabel('Alice');
        $bob = (new $customer())->setId(20)->setLabel('Bob');
        $manager->persist($alice);
        $manager->persist($bob);
        $payment = $this->generated('entities\\Payment');
        // Lists here are fixture input, converted immediately to generated model setters.
        $amounts = [1 => 60000, 2 => 70000, 3 => 20000, 4 => 90000, 5 => -5, 6 => 999999];
        foreach ($amounts as $id => $amount) {
            $row = (new $payment())->setId($id)->setTenantId($id === 6 ? 2 : 1)->setAmountCents($amount)
                ->setIsPaid($id !== 4)->setLabel($id === 2 ? 'Hidden' : ($id === 1 ? 'First' : 'Other'))
                ->setState($id === 4 ? 'pending' : 'paid')->setPaidAt($id === 4 ? null : new DateTimeImmutable('2026-01-0'.$id))
                ->setCustomer($id === 5 ? null : ($id <= 2 ? $alice : $bob));
            if ($id <= 3) { $row->setOptionalAmount($id <= 2 ? 7 : 9); }
            if ($id <= 2) { $row->setDecimalAmount($id === 1 ? '1.1250' : '2.2500')->setRatio($id === 1 ? 1.25 : 2.5)->setBigNumber($id === 1 ? '9007199254740992' : '9007199254740993'); }
            $manager->persist($row);
        }
        $manager->flush();
        $note = $this->generated('entities\\Note');
        foreach ([1, 2] as $id) {
            $manager->persist((new $note())->setId($id)->setLabel('match')->setPayment($manager->find($payment, $id)));
        }
        $manager->flush();
        $manager->clear();
    }

    /** Read the native builder for state assertions without widening the package's public API.
     * @param Query<object> $query Source generated entity query.
     * @return QueryBuilder Builder used only by the test to arrange unsupported/custom shapes.
     */
    private function builder(Query $query): QueryBuilder
    {
        return (new ReflectionProperty(Query::class, 'query'))->getValue($query);
    }

    /** Extract SQL without retaining or exposing row values or bound credentials.
     * @return list<string> Observed statements in execution order.
     */
    private function statements(): array
    {
        $statements = [];
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql'])) { $statements[] = $record->context['sql']; }
        }
        return $statements;
    }
}
