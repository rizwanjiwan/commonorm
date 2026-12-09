<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use Symfony\Component\Console\Tester\CommandTester;

/** Run native contracts against retained Propel 2.0.1 SQL; this proves generator compatibility only. */
#[Group('mysql')]
class LegacySchemaMySqlTest extends MySqlTest
{
    /** Populate this test's already allocated empty database using the independently retained statements.
     * @return EntityManagerInterface Manager connected only to the uniquely owned test database.
     * @throws \Exception If fixture decoding or native DDL execution fails.
     */
    protected function createSchema(): EntityManagerInterface
    {
        $manager = $this->project->getDefaultManager();
        $statements = json_decode(file_get_contents(__DIR__.'/Fixtures/propel/reference.mysql.statements.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($statements as $statement) { $manager->getConnection()->executeStatement($statement); }
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT @@FOREIGN_KEY_CHECKS'));
        return $manager;
    }

    /** Matching independent SQL can be baselined without altering its tables or timestamp defaults.
     * @return void
     * @throws \Exception If comparison, migration generation, or baseline bookkeeping fails.
     */
    public function testIndependentSchemaCanBeBaselinedWithoutAlterations(): void
    {
        $provider = new SchemaProvider($this->project);
        self::assertSame([], $provider->getUpdateSql());
        $connection = $this->project->getDefaultManager()->getConnection();
        $before = $connection->fetchAssociative('SHOW CREATE TABLE users');
        mkdir($this->configuration->migrationDirectory, 0775, true);
        $diff = new CommandTester(Application::create($this->configuration->root, $this->project)->find('migrations:diff'));
        self::assertSame(0, $diff->execute(['--from-empty-schema' => true], ['interactive' => false]), $diff->getDisplay());
        $files = glob($this->configuration->migrationDirectory.'/*.php');
        self::assertCount(1, $files);
        $version = $this->configuration->namespace.'\\migrations\\'.basename($files[0], '.php');
        $baseline = new CommandTester(Application::create($this->configuration->root, $this->project)->find('propel:baseline'));
        self::assertSame(0, $baseline->execute(['version' => $version], ['interactive' => false]), $baseline->getDisplay());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
        self::assertSame($before, $connection->fetchAssociative('SHOW CREATE TABLE users'));
        self::assertSame([], $provider->getUpdateSql());
    }

    /** Explicit default and derived-index expectations come from retained Propel 2.0.1 output.
     * These expectations establish generator agreement, not the definitions created by older migrations.
     * @return void
     * @throws \Exception If target schema metadata cannot be inspected.
     */
    public function testExplicitDefaultsAndDerivedIndexesMatchPropelGenerator(): void
    {
        $target = (new SchemaProvider($this->project))->createSchema();
        self::assertSame('CURRENT_TIMESTAMP', $target->getTable('users')->getColumn('created')->getDefault());
        self::assertSame('CURRENT_TIMESTAMP', $target->getTable('users')->getColumn('updated')->getDefault());
        self::assertSame(['physical_folder_id'], $target->getTable('users')->getIndex('users_fi_bc2d81')->getColumns());
        self::assertSame(['file_id'], $target->getTable('activity_stream')->getIndex('activity_stream_fi_568a7d')->getColumns());
    }
}
