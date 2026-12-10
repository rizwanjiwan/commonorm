<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

/** Execute unified relationship contracts on explicitly opted-in, disposable MySQL databases. */
#[Group('mysql')]
class MySqlRelationshipScopeTest extends RelationshipScopeTest
{
    /** Administrative handle creates and drops only the database recorded by this instance. */
    private ?Connection $admin = null;
    /** Unique package-owned name; no application database is selected or migrated. */
    private ?string $databaseName = null;
    /** Permit cleanup only after this instance successfully creates its database. */
    private bool $ownsDatabase = false;

    /** Configure the isolated database before inherited tests generate their own model graph.
     * @return void
     * @throws \Exception If explicit test credentials or owned database creation fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test credentials to run isolated MySQL relationship-scope tests.'); }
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

    /** Remove only this test's owned database even when inherited SQL or assertions fail.
     * @return void
     * @throws \Exception If database or fixture cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Compare native results and access paths with a direct SQL version of the documented fetch query.
     * @return void
     * @throws \Exception If fixture seeding, fetching, or EXPLAIN fails.
     */
    public function testFetchQueryMatchesDirectSqlResultsAndPlan(): void
    {
        $manager = $this->buildFixture();
        $connection = $manager->getConnection();
        $connection->executeStatement('CREATE INDEX relationship_tenant_owner ON relationship_task (tenant_id, owner_id)');
        $task = $this->generated('entities\\Task');
        $user = $this->generated('entities\\User');
        $owner = $manager->getReference($user, 1);
        for ($id = 100; $id < 400; $id++) {
            $manager->persist((new $task())->setId($id)->setTenantId($id % 3 === 0 ? 1 : 2)->setLabel('Task '.$id)->setOwner($owner));
        }
        $manager->flush();
        $manager->clear();
        $class = $this->generated('query\\TaskQuery');
        $query = $class::create($manager)->filterByTenantId(1);
        $ownerScope = $query->useOwnerQuery()->asInnerJoin(fetch: true)->filterByActive();
        $ownerScope->useTeamQuery()->asInnerJoin(fetch: true)->filterByName('Support')->end();
        $ownerScope->end();
        $query->useReviewerQuery()->asLeftJoin(fetch: true)->end();
        $this->queries->clear();
        $rows = $query->orderById()->find();
        self::assertCount(1, $this->statements());
        $records = $this->queries->getRecords();
        $context = $records[0]->context;
        $direct = 'SELECT t.*, o.*, g.*, r.* FROM relationship_task t'
            .' INNER JOIN relationship_user o ON o.id = t.owner_id'
            .' INNER JOIN relationship_team g ON g.id = o.team_id'
            .' LEFT JOIN relationship_user r ON r.id = t.reviewer_id'
            .' WHERE t.tenant_id = :tenant AND o.is_active = :active AND g.name = :team ORDER BY t.id ASC';
        $parameters = ['tenant' => 1, 'active' => true, 'team' => 'Support'];
        $types = ['tenant' => Types::INTEGER, 'active' => Types::BOOLEAN, 'team' => Types::STRING];
        $idsSql = 'SELECT t.id FROM relationship_task t INNER JOIN relationship_user o ON o.id = t.owner_id'
            .' INNER JOIN relationship_team g ON g.id = o.team_id LEFT JOIN relationship_user r ON r.id = t.reviewer_id'
            .' WHERE t.tenant_id = :tenant AND o.is_active = :active AND g.name = :team ORDER BY t.id ASC';
        $expected = [];
        foreach ($connection->fetchFirstColumn($idsSql, $parameters, $types) as $id) { $expected[] = (int) $id; }
        self::assertSame($expected, $this->ids($rows));
        $generatedPlan = $connection->fetchAllAssociative('EXPLAIN '.$context['sql'], array_values($context['params']), array_values($context['types']));
        $directPlan = $connection->fetchAllAssociative('EXPLAIN '.$direct, $parameters, $types);
        self::assertCount(4, $generatedPlan, 'Only the task, owner, team, and reviewer participate; no identifier window is needed.');
        self::assertCount(count($directPlan), $generatedPlan);
        foreach ($directPlan as $number => $part) {
            foreach (['type', 'key', 'Extra'] as $property) {
                self::assertSame($part[$property], $generatedPlan[$number][$property], 'Matching join-plan property '.$property.'.');
            }
        }
    }

    /** Drop the database whose successful creation this instance recorded and release its admin handle.
     * @return void
     * @throws \Doctrine\DBAL\Exception If MySQL cannot drop the owned fixture database.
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
