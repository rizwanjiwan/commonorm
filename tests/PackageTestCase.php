<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Every package test owns an independent project, PHP namespace, and database. */
abstract class PackageTestCase extends TestCase
{
    protected Configuration $configuration;
    protected Project $project;

    /** Allocate a unique fixture project independent of any consuming application.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $suffix = bin2hex(random_bytes(6));
        $root = sys_get_temp_dir().'/commonorm-test-'.$suffix;
        mkdir($root, 0775, true);
        $this->configuration = new Configuration($root, 'Tests\\Generated\\P'.$suffix);
        $this->project = new Project($root, $this->configuration);
    }

    /** Release scope state and remove only this test's temporary project.
     * @return void
     */
    protected function tearDown(): void
    {
        Scope::reset();
        $this->removeDirectory($this->configuration->root);
        parent::tearDown();
    }

    /** Import the independent 60-table Propel reference fixture and generate its public API.
     * @return void
     * @throws \Exception If import or generation fails.
     */
    protected function buildReference(): void
    {
        (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/reference.schema.xml', $this->configuration);
        (new Generator($this->configuration))->build();
    }

    /** Create an owned SQLite schema from the package's public schema provider.
     * @return EntityManagerInterface Native manager for this fixture project.
     * @throws \Exception If schema creation fails.
     */
    protected function createSchema(): EntityManagerInterface
    {
        $manager = $this->project->getDefaultManager();
        $schema = (new SchemaProvider($this->project))->createSchema();
        foreach ($schema->toSql($manager->getConnection()->getDatabasePlatform()) as $sql) {
            $manager->getConnection()->executeStatement($sql);
        }
        return $manager;
    }

    /** Resolve a generated model or query class from this test's isolated namespace.
     * @param string $suffix Relative generated class, such as entities\User.
     * @return class-string Fully qualified generated class.
     */
    protected function generated(string $suffix): string { return $this->configuration->namespace.'\\'.$suffix; }

    /** Delete this test's owned files without shell commands or callback-based array operations.
     * @param string $path Owned temporary directory.
     * @return void
     */
    private function removeDirectory(string $path): void
    {
        if (is_dir($path)) {
            foreach (new \DirectoryIterator($path) as $entry) {
                if (!$entry->isDot()) {
                    if ($entry->isDir() && !$entry->isLink()) { $this->removeDirectory($entry->getPathname()); }
                    else { unlink($entry->getPathname()); }
                }
            }
            rmdir($path);
        }
    }
}
