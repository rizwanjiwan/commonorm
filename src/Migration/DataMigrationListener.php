<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\Migrations\Event\MigrationsVersionEventArgs;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Injects the runner's connection and dry-run flag before a PHP data migration can write. */
class DataMigrationListener
{
    private readonly Project $project;

    /** Retain the configured project without opening its connection.
     * @param Project $project CLI project bootstrap.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; }

    /** Prepare a fresh identity map for each data migration, including dry-run execution.
     * @param MigrationsVersionEventArgs $event Doctrine's version execution context.
     * @return void
     * @throws \Exception If manager configuration fails before the version starts.
     */
    public function onMigrationsVersionExecuting(MigrationsVersionEventArgs $event): void
    {
        $migration = $event->getPlan()->getMigration();
        if ($migration instanceof DataMigration) {
            $manager = $this->project->createManager($event->getConnection());
            Scope::useManager($manager);
            $migration->prepare($manager, $event->getMigratorConfiguration()->isDryRun());
        }
    }

    /** Restore the CLI's manager scope after a completed data migration.
     * @param MigrationsVersionEventArgs $event Completed migration context.
     * @return void
     * @throws \Exception If the original project manager is unavailable.
     */
    public function onMigrationsVersionExecuted(MigrationsVersionEventArgs $event): void
    {
        if ($event->getPlan()->getMigration() instanceof DataMigration) {
            $manager = $this->project->getDefaultManager();
            $manager->clear();
            Scope::useManager($manager);
        }
    }
}
