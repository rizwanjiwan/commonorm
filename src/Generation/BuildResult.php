<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Generation;

/** A generation result suitable for CLI reporting and a nonmutating freshness check. */
class BuildResult
{
    public readonly int $models;
    /** @var list<string> Missing or changed generated paths. */
    public readonly array $changedPaths;

    /** Capture the outcome without passing a string-key context record between layers.
     * @param int $models Number of model definitions built.
     * @param list<string> $changedPaths Paths needing generation.
     * @return void
     */
    public function __construct(int $models, array $changedPaths)
    {
        $this->models = $models;
        $this->changedPaths = $changedPaths;
    }
}
