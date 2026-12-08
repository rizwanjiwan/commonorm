<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Import;

/** Completed schema import counts and the migration assumption that must reach the operator. */
class ImportResult
{
    public const string MIGRATION_NOTICE = 'Import assumes ALL Propel migrations have already been applied. Keep their history; commonorm starts from that existing schema and must not replay those migrations.';
    public readonly int $tables;
    public readonly int $columns;
    public readonly int $enums;

    /** Capture independently reportable import counts.
     * @param int $tables Number of imported tables.
     * @param int $columns Number of imported physical columns.
     * @param int $enums Number of ordinal enum columns.
     * @return void
     */
    public function __construct(int $tables, int $columns, int $enums)
    {
        $this->tables = $tables;
        $this->columns = $columns;
        $this->enums = $enums;
    }
}
