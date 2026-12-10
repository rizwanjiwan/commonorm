<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\ORM\Tools\Console\Command\SchemaTool\UpdateCommand;
use Doctrine\ORM\Tools\SchemaTool;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\MappingManifest;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Keeps Doctrine's update command consistent with commonorm's migration/schema provider. */
class UpdateSchemaCommand extends UpdateCommand
{
    private readonly Project $project;
    private readonly SchemaProvider $provider;

    /** Reuse Doctrine's existing command options and name.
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

    /** Reject stale release artifacts before Doctrine opens a manager or discovers metadata.
     * @param InputInterface $input Doctrine command options.
     * @param OutputInterface $output Console output.
     * @return int Native schema command status.
     * @throws \Exception If artifact verification, metadata loading, or schema execution fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        (new MappingManifest($this->project->configuration()))->assertFresh();
        return parent::execute($input, $output);
    }

    /** Dump SQL by default; execute only with Doctrine's explicit force option.
     * @param InputInterface $input Doctrine command options.
     * @param OutputInterface $output Console output.
     * @param SchemaTool $schemaTool Upstream tool supplied by Doctrine.
     * @param list<\Doctrine\ORM\Mapping\ClassMetadata> $metadatas Upstream mapped classes.
     * @param SymfonyStyle $ui Doctrine's console style.
     * @return int Symfony success code.
     * @throws \Exception If comparison or execution fails.
     */
    protected function executeSchemaCommand(InputInterface $input, OutputInterface $output, SchemaTool $schemaTool, array $metadatas, SymfonyStyle $ui): int
    {
        $sql = $this->provider->getUpdateSql();
        foreach ($this->provider->getNotices() as $notice) { $ui->getErrorStyle()->note($notice); }
        foreach ($sql as $statement) {
            if ($input->getOption('dump-sql') || !$input->getOption('force')) { $output->writeln($statement.';'); }
            if ($input->getOption('force')) { $this->project->getDefaultManager()->getConnection()->executeStatement($statement); }
        }
        return self::SUCCESS;
    }
}
