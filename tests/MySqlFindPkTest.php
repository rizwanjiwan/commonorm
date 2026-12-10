<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Run the same lookup contracts on opted-in MySQL databases, including its full unsigned BIGINT range. */
#[Group('mysql')]
class MySqlFindPkTest extends FindPkTest
{
    /** Administrative connection used only to create and drop this test's unique database. */
    private ?Connection $admin = null;
    /** Unique package-owned database, never a consuming application's database. */
    private ?string $databaseName = null;
    /** Permit cleanup only after successful creation of this test's database. */
    private bool $ownsDatabase = false;

    /** Configure the owned database before an inherited test builds its independent XML models.
     * @return void
     * @throws \Exception If explicit test credentials, database creation, or configuration fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL findPk tests.'); }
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

    /** Remove only the successfully created test database even if a lookup or persistence failed.
     * @return void
     * @throws \Exception If owned database cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Unsigned keys above PHP_INT_MAX must retain every digit through scalar and derived lookups.
     * @return void
     * @throws \Exception If fixture generation, persistence, hydration, or lookup fails.
     */
    public function testUnsignedBigintKeysAreNeverTruncated(): void
    {
        $id = '18446744073709551615';
        $manager = $this->buildFixture('bigint', true);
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
            $key = $name === 'Owner' ? $loaded->getKey() : ($name === 'Profile' ? $loaded->getOwnerId() : $loaded->getProfileId());
            self::assertSame($id, $key);
            self::assertSame($loaded, $repository->findPk($id));
            self::assertSame(1, $this->selectCount());
        }
    }

    /** Drop the database whose creation this instance recorded, then release its admin connection.
     * @return void
     * @throws \Doctrine\DBAL\Exception If the owned database cannot be removed.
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
