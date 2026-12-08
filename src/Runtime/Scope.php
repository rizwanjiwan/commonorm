<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Doctrine\ORM\EntityManagerInterface;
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
