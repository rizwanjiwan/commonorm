<?php

declare(strict_types=1);

namespace NAMESPACE\query;

use DateTimeImmutable;
use NAMESPACE\Comparison;

/** Application search combining a core column with one complete related-record predicate. */
class FileQuery extends base\FileQueryBase
{
    /** Stable owner for replacing or clearing this fixture's complete search. */
    private const string SEARCH_GROUP = 'communication_search';

    /** Match the file name or a communication satisfying both type and age restrictions.
     * @param string $name Exact file name forming the core-column OR branch.
     * @param list<string> $types Enum labels allowed on the same matching communication.
     * @param DateTimeImmutable $cutoff Exclusive communication creation cutoff.
     * @return static This query with its complete named search replaced.
     * @throws \LogicException If another scope is unfinished.
     * @throws \InvalidArgumentException If a generated comparison is invalid.
     */
    public function filterByCommunicationSearch(string $name, array $types, DateTimeImmutable $cutoff): static
    {
        $this->beginOrGroup(self::SEARCH_GROUP);
        $this->filterByName($name);
        $this->useCommunicationQuery()->filterByType($types, Comparison::IN)
            ->filterByOlderThan($cutoff)->asExists()->end();
        $this->endOrGroup();
        return $this;
    }

    /** Remove the entire named search and its child bindings while retaining ordinary filters.
     * @return static This query with the communication search cleared.
     * @throws \LogicException If another scope is unfinished.
     */
    public function clearCommunicationSearch(): static
    {
        $this->beginOrGroup(self::SEARCH_GROUP);
        $this->endOrGroup();
        return $this;
    }
}
