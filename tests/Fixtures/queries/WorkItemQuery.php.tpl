<?php

declare(strict_types=1);

namespace NAMESPACE\query;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query\Parameter;
use rizwanjiwan\commonorm\Types\TimestampType;

/** Test application searches extend the real generated base through protected package helpers. */
class WorkItemQuery extends base\WorkItemQueryBase
{
    /** One replaceable domain search; ordinary generated filters retain their own bindings. */
    private const string CHECKPOINT_AGE_GROUP = 'checkpoint_age';

    /** Repeat each root once per sibling to reproduce row-multiplying application joins.
     * @return static This query with an independently mapped same-tenant join.
     */
    public function withSameTenantItems(): static
    {
        $this->query->innerJoin(\NAMESPACE\entities\WorkItem::class, 'duplicates', 'WITH', 'duplicates.tenantId = e.tenantId');
        return $this;
    }

    /** Match either checkpoint when both its status and last-edit cutoff match.
     * @param list<string> $statuses Bound status labels, including an empty list that matches no rows.
     * @param DateTimeImmutable $cutoff Exclusive cutoff, preserving the mapped timestamp precision.
     * @return static This query with its named compound group replaced.
     * @throws \LogicException If another group is open.
     */
    public function filterByCheckpointAge(array $statuses, DateTimeImmutable $cutoff): static
    {
        $this->joinPrimaryCheckpoint()->joinSecondaryCheckpoint();
        $this->beginOrGroup(self::CHECKPOINT_AGE_GROUP);
        foreach (['related_primaryCheckpoint', 'related_secondaryCheckpoint'] as $alias) {
            $statusParameter = $this->bindValue($statuses, ArrayParameterType::STRING);
            $dateParameter = $this->bindValue($cutoff, TimestampType::NAME);
            $this->appendCondition($this->query->expr()->andX(
                $this->query->expr()->in($alias.'.status', $statusParameter),
                $this->query->expr()->lt($alias.'.updated', $dateParameter)
            ));
        }
        $this->endOrGroup();
        return $this;
    }

    /** Remove only the checkpoint search, retaining ordinary restrictions and their parameters.
     * @return static This query with the named group cleared.
     * @throws \LogicException If another group is open.
     */
    public function clearCheckpointAge(): static
    {
        $this->beginOrGroup(self::CHECKPOINT_AGE_GROUP);
        $this->endOrGroup();
        return $this;
    }

    /** Compare a tenant using DBAL's native integer binding enum.
     * @param int $tenantId Required tenant identifier.
     * @return static This query with another outer AND restriction.
     */
    public function filterByNativeTenantId(int $tenantId): static
    {
        $parameter = $this->bindValue($tenantId, ParameterType::INTEGER);
        $this->appendCondition($this->query->expr()->eq('e.tenantId', $parameter));
        return $this;
    }

    /** Compare identifiers through a directly appended Doctrine IN function and integer-list binding.
     * @param list<int> $ids Allowed identifiers, including an empty list that matches no rows.
     * @return static This query with another outer AND restriction.
     */
    public function filterByNativeIds(array $ids): static
    {
        $parameter = $this->bindValue($ids, ArrayParameterType::INTEGER);
        $this->appendCondition($this->query->expr()->in('e.id', $parameter));
        return $this;
    }

    /** Capture a completed expression before deliberately mutating the original expression tree.
     * @param string $name Required work item name.
     * @param bool $grouped Whether to append inside a named OR group.
     * @return static This query containing the original condition snapshot only.
     * @throws \LogicException If another group is open.
     */
    public function filterByCapturedName(string $name, bool $grouped): static
    {
        if ($grouped) { $this->beginOrGroup('captured_name'); }
        $parameter = $this->bindValue($name, ParameterType::STRING);
        $branch = $this->query->expr()->andX($this->query->expr()->eq('e.name', $parameter), 'e.tenantId = 1');
        $condition = $this->query->expr()->orX($branch);
        $this->appendCondition($condition);
        $branch->add('1 = 0');
        $condition->add('1 = 1');
        if ($grouped) { $this->endOrGroup(); }
        return $this;
    }

    /** Attempt an empty custom condition to exercise its single validation boundary.
     * @param bool $object Whether to submit an empty Doctrine composite instead of blank DQL.
     * @return static This query if validation unexpectedly accepts the condition.
     * @throws \InvalidArgumentException If the condition has no DQL content.
     */
    public function filterByEmptyCondition(bool $object): static
    {
        $this->appendCondition($object ? $this->query->expr()->andX() : ' ');
        return $this;
    }

    /** Leave a bound compound search unfinished to verify execution and clone guards.
     * @return static This query with an intentionally open group.
     * @throws \LogicException If a group is already open.
     */
    public function beginIncompleteGroup(): static
    {
        $this->beginOrGroup('unfinished');
        $parameter = $this->bindValue('primary-match', 'string');
        $this->appendCondition('e.name = '.$parameter);
        return $this;
    }

    /** Expose Doctrine parameter objects only for this fixture's binding-ownership assertions.
     * @return ArrayCollection<int, Parameter> Existing framework parameter collection.
     */
    public function boundParameters(): ArrayCollection
    {
        return $this->query->getParameters();
    }
}
