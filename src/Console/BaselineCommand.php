<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\VersionCommand;
use LogicException;
use rizwanjiwan\commonorm\Import\ImportResult;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Records a reviewed initial Doctrine version only after the existing mapped schema matches. */
class BaselineCommand extends Command
{
    private readonly DependencyFactory $dependencies;
    private readonly SchemaProvider $provider;

    /** Reuse native Doctrine version bookkeeping after a structural comparison.
     * @param DependencyFactory $dependencies Doctrine migration services.
     * @param SchemaProvider $provider Target physical schema.
     * @return void
     */
    public function __construct(DependencyFactory $dependencies, SchemaProvider $provider)
    {
        $this->dependencies = $dependencies;
        $this->provider = $provider;
        parent::__construct('propel:baseline');
    }

    /** Require an explicitly reviewed baseline migration class.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Mark one reviewed initial migration as applied after verifying the existing schema.')
            ->addArgument('version', InputArgument::REQUIRED, 'Fully qualified baseline migration class');
    }

    /** Verify structure and delegate the version write to Doctrine's own command.
     * @param InputInterface $input Reviewed version argument.
     * @param OutputInterface $output Operator output.
     * @return int Native version command result.
     * @throws LogicException If schemas differ or the named migration does not exist.
     * @throws \Exception If inspection or metadata storage fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(ImportResult::MIGRATION_NOTICE);
        $version = (string) $input->getArgument('version');
        if (!$this->dependencies->getMigrationRepository()->hasMigration($version)) { throw new LogicException('Unknown baseline migration '.$version.'.'); }
        $sql = $this->provider->getUpdateSql();
        if ($sql !== []) {
            foreach ($sql as $statement) { $output->writeln($statement.';'); }
            throw new LogicException('The existing schema differs from the imported schema. Resolve differences before recording a baseline.');
        }
        $arguments = new ArrayInput(['version' => $version, '--add' => true]);
        $arguments->setInteractive(false);
        $this->dependencies->getMetadataStorage()->ensureInitialized();
        return (new VersionCommand($this->dependencies))->run($arguments, $output);
    }
}
