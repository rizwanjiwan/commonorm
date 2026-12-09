<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Run the shared bulk-deletion contracts on an explicitly opted-in, package-owned MySQL database. */
#[Group('mysql')]
class MySqlBulkDeleteTest extends BulkDeleteTest
{
    /** Administrative connection used only to create and drop this test's unique database. */
    private ?Connection $admin = null;
    /** Unique package database name, never a consuming application's database. */
    private ?string $databaseName = null;
    /** Allow cleanup only after this instance successfully created its own database. */
    private bool $ownsDatabase = false;

    /** Allocate the owned database before an inherited test generates its independent models.
     * @return void
     * @throws \Exception If explicit test credentials, database creation, or configuration fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL bulk-deletion tests.'); }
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

    /** Drop only the successfully created package database even when a bulk operation failed.
     * @return void
     * @throws \Exception If owned-database cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Release the unique database recorded by this test instance and close its admin connection.
     * @return void
     * @throws \Doctrine\DBAL\Exception If the owned database cannot be dropped.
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
