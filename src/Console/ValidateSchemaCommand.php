<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\ORM\Tools\Console\Command\ValidateSchemaCommand as DoctrineValidateCommand;
use Doctrine\ORM\Tools\SchemaValidator;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\MappingManifest;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Retains Doctrine's mapping validation and compares the platform-adjusted physical schema. */
class ValidateSchemaCommand extends DoctrineValidateCommand
{
    private readonly Project $project;
    private readonly SchemaProvider $provider;

    /** Reuse upstream option declarations while supplying the shared physical schema provider.
     * @param Project $project Consuming project.
     * @param SchemaProvider $provider Shared schema provider.
     * @return void
     */
    public function __construct(Project $project, SchemaProvider $provider)
    {
        $this->project = $project;
        $this->provider = $provider;
        parent::__construct($project);
    }

    /** Check artifact freshness, mappings, and database synchronization using Doctrine's error codes.
     * @param InputInterface $input Upstream validation options.
     * @param OutputInterface $output Console output.
     * @return int Zero on success, one for mapping errors, two for schema differences, or their sum.
     * @throws \Exception If metadata loading or schema inspection fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        (new MappingManifest($this->project->configuration()))->assertFresh();
        $status = 0;
        if (!$input->getOption('skip-mapping')) {
            $errors = (new SchemaValidator($this->getEntityManager($input), !$input->getOption('skip-property-types')))->validateMapping();
            foreach ($errors as $class => $messages) {
                foreach ($messages as $message) { $output->writeln($class.': '.$message); }
            }
            if ($errors !== []) { $status++; }
        }
        if (!$input->getOption('skip-sync')) {
            $sql = $this->provider->getUpdateSql();
            if ($sql !== []) {
                $status += 2;
                $output->writeln('Database schema differs from the mappings.');
                if ($output->isVerbose()) { foreach ($sql as $statement) { $output->writeln($statement.';'); } }
            }
        }
        if ($status === 0) { $output->writeln('Requested mapping and schema checks passed.'); }
        return $status;
    }
}
