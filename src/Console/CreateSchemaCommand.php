<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\ORM\Tools\Console\Command\SchemaTool\CreateCommand;
use Doctrine\ORM\Tools\SchemaTool;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Extends Doctrine's create command so schema creation and migration diffs use identical adaptations. */
class CreateSchemaCommand extends CreateCommand
{
    private readonly Project $project;
    private readonly SchemaProvider $provider;

    /** Reuse Doctrine's command name, options, and manager-provider integration.
     * @param Project $project Consuming project.
     * @param SchemaProvider $provider Shared target schema provider.
     * @return void
     */
    public function __construct(Project $project, SchemaProvider $provider)
    {
        $this->project = $project;
        $this->provider = $provider;
        parent::__construct($project);
    }

    /** Dump or apply creation SQL for a new, empty database.
     * @param InputInterface $input Doctrine command options.
     * @param OutputInterface $output Console output.
     * @param SchemaTool $schemaTool Upstream tool supplied by Doctrine.
     * @param list<\Doctrine\ORM\Mapping\ClassMetadata> $metadatas Upstream mapped classes.
     * @param SymfonyStyle $ui Doctrine's console style.
     * @return int Symfony success code.
     * @throws \Exception If schema generation or DDL execution fails.
     */
    protected function executeSchemaCommand(InputInterface $input, OutputInterface $output, SchemaTool $schemaTool, array $metadatas, SymfonyStyle $ui): int
    {
        $connection = $this->project->getDefaultManager()->getConnection();
        $sql = $this->provider->createSchema()->toSql($connection->getDatabasePlatform());
        foreach ($this->provider->getNotices() as $notice) { $ui->getErrorStyle()->note($notice); }
        foreach ($sql as $statement) {
            if ($input->getOption('dump-sql')) { $output->writeln($statement.';'); }
            else { $connection->executeStatement($statement); }
        }
        return self::SUCCESS;
    }
}
