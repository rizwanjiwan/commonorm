<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/** PHP data migrations share Doctrine's connection, ordering, version history, and dry-run mode. */
abstract class DataMigration extends AbstractMigration
{
    private ?EntityManagerInterface $manager = null;
    private ?bool $dryRun = null;

    /** Receive execution settings from Doctrine's version-executing event.
     * @param EntityManagerInterface $manager Fresh manager on the runner's own connection.
     * @param bool $dryRun Whether all PHP writes must be skipped.
     * @return void
     */
    public function prepare(EntityManagerInterface $manager, bool $dryRun): void
    {
        $this->manager = $manager;
        $this->dryRun = $dryRun;
    }

    /** Run PHP data changes only during real migration execution.
     * @param Schema $schema Runner schema; use a preceding SQL migration for DDL.
     * @return void
     * @throws LogicException If the commonorm execution listener is missing.
     * @throws \Exception If the data operation or flush fails.
     */
    final public function up(Schema $schema): void
    {
        $this->assertPrepared();
        if (!$this->dryRun) { $this->migrateUp($this->manager); }
    }

    /** Run an explicitly implemented data rollback only during real execution.
     * @param Schema $schema Runner schema; data rollbacks do not infer lost user values.
     * @return void
     * @throws \Exception If execution is unprepared, irreversible, or the rollback fails.
     */
    final public function down(Schema $schema): void
    {
        $this->assertPrepared();
        if (!$this->dryRun) { $this->migrateDown($this->manager); }
    }

    /** Implement the forward data change using typed models on the runner's manager.
     * @param EntityManagerInterface $manager Fresh manager sharing the migration transaction.
     * @return void
     * @throws \Exception If the data change fails; Doctrine leaves this version pending.
     */
    abstract protected function migrateUp(EntityManagerInterface $manager): void;

    /** Reject rollback until a migration author supplies a safe inverse operation.
     * @param EntityManagerInterface $manager Runner-owned manager.
     * @return void
     * @throws \Doctrine\Migrations\Exception\IrreversibleMigration Always, unless overridden.
     */
    protected function migrateDown(EntityManagerInterface $manager): void { $this->throwIrreversibleMigrationException('This data migration has no declared inverse.'); }

    /** Fail closed when run outside the configured commonorm migration integration.
     * @return void
     * @throws LogicException If execution settings were never supplied.
     */
    private function assertPrepared(): void
    {
        if ($this->manager === null || $this->dryRun === null) { throw new LogicException('Run DataMigration through the configured commonorm migration CLI.'); }
    }
}
