<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use InvalidArgumentException;
use rizwanjiwan\commonorm\Import\ImportResult;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Imports Propel structure while leaving domain/application migration for a developer or agent. */
class ImportCommand extends Command
{
    private readonly Project $project;

    /** Retain the target project without loading Propel or opening a database.
     * @param Project $project Destination project.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; parent::__construct('propel:import'); }

    /** Declare the schema path and optional table-to-model name overrides.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Convert Propel schema.xml into editable standard Doctrine XML.')
            ->addArgument('schema', InputArgument::REQUIRED, 'Path to Propel schema.xml')
            ->addOption('rename', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'table:Model override; repeat for multiple models');
    }

    /** Import all source definitions and print the required baseline assumption.
     * @param InputInterface $input Parsed input.
     * @param OutputInterface $output Operator output.
     * @return int Symfony success code.
     * @throws \Exception If input features, model names, or destination files are invalid.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $configuration = $this->project->configuration();
        $names = [];
        foreach ($input->getOption('rename') as $rename) {
            $parts = explode(':', $rename, 2);
            if (count($parts) !== 2) { throw new InvalidArgumentException('Use --rename=table:Model.'); }
            $names[$parts[0]] = $parts[1];
        }
        $output->writeln(ImportResult::MIGRATION_NOTICE);
        $result = (new PropelImporter($configuration))->import((string) $input->getArgument('schema'), $configuration, $names);
        $output->writeln($result->tables.' tables, '.$result->columns.' columns, '.$result->enums.' ordinal enums imported. Run commonorm build next.');
        return Command::SUCCESS;
    }
}
