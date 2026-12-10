<?php

declare(strict_types=1);

namespace NAMESPACE\query;

/** Application searches reused by the unified relationship-scope integration fixtures. */
class TaskQuery extends base\TaskQueryBase
{
    /** Replace a label-or-owner search while retaining the LEFT JOIN and persistent ON bindings.
     * @param string $search Substring, or an empty string to clear the named WHERE group.
     * @param int|null $preferredOwnerId Optional owner identifier used to bind a custom sort priority.
     * @return static This task query.
     * @throws \LogicException If a scope or named group is unfinished.
     */
    public function filterByLabelOrOwner(string $search, ?int $preferredOwnerId = null): static
    {
        $this->beginOrGroup('label_owner');
        if ($search !== '') {
            $this->filterByLabel('%'.$search.'%', \NAMESPACE\Comparison::LIKE);
            $owner = $this->useOwnerQuery()->asLeftJoin();
            if ($preferredOwnerId !== null) { $owner->orderByDistanceFromId($preferredOwnerId); }
            $owner->filterByName('%'.$search.'%', \NAMESPACE\Comparison::LIKE)->end();
        }
        $this->endOrGroup();
        return $this;
    }
}
