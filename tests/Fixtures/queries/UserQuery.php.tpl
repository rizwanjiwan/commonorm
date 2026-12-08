<?php

declare(strict_types=1);

namespace NAMESPACE\query;

/** Native MySQL searches installed before metadata loads the generated repository and query types. */
class UserQuery extends base\UserQueryBase
{
    /** Replace a named search whose name membership and creation cutoff must both match.
     * @param list<string> $names Allowed names, including an empty list that matches no rows.
     * @param \DateTimeImmutable $cutoff Exclusive creation cutoff.
     * @return static This query with its named compound search replaced.
     * @throws \LogicException If another group is open.
     */
    public function filterByNamesCreatedBefore(array $names, \DateTimeImmutable $cutoff): static
    {
        $this->beginOrGroup('names_created');
        $nameParameter = $this->bindValue($names, \Doctrine\DBAL\ArrayParameterType::STRING);
        $dateParameter = $this->bindValue($cutoff, \rizwanjiwan\commonorm\Types\TimestampType::NAME);
        $this->appendCondition($this->query->expr()->andX(
            $this->query->expr()->in('e.name', $nameParameter),
            $this->query->expr()->lt('e.created', $dateParameter)
        ));
        $this->endOrGroup();
        return $this;
    }

    /** Repeat each root for every peer to expose pagination over joined SQL rows.
     * @return static This query with a row-multiplying join.
     */
    public function withPeers(): static
    {
        $this->query->innerJoin(\NAMESPACE\entities\User::class, 'peer', 'WITH', 'peer.isDeleted = e.isDeleted');
        return $this;
    }
}
