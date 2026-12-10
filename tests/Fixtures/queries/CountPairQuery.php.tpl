<?php

declare(strict_types=1);

namespace NAMESPACE\query;

/** Concrete fixture searches exercise count bindings through the real generated query base. */
class PairQuery extends base\PairQueryBase
{
    /** Replace a named search whose state branch requires ordinal-enum parameter conversion.
     * @param string $label Exact label to match; empty omits this branch.
     * @param string $state Public enum label to match; empty omits this branch.
     * @return static This query with the search replaced; two empty arguments clear it.
     * @throws \LogicException If another group is unfinished.
     */
    public function filterBySearch(string $label, string $state): static
    {
        $this->beginOrGroup('search');
        if ($label !== '') { $this->filterByLabel($label); }
        if ($state !== '') { $this->filterByState($state); }
        $this->endOrGroup();
        return $this;
    }

    /** Deliberately leave a search unfinished to verify rejection before counting executes SQL.
     * @return static This query with its named group open.
     * @throws \LogicException If another group is unfinished.
     */
    public function beginIncompleteGroup(): static
    {
        $this->beginOrGroup('unfinished');
        $this->filterByLabel('First');
        return $this;
    }
}
