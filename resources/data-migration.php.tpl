<?php

declare(strict_types=1);

namespace <namespace>;

use Doctrine\ORM\EntityManagerInterface;
use rizwanjiwan\commonorm\Migration\DataMigration;

/** PHP data change ordered and recorded by Doctrine Migrations. */
class <className> extends DataMigration
{
    /** Describe the purpose of this data change.
     * @return string Operator-facing description.
     */
    public function getDescription(): string { return 'Describe the data change'; }

    /** Populate or update data after the required schema migrations have completed.
     * @param EntityManagerInterface $manager Fresh manager sharing the runner's connection and transaction.
     * @return void
     * @throws \Exception If the data change fails; the migration remains pending.
     */
    protected function migrateUp(EntityManagerInterface $manager): void
    {
        // Use GeneratedModel::getRepository($manager), its typed query, and named setters here.
        // Make retries preserve records already processed if the database cannot roll back the work.
        throw new \LogicException('Implement this data migration before executing it.');
    }
}
