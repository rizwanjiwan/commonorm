<?php

declare(strict_types=1);

namespace NAMESPACE\query;

use DateTimeImmutable;
use NAMESPACE\Comparison;

/** Alias-aware concrete behavior inherited by both ordinary and generated child queries. */
class CommunicationQuery extends base\CommunicationQueryBase
{
    /** Restrict the mapped creation timestamp using the same generated comparison boundary.
     * @param DateTimeImmutable $cutoff Exclusive creation cutoff.
     * @return static This query with an additional age restriction.
     * @throws \InvalidArgumentException If the comparison is invalid.
     * @throws \LogicException If a child is closed or another child scope is unfinished.
     */
    public function filterByOlderThan(DateTimeImmutable $cutoff): static
    {
        $this->addFilter($this->rootAlias.'.created', $cutoff, Comparison::LESS_THAN, 'commonorm_timestamp');
        return $this;
    }

    /** Open a child-local OR group to verify correlation remains outside all of its branches.
     * @return static This query with its replaceable type group open.
     * @throws \LogicException If another group or child scope is unfinished.
     */
    public function beginTypeGroup(): static
    {
        $this->beginOrGroup('types');
        return $this;
    }

    /** Finish the child-local group before the related scope is captured by its parent.
     * @return static This query with its type group complete.
     * @throws \LogicException If no group is open or a child prevents edits.
     */
    public function endTypeGroup(): static
    {
        $this->endOrGroup();
        return $this;
    }
}
