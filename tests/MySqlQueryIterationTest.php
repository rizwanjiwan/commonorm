<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Run iteration contracts on explicitly opted-in, disposable MySQL databases with native key types. */
#[Group('mysql')]
class MySqlQueryIterationTest extends QueryIterationTest
{
    /** Administrative handle used only to create and remove this test's database. */
    private ?Connection $admin = null;
    /** Unique package-owned name, never a consuming application's database. */
    private ?string $databaseName = null;
    /** Cleanup is allowed only after successful creation by this instance. */
    private bool $ownsDatabase = false;

    /** Configure an owned database before inherited tests generate their independent fixture models.
     * @return void
     * @throws \Exception If explicit test credentials or database creation fail.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL iteration tests.'); }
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

    /** Remove only the successfully created database even after inherited assertions or SQL fail.
     * @return void
     * @throws \Exception If owned database or fixture cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Unsigned BIGINT values beyond PHP_INT_MAX must remain exact across separate cursor queries.
     * SQLite cannot store these unsigned integer values exactly, so this contract uses native MySQL.
     * @return void
     * @throws \Exception If fixture persistence, key conversion, or cursor traversal fails.
     */
    public function testUnsignedBigintCursorsKeepAllDigits(): void
    {
        $manager = $this->buildFixture(Types::BIGINT);
        $manager->getConnection()->executeStatement('ALTER TABLE iteration_reportrow MODIFY id BIGINT UNSIGNED NOT NULL');
        $class = $this->generated('entities\\ReportRow');
        $owner = $this->generated('entities\\Owner');
        foreach (['9223372036854775808', '9223372036854775809', '18446744073709551615'] as $id) {
            $manager->persist((new $class())->setId($id)->setTenantId(3)->setLabel('Large key')->setBucket(1)
                ->setCreatedAt(new DateTimeImmutable('2026-01-01'))->setOwner($manager->getReference($owner, 101)));
        }
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $query = $this->generated('query\\ReportRowQuery');
        $ids = [];
        foreach ($query::create($manager)->filterByTenantId(3)->batches(1) as $rows) {
            $ids[] = $rows[0]->getId();
            $manager->clear();
        }
        self::assertSame(['9223372036854775808', '9223372036854775809', '18446744073709551615'], $ids);
        $this->assertSelectShape(3, 2);
    }

    /** Early release frees a native unbuffered result so the same connection can issue another query.
     * @return void
     * @throws \Exception If native driver configuration, first hydration, or subsequent SQL fails.
     */
    public function testUnbufferedStreamingReleasesNativeResultOnEarlyExit(): void
    {
        $manager = $this->buildFixture();
        $manager->getConnection()->getNativeConnection()->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
        $class = $this->generated('query\\ReportRowQuery');
        $query = $class::create($manager)->filterByTenantId(1)->orderById();
        $iterator = $query->iterate();
        $iterator->rewind();
        self::assertSame(0, $iterator->current()->getId());
        unset($iterator);
        self::assertSame(5, $query->count(), 'A live unbuffered result would reject this second SELECT.');
        self::assertCount(2, $this->statements());
    }

    /** Drop only the unique database recorded by this test and release its administrative connection.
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
