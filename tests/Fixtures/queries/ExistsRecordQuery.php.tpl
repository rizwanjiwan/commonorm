<?php

declare(strict_types=1);

namespace NAMESPACE\query;

/** Independent application query exposing joins, offsets, and named searches for existence tests. */
class ExistsRecordQuery extends base\ExistsRecordQueryBase
{
    /** Repeat each root for every record belonging to the same tenant.
     * @return static This query with a duplicate-producing join.
     */
    public function withPeers(): static
    {
        $this->query->innerJoin(\NAMESPACE\entities\ExistsRecord::class, 'peer', 'WITH', 'peer.tenantId = e.tenantId');
        return $this;
    }

    /** Apply a native Doctrine offset without introducing a package-level offset API.
     * @param int $offset Nonnegative number of SQL rows or paginated root identifiers to skip.
     * @return static This query with its test offset set.
     */
    public function offset(int $offset): static
    {
        $this->query->setFirstResult($offset);
        return $this;
    }

    /** Replace one named OR search while retaining unrelated filters and typed bindings.
     * @param string $name Exact name to match; empty omits this branch.
     * @param string $state Ordinal enum label to match; empty omits this branch.
     * @return static This query; two empty arguments clear the search.
     * @throws \LogicException If another group is unfinished.
     */
    public function filterBySearch(string $name, string $state): static
    {
        $this->beginOrGroup('search');
        if ($name !== '') { $this->filterByName($name); }
        if ($state !== '') { $this->filterByState($state); }
        $this->endOrGroup();
        return $this;
    }

    /** Deliberately leave a named search open to exercise the existing execution guard.
     * @return static This query with an unfinished condition.
     * @throws \LogicException If another group is already open.
     */
    public function beginIncompleteGroup(): static
    {
        $this->beginOrGroup('unfinished');
        $this->filterByName('Alpha');
        return $this;
    }
}
