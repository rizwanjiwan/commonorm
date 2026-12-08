<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Loads standard Doctrine fixtures in dependency order, appending unless purge is explicitly selected. */
class FixturesCommand extends Command
{
    private readonly Project $project;

    /** Retain the consuming project.
     * @param Project $project Fixture project.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; parent::__construct('fixtures:load'); }

    /** Declare the explicit destructive purge option.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Load standard Doctrine fixture classes; append by default.')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Delete mapped table data before loading fixtures.');
    }

    /** Delegate fixture discovery, ordering, transaction handling, and execution to Doctrine.
     * @param InputInterface $input Parsed input.
     * @param OutputInterface $output Console output.
     * @return int Symfony success code.
     * @throws \Exception If fixture discovery, purging, or execution fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $loader = new Loader();
        $loader->loadFromDirectory($this->project->configuration()->fixtureDirectory);
        $manager = $this->project->getDefaultManager();
        (new ORMExecutor($manager, new ORMPurger($manager)))->execute($loader->getFixtures(), !$input->getOption('purge'));
        $output->writeln(count($loader->getFixtures()).' Doctrine fixture classes loaded.');
        return Command::SUCCESS;
    }
}
