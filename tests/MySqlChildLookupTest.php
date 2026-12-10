<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Run child-batch contracts on explicitly opted-in, unique MySQL databases with native key behavior. */
#[Group('mysql')]
class MySqlChildLookupTest extends ChildLookupTest
{
    /** Administrative connection used only for this instance's package-owned database. */
    private ?Connection $admin = null;
    /** Unique package database name, never an application database. */
    private ?string $databaseName = null;
    /** Permit cleanup only after this instance successfully creates its database. */
    private bool $ownsDatabase = false;

    /** Allocate an isolated database before inherited tests build their independent mappings.
     * @return void
     * @throws \Exception If opted-in database creation or configuration fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL child lookup tests.'); }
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

    /** Drop only this test's successfully created database, even after lookup or assertion failures.
     * @return void
     * @throws \Exception If database cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Adjacent unsigned BIGINT owner keys beyond PHP_INT_MAX retain every digit through derived targets.
     * @return void
     * @throws \Exception If generation, persistence, or lookup fails.
     */
    public function testUnsignedBigintOwnersAndDerivedTargets(): void
    {
        $manager = $this->buildFixture('bigint', true);
        $first = '18446744073709551615';
        $second = '18446744073709551614';
        $missing = '18446744073709551613';
        [$firstOwner, $secondOwner] = $this->saveOwners($manager, [$first, $second]);
        $class = $this->generated('entities\\Child');
        $profileClass = $this->generated('entities\\Profile');
        $profileChild = $this->generated('entities\\ProfileChild');
        foreach ([$firstOwner, $secondOwner] as $number => $owner) {
            $manager->persist((new $class())->setId($number + 1)->setOwner($owner)->setLabel('Child'));
            $profile = (new $profileClass())->setOwner($owner);
            $manager->persist($profile);
            $manager->flush();
            $manager->persist((new $profileChild())->setId($number + 1)->setProfile($profile));
        }
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $lookup = $class::getRepository($manager)->findByOwnerIds([$second, $missing, $first, '+0'.$first]);
        $derived = $profileChild::getRepository($manager)->findByProfileIds([$second, $missing, $first, '+0'.$first]);
        foreach ([$lookup, $derived] as $batch) {
            self::assertSame([$second, $missing, $first], $batch->getRequestedIds());
            self::assertSame([$missing], $batch->getEmptyIds());
            self::assertSame([1], $this->childIds($batch->get($first)));
            self::assertSame([2], $this->childIds($batch->get($second)));
            self::assertSame($batch->get($first), $batch->get('+0'.$first));
        }
        self::assertCount(2, $this->selectRecords());
    }

    /** A matched collation alias in a later chunk cannot silently become an empty owner list.
     * @return void
     * @throws \Exception If fixture creation, persistence, or lookup fails.
     */
    public function testCollationAliasAcrossChunks(): void
    {
        $manager = $this->buildFixture('string');
        [$owner] = $this->saveOwners($manager, ['owner-a']);
        $class = $this->generated('entities\\Child');
        $manager->persist((new $class())->setId(1)->setOwner($owner)->setLabel('Child'));
        $manager->flush();
        $manager->clear();
        $ids = ['owner-a'];
        for ($number = 1; $number < 900; $number++) { $ids[] = 'missing-'.$number; }
        $ids[] = 'OWNER-A';
        $this->queries->clear();
        try {
            $class::getRepository($manager)->findByOwnerIds($ids);
            self::fail('Matched aliases in later chunks must be rejected.');
        } catch (\InvalidArgumentException $exception) { self::assertStringContainsString('stored spelling', $exception->getMessage()); }
        self::assertCount(3, $this->selectRecords());
        foreach ($this->selectRecords() as $record) { self::assertLessThanOrEqual(900, count($record->context['params'])); }
    }

    /** Remove the database whose creation this test recorded and release the administrative connection.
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
