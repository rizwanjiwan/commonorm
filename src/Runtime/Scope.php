<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use LogicException;

/** Owns an explicitly configured request/job manager; Doctrine still owns repository caching. */
class Scope
{
    private static ?EntityManagerInterface $manager = null;

    /** Bind the manager owned by the current request or test.
     * @param EntityManagerInterface $manager Open manager; its connection remains caller-owned.
     * @return void
     * @throws LogicException If the manager is already closed.
     */
    public static function useManager(EntityManagerInterface $manager): void
    {
        if (!$manager->isOpen()) {
            throw new LogicException('Cannot bind a closed entity manager.');
        }
        self::$manager = $manager;
    }

    /** Return the current manager without silently bootstrapping another application.
     * @return EntityManagerInterface Open request/job manager.
     * @throws LogicException If bootstrap has not bound a manager or a previous flush closed it.
     */
    public static function manager(): EntityManagerInterface
    {
        if (self::$manager === null || !self::$manager->isOpen()) {
            throw new LogicException('Bind an open entity manager with Scope::useManager() before querying.');
        }
        return self::$manager;
    }

    /** Resolve an authorized identifier without assigning scalar values to typed identifier associations.
     * Doctrine 3.8 getReference() passes identifier values directly to proxy properties. For a
     * foreign identifier those properties hold entities, so use Doctrine's normal hydration instead.
     * A cold foreign identifier requires a lookup; managed entities/proxies are reused without
     * rechecking row existence. Ordinary identifiers retain Doctrine's lazy-reference behavior
     * and do not establish row existence.
     * @template T of object
     * @param class-string<T> $class Related concrete entity class.
     * @param mixed $id Doctrine identifier (normally int|string), named identifier map, or null.
     * @param EntityManagerInterface|null $manager Explicit manager, or the bound request/job manager.
     * @return T|null Related managed entity/reference, or null for a null ID or Doctrine's ordinary-reference miss.
     * @throws LogicException If no open manager is available for a non-null identifier.
     * @throws EntityNotFoundException If a lookup for an association-based identifier returns no row.
     * @throws \Error If an unsupported deeper Doctrine identifier path fails during hydration.
     * @throws \Exception If Doctrine rejects the identifier/mapping or the database lookup fails.
     */
    public static function reference(string $class, mixed $id, ?EntityManagerInterface $manager = null): ?object
    {
        if ($id === null) { return null; }
        $manager ??= self::manager();
        if (!$manager->isOpen()) { throw new LogicException('Cannot resolve a reference with a closed entity manager.'); }
        $metadata = $manager->getClassMetadata($class);
        if (!$metadata->containsForeignIdentifier) { return $manager->getReference($class, $id); }

        // find() owns hydration and identity-map registration. Do not manufacture parent objects
        // or register proxies with entity-valued identifiers where Doctrine expects scalar map keys.
        $entity = $manager->find($class, $id);
        if ($entity === null) { throw new EntityNotFoundException('Entity of type \''.$metadata->name.'\' was not found.'); }
        return $entity;
    }

    /** Check scope ownership even after a failed flush has closed the bound manager.
     * @param EntityManagerInterface $manager Manager whose identity is being checked.
     * @return bool Whether it is the currently bound manager, open or closed.
     */
    public static function isCurrent(EntityManagerInterface $manager): bool { return self::$manager === $manager; }

    /** Release scope state without closing a connection owned by application code.
     * @return void
     */
    public static function reset(): void { self::$manager = null; }
}
