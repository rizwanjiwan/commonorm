<?php

declare(strict_types=1);

namespace NAMESPACE\query;

/** Concrete application methods remain available inside either relationship direction. */
class UserQuery extends base\UserQueryBase
{
    /** Require an active related user through an alias-aware generated field filter.
     * @return static This user query or relationship scope.
     * @throws \LogicException If its mode is missing, another scope is unfinished, or this scope is closed.
     */
    public function filterByActive(): static
    {
        return $this->filterByIsActive(true);
    }

    /** Order users by numeric distance from an explicitly bound identifier.
     * @param int $id Identifier around which the application prioritizes results.
     * @return static This query with an additional parameterized ordering expression.
     * @throws \LogicException If its mode is missing or another scope is unfinished.
     */
    public function orderByDistanceFromId(int $id): static
    {
        $parameter = $this->bindValue($id, \Doctrine\DBAL\Types\Types::INTEGER);
        $this->query->addOrderBy('ABS('.$this->rootAlias.'.id - '.$parameter.')');
        return $this;
    }
}
