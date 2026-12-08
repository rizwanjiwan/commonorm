<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Provider\SchemaProvider as DoctrineSchemaProvider;
use Doctrine\Migrations\Tools\Console\ConsoleRunner as MigrationConsole;
use Doctrine\ORM\Tools\Console\ConsoleRunner as OrmConsole;
use rizwanjiwan\commonorm\Migration\ConfigurationLoader;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Application as SymfonyApplication;

/** One Symfony Console application containing native Doctrine commands and commonorm tooling. */
class Application
{
    /** Register all commands without eagerly loading configuration or opening a database.
     * @param string $root Consuming project root.
     * @param Project|null $project Explicit project for embedding or tests.
     * @param SchemaProvider|null $schemaProvider Explicit provider for additional platform implementations.
     * @return SymfonyApplication Standard Symfony console application.
     */
    public static function create(string $root, ?Project $project = null, ?SchemaProvider $schemaProvider = null): SymfonyApplication
    {
        $project ??= new Project($root);
        $application = new SymfonyApplication('commonorm', '0.1.0');
        OrmConsole::addCommands($application, $project);
        $provider = $schemaProvider ?? new SchemaProvider($project);
        $dependencies = DependencyFactory::fromEntityManager(new ConfigurationLoader($project), $project);
        $dependencies->setService(DoctrineSchemaProvider::class, $provider);
        $services = new \rizwanjiwan\commonorm\Migration\ServiceFactory($provider);
        $dependencies->setDefinition(\Doctrine\Migrations\Generator\DiffGenerator::class, [$services, 'createDiffGenerator']);
        $dependencies->setDefinition(\Doctrine\Migrations\Generator\Generator::class, [$services, 'createMigrationGenerator']);
        MigrationConsole::addCommands($application, $dependencies);
        // Replace only commands whose schema representation needs the same platform adaptations as migrations.
        $application->addCommands([
            new InitCommand($root), new BuildCommand($project), new ImportCommand($project), new ModelCommand($project),
            new CreateSchemaCommand($project, $provider), new UpdateSchemaCommand($project, $provider),
            new ValidateSchemaCommand($project, $provider), new FixturesCommand($project), new CreateFixtureCommand($project),
            new DataMigrationCommand($project, $dependencies),
            new BaselineCommand($dependencies, $provider),
        ]);
        return $application;
    }
}
