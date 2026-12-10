<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Execute the same independent related-record contracts on explicitly opted-in MySQL databases. */
#[Group('mysql')]
class MySqlRelatedQueryTest extends RelatedQueryTest
{
    /** Administrative connection used only for this test instance's owned database. */
    private ?Connection $admin = null;
    /** Unique package-owned name; an application database is never selected or migrated. */
    private ?string $databaseName = null;
    /** Allow database deletion only after this instance successfully creates it. */
    private bool $ownsDatabase = false;

    /** Allocate the isolated database before inherited tests build their mappings and fixtures.
     * @return void
     * @throws \Exception If explicitly opted-in database creation or configuration fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL related-query tests.'); }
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

    /** Drop only the successfully created database, including after assertion or execution failures.
     * @return void
     * @throws \Exception If cleanup of the owned database fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Release the database whose successful creation this test recorded and close its admin handle.
     * @return void
     * @throws \Doctrine\DBAL\Exception If owned database cleanup fails.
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
