<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

use Doctrine\ORM\EntityManagerInterface;

/** Requires generated models to expose their typed repository without storing persistence state. */
interface EntityInterface
{
    /** Resolve the model's repository through Doctrine's existing repository factory.
     * @param EntityManagerInterface|null $entityManager Explicit owner, or the current request/job scope.
     * @return Repository<EntityInterface> Repository whose concrete return type identifies this model.
     * @throws \LogicException If no open manager is bound.
     * @throws \Exception If mapping or repository initialization fails.
     */
    public static function getRepository(?EntityManagerInterface $entityManager = null): Repository;
}
