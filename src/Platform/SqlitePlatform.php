<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Platform;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform as DoctrineSqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use LogicException;

/** Adapt physical SQLite schemas while preserving the editable mapping and complete ORM identifiers. */
class SqlitePlatform implements PlatformInterface
{
    /** Stable table-qualified index retaining the original composite identifier for foreign-key references. */
    private const string COMPOSITE_IDENTIFIER_INDEX = 'commonorm_identifier';

    /** Match SQLite through DBAL's platform contract.
     * @param AbstractPlatform $platform Selected platform.
     * @return bool Whether SQLite is selected.
     */
    public function supports(AbstractPlatform $platform): bool { return $platform instanceof DoctrineSqlitePlatform; }

    /** Qualify indexes and give generated composite components SQLite's native integer identity storage.
     * The physical primary key becomes the generated integer. A unique index retains the original
     * identifier columns in order. Doctrine metadata continues to require the complete identifier.
     * AUTOINCREMENT prevents automatic reuse of committed IDs after deletion; INTEGER PRIMARY KEY
     * supplies generation itself. The generated component becomes globally unique. Reused existing
     * IDs must be resolved before applying the reviewed migration; unsupported generated types fail.
     * @param Schema $schema Target schema used for SQLite creation and migration comparison.
     * @return list<string> Explicit changes to index and composite-key behavior.
     * @throws LogicException If generated components or a conflicting index cannot be represented safely.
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
                $identifierColumns = $key->getColumns();
                $generated = null;
                foreach ($identifierColumns as $name) {
                    $column = $table->getColumn($name);
                    if ($column->getAutoincrement()) {
                        if ($generated !== null) { throw new LogicException('SQLite supports one generated integer component per composite identifier: '.$table->getName().'.'); }
                        $generated = $column;
                    }
                }
                if ($generated !== null) {
                    $type = $generated->getType();
                    if (!$type instanceof IntegerType && !$type instanceof SmallIntType && !$type instanceof BigIntType) {
                        throw new LogicException('SQLite requires an integer generated identifier component: '.$table->getName().'.'.$generated->getName().'.');
                    }
                    $hasIdentifierIndex = false;
                    foreach ($table->getIndexes() as $index) {
                        if (!$index->isPrimary() && $index->isUnique() && !$index->hasOption('where') && $index->getColumns() === $identifierColumns) {
                            $hasIdentifierIndex = true;
                        }
                    }
                    foreach ($table->getUniqueConstraints() as $constraint) {
                        if ($constraint->getColumns() === $identifierColumns) { $hasIdentifierIndex = true; }
                    }
                    if (!$hasIdentifierIndex) {
                        $name = $table->getName().'__'.self::COMPOSITE_IDENTIFIER_INDEX;
                        if ($table->hasIndex($name) || $table->hasUniqueConstraint($name)) {
                            throw new LogicException('SQLite composite identifier index name conflicts: '.$name.'.');
                        }
                        $table->addUniqueIndex($identifierColumns, $name);
                    }
                    // Keep every identifier column required after replacing the physical primary key.
                    foreach ($identifierColumns as $name) { $table->getColumn($name)->setNotnull(true); }
                    $table->dropPrimaryKey();
                    $table->setPrimaryKey([$generated->getName()]);
                    $notices[] = 'SQLite uses INTEGER PRIMARY KEY AUTOINCREMENT for '.$table->getName().'.'.$generated->getName()
                        .'; id generation requires the integer primary key, AUTOINCREMENT prevents automatic reuse of committed IDs, '
                        .'and a unique constraint retains the complete ORM identifier ('.implode(', ', $identifierColumns).').';
                }
            }
        }
        return $notices;
    }
}
