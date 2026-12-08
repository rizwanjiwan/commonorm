<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use InvalidArgumentException;
use rizwanjiwan\commonorm\Generation\Files;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Scaffolds a standard Doctrine fixture class for typed model construction. */
class CreateFixtureCommand extends Command
{
    private readonly Project $project;

    /** Retain the destination project.
     * @param Project $project Fixture project.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; parent::__construct('fixtures:create'); }

    /** Declare the short PHP fixture class name.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Create an editable standard Doctrine FixtureInterface implementation.')
            ->addArgument('name', InputArgument::REQUIRED, 'Short fixture class name');
    }

    /** Write the fixture scaffold without replacing an existing class.
     * @param InputInterface $input Parsed input.
     * @param OutputInterface $output Operator output.
     * @return int Symfony success code.
     * @throws InvalidArgumentException If the class name is invalid or already exists.
     * @throws \RuntimeException If the file cannot be written.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) { throw new InvalidArgumentException('Use a valid PHP fixture class name.'); }
        $configuration = $this->project->configuration();
        $path = $configuration->fixtureDirectory.'/'.$name.'.php';
        if (is_file($path)) { throw new InvalidArgumentException('Fixture already exists: '.$path); }
        $template = file_get_contents(dirname(__DIR__, 2).'/resources/fixture.php.tpl');
        Files::write($path, strtr($template, ['<namespace>' => $configuration->namespace.'\\fixtures', '<className>' => $name]));
        $output->writeln('Created '.$path.'. Populate load() using generated model setters.');
        return Command::SUCCESS;
    }
}
