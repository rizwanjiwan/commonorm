<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\Migrations\DependencyFactory;
use rizwanjiwan\commonorm\Generation\Files;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Scaffolds a PHP data migration using Doctrine's own migration naming service. */
class DataMigrationCommand extends Command
{
    private readonly Project $project;
    private readonly DependencyFactory $dependencies;

    /** Retain lazy native migration services.
     * @param Project $project Consuming project.
     * @param DependencyFactory $dependencies Native Doctrine migration services.
     * @return void
     */
    public function __construct(Project $project, DependencyFactory $dependencies)
    {
        $this->project = $project;
        $this->dependencies = $dependencies;
        parent::__construct('migrations:generate-data');
        $this->setDescription('Generate a PHP data migration that honors Doctrine dry runs and version history.');
    }

    /** Create an editable data migration that fails until its author implements the data change.
     * @param InputInterface $input Parsed input.
     * @param OutputInterface $output Console output.
     * @return int Symfony success code.
     * @throws \Exception If migration naming or file creation fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $configuration = $this->project->configuration();
        $namespace = $configuration->namespace.'\\migrations';
        $class = $this->dependencies->getClassNameGenerator()->generateClassName($namespace);
        $name = substr($class, strrpos($class, '\\') + 1);
        $template = file_get_contents(dirname(__DIR__, 2).'/resources/data-migration.php.tpl');
        $path = $configuration->migrationDirectory.'/'.$name.'.php';
        if (is_file($path)) { throw new \LogicException('A migration with this timestamp already exists; generate the next version after the clock advances.'); }
        Files::write($path, strtr($template, ['<namespace>' => $namespace, '<className>' => $name]));
        $output->writeln('Created '.$path.'. Implement migrateUp() before executing it.');
        return Command::SUCCESS;
    }
}
