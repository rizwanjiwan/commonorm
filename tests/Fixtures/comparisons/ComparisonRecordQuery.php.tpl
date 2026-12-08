<?php

declare(strict_types=1);

namespace NAMESPACE\query;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Query\Parameter;
use NAMESPACE\Comparison;

/** Test-only access to group boundaries and shared validation around generated BIGINT filters. */
class ComparisonRecordQuery extends base\ComparisonRecordQueryBase
{
    /** One replaceable group lets tests distinguish its parameters from ordinary predicates. */
    private const string SELECTION_GROUP = 'selection';

    /** Open or replace the selection so a test can catch an invalid operand while a group is active.
     * @return static This query with the selection group open.
     * @throws \LogicException If another group is already open.
     */
    public function beginSelection(): static
    {
        $this->beginOrGroup(self::SELECTION_GROUP);
        return $this;
    }

    /** Finish the selection before testing execution and cloning after a rejected filter.
     * @return static This query with the selection group completed.
     * @throws \LogicException If no group is open.
     */
    public function finishSelection(): static
    {
        $this->endOrGroup();
        return $this;
    }

    /** Remove only selection conditions and bindings, keeping ordinary predicates intact.
     * @return static This query with the selection cleared.
     * @throws \LogicException If another group is open.
     */
    public function clearSelection(): static
    {
        $this->beginOrGroup(self::SELECTION_GROUP);
        $this->endOrGroup();
        return $this;
    }

    /** Exercise shared operand checks directly when generated member guards would reject earlier.
     * The generated filterById() remains the normal path and is not overridden.
     * @param mixed $value Operand submitted unchanged to the package validation boundary.
     * @param Comparison $comparison Generated closed comparison operator.
     * @return static This query if the shared validation accepts the complete operand.
     * @throws \InvalidArgumentException If the operand is invalid for the operator.
     */
    public function filterBySharedId(mixed $value, Comparison $comparison): static
    {
        $this->addFilter('e.id', $value, $comparison, \Doctrine\DBAL\Types\Types::BIGINT);
        return $this;
    }

    /** Inspect Doctrine's existing bindings without introducing another parameter registry.
     * @return ArrayCollection<int, Parameter> Current native parameter objects.
     */
    public function boundParameters(): ArrayCollection { return $this->query->getParameters(); }
}
