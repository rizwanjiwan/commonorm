<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Generates the explicit model API and portable runtime summary from standard Doctrine XML. */
class BuildCommand extends Command
{
    private readonly Project $project;

    /** Retain a lazy project so registration needs no database.
     * @param Project $project Consuming project.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; parent::__construct('build'); }

    /** Declare the nonmutating CI check option.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Generate model/query/repository bases and the mapping manifest; preserve concrete classes.')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Fail if generated output is missing or stale; write nothing.');
    }

    /** Run the deterministic generator and report freshness.
     * @param InputInterface $input Parsed input.
     * @param OutputInterface $output Console output.
     * @return int Failure only for stale output in check mode.
     * @throws \Exception If mappings or generated files are invalid.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $check = $input->getOption('check') === true;
        $result = (new Generator($this->project->configuration()))->build($check);
        $output->writeln((string) $result->models.' models; '.count($result->changedPaths).' files '.($check ? 'need generation.' : 'generated.'));
        return $check && $result->changedPaths !== [] ? Command::FAILURE : Command::SUCCESS;
    }
}
