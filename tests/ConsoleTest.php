<?php

declare(strict_types=1);

namespace Tests;

use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Tester\CommandTester;

/** Runs the real Symfony/Doctrine command interface against an isolated consuming project. */
class ConsoleTest extends PackageTestCase
{
    private SymfonyApplication $application;

    /** Construct the CLI and a small editable standard Doctrine mapping.
     * @return void
     * @throws \Exception If project setup fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->application = Application::create($this->configuration->root, $this->project);
        $this->command('init', ['--namespace' => $this->configuration->namespace]);
        $this->command('model:create', ['name' => 'Widget']);
        $path = glob($this->configuration->mappingDirectory.'/*.dcm.xml')[0];
        file_put_contents($path, str_replace('</entity>', '<field name="name" column="name" type="string" length="80" nullable="false"/></entity>', file_get_contents($path)));
        $this->command('build');
    }

    /** Standard help/list registration must work with no configuration or database.
     * @return void
     */
    public function testCommandsShareOneInterfaceWithoutEagerBootstrap(): void
    {
        $application = Application::create($this->configuration->root.'/missing');
        foreach (['init', 'build', 'propel:import', 'model:create', 'orm:info', 'orm:validate-schema', 'migrations:diff', 'migrations:migrate', 'fixtures:load'] as $name) {
            self::assertSame($name, $application->find($name)->getName());
        }
        self::assertSame(0, $this->command('build', ['--check' => true])->getStatusCode());
    }

    /** Doctrine schema creation/validation use the same schema and preserve unrelated tables.
     * @return void
     * @throws \Exception If command execution fails.
     */
    public function testSchemaLifecycleAndUnmanagedTables(): void
    {
        $this->command('orm:schema-tool:create');
        $connection = $this->project->getDefaultManager()->getConnection();
        $connection->executeStatement('CREATE TABLE legacy_audit (id INTEGER PRIMARY KEY)');
        self::assertSame(0, $this->command('orm:validate-schema')->getStatusCode());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $this->command('migrations:diff', ['--allow-empty-diff' => true]);
        self::assertCount(0, glob($this->configuration->migrationDirectory.'/*.php'), 'Unmanaged tables must not create migration differences.');
        self::assertSame('legacy_audit', $connection->fetchOne("SELECT name FROM sqlite_master WHERE name = 'legacy_audit'"));
    }

    /** Native schema migrations create and reverse an actual database table.
     * @return void
     * @throws \Exception If diffing or migration execution fails.
     */
    public function testNativeMigrationRoundTrip(): void
    {
        $this->command('migrations:diff', ['--from-empty-schema' => true]);
        self::assertCount(1, glob($this->configuration->migrationDirectory.'/*.php'));
        $this->command('migrations:migrate');
        $connection = $this->project->getDefaultManager()->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $this->command('migrations:diff', ['--allow-empty-diff' => true]);
        self::assertCount(1, glob($this->configuration->migrationDirectory.'/*.php'), 'An unchanged database must not generate a migration that drops migration history.');
        $this->command('migrations:migrate', ['version' => '0']);
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE name = 'widgets'"));
    }

    /** PHP data migrations skip application writes in dry runs and execute only once normally.
     * @return void
     * @throws \Exception If generation or execution fails.
     */
    public function testDataMigrationHonorsDryRunAndVersionHistory(): void
    {
        $this->command('orm:schema-tool:create');
        $this->command('migrations:generate-data');
        $path = glob($this->configuration->migrationDirectory.'/*.php')[0];
        $class = '\\'.$this->generated('entities\\Widget');
        $code = '$model = (new '.$class.'())->setName(\'seeded\'); $manager->persist($model); $manager->flush();';
        file_put_contents($path, str_replace("throw new \\LogicException('Implement this data migration before executing it.');", $code, file_get_contents($path)));
        $this->command('migrations:migrate', ['--dry-run' => true]);
        $connection = $this->project->getDefaultManager()->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        $this->command('migrations:migrate');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        $this->command('migrations:migrate');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
    }

    /** A PHP failure rolls back both data and the migration version on the shared connection.
     * @return void
     * @throws \Exception If setup fails.
     */
    public function testFailedDataMigrationRollsBackAndRemainsPending(): void
    {
        $this->command('orm:schema-tool:create');
        $this->command('migrations:generate-data');
        $path = glob($this->configuration->migrationDirectory.'/*.php')[0];
        $class = '\\'.$this->generated('entities\\Widget');
        $code = '$model = (new '.$class.'())->setName(\'rolled back\'); $manager->persist($model); $manager->flush(); throw new \\RuntimeException(\'Expected data failure\');';
        file_put_contents($path, str_replace("throw new \\LogicException('Implement this data migration before executing it.');", $code, file_get_contents($path)));
        try {
            $this->command('migrations:migrate');
            self::fail('The failing data operation must propagate its exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Expected data failure', $exception->getMessage());
        }
        $connection = $this->project->getDefaultManager()->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
    }

    /** Standard Doctrine fixtures append by default, using generated models without Propel.
     * @return void
     * @throws \Exception If fixture loading fails.
     */
    public function testDoctrineFixtureLoading(): void
    {
        $this->command('orm:schema-tool:create');
        $class = '\\'.$this->generated('entities\\Widget');
        $this->command('fixtures:create', ['name' => 'WidgetFixture']);
        $path = $this->configuration->fixtureDirectory.'/WidgetFixture.php';
        $code = '$manager->persist((new '.$class.'())->setName("fixture")); $manager->flush();';
        file_put_contents($path, str_replace("throw new \\LogicException('Implement this fixture before loading it.');", $code, file_get_contents($path)));
        $this->command('fixtures:load');
        $this->command('fixtures:load');
        $connection = $this->project->getDefaultManager()->getConnection();
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        $this->command('fixtures:load', ['--purge' => true]);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
    }

    /** Existing rows remain intact while a matching imported schema gets an initial version record.
     * @return void
     * @throws \Exception If baseline generation or recording fails.
     */
    public function testBaselineRecordsVersionWithoutReplayingSchemaSql(): void
    {
        $this->command('orm:schema-tool:create');
        $connection = $this->project->getDefaultManager()->getConnection();
        $connection->executeStatement('INSERT INTO widgets (name) VALUES (?)', ['existing data']);
        $this->command('migrations:diff', ['--from-empty-schema' => true]);
        $path = glob($this->configuration->migrationDirectory.'/*.php')[0];
        $version = $this->configuration->namespace.'\\migrations\\'.basename($path, '.php');
        $tester = $this->command('propel:baseline', ['version' => $version]);
        self::assertStringContainsString('ALL Propel migrations', $tester->getDisplay());
        self::assertSame('existing data', $connection->fetchOne('SELECT name FROM widgets'));
        self::assertSame($version, $connection->fetchOne('SELECT version FROM doctrine_migration_versions'));
    }

    /** Schema drift prevents baseline recording and is never applied as an automatic repair.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    public function testBaselineRefusesSchemaDrift(): void
    {
        $this->command('orm:schema-tool:create');
        $connection = $this->project->getDefaultManager()->getConnection();
        $connection->executeStatement('ALTER TABLE widgets ADD COLUMN unexpected VARCHAR(30)');
        $this->command('migrations:diff', ['--from-empty-schema' => true]);
        $path = glob($this->configuration->migrationDirectory.'/*.php')[0];
        $version = $this->configuration->namespace.'\\migrations\\'.basename($path, '.php');
        try {
            $this->command('propel:baseline', ['version' => $version]);
            self::fail('Schema drift must block baseline recording.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('differs', $exception->getMessage());
        }
        $connection->executeStatement('INSERT INTO widgets (name, unexpected) VALUES (?, ?)', ['retained', 'still present']);
        self::assertSame('still present', $connection->fetchOne('SELECT unexpected FROM widgets'));
        self::assertFalse($connection->fetchOne("SELECT name FROM sqlite_master WHERE name = 'doctrine_migration_versions'"));
    }

    /** Exercise native commands through Symfony's own test harness.
     * @param string $name Registered command name.
     * @param array<string, mixed> $arguments Symfony command argument/option payload.
     * @return CommandTester Completed tester for output and status assertions.
     * @throws \Exception If the command fails.
     */
    private function command(string $name, array $arguments = []): CommandTester
    {
        // Each CLI invocation has a fresh native dependency factory and migration-file discovery cache.
        $this->application = Application::create($this->configuration->root, $this->project);
        $tester = new CommandTester($this->application->find($name));
        $status = $tester->execute($arguments, ['interactive' => false]);
        self::assertSame(0, $status, $tester->getDisplay());
        return $tester;
    }
}
