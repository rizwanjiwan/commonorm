<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Doctrine\Migrations\Configuration\EntityManager\EntityManagerLoader;
use Doctrine\Migrations\Events;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Console\EntityManagerProvider;
use Doctrine\DBAL\Connection;
use LogicException;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Migration\DataMigrationListener;

/** Lazy project bootstrap lets init, import, build, list, and help run before a database exists. */
class Project implements EntityManagerProvider, EntityManagerLoader
{
    private readonly string $root;
    private ?Configuration $configuration;
    private ?EntityManagerInterface $manager = null;
    /** One listener identity per project prevents duplicate registration when a manager is rebound. */
    private readonly DataMigrationListener $migrationListener;

    /** Locate one consuming project without opening its database.
     * @param string $root Absolute project root containing the application's shared config file.
     * @param Configuration|null $configuration Explicit configuration for embedding or tests.
     * @return void
     */
    public function __construct(string $root, ?Configuration $configuration = null)
    {
        $this->root = $root;
        $this->configuration = $configuration;
        $this->migrationListener = new DataMigrationListener($this);
    }

    /** Read shared commonpub settings only when an operation needs a typed configuration snapshot.
     * @return Configuration Validated application settings; injected snapshots are reused directly.
     * @throws \Exception If commonpub configuration, validation, or logger initialization fails.
     */
    public function configuration(): Configuration
    {
        if ($this->configuration === null) {
            $this->configuration = Configuration::fromCommonConfig($this->root);
        }
        return $this->configuration;
    }

    /** Supply the same manager to Doctrine ORM console commands.
     * @return EntityManagerInterface Lazily initialized project manager.
     * @throws \Exception If manager initialization fails.
     */
    public function getDefaultManager(): EntityManagerInterface { return $this->getEntityManager(); }

    /** Resolve the single explicitly supported manager name.
     * @param string $name Requested manager name.
     * @return EntityManagerInterface Project manager.
     * @throws LogicException If a different manager name is requested.
     * @throws \Exception If manager initialization fails.
     */
    public function getManager(string $name): EntityManagerInterface { return $this->getEntityManager($name); }

    /** Supply Doctrine Migrations with the same manager used by ORM commands.
     * @param string|null $name Null or default for this project.
     * @return EntityManagerInterface Shared manager for this CLI invocation.
     * @throws LogicException If the manager name is unknown or its previous flush closed it.
     * @throws \Exception If mapping, connection, or cache initialization fails.
     */
    public function getEntityManager(?string $name = null): EntityManagerInterface
    {
        if ($name !== null && $name !== 'default') { throw new LogicException('Unknown entity manager '.$name.'.'); }
        if ($this->manager === null) {
            $this->useManager($this->createManager());
        }
        if (!$this->manager->isOpen()) { throw new LogicException('Discard the closed manager after a failed flush; do not retry the write implicitly.'); }
        // Looking up the project's default is an explicit request to restore its static query scope.
        Scope::useManager($this->manager);
        return $this->manager;
    }

    /** Replace this project's default and the static query scope together.
     * The previous manager remains caller-owned. Use beginJob() when its identity map should be closed.
     * @param EntityManagerInterface $manager Open manager configured for this project.
     * @return void
     * @throws LogicException If the supplied manager is closed; the previous default remains unchanged.
     */
    public function useManager(EntityManagerInterface $manager): void
    {
        if (!$manager->isOpen()) { throw new LogicException('Cannot use a closed entity manager as the project default.'); }
        foreach ([Events::onMigrationsVersionExecuting, Events::onMigrationsVersionExecuted] as $event) {
            $registered = false;
            foreach ($manager->getEventManager()->getListeners($event) as $listener) {
                if ($listener === $this->migrationListener) { $registered = true; }
            }
            if (!$registered) { $manager->getEventManager()->addEventListener([$event], $this->migrationListener); }
        }
        $this->manager = $manager;
        Scope::useManager($manager);
    }

    /** Start an explicit request/job boundary with a fresh identity map on the same connection.
     * Pending changes in the previous manager are discarded. The connection and any active caller
     * transaction remain intact. A factory failure leaves the previous manager available.
     * @return EntityManagerInterface Fresh default manager, also bound for static queries.
     * @throws \Exception If the configured factory cannot create an open replacement manager.
     */
    public function beginJob(): EntityManagerInterface
    {
        $previous = $this->manager;
        $manager = $this->createManager($previous?->getConnection());
        $this->useManager($manager);
        if ($previous !== null && $previous !== $manager) { $previous->close(); }
        return $manager;
    }

    /** Replace a manager closed by a failed flush without replaying any write.
     * The caller must resolve its transaction before making further writes. An open default is reused.
     * @return EntityManagerInterface Open default manager on the existing connection when available.
     * @throws \Exception If replacement or initialization fails.
     */
    public function recoverAfterFailure(): EntityManagerInterface
    {
        if ($this->manager !== null && !$this->manager->isOpen()) { return $this->beginJob(); }
        return $this->getDefaultManager();
    }

    /** Release this project's identity map without closing its caller-owned connection.
     * Static state belonging to another project's active manager is preserved. Use beginJob() instead
     * when the next job must retain this connection, including an in-memory SQLite database.
     * @return void
     */
    public function reset(): void
    {
        if ($this->manager !== null) {
            if (Scope::isCurrent($this->manager)) { Scope::reset(); }
            $this->manager->close();
            $this->manager = null;
        }
    }

    /** Create a fresh request/job manager using the project's concrete factory extension.
     * @param Connection|null $connection Caller-owned connection to retain, or null for configured settings.
     * @return EntityManagerInterface Fresh manager with no stale managed models.
     * @throws LogicException If a project factory does not extend the package factory contract.
     * @throws \Exception If configuration or manager creation fails.
     */
    public function createManager(?Connection $connection = null): EntityManagerInterface
    {
        $configuration = $this->configuration();
        $factory = new EntityManagerFactory($configuration);
        $factory->registerProjectClasses();
        $class = $configuration->namespace.'\\EntityManagerFactory';
        if (class_exists($class)) {
            if (!is_a($class, EntityManagerFactory::class, true)) { throw new LogicException('The project EntityManagerFactory must extend commonorm\'s factory.'); }
            $factory = new $class($configuration);
        }
        return $factory->create($connection);
    }
}
