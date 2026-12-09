<?php

declare(strict_types=1);

namespace NAMESPACE\query;

use Doctrine\DBAL\Types\Types;

/** Application-owned searches exercise bulk deletion through the real generated query base. */
class BulkRecordQuery extends base\BulkRecordQueryBase
{
    /** Retain a concrete query's offset when selecting the bounded cleanup window.
     * @param int $offset Nonnegative number of matching root rows to skip.
     * @return static This query with its offset set.
     */
    public function offset(int $offset): static
    {
        $this->query->setFirstResult($offset);
        return $this;
    }

    /** Restrict roots using a joined column whose typed parameter must survive identifier selection.
     * @param string $label Exact label of the related owner required by this application search.
     * @return static This query with the generated join and bound related-column predicate appended.
     */
    public function filterByOwnerLabel(string $label): static
    {
        $this->joinOwner();
        $parameter = $this->bindValue($label, Types::STRING);
        $this->appendCondition('related_owner.label = '.$parameter);
        return $this;
    }

    /** Replace a named search whose enum branch needs its mapped DBAL conversion.
     * @param string $name Exact name to match, or empty to omit that branch.
     * @param string $state Public enum label to match, or empty to omit that branch.
     * @return static This query with its named group replaced or cleared.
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

    /** Leave an unfinished group to verify rejection before SQL execution.
     * @return static This query with its named search deliberately unfinished.
     * @throws \LogicException If another group is already unfinished.
     */
    public function beginIncompleteGroup(): static
    {
        $this->beginOrGroup('unfinished');
        $this->filterByName('Alpha');
        return $this;
    }
}
