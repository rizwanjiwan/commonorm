<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Migration\ConfigurationLoader as DoctrineConfigurationLoader;
use rizwanjiwan\commonorm\Runtime\Project;

/** Lazy adapter for Doctrine's native migration configuration and generation services. */
class ConfigurationLoader implements DoctrineConfigurationLoader
{
    /** Native Doctrine version table; schema comparisons must preserve its execution history. */
    public const string VERSION_TABLE = 'doctrine_migration_versions';
    private readonly Project $project;

    /** Keep configuration loading independent from CLI construction and help output.
     * @param Project $project Consuming project.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; }

    /** Configure native migration discovery, templates, and platform transaction behavior.
     * @return Configuration Doctrine Migrations configuration.
     * @throws \Exception If project configuration cannot be loaded.
     */
    public function getConfiguration(): Configuration
    {
        $project = $this->project->configuration();
        $configuration = new Configuration();
        $configuration->addMigrationsDirectory($project->namespace.'\\migrations', $project->migrationDirectory);
        $configuration->setCustomTemplate(dirname(__DIR__, 2).'/resources/migration.php.tpl');
        $storage = new \Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration();
        $storage->setTableName(self::VERSION_TABLE);
        $configuration->setMetadataStorageConfiguration($storage);
        // MySQL DDL commits implicitly. Generated SQL migrations must not pretend to be transactional.
        $configuration->setTransactional(($project->connection['driver'] ?? '') !== 'pdo_mysql');
        return $configuration;
    }
}
