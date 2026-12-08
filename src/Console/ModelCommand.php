<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\Inflector\InflectorFactory;
use InvalidArgumentException;
use rizwanjiwan\commonorm\Generation\Files;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Creates a standard Doctrine XML starting point; columns remain explicit and editable. */
class ModelCommand extends Command
{
    private readonly Project $project;

    /** Retain the consuming project.
     * @param Project $project Project owning the new mapping.
     * @return void
     */
    public function __construct(Project $project) { $this->project = $project; parent::__construct('model:create'); }

    /** Declare model and optional physical table names.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Create a standard Doctrine XML entity mapping with an integer primary key.')
            ->addArgument('name', InputArgument::REQUIRED, 'Short PHP model name')
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Physical table name');
    }

    /** Write the editable mapping without overwriting an existing definition.
     * @param InputInterface $input Parsed input.
     * @param OutputInterface $output Operator output.
     * @return int Symfony success code.
     * @throws InvalidArgumentException If names are invalid or the mapping already exists.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $inflector = InflectorFactory::create()->build();
        $table = $input->getOption('table') ?? $inflector->pluralize($inflector->tableize($name));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) { throw new InvalidArgumentException('Model and table names must be identifiers.'); }
        $configuration = $this->project->configuration();
        $class = $configuration->namespace.'\\entities\\'.$name;
        $path = $configuration->mappingDirectory.'/'.str_replace('\\', '.', $class).'.dcm.xml';
        if (is_file($path)) { throw new InvalidArgumentException('Mapping already exists: '.$path); }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">'."\n"
            .'  <entity name="'.$class.'" table="'.$table.'" repository-class="'.$configuration->namespace.'\\repositories\\'.$name.'Repository">'."\n"
            .'    <id name="id" column="id" type="integer"><generator strategy="IDENTITY"/></id>'."\n"
            ."  </entity>\n</doctrine-mapping>\n";
        Files::write($path, $xml);
        $output->writeln('Created '.$path.'. Add fields and relationships, then run commonorm build.');
        return Command::SUCCESS;
    }
}
