<?php

declare(strict_types=1);

namespace <namespace>;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Generated schema migration. Review its SQL before applying it to a database. */
class <className> extends AbstractMigration
{
    /** Describe the database change for operators.
     * @return string Migration purpose; fill this in before deployment.
     */
    public function getDescription(): string
    {
        return '';
    }

    /** Queue forward SQL using Doctrine's native migration runner.
     * @param Schema $schema Schema before this migration.
     * @return void
     * @throws \Exception If SQL cannot be prepared or executed.
     */
    public function up(Schema $schema): void
    {
<up>
    }

    /** Queue reverse SQL; review whether reversing would discard application data.
     * @param Schema $schema Schema before reversal.
     * @return void
     * @throws \Exception If reversal cannot be prepared or executed.
     */
    public function down(Schema $schema): void
    {
<down>
    }<override>
}
