<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;
use Tests\Support\AggregateReport;

/** Run the same report contracts against explicitly opted-in, disposable MySQL databases. */
#[Group('mysql')]
class MySqlAggregateQueryTest extends AggregateQueryTest
{
    /** Administrative connection creates and drops only the database owned by this test. */
    private ?Connection $admin = null;
    /** Unique package-owned database, independent of every consuming application. */
    private ?string $databaseName = null;
    /** Cleanup is permitted only after this test successfully creates its database. */
    private bool $ownsDatabase = false;

    /** Configure the disposable database before inherited tests build their XML models.
     * @return void
     * @throws \Exception If explicit test credentials or owned database creation fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL aggregate tests.'); }
        parent::setUp();
        $parameters = ['driver' => 'pdo_mysql', 'host' => getenv('COMMONORM_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('COMMONORM_MYSQL_PORT') ?: 3306), 'user' => getenv('COMMONORM_MYSQL_USER') ?: 'commonorm',
            'password' => getenv('COMMONORM_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4'];
        $this->admin = DriverManager::getConnection($parameters);
        $this->databaseName = 'commonorm_test_'.getmypid().'_'.bin2hex(random_bytes(5));
        try {
            $this->admin->executeStatement('CREATE DATABASE '.$this->admin->quoteIdentifier($this->databaseName).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $this->ownsDatabase = true;
            $parameters['dbname'] = $this->databaseName;
            $this->configuration = new Configuration($this->configuration->root, $this->configuration->namespace, $parameters);
            $this->project = new Project($this->configuration->root, $this->configuration);
        } catch (\Throwable $exception) {
            $this->dropOwnedDatabase();
            throw $exception;
        }
    }

    /** Release only this test's database, including when inherited report assertions fail.
     * @return void
     * @throws \Exception If owned database or project cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Generated and direct SQL must choose the same access path on an indexed multi-customer fixture.
     * This compares scans/indexes/sorting, not elapsed time, which is unstable on small shared runners.
     * @return void
     * @throws \Exception If fixture persistence, report execution, or EXPLAIN fails.
     */
    public function testGeneratedReportMatchesDirectSqlExecutionPlan(): void
    {
        $manager = $this->buildFixture();
        $connection = $manager->getConnection();
        $connection->executeStatement('CREATE INDEX aggregate_report_lookup ON aggregate_payment (tenant_id, is_paid, paid_at, customer_id, amount_cents)');
        $customer = $this->generated('entities\\Customer');
        $owners = [];
        for ($id = 1; $id <= 10; $id++) {
            $owners[$id] = (new $customer())->setId($id)->setLabel('Customer '.$id);
            $manager->persist($owners[$id]);
        }
        $payment = $this->generated('entities\\Payment');
        $since = new \DateTimeImmutable('2026-01-01');
        for ($id = 1; $id <= 400; $id++) {
            $manager->persist((new $payment())->setId($id)->setTenantId($id % 3 === 0 ? 8 : 7)->setIsPaid($id % 4 !== 0)
                ->setPaidAt($since)->setAmountCents($id * 100)->setCustomer($owners[($id % 10) + 1]));
        }
        $manager->flush();
        $manager->clear();
        $class = $this->generated('query\\PaymentQuery');
        $comparison = $this->generated('Comparison');
        $sort = $this->generated('SortDirection');
        $report = $class::create($manager)->filterByTenantId(7)->filterByIsPaid(true)->filterByPaidAt($since, $comparison::GREATER_EQUAL)
            ->aggregate()->groupByCustomerId()->sumAmountCents('total')->countRows('rows')
            ->havingSumAmountCents('1', $comparison::GREATER_EQUAL)->orderBySumAmountCents($sort::DESC)->orderByCustomerId()->limit(10);
        $this->queries->clear();
        $rows = $report->findAs(AggregateReport::class);
        $records = $this->queries->getRecords();
        self::assertCount(1, $records);
        $context = $records[0]->context;
        $directSql = 'SELECT customer_id, SUM(amount_cents) AS total, COUNT(*) AS payment_count FROM aggregate_payment'
            .' WHERE tenant_id = :tenant AND is_paid = :paid AND paid_at >= :since GROUP BY customer_id'
            .' HAVING SUM(amount_cents) >= :minimum ORDER BY SUM(amount_cents) DESC, customer_id ASC LIMIT 10';
        $parameters = ['tenant' => 7, 'paid' => true, 'since' => $since, 'minimum' => '1'];
        $types = ['tenant' => Types::INTEGER, 'paid' => Types::BOOLEAN, 'since' => Types::DATETIME_IMMUTABLE, 'minimum' => Types::DECIMAL];
        $directRows = $connection->fetchAllAssociative($directSql, $parameters, $types);
        self::assertCount(count($directRows), $rows);
        foreach ($rows as $number => $row) {
            self::assertSame((int) $directRows[$number]['customer_id'], $row->customerId);
            self::assertSame((string) $directRows[$number]['total'], $row->total);
            self::assertSame((int) $directRows[$number]['payment_count'], $row->rows);
        }
        $generatedPlan = $connection->fetchAllAssociative('EXPLAIN '.$context['sql'], array_values($context['params']), array_values($context['types']));
        $directPlan = $connection->fetchAllAssociative('EXPLAIN '.$directSql, $parameters, $types);
        self::assertCount(1, $generatedPlan, 'Only one input table is read; no entity window or identifier subquery is needed.');
        self::assertCount(1, $directPlan);
        foreach (['type', 'key', 'Extra'] as $property) {
            self::assertSame($directPlan[0][$property], $generatedPlan[0][$property], 'Matching optimizer plan property: '.$property);
        }
        self::assertSame('aggregate_report_lookup', $generatedPlan[0]['key']);
    }

    /** Remove the database whose successful creation this instance recorded.
     * @return void
     * @throws \Doctrine\DBAL\Exception If MySQL cannot drop the owned database.
     */
    private function dropOwnedDatabase(): void
    {
        if ($this->ownsDatabase && $this->admin !== null && $this->databaseName !== null) {
            $this->admin->executeStatement('DROP DATABASE '.$this->admin->quoteIdentifier($this->databaseName));
            $this->ownsDatabase = false;
        }
        $this->admin?->close();
    }
}
