<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Platform;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform as DoctrineSqlitePlatform;
use Doctrine\DBAL\Schema\Schema;

/** Explicit SQLite testing adaptations; they never rewrite the editable MySQL definitions. */
class SqlitePlatform implements PlatformInterface
{
    /** Match SQLite through DBAL's platform contract.
     * @param AbstractPlatform $platform Selected platform.
     * @return bool Whether SQLite is selected.
     */
    public function supports(AbstractPlatform $platform): bool { return $platform instanceof DoctrineSqlitePlatform; }

    /** Qualify index names and report features SQLite cannot represent exactly.
     * @param Schema $schema Target schema used for SQLite creation and migration comparison.
     * @return list<string> Explicit changes to index and composite-key behavior.
     */
    public function prepareSchema(Schema $schema): array
    {
        $notices = [];
        foreach ($schema->getTables() as $table) {
            foreach ($table->getIndexes() as $index) {
                if (!$index->isPrimary()) {
                    $name = $table->getName().'__'.$index->getName();
                    if (!str_starts_with($index->getName(), $table->getName().'__')) {
                        $table->renameIndex($index->getName(), $name);
                    }
                    $index = $table->getIndex($name);
                    if ($index->hasFlag('fulltext')) {
                        $index->removeFlag('fulltext');
                        $notices[] = 'SQLite uses an ordinary index for MySQL FULLTEXT index '.$table->getName().'.'.$index->getName().'.';
                    }
                }
            }
            $key = $table->getPrimaryKey();
            if ($key !== null && count($key->getColumns()) > 1) {
                foreach ($table->getColumns() as $column) {
                    if ($column->getAutoincrement()) {
                        $column->setAutoincrement(false);
                        $notices[] = 'SQLite cannot auto-increment composite key '.$table->getName().'.'.$column->getName().'; provide that identifier explicitly in SQLite fixtures.';
                    }
                }
            }
        }
        return $notices;
    }
}
