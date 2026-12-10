<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Run the batch contracts on explicitly opted-in unique MySQL databases with native collations and BIGINTs. */
#[Group('mysql')]
class MySqlFindPksTest extends FindPksTest
{
    /** Administrative connection used only for this instance's isolated database. */
    private ?Connection $admin = null;
    /** Unique package-owned database name. */
    private ?string $databaseName = null;
    /** Authorize cleanup only after this instance successfully created its database. */
    private bool $ownsDatabase = false;

    /** Allocate a disposable database before inherited tests generate their independent fixture.
     * @return void
     * @throws \Exception If opted-in database creation or configuration fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL findPks tests.'); }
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

    /** Drop only this test's successfully created database, even after an assertion or lookup fails.
     * @return void
     * @throws \Exception If database cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Adjacent unsigned BIGINTs beyond PHP_INT_MAX retain every digit through both levels of derived identity.
     * @return void
     * @throws \Exception If generation, persistence, or lookup fails.
     */
    public function testUnsignedBigintBatchesPreserveAdjacentLargeKeys(): void
    {
        $manager = $this->buildFixture('bigint', true);
        $first = '18446744073709551615';
        $second = '18446744073709551614';
        $missing = '18446744073709551613';
        $this->saveRows($manager, [$first, $second]);
        foreach (['Account', 'AccountProfile', 'ProfileDetail'] as $name) {
            $manager->clear();
            $this->queries->clear();
            $class = $this->generated('entities\\'.$name);
            $lookup = $class::getRepository($manager)->findPks([$second, $missing, $first, '+0'.$first]);
            self::assertSame([$second, $missing, $first], $lookup->getRequestedIds());
            self::assertSame([$missing], $lookup->getMissingIds());
            self::assertInstanceOf($class, $lookup->get($first));
            self::assertInstanceOf($class, $lookup->get($second));
            self::assertNotSame($lookup->get($first), $lookup->get($second));
            self::assertSame($lookup->get($first), $lookup->get('+0'.$first));
            self::assertCount(1, $this->selectRecords());
        }
    }

    /** A collation alias in another chunk must still be rejected rather than cached as missing.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testCollationAliasAcrossChunksIsRejected(): void
    {
        $manager = $this->buildFixture('string');
        $this->saveRows($manager, ['account-a'], false);
        $class = $this->generated('entities\\Account');
        $ids = ['account-a'];
        for ($number = 1; $number < 900; $number++) { $ids[] = 'missing-'.$number; }
        $ids[] = 'ACCOUNT-A';
        $manager->clear();
        $this->queries->clear();
        try {
            $class::getRepository($manager)->findPks($ids);
            self::fail('Cross-chunk collation aliases must not become known absence.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('stored spelling', $exception->getMessage());
        }
        self::assertCount(3, $this->selectRecords());
        foreach ($this->selectRecords() as $record) { self::assertLessThanOrEqual(900, count($record->context['params'])); }
    }

    /** Drop the database whose successful creation this instance recorded and release its admin connection.
     * @return void
     * @throws \Doctrine\DBAL\Exception If owned-database cleanup fails.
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
