<?php

declare(strict_types=1);

namespace Tests\Support;

/** Immutable observations taken immediately before one root SELECT reaches the database. */
final class CsvReadSnapshot
{
    public readonly int $writtenRows;
    public readonly int $liveEntities;
    public readonly int $managedEntities;

    /** Capture output progress and retained entities without keeping the entities themselves alive.
     * @param int $writtenRows Complete CSV data rows emitted before this SELECT.
     * @param int $liveEntities Previously hydrated entities still reachable through weak references.
     * @param int $managedEntities Entities in the export manager's identity map.
     * @return void
     */
    public function __construct(int $writtenRows, int $liveEntities, int $managedEntities)
    {
        $this->writtenRows = $writtenRows;
        $this->liveEntities = $liveEntities;
        $this->managedEntities = $managedEntities;
    }
}
