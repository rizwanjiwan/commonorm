<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/** Apply a fixture-only visibility rule through Doctrine's existing SQL filter service. */
final class ChildVisibilityFilter extends SQLFilter
{
    /** Hide matching labels only on mapped fixture entities that declare that scalar field.
     * @param ClassMetadata $targetEntity Metadata receiving Doctrine's SQL filter.
     * @param string $targetTableAlias SQL alias supplied by Doctrine.
     * @return string SQL predicate, or an empty string for owners and other unlabeled entities.
     * @throws \InvalidArgumentException If the test did not configure the hidden-label parameter.
     */
    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        return $targetEntity->hasField('label')
            ? $targetTableAlias.'.'.$targetEntity->getColumnName('label').' <> '.$this->getParameter('hidden') : '';
    }
}
