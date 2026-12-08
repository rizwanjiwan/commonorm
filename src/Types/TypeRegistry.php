<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Types;

use Doctrine\DBAL\Types\Type;
use LogicException;

/** Validates registrations in DBAL's existing registry; it owns no second registry or cache. */
class TypeRegistry
{
    /** Register one schema-owned enum or verify an identical prior registration.
     * @param string $name Unique DBAL type name from the owning field.
     * @param list<string> $labels Immutable labels in their original storage order.
     * @return void
     * @throws LogicException If a prior registration has another definition.
     * @throws \InvalidArgumentException If the labels are invalid.
     */
    public static function registerEnum(string $name, array $labels): void
    {
        if (!Type::hasType($name)) {
            Type::getTypeRegistry()->register($name, new OrdinalEnumType($labels));
        } elseif (!Type::getType($name) instanceof OrdinalEnumType || Type::getType($name)->getLabels() !== $labels) {
            throw new LogicException('Conflicting enum registration for '.$name.'.');
        }
    }
}
